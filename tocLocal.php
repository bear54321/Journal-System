<?php
// 期刊目次「本機 OCR 分析」：用本機 OCR 服務（ocr/server.py）讀封面／目錄頁的文字框，再用規則抓出刊名、ISSN、卷、期、號、年、月。
// 免費、不連網、不耗額度；比 Gemini 粗略（刊名靠「最大的文字」推測），結果一律是草稿，由人核對。

// 傳一張 JPEG 給本機 OCR，回傳文字框 [{text,x,y,w,h}, ...]
function toc_local_ocr_items($raw) {
  $j = ocr_call('/ocr', $raw, 120);
  return is_array($j['items'] ?? null) ? $j['items'] : [];
}

// 「本機 OCR 分析＋裁切」：找左右邊緣的鄰頁殘影。回傳要保留的橫向範圍 ['x0'=>比例, 'x1'=>比例]，沒有可裁的回 null。
// 不用「文字是不是亂碼」判斷（實測內文的 OCR 信心分數和殘影差不多，分不開；而且同一頁換個影像尺寸，殘影的字可能整個沒讀到），
// 改看版面，下列條件全部符合才裁：
//   ① 邊緣 25% 內有一條深色直帶（裝訂黑影；該欄深色 ≥ 30%，寬度占 1%～10%）② 沒有文字框跨過帶的中線
//   ③ 帶的內側有 5 個以上文字框（本頁內容），而且只裁到內側第一個文字框之前
function toc_edge_strip($raw, $items) {
  if (!function_exists('imagecreatefromstring') || !$items) return null;
  $im = @imagecreatefromstring($raw);
  if (!$im) return null;
  $W = imagesx($im); $H = imagesy($im); $w = 400; $h = max(1, (int)round($H * $w / $W));
  $s = imagecreatetruecolor($w, $h); imagecopyresampled($s, $im, 0, 0, 0, 0, $w, $h, $W, $H);
  $dark = [];
  for ($x = 0; $x < $w; $x++) {
    $c = 0; $n = 0;
    for ($y = 0; $y < $h; $y += 2) { $rgb = imagecolorat($s, $x, $y); $n++; if (((($rgb >> 16) & 255) * 299 + (($rgb >> 8) & 255) * 587 + ($rgb & 255) * 114) / 1000 < 165) $c++; }
    $dark[$x] = $c / $n;
  }
  $cut = ['left' => 0.0, 'right' => 0.0]; // 從該側邊緣裁掉的比例
  foreach (['left', 'right'] as $side) {
    $at = function ($i) use ($dark, $w, $side) { return $dark[$side === 'left' ? $i : $w - 1 - $i]; }; // i：從該側邊緣算起第幾欄
    for ($i = 0; $i < $w * 0.25; $i++) {
      if ($at($i) < 0.3) continue;
      $start = $i; while ($i < $w * 0.35 && $at($i) >= 0.3) $i++;
      $len = $i - $start;
      if ($len < $w * 0.01 || $len > $w * 0.10) continue;
      $mid = ($start + $len / 2) / $w; $end = $i / $w;
      $inner = 0; $cross = false; $innerMin = 1.0;
      foreach ($items as $it) {
        $a = $it['x'] / $W; $b = ($it['x'] + $it['w']) / $W;
        if ($side === 'right') { $t = $a; $a = 1 - $b; $b = 1 - $t; }
        if ($a < $mid && $b > $mid) { $cross = true; break; }
        if ($a >= $mid) { $inner++; $innerMin = min($innerMin, $a); }
      }
      if (!$cross && $inner >= 5) $cut[$side] = min($end, $innerMin); // 不裁進內側文字
    }
  }
  if ($cut['left'] <= 0 && $cut['right'] <= 0) return null;
  return ['x0' => round($cut['left'], 4), 'x1' => round(1 - $cut['right'], 4)];
}

