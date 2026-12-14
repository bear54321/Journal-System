<?php
// 全文分析：把某一頁影像交給 OCR 服務，取得「區塊（標籤、座標、文字）」。結果快取在 data/<期>/fulltext/<影像編號>.json，
// 同一頁再看時不用重跑（Chandra 每頁約 30 秒以上）。
//   action=get   book, page, force=0|1, tiles=1|2 → {"width","height","blocks":[{"order","label","text","bbox":[x0,y0,x1,y1]}],"model","seconds","tiles","cached","saved_at"}
//   action=list  book                              → {"pages":{"<影像編號>":{"blocks":N,"model":"…","tiles":1|2,"saved_at":"…"}}}
//   action=cached book, pages=<JSON 影像編號陣列>   → {"pages":{"<影像編號>":{"blocks":[…]}}}（匯出整期全文用）
//   action=delete book, page, order=N              → 從快取刪掉編號 N 的區塊（逐頁核對的「刪除區塊」），回傳 {"blocks":剩下的數量}；其他區塊編號不變
// tiles=2（分段辨識）：把影像在中間偏空白的位置切成上、下兩段（切縫兩側各多留一點重疊），各自辨識，再把座標換回整頁並合併。
//   用在上下兩層排版、整頁辨識時座標會跑掉的頁面；重疊區重複的區塊只留一個。
// OCR 服務是 OCR_LOCAL_URL：優先用 /blocks（ocr/chandra_server.py，Chandra 的區塊與座標）；
// 服務沒有 /blocks（例如 Tesseract 的 ocr/server.py）時退回 /ocr 的文字框，每個文字框當一個區塊（標籤一律是 Text）。
require_once __DIR__ . '/lib.php';
require_full_app(); // 只開放期刊目次時不能用（config.php 的 APP_MODULES）
require_once __DIR__ . '/ocrCut.php';
require_once __DIR__ . '/ocrRefine.php';

@ini_set('memory_limit', '1024M'); // 大尺寸掃描檔（數千萬像素）切段時需要較多記憶體
require_post();
set_time_limit(600);
$book = get_book();
$dir = fulltext_dir($book);
$action = (string)($_POST['action'] ?? 'get');

function ft_cache_path($dir, $label) { return $dir . DIRECTORY_SEPARATOR . rawurlencode($label) . '.json'; }

if ($action === 'list') {
  $pages = [];
  if (is_dir($dir)) {
    foreach (scandir($dir) as $f) {
      if (!preg_match('/^(.+)\.json$/', $f, $m)) continue;
      $j = read_json_file($dir . DIRECTORY_SEPARATOR . $f, null);
      if (!is_array($j)) continue;
      $pages[rawurldecode($m[1])] = ['blocks' => count($j['blocks'] ?? []), 'model' => (string)($j['model'] ?? ''), 'tiles' => (int)($j['tiles'] ?? 1), 'saved_at' => (string)($j['saved_at'] ?? '')];
    }
  }
  out_json(['pages' => (object)$pages]);
}
if ($action === 'cached') {
  $labels = json_decode((string)($_POST['pages'] ?? ''), true);
  if (!is_array($labels) || count($labels) > 2000) out('pages 格式不正確', 400);
  $res = [];
  foreach ($labels as $l) {
    $l = (string)$l;
    $j = is_file(ft_cache_path($dir, $l)) ? read_json_file(ft_cache_path($dir, $l), null) : null;
    if (is_array($j)) $res[$l] = ['blocks' => $j['blocks'] ?? []];
  }
  out_json(['pages' => (object)$res]);
}
if ($action === 'delete') {
  $label = (string)($_POST['page'] ?? '');
  $order = (int)($_POST['order'] ?? 0);
  $cache = ft_cache_path($dir, $label);
  if ($label === '' || $order <= 0) out('要刪除哪一個區塊沒有說清楚（缺少影像編號或區塊編號）', 400);
  if (!is_file($cache)) out('這一頁還沒有區塊分割的結果，無法刪除區塊', 404);
  $left = with_lock($dir, function () use ($cache, $order) {
    $j = read_json_file($cache, null);
    if (!is_array($j) || !isset($j['blocks'])) out('這一頁的區塊資料讀不到，請重新分析這一頁', 500);
    $n = count($j['blocks']);
    $j['blocks'] = array_values(array_filter($j['blocks'], function ($b) use ($order) { return (int)($b['order'] ?? 0) !== $order; }));
    if (count($j['blocks']) === $n) out('找不到這個區塊（可能已經刪除了），請重新整理畫面', 404);
    $j['deleted'] = (int)($j['deleted'] ?? 0) + 1;
    write_json_file($cache, $j);
    return count($j['blocks']);
  });
  out_json(['blocks' => $left]);
}
if ($action !== 'get') out('不支援的操作', 400);
require_curl();

