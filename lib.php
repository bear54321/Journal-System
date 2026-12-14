<?php
require_once __DIR__ . '/config.php';

// $.post 的回應若是 application/json，jQuery 會先解析成物件，
// 前端再 JSON.parse(data) 就會壞掉，所以一律用 text/plain 回傳
function out($text, $status = 200) {
  http_response_code($status);
  header('Content-Type: text/plain; charset=utf-8');
  header('Cache-Control: no-store');
  echo $text;
  exit;
}

// 功能開關（config.php 的 APP_MODULES）：'all' 才開放期刊數位化等功能；只開放期刊目次時，數位化的端點開頭呼叫 require_full_app() 擋掉
function app_full() { return APP_MODULES === 'all'; }
function require_full_app() {
  if (!app_full()) out('這個版本只開放「期刊目次」，這項功能未開放', 403);
}

function out_json($data) {
  out(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function require_post() {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') out('這個動作只能用 POST 送出', 405);
}

// 讀 POST 裡的 JSON 欄位（存檔端點共用）：沒有、太大、不是 JSON 物件／陣列、項目太多，就直接回錯誤給前端。
// 錯誤訊息會直接顯示給使用者，一律寫白話中文（eval/tools/check-conventions.js 會檢查 out() 的訊息有中文）。
function read_json_post($key, $maxItems = null) {
  $raw = isset($_POST[$key]) ? (string)$_POST[$key] : '';
  if ($raw === '') out('沒有收到資料（欄位 ' . $key . '）', 400);
  if (strlen($raw) > INDEX_MAX_BYTES) out('資料太大（上限 ' . (int)(INDEX_MAX_BYTES / 1048576) . ' MB）', 400);
  $in = json_decode($raw, true);
  if (!is_array($in)) out('資料格式不正確（欄位 ' . $key . ' 不是 JSON）', 400);
  if ($maxItems !== null && count($in) > $maxItems) out('資料筆數太多（上限 ' . $maxItems . ' 筆）', 400);
  return $in;
}

// 使用者輸入的文字一律經過這裡再存檔：前端會把部分文字當 HTML 插入，所以把 < > 換成全形，並去掉控制字元。
// 所有 save*.php 都要用（eval/tools/check-conventions.js 會檢查，node eval/test.js 會執行它）。
function clean_text($v) {
  if (!is_scalar($v)) return '';
  return str_replace(['<', '>'], ['＜', '＞'], preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', '', (string)$v));
}

// ---- 對外連線的入口：eval/tools/check-conventions.js 會檢查，curl_init 只能出現在這裡（OCR、Gemini）和 tocsite.php（圖書館後台）----
function require_curl() {
  if (!function_exists('curl_init')) out('PHP 沒有啟用 curl 擴充', 500);
}

// HTTPS 憑證：隨附的可攜式 PHP 沒有系統憑證，改用 php/cacert.pem 驗證
function curl_tls_opts() {
  $f = __DIR__ . '/php/cacert.pem';
  return is_file($f) ? [CURLOPT_CAINFO => $f] : [];
}

// 本機 OCR 服務（OCR_LOCAL_URL）：把影像位元組 POST 過去，回傳 [回應內文或 false, HTTP 狀態碼]。
// 連不上（服務或隧道剛啟動、模型還在載入）就等 2 秒再試，最多 $tries 次。
function ocr_post($path, $bytes, $timeout, $tries = 5, $connectTimeout = 3) {
  $resp = false; $code = 0;
  if (!function_exists('curl_init')) return [false, 0];
  for ($try = 0; $try < $tries; $try++) {
    $ch = curl_init(OCR_LOCAL_URL . $path);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $bytes, CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream'],
      CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => $connectTimeout, CURLOPT_TIMEOUT => $timeout]);
    $resp = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    if ($resp !== false && $code !== 0) break;
    if ($try + 1 < $tries) sleep(2);
  }
  return [$resp, $code];
}

// ocr_post 的常用流程：服務沒啟動或回應不是 200 就直接回錯誤給前端；成功回傳解碼後的陣列
function ocr_call($path, $bytes, $timeout) {
  list($resp, $code) = ocr_post($path, $bytes, $timeout);
  if ($resp === false || $code === 0) out('連不上 Chandra OCR：請確認 GPU 主機的服務已啟動，並用 start.bat（或 ocr 資料夾裡的「start-chandra-tunnel.bat」）開啟連線隧道。', 502);
  $j = json_decode($resp, true);
  if ($code !== 200 || !is_array($j)) out('本機 OCR 失敗：' . mb_substr((string)($j['error'] ?? $resp), 0, 200), 502);
  return $j;
}

// 這次要用的 Gemini 金鑰：使用者在前端「AI 設定」輸入的優先（額度各自計算），沒有才用 config.local.php 的預設。
// 回傳 null＝使用者給的金鑰格式不對；回傳 ''＝都沒有金鑰
function gemini_key() {
  $k = trim((string)($_POST['api_key'] ?? ''));
  if ($k !== '' && !preg_match('/^[A-Za-z0-9_.\-]{20,200}$/', $k)) return null;
  return $k !== '' ? $k : GEMINI_API_KEY;
}

// Gemini API 的唯一出口。$body 是 null 就用 GET（例如查模型清單），否則 POST JSON。
// 回傳 [HTTP 狀態碼, 解碼後的 JSON（連線失敗或不是 JSON 時為 null）, 連線錯誤訊息]
function gemini_http($path, $key, $body, $timeout, $connectTimeout = 15) {
  $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/' . $path);
  $opts = [CURLOPT_HTTPHEADER => ['x-goog-api-key: ' . $key], CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => $connectTimeout, CURLOPT_TIMEOUT => $timeout];
  if ($body !== null) { $opts[CURLOPT_POST] = true; $opts[CURLOPT_POSTFIELDS] = json_encode($body); $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json'; }
  curl_setopt_array($ch, $opts + curl_tls_opts());
  $resp = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  $err = curl_error($ch);
  curl_close($ch);
  return [$code, $resp === false ? null : json_decode($resp, true), $err];
}
function gemini_call($model, $body, $key, $timeout, $connectTimeout = 15) {
  return gemini_http('models/' . rawurlencode($model) . ':generateContent', $key, $body, $timeout, $connectTimeout);
}

// 期刊名如「海外黨務通訊 v.18 no.09x10」，只擋會跳出目錄或含控制字元的值
function get_book($key = 'book') {
  $book = isset($_REQUEST[$key]) ? trim((string)$_REQUEST[$key]) : '';
  // 允許以「/」表示資料夾階層（如「公報/河北省政府公報」），但不能有空的層級、「.」「..」或反斜線
  if ($book === '' || $book === '0' || strlen($book) > 200
      || preg_match('/[\x00-\x1f\\\\]/', $book) || strpos($book, '..') !== false
      || $book[0] === '/' || substr($book, -1) === '/' || strpos($book, '//') !== false
      || in_array('.', explode('/', $book), true)) {
    out('期刊名稱不正確', 400);
  }
  return $book;
}

// 期刊名編碼後當資料夾名，避免檔案系統不認的字元
function book_dir($base, $book) {
  return rtrim($base, '/\\') . DIRECTORY_SEPARATOR . rawurlencode($book);
}
// 區塊分割（全文分析、逐頁核對共用）的快取：data/<期>/fulltext/<網址編碼的影像編號>.json，由 ocrBlocks.php 寫入
function fulltext_dir($book) { return book_dir(DATA_DIR, $book) . DIRECTORY_SEPARATOR . 'fulltext'; }
function fulltext_file($book, $label) { return fulltext_dir($book) . DIRECTORY_SEPARATOR . rawurlencode($label) . '.json'; }

// 每一期的資料檔（data/<網址編碼的期刊名>/ 底下）：檔名只在這裡寫，其他地方用 book_file($book, 'index') 取得路徑。
// 打錯檔名不會報錯（read_json_file 找不到檔就回預設值，看起來像這一期沒資料），所以不要在別處手寫檔名
// （eval/tools/check-conventions.js 會檢查）。要新增資料檔，先加在這裡。
const BOOK_FILES = [
  'index'   => 'index.json',   // 篇目
  'meta'    => 'meta.json',    // 載體編目
  'pageno'  => 'pageno.json',  // 印刷頁碼
  'pagerec' => 'pagerec.json', // 逐頁核對
  'tocmap'  => 'tocmap.json',  // 目錄對照
  'xlsissue' => 'xlsissue.json', // 匯出上傳用 Excel 時各期填的卷號、出版日期（exportExcel.php）
];
function book_file($book, $key) {
  return book_dir(DATA_DIR, $book) . DIRECTORY_SEPARATOR . BOOK_FILES[$key];
}

function ensure_dir($dir) {
  if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) out('無法建立資料夾', 500);
}

function read_json_file($path, $default) {
  if (!is_file($path)) return $default;
  $fp = fopen($path, 'rb');
  if (!$fp) return $default;
  flock($fp, LOCK_SH);
  $raw = stream_get_contents($fp);
  flock($fp, LOCK_UN);
  fclose($fp);
  $data = json_decode($raw, true);
  return is_array($data) ? $data : $default;
}

// 先寫暫存檔再改名，寫到一半斷線也不會留下壞檔
function write_json_file($path, $data) {
  ensure_dir(dirname($path));
  $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
  $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  if ($json === false || file_put_contents($tmp, $json, LOCK_EX) === false) out('寫入檔案失敗', 500);
  if (!rename($tmp, $path)) {
    @unlink($tmp);
    out('寫入檔案失敗', 500);
  }
}

// 存檔期間鎖住該期，避免兩個請求同時讀改寫
function with_lock($dir, $fn) {
  ensure_dir($dir);
  $fp = fopen($dir . DIRECTORY_SEPARATOR . '.lock', 'c');
  if (!$fp) out('無法鎖定資料夾（可能有別的存檔正在進行）', 500);
  flock($fp, LOCK_EX);
  try {
    return $fn();
  } finally {
    flock($fp, LOCK_UN);
    fclose($fp);
  }
}

// ---- 影像檔 ----
// 支援的影像種類（副檔名 → MIME）：判斷哪些檔案是影像（list_images、scan_books）、回傳影像時的 Content-Type 都用這一份，
// 不要在別處再寫一份對照表或副檔名 regex（eval/tools/check-conventions.js 會檢查）。
const IMAGE_TYPES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];
function is_image_file($name) { return isset(IMAGE_TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))]); }
function image_mime($path) { return IMAGE_TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null; }

