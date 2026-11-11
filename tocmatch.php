<?php
// 刊名校正：OCR／AI 讀到的刊名常錯一兩個字（如「齊魯學刊」讀成「齊魯孚刊」），拿去和後台的期刊清單比對，
// 找到「字很接近、而且只有一本明顯最像」的，就改成後台的正式刊名，ISSN 也一併帶出。只做查詢，不寫入後台。
require_once __DIR__ . '/tocsite.php';

// 後台全部期刊 [{journalId, title, issn}]（一次請求，每次請求只取一次）
function site_all_journals() {
  static $cache = null;
  if ($cache !== null) return $cache;
  $f = ['rqDTO.theme' => '', 'rqDTO.title' => '', 'rqDTO.houseArea' => '', 'rqDTO.area' => '', 'rqDTO.issn' => '', 'rqDTO.isuse' => '', 'rqDTO.lang' => '', 'rqDTO.frequency' => '', 'rqDTO.barcodeNo' => ''];
  $cache = [];
  foreach (site_rows('Journal_data.action', 'journalId', $f, 20000) as $r) {
    $cache[] = ['journalId' => $r['journalId'] ?? null, 'title' => trim((string)($r['title'] ?? '')), 'issn' => trim((string)($r['issn'] ?? ''))];
  }
  return $cache;
}

// 刊名的「主要部分」：去掉空白、書名號，以及「(原刊名:…)」「（…）」這類附註
function toc_main_title($t) {
  $t = preg_replace('/[[:space:]《》「」]+/u', '', (string)$t);
  return preg_replace('/[（(].*$/u', '', $t);
}

// 兩個字串的相似度（最長共同子序列 × 2 ÷ 兩者字數和），0～1
function toc_similarity($a, $b) {
  $x = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY); $y = preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY);
  $n = count($x); $m = count($y);
  if (!$n || !$m) return 0.0;
  $prev = array_fill(0, $m + 1, 0);
  for ($i = 1; $i <= $n; $i++) {
    $cur = [0];
    for ($j = 1; $j <= $m; $j++) $cur[$j] = $x[$i - 1] === $y[$j - 1] ? $prev[$j - 1] + 1 : max($prev[$j], $cur[$j - 1]);
    $prev = $cur;
  }
  return 2.0 * $prev[$m] / ($n + $m);
}

// 在後台期刊裡找最像 $name 的那一本；回傳 ['title' => 主要刊名, 'fullTitle', 'issn', 'journalId', 'score'] 或 null
// 英文刊名的比對用字串：去掉開頭的 The、轉小寫、只留字母數字；另外取「冒號／破折號前面」的主刊名（後台常是「China Review : An Interdisciplinary Journal …」）
function toc_latin_forms($t) {
  $t = trim(preg_replace('/^the\s+/i', '', trim((string)$t)));
  $norm = function ($s) { return mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', $s)); };
  $forms = [$norm($t)];
  $head = preg_split('/\s*[:：]\s*|\s+[—–-]\s+/u', $t)[0] ?? '';
  if ($head !== '' && $head !== $t) $forms[] = $norm($head);
  return array_values(array_filter(array_unique($forms), function ($x) { return $x !== ''; }));
}

function toc_match_journal($name, $allowConvert = true, $list = null) {
  $q = toc_main_title($name);
  if ($q === '') return null;
  $latin = !preg_match('/\p{Han}/u', (string)$name); // 英文等拉丁字母的刊名：不能拿去請 AI 轉繁體（會被翻成中文刊名而配錯）
  $qf = $latin ? toc_latin_forms($name) : [];
  $scored = [];
  foreach (($list ?? site_all_journals()) as $j) {
    if ($latin) {
      $best = 0.0;
      foreach (toc_latin_forms($j['title']) as $tf) foreach ($qf as $f) { $best = max($best, toc_similarity($f, $tf)); }
      if ($best > 0) $scored[] = ['s' => $best, 'j' => $j, 't' => trim($j['title'])]; // 英文刊名回傳後台完整刊名（保留空白與副標）
      continue;
    }
    $t = toc_main_title($j['title']);
    if ($t === '') continue;
    $scored[] = ['s' => toc_similarity($q, $t), 'j' => $j, 't' => $t];
  }
  usort($scored, function ($a, $b) { return $b['s'] <=> $a['s']; });
  $best = $scored[0] ?? null; $second = $scored[1]['s'] ?? 0;
  $len = $latin ? mb_strlen($qf[0] ?? '') : mb_strlen($q);
  // 兩字以下只接受完全相同；其他要求夠像（≥ 0.7），而且比第二名明顯好（差 ≥ 0.1），或完全相同
  $ok = $best && ($best['s'] >= 0.999 || ($len >= 3 && $best['s'] >= 0.7 && $best['s'] - $second >= 0.1));
  if ($ok) return ['title' => $best['t'], 'fullTitle' => $best['j']['title'], 'issn' => $best['j']['issn'], 'journalId' => $best['j']['journalId'], 'score' => round($best['s'], 2)];
  // 簡體刊名：後台是繁體，轉成繁體再比一次（要 AI 金鑰，沒有就略過）
  if ($allowConvert && !$latin && function_exists('to_traditional')) {
    $trad = to_traditional($q);
    if ($trad !== '' && $trad !== $q) return toc_match_journal($trad, false);
  }
  return null;
}

// 套用到辨識結果：刊名改成後台的正式刊名；ISSN 空白就一併填入。後台連不上或沒設帳密就原樣不動。
function toc_apply_journal_match(&$res) {
  if (TOC_SITE_USER === '' || TOC_SITE_PASS === '' || trim((string)($res['刊名'] ?? '')) === '') return;
  try {
    site_login();
    $m = toc_match_journal($res['刊名']);
  } catch (Throwable $e) { return; }
  if (!$m) return;
  if ($m['title'] !== $res['刊名']) $res['刊名校正'] = $res['刊名'] . ' → ' . $m['title'];
  $res['刊名'] = $m['title'];
  if (trim((string)($res['ISSN'] ?? '')) === '' && $m['issn'] !== '') $res['ISSN'] = $m['issn'];
}
