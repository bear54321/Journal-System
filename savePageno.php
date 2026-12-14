<?php
// 儲存印刷頁碼（給「修改頁碼」頁面用，原本的 page_work 不在 base.js 裡，這支是補上的）
//   book + page + pageno         → 改一張
//   book + data（JSON：{"<影像編號>":"<印刷頁碼>"}） → 一次改多張
require_once __DIR__ . '/lib.php';
require_full_app(); // 只開放期刊目次時不能用（config.php 的 APP_MODULES）

require_post();
$book = get_book();
$images = list_images($book);

$changes = [];
if (isset($_POST['data'])) {
  $changes = read_json_post('data');
} elseif (isset($_POST['page'])) {
  $changes[(string)$_POST['page']] = isset($_POST['pageno']) ? (string)$_POST['pageno'] : '';
} else {
  out('缺少參數：要有 page 與 pageno，或 data', 400);
}

$dir = book_dir(DATA_DIR, $book);
with_lock($dir, function () use ($dir, $book, $images, $changes) {
  $path = book_file($book, 'pageno');
  $map = read_json_file($path, []);
  $order = array_flip(array_map('strval', array_keys($images)));
  foreach ($changes as $img => $pno) {
    $img = (string)$img;
    if (!isset($order[$img])) out('找不到影像：' . $img, 400);
    $pno = trim(clean_text($pno));
    if ($pno === '') unset($map[$img]);
    else $map[$img] = [$img, $book, $order[$img] + 1, $pno];
  }
  write_json_file($path, $map);
});
out('ok');