// 該期的影像檔，key = 影像編號（檔名去掉副檔名），依自然排序
// 影像資料來源資料夾：使用者可在左側改成電腦上任一個資料夾（imgDir.php，記在 data/img_dir.json）；沒設定或找不到就用 IMG_DIR（img/）。
// 期刊名＝這個資料夾底下的相對路徑，篇目等資料仍存在 data/<期刊名>/，所以換資料夾時，同名的期資料會沿用。
function img_dir_config() { return DATA_DIR . DIRECTORY_SEPARATOR . 'img_dir.json'; }
function img_root() {
  static $root = null;
  if ($root === null) {
    $cfg = (string)(read_json_file(img_dir_config(), [])['dir'] ?? '');
    $root = ($cfg !== '' && is_dir($cfg)) ? $cfg : IMG_DIR;
  }
  return $root;
}
// 選的資料夾在 img/ 裡面（例如 img\期刊）時，期刊名仍以 img/ 為起點（「期刊/三民主義半月刊…」），原本存在 data/ 的篇目才對得上。
// 回傳 [期刊名的起點資料夾, 期刊名前綴]
function img_base() {
  $root = img_root(); $img = realpath(IMG_DIR); $real = realpath($root);
  if ($img !== false && $real !== false && $real !== $img && stripos($real . DIRECTORY_SEPARATOR, $img . DIRECTORY_SEPARATOR) === 0) {
    return [IMG_DIR, str_replace('\\', '/', substr($real, strlen($img) + 1)) . '/'];
  }
  return [$root, ''];
}
function img_dir($book) {
  // 影像資料夾可直接用期刊名（中文）命名，也接受網址編碼後的名稱
  $base = img_base()[0];
  $plain = rtrim($base, '/\\') . DIRECTORY_SEPARATOR . $book;
  return is_dir($plain) ? $plain : book_dir($base, $book);
}

