<?php
// 期刊目次檔案（toc/ 資料夾裡的圖檔與 PDF）
//   uploadToc.php?action=list            → [{name, size, type}]
//   uploadToc.php?action=file&f=<檔名>    → 回傳檔案內容（預覽用）
//   POST action=dryrun, f=<檔名>         → 試送：登入後台、用 ISSN（沒有就用刊名）找期刊、檢查重複，但不儲存
//   POST action=upload, f=<檔名>         → 登入圖書館後台（lib.mh.sinica.edu.tw/libAdmin）並送出「新增目次」表單（JournalItem_save.action）
//        加 cropped=1 與檔案欄位 file     → 附件改用畫面產生的裁切後檔案（PDF 或 JPEG），不用資料夾裡的原檔
//   POST action=info|savemeta|attach     → 這個檔案的欄位資料、儲存欄位、加附件
//   action=getdir | POST action=setdir dir=<完整路徑，空白＝預設 toc/>  → 讀取／設定資料來源資料夾
// 後台沒有 API，這裡依瀏覽器送出的表單請求模擬；帳密在 config.local.php（TOC_SITE_USER、TOC_SITE_PASS），只留在伺服器。
require_once __DIR__ . '/lib.php';

$TYPES = IMAGE_TYPES + ['pdf' => 'application/pdf']; // 影像種類用 lib.php 那一份，再加上 PDF
// 資料來源資料夾：預設是本資料夾下的 toc/；使用者可在畫面左側改成電腦上任一個資料夾（完整路徑），記在 data/toc_dir.json
// （這個系統的 PHP 在本機執行，所以填的是「執行本系統的這台電腦」上的路徑）。只認資料夾裡的 PDF／圖檔。
$defaultDir = __DIR__ . DIRECTORY_SEPARATOR . 'toc';
$dirCfgPath = DATA_DIR . DIRECTORY_SEPARATOR . 'toc_dir.json';
$cfgDir = (string)(read_json_file($dirCfgPath, [])['dir'] ?? '');
$dir = $cfgDir !== '' ? $cfgDir : $defaultDir;
$logPath = $dir . DIRECTORY_SEPARATOR . '.upload-log.json';

// 只認資料夾裡實際掃到的檔名，使用者輸入不會直接組成路徑
function toc_files($dir, $TYPES) {
  $found = [];
  if (is_dir($dir)) foreach (scandir($dir) as $f) {
    $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
    if ($f[0] !== '.' && is_file($dir . DIRECTORY_SEPARATOR . $f) && isset($TYPES[$ext])) $found[$f] = $TYPES[$ext];
  }
  uksort($found, 'strnatcasecmp');
  return $found;
}

// 送出的內容超過 php.ini 的 post_max_size 時，PHP 會把整個表單丟掉（$_POST 是空的），不擋的話會被當成 action=list
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0)
  out('送出的檔案太大，伺服器沒有收到（請調高 php.ini 的 post_max_size 與 upload_max_filesize，或取消勾選「上傳裁切後的檔案」改傳原檔）', 413);

$action = (string)($_REQUEST['action'] ?? 'list');

