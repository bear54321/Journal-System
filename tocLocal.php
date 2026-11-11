<?php
// 期刊目次「本機 OCR 分析」：用本機 OCR 服務（ocr/server.py）讀封面／目錄頁的文字框，再用規則抓出刊名、ISSN、卷、期、號、年、月。
// 免費、不連網、不耗額度；比 Gemini 粗略（刊名靠「最大的文字」推測），結果一律是草稿，由人核對。

// 傳一張 JPEG 給本機 OCR，回傳文字框 [{text,x,y,w,h}, ...]
function toc_local_ocr_items($raw) {
  $resp = false; $code = 0;
  for ($try = 0; $try < 5; $try++) { // 服務剛啟動時模型還在載入：連不上就等一下再試
    $ch = curl_init(OCR_LOCAL_URL . '/ocr');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $raw, CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream'],
      CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 120]);
    $resp = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    if ($resp !== false && $code !== 0) break;
    sleep(2);
  }
  if ($resp === false || $code === 0) out('本機 OCR 服務沒有啟動：請用 start.bat 啟動系統，或雙擊 ocr 資料夾裡的「啟動OCR.bat」。', 502);
  $j = json_decode($resp, true);
  if ($code !== 200 || !is_array($j)) out('本機 OCR 失敗：' . mb_substr((string)($j['error'] ?? $resp), 0, 200), 502);
  return is_array($j['items'] ?? null) ? $j['items'] : [];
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
function toc_rows($items) {
  usort($items, function ($a, $b) { return ($a['y'] + $a['h'] / 2) <=> ($b['y'] + $b['h'] / 2); });
  $rows = [];
  foreach ($items as $it) {
    $cy = $it['y'] + $it['h'] / 2; $placed = false;
    foreach ($rows as &$r) { if (abs($cy - $r['cy']) < max(8, min($it['h'], $r['h']) * 0.6)) { $r['items'][] = $it; $placed = true; break; } }
    unset($r);
    if (!$placed) $rows[] = ['cy' => $cy, 'h' => $it['h'], 'items' => [$it]];
  }
  $out = [];
  foreach ($rows as $r) { usort($r['items'], function ($a, $b) { return $a['x'] <=> $b['x']; }); $out[] = implode('', array_map(function ($i) { return $i['text']; }, $r['items'])); }
  return $out;
}