function list_images($book) {
  $dir = img_dir($book);
  $found = [];
  if (is_dir($dir)) {
    foreach (scandir($dir) as $f) {
      if (preg_match('/^(.+)\.([^.]+)$/', $f, $m) && isset(IMAGE_TYPES[strtolower($m[2])])) $found[$m[1]] = $f;
    }
  }
  uksort($found, 'strnatcasecmp');
  return $found;
}

// 某一頁（影像編號）的影像檔路徑；沒有這一頁回傳 null。只認 list_images 掃到的檔名，使用者輸入不會直接組成路徑。
// $images 是 list_images($book) 的結果，已經掃過就傳進來，省一次掃資料夾。
function image_path($book, $label, $images = null) {
  if ($images === null) $images = list_images($book);
  return isset($images[$label]) ? img_dir($book) . DIRECTORY_SEPARATOR . $images[$label] : null;
}
// 同上，但找不到影像就直接回錯誤給前端
function require_image($book, $label, $images = null) {
  $path = image_path($book, $label, $images);
  if ($path === null) out('找不到影像：' . $label, 400);
  return $path;
}
// 讀出某一頁影像的位元組；找不到或讀不到就直接回錯誤給前端
function read_image($book, $label, $images = null) {
  $bytes = @file_get_contents(require_image($book, $label, $images));
  if ($bytes === false || $bytes === '') out('讀不到影像：' . $label, 500);
  return $bytes;
}