function toc_cn_to_num($s) { // 一～九十九（含「十二」「二十三」「廿三」）
  $d = ['〇' => 0, '零' => 0, '一' => 1, '二' => 2, '兩' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9];
  $s = str_replace(['廿', '卅'], ['二十', '三十'], $s);
  if (preg_match('/^([一二兩三四五六七八九])?十([一二三四五六七八九])?$/u', $s, $m)) return (($m[1] ?? '') !== '' ? $d[$m[1]] : 1) * 10 + (($m[2] ?? '') !== '' ? $d[$m[2]] : 0);
  if (preg_match('/^[〇零一二兩三四五六七八九]+$/u', $s)) { $n = ''; foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) as $c) $n .= $d[$c]; return (int)$n; }
  return null;
}
function toc_num($s) { // 阿拉伯數字或中文數字 → 字串；認不出回空字串
  if (preg_match('/^\d+$/', $s)) return (string)(int)$s;
  $n = toc_cn_to_num($s);
  return $n === null ? '' : (string)$n;
}

// 把文字框排成「列」：同一列的框（y 中心相差不到半個字高）由左到右接起來，列由上到下
// 像不像英文單字：母音（aeiouy）佔字母的 30% 以上。西里爾字母的刊名被讀成 NCTOPNN、NTON 這類，母音很少
function toc_looks_like_words($t) {
  $letters = preg_replace('/[^A-Za-z\x{00C0}-\x{024F}]/u', '', $t);
  if (mb_strlen($letters) < 3) return false;
  if (preg_match('/(^|\s)[B-HJ-Zb-hj-z](\s|$)/', $t)) return false; // 孤立的單一字母（EKEME Y）：西里爾字母誤讀的特徵
  if (!preg_match('/\p{Lu}/u', $t)) return false;                    // 全小寫（wwe wvrnuninis）：亂碼，真正的刊名首字或全文是大寫
  if (preg_match('/(^|\s)\d+(\s|$)/', $t)) return false;             // 夾著單獨的數字（SPEER ARERR IE 130）：亂碼
  return preg_match_all('/[aeiouyAEIOUY\x{00C0}-\x{00FF}]/u', $letters) / mb_strlen($letters) >= 0.3;
}

// 羅馬數字 → 數字字串（LVII → 57、I → 1）；不是羅馬數字就回空字串
function toc_roman($s) {
  $s = strtoupper($s);
  if (!preg_match('/^[IVXLCDM]+$/', $s)) return '';
  $v = ['I' => 1, 'V' => 5, 'X' => 10, 'L' => 50, 'C' => 100, 'D' => 500, 'M' => 1000]; $n = 0;
  for ($i = 0, $l = strlen($s); $i < $l; $i++) { $c = $v[$s[$i]]; $n += ($i + 1 < $l && $v[$s[$i + 1]] > $c) ? -$c : $c; }
  return (string)$n;
}
function toc_month_num($s) { // 英文月份（含縮寫）→ 1～12
  static $m = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
  return $m[strtolower(substr($s, 0, 3))] ?? 0;
}
function toc_vnum($s) { return preg_match('/^\d+$/', $s) ? (string)(int)$s : toc_roman($s); } // 阿拉伯或羅馬數字

// 每頁最上面 $n 列，列內文字框用空白接起來（英文的 Volume／Number／月份要靠空白分字，不能像中文那樣把空白全拿掉）
function toc_head_lines($pages, $n = 12) {
  $out = [];
  foreach ($pages as $items) foreach (array_slice(toc_rows($items, ' '), 0, $n) as $l) $out[] = trim(preg_replace('/\s+/u', ' ', $l));
  return $out;
}

function toc_rows($items, $sep = '') {
  usort($items, function ($a, $b) { return ($a['y'] + $a['h'] / 2) <=> ($b['y'] + $b['h'] / 2); });
  $rows = [];
  foreach ($items as $it) {
    $cy = $it['y'] + $it['h'] / 2; $placed = false;
    foreach ($rows as &$r) { if (abs($cy - $r['cy']) < max(8, min($it['h'], $r['h']) * 0.6)) { $r['items'][] = $it; $placed = true; break; } }
    unset($r);
    if (!$placed) $rows[] = ['cy' => $cy, 'h' => $it['h'], 'items' => [$it]];
  }
  $out = [];
  foreach ($rows as $r) { usort($r['items'], function ($a, $b) { return $a['x'] <=> $b['x']; }); $out[] = implode($sep, array_map(function ($i) { return $i['text']; }, $r['items'])); }
  return $out;
}

