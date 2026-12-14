<?php
// 取得某期的「目錄對照」（欄目標題 ↔ 篇名，由目錄頁分析而來，用來校正逐頁核對的欄目標題）；沒有時回傳 []
require_once __DIR__ . '/lib.php';
require_full_app(); // 只開放期刊目次時不能用（config.php 的 APP_MODULES）

$book = get_book();
$data = read_json_file(book_file($book, 'tocmap'), []);
out($data ? json_encode(array_values($data), JSON_UNESCAPED_UNICODE) : '[]');
