<?php
// 匯出上傳用 Excel（數位典藏整合平台後台「上傳」要的 63 欄 xlsx），存進 excel/ 資料夾，接著可在「數位典藏上傳」頁檢查、上傳。
//   exportExcel.php?action=info book=<期刊>  → {issues:[{key,label,count,vol,date}], file, exists}
//   POST action=make book=<期刊> issues=<JSON {key:{vol,date}}>  → {file, rows, warnings}
// 資料來源：篇目目錄（index）、載體編目（meta）、印刷頁碼（pageno）、影像清單。系統編號留空，由後台自動編號。
// 一份 Excel 可以含好幾期（例如「no.11-20」）：依影像編號「條碼-卷-期-頁」分期，每期各填卷號、出版日期（記在 xlsissue）。
require_once __DIR__ . '/lib.php';
require_full_app(); // 只開放期刊目次時不能用（config.php 的 APP_MODULES）
date_default_timezone_set('Asia/Taipei'); // 隨附的 PHP 沒設時區（預設 UTC），檔案時間會差 8 小時

// 欄位順序照後台上傳頁列出的清單（2026-12-11 從後台頁面讀出）
const XLS_COLUMNS = ['系統編號', '原系統識別號', '主要題名', '其他題名', '其他題名類別', '作者', '作者角色頭銜', '刊名', '報刊名第一字', '報刊第一字筆畫',
  '關鍵詞主題', '關鍵詞', '頁數', '摘要', '專刊名稱', '專欄名稱', '集叢號', '集叢名稱', '刊期', '編次', '編名', '版次', '評論書名', '連載資訊', '是否為廣告', '備註',
  '出版者', '出版地', 'ISSN', '發刊號', '卷號', '目次篇目作者姓名', '目次篇目作者角色/頭銜', '目次DO類型', '目次篇目頁碼', '目次篇名', '目次數位物件檔案名稱/URL',
  '西元出版日期(完整)', '出版年', '出版月', '出版日', '原始出版日期', '條碼號', '館藏地', '來源資訊', '關連期刊ID', '語言', '典藏單位', '主題展', '特色典藏',
  '目錄顯示', '上架日期', '下架日期', '目錄顯示限制', '數位物件前台開放權限', '館內開放日期', '數位物件前台下架日期', '數位物件開放限制', '前台可否下載',
  '可閱覽使用者', '數位物件檔案名稱', '檔案上傳', '是否製作浮水印'];
// 載體編目裡和 Excel 欄名相同、整期共用的欄位（卷號與出版日期另外依期處理）
const XLS_META_KEYS = ['刊名', '報刊名第一字', '報刊第一字筆畫', '關鍵詞主題', '專刊名稱', '刊期', '出版者', '出版地', '條碼號',
  '語言', '典藏單位', '主題展', '目錄顯示', '數位物件前台開放權限', '數位物件開放限制', '前台可否下載', '是否製作浮水印'];

$book = get_book();
$action = (string)($_REQUEST['action'] ?? 'info');
$meta = read_json_file(book_file($book, 'meta'), []);
$index = read_json_file(book_file($book, 'index'), []);
$pageno = read_json_file(book_file($book, 'pageno'), []);
$images = list_images($book);
$labels = array_keys($images);
$saved = read_json_file(book_file($book, 'xlsissue'), []);

