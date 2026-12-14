<?php
// 給 eval/tools/smoke-test.js 用：在暫時資料夾（環境變數 SMOKE_DIR）裡執行一支端點，把回應印到 stdout，狀態碼印到 stderr。
// 用法：php smoke_endpoint.php <請求 JSON 檔>   請求：{"endpoint":"saveMeta.php","method":"POST","post":{…},"get":{…}}
// 不會碰真正的 data/ 與 img/（DATA_DIR、IMG_DIR 在載入 config.php 之前就改指到暫時資料夾）。
ini_set('display_errors', 'stderr');
error_reporting(E_ALL);

$root = realpath(__DIR__ . '/../..');
$tmp = getenv('SMOKE_DIR');
if (!$tmp || !is_dir($tmp)) { fwrite(STDERR, "SMOKE_DIR 未設定\n"); exit(2); }
define('DATA_DIR', $tmp . '/data');
define('IMG_DIR', $tmp . '/img');
define('APP_MODULES', 'all'); // 測試要用到全部端點
define('SKIP_LOCAL_CONFIG', true); // 不讀 config.local.php：測試絕不能用到真正的 Gemini 金鑰或後台帳密
if (getenv('SMOKE_OCR_URL')) define('OCR_LOCAL_URL', getenv('SMOKE_OCR_URL')); // 指到測試用的假 OCR 服務

$req = json_decode((string)file_get_contents($argv[1] ?? ''), true);
if (is_array($req) && ($req['endpoint'] ?? '') === '@ensure_initial') { // 不是端點，是 lib.php 的函式（analyze.php 第一次分析時才會呼叫，這裡直接呼叫來測）
  $_REQUEST = $_POST = $req['post'] ?? [];
  require $root . '/lib.php';
  ensure_initial(get_book());
  echo 'ok';
  exit;
}
if (!is_array($req) || !preg_match('/^(page_work\/)?[A-Za-z]+\.php$/', (string)($req['endpoint'] ?? '')) || !is_file($root . '/' . $req['endpoint'])) { fwrite(STDERR, "請求不正確\n"); exit(2); }

$_SERVER['REQUEST_METHOD'] = strtoupper($req['method'] ?? 'POST');
$_GET = $req['get'] ?? [];
$_POST = $req['post'] ?? [];
$_REQUEST = array_merge($_GET, $_POST);

register_shutdown_function(function () { fwrite(STDERR, 'STATUS=' . (http_response_code() ?: 200)); });
require $root . '/' . $req['endpoint'];
