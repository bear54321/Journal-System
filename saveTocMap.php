<?php
// 儲存某期的「目錄對照」：saveTocMap.php  book=<期刊>  data=<JSON 陣列：[{tocPage, section, title}]>
require_once __DIR__ . '/lib.php';
require_full_app(); // 只開放期刊目次時不能用（config.php 的 APP_MODULES）

require_post();
$book = get_book();
$in = read_json_post('data', 3000);

function clean_str($v) { return mb_substr(clean_text($v), 0, 200); }
$out = [];
foreach ($in as $e) {
  if (!is_array($e)) continue;
  $title = clean_str($e['title'] ?? ''); $section = clean_str($e['section'] ?? '');
  if ($title === '' || $section === '') continue;
  $out[] = ['tocPage' => clean_str($e['tocPage'] ?? ''), 'section' => $section, 'title' => $title];
}
$dir = book_dir(DATA_DIR, $book);
with_lock($dir, function () use ($book, $dir, $out) { write_json_file(book_file($book, 'tocmap'), $out); });
out('ok');