// 影像編號「條碼-卷-期-頁」（例如 30550140142652-00018-00001-00003）→ 期別鍵 "18-1"；認不出來的都歸到同一期（鍵 ""）
function xls_issue_key($label) {
  return preg_match('/-(\d{5})-(\d{5})-\d{4,5}$/', (string)$label, $m) ? (int)$m[1] . '-' . (int)$m[2] : '';
}
function xls_issue_label($key) {
  if ($key === '') return '全部';
  [$v, $i] = explode('-', $key);
  return ($v !== '0' ? '卷 ' . $v . ' ' : '') . '期 ' . $i;
}
// 篇目依篇目樹的順序（先父後子、同層依 sort）攤平
function xls_ordered($index) {
  $kids = [];
  foreach ($index as $uid => $n) $kids[(string)($n['pid'] ?? 'start')][] = $uid;
  foreach ($kids as &$list) usort($list, fn($a, $b) => ((int)($index[$a]['sort'] ?? 0)) <=> ((int)($index[$b]['sort'] ?? 0)));
  unset($list);
  $out = []; $seen = [];
  $walk = function ($pid) use (&$walk, &$out, &$seen, $kids) {
    foreach ($kids[$pid] ?? [] as $uid) { if (isset($seen[$uid])) continue; $seen[$uid] = 1; $out[] = $uid; $walk($uid); }
  };
  $walk('start');
  foreach (array_keys($index) as $uid) if (!isset($seen[$uid])) $out[] = (string)$uid; // 父節點不見的孤兒也匯出
  return $out;
}
// 一筆篇目涵蓋的影像（依影像順序）
function xls_pages($n, $labels) {
  if (!empty($n['page_list']) && is_array($n['page_list'])) return array_values($n['page_list']);
  $p1 = (string)($n['page1'] ?? ''); $p2 = (string)($n['page2'] ?? '') ?: $p1;
  if ($p1 === '') return [];
  $a = array_search($p1, $labels, true); $b = array_search($p2, $labels, true);
  if ($a === false || $b === false || $b < $a) return [$p1];
  return array_slice($labels, $a, $b - $a + 1);
}
// 頁數欄：印刷頁碼的起訖（「2-4」），自訂頁面清單用逗號；都沒有印刷頁碼就留空
function xls_pageno_text($pages, $n, $pageno) {
  $p = array_values(array_filter(array_map(fn($l) => trim((string)($pageno[$l][3] ?? '')), $pages), 'strlen'));
  if (!$p) return '';
  if (!empty($n['page_list'])) return implode(',', array_unique($p));
  $first = $p[0]; $last = $p[count($p) - 1];
  return $first === $last ? $first : $first . '-' . $last;
}
// 各期：篇數、預設卷號與出版日期（只有一期時用載體編目的值；多期時卷號依影像編號推算，出版日期要使用者填）
function xls_issues($order, $index, $labels, $meta, $saved) {
  $count = [];
  foreach ($order as $uid) { $pg = xls_pages($index[$uid], $labels); $k = xls_issue_key($pg[0] ?? ''); $count[$k] = ($count[$k] ?? 0) + 1; }
  uksort($count, 'strnatcmp');
  $single = count($count) <= 1;
  $out = [];
  foreach ($count as $k => $c) {
    $k = (string)$k;
    $vol = ''; $date = '';
    if ($single) { $vol = (string)($meta['卷號'] ?? ''); $date = (string)($meta['西元出版日期(完整)'] ?? ''); }
    if ($vol === '' && $k !== '') { [$v, $i] = explode('-', $k); $vol = $v !== '0' ? $v . ':' . $i : $i; }
    if (isset($saved[$k])) { $vol = (string)($saved[$k]['vol'] ?? $vol); $date = (string)($saved[$k]['date'] ?? $date); }
    $out[] = ['key' => $k, 'label' => xls_issue_label($k), 'count' => $c, 'vol' => $vol, 'date' => $date];
  }
  return $out;
}
function xls_filename($book, $meta) {
  $name = basename(str_replace('\\', '/', $book));
  $name = preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]/u', '_', $name);
  return trim($name, ' .') . '.xlsx';
}

// ---- 最小的 xlsx 產生器（xlsx 是 zip 包 XML；不靠 PHP 的 zip 擴充，用 zlib 的 gzdeflate 自己打包）----
function xls_cell_text($v) {
  $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', str_replace("\r\n", "\n", (string)$v));
  return htmlspecialchars($v, ENT_QUOTES | ENT_XML1, 'UTF-8');
}
function xls_col($i) { $s = ''; for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s; return $s; }
function xls_sheet($rows) {
  $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
    . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><sheetData>';
  foreach ($rows as $r => $row) {
    $x .= '<row r="' . ($r + 1) . '">';
    foreach ($row as $c => $v) {
      if ((string)$v === '') continue;
      $ref = xls_col($c) . ($r + 1);
      $x .= '<c r="' . $ref . '" t="inlineStr"' . ($r === 0 ? ' s="1"' : '') . '><is><t xml:space="preserve">' . xls_cell_text($v) . '</t></is></c>';
    }
    $x .= '</row>';
  }
  return $x . '</sheetData></worksheet>';
}
function xls_zip($files) {
  $data = ''; $dir = ''; $n = 0;
  $t = getdate(); $dosTime = ($t['hours'] << 11) | ($t['minutes'] << 5) | intdiv($t['seconds'], 2);
  $dosDate = (($t['year'] - 1980) << 9) | ($t['mon'] << 5) | $t['mday'];
  foreach ($files as $name => $raw) {
    $zip = gzdeflate($raw, 6); $crc = crc32($raw); $off = strlen($data);
    $head = pack('vvvvvVVVv', 20, 0x0800, 8, $dosTime, $dosDate, $crc, strlen($zip), strlen($raw), strlen($name));
    $data .= "PK\x03\x04" . $head . pack('v', 0) . $name . $zip;
    $dir .= "PK\x01\x02" . pack('v', 20) . $head . pack('vvvvVV', 0, 0, 0, 0, 0, $off) . $name;
    $n++;
  }
  return $data . $dir . "PK\x05\x06" . pack('vvvvVVv', 0, 0, $n, $n, strlen($dir), strlen($data), 0);
}
function xls_build($rows) {
  return xls_zip([
    '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
    '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
    'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>',
    'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
    'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="12"/><name val="新細明體"/></font><font><b/><sz val="12"/><name val="新細明體"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs></styleSheet>',
    'xl/worksheets/sheet1.xml' => xls_sheet($rows),
  ]);
}

