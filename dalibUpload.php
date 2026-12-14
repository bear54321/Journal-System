<?php
// 數位典藏上傳（excel/ 資料夾裡的編目 Excel → 數位典藏整合平台後台）
//   dalibUpload.php?action=list                         → {files:[{name,size,mtime,last}], ready, problem}
//   POST action=run, f=<檔名>, mode=check|insert|update, type=journal…, force=1
//                                                        → 執行 dalib_upload.py，回傳 {result, log}
// 實際的登入、上傳、查上傳歷史紀錄都在 dalib_upload.py（命令列也能單獨用）；這裡只負責叫它、記下每個檔案最近一次的結果。
// 帳密在 config.local.php（DALIB_USER、DALIB_PASS），只留在伺服器。上傳會寫入正式系統：先用「僅檢查」。
require_once __DIR__ . '/lib.php';
require_full_app(); // 只開放期刊目次時不能用（config.php 的 APP_MODULES）
date_default_timezone_set('Asia/Taipei'); // 隨附的 PHP 沒設時區（預設 UTC），檔案時間會差 8 小時

$dir = __DIR__ . DIRECTORY_SEPARATOR . 'excel';
$logPath = $dir . DIRECTORY_SEPARATOR . '.upload-log.json';
$python = __DIR__ . DIRECTORY_SEPARATOR . 'ocr' . DIRECTORY_SEPARATOR . 'python' . DIRECTORY_SEPARATOR . 'python.exe';
const DALIB_TYPES = ['journal', 'paper', 'gazztte', 'clip', 'book', 'archives'];
const DALIB_MODES = ['check', 'insert', 'update'];

// 只認資料夾裡實際掃到的 .xlsx，使用者輸入不會直接組成路徑
function dalib_files($dir) {
  $found = [];
  if (is_dir($dir)) foreach (scandir($dir) as $f) {
    if ($f[0] === '.' || substr($f, 0, 2) === '~$' || strtolower(pathinfo($f, PATHINFO_EXTENSION)) !== 'xlsx') continue;
    if (is_file($dir . DIRECTORY_SEPARATOR . $f)) $found[] = $f;
  }
  usort($found, 'strnatcasecmp');
  return $found;
}
function dalib_problem($python) {
  if (!is_file($python)) return '找不到隨附的 Python（ocr\\python），請先執行 ocr\\install-ocr.bat';
  if (DALIB_USER === '' || DALIB_PASS === '') return '還沒設定後台帳密：請在 config.local.php 加上 DALIB_USER、DALIB_PASS（寫法見 config.local.example.php）';
  if (!function_exists('proc_open')) return '這台伺服器的 PHP 不允許執行外部程式，請改用命令列的 dalib_upload.bat';
  return '';
}

$action = (string)($_REQUEST['action'] ?? 'list');

if ($action === 'list') {
  $log = read_json_file($logPath, []);
  $files = [];
  foreach (dalib_files($dir) as $f) {
    $p = $dir . DIRECTORY_SEPARATOR . $f;
    $files[] = ['name' => $f, 'size' => filesize($p), 'mtime' => date('Y-m-d H:i', filemtime($p)), 'last' => $log[$f] ?? null];
  }
  out_json(['files' => $files, 'problem' => dalib_problem($python)]);
}

if ($action === 'run') {
  require_post();
  $f = (string)($_POST['f'] ?? '');
  if (!in_array($f, dalib_files($dir), true)) out('excel 資料夾裡找不到這個檔案，請按「重新整理」', 400);
  $mode = (string)($_POST['mode'] ?? 'check');
  $type = (string)($_POST['type'] ?? 'journal');
  if (!in_array($mode, DALIB_MODES, true)) out('上傳方式不正確', 400);
  if (!in_array($type, DALIB_TYPES, true)) out('資料類型不正確', 400);
  $problem = dalib_problem($python);
  if ($problem !== '') out($problem, 400);

  @set_time_limit(0); // 後台處理一個檔案可能要好幾分鐘
  $cmd = [$python, '-I', 'dalib_upload.py', '--json', '--type', $type, '--mode', $mode];
  if (!empty($_POST['force'])) $cmd[] = '--force';
  // 檔名從標準輸入傳（UTF-8 JSON），避開 Windows 命令列的中文編碼問題；工作目錄是本資料夾，所以用相對路徑
  $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__, null, ['bypass_shell' => true]);
  if (!is_resource($proc)) out('無法執行上傳程式（dalib_upload.py）', 500);
  fwrite($pipes[0], json_encode(['excel/' . $f], JSON_UNESCAPED_UNICODE));
  fclose($pipes[0]);
  $stdout = stream_get_contents($pipes[1]);
  $stderr = stream_get_contents($pipes[2]);
  fclose($pipes[1]); fclose($pipes[2]);
  proc_close($proc);

  $result = null; $lines = [];
  foreach (preg_split('/\r?\n/', (string)$stdout) as $line) {
    if (strpos($line, '@@RESULT ') === 0) $result = json_decode(substr($line, 9), true);
    else $lines[] = $line;
  }
  $logText = trim(implode("\n", $lines) . ($stderr !== '' ? "\n" . $stderr : ''));
  if (!is_array($result)) out('上傳程式沒有正常結束：' . mb_substr($logText, -800), 500);

  $r = $result['results'][0] ?? null;
  $last = ['time' => date('Y-m-d H:i:s'), 'mode' => $mode, 'type' => $type,
           'ok' => (bool)($r['ok'] ?? false), 'status' => (string)($r['status'] ?? ''),
           'error' => (string)($r['error'] ?? $result['error'] ?? ''), 'history_url' => (string)($r['history_url'] ?? ''),
           'rows' => $r['rows'] ?? null, 'error_rows' => $r['error_rows'] ?? null,
           'errors' => array_slice($r['errors'] ?? [], 0, 5)];
  if ($r !== null) { // 登入失敗等沒處理到檔案的情況不記
    with_lock($dir, function () use ($logPath, $f, $last) {
      $log = read_json_file($logPath, []);
      $log[$f] = $last;
      write_json_file($logPath, $log);
    });
  }
  out_json(['result' => $last, 'log' => $logText]);
}

out('不認得的動作', 400);