// 資料清單：img/ 底下依資料夾階層掃描。有影像（或沒有子資料夾）的資料夾是一筆資料；
// 只含子資料夾的是「分類」，不單獨成為一筆。回傳以「/」連接的路徑，例如「公報/河北省政府公報」。
// 已有編目資料（data/）但影像資料夾不見的，也會列出（資料夾名稱是網址編碼，「/」存成 %2F）。
function scan_books($dir, $prefix, &$out, $depth = 0) {
  foreach (scandir($dir) as $d) {
    if ($d[0] === '.' || !is_dir($dir . '/' . $d)) continue;
    $sub = $dir . '/' . $d;
    $hasImg = false; $hasDir = false;
    foreach (scandir($sub) as $f) {
      if ($f[0] === '.') continue;
      if (is_dir($sub . '/' . $f)) $hasDir = true;
      elseif (is_image_file($f)) $hasImg = true;
    }
    $name = rawurldecode($d); // 影像資料夾也可能是網址編碼的名稱（img_dir 兩種都接受）
    if ($hasImg || !$hasDir || $depth >= 3) $out[$prefix . $name] = true;
    else scan_books($sub, $prefix . $name . '/', $out, $depth + 1);
  }
}
// 「資料」選單：只列影像資料來源資料夾裡的期（影像刪掉後，data/ 裡留下的篇目資料不會再出現在選單，但不會被刪除）
function list_books() {
  $books = [];
  if (is_dir(img_root())) scan_books(img_root(), img_base()[1], $books);
  $books = array_map('strval', array_keys($books));
  natcasesort($books);
  return array_values($books);
}