$order = xls_ordered($index);
if (!$order) out('這一期還沒有篇目，請先在「篇目目錄」建立篇目', 400);
$dir = __DIR__ . DIRECTORY_SEPARATOR . 'excel';
$file = xls_filename($book, $meta);

if ($action === 'info') {
  out_json(['issues' => xls_issues($order, $index, $labels, $meta, $saved), 'file' => $file, 'exists' => is_file($dir . DIRECTORY_SEPARATOR . $file)]);
}

if ($action === 'make') {
  require_post();
  $in = read_json_post('issues', 500);
  $issues = [];
  foreach (xls_issues($order, $index, $labels, $meta, $saved) as $is) {
    $v = $in[$is['key']] ?? [];
    $issues[$is['key']] = ['vol' => clean_text(trim((string)($v['vol'] ?? $is['vol']))), 'date' => clean_text(to_halfwidth_digits(trim((string)($v['date'] ?? $is['date']))))];
  }
  $warn = [];
  foreach ($issues as $k => $v) {
    if ($v['date'] !== '' && !preg_match('/^\d{4}(-\d{1,2}(-\d{1,2})?)?$/', $v['date'])) out('出版日期格式不正確（' . xls_issue_label($k) . '）：請寫成 1960-02-29、1960-02 或 1960', 400);
    if ($v['date'] === '') $warn[] = xls_issue_label($k) . ' 沒有出版日期';
  }
  write_json_file(book_file($book, 'xlsissue'), $issues);

  $col = array_flip(XLS_COLUMNS);
  $rows = [XLS_COLUMNS];
  $noImg = 0; $noPno = 0;
  foreach ($order as $uid) {
    $n = $index[$uid];
    $pages = xls_pages($n, $labels);
    $iss = $issues[xls_issue_key($pages[0] ?? '')] ?? ['vol' => '', 'date' => ''];
    $row = array_fill(0, count(XLS_COLUMNS), '');
    foreach (XLS_META_KEYS as $k) $row[$col[$k]] = (string)($meta[$k] ?? '');
    if ($row[$col['條碼號']] === '' && preg_match('/^(\d{8,})-/', (string)($pages[0] ?? ''), $m)) $row[$col['條碼號']] = $m[1]; // 沒填就用影像編號開頭的條碼
    $row[$col['主要題名']] = (string)($n['title'] ?? '');
    $row[$col['作者']] = (string)($n['author'] ?? '');
    $row[$col['作者角色頭銜']] = (string)($n['author_app'] ?? '');
    $row[$col['專欄名稱']] = (string)($n['column_name'] ?? '');
    $row[$col['是否為廣告']] = empty($n['if_cm']) ? '否' : '是';
    $row[$col['頁數']] = xls_pageno_text($pages, $n, $pageno);
    $row[$col['卷號']] = $iss['vol'];
    $d = explode('-', $iss['date']);
    $row[$col['西元出版日期(完整)']] = count($d) === 3 ? sprintf('%04d-%02d-%02d', $d[0], $d[1], $d[2]) : $iss['date'];
    $row[$col['出版年']] = $d[0] ?? '';
    $row[$col['出版月']] = isset($d[1]) ? sprintf('%02d', $d[1]) : '';
    $row[$col['出版日']] = isset($d[2]) ? sprintf('%02d', $d[2]) : '';
    $row[$col['數位物件檔案名稱']] = implode("\n", $pages);
    $row[$col['檔案上傳']] = implode("\n", array_map(fn($l) => $images[$l] ?? $l . '.jpg', $pages));
    if (!$pages) $noImg++;
    if ($pages && $row[$col['頁數']] === '') $noPno++;
    $rows[] = $row;
  }
  if ($noImg) $warn[] = $noImg . ' 筆篇目沒有對應影像';
  if ($noPno) $warn[] = $noPno . ' 筆篇目沒有印刷頁碼（頁數欄空白）';
  if (($meta['刊名'] ?? '') === '') $warn[] = '載體編目沒有填刊名';

  ensure_dir($dir);
  $path = $dir . DIRECTORY_SEPARATOR . $file;
  $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
  if (file_put_contents($tmp, xls_build($rows)) === false || !@rename($tmp, $path)) {
    @unlink($tmp);
    out('存不了 Excel：如果這個檔案正在 Excel 裡開著，請先關掉再匯出', 500);
  }
  out_json(['file' => $file, 'rows' => count($rows) - 1, 'warnings' => $warn]);
}

out('不認得的動作', 400);