// $pages：每一頁的文字框；$hint：檔名（沒有年或月時可從 YYYYMM 補）
function toc_local_parse($pages, $hint) {
  $cn = '〇零一二兩三四五六七八九十廿卅';
  $lines = [];
  foreach ($pages as $items) foreach (toc_rows($items) as $l) $lines[] = $l;
  $all = implode('', $lines);
  $all = preg_replace('/\s+/u', '', $all);
  $all = preg_replace_callback('/[０-９]/u', function ($m) { return (string)(mb_ord($m[0]) - 0xFF10); }, $all);
  $res = ['ISSN' => '', '刊名' => '', '卷' => '', '期' => '', '號' => '', '年' => '', '月' => ''];

  // ISSN 一定要有「ISSN」字樣在前面才採用（只比對數字格式，會把年份範圍「1988-1995」之類誤當成 ISSN）
  if (preg_match('/ISSN[:：]?(\d{4})[-–—－]?(\d{3}[\dXx])/iu', $all, $m)) $res['ISSN'] = $m[1] . '-' . strtoupper($m[2]);
  if (preg_match('/(?<![總总])第?(\d+|[' . $cn . ']+)期/u', $all, $m)) $res['期'] = toc_num($m[1]);
  if (preg_match('/第(\d+|[' . $cn . ']+)卷/u', $all, $m) || preg_match('/vol\.?(\d+)/i', $all, $m)) $res['卷'] = toc_num($m[1]);
  if (preg_match('/第(\d+|[' . $cn . ']+)[號号]/u', $all, $m) || preg_match('/no\.?(\d+)/i', $all, $m)) $res['號'] = toc_num($m[1]);
  // 英文刊（影像裡的空白已被拿掉，所以寫成「Volume26,Number3」的形式）：Volume／Vol. → 卷；Number／Issue → 期
  if ($res['卷'] === '' && preg_match('/volume[.:]?(\d+)/i', $all, $m)) $res['卷'] = (string)(int)$m[1];
  if ($res['期'] === '' && preg_match('/(?:number|issue)[.:]?(\d+)/i', $all, $m)) $res['期'] = (string)(int)$m[1];

  // 年月：「2026年第3期」「2026年5月15日出版」要，「1974年4月創刊」不要
  $year = '';
  if (preg_match('/((?:19|20)\d\d)年第?(?:\d+|[' . $cn . ']+)期/u', $all, $m)) $year = $m[1];
  $pairs = [];
  if (preg_match_all('/((?:19|20)\d\d)年(\d{1,2})月(?!創刊|创刊)/u', $all, $mm, PREG_SET_ORDER)) foreach ($mm as $m) if ((int)$m[2] >= 1 && (int)$m[2] <= 12) $pairs[] = [$m[1], (string)(int)$m[2]];
  if ($year === '' && $pairs) $year = end($pairs)[0];
  if ($year === '' && preg_match('/民國(\d{2,3})年/u', $all, $m)) $year = (string)((int)$m[1] + 1911);
  // 英文月份：「August 2026」「Aug. 2026」「August, 2026」（取最後一個，通常是本期的出版月）
  if (!$pairs) {
    $mons = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
    if (preg_match_all('/(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*[.,]?((?:19|20)\d\d)/i', $all, $mm, PREG_SET_ORDER))
      foreach ($mm as $m) $pairs[] = [$m[2], (string)$mons[strtolower($m[1])]];
    if ($year === '' && $pairs) $year = end($pairs)[0];
  }
  $res['年'] = $year;
  foreach ($pairs as $p) if ($p[0] === $year) $res['月'] = $p[1]; // 同一年有好幾個月份時取最後一個（通常是出版日期）
  if (($res['年'] === '' || $res['月'] === '') && preg_match('/(20\d\d|19\d\d)(0[1-9]|1[0-2])/', $hint, $m)) { // 影像上沒有的，用檔名的 YYYYMM
    if ($res['年'] === '') $res['年'] = $m[1];
    if ($res['月'] === '') $res['月'] = (string)(int)$m[2];
  }

  // 刊名：第一頁（封面）裡最大的、2～12 個漢字的文字框
  $best = ''; $bestArea = 0;
  foreach (($pages[0] ?? []) as $it) {
    $t = preg_replace('/\s+/u', '', (string)$it['text']);
    if (!preg_match('/^\p{Han}{2,12}$/u', $t)) continue;
    if (preg_match('/第|期|年|月|出版|主編|主编|編輯|编辑|顧問|顾问|目錄|目录|目次/u', $t)) continue;
    $area = $it['w'] * $it['h'];
    if ($area > $bestArea) { $bestArea = $area; $best = $t; }
  }
  // 英文刊名：封面裡「字最高」的英文文字框（刊名通常比副標、期次的字大）
  if ($best === '') {
    $bestH = 0;
    foreach (($pages[0] ?? []) as $it) {
      $t = trim(preg_replace('/\s+/u', ' ', (string)$it['text']));
      if (!preg_match('/^[A-Za-z][A-Za-z0-9&\'’:\- ]{2,59}$/', $t) || !preg_match('/[A-Za-z]{3}/', $t)) continue;
      if (preg_match('/\b(volume|vol|number|issue|issn|journal of|university|press|www|http|copyright|contents?|special|articles?)\b/i', $t)) continue;
      if ($it['h'] > $bestH) { $bestH = $it['h']; $best = $t; }
    }
  }
  $res['刊名'] = $best;
  return $res;
}
