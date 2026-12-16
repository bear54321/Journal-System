<?php
// 期刊目次「新到狀態交接」的新舊判斷：把 eval/sample/toc_order_cases.json 每個案例跑過 tocsite.php 的 toc_issue_older()。
// 擋的錯：比較順序寫錯（曾經先比期再比月，新卷第1期被當成比上一卷第4期舊，前一期的「新」沒被改掉）。
// 也確認 uploadToc.php 用的是這個函式，沒有另外自己寫一份比較。由 eval/tools/check-all.js 呼叫；全部通過 exit 0。
ini_set('display_errors', 'stderr');
error_reporting(E_ALL);
require_once __DIR__ . '/../../tocsite.php';

$root = __DIR__ . '/../..';
$cases = json_decode((string)file_get_contents($root . '/eval/sample/toc_order_cases.json'), true);
if (!is_array($cases) || !$cases) { echo "讀不到 eval/sample/toc_order_cases.json（或格式不是 JSON 陣列）\n"; exit(1); }
$fmt = function ($r) { return ($r['year'] ?? '') . '年' . ($r['month'] ?? '') . '月 卷' . (($r['volume'] ?? '') === '' ? '(空)' : $r['volume']) . ' 第' . ($r['period'] ?? '') . '期'; };
$bad = 0;
foreach ($cases as $i => $c) {
  $got = toc_issue_older($c['x'], $c['mine']);
  if ($got !== $c['older']) {
    $bad++;
    echo '✘ 案例 ' . ($i + 1) . '：' . $c['why'] . "\n"
      . '   後台 ' . $fmt($c['x']) . ' 相對於上傳的 ' . $fmt($c['mine']) . '：應該' . ($c['older'] ? '' : '不') . '算比較舊，toc_issue_older() 卻回傳 ' . var_export($got, true) . "\n";
  }
}
foreach ($cases as $i => $c) { // 有寫 same 的案例也檢查重複判斷
  if (!isset($c['same']) || toc_issue_same($c['x'], $c['mine']) === $c['same']) continue;
  $bad++;
  echo '✘ 案例 ' . ($i + 1) . '：' . $c['why'] . "\n   後台 " . $fmt($c['x']) . ' 和上傳的 ' . $fmt($c['mine']) . '：應該' . ($c['same'] ? '' : '不') . "算重複，toc_issue_same() 的結果相反\n";
}
$up = (string)file_get_contents($root . '/uploadToc.php');
if (!preg_match('/toc_issue_older\(\s*\$/', $up)) { // 只認真正的呼叫（括號後接變數），註解裡的函式名不算
  $bad++;
  echo "✘ uploadToc.php 沒有呼叫 toc_issue_older()。規則：新到狀態交接的新舊判斷只寫在 tocsite.php 的 toc_issue_older()（有案例表把關）。修法：改回呼叫它，不要在端點裡自己比。\n";
}
if ($bad) {
  echo "規則：新舊依序比 年 → 月 → 卷 → 期（期數每卷重算）；月、卷、期有一邊不是數字就略過；完全相同不算舊。\n修法：改 tocsite.php 的 toc_issue_older()；規則真的要改時，先改案例表 eval/sample/toc_order_cases.json，並更新 期刊目次AI辨識規則.txt 第六節第 8 點。\n";
  exit(1);
}
echo '新到狀態交接的新舊判斷：' . count($cases) . " 個案例全部正確\n";