// 這一期要不要把欄目標題合併進題名：回傳連接符號，不需要就回傳 null（設定見 config.php 的 SECTION_TITLE_BOOKS）
function section_joiner($book) {
  foreach (SECTION_TITLE_BOOKS as $name => $joiner) if (mb_strpos($book, $name) !== false) return $joiner;
  return null;
}
// 欄目只接在「括號子編號開頭的連載小題」前面的刊物（見 config.php 的 SECTION_SUBNUM_BOOKS）
function section_subnum($book) {
  foreach (SECTION_SUBNUM_BOOKS as $name) if (mb_strpos($book, $name) !== false) return true;
  return false;
}

// ---- 「最初狀態」：第一次 AI 分析前的樣子（逐頁核對資料、篇目、頁碼） ----
// 第一次用 AI 分析這一期時（analyze.php）自動記下，存在 data/<期>/initial/。之後可用 restoreInitial.php 一鍵還原。
// 舊資料（這個功能加入前就已經分析過）沒有真正的最初狀態，改用推測的：逐頁核對資料視為「未分析」、
// 頁碼移除 AI 填的（逐頁核對資料裡標為 AI 辨識／自動接續的頁）、篇目回到最早的備份版本（沒有備份就維持現況）。
const INITIAL_FILES = [BOOK_FILES['index'], BOOK_FILES['pageno'], BOOK_FILES['pagerec'], BOOK_FILES['tocmap']];
function initial_dir($book) { return book_dir(DATA_DIR, $book) . DIRECTORY_SEPARATOR . 'initial'; }
function ensure_initial($book) {
  $dir = book_dir(DATA_DIR, $book); $ini = initial_dir($book);
  if (is_file($ini . DIRECTORY_SEPARATOR . 'info.json')) return;
  with_lock($dir, function () use ($book, $dir, $ini) {
    if (is_file($ini . DIRECTORY_SEPARATOR . 'info.json')) return;
    ensure_dir($ini);
    $S = DIRECTORY_SEPARATOR;
    $legacy = is_file(book_file($book, 'pagerec'));
    $rec = $legacy ? read_json_file(book_file($book, 'pagerec'), []) : [];
    if (is_file(book_file($book, 'pageno'))) {
      $map = read_json_file(book_file($book, 'pageno'), []);
      if ($legacy) foreach ($rec as $label => $r) if (is_array($r) && (!empty($r['pnoAi']) || !empty($r['pnoAuto']))) unset($map[$label]);
      write_json_file($ini . $S . BOOK_FILES['pageno'], $map);
    }
    if (is_file(book_file($book, 'index'))) {
      $src = book_file($book, 'index');
      if ($legacy) { $h = glob($dir . $S . 'history' . $S . 'index-*.json') ?: []; sort($h); if ($h) $src = $h[0]; }
      copy($src, $ini . $S . BOOK_FILES['index']);
    }
    write_json_file($ini . $S . 'info.json', ['created' => date('Y-m-d H:i'), 'legacy' => $legacy]);
  });
}

// 全形數字 ０-９ 轉半形（其他字元不動）。全站只有這一份，前端對應的是 app.js 的 toHalfWidth()
// （eval/tools/check-conventions.js 會檢查；兩邊的結果由 eval/tools/check-numerals.js 用同一張案例表比對）
// 刊名簡轉繁（離線，用 PHP intl 的 ICU 對照；start.bat 以 -d extension=intl 啟用）。沒有漢字的原樣回傳；
// 沒有 intl 時回空字串（呼叫端自行決定後備做法）。ICU 逐詞轉換偶有不合刊名習慣的字，列在下面改回來
function to_trad_offline($s) {
  $s = (string)$s;
  if (!preg_match('/\p{Han}/u', $s)) return $s;
  if (!class_exists('Transliterator')) return '';
  static $tr = false;
  if ($tr === false) $tr = Transliterator::create('Simplified-Traditional') ?: Transliterator::create('Hans-Hant');
  $t = $tr ? $tr->transliterate($s) : false;
  return is_string($t) && $t !== '' ? str_replace(['博採'], ['博采'], $t) : '';
}

