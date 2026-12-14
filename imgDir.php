<?php
// 影像資料來源資料夾（「資料」選單列出的期，都是這個資料夾底下的子資料夾）
//   imgDir.php?action=getdir                         → {dir, default, effective, exists, books}
//   POST action=setdir dir=<完整路徑，空白＝預設 img/>  → 同上
// 「選擇資料夾…」視窗沿用 uploadToc.php?action=pickdir（只回傳選到的路徑，不改期刊目次的設定）。
require_once __DIR__ . '/lib.php';
require_full_app(); // 只開放期刊目次時不能用（config.php 的 APP_MODULES）

function img_dir_info($cfg) {
  $eff = ($cfg !== '' && is_dir($cfg)) ? $cfg : IMG_DIR;
  $books = [];
  if (is_dir($eff)) scan_books($eff, '', $books); // 只算期數，前綴不影響
  return ['dir' => $cfg, 'default' => realpath(IMG_DIR) ?: IMG_DIR, 'effective' => $cfg !== '' ? $cfg : (realpath(IMG_DIR) ?: IMG_DIR),
          'exists' => $cfg === '' ? is_dir(IMG_DIR) : is_dir($cfg), 'books' => count($books)];
}

$action = (string)($_REQUEST['action'] ?? 'getdir');
if ($action === 'getdir') out_json(img_dir_info((string)(read_json_file(img_dir_config(), [])['dir'] ?? '')));
if ($action === 'setdir') {
  require_post();
  $in = trim((string)($_POST['dir'] ?? ''), " \t\r\n\"'"); // 從檔案總管「複製為路徑」貼上會帶雙引號
  if ($in === '') { write_json_file(img_dir_config(), []); out_json(img_dir_info('')); }
  if (strpos($in, "\0") !== false || !preg_match('#^([A-Za-z]:[\\\\/]|\\\\\\\\|/)#', $in)) out('請輸入完整路徑（例如 D:\\掃描\\期刊）', 400);
  $real = realpath($in);
  if ($real === false || !is_dir($real)) out('找不到這個資料夾：' . $in . '（請確認路徑，而且要在執行本系統的這台電腦上）', 400);
  write_json_file(img_dir_config(), ['dir' => $real]);
  out_json(img_dir_info($real));
}
out('不認得的動作', 400);
