<?php
// 給 eval/tools/check-numerals.js 用：讀案例（JSON：{"page":["輸入",…],"toc":["輸入",…]}），
// 回傳 PHP 這邊兩個函式各自的結果。只讀不改，不寫任何檔案。
//   page → lib.php 的 normalize_page_one()（印刷頁碼，字串；看不懂和空白都回 ''）
//   toc  → tocLocal.php 的 toc_cn_to_num()（卷期號的中文數字，整數；看不懂回 null）
ini_set('display_errors', 'stderr'); // 警告走 stderr，不混進 stdout 的 JSON，check-numerals.js 才看得到
error_reporting(E_ALL);
require_once __DIR__ . '/../../lib.php';
require_once __DIR__ . '/../../tocLocal.php';

$in = json_decode((string)file_get_contents($argv[1] ?? 'php://stdin'), true);
$out = ['page' => [], 'toc' => [], 'halfwidth' => []];
foreach ($in['halfwidth'] ?? [] as $s) $out['halfwidth'][] = to_halfwidth_digits($s); // lib.php 的全形數字轉半形
foreach ($in['page'] ?? [] as $s) $out['page'][] = normalize_page_one($s);
foreach ($in['toc'] ?? [] as $s) $out['toc'][] = toc_cn_to_num($s);
echo json_encode($out, JSON_UNESCAPED_UNICODE);
