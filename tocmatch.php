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
  // 「=」是並列題名（後台常見「Journal of contemporary China = Tang tai Chung-kuo」）：前面的才是主刊名
  $head = preg_split('/\s*[:：=＝]\s*|\s+[—–-]\s+/u', $t)[0] ?? '';
  if ($head !== '' && $head !== $t) $forms[] = $norm($head);
  return array_values(array_filter(array_unique($forms), function ($x) { return $x !== ''; }));
}

// 依相似度排序的候選（最像的在前）：[{score, title（後台完整刊名）, issn, journalId}]。「完全比對」失敗時改用最佳比對。
function toc_rank_journals($name, $n = 5, $list = null) {
  $q = toc_main_title($name);
  if ($q === '') return [];
  $latin = !preg_match('/\p{Han}/u', (string)$name);
  $qf = $latin ? toc_latin_forms($name) : [];
  $out = [];
  foreach (($list ?? site_all_journals()) as $j) {
    if ($j['title'] === '') continue;
    if ($latin) {
      $s = 0.0;
      foreach (toc_latin_forms($j['title']) as $tf) foreach ($qf as $f) $s = max($s, toc_similarity($f, $tf));
    } else {
      $t = toc_main_title($j['title']);
      if ($t === '') continue;
      $s = toc_similarity($q, $t);
    }
    if ($s > 0) $out[] = ['score' => round($s, 3), 'title' => trim($j['title']), 'issn' => $j['issn'], 'journalId' => $j['journalId']];
  }
  usort($out, function ($a, $b) { return $b['score'] <=> $a['score']; });
  return array_slice($out, 0, $n);
}
// 最佳比對夠不夠明確可以自動採用：幾乎完全相同，或夠像（≥ 0.75）而且比第二名明顯好（差 ≥ 0.05）
function toc_rank_confident($rank) {
  $top = $rank[0] ?? null; $second = $rank[1]['score'] ?? 0;
  return $top && $top['journalId'] && ($top['score'] >= 0.999 || ($top['score'] >= 0.75 && $top['score'] - $second >= 0.05));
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
// 頁首文字（toc_top_text：小寫單字用空白隔開）裡找「後台期刊的刊名」：封面刊名常只是小字的頁眉、或分成好幾個框，
// 中間還夾著「VOLUME 85」這類字，單看「最大的字」會選到作者行或文章標題；反過來問「後台有沒有哪本期刊的名字出現在頁首」比較可靠。
// 只比對拉丁字母的刊名；刊名的各個單字要依序出現，單字之間最多夾 4 個別的字；
// 兩個字以上的刊名至少 8 個字母；只有一個字的刊名（Kritika）至少 7 個字母，而且要出現在最前面幾個字（封面標題的位置）。取最長的。
function toc_title_tokens($t) {
  $t = trim(preg_replace('/^the\s+/i', '', trim((string)$t)));
  // 虛詞（of／the／and／in…）不列入：OCR 常漏掉這種小字（「Journal of Asian Studies」讀成「Journal Asian Studies」）
  $stop = ['of' => 1, 'the' => 1, 'and' => 1, 'in' => 1, 'for' => 1, 'on' => 1, 'a' => 1, 'an' => 1, 'de' => 1, 'la' => 1, 'et' => 1];
  $tok = function ($s) use ($stop) { return array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($s)), function ($x) use ($stop) { return $x !== '' && !isset($stop[$x]); })); };
  $forms = [$tok($t)];
  $head = preg_split('/\s*[:：=＝]\s*|\s+[—–-]\s+/u', $t)[0] ?? '';
  if ($head !== '' && $head !== $t) $forms[] = $tok($head);
  // 副標（冒號後面）夠長也當一種寫法：Kritika 的 K 是圖案讀不到，但「Explorations in Russian and Eurasian History」讀得到
  $sub = preg_split('/\s*[:：]\s*/u', $t, 2)[1] ?? '';
  if ($sub !== '') { $st = $tok($sub); if (count($st) >= 4 && mb_strlen(implode('', $st)) >= 24) $forms[] = $st; }
  return $forms;
}
function toc_find_title_in_page($top) {
  $words = array_values(array_filter(explode(' ', $top), function ($x) { return $x !== ''; }));
  $n = count($words); if (!$n) return null;
  $best = null; $bestScore = 0;
  foreach (site_all_journals() as $j) {
    if ($j['title'] === '' || preg_match('/\p{Han}/u', $j['title'])) continue;
    foreach (toc_title_tokens($j['title']) as $T) {
      $k = count($T); if (!$k) continue;
      $len = mb_strlen(implode('', $T));
      if ($len < ($k === 1 ? 7 : 8) || $len <= $bestScore) continue;
      $limit = $k === 1 ? min($n, 3) : $n; // 單字刊名（Kritika）只收最前面 3 個字（封面標題的位置），否則 History 這類通用字會到處中
      for ($i = 0; $i < $limit; $i++) {
        if ($words[$i] !== $T[0]) continue;
        $p = $i; $ok = true; $gap = 0;
        for ($q = 1; $q < $k && $ok; $q++) {
          $f = -1;
          for ($r = $p + 1; $r <= $p + 5 && $r < $n; $r++) if ($words[$r] === $T[$q]) { $f = $r; break; }
          if ($f < 0) $ok = false; else { $gap += $f - $p - 1; $p = $f; }
        }
        // 緊鄰的比夾了別的字的可靠：China Review（0 個空隙）要贏過 China … Journal（夾 3 個字）
        $score = $len - 3 * $gap;
        if ($ok && $score > $bestScore) { $best = $j; $bestScore = $score; break; }
      }
    }
  }
  return $best ? ['title' => trim($best['title']), 'issn' => $best['issn'], 'score' => 1.0, 'by' => 'page'] : null;
}

