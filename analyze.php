<?php
if (function_exists('ini_set')) @ini_set('memory_limit', '512M'); // 大尺寸掃描檔（數千萬像素）縮圖時需要較多記憶體
// 用 Gemini 辨識影像，回傳篇目草稿（不會寫入任何資料，是否採用由使用者在前端決定）
//   mode=page  + page=<影像編號>             → {"articles":[{title,column_name,author,author_role,is_ad,uncertain}]}
//   mode=toc   + page=<影像編號>             → {"entries":[{title,column_name,author,author_role,is_ad,page,level}]}
//   mode=batch + pages=<JSON 影像編號陣列>   → {"pages":{"<影像編號>":{"articles":[...]}}}（一次請求處理多頁，節省免費額度）
// 回傳都會附 "model"：實際使用的模型。免費額度用完（429）時依序改用 GEMINI_MODELS 裡的下一個模型。
require_once __DIR__ . '/lib.php';

require_post();
if (($_POST['mode'] ?? '') !== 'ocr') require_full_app(); // 只開放期刊目次時，只留框選辨識（期刊目次頁也用）
set_time_limit(300); // Gemini 回應可能要數十秒，預設的 30 秒會被 PHP 中斷

// 框選辨識（本機 OCR）：把裁好的小圖轉給本機 OCR 服務（ocr/server.py），不需要 Gemini 金鑰，也不耗 API 額度
if (($_POST['mode'] ?? '') === 'ocr') { // 框選辨識一律走本機 OCR
  require_curl();
  $raw = base64_decode((string)($_POST['image'] ?? ''), true);
  if ($raw === false || $raw === '' || strlen($raw) > 6 * 1024 * 1024) out('框選的影像無法使用', 400);
  $j = ocr_call('/ocr', $raw, 90); // 服務剛啟動時模型還在載入：ocr_call 會連不上就等一下再試
  out_json(['text' => trim(str_replace(["\r", "\n"], '', (string)($j['text'] ?? ''))), 'model' => OCR_LOCAL_LABEL]);
}

// ---- 區塊模式（blocks=1）：前端先用 ocrBlocks.php 把頁面切成區塊（Chandra，存在 data/<期>/fulltext/），這裡只讀那份結果 ----
$blockMode = (($_POST['blocks'] ?? '') === '1') && in_array($_POST['mode'] ?? 'page', ['page', 'batch'], true);
function page_blocks($book, $label) { // 依閱讀順序排好的區塊；沒有分割結果就回錯誤
  $j = read_json_file(fulltext_file($book, $label), null);
  if (!is_array($j) || !isset($j['blocks'])) out('這一頁還沒有區塊分割的結果，請重新分析一次（會先做區塊分割）', 400);
  $b = $j['blocks']; usort($b, function ($x, $y) { return (int)$x['order'] - (int)$y['order']; });
  return $b;
}
function block_text($b) { // 區塊文字接成一行：去掉換行、漢字之間的空白（直排標題常被輸出成「女 婦 華 中」）、Markdown 標題的 #
  $t = preg_replace('/^#+\s*/u', '', trim(str_replace(["\r", "\n"], ' ', (string)($b['text'] ?? ''))));
  return trim(preg_replace('/(?<=\p{Han})\s+(?=\p{Han})/u', '', $t));
}
function split_role($t) { // 「某某著」→ [某某, 著]
  return preg_match('/^(.{2,10}?)(撰述|編譯|口述|筆述|著|撰|譯|述|編|輯|纂)$/u', $t, $m) ? [$m[1], $m[2]] : [$t, ''];
}
function blocks_page_no($texts) { // 頁碼：區塊文字裡的數字（「( 9 )」→ 9）；有多個取最小
  return ai_page(implode(' ', $texts));
}
// 目錄頁：主要題名一律寫成「《刊名》卷期目錄」（例如《三台文史資料選輯》一至八期目錄、《軍中文藝》第二期目錄）
// 判斷：有 25 字以內、含「目錄／目次」的標題、頁眉或短文字區塊（Gemini 模式另外由 Gemini 回答 is_toc）。
// 卷期：先找那個目錄標題區塊，再找其他短區塊裡的「第二期」「一至八期」「第三卷第六期」；刊名：載體編目的刊名，沒填就用目錄標題去掉卷期與「目錄」後剩下的字
const TOC_NUM = '[〇零一二三四五六七八九十百千0-9０-９]+';
function toc_issue_text($t) {
  $n = TOC_NUM; $r = "(?:第\s*)?{$n}(?:\s*[至到~～\-－]\s*(?:第\s*)?{$n})?";
  return preg_match("/(?:{$r}\s*卷\s*)?{$r}\s*[期號]|{$r}\s*卷/u", (string)$t, $m) ? preg_replace('/\s+/u', '', $m[0]) : '';
}
function toc_page_title($blocks, $journal, $force = false) {
  $head = null; $short = [];
  foreach ($blocks as $b) {
    $t = block_text($b); $l = (string)($b['label'] ?? '');
    if ($t === '' || mb_strlen($t) > 25 || !in_array($l, ['Section-Header', 'Title', 'Page-Header', 'Text'], true)) continue;
    $short[] = $t;
    if ($head === null && preg_match('/目\s*[錄録录次]/u', $t)) $head = $t;
  }
  if ($head === null && !$force) return '';
  $issue = $head !== null ? toc_issue_text($head) : '';
  if ($issue === '') foreach ($short as $t) if (($issue = toc_issue_text($t)) !== '') break;
  $journal = trim(str_replace(['《', '》'], '', (string)$journal));
  if ($journal === '' && $head !== null) {
    $rest = trim(str_replace(['《', '》', $issue], '', preg_replace('/目\s*[錄録录次]/u', '', $head)));
    if (mb_strlen($rest) >= 2 && mb_strlen($rest) <= 20) $journal = $rest;
  }
  return ($journal !== '' ? '《' . $journal . '》' : '') . $issue . '目錄';
}
function toc_article($title) { return ['title' => $title, 'column_name' => '', 'author' => '', 'author_role' => '', 'is_ad' => false, 'uncertain' => [], 'alts' => [], 'diff' => []]; }
function book_journal($book) { $m = read_json_file(book_file($book, 'meta'), []); return (string)($m['刊名'] ?? ''); }