// $pages：每一頁的文字框；$hint：檔名（沒有年或月時可從 YYYYMM 補）
function toc_local_parse($pages, $hint) {
  $cn = '〇零一二兩三四五六七八九十廿卅';
  $lines = [];
  foreach ($pages as $items) foreach (toc_rows($items) as $l) $lines[] = $l;
  $all = implode('', $lines);
  $all = preg_replace('/\s+/u', '', $all);
  $all = to_halfwidth_digits($all);
  $res = ['ISSN' => '', '刊名' => '', '卷' => '', '期' => '', '號' => '', '年' => '', '月' => ''];

  // ISSN 一定要有「ISSN」字樣在前面才採用（只比對數字格式，會把年份範圍「1988-1995」之類誤當成 ISSN）
  if (preg_match('/ISSN[:：]?(\d{4})[-–—－]?(\d{3}[\dXx])/iu', $all, $m)) $res['ISSN'] = $m[1] . '-' . strtoupper($m[2]);
  if (preg_match('/(?<![總总])第?(\d+|[' . $cn . ']+)期/u', $all, $m)) $res['期'] = toc_num($m[1]);
  if (preg_match('/第(\d+|[' . $cn . ']+)卷/u', $all, $m)) $res['卷'] = toc_num($m[1]);
  if (preg_match('/第(\d+|[' . $cn . ']+)[號号]/u', $all, $m)) $res['號'] = toc_num($m[1]);
  // 英文刊：只看每頁最上面幾列、而且要保留空白（整頁去空白會把「Issue 874」後面的「01 FROM THE EDITOR」黏成 87401，
  // 也會把「Mizuno 647」當成「no.647」）。只有「像期次標示」的列才採用：同一列有 Vol／Volume，或有年份、月份、季節。
  $head = toc_head_lines($pages);
  $mon = 'jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sept?(?:ember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?';
  $season = 'spring|summer|autumn|fall|winter';
  $rn = '(\d{1,4}|[IVXLCDM]{1,8})';
  $pairs = []; $seasons = []; $numYear = ''; // $seasons：[年, 季節]
  foreach ($head as $ln) {
    if (mb_strlen($ln) > 90) continue; // 太長的列是文章標題或內文
    $hasVol = preg_match('/\bvol(?:ume)?\b/i', $ln); $hasYear = preg_match('/\b(?:19|20)\d\d\b/', $ln);
    $hasMon = preg_match('/\b(?:' . $mon . ')\b/i', $ln); $hasSea = preg_match('/\b(?:' . $season . ')\b/i', $ln);
    $shortNo = mb_strlen($ln) <= 30 && preg_match('/\b(?:number|issue|no)\.?\s*' . $rn . '\s*$/i', $ln); // 「NUMBER 3」「STUDIES NUMBER 3」：期次單獨印在一列（Volume 在另一列）
    if (!($hasVol || $hasYear || $hasMon || $hasSea || $shortNo)) continue;
    // Volume／Vol. → 卷；Number／Issue／No. → 期（英文的 No. 就是第幾期，不是「號」）
    if ($res['卷'] === '' && preg_match('/\bvol(?:ume)?\.?\s*' . $rn . '\b/i', $ln, $m) && toc_vnum($m[1]) !== '') $res['卷'] = toc_vnum($m[1]);
    if ($res['期'] === '' && preg_match('/\b(?:number|issue|no)\.?\s*' . $rn . '\b/i', $ln, $m) && toc_vnum($m[1]) !== '') $res['期'] = toc_vnum($m[1]);
    // 「Number 3, 2026」「Issue 874, 2026」：期次後面接年
    if ($numYear === '' && preg_match('/\b(?:number|issue|no)\.?\s*' . $rn . '\s*[,;]?\s*((?:19|20)\d\d)\b/i', $ln, $m)) $numYear = $m[2];
    // 英文月份＋年：September 2026、Aug. 2026、August, 2026
    if (preg_match_all('/\b(' . $mon . ')\.?,?\s*((?:19|20)\d\d)\b/i', $ln, $mm, PREG_SET_ORDER))
      foreach ($mm as $x) $pairs[] = [$x[2], (string)toc_month_num($x[1])];
    // 季節＋年：Summer 2026、(Winter 2026)、Fall/Winter 2026
    if (preg_match('/\b(' . $season . ')\b(?:\s*[\/&–—-]\s*(' . $season . ')\b)?[^0-9]{0,3}((?:19|20)\d\d)\b/iu', $ln, $m))
      $seasons[] = [$m[3], implode('/', array_map(function ($w) { return ucfirst(strtolower($w)); }, array_filter([$m[1], $m[2]])))];
  }

  // 年月：「2026年第3期」「2026年5月15日出版」要，「1974年4月創刊」不要
  $year = '';
  if (preg_match('/((?:19|20)\d\d)年第?(?:\d+|[' . $cn . ']+)期/u', $all, $m)) $year = $m[1];
  $cnPairs = [];
  if (preg_match_all('/((?:19|20)\d\d)年(\d{1,2})月(?!創刊|创刊)/u', $all, $mm, PREG_SET_ORDER)) foreach ($mm as $m) if ((int)$m[2] >= 1 && (int)$m[2] <= 12) $cnPairs[] = [$m[1], (string)(int)$m[2]];
  if ($year === '' && $cnPairs) $year = end($cnPairs)[0];
  if ($year === '' && preg_match('/民國(\d{2,3})年/u', $all, $m)) $year = (string)((int)$m[1] + 1911);
  // 英文年月只看頁首的列（上面 $head 迴圈已收集到 $pairs／$seasons／$numYear）；中文年月優先
  if ($cnPairs) $pairs = $cnPairs;
  elseif ($year === '' && $pairs) $year = end($pairs)[0]; // 英文月份取最後一個（通常是本期的出版月）
  // 中文季節：「2026年春季號」「2026年秋之卷」「2026夏」（要緊接在年後面，「2026年春節」不算）
  foreach ($lines as $l) if (preg_match('/((?:19|20)\d\d)年?[·・.]?([春夏秋冬](?:[\/、-]?[春夏秋冬])?)(?:季|之?卷|號|号|刊|合刊|[)）]?$)/u', preg_replace('/\s+/u', '', to_halfwidth_digits($l)), $m))
    array_unshift($seasons, [$m[1], preg_replace('/[\/、-]/u', '', $m[2])]);
  if ($year === '' && $seasons) $year = $seasons[0][0];
  if ($year === '' && $numYear !== '') $year = $numYear;       // Number 3, 2026
  $res['年'] = $year;
  foreach ($pairs as $p) if ($p[0] === $year) $res['月'] = $p[1]; // 同一年有好幾個月份時取最後一個（通常是出版日期）
  if ($res['月'] === '') foreach ($seasons as $p) if ($p[0] === $year) { $res['月'] = $p[1]; break; } // 沒有數字月份時填季節
  // 檔名「刊名-202607-第7期」「…-第54卷第3期」：影像上讀不到卷期時用檔名的（目錄頁常沒印卷期）
  if ($res['期'] === '' && preg_match('/第(\d+)期/u', $hint, $hm)) $res['期'] = (string)(int)$hm[1];
  if ($res['卷'] === '' && preg_match('/第(\d+)卷/u', $hint, $hm)) $res['卷'] = (string)(int)$hm[1];
  if ($res['年'] === '') { // 封面上單獨印出的西元年（如「Cahiers d’Extrême-Asie 33 2024」），取最靠上的一個
    $yy = null;
    foreach (($pages[0] ?? []) as $it) if (preg_match('/^(?:\d{1,3}\s+)?\(?((?:19|20)\d\d)\)?$/', trim((string)$it['text']), $m) && ($yy === null || $it['y'] < $yy[1])) $yy = [$m[1], $it['y']]; // 「2024」或「33 2024」（卷號和年印在同一框）
    if ($yy) $res['年'] = $yy[0];
  }
  if (($res['年'] === '' || $res['月'] === '') && preg_match('/(20\d\d|19\d\d)(0[1-9]|1[0-2])/', $hint, $m)) { // 影像上沒有的，用檔名的 YYYYMM
    if ($res['年'] === '') $res['年'] = $m[1];
    if ($res['月'] === '') $res['月'] = (string)(int)$m[2];
  }
  $sw = '(?:spring|summer|autumn|fall|winter)'; // 檔名「刊名-2026春-第1期」「…-2026Fall-Winter-…」
  if ($res['月'] === '' && preg_match('/-((?:19|20)\d\d)([春夏秋冬]{1,2}|' . $sw . '(?:-' . $sw . ')?)(?=-|$)/iu', $hint, $m) && ($res['年'] === '' || $res['年'] === $m[1])) {
    $res['年'] = $m[1];
    $res['月'] = str_replace('-', '/', $m[2]);
  }

  // 刊名：封面（第一頁）上「字最大」的刊名候選。漢字候選和英文（拉丁字母）候選各挑一個，字較大的當刊名：
  // 外文刊的封面常蓋有館藏章（「歷史語言研究所」「傳斯年圖書館」），不能因為有漢字就當成刊名。
  $size = function ($it) { return min($it['w'], $it['h']); }; // 字級：橫排看高、直排看寬
  $best = ''; $bestArea = 0; $hanSize = 0; $sfx = ''; $sfxSize = 0;
  foreach (($pages[0] ?? []) as $it) {
    $t = preg_replace('/\s+/u', '', (string)$it['text']);
    if (!preg_match('/^\p{Han}{2,12}$/u', $t)) continue;
    if (preg_match('/第|期(?!刊)|年|月(?!刊)|出版|主編|主编|編輯|编辑|顧問|顾问|目錄|目录|目次|版[权權]|[声聲]明|卷首|索引|欢迎|歡迎|订阅|訂閱/u', $t)) continue;
    // 以「字級」選（刊名的字比內文大）；不能用面積，否則字數多的文章標題會贏過封面上的刊名。字級差不多時取比較靠上的
    $sz = $size($it);
    if (preg_match('/(月刊|周刊|週刊|旬刊|季刊|半月刊|學報|学报|雜誌|杂志|通訊|通讯|文摘|學刊|学刊|論叢|论丛)$/u', $t) && $sz > $sfxSize) { $sfxSize = $sz; $sfx = $t; } // 結尾像刊名的候選優先（排除「特稿」這類欄目標題）
    if ($sz > $hanSize * 1.1 || ($sz >= $hanSize * 0.9 && $it['y'] < $bestArea)) { $hanSize = max($hanSize, $sz); $bestArea = $it['y']; $best = $t; }
  }
  if ($sfx !== '') { $best = $sfx; $hanSize = $sfxSize; }
  // 英文刊名：以「字最高」的英文框為種子，再把緊接在上下、字級相近、靠左對齊的英文框併進來（刊名常分兩行，如 Cahiers／d’Extrême-Asie）
  $lat = [];
  $sizes = array_map($size, $pages[0] ?? []); sort($sizes);
  $median = $sizes ? $sizes[intdiv(count($sizes), 2)] : 0; // 這一頁文字框的字級中位數＝內文大小；刊名要明顯比內文大（否則是文章標題、作者行、欄目標題）
  foreach (($pages[0] ?? []) as $it) {
    $t = trim(preg_replace('/\s+/u', ' ', (string)$it['text']));
    if ($size($it) < $median * 1.25 || preg_match('/[.;]$/', $t) || count(preg_split('/\s+/', $t)) > 10) continue;
    if (!toc_looks_like_words($t)) continue; // 西里爾字母的刊名（ВОПРОСЫ ИСТОРИИ）會被讀成 NCTOPNN 這類看不懂的字母，不收
    if (!preg_match('/^\p{L}[\p{L}0-9&\'’:.\- ]{1,59}$/u', $t) || !preg_match('/\p{L}{3}/u', $t) || preg_match('/\p{Han}/u', $t)) continue;
    if (preg_match('/\b(volume|vol|number|issue|issn|journal of|university|press|www|http|copyright|contents?|sommaire|special|articles?)\b/i', $t)) continue;
    $lat[] = ['t' => $t, 's' => $size($it), 'x' => $it['x'], 'y' => $it['y']];
  }
  $latName = ''; $latSize = 0;
  if ($lat) {
    usort($lat, function ($p, $q) { return $q['s'] <=> $p['s']; });
    $seed = $lat[0]; $grp = [$seed]; $latSize = $seed['s'];
    foreach (array_slice($lat, 1) as $c) {
      foreach ($grp as $g) {
        if ($c['s'] >= $seed['s'] * 0.7 && abs($c['x'] - $g['x']) < $seed['s'] * 3 && abs($c['y'] - $g['y']) < $seed['s'] * 1.8) { $grp[] = $c; break; }
      }
    }
    usort($grp, function ($p, $q) { return $p['y'] <=> $q['y']; });
    $latName = trim(implode(' ', array_map(function ($g) { return $g['t']; }, $grp)));
  }
  if ($latName !== '' && ($best === '' || $latSize > $hanSize)) $best = $latName;
  // 後備：還是沒有刊名時，取第一頁最上面一列（頁眉常印刊名，如「Journal of Contemporary China」）；要兩個字以上、不超過 8 個字、
  // 不含數字、不以句點結尾、像英文單字，而且不是「Contents」「Articles」這類欄目字。
  if ($best === '' && !empty($pages[0])) {
    $r0 = toc_rows($pages[0], ' '); $first = trim(preg_replace('/\s+/u', ' ', $r0[0] ?? ''));
    $nw = $first === '' ? 0 : count(preg_split('/\s+/', $first));
    if ($nw >= 2 && $nw <= 8 && !preg_match('/\d|[.;]$|\p{Han}/u', $first) && toc_looks_like_words($first) && !preg_match('/\b(contents?|articles?|sommaire|table of|editorial|special|volume|number|issue|issn)\b/i', $first)) $best = $first;
  }
  // 頁眉標題列：目錄頁常在最上面印「《党史研究与教学》2026年第3期目录」，刊名就在《》裡；沒有封面大字可抓。
  // 《》後面接「年／第N期／總第／目錄」才算（文章裡的書名號不會誤判），這是明確的標示，優先於上面「最大的字」的猜測
  foreach (array_slice(toc_rows($pages[0] ?? [], ''), 0, 4) as $row) {
    if (preg_match('/《\s*([^《》]{2,24}?)\s*》\s*(?:\d{4}\s*年|第\s*\d+\s*[期卷]|[总總]第|目[录錄次])/u', $row, $bm)) { $best = preg_match('/\p{Han}/u', $bm[1]) ? preg_replace('/\s+/u', '', $bm[1]) : trim($bm[1]); break; } // 中文刊名去掉 OCR 夾進來的空白
  }
  // 版權頁（沒有封面時）：最大的字多半是文章標題，不是刊名。改從「出版／主辦 ○○雜誌社」推刊名（中国档案杂志社 → 中国档案）
  if (preg_match('/版[权權]/u', $all) && preg_match('/(?:出版|主办|主辦)(\p{Han}{2,14}?)(?:杂志社|雜誌社|编辑部|編輯部|杂志|雜誌)/u', $all, $pm)) $best = $pm[1];
  $res['刊名'] = $best;
  return $res;
}

