<?php
// 用刊名到圖書館後台查期刊，取得 ISSN：lookupJournal.php  title=<刊名>  [api_key]
// 回傳 {items:[{journalId, title, issn}], note}。
// 查法：先用刊名查後台（完全比對）；查不到再改用「最佳比對」——和後台全部期刊比相似度，
//   夠明確（幾乎相同，或夠像而且明顯勝過第二名）就只回傳那一本；不夠明確就列出最接近的幾本，讓使用者自己選。
// 後台刊名是繁體；中文刊名查不到而且有 AI 金鑰時，會請 AI 轉成繁體再查一次（英文刊名不轉）。
// 只做查詢，不會寫入後台。
require_once __DIR__ . '/lib.php';
require_post();
require_once __DIR__ . '/tocsite.php';

$title = trim((string)($_POST['title'] ?? ''));
$issn = strtoupper(trim((string)($_POST['issn'] ?? ''))); // 只給 ISSN（刊名空白）時：反過來用 ISSN 查後台刊名
$byIssn = $title === '' && $issn !== '';
if ($byIssn && !preg_match('/^\d{4}-?\d{3}[\dX]$/', $issn)) out('ISSN 格式不正確（例如 0003-0279）', 400);
if (!$byIssn && ($title === '' || mb_strlen($title) > 80)) out('請先填寫刊名或 ISSN', 400);
if (TOC_SITE_USER === '' || TOC_SITE_PASS === '') out('尚未設定後台帳密（請在 config.local.php 設定 TOC_SITE_USER、TOC_SITE_PASS）', 400);
require_curl();

try {
  site_login();
  if ($byIssn) {
    require_once __DIR__ . '/tocmatch.php';
    $want = str_replace('-', '', $issn); $items = [];
    foreach (site_all_journals() as $r) if ($r['title'] !== '' && str_replace('-', '', strtoupper($r['issn'])) === $want) $items[] = $r;
    out_json(['items' => array_slice($items, 0, 8), 'note' => count($items) > 1 ? '後台有 ' . count($items) . ' 本使用這個 ISSN，請選一本' : '']);
  }
  $han = (bool)preg_match('/\p{Han}/u', $title);
  // 中文刊名去掉所有空白；英文刊名要保留單字間的空白（後台是依原字串查，去掉空白就查不到）
  $clean = preg_replace('/[《》「」]+/u', '', $title);
  $clean = $clean === null ? null : preg_replace('/\s+/u', $han ? '' : ' ', $clean);
  $title = $clean === null ? '' : trim($clean);
  if ($title === '') out('刊名無法辨識（請確認是 UTF-8 文字）', 400); // 空字串送去後台會列出全部期刊
  $items = search_journals($title);
  $note = '';
  if (!$items && $han) {
    $trad = to_traditional($title);
    if ($trad !== '' && $trad !== $title) { $items = search_journals($trad); $note = "已把刊名轉成繁體「{$trad}」再查"; }
  }
  if (!$items) { // 完全比對沒有結果（OCR 常錯一兩個字、大小寫或副標不同）：改用最佳比對
    require_once __DIR__ . '/tocmatch.php';
    $rank = toc_rank_journals($title, 5);
    if (toc_rank_confident($rank)) {
      $r = $rank[0];
      $items = [['journalId' => $r['journalId'], 'title' => $r['title'], 'issn' => $r['issn']]];
      $note = "後台沒有完全相同的刊名；最佳比對是「{$r['title']}」（相似度 {$r['score']}），已採用，請核對";
    } else {
      $near = array_values(array_filter($rank, function ($r) { return $r['score'] >= 0.5; }));
      $items = array_map(function ($r) { return ['journalId' => $r['journalId'], 'title' => $r['title'], 'issn' => $r['issn']]; }, array_slice($near, 0, 4));
      if ($items) $note = '後台沒有完全相同的刊名，也沒有明確最像的一本；以下是最接近的，請自己選一本（相似度 ' . implode('、', array_map(function ($r) { return $r['score']; }, array_slice($near, 0, 4))) . '）';
    }
  }
  out_json(['items' => $items, 'note' => $note]);
} catch (RuntimeException $e) {
  out($e->getMessage(), 502);
}