// 本機 OCR 的區塊模式：Chandra 標為「標題」的區塊當題名，頁眉／頁腳裡的數字當頁碼（不再另外辨識）
function blocks_local($blocks, $journal = '') {
  $arts = []; $pg = [];
  $tocTitle = toc_page_title($blocks, $journal);
  foreach ($blocks as $b) {
    $t = block_text($b); $l = (string)($b['label'] ?? '');
    if ($l === 'Section-Header' && mb_strlen($t) >= 2 && mb_strlen($t) <= 60) $arts[] = ['title' => $t, 'column_name' => '', 'author' => '', 'author_role' => '', 'is_ad' => false, 'uncertain' => [], 'alts' => [], 'diff' => []];
    if (($l === 'Page-Header' || $l === 'Page-Footer') && ai_page($t) !== '') $pg[] = $t;
  }
  $p = blocks_page_no($pg);
  if ($tocTitle !== '') $arts = [toc_article($tocTitle)]; // 目錄頁：目錄裡的欄目、篇名都不當這一頁的題名
  return ['articles' => $arts, 'printed_page' => $p, 'printed_raw' => implode('、', $pg)];
}

// 期刊資訊（mode=meta）：辨識一張影像（通常是封面），回傳載體編目欄位的草稿。只填影像上印出來的；結果由前端填入表單，人工核對後才存檔
const META_AI_KEYS = ['刊名', '刊期', '出版者', '出版地', '卷號', '西元出版日期(完整)'];
// 本機 OCR：用區塊分割的結果（前端先呼叫 ocrBlocks.php）。刊名＝面積最大的標題區塊（沒有標題區塊就用 20 字以內面積最大的文字區塊）；
// 出版者＝以「印行／出版／發行／編印」結尾的區塊（去掉這兩個字）。其他欄位本機不判斷
function meta_local($blocks) {
  $res = array_fill_keys(META_AI_KEYS, '');
  $area = function ($b) { $bb = (array)($b['bbox'] ?? [0, 0, 0, 0]); return max(0, $bb[2] - $bb[0]) * max(0, $bb[3] - $bb[1]); };
  $best = null; $bestText = null;
  foreach ($blocks as $b) {
    $t = block_text($b); $l = (string)($b['label'] ?? ''); if ($t === '') continue;
    if (in_array($l, ['Section-Header', 'Title'], true) && mb_strlen($t) <= 30 && ($best === null || $area($b) > $area($best))) $best = $b;
    if (in_array($l, ['Text', 'Section-Header', 'Title'], true) && mb_strlen($t) <= 20 && ($bestText === null || $area($b) > $area($bestText))) $bestText = $b;
    if ($res['出版者'] === '' && preg_match('/^(.{2,30}?)(印行|出版|發行|編印)$/u', $t, $m)) $res['出版者'] = $m[1];
  }
  $pick = $best ?: $bestText;
  if ($pick) $res['刊名'] = block_text($pick);
  return $res;
}