$label = (string)($_POST['page'] ?? '');
$tiles = (($_POST['tiles'] ?? '1') === '2') ? 2 : 1;
$imgs = list_images($book);
require_image($book, $label, $imgs);
$cache = ft_cache_path($dir, $label);
if (($_POST['force'] ?? '') !== '1' && is_file($cache)) {
  $j = read_json_file($cache, null);
  if (is_array($j) && isset($j['blocks'])) {
    if (!isset($j['refined'])) { // 舊的快取：補做一次「框太小」的修正（不用重跑 OCR），存回去
      $raw = @file_get_contents(require_image($book, $label, $imgs));
      if ($raw !== false && $raw !== '') {
        ft_trim_loops($j['blocks']);
        $j['refined_count'] = ft_refine($j['blocks'], $raw, (int)$j['width'], (int)$j['height']); $j['refined'] = 1;
        with_lock($dir, function () use ($cache, $j) { write_json_file($cache, $j); });
      }
    }
    $j['cached'] = true; $j['tiles'] = (int)($j['tiles'] ?? 1); out_json($j);
  }
}

$bytes = read_image($book, $label, $imgs);

// 辨識一張影像（整頁或一段）：回傳 ['width','height','blocks','seconds']，座標是這張影像自己的像素
function ft_blocks_for($bytes) {
  $size = @getimagesizefromstring($bytes);
  $started = microtime(true);
  list($resp, $code) = ocr_post('/blocks', $bytes, 300, 3);
  if ($resp === false || $code === 0) out('OCR 服務沒有啟動：Chandra 請確認主機服務與 SSH 隧道都在執行（見 ocr/deploy/README.txt）；本機 OCR 請用 start.bat 啟動系統。', 502);
  $blocks = []; $width = $size ? (int)$size[0] : 0; $height = $size ? (int)$size[1] : 0; $secs = 0;
  if ($code === 200) {
    $j = json_decode($resp, true);
    if (!is_array($j) || !isset($j['blocks'])) out('OCR 回應格式不正確', 502);
    $width = (int)($j['width'] ?? $width); $height = (int)($j['height'] ?? $height); $secs = (float)($j['seconds'] ?? 0);
    foreach ($j['blocks'] as $i => $b) {
      $bb = array_map('intval', (array)($b['bbox'] ?? [0, 0, 0, 0]));
      if (count($bb) !== 4) continue;
      $blocks[] = ['order' => (int)($b['order'] ?? ($i + 1)), 'label' => (string)($b['label'] ?? 'Text'), 'text' => (string)($b['text'] ?? ''), 'bbox' => $bb];
    }
  } else { // 沒有 /blocks：退回 /ocr 的文字框（Tesseract 版會在圖外補 24px 白邊，座標要減回來）
    list($resp, $code) = ocr_post('/ocr', $bytes, 180, 3);
    $j = json_decode((string)$resp, true);
    if ($code !== 200 || !is_array($j)) out('OCR 失敗：' . mb_substr((string)($j['error'] ?? $resp), 0, 200), 502);
    $pad = 24; $n = 0;
    foreach (($j['items'] ?? []) as $it) {
      $t = trim((string)($it['text'] ?? ''));
      if ($t === '') continue;
      $x = (float)($it['x'] ?? 0) - $pad; $y = (float)($it['y'] ?? 0) - $pad; $w = (float)($it['w'] ?? 0); $h = (float)($it['h'] ?? 0);
      $blocks[] = ['order' => ++$n, 'label' => 'Text', 'text' => $t, 'bbox' => [max(0, (int)round($x)), max(0, (int)round($y)), (int)round($x + $w), (int)round($y + $h)]];
    }
  }
  if ($width <= 0 || $height <= 0) out('讀不到影像尺寸', 500);
  return ['width' => $width, 'height' => $height, 'blocks' => $blocks, 'seconds' => $secs > 0 ? $secs : round(microtime(true) - $started, 2)];
}

