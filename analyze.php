<?php
if (function_exists('ini_set')) @ini_set('memory_limit', '512M'); // 大尺寸掃描檔（數千萬像素）縮圖時需要較多記憶體
// 用 Gemini 辨識影像，回傳篇目草稿（不會寫入任何資料，是否採用由使用者在前端決定）
//   mode=page  + page=<影像編號>             → {"articles":[{title,column_name,author,author_role,is_ad,uncertain}]}
//   mode=toc   + page=<影像編號>             → {"entries":[{title,column_name,author,author_role,is_ad,page,level}]}
//   mode=batch + pages=<JSON 影像編號陣列>   → {"pages":{"<影像編號>":{"articles":[...]}}}（一次請求處理多頁，節省免費額度）
// 回傳都會附 "model"：實際使用的模型。免費額度用完（429）時依序改用 GEMINI_MODELS 裡的下一個模型。
require_once __DIR__ . '/lib.php';

require_post();
set_time_limit(300); // Gemini 回應可能要數十秒，預設的 30 秒會被 PHP 中斷

// 框選辨識（本機 OCR）：把裁好的小圖轉給本機 OCR 服務（ocr/server.py），不需要 Gemini 金鑰，也不耗 API 額度
if (($_POST['mode'] ?? '') === 'ocr') { // 框選辨識一律走本機 OCR
  require_curl();
  $raw = base64_decode((string)($_POST['image'] ?? ''), true);
  if ($raw === false || $raw === '' || strlen($raw) > 6 * 1024 * 1024) out('框選的影像無法使用', 400);
  $j = ocr_call('/ocr', $raw, 90); // 服務剛啟動時模型還在載入：ocr_call 會連不上就等一下再試
  out_json(['text' => trim(str_replace(["\r", "\n"], '', (string)($j['text'] ?? ''))), 'model' => OCR_LOCAL_LABEL]);
}

// 整頁分析（本機 OCR）：mode=page / batch + engine=local。用 ocr/server.py 的規則式分析，不需要 Gemini 金鑰
if (($_POST['engine'] ?? '') === 'local' && in_array($_POST['mode'] ?? 'page', ['page', 'batch', 'toc'], true)) {
  require_curl();
  $lbook = get_book();
  ensure_initial($lbook); // 第一次 AI 分析前，先記下這一期的最初狀態（可用「還原本期到最初狀態」回復）
  $limgs = list_images($lbook);
  $lmode = in_array($_POST['mode'] ?? 'page', ['batch', 'toc'], true) ? $_POST['mode'] : 'page';
  $lpath = $lmode === 'toc' ? '/toc' : '/analyze';
  $llabels = $lmode === 'batch' ? json_decode((string)($_POST['pages'] ?? ''), true) : [(string)($_POST['page'] ?? '')];
  if (!is_array($llabels) || !$llabels || count($llabels) > 8) out('pages 需為 1–8 張影像編號', 400);
  $lthread = (($_POST['thread'] ?? '') === '1') ? '1' : '0';
  $lout = [];
  foreach (array_values($llabels) as $lk => $l) {
    $l = (string)$l;
    $bytes = read_image($lbook, $l, $limgs);
    $j = ocr_call($lpath . '?thread=' . $lthread . '&first=' . ((($_POST['first'] ?? '') === '1' && $lk === 0) ? '1' : '0'), $bytes, 180);
    if ($lmode === 'toc') {
      $ents = [];
      foreach (($j['entries'] ?? []) as $e) $ents[] = ['title' => (string)($e['title'] ?? ''), 'column_name' => '', 'author' => '', 'author_role' => '', 'is_ad' => false, 'page' => (string)($e['page'] ?? ''), 'level' => (int)($e['level'] ?? 0)];
      out_json(['entries' => $ents, 'model' => OCR_LOCAL_LABEL]);
    }
    $arts = [];
    foreach (($j['articles'] ?? []) as $a) {
      $arts[] = ['title' => (string)($a['title'] ?? ''), 'column_name' => (string)($a['column_name'] ?? ''), 'author' => (string)($a['author'] ?? ''), 'author_role' => (string)($a['author_role'] ?? ''), 'is_ad' => false, 'uncertain' => [], 'alts' => array_values(array_map('strval', (array)($a['alts'] ?? []))), 'diff' => (array)($a['diff'] ?? [])];
    }
    $lout[$l] = ['articles' => $arts, 'printed_page' => ai_page($j['printed_page'] ?? ''), 'printed_raw' => (string)($j['printed_page'] ?? '')];
  }
  if ($lmode === 'page') { $one = $lout[(string)$llabels[0]]; unset($one['printed_raw']); $one['model'] = OCR_LOCAL_LABEL; out_json($one); }
  out_json(['pages' => (object)$lout, 'model' => OCR_LOCAL_LABEL]);
}
// 金鑰：使用者在前端「AI 設定」輸入的優先（額度各自計算），沒有才用伺服器 config.local.php 裡的預設金鑰
$apiKey = gemini_key();
if ($apiKey === null) out('金鑰格式不正確，請重新貼上。', 400);
if ($apiKey === '') out('尚未設定 AI 金鑰：請按右上角「AI 設定」輸入您自己的 Gemini API 金鑰。', 401);
require_curl();

