<?php
// 圖書館後台（libAdmin）請求共用函式：以 cookie 檔保存登入狀態，結束後刪除
require_once __DIR__ . '/lib.php';

// ---- 後台請求（以 cookie 檔保存登入狀態，結束後刪除）----
$jar = tempnam(sys_get_temp_dir(), 'toc');
register_shutdown_function(function () use ($jar) { @unlink($jar); });
function site_call($url, $post = null, $ajax = false) {
  global $jar;
  $u = parse_url(TOC_SITE_BASE);
  $h = ['Accept: ' . ($ajax ? 'application/json, text/javascript, */*; q=0.01' : 'text/html,*/*;q=0.8'),
        'Origin: ' . $u['scheme'] . '://' . $u['host'], 'Referer: ' . TOC_SITE_BASE . 'Journal.action'];
  if ($ajax) $h[] = 'X-Requested-With: XMLHttpRequest';
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
    CURLOPT_TIMEOUT => 120, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_HTTPHEADER => $h,
    CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/157.0.0.0 Safari/537.36',
  ]);
  if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $post); }
  curl_setopt_array($ch, curl_tls_opts());
  $body = curl_exec($ch);
  $err = curl_error($ch); $eff = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL); $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  if ($body === false) throw new RuntimeException('連線失敗：' . $err);
  return [$body, $http, $eff];
}
// 新到狀態交接用：後台目次 $x 是否比 $mine 舊（兩者都是 ['year','month','volume','period']，後台列表欄位名）。
// 依序比 年 → 月 → 卷 → 期：期數每卷重新從 1 起算，不能排在月、卷之前（2026年12月第1期 比 卷43 2026年6月第4期 新）。
// 月、卷、期有一邊讀不出數字（「春」、沒填卷或期）就略過那一項；完全相同不算舊。案例在 eval/sample/toc_order_cases.json。
function toc_issue_older(array $x, array $mine) {
  $num = function ($s) { return (int)preg_replace('/\D.*$/', '', to_halfwidth_digits(trim((string)$s))); }; // 「4-6」取 4
  foreach (['year', 'month', 'volume', 'period'] as $k) {
    $a = $num($x[$k] ?? ''); $b = $num($mine[$k] ?? '');
    if ($k !== 'year' && ($a === 0 || $b === 0)) continue;
    if ($a !== $b) return $a < $b;
  }
  return false;
}

// 重複判斷用：後台目次 $x 和 $mine 是不是同一期。同年、同卷、同期（原字串相同）就算；
// 期沒填時單靠年、卷會把同一年的每個月都當成重複，所以再比月和號。案例在 eval/sample/toc_order_cases.json 的 same。
function toc_issue_same(array $x, array $mine) {
  $s = function ($r, $k) { return trim((string)($r[$k] ?? '')); };
  foreach (['year', 'volume', 'period'] as $k) if ($s($x, $k) !== $s($mine, $k)) return false;
  if ($s($mine, 'period') !== '') return true;
  $month = function ($r) use ($s) { return preg_replace('/^0+(?=\d)|月$/u', '', to_halfwidth_digits($s($r, 'month'))); }; // 06、6月 → 6
  return $month($x) === $month($mine) && $s($x, 'no') === $s($mine, 'no');
}

// 訊息裡稱呼後台一筆目次：「2026年第3期」；沒有期的用月（「2026年6月」「2026年春」）
function toc_issue_label(array $x) {
  $y = trim((string)($x['year'] ?? '')); $p = trim((string)($x['period'] ?? '')); $m = trim((string)($x['month'] ?? ''));
  if ($p !== '') return "{$y}年第{$p}期";
  return $y . '年' . $m . (preg_match('/^[\d-]+$/', $m) ? '月' : '');
}