// 檔名「刊名-202607-第7期」前面的刊名（沒有這種格式就回空字串）
function toc_hint_name($hint) {
  return preg_match('/^(.+?)-(?:19|20)\d\d/u', trim((string)$hint), $m) ? trim($m[1]) : '';
}

// $hint：檔名（不含副檔名）。辨識出的刊名對不上後台、而檔名前面的刊名剛好是後台的刊名時，用檔名的（OCR 常把書法字刊名讀錯，如「學術月刊」→「学求月刊」）
function toc_apply_journal_match(&$res, $hint = '', $top = '') {
  $hintName = toc_hint_name($hint);
  if (TOC_SITE_USER === '' || TOC_SITE_PASS === '' || (trim((string)($res['刊名'] ?? '')) === '' && trim((string)($res['ISSN'] ?? '')) === '' && $hintName === '' && $top === '')) return; // 只讀到 ISSN 也要查（用它找刊名）
  try {
    site_login();
    // 有 ISSN 就先用 ISSN 找（印出來的 ISSN 比猜出來的刊名可靠，沒有封面、刊名讀錯時也能救回來）
    $m = null;
    $issn = strtoupper(trim((string)($res['ISSN'] ?? '')));
    if (preg_match('/^\d{4}-\d{3}[\dX]$/', $issn)) {
      foreach (site_all_journals() as $j) {
        if (strtoupper($j['issn']) === $issn && $j['title'] !== '') { $m = ['title' => toc_main_title($j['title']), 'issn' => $j['issn']]; break; }
      }
      if ($m && preg_match('/[A-Za-z]{3}/', $m['title']) && !preg_match('/\p{Han}/u', $m['title'])) { // 英文刊名：保留後台完整刊名（含空白、副標）
        foreach (site_all_journals() as $j) if (strtoupper($j['issn']) === $issn) { $m['title'] = trim($j['title']); break; }
      }
    }
    if (!$m) {
      $mo = trim((string)($res['刊名'] ?? '')) !== '' ? toc_match_journal($res['刊名']) : null;
      $mh = $hintName !== '' ? toc_match_journal($hintName, false) : null;
      $mt = $top !== '' ? toc_find_title_in_page($top) : null; // 頁首出現的後台刊名
      if ($mo && $mo['score'] >= 0.999) $m = $mo;                // 辨識出的刊名剛好是後台正式刊名：最可靠
      elseif ($mt) $m = $mt;
      elseif ($mh && $mh['score'] >= 0.999 && !($mo && $mo['score'] >= 0.999 && $mo['title'] !== $mh['title'])) $m = $mh; // 檔名的刊名是後台正式刊名，且辨識結果沒有「剛好是另一本」
      else $m = $mo;
    }
  } catch (Throwable $e) { return; }
  if (!$m) {
    // 對不上後台、又只有一個短短的英文字（Sains）：多半是亂讀，留空讓人工填，比填錯好
    $n = trim((string)($res['刊名'] ?? ''));
    if ($n !== '' && !preg_match('/\p{Han}|\s/u', $n) && mb_strlen($n) < 6) $res['刊名'] = '';
    return;
  }
  $old = (string)($res['刊名'] ?? '');
  if ($m['title'] !== $old) $res['刊名校正'] = $old . ' → ' . $m['title'];
  $res['刊名'] = $m['title'];
  if (trim((string)($res['ISSN'] ?? '')) === '' && $m['issn'] !== '') $res['ISSN'] = $m['issn'];
}