// 「瀏覽…」：在執行本系統的這台 Windows 電腦上，用系統內建的「選擇資料夾」視窗（和檔案總管的開啟檔案視窗同款）選資料夾，回傳完整路徑。
// 瀏覽器自己的資料夾選擇器拿不到完整路徑，所以由本機 PHP 叫出視窗；只有從本機（127.0.0.1／::1）連線才允許，別台電腦連進來不會在伺服器上跳出視窗。
// 取消回傳 {"dir":""}。視窗開著時 php -S（單執行緒）會暫時無法處理其他請求，關掉視窗就恢復。
if ($action === 'pickdir') {
  require_post();
  if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) || PHP_OS_FAMILY !== 'Windows') out('只有在執行本系統的這台 Windows 電腦上才能開啟資料夾視窗，請直接輸入路徑', 400);
  if (!function_exists('exec') || in_array('exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true)) out('這台伺服器的 PHP 不允許開啟資料夾視窗，請直接輸入路徑', 400);
  @set_time_limit(0);
  $init = trim((string)($_POST['dir'] ?? ''), " \t\r\n\"'");
  if ($init === '' || !is_dir($init)) $init = is_dir($dir) ? $dir : '';
  $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tocpick-' . bin2hex(random_bytes(6));
  $ps1 = $tmp . '.ps1'; $res = $tmp . '.txt';
  $cs = <<<'CS'
using System;
using System.Runtime.InteropServices;
public static class FolderPick {
  [ComImport, Guid("DC1C5A9C-E88A-4dde-A5A1-60F82A20AEF7")] class FileOpenDialogCom {}
  [ComImport, Guid("42f85136-db7e-439c-85f1-e4075d135fc8"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
  interface IFileDialog {
    [PreserveSig] int Show(IntPtr parent);
    void SetFileTypes(uint c, IntPtr t); void SetFileTypeIndex(uint i); void GetFileTypeIndex(out uint i);
    void Advise(IntPtr p, out uint c); void Unadvise(uint c);
    void SetOptions(uint o); void GetOptions(out uint o);
    void SetDefaultFolder(IShellItem s); void SetFolder(IShellItem s); void GetFolder(out IShellItem s); void GetCurrentSelection(out IShellItem s);
    void SetFileName([MarshalAs(UnmanagedType.LPWStr)] string n); void GetFileName([MarshalAs(UnmanagedType.LPWStr)] out string n);
    void SetTitle([MarshalAs(UnmanagedType.LPWStr)] string t); void SetOkButtonLabel([MarshalAs(UnmanagedType.LPWStr)] string t); void SetFileNameLabel([MarshalAs(UnmanagedType.LPWStr)] string t);
    void GetResult(out IShellItem s);
  }
  [ComImport, Guid("43826d1e-e718-42ee-bc55-a1e261c37bfe"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
  interface IShellItem {
    void BindToHandler(IntPtr pbc, ref Guid bhid, ref Guid riid, out IntPtr ppv); void GetParent(out IShellItem p);
    void GetDisplayName(uint sigdn, [MarshalAs(UnmanagedType.LPWStr)] out string name); void GetAttributes(uint mask, out uint attr); void Compare(IShellItem o, uint hint, out int order);
  }
  [DllImport("shell32.dll", CharSet = CharSet.Unicode, PreserveSig = false)]
  static extern void SHCreateItemFromParsingName(string path, IntPtr pbc, ref Guid riid, out IShellItem item);
  [DllImport("user32.dll")] static extern bool SetForegroundWindow(IntPtr h);
  [DllImport("user32.dll")] static extern bool BringWindowToTop(IntPtr h);
  [DllImport("user32.dll")] static extern IntPtr GetForegroundWindow();
  [DllImport("user32.dll")] static extern uint GetWindowThreadProcessId(IntPtr h, out uint pid);
  [DllImport("user32.dll")] static extern bool AttachThreadInput(uint a, uint b, bool attach);
  [DllImport("kernel32.dll")] static extern uint GetCurrentThreadId();
  [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern IntPtr FindWindow(string cls, string title);
  static volatile bool done;
  // 背景程序（php 叫出來的 powershell）沒有「前景權限」，視窗預設會被瀏覽器蓋住。
  // 做法：另開一條執行緒等選擇視窗出現，依序試：①把輸入佇列暫時接到前景視窗的執行緒再 SetForegroundWindow ②WScript.Shell 的 AppActivate
  static void Front(IntPtr h) {
    uint pid; uint ft = GetWindowThreadProcessId(GetForegroundWindow(), out pid), ct = GetCurrentThreadId();
    bool at = ft != 0 && ft != ct && AttachThreadInput(ct, ft, true);
    SetForegroundWindow(h); BringWindowToTop(h);
    if (at) AttachThreadInput(ct, ft, false);
  }
  static void Raise(string title) {
    for (int i = 0; i < 100 && !done; i++) {
      System.Threading.Thread.Sleep(100);
      IntPtr h = FindWindow(null, title);
      if (h != IntPtr.Zero) {
        Front(h); if (GetForegroundWindow() == h) return;
        try { object sh = Activator.CreateInstance(Type.GetTypeFromProgID("WScript.Shell")); sh.GetType().InvokeMember("AppActivate", System.Reflection.BindingFlags.InvokeMethod, null, sh, new object[] { title }); } catch { }
        if (GetForegroundWindow() == h) return;
      }
    }
  }
  static int Run(IntPtr owner, string title, string init, out string path) {
    path = "";
    IFileDialog dlg = (IFileDialog)new FileOpenDialogCom();
    uint o; dlg.GetOptions(out o); dlg.SetOptions(o | 0x20 | 0x40); // 只選資料夾、只選檔案系統路徑
    dlg.SetTitle(title);
    if (!string.IsNullOrEmpty(init) && System.IO.Directory.Exists(init)) {
      Guid g = new Guid("43826d1e-e718-42ee-bc55-a1e261c37bfe"); IShellItem si;
      SHCreateItemFromParsingName(init, IntPtr.Zero, ref g, out si); dlg.SetFolder(si);
    }
    int hr = dlg.Show(owner);
    if (hr == 0) { IShellItem r; dlg.GetResult(out r); r.GetDisplayName(0x80058000, out path); }
    return hr;
  }
  public static string Pick(IntPtr owner, string title, string init) {
    done = false;
    var t = new System.Threading.Thread(() => Raise(title)); t.SetApartmentState(System.Threading.ApartmentState.STA); t.IsBackground = true; t.Start();
    string path; int hr;
    try { hr = Run(owner, title, init, out path); } finally { done = true; }
    if (hr == unchecked((int)0x800704C7)) return ""; // 使用者按取消
    if (hr != 0) throw new Exception("視窗錯誤碼 0x" + hr.ToString("X"));
    return path;
  }}
CS;
  $script = "\$ErrorActionPreference = 'Stop'\nAdd-Type -AssemblyName System.Windows.Forms\nAdd-Type -TypeDefinition @'\n" . $cs . "\n'@\n"
    . "\$f = New-Object System.Windows.Forms.Form; \$f.TopMost = \$true; \$f.ShowInTaskbar = \$false; \$f.Opacity = 0; \$f.Show() # 隱形的最上層視窗當擁有者，讓選擇視窗出現在瀏覽器前面\n"
    . "try { \$r = [FolderPick]::Pick(\$f.Handle, '選擇資料來源資料夾', '" . str_replace("'", "''", $init) . "') } catch { \$r = 'ERR:' + \$_.Exception.Message } finally { \$f.Close() }\n"
    . "[IO.File]::WriteAllText('" . str_replace("'", "''", $res) . "', [string]\$r, (New-Object Text.UTF8Encoding \$false))\n";
  file_put_contents($ps1, "\xEF\xBB\xBF" . $script); // 加 BOM，Windows PowerShell 5.1 才會用 UTF-8 讀中文
  $outLines = []; $code = 0;
  exec('powershell.exe -NoProfile -NonInteractive -STA -ExecutionPolicy Bypass -File "' . $ps1 . '" 2>&1', $outLines, $code);
  $picked = is_file($res) ? trim((string)file_get_contents($res)) : null;
  @unlink($ps1); @unlink($res);
  if ($picked === null) out('無法開啟資料夾視窗，請直接輸入路徑', 500);
  if (strncmp($picked, 'ERR:', 4) === 0) out('無法開啟資料夾視窗（' . substr($picked, 4) . '），請直接輸入路徑', 500);
  out_json(['dir' => $picked]);
}

if ($action === 'getdir') out_json(['dir' => $cfgDir, 'default' => $defaultDir, 'effective' => $dir, 'exists' => is_dir($dir), 'writable' => is_dir($dir) && is_writable($dir)]);
if ($action === 'setdir') {
  require_post();
  $in = trim((string)($_POST['dir'] ?? ''), " \t\r\n\"'"); // 從檔案總管「複製為路徑」貼上會帶雙引號
  if ($in === '') { write_json_file($dirCfgPath, []); out_json(['dir' => '', 'default' => $defaultDir, 'effective' => $defaultDir, 'exists' => is_dir($defaultDir), 'writable' => is_dir($defaultDir) && is_writable($defaultDir)]); }
  if (strpos($in, "\0") !== false || !preg_match('#^([A-Za-z]:[\\\\/]|\\\\\\\\|/)#', $in)) out('請輸入完整路徑（例如 D:\\掃描\\期刊目次）', 400);
  $real = realpath($in);
  if ($real === false || !is_dir($real)) out('找不到這個資料夾：' . $in . '（請確認路徑，而且要在執行本系統的這台電腦上）', 400);
  write_json_file($dirCfgPath, ['dir' => $real]);
  out_json(['dir' => $real, 'default' => $defaultDir, 'effective' => $real, 'exists' => true, 'writable' => is_writable($real)]);
}

if ($action === 'list' && $cfgDir !== '' && !is_dir($dir)) out('找不到設定的資料夾：' . $dir . '（請到左側重新選擇路徑，或按「用預設」）', 404);
$files = toc_files($dir, $TYPES);

if ($action === 'list') {
  $list = [];
  $all = read_json_file($dir . DIRECTORY_SEPARATOR . '.meta.json', []);
  // ai：做過 AI 辨識（清單顯示 🤖）；saved：已人工按過「儲存」
  foreach ($files as $f => $t) {
    $item = ['name' => $f, 'size' => filesize($dir . DIRECTORY_SEPARATOR . $f), 'type' => $t, 'ai' => !empty($all[$f]['AI辨識']), 'saved' => !empty($all[$f]['建立時間'])];
    if ($item['ai'] && !$item['saved']) $item['draft'] = $all[$f]; // 草稿欄位：畫面不用另外查就能先填上
    $list[] = $item;
  }
  out_json($list);
}

$metaPath = $dir . DIRECTORY_SEPARATOR . '.meta.json';
// 建立者／更新者：本系統沒有登入機制，抓不到個別使用者，改用上傳到後台的帳號（config.local.php 的 TOC_SITE_USER），和後台記錄的建立者一致
$who = TOC_SITE_USER !== '' ? TOC_SITE_USER : ((string)($_SERVER['REMOTE_USER'] ?? '') ?: 'local');

// 附件：把選的檔案存進 toc/（不覆蓋同名檔）
if ($action === 'attach') {
  require_post();
  $up = $_FILES['file'] ?? null;
  if (!$up || $up['error'] !== UPLOAD_ERR_OK) out('上傳失敗', 400);
  $base = preg_replace('/[\x00-\x1f\\\\\/:*?"<>|]/u', '_', basename((string)$up['name']));
  $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
  if ($base === '' || $base[0] === '.' || !isset($TYPES[$ext])) out('只接受 PDF 或圖檔（jpg、png、gif、webp）', 400);
  if ($up['size'] > 100 * 1024 * 1024) out('檔案超過 100 MB', 400);
  ensure_dir($dir);
  $stem = pathinfo($base, PATHINFO_FILENAME); $n = 0; $final = $base;
  while (file_exists($dir . DIRECTORY_SEPARATOR . $final)) $final = $stem . '-' . (++$n) . '.' . $ext;
  if (!move_uploaded_file($up['tmp_name'], $dir . DIRECTORY_SEPARATOR . $final)) out('儲存失敗', 500);
  out_json(['name' => $final]);
}

$name = (string)($_REQUEST['f'] ?? '');
if (!isset($files[$name])) out('找不到這個檔案', 404);
$path = $dir . DIRECTORY_SEPARATOR . $name;

if ($action === 'file') {
  header('Content-Type: ' . $files[$name]);
  header('Content-Length: ' . filesize($path));
  header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode($name));
  header('Cache-Control: private, max-age=300');
  readfile($path);
  exit;
}

$log = read_json_file($logPath, []);
const TOC_META_FIELDS = ['刊名', 'ISSN', '狀態', '卷', '期', '號', '年', '月', '新到狀態'];
$allMeta = read_json_file($metaPath, []);
if ($action === 'status') out_json($log[$name] ?? new stdClass());
if ($action === 'info') out_json(['meta' => $allMeta[$name] ?? new stdClass(), 'upload' => $log[$name] ?? new stdClass()]);
// AI 辨識草稿：只記欄位和「做過 AI 辨識」的時間，不改檔名、不算已儲存；已經有值的欄位不覆蓋（人工填的優先）
if ($action === 'aidraft') {
  require_post();
  $in = read_json_post('meta');
  $note = clean_text(mb_substr(trim((string)($_POST['model'] ?? '')), 0, 80));
  $merged = [];
  with_lock($dir, function () use ($metaPath, $name, $in, $note, &$merged) {
    $a = read_json_file($metaPath, []); $m = $a[$name] ?? [];
    foreach (['刊名', 'ISSN', '卷', '期', '號', '年', '月'] as $k) {
      if (!empty($m[$k]) || !isset($in[$k]) || !is_scalar($in[$k])) continue;
      $v = clean_text(trim((string)$in[$k]));
      if ($v !== '') $m[$k] = $k === '刊名' ? (to_trad_offline($v) ?: $v) : $v;
    }
    $m['AI辨識'] = date('Y-m-d H:i:s'); $m['AI模型'] = $note;
    $a[$name] = $m; write_json_file($metaPath, $a); $merged = $m;
  });
  out_json($merged); // 回傳合併後的草稿，畫面直接拿來填欄位
}
if ($action === 'savemeta') {
  require_post();
  $in = read_json_post('meta');
  $m = $allMeta[$name] ?? [];
  foreach (TOC_META_FIELDS as $k) if (isset($in[$k]) && is_scalar($in[$k])) $m[$k] = clean_text(trim((string)$in[$k]));
  if (!empty($m['刊名'])) $m['刊名'] = to_trad_offline($m['刊名']) ?: $m['刊名']; // 刊名一律存繁體（手動輸入、框選填入的也一樣）
  $now = date('Y-m-d H:i:s');
  if (empty($m['建立時間'])) { $m['建立者'] = $who; $m['建立時間'] = $now; }
  unset($m['更新者'], $m['更新時間']); // 這個系統只「新增」目次到後台，不會更新後台的資料，所以更新者／更新時間一律留空
  // 儲存後把 toc/ 裡的檔名改成「刊名-年月-第O期」（如 齊魯學刊-202605-第3期.pdf）；刊名、年、月、期沒填齊就不改
  $newName = $name; $note = '';
  $jn0 = (string)($m['刊名'] ?? '');
  // 中文刊名去掉所有空白；英文刊名保留單字間的空白（壓成一個），檔名才讀得懂
  $jn = trim(preg_replace('/[《》「」\\\\\/:*?"<>|]+/u', '', preg_replace('/\s+/u', preg_match('/\p{Han}/u', $jn0) ? '' : ' ', $jn0)));
  $yy = (string)($m['年'] ?? ''); $pp = (string)($m['期'] ?? '');
  // 月：單一月份 1～12、合刊範圍「4-6」（檔名用範圍的第一個月），或季節等文字（春、Spring；檔名照寫）
  $month = mb_substr(to_halfwidth_digits((string)($m['月'] ?? '')), 0, 30);
  $month = preg_replace('/^(\d{1,2}(?:-\d{1,2})?)月$/u', '$1', $month); // 「6月」存成「6」
  if (isset($m['月'])) $m['月'] = $month;
  $isNum = preg_match('/^[\d\s~～－–—-]*$/u', $month); // 只有數字和連接號的，要是合理的月份
  $mm = [];
  $okMonth = $isNum
    ? preg_match('/^(\d{1,2})(?:-(\d{1,2}))?$/', $month, $mm) && (int)$mm[1] >= 1 && (int)$mm[1] <= 12 && (!isset($mm[2]) || ((int)$mm[2] >= (int)$mm[1] && (int)$mm[2] <= 12))
    : $month !== '';
  // 檔名裡的月：數字補成兩位；文字去掉檔名不能用的符號和空白，「/」改成「-」（Spring/Summer → Spring-Summer）
  $fileMonth = $isNum ? sprintf('%02d', (int)($mm[1] ?? 0)) : preg_replace('/[\\\\:*?"<>|\s]+/u', '', str_replace('/', '-', $month));
  // 刊名、年（四位）、月、期為必填；畫面上已先檢查，這裡再擋一次
  if ($jn === '' || !preg_match('/^\d{4}$/', $yy) || !$okMonth || $pp === '') out('刊名、年（四位數）、月（數字須為 1～12，合刊可填 4-6；也可填春、Spring 等文字）、期為必填欄位，請填齊後再儲存', 400);
  if ($jn !== '' && preg_match('/^\d{4}$/', $yy) && $okMonth && $pp !== '') {
    $cand = sprintf('%s-%s%s-第%s期.%s', mb_substr($jn, 0, 80), $yy, $fileMonth, preg_replace('/[\\\\\/:*?"<>|\s]+/u', '', $pp), strtolower(pathinfo($name, PATHINFO_EXTENSION)));
    if ($cand !== $name) {
      if (strcasecmp($cand, $name) !== 0 && file_exists($dir . DIRECTORY_SEPARATOR . $cand)) $note = '已有同名檔案「' . $cand . '」，這個檔案沒有改名';
      else $newName = $cand;
    }
  } else $note = '刊名、年、月、期填齊後，儲存時會把檔名改成「刊名-年月-第O期」';
  with_lock($dir, function () use ($dir, $metaPath, $logPath, $name, &$newName, &$note, $m) {
    if ($newName !== $name && !@rename($dir . DIRECTORY_SEPARATOR . $name, $dir . DIRECTORY_SEPARATOR . $newName)) { $note = '檔案改名失敗（可能正被其他程式開啟）'; $newName = $name; }
    $a = read_json_file($metaPath, []); unset($a[$name]); $a[$newName] = $m; write_json_file($metaPath, $a);
    if ($newName !== $name) { $l = read_json_file($logPath, []); if (isset($l[$name])) { $l[$newName] = $l[$name]; unset($l[$name]); write_json_file($logPath, $l); } }
  });
  out_json($m + ['_name' => $newName, '_note' => $note]);
}
if ($action !== 'upload' && $action !== 'dryrun') out('不支援的操作', 400);
require_post();
$dry = $action === 'dryrun';

// 上傳裁切後的檔案（cropped=1）：畫面照預覽的裁切範圍產生（PDF 每頁裁好重新組成 PDF；圖檔是裁好的 JPEG），隨請求送來，
// 用它取代資料夾裡的原檔當附件。原檔不動。試送只帶 cropped=1，不帶檔案。
$useCropped = ($_POST['cropped'] ?? '') === '1';
$upPath = $path; $upType = $files[$name]; $upName = $name;
if ($useCropped && !$dry) {
  $up = $_FILES['file'] ?? null;
  if (!$up) out('沒有收到裁切後的檔案，請重新整理頁面後再試', 400);
  if ($up['error'] === UPLOAD_ERR_INI_SIZE || $up['error'] === UPLOAD_ERR_FORM_SIZE) out('裁切後的檔案太大，伺服器沒有收到（請調高 php.ini 的 upload_max_filesize，或取消勾選「上傳裁切後的檔案」改傳原檔）', 413);
  if ($up['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) out('裁切後的檔案上傳失敗，請再試一次', 400);
  $head = (string)file_get_contents($up['tmp_name'], false, null, 0, 5);
  if (strncmp($head, '%PDF-', 5) === 0) $upType = 'application/pdf';
  elseif (strncmp($head, "\xFF\xD8\xFF", 3) === 0) $upType = 'image/jpeg';
  else out('裁切後的檔案格式不對（只接受 PDF 或 JPEG）', 400);
  $upPath = $up['tmp_name'];
  $upName = $upType === 'application/pdf' ? $name : pathinfo($name, PATHINFO_FILENAME) . '.jpg';
}
$cropNote = $useCropped ? '（裁切後的檔案）' : '';

if (TOC_SITE_USER === '' || TOC_SITE_PASS === '') out('尚未設定後台帳密（請在 config.local.php 設定 TOC_SITE_USER、TOC_SITE_PASS）', 400);
require_curl();

// 後台請求函式（site_call / site_login / site_rows）放在 tocsite.php，查詢期刊（lookupJournal.php）也共用
require_once __DIR__ . '/tocsite.php';

$m = $allMeta[$name] ?? [];
$v = function ($k) use ($m) { return trim((string)($m[$k] ?? '')); };
$result = null;
try {
  foreach (['期', '年', '月'] as $need) if ($v($need) === '') throw new RuntimeException("請先填寫並儲存「{$need}」");
  if ($v('ISSN') === '' && $v('刊名') === '') throw new RuntimeException('請先填寫「刊名」或「ISSN」（後台靠它找出是哪一本期刊）');
  site_login();
  $matchNote = ''; // 刊名改用「最佳比對」時的說明，會附在試送／上傳的結果訊息後面

  if ($v('ISSN') !== '') { // 有 ISSN：精確查
    $f = ['rqDTO.theme' => '', 'rqDTO.title' => '', 'rqDTO.houseArea' => '', 'rqDTO.area' => '', 'rqDTO.issn' => $v('ISSN'), 'rqDTO.isuse' => '', 'rqDTO.lang' => '', 'rqDTO.frequency' => '', 'rqDTO.barcodeNo' => ''];
    $rows = site_rows('Journal_data.action', 'journalId', $f);
    $exact = array_values(array_filter($rows, function ($x) use ($v) { return trim((string)($x['issn'] ?? '')) === $v('ISSN'); }));
    $rows = $exact ?: $rows;
    if (count($rows) === 0) throw new RuntimeException('找不到 ISSN ' . $v('ISSN') . ' 的期刊');
    if (count($rows) > 1) throw new RuntimeException('ISSN ' . $v('ISSN') . ' 對應到 ' . count($rows) . ' 本期刊，無法判斷');
  } else { // 沒有 ISSN：用刊名查（後台刊名是繁體；優先取名稱完全相同的）
    // 中文刊名去掉所有空白；英文刊名保留單字間的空白
    $tname = trim(preg_replace('/\s+/u', preg_match('/\p{Han}/u', $v('刊名')) ? '' : ' ', preg_replace('/[《》「」]+/u', '', $v('刊名'))));
    $rows = search_journals($tname);
    if (!$rows && ($trad = to_traditional($tname)) !== '' && $trad !== $tname) { $tname = $trad; $rows = search_journals($tname); }
    $exact = array_values(array_filter($rows, function ($x) use ($tname) { return $x['title'] === $tname; }));
    $rows = $exact ?: $rows;
    if (count($rows) !== 1) { // 完全比對沒有唯一結果（找不到，或同時對到好幾本）：改用最佳比對
      require_once __DIR__ . '/tocmatch.php';
      $rank = toc_rank_journals($v('刊名'), 3);
      if (toc_rank_confident($rank)) {
        $rows = [['journalId' => $rank[0]['journalId'], 'title' => $rank[0]['title']]];
        $matchNote = '（刊名「' . $v('刊名') . '」在後台沒有唯一的完全相同結果，已採用最佳比對「' . $rank[0]['title'] . '」，相似度 ' . $rank[0]['score'] . '，請確認是這一本）';
      } elseif ($rank) {
        throw new RuntimeException('刊名「' . $v('刊名') . '」在後台沒有完全相同、也沒有明確最像的一本。最接近的是：' . implode('；', array_map(function ($x) { return '「' . $x['title'] . '」' . ($x['issn'] !== '' ? '（ISSN ' . $x['issn'] . '）' : '') . ' 相似度 ' . $x['score']; }, $rank)) . '。請按「查詢」選一本，或直接填 ISSN');
      } else {
        throw new RuntimeException('後台找不到刊名「' . $v('刊名') . '」（後台刊名是繁體，也可以改填 ISSN）');
      }
    } else {
      $rows = [['journalId' => $rows[0]['journalId'], 'title' => $rows[0]['title']]];
    }
  }
  $jid = $rows[0]['journalId'];
  $jname = (string)($rows[0]['title'] ?? '');

  $dupId = null;
  $items = site_rows('JournalItem_data.action', 'itemId', ['rqDTO.status' => '', 'rqDTO.volume' => '', 'rqDTO.period' => '', 'rqDTO.year' => $v('年'), 'rqDTO.journalId' => $jid]);
  foreach ($items as $x) if (trim((string)($x['volume'] ?? '')) === $v('卷') && trim((string)($x['period'] ?? '')) === $v('期') && trim((string)($x['year'] ?? '')) === $v('年')) { $dupId = $x['itemId']; break; }
  $allowDup = ($_POST['allowdup'] ?? '') === '1'; // 前端勾了「允許重複」才略過重複檢查
  if ($dupId && !$allowDup) throw new RuntimeException("後台已有這一期（itemId {$dupId}），不重複新增（若確定要再新增一筆，請勾選「允許重複」）");
  $dupNote = $dupId ? "（注意：後台已有同一期 itemId {$dupId}，已勾選允許重複）" : '';

  // 新到狀態交接：這一筆是 yes 時，同刊「比這一期舊」、還標 yes 的目次改成 no（後台列表一刊只留最新一期是「新」）。
  // 比這一期新的不動（補登舊期時不會把真正最新的那期改掉）。
  $newYes = $v('新到狀態') !== 'no';
  $olderYes = [];
  if ($newYes) {
    $key = function ($y, $p, $mo) { return [(int)$y, (int)preg_replace('/\D.*$/', '', to_halfwidth_digits((string)$p)), (int)$mo]; };
    $mine = $key($v('年'), $v('期'), $v('月'));
    foreach (site_rows('JournalItem_data.action', 'itemId', ['rqDTO.status' => '', 'rqDTO.volume' => '', 'rqDTO.period' => '', 'rqDTO.year' => '', 'rqDTO.journalId' => $jid]) as $x)
      if (($x['newStatus'] ?? '') === 'yes' && $key($x['year'] ?? '', $x['period'] ?? '', $x['month'] ?? '') < $mine) $olderYes[] = $x;
  }
  $olderLabel = implode('、', array_map(function ($x) { return trim((string)$x['year']) . '年第' . trim((string)$x['period']) . '期'; }, $olderYes));

  $label =($jname !== '' ? "《{$jname}》" : '') . "journalId {$jid}・" . ($v('卷') !== '' ? '卷' . $v('卷') . ' ' : '') . '期' . $v('期') . '・' . $v('年') . '年' . $v('月') . (preg_match('/^[\d-]+$/', $v('月')) ? '月' : '');
  if ($dry) {
    $result = ['time' => date('Y-m-d H:i:s'), 'ok' => true, 'dry' => true, 'message' => '試送通過（未儲存）：將新增到 ' . $label . '，附件 ' . $name . $cropNote . $dupNote . $matchNote . ($olderYes ? '；上傳後會把 ' . $olderLabel . ' 的新到狀態改成 no' : '')];
  } else {
    $data = [
      'rqDTO.status' => $v('狀態'), 'rqDTO.volume' => $v('卷'), 'rqDTO.period' => $v('期'), 'rqDTO.no' => $v('號'),
      'rqDTO.year' => $v('年'), 'rqDTO.month' => $v('月'), 'rqDTO.itemId' => '', 'rqDTO.actionType' => 'add',
      'rqDTO.journalId' => $jid, 'rqDTO.newStatus' => $v('新到狀態') === 'no' ? 'no' : 'yes',
      'files' => new CURLFile($upPath, $upType, $upName),
    ];
    [$body, $http] = site_call(TOC_SITE_BASE . 'JournalItem_save.action', $data, true);
    $j = json_decode($body, true);
    $itemId = is_array($j) ? ($j['result']['itemId'] ?? null) : null;
    if ($http !== 200 || !is_array($j) || ($j['code'] ?? 0) !== 200 || !$itemId) throw new RuntimeException('儲存失敗' . (is_array($j) && !empty($j['msg']) ? '：' . $j['msg'] : "（HTTP {$http}）"));
    // 前一期的新到狀態改 no：照後台「編輯目次」的表單送（先讀回原本欄位，只改 newStatus；不帶檔案，原附件保留）
    $done = []; $failed = [];
    foreach ($olderYes as $x) {
      $lab = trim((string)$x['year']) . '年第' . trim((string)$x['period']) . '期';
      try {
        [$b] = site_call(TOC_SITE_BASE . 'JournalItem_findJournalItem.action', http_build_query(['rqDTO.itemId' => $x['itemId']]), true);
        $o = json_decode($b, true)['result'] ?? null;
        if (!is_array($o)) throw new RuntimeException('讀不到原資料');
        $s = function ($k) use ($o) { return (string)($o[$k] ?? ''); };
        [$b, $h] = site_call(TOC_SITE_BASE . 'JournalItem_save.action', [
          'rqDTO.status' => $s('status'), 'rqDTO.volume' => $s('volume'), 'rqDTO.period' => $s('period'), 'rqDTO.no' => $s('no'),
          'rqDTO.year' => $s('year'), 'rqDTO.month' => $s('month'), 'rqDTO.itemId' => (string)$x['itemId'], 'rqDTO.actionType' => 'edit',
          'rqDTO.journalId' => (string)$jid, 'rqDTO.newStatus' => 'no',
        ], true);
        $r = json_decode($b, true);
        if ($h !== 200 || ($r['code'] ?? 0) !== 200) throw new RuntimeException(is_array($r) && !empty($r['msg']) ? $r['msg'] : "HTTP {$h}");
        $done[] = $lab;
      } catch (RuntimeException $e) { $failed[] = $lab . '（' . $e->getMessage() . '）'; }
    }
    $prevNote = ($done ? '；已把 ' . implode('、', $done) . ' 的新到狀態改成 no' : '')
      . ($failed ? '；但 ' . implode('、', $failed) . ' 的新到狀態沒改成功，請到後台手動改成 no' : '');
    $result = ['time' => date('Y-m-d H:i:s'), 'ok' => true, 'dry' => false, 'itemId' => $itemId, 'message' => '已新增到 ' . $label . '（itemId ' . $itemId . '）' . ($useCropped ? '，附件為裁切後的檔案' : '') . $dupNote . $matchNote . $prevNote];
  }
} catch (RuntimeException $e) {
  $result = ['time' => date('Y-m-d H:i:s'), 'ok' => false, 'dry' => $dry, 'message' => $e->getMessage()];
}
with_lock($dir, function () use ($logPath, $name, $result) { $l = read_json_file($logPath, []); $l[$name] = $result; write_json_file($logPath, $l); });
out_json($result);