// 頁首文字（第 1 頁最上面 10 列、第 2 頁最上面 4 列）的小寫單字，用空白隔開，給 toc_find_title_in_page 找後台刊名用
// 俄文（西里爾字母）轉成拉丁字母（ALA-LC 圖書館羅馬字：Вопросы истории → Voprosy istorii，和館藏的西里爾字母刊名拼法一致）
function toc_translit($s) {
  static $m = null;
  if ($m === null) {
    $m = ['а'=>'a','б'=>'b','в'=>'v','г'=>'g','д'=>'d','е'=>'e','ё'=>'e','ж'=>'zh','з'=>'z','и'=>'i','й'=>'i','к'=>'k','л'=>'l','м'=>'m','н'=>'n','о'=>'o','п'=>'p','р'=>'r','с'=>'s','т'=>'t','у'=>'u','ф'=>'f','х'=>'kh','ц'=>'ts','ч'=>'ch','ш'=>'sh','щ'=>'shch','ъ'=>'','ы'=>'y','ь'=>'','э'=>'e','ю'=>'iu','я'=>'ia'];
  }
  return strtr(mb_strtolower($s), $m);
}

function toc_top_text($pages) {
  $lines = [];
  foreach ([0 => 10, 1 => 4] as $i => $n) if (isset($pages[$i])) foreach (array_slice(toc_rows($pages[$i], ' '), 0, $n) as $l) $lines[] = $l;
  $t = implode(' ', $lines);
  if (preg_match('/\p{Cyrillic}{3}/u', $t)) $t .= ' ' . toc_translit($t); // 西里爾字母的刊名：另附羅馬字，才對得上後台的羅馬字刊名
  return trim(mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t)));
}
