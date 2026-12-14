<?php
// 取得影像：giveimg.php?b=<期刊>&p=<影像編號>
require_once __DIR__ . '/lib.php';
require_full_app(); // 只開放期刊目次時不能用（config.php 的 APP_MODULES）

$book = get_book('b');
$page = isset($_GET['p']) ? (string)$_GET['p'] : '';

// 只認 list_images 掃到的檔名，使用者輸入不會直接組成路徑
$images = list_images($book);
$file = image_path($book, $page, $images);
if ($file === null && is_file(IMG_PLACEHOLDER)) $file = IMG_PLACEHOLDER;
if ($file === null) out('找不到影像', 404);

header('Content-Type: ' . (image_mime($file) ?? 'application/octet-stream'));
header('Content-Length: ' . filesize($file));
header('Cache-Control: private, max-age=3600');
readfile($file);
