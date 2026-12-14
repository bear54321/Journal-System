<?php
// 取得某期的逐頁核對資料：{"<影像編號>":{own,title,column,author,role,ad,ok,unsure,more,ai}}；沒有時回傳 {}
require_once __DIR__ . '/lib.php';
require_full_app(); // 只開放期刊目次時不能用（config.php 的 APP_MODULES）

$book = get_book();
$data = read_json_file(book_file($book, 'pagerec'), []);
out($data ? json_encode($data, JSON_UNESCAPED_UNICODE) : '{}');