// 測試金鑰：只查詢模型清單，不會消耗生成額度
if (($_POST['mode'] ?? '') === 'test') {
  list($code, $j, $err) = gemini_http('models?pageSize=1', $apiKey, null, 30);
  if ($j === null && $err !== '') out('無法連線到 Google：' . $err, 502);
  if ($code === 200) out('ok');
  $m = $j['error']['message'] ?? ('HTTP ' . $code);
  out((in_array($code, [400, 401, 403], true) ? '金鑰無效或沒有權限：' : 'Google 回應錯誤：') . mb_substr($m, 0, 200), 400);
}

$book = get_book();
$mode = in_array($_POST['mode'] ?? '', ['toc', 'batch', 'ocr', 'pageno'], true) ? $_POST['mode'] : 'page'; // pageno：只重新辨識頁碼（頁碼不連續的頁自動重辨用）
if ($mode !== 'ocr') ensure_initial($book); // 第一次 AI 分析前，先記下這一期的最初狀態
$thread = (($_POST['thread'] ?? '') === '1'); // 線裝書模式：頁碼以中縫（版心）為主
$first = (($_POST['first'] ?? '') === '1');   // 這次的第一張影像是整本資料的第一頁（用來判斷封面）
$images = list_images($book);

$labels = [];
if ($mode === 'batch') {
  $labels = json_decode((string)($_POST['pages'] ?? ''), true);
  if (!is_array($labels) || !$labels || count($labels) > 8) out('pages 需為 1–8 張影像編號', 400);
  $labels = array_map('strval', array_values($labels));
} else {
  $labels = $mode === 'ocr' ? [] : [isset($_POST['page']) ? (string)$_POST['page'] : '']; // ocr：前端框選的小圖，不對應整張影像
}
foreach ($labels as $l) require_image($book, $l, $images);

// Gemini 的結果沒有「候選」：用本機 OCR（如果服務有開）重讀一次這張影像，把它讀到的標題當成候選，讓使用者可以點選替換
function add_local_cands(&$arts, $path, $thread, $first) {
  if (!$arts || !function_exists('curl_init') || !is_file($path)) return;
  $title = (string)($arts[0]['title'] ?? '');
  if ($title === '') return;
  $bytes = @file_get_contents($path);
  if ($bytes === false || $bytes === '') return;
  list($resp, $code) = ocr_post('/analyze?thread=' . ($thread ? '1' : '0') . '&first=' . ($first ? '1' : '0'), $bytes, 60, 1, 1); // 服務沒開就略過，不等
  if ($resp === false || $code !== 200) return;
  $j = json_decode($resp, true);
  if (!is_array($j)) return;
  $norm = function ($t) { return str_replace(' ', '', (string)$t); };
  $alts = [];
  foreach (($j['articles'] ?? []) as $la) {
    foreach (array_merge([$la['title'] ?? ''], (array)($la['alts'] ?? [])) as $t) {
      $t = (string)$t;
      if ($t === '' || $norm($t) === $norm($title)) continue;
      foreach ($alts as $x) if ($norm($x) === $norm($t)) continue 2;
      $alts[] = $t;
    }
  }
  $alts = array_slice($alts, 0, 6);
  $diff = [];
  if (strpos($title, ' ') === false) {
    $tc = preg_split('//u', $title, -1, PREG_SPLIT_NO_EMPTY);
    $same = [$tc];
    foreach ($alts as $a) { $ac = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY); if (count($ac) === count($tc)) $same[] = $ac; }
    for ($p = 0; $p < count($tc); $p++) {
      $chars = [];
      foreach ($same as $c) if (!in_array($c[$p], $chars, true)) $chars[] = $c[$p];
      if (count($chars) > 1) $diff[] = ['i' => $p, 'chars' => $chars];
    }
  }
  $arts[0]['alts'] = $alts;
  $arts[0]['diff'] = array_slice($diff, 0, 8);
}