// 整頁分析（本機 OCR）：mode=page / batch + engine=local。用 ocr/server.py 的規則式分析，不需要 Gemini 金鑰
if (($_POST['engine'] ?? '') === 'local' && ($_POST['mode'] ?? '') === 'meta') {
  $mbook = get_book(); $ml = (string)($_POST['page'] ?? '');
  require_image($mbook, $ml, list_images($mbook));
  out_json(meta_local(page_blocks($mbook, $ml)) + ['model' => OCR_LOCAL_LABEL]);
}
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
    if ($blockMode) { require_image($lbook, $l, $limgs); $lout[$l] = blocks_local(page_blocks($lbook, $l), book_journal($lbook)); continue; }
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
$mode = in_array($_POST['mode'] ?? '', ['toc', 'batch', 'ocr', 'pageno', 'meta'], true) ? $_POST['mode'] : 'page'; // pageno：只重新辨識頁碼（頁碼不連續的頁自動重辨用）
if ($mode !== 'ocr' && $mode !== 'meta') ensure_initial($book); // 第一次 AI 分析前，先記下這一期的最初狀態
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
} elseif ($mode === 'meta') {
  $str = ['type' => 'STRING'];
  $schema = ['type' => 'OBJECT', 'properties' => array_fill_keys(META_AI_KEYS, $str), 'required' => META_AI_KEYS];
  $parts[] = ['text' => "這是一份期刊的封面或版權頁掃描影像。請讀出下列資料，只填影像上實際印出來的內容；看不到就回空字串，不要推測：\n"
    . "- 刊名：期刊名稱。\n"
    . "- 刊期：出版頻率（如「月刊」「半月刊」「季刊」），影像上有印才填。\n"
    . "- 出版者：出版或印行單位，去掉「印行」「出版」「發行」等字（例如「國防部總政治部印行」填「國防部總政治部」）。\n"
    . "- 出版地：出版地點，影像上有印才填。\n"
    . "- 卷號：卷期，照影像上印的寫（例如「第三卷第六期」「2」）。\n"
    . "- 西元出版日期(完整)：出版日期，寫成西元 YYYY-MM-DD（例如 1954-07-15）；年、月、日缺任何一項就回空字串。民國 N 年 = 西元 N+1911 年。\n"];
} elseif ($blockMode) {
  // 區塊模式：文字一律用 OCR 區塊的結果，Gemini 只負責「哪個區塊是題名／作者／專欄／頁碼」
  $ints = ['type' => 'ARRAY', 'items' => ['type' => 'INTEGER']];
  $article = ['type' => 'OBJECT', 'properties' => ['title_blocks' => $ints, 'author_blocks' => $ints, 'column_blocks' => $ints, 'is_ad' => ['type' => 'BOOLEAN']], 'required' => ['title_blocks']];
  $blockRules = "影像後面附有 OCR 把這一頁切出的區塊清單（#編號、類型、位置百分比、文字）。文字已經辨識好，你只要歸類，不要自己辨識、改寫或補字：\n"
    . "- articles：這一頁上開頭的每一篇文章。title_blocks 填題名所在的區塊編號（題名跨多個區塊就依閱讀順序列出），author_blocks 填作者的區塊編號，column_blocks 填專欄名稱的區塊編號，沒有就給空陣列；is_ad 是否為廣告。沒有文章標題就回傳空陣列。\n"
    . "- page_blocks：印在這一頁上的頁碼所在的區塊編號；沒有就給空陣列。\n"
    . "- is_toc：這一頁是不是這本刊物的目錄（目次）頁。是的話 articles 給空陣列即可。\n";
  if ($mode === 'page') {
    $schema = ['type' => 'OBJECT', 'properties' => ['articles' => ['type' => 'ARRAY', 'items' => $article], 'page_blocks' => $ints, 'is_toc' => ['type' => 'BOOLEAN']], 'required' => ['articles', 'page_blocks', 'is_toc']];
    $parts[] = ['text' => "這是一份單頁掃描影像。\n" . $blockRules];
  } else {
    $page = ['type' => 'OBJECT', 'properties' => ['index' => ['type' => 'INTEGER'], 'articles' => ['type' => 'ARRAY', 'items' => $article], 'page_blocks' => $ints, 'is_toc' => ['type' => 'BOOLEAN']], 'required' => ['index', 'articles', 'page_blocks', 'is_toc']];
    $schema = ['type' => 'OBJECT', 'properties' => ['pages' => ['type' => 'ARRAY', 'items' => $page]], 'required' => ['pages']];
    $parts[] = ['text' => '以下是同一期連續的 ' . count($labels) . " 張掃描影像，依序編號 1 到 " . count($labels) . "，每張影像後面是它自己的區塊清單。請對每一張影像各回傳 pages 的一筆資料，index 是該影像的編號。\n" . $blockRules];
  }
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
$pageBlocks = [];
foreach ($labels as $k => $l) {
  $imgPath = require_image($book, $l, $images);
  list($mime, $bytes) = load_image($imgPath, $edge);
  if ($mode === 'batch') $parts[] = ['text' => '第 ' . ($k + 1) . ' 張影像：'];
  $parts[] = ['inline_data' => ['mime_type' => $mime, 'data' => base64_encode($bytes)]];
  if ($blockMode) {
    $fj = read_json_file(fulltext_file($book, $l), null);
    $W = max(1, (int)($fj['width'] ?? 1)); $H = max(1, (int)($fj['height'] ?? 1));
    $pageBlocks[$l] = page_blocks($book, $l);
    $lines = [];
    foreach ($pageBlocks[$l] as $b) {
      $bb = (array)($b['bbox'] ?? [0, 0, 0, 0]); $pc = function ($v, $d) { return (int)round($v / $d * 100); };
      $lines[] = '#' . (int)$b['order'] . ' [' . (string)($b['label'] ?? '') . '] (' . $pc($bb[0], $W) . '%,' . $pc($bb[1], $H) . '%)-(' . $pc($bb[2], $W) . '%,' . $pc($bb[3], $H) . '%)：' . mb_substr(block_text($b), 0, 120);
    }
    $parts[] = ['text' => ($mode === 'batch' ? '第 ' . ($k + 1) . ' 張影像的' : '') . "區塊清單：\n" . ($lines ? implode("\n", $lines) : '（沒有區塊）')];
  }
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

if ($mode === 'meta') {
  $out = [];
  foreach (META_AI_KEYS as $k) $out[$k] = clean_text(trim((string)($result[$k] ?? '')));
  $out['model'] = $usedModel; out_json($out);
}

// 區塊模式：把 Gemini 給的區塊編號換成區塊文字，整理成和一般模式相同的格式
if ($blockMode) {
  $journal = book_journal($book);
  $toPage = function ($p, $blocks) use ($journal) {
    $byNo = []; foreach ($blocks as $b) $byNo[(int)$b['order']] = block_text($b);
    $pick = function ($nos) use ($byNo) { $o = []; foreach ((array)$nos as $n) if (isset($byNo[(int)$n]) && $byNo[(int)$n] !== '') $o[] = $byNo[(int)$n]; return $o; };
    $arts = [];
    foreach ((array)($p['articles'] ?? []) as $a) {
      $title = implode('', $pick($a['title_blocks'] ?? []));
      if ($title === '') continue;
      $auth = $pick($a['author_blocks'] ?? []); $role = '';
      if (count($auth) === 1) list($auth[0], $role) = split_role($auth[0]);
      $arts[] = ['title' => $title, 'column_name' => implode('、', $pick($a['column_blocks'] ?? [])), 'author' => implode('、', $auth), 'author_role' => $role, 'is_ad' => !empty($a['is_ad']), 'uncertain' => []];
    }
    $pg = $pick($p['page_blocks'] ?? []);
    $tocTitle = toc_page_title($blocks, $journal, !empty($p['is_toc'])); // Gemini 說是目錄頁，或區塊裡有「目錄」標題
    if ($tocTitle !== '') $arts = [toc_article($tocTitle)];
    return ['articles' => $arts, 'printed_page' => blocks_page_no($pg), 'printed_raw' => implode('、', $pg)];
  };
  if ($mode === 'page') { $r = $toPage($result, $pageBlocks[$labels[0]]); unset($r['printed_raw']); $r['model'] = $usedModel; out_json($r); }
  $byLabel = [];
  foreach (($result['pages'] ?? []) as $p) {
    $i = (int)($p['index'] ?? 0) - 1;
    if (isset($labels[$i])) $byLabel[$labels[$i]] = $toPage($p, $pageBlocks[$labels[$i]]);
  }
  out_json(['pages' => (object)$byLabel, 'model' => $usedModel]);
}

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