// 登入失敗後 30 分鐘內不再自動登入（批次辨識一次幾十筆，帳密有問題時會很快把帳號鎖住）。
// 記在 data/site_login_fail.json；config.local.php 的帳密一改就立即解除，也可以直接刪掉這個檔案。
const SITE_LOGIN_PAUSE = 1800;
function site_login() {
  $flag = DATA_DIR . DIRECTORY_SEPARATOR . 'site_login_fail.json';
  $sig = hash('sha256', TOC_SITE_USER . "\0" . TOC_SITE_PASS);
  $last = read_json_file($flag, []);
  $until = (int)($last['time'] ?? 0) + SITE_LOGIN_PAUSE;
  if (($last['sig'] ?? '') === $sig && time() < $until) throw new RuntimeException('上次登入後台失敗，為避免帳號被鎖，暫停自動登入到 ' . date('H:i', $until) . '（改過帳密會立即解除）');
  site_call(TOC_SITE_BASE . 'Login.action'); // 先取得 JSESSIONID
  [, , $eff] = site_call(TOC_SITE_BASE . 'Login.action', http_build_query(['account' => TOC_SITE_USER, 'pass' => TOC_SITE_PASS]));
  if (substr($eff, -strlen('Main.action')) !== 'Main.action') {
    write_json_file($flag, ['sig' => $sig, 'time' => time()]);
    throw new RuntimeException('登入失敗（請確認帳密；不要連續重試以免帳號被鎖）');
  }
  if (is_file($flag)) @unlink($flag);
}
function site_rows($endpoint, $orderColumn, $filters, $pageSize = 1000) {
  $payload = ['dataDTO.startIndex' => 0, 'dataDTO.pageSize' => $pageSize, 'dataDTO.draw' => 1, 'dataDTO.orderDir' => 'desc', 'dataDTO.orderColumn' => $orderColumn] + $filters;
  [$body, $http] = site_call(TOC_SITE_BASE . $endpoint, http_build_query($payload), true);
  $j = json_decode($body, true);
  if ($http !== 200 || !is_array($j) || ($j['code'] ?? 0) !== 200) throw new RuntimeException($endpoint . ' 回應異常' . (is_array($j) && !empty($j['msg']) ? '：' . $j['msg'] : ''));
  return $j['pageData']['data'] ?? [];
}


function search_journals($title) {
  $f = ['rqDTO.theme' => '', 'rqDTO.title' => $title, 'rqDTO.houseArea' => '', 'rqDTO.area' => '', 'rqDTO.issn' => '', 'rqDTO.isuse' => '', 'rqDTO.lang' => '', 'rqDTO.frequency' => '', 'rqDTO.barcodeNo' => ''];
  $items = [];
  foreach (site_rows('Journal_data.action', 'journalId', $f) as $r) {
    $items[] = ['journalId' => $r['journalId'] ?? null, 'title' => trim((string)($r['title'] ?? '')), 'issn' => trim((string)($r['issn'] ?? ''))];
    if (count($items) >= 20) break;
  }
  return $items;
}

// 簡體刊名 → 繁體（只在後台查不到時才用）：先用離線對照（lib.php 的 to_trad_offline），沒有 intl 才用 AI（要金鑰，沒有就略過）
function to_traditional($title) {
  $t = to_trad_offline($title);
  if ($t !== '') return $t;
  $key = gemini_key();
  if ($key === null || $key === '') return '';
  $body = ['contents' => [['parts' => [['text' => "把下列期刊名稱轉成台灣慣用的繁體中文，只回答轉換後的名稱，不要加任何說明或標點：\n" . $title]]]], 'generationConfig' => ['temperature' => 0]];
  foreach (GEMINI_MODELS as $model) {
    list($code, $j) = gemini_call($model, $body, $key, 40, 10);
    if ($code !== 200 || $j === null) continue;
    $t = '';
    foreach (($j['candidates'][0]['content']['parts'] ?? []) as $p) if (isset($p['text']) && empty($p['thought'])) $t .= $p['text'];
    $t = trim(preg_replace('/[\s《》「」]+/u', '', $t));
    if ($t !== '' && mb_strlen($t) <= 80) return $t;
  }
  return '';
}