// php.ini 的容量寫法（128M、1G、-1）轉成位元組；-1 代表不限制，回傳 0
function php_ini_bytes($v) {
  $v = trim((string)$v);
  if ($v === '' || $v === '-1') return 0;
  $n = (float)$v;
  switch (strtolower(substr($v, -1))) { case 'g': $n *= 1024; case 'm': $n *= 1024; case 'k': $n *= 1024; }
  return (int)$n;
}
// 縮圖：大圖掃描檔動輒數 MB，縮到長邊 ANALYZE_MAX_EDGE 再送，辨識效果差異很小
function load_image($path, $edge) {
  $raw = file_get_contents($path);
  if (function_exists('imagecreatefromstring')) {
    // GD 解開影像要用「寬×高×約 5 位元組」的記憶體：先估算，不夠就嘗試調高上限，仍不夠就回明確訊息（否則 PHP 會直接當掉，只看到 500）
    $info = @getimagesizefromstring($raw);
    if ($info) {
      $need = (int)($info[0] * $info[1] * 5) + 48 * 1024 * 1024;
      $limit = php_ini_bytes(ini_get('memory_limit'));
      if ($limit > 0 && $need > $limit) {
        if (function_exists('ini_set')) @ini_set('memory_limit', (string)min($need, 1024 * 1024 * 1024));
        $limit = php_ini_bytes(ini_get('memory_limit'));
      }
      if ($limit > 0 && $need > $limit) {
        out('影像太大（' . $info[0] . '×' . $info[1] . '），伺服器記憶體不足以縮圖。請調高 php.ini 的 memory_limit，或先把掃描檔縮小。', 400);
      }
    }
    $im = @imagecreatefromstring($raw);
    if ($im) {
      $w = imagesx($im); $h = imagesy($im);
      $k = min(1, $edge / max($w, $h));
      if ($k < 1) {
        $scaled = imagescale($im, max(1, (int)round($w * $k)), max(1, (int)round($h * $k)));
        if ($scaled) $im = $scaled;
      }
      ob_start();
      imagejpeg($im, null, 85);
      return ['image/jpeg', ob_get_clean()];
    }
  }
  if (strlen($raw) > 6 * 1024 * 1024) out('影像太大，且伺服器沒有 GD 擴充可縮圖', 400);
  return [image_mime($path) ?? 'image/jpeg', $raw];
}


$article = [
  'type' => 'OBJECT',
  'properties' => [
    'title'       => ['type' => 'STRING'],
    'column_name' => ['type' => 'STRING'],
    'author'      => ['type' => 'STRING'],
    'author_role' => ['type' => 'STRING'],
    'is_ad'       => ['type' => 'BOOLEAN'],
  ],
  'required' => ['title'],
];
// 辨識規則已精簡到只剩欄位定義（2026-12-14）；原本的詳細規則見 git 歷史與 AI辨識規則.txt 的修改紀錄
$rules = "規則：\n"
  . "- column_name 是專欄名稱；author 是作者；author_role 是作者角色；is_ad 是否為廣告。\n"
  . "- 看不到或沒有的欄位留空字串。\n";
