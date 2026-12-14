<?php
// 複製成 config.local.php 後填入自己的設定（config.local.php 已被 .gitignore 排除，不會被提交）
// 也可以不設定，改由每位使用者在網頁右上角「AI 設定」輸入自己的金鑰。
define('GEMINI_API_KEY', '');
// 功能開關：預設只開放「期刊目次」；館內要用期刊數位化、全文分析、數位典藏上傳等全部功能，取消下一行的註解
// define('APP_MODULES', 'all');
// 期刊目次：圖書館後台帳密（只留在伺服器，不會傳到前端）
// define('TOC_SITE_USER', '');
// define('TOC_SITE_PASS', '');
// 數位典藏整合平台後台（dalib_upload.py 用；不設定就在執行時詢問）
// define('DALIB_USER', '');
// define('DALIB_PASS', '');