function to_halfwidth_digits($s) {
  return strtr((string)$s, ['０'=>'0','１'=>'1','２'=>'2','３'=>'3','４'=>'4','５'=>'5','６'=>'6','７'=>'7','８'=>'8','９'=>'9']);
}

// ---- 印刷頁碼正規化（原本在 analyze.php；移到這裡才能被 eval/tools/check-numerals.js 單獨載入測試）----
// 頁碼一律轉成阿拉伯數字字串：「二十一」→21、「廿三」→23、「iv」→4、「（15）」→15；沒有或看不懂就回傳空字串
// 一張影像有兩個頁碼（左右跨頁）：「1-2」「一–二」都轉成「1-2」；兩個都要看得懂，且後者較大，否則回傳空字串
// AI 回傳的頁碼 → 單一頁碼：同一張影像若有兩個頁碼（例如左右跨頁印著 2484 和 2485，或回傳「2484-2485」「2484、2485」），只取數字較小的那一個
function ai_page($s) {
  $s = trim((string)$s);
  if ($s === '') return '';
  $best = '';
  foreach (preg_split('#[\s,，、;；/|\-–—－~～至]+#u', $s, -1, PREG_SPLIT_NO_EMPTY) as $p) {
    $n = normalize_page_one($p);
    if ($n !== '' && ($best === '' || (int)$n < (int)$best)) $best = $n;
  }
  return $best;
}
function normalize_page($s) {
  $s = trim((string)$s);
  $parts = preg_split('/\s*[-–—－~～至]\s*/u', $s);
  if (count($parts) === 2 && trim($parts[0]) !== '' && trim($parts[1]) !== '') {
    $a = normalize_page_one($parts[0]); $b = normalize_page_one($parts[1]);
    if ($a === '' || $b === '') return '';
    return (int)$b > (int)$a ? $a . '-' . $b : ($a === $b ? $a : '');
  }
  return normalize_page_one($s);
}
function normalize_page_one($s) {
  $s = trim((string)$s);
  if ($s === '') return '';
  $s = to_halfwidth_digits($s);
  $s = preg_replace('/[\s　()（）\[\]【】第頁页pP\.\-—－~～・]+/u', '', $s);
  if ($s === '') return '';
  if (preg_match('/^\d{1,4}$/', $s)) return (string)(int)$s;
  if (preg_match('/^[ivxlc]{1,6}$/i', $s)) {
    $v = ['i' => 1, 'v' => 5, 'x' => 10, 'l' => 50, 'c' => 100]; $n = 0; $s = strtolower($s); $len = strlen($s);
    for ($k = 0; $k < $len; $k++) { $a = $v[$s[$k]]; $b = $k + 1 < $len ? $v[$s[$k + 1]] : 0; $n += $a < $b ? -$a : $a; }
    return $n > 0 ? (string)$n : '';
  }
  if (preg_match('/^[〇零一二三四五六七八九十百廿卅]+$/u', $s)) {
    $d = ['〇'=>0,'零'=>0,'一'=>1,'二'=>2,'三'=>3,'四'=>4,'五'=>5,'六'=>6,'七'=>7,'八'=>8,'九'=>9];
    $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
    if (!preg_match('/[十百廿卅]/u', $s)) { // 逐位數字，如「二〇」「一二」
      $str = ''; foreach ($chars as $c) $str .= $d[$c];
      return strlen($str) <= 4 ? (string)(int)$str : '';
    }
    $total = 0; $cur = 0;
    foreach ($chars as $c) {
      if (isset($d[$c])) { $cur = $d[$c]; }
      elseif ($c === '廿') { $total += 20; $cur = 0; }
      elseif ($c === '卅') { $total += 30; $cur = 0; }
      elseif ($c === '十') { $total += ($cur ?: 1) * 10; $cur = 0; }
      elseif ($c === '百') { $total += ($cur ?: 1) * 100; $cur = 0; }
    }
    $total += $cur;
    return $total > 0 ? (string)$total : '';
  }
  return '';
}
