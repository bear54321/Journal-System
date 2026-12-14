<?php
// 雜誌編目
//   action=get             → 回傳該期的編目 JSON（沒有時 {}）
//   meta=<JSON>            → 儲存，只收下方欄位
require_once __DIR__ . '/lib.php';
require_full_app(); // 只開放期刊目次時不能用（config.php 的 APP_MODULES）

const META_FIELDS = [
  '刊名', '報刊名第一字', '報刊第一字筆畫', '關鍵詞主題', '專刊名稱', '刊期', '出版者', '出版地',
  '卷號', '西元出版日期(完整)', '出版年', '出版月', '出版日', '條碼號', '語言', '典藏單位', '主題展',
  '目錄顯示', '數位物件前台開放權限', '數位物件開放限制', '前台可否下載', '是否製作浮水印', '線裝書', '資料類型',
];

require_post();
$book = get_book();
$path = book_file($book, 'meta');

if (($_POST['action'] ?? '') === 'get') {
  $meta = read_json_file($path, []);
  out($meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : '{}');
}

$in = read_json_post('meta');

// 西元出版日期(完整)：只收 YYYY-MM-DD（空白可以）
$date = trim((string)($in['西元出版日期(完整)'] ?? ''));
if ($date !== '' && !(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $dm) && checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1])))
  out('西元出版日期請填成 YYYY-MM-DD，例如 1954-07-15', 400);

$meta = [];
foreach (META_FIELDS as $field) {
  if (!isset($in[$field]) || !is_scalar($in[$field])) continue;
  // 前端會把內容當 HTML 插入：clean_text() 把 < > 換成全形
  $meta[$field] = clean_text(trim((string)$in[$field]));
}

with_lock(book_dir(DATA_DIR, $book), function () use ($path, $meta) {
  write_json_file($path, $meta);
});
out('ok');