$pageRules = "- articles 列出這一頁上的文章標題；沒有就回傳空陣列。\n"
  . "- uncertain 列出你沒有把握的欄位。\n"
  . "- printed_page 是這一頁上印的頁碼，轉成阿拉伯數字；看不到就留空字串。\n";
$edge = $thread ? max(ANALYZE_MAX_EDGE, 2400) : ANALYZE_MAX_EDGE; // 中縫的字很小，線裝書用較高解析度
$parts = [];
if ($mode === 'ocr') {
  // 框選辨識：前端把使用者框選的區域裁成小圖送來，只轉錄裡面的文字，用來填單一欄位
  $fieldNames = ['title' => '主要題名', 'author' => '作者', 'column' => '專欄名稱', 'role' => '作者角色（如「譯」「撰」「編」）'];
  $field = (string)($_POST['field'] ?? 'title');
  if (!isset($fieldNames[$field])) out('field 不正確', 400);
  $raw = base64_decode((string)($_POST['image'] ?? ''), true);
  if ($raw === false || $raw === '' || strlen($raw) > 6 * 1024 * 1024) out('框選的影像無法使用', 400);
  $info = @getimagesizefromstring($raw);
  if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) out('框選的影像格式不正確', 400);
  $schema = ['type' => 'OBJECT', 'properties' => ['text' => ['type' => 'STRING']], 'required' => ['text']];
  $hint = ['title' => '標題文字', 'author' => '作者姓名（有多位用「、」連接；不要包含「撰」「著」「譯」等角色字）', 'column' => '專欄或欄目名稱', 'role' => '作者的角色字（如「譯」「撰」「編」）'][$field];
  $parts[] = ['text' => "這是從一份中文期刊、圖書或古籍掃描影像中框選出來的一小塊區域（可能是直排、繁體、舊字體）。請逐字轉錄區域內的文字，用來填入「" . $fieldNames[$field] . "」欄位，內容應是" . $hint . "。\n"
    . "- 直排文字由右到左、由上到下讀；多行連成一段，不要加空白或換行。\n"
    . "- 使用影像中的原文，保留繁體字與異體字，不要轉成簡體，也不要改寫、補字或加標點。\n"
    . "- 只回傳區域內看得見的文字；看不清楚或沒有文字就回傳空字串，不要猜測。"];
  $parts[] = ['inline_data' => ['mime_type' => image_type_to_mime_type($info[2]), 'data' => base64_encode($raw)]];
} elseif ($mode === 'pageno') {
  // 只找頁碼：用較高解析度（小字不被縮掉），提示專心找頁碼，不分心辨識篇目
  $edge = max($edge, 3200);
  $schema = ['type' => 'OBJECT', 'properties' => ['printed_page' => ['type' => 'STRING'], 'note' => ['type' => 'STRING']], 'required' => ['printed_page']];
  $parts[] = ['text' => "這是一份掃描影像。只找出印在書上的頁碼，轉成阿拉伯數字；看不到就留空字串。整頁影像之後附有邊緣的放大圖。\n"
    . "- note 用一句話寫出你在哪裡看到頁碼，沒有看到就寫「無」。\n"];
} elseif ($mode === 'toc') {
  $article['properties']['page'] = ['type' => 'STRING'];
  $article['properties']['level'] = ['type' => 'INTEGER'];
  $article['required'] = ['title', 'page'];
  $schema = ['type' => 'OBJECT', 'properties' => ['entries' => ['type' => 'ARRAY', 'items' => $article]], 'required' => ['entries']];
  $parts[] = ['text' => "這是一份目錄頁的掃描影像。依閱讀順序列出每一筆篇目。\n"
    . "- page 是目錄上的頁碼，沒有就留空。\n"
    . "- level：頂層篇目為 0，子篇目為 1。\n"
    . "- 若這一頁不是目錄，entries 回傳空陣列。\n" . $rules];
} else {
  $article['properties']['uncertain'] = ['type' => 'ARRAY', 'items' => ['type' => 'STRING', 'enum' => ['title', 'author', 'column_name']]];
  if ($mode === 'page') {
    $schema = ['type' => 'OBJECT', 'properties' => ['articles' => ['type' => 'ARRAY', 'items' => $article], 'printed_page' => ['type' => 'STRING']], 'required' => ['articles']];
    $parts[] = ['text' => "這是一份單頁掃描影像。\n" . $pageRules . $rules];
  } else {
    $edge = min($edge, $thread ? 2400 : 2000); // 多張一起送：頁碼是很小的字，縮太小會讀錯（原本 1600 對大尺寸掃描檔不夠），所以和單頁用同樣的解析度
    $page = ['type' => 'OBJECT', 'properties' => ['index' => ['type' => 'INTEGER'], 'articles' => ['type' => 'ARRAY', 'items' => $article], 'printed_page' => ['type' => 'STRING']], 'required' => ['index', 'articles']];
    $schema = ['type' => 'OBJECT', 'properties' => ['pages' => ['type' => 'ARRAY', 'items' => $page]], 'required' => ['pages']];
    $parts[] = ['text' => '以下是同一期中文期刊連續的 ' . count($labels) . " 張掃描影像，依序編號 1 到 " . count($labels) . "。"
      . "請對每一張影像各回傳 pages 的一筆資料，index 是該影像的編號。\n" . $pageRules . $rules];
  }
}
// 頁碼區域裁切放大：頁碼常是版面邊緣的小字（例如直排「二一」只有三條小橫線），整張縮小後 AI 會把「二」看成兩個「一」。
// 從原圖（不先縮小）切出下緣、上緣兩條橫帶，放大後一併送出。回傳 [mime, bytes] 或 null（沒有 GD、影像太大等就略過）
function load_strip($path, $x0, $x1, $y0, $y1) {
  if (!function_exists('imagecreatefromstring')) return null;
  $raw = file_get_contents($path);
  $info = @getimagesizefromstring($raw);
  if (!$info || $info[0] * $info[1] * 5 > 400 * 1024 * 1024) return null;
  if (php_ini_bytes(ini_get('memory_limit')) > 0 && function_exists('ini_set')) @ini_set('memory_limit', '1024M');
  $im = @imagecreatefromstring($raw);
  if (!$im) return null;
  $w = imagesx($im); $h = imagesy($im);
  $sx = (int)round($w * $x0); $sw = max(1, (int)round($w * ($x1 - $x0)));
  $sy = (int)round($h * $y0); $sh = max(1, (int)round($h * ($y1 - $y0)));
  $k = min(3, 3200 / max($sw, $sh)); // 最多放大 3 倍，長邊不超過 3200 px
  $dw = max(1, (int)round($sw * $k)); $dh = max(1, (int)round($sh * $k));
  $dst = imagecreatetruecolor($dw, $dh);
  imagecopyresampled($dst, $im, 0, 0, $sx, $sy, $dw, $dh, $sw, $sh);
  ob_start(); imagejpeg($dst, null, 90); $out = ob_get_clean();
  return ['image/jpeg', $out];
}
foreach ($labels as $k => $l) {
  $imgPath = require_image($book, $l, $images);
  list($mime, $bytes) = load_image($imgPath, $edge);
  if ($mode === 'batch') $parts[] = ['text' => '第 ' . ($k + 1) . ' 張影像：'];
  $parts[] = ['inline_data' => ['mime_type' => $mime, 'data' => base64_encode($bytes)]];
  if ($mode === 'pageno' && !$thread) {
    foreach ([['下緣（頁腳）', 0, 1, 0.86, 1.0], ['上緣（頁眉）', 0, 1, 0.0, 0.14], ['左側邊緣（下半部）', 0, 0.22, 0.35, 1.0], ['右側邊緣（下半部）', 0.78, 1, 0.35, 1.0]] as $sp) {
      $s = load_strip($imgPath, $sp[1], $sp[2], $sp[3], $sp[4]);
      if ($s) { $parts[] = ['text' => '上面整頁影像的' . $sp[0] . '放大圖：']; $parts[] = ['inline_data' => ['mime_type' => $s[0], 'data' => base64_encode($s[1])]]; }
    }
  }
}