// 切縫位置與 ft_area：見 ocrCut.php
function ft_overlap_ratio($a, $b) { // 交集 ÷ 較小的那個框
  $w = min($a[2], $b[2]) - max($a[0], $b[0]); $h = min($a[3], $b[3]) - max($a[1], $b[1]);
  if ($w <= 0 || $h <= 0) return 0;
  $m = min(ft_area($a), ft_area($b));
  return $m > 0 ? ($w * $h) / $m : 0;
}

// 分段辨識：上下兩段各辨識一次，座標換回整頁，重疊區重複的區塊只留文字較多的那個
function ft_split_blocks($bytes) {
  if (!function_exists('imagecreatefromstring') || !function_exists('imagecrop')) out('PHP 沒有啟用 gd 擴充，無法分段辨識', 500);
  $im = @imagecreatefromstring($bytes);
  if (!$im) out('無法解讀影像，不能分段辨識', 500);
  $W = imagesx($im); $H = imagesy($im);
  $cut = ft_find_cut($im, $W, $H);
  $ov = max(24, (int)round($H * 0.02));
  $spans = [[0, min($H, $cut + $ov)], [max(0, $cut - $ov), $H]];
  $merged = []; $secs = 0;
  foreach ($spans as $t => $sp) {
    $crop = imagecrop($im, ['x' => 0, 'y' => $sp[0], 'width' => $W, 'height' => $sp[1] - $sp[0]]);
    if (!$crop) out('切割影像失敗', 500);
    ob_start(); imagejpeg($crop, null, 92); $jpg = ob_get_clean(); imagedestroy($crop);
    $r = ft_blocks_for($jpg); $secs += $r['seconds'];
    foreach ($r['blocks'] as $b) {
      $b['bbox'][1] += $sp[0]; $b['bbox'][3] += $sp[0]; $b['tile'] = $t + 1;
      $dup = null;
      if ($t === 1) foreach ($merged as $k => $m) if (ft_overlap_ratio($m['bbox'], $b['bbox']) > 0.5) { $dup = $k; break; }
      if ($dup === null) { $merged[] = $b; continue; }
      if (mb_strlen($b['text']) > mb_strlen($merged[$dup]['text'])) $merged[$dup] = $b; // 重疊區：留文字較多的
    }
  }
  imagedestroy($im);
  foreach ($merged as $i => &$b) $b['order'] = $i + 1; // 依「上段、下段」的順序重新編號
  unset($b);
  return ['width' => $W, 'height' => $H, 'blocks' => array_values($merged), 'seconds' => round($secs, 2), 'cut' => $cut];
}

$r = $tiles === 2 ? ft_split_blocks($bytes) : ft_blocks_for($bytes);
ft_trim_loops($r['blocks']); // 模型卡住、同一句重複上千次時只留一份
$refined = ft_refine($r['blocks'], $bytes, $r['width'], $r['height']); // 框明顯太小的區塊，依墨跡把框擴大（見 ocrRefine.php）
$result = ['page' => $label, 'width' => $r['width'], 'height' => $r['height'], 'blocks' => $r['blocks'], 'model' => OCR_LOCAL_LABEL, 'seconds' => $r['seconds'], 'tiles' => $tiles, 'refined' => 1, 'refined_count' => $refined, 'saved_at' => date('c')];
if (isset($r['cut'])) $result['cut'] = $r['cut'];
with_lock($dir, function () use ($cache, $result) { write_json_file($cache, $result); });
$result['cached'] = false;
out_json($result);
