<?php
// 期刊線上編目系統 後端設定
// 資料與影像都放在網站根目錄以外最理想；若不行，請用 .htaccess 擋掉 DATA_DIR

// 篇目、編目、印刷頁碼的存放處（需可寫入）
// （先定義的優先：eval/tools/smoke-test.js 會在載入前改成暫時資料夾，不碰真正的 data/）
if (!defined('DATA_DIR')) define('DATA_DIR', __DIR__ . '/data');

// 影像存放處，結構：IMG_DIR/<期刊名>/<影像編號>.jpg
if (!defined('IMG_DIR')) define('IMG_DIR', __DIR__ . '/img');

// 找不到影像時顯示的預設圖（對應前端 img/show.jpg）
define('IMG_PLACEHOLDER', __DIR__ . '/img/show.jpg');

// 每期保留幾份 saveIndex 歷史版本（避免整期覆蓋後無法還原）；0 = 不保留
define('INDEX_HISTORY_KEEP', 20);

// tmpData 大小上限（位元組）
define('INDEX_MAX_BYTES', 2 * 1024 * 1024);

// AI 辨識（Gemini）：金鑰放在 config.local.php，不要寫在這裡
// （SKIP_LOCAL_CONFIG：eval/tools/smoke-test.js 用，測試不讀這台電腦的金鑰與帳密設定）
if (!defined('SKIP_LOCAL_CONFIG') && is_file(__DIR__ . '/config.local.php')) require_once __DIR__ . '/config.local.php';
// 開放哪些功能：'toc'＝只有「期刊目次」（預設；公開版本用），'all'＝全部（期刊數位化、全文分析、數位典藏上傳…）。
// 館內完整版請在 config.local.php 寫 define('APP_MODULES', 'all');。'toc' 時選單只留期刊目次，數位化的端點一律回「未開放」。
if (!defined('APP_MODULES')) define('APP_MODULES', 'toc');
if (!defined('GEMINI_API_KEY')) define('GEMINI_API_KEY', '');
if (!defined('GEMINI_MODEL')) define('GEMINI_MODEL', 'gemini-3.5-flash');
// 依序嘗試的模型：免費額度（每個模型各自計算，每天有請求次數上限）用完時改用下一個
if (!defined('GEMINI_MODELS')) define('GEMINI_MODELS', [GEMINI_MODEL, 'gemini-3-flash-preview', 'gemini-3.5-flash-lite']); // lite 最便宜但頁碼常常辨識錯誤，排在最後
// 送出前把影像縮到長邊不超過這個像素（需要 GD 擴充），可加快速度並節省額度
if (!defined('ANALYZE_MAX_EDGE')) define('ANALYZE_MAX_EDGE', 2000);
// 本機 OCR 服務（ocr/server.py）的位址；框選辨識選「本機 OCR」時使用
// 題名要合併「欄目標題」的刊物：資料夾路徑裡出現的刊名 => 連接符號（欄目 + 連接符號 + 篇名）。
// 這些刊物的分析會多一個 section_title 欄位（AI 只回報「這一頁版面上印出來的」欄目標題），前端依序組合題名，
// 沒印欄目標題的頁面延用前面最近一頁的欄目，並可用目錄頁校正。目前只有大陸匪情季報（館員已確認「 - 」，前後各一個空格）。
if (!defined('SECTION_TITLE_BOOKS')) define('SECTION_TITLE_BOOKS', ['大陸匪情季報' => ' - ', '共匪暴政實錄' => ' - ']);
// 其中「只有連載小題才合併欄目」的刊物（共匪暴政實錄，館員 2026-11-10 確認）：題名是「十二、暴政點滴 - (四)不祥的預兆」；
// 只有篇名以括號子編號開頭（(四)）的連載小題才接上欄目標題，單一篇名（「十二、春旱影響春耕」）照原樣。欄目標題只印在系列的第一篇，後面的篇延用。
if (!defined('SECTION_SUBNUM_BOOKS')) define('SECTION_SUBNUM_BOOKS', ['共匪暴政實錄']);
// 期刊目次：圖書館後台（libAdmin，沒有 API，uploadToc.php 以表單請求模擬）。帳密請放 config.local.php，不要寫在這裡。
if (!defined('TOC_SITE_BASE')) define('TOC_SITE_BASE', 'https://lib.mh.sinica.edu.tw/libAdmin/manage/');
if (!defined('TOC_SITE_USER')) define('TOC_SITE_USER', '');
if (!defined('TOC_SITE_PASS')) define('TOC_SITE_PASS', '');
// 數位典藏整合平台後台（dalib_upload.py；「數位典藏上傳」頁）。帳密請放 config.local.php；Python 腳本直接讀那個檔，這裡只讓網頁知道有沒有設定。
if (!defined('DALIB_USER')) define('DALIB_USER', '');
if (!defined('DALIB_PASS')) define('DALIB_PASS', '');
// 「狀態」下拉選單的選項（值 => 顯示文字）。值必須和後台 <option value> 一致（2026-11-10 從後台頁面讀出，1～7）；選「請選擇」會送空白。
if (!defined('TOC_STATUS_OPTIONS')) define('TOC_STATUS_OPTIONS', [1 => '停刊', 2 => '出版社拖刊', 3 => '尚未到刊', 4 => '無法取得', 5 => '缺刊到館', 6 => '該刊出版社延遲出刊', 7 => '電子期刊已出版']);
// OCR 只用 Chandra（地端 GPU 主機上的 ocr/chandra_server.py，經 SSH 隧道 ocr/start-chandra-tunnel.bat 連到本機 8767）。
// 不再使用 Tesseract（ocr/server.py，8765）；檔案還在，要臨時改回可在 config.local.php 把 OCR_LOCAL_URL 設成 http://127.0.0.1:8765。
if (!defined('OCR_LOCAL_URL')) define('OCR_LOCAL_URL', 'http://127.0.0.1:8767');
// OCR 引擎在畫面上顯示的名稱
if (!defined('OCR_LOCAL_LABEL')) define('OCR_LOCAL_LABEL', 'Chandra OCR（地端 GPU）');