$gen = ['responseMimeType' => 'application/json', 'responseSchema' => $schema, 'temperature' => 0.1, 'thinkingConfig' => ['thinkingLevel' => ($mode === 'pageno' ? 'high' : 'low')]];

// 依序試每個模型：額度用完(429)或模型不可用(404)就換下一個；忙碌(503)等一下重試
$models = (isset($_POST['model']) && in_array($_POST['model'], GEMINI_MODELS, true)) ? [$_POST['model']] : GEMINI_MODELS; // model 參數只能指定清單內的模型（測試與比較用）
$quota = []; $lastErr = '';
$data = null; $usedModel = '';
foreach ($models as $model) {
  $g = $gen;
  for ($try = 0; $try < 3; $try++) {
    list($code, $json, $err) = gemini_call($model, ['contents' => [['parts' => $parts]], 'generationConfig' => $g], $apiKey, 200);
    if ($code === 400 && isset($g['thinkingConfig']) && stripos($json['error']['message'] ?? '', 'think') !== false) { unset($g['thinkingConfig']); continue; }
    if ($code === 503) { sleep(3 * ($try + 1)); continue; }
    break;
  }
  if ($json === null && $err !== '') { $lastErr = '連線 Gemini 失敗：' . $err; break; }
  if ($code === 200) { $data = $json; $usedModel = $model; break; }
  $msg = $json['error']['message'] ?? ('HTTP ' . $code);
  if ($code === 429) { $quota[] = $msg; continue; }
  if ($code === 404) continue;
  $lastErr = 'Gemini 錯誤（' . $model . '）：' . mb_substr($msg, 0, 600);
  if ($code === 503) continue;
  break;
}

if ($data === null) {
  if ($lastErr !== '' && !$quota) out($lastErr, 502);
  if ($quota) {
    $perDay = false; $retry = '';
    foreach ($quota as $q) { if (stripos($q, 'per day') !== false) $perDay = true; if (preg_match('/retry in ([0-9hms\.]+)/i', $q, $m)) $retry = $m[1]; }
    if ($perDay) out('今天的免費額度已用完（已嘗試 ' . count($quota) . ' 個模型），' . ($retry ? '約 ' . preg_replace('/\.\d+s/', 's', $retry) . ' 後恢復。' : '請明天再試。'), 429);
    out('請求太頻繁，請稍後再試。', 429);
  }
  out($lastErr ?: 'Gemini 沒有回應', 502);
}

$text = '';
foreach (($data['candidates'][0]['content']['parts'] ?? []) as $part) {
  if (isset($part['text']) && empty($part['thought'])) $text .= $part['text'];
}
$result = json_decode($text, true);
if (!is_array($result)) out('Gemini 沒有回傳可讀的結果', 502);

$clean = function (&$rows) {}; // 不再對結果套用規則（原本：專欄名稱是刊名的一部分就清空）
if (isset($result['articles'])) $clean($result['articles']);
if ($mode === 'page' && isset($result['articles'])) add_local_cands($result['articles'], image_path($book, $labels[0], $images), $thread, $first);
if (isset($result['entries'])) $clean($result['entries']);
if ($mode === 'ocr') $result['text'] = trim(str_replace(["\r", "\n"], '', (string)($result['text'] ?? '')));
if (isset($result['printed_page'])) $result['printed_page'] = ai_page($result['printed_page']);
if ($mode === 'batch') {
  $byLabel = [];
  foreach (($result['pages'] ?? []) as $p) {
    $i = (int)($p['index'] ?? 0) - 1;
    if (!isset($labels[$i])) continue;
    $a = $p['articles'] ?? [];
    $clean($a);
    $byLabel[$labels[$i]] = ['articles' => $a, 'printed_page' => ai_page($p['printed_page'] ?? ''), 'printed_raw' => (string)($p['printed_page'] ?? '')];
  }
  $kk = 0;
  foreach ($byLabel as $lb => &$pg) { add_local_cands($pg['articles'], image_path($book, $lb, $images), $thread, $first && $kk === 0); $kk++; }
  unset($pg);
  $result = ['pages' => (object)$byLabel];
}
$result['model'] = $usedModel;
out_json($result);
