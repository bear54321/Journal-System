#!/usr/bin/env node
// 檢查程式碼慣例（只讀不改）：node eval/tools/check-conventions.js ；node eval/test.js 也會執行
//
// 規則 1：使用者輸入的文字存檔前一定要經過 lib.php 的 clean_text()（把 < > 換成全形），
//         因為前端會把部分文字當 HTML 插入，漏掉就是儲存型 XSS。
//   - lib.php 以外的 PHP 不可以自己寫 str_replace(['<' … 或 strip_tags()
//   - 檔名 save*.php（會寫資料的端點）只要讀了 $_POST／$_REQUEST，就必須呼叫 clean_text()
//
// 規則 2：對外連線只有固定的入口，修一個 bug（逾時、重試、憑證、金鑰）才不會漏掉另外幾份。
//   - curl_init() 只能出現在 lib.php（本機 OCR：ocr_post／ocr_call；Gemini：gemini_http／gemini_call）
//     和 tocsite.php（圖書館後台 site_call）
//   - Gemini 的網址 generativelanguage.googleapis.com 只能出現在 lib.php
//   - OCR_LOCAL_URL 只能出現在 lib.php 和 config*.php
//
// 規則 4：前端（根目錄的 .js，app.js 除外）不可以自己 fetch／XMLHttpRequest，一律用 app.js 的 api()
//         （行為由 eval/tools/check-frontend.js 檢查：金鑰何時帶、錯誤怎麼丟）。
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..', '..');
const RULE = '規則：使用者輸入的文字存檔前一律用 lib.php 的 clean_text()（< > 換成全形），前端會把部分文字當 HTML 插入。';

function phpFiles() {
  const dirs = ['.', 'page_work'];
  const out = [];
  for (const d of dirs) {
    const full = path.join(ROOT, d);
    if (!fs.existsSync(full)) continue;
    for (const f of fs.readdirSync(full)) if (f.endsWith('.php')) out.push(path.join(d, f).replace(/\\/g, '/'));
  }
  return out;
}

// 規則 2 的限制：[說明, 比對的 regex, 允許出現的檔案, 修法]
const CONN_RULES = [
  ['直接呼叫 curl_init()', /\bcurl_init\s*\(/, ['lib.php', 'tocsite.php'], 'OCR 用 ocr_post()／ocr_call()，Gemini 用 gemini_call()／gemini_http()（都在 lib.php）；圖書館後台用 tocsite.php 的 site_call()'],
  ['直接寫了 Gemini 網址', /generativelanguage\.googleapis\.com/, ['lib.php'], '改用 lib.php 的 gemini_call()／gemini_http()'],
  ['直接使用 OCR_LOCAL_URL', /\bOCR_LOCAL_URL\b/, ['lib.php', 'config.php', 'config.local.php', 'config.local.example.php'], '改用 lib.php 的 ocr_post()／ocr_call()'],
];
// 規則 6 的限制：[說明, 比對的 regex, 修法]（lib.php 以外都不可以）
const IMG_RULES = [
  ['自己組影像路徑（img_dir）', /\bimg_dir\s*\(/, '用 image_path($book, $label)（找不到回 null）、require_image()（找不到直接回錯誤）或 read_image()（讀出位元組）'],
  ['自己寫了影像的 MIME 對照', /image\/(png|gif|webp)/, '用 lib.php 的 IMAGE_TYPES，或 image_mime($path)'],
  ['自己寫了影像副檔名的 regex', /jpe\?g\|/, '用 lib.php 的 is_image_file($name)'],
];
// 規則 7 用：抓 out('…')／exit('…') 的訊息字串（只處理單引號字串；變數或串接的部分不檢查）
const OUT_MSG = /\b(?:out|exit)\(\s*'((?:[^'\\]|\\.)*)'/g;
const isComment = line => /^\s*(\/\/|#|\*|\/\*)/.test(line);

function check() {
  const errs = [];
  const libSrc = fs.readFileSync(path.join(ROOT, 'lib.php'), 'utf8');
  if (!/function\s+clean_text\s*\(/.test(libSrc)) errs.push('lib.php 找不到 clean_text()。' + RULE + ' 修法：在 lib.php 定義 clean_text($v)。');

  for (const rel of phpFiles()) {
    const src = fs.readFileSync(path.join(ROOT, rel), 'utf8');
    const lines = src.split(/\r?\n/);
    lines.forEach((line, i) => {
      if (isComment(line)) return;
      for (const [what, re, allowed, fix] of CONN_RULES) {
        if (re.test(line) && !allowed.includes(rel)) {
          errs.push(`${rel}:${i + 1} ${what}。規則：對外連線只能走固定的入口（lib.php；圖書館後台是 tocsite.php），這樣逾時、重試、憑證、金鑰的修正只要改一處。修法：${fix}。`);
        }
      }
    });
    lines.forEach((line, i) => {
      if (isComment(line)) return;
      OUT_MSG.lastIndex = 0;
      let m;
      while ((m = OUT_MSG.exec(line))) {
        if (m[1] !== 'ok' && !/[㐀-鿿]/.test(m[1])) errs.push(`${rel}:${i + 1} 錯誤訊息「${m[1]}」沒有中文。規則：out()／exit() 的訊息會直接顯示給使用者，一律寫白話中文，說明哪裡不對（成功回應 'ok' 例外，前端靠它判斷）。修法：改成中文；欄位格式問題可用 lib.php 的 read_json_post()，它已經有現成的訊息。`);
      }
    });
    if (rel === 'lib.php') continue;
    lines.forEach((line, i) => {
      if (isComment(line)) return;
      for (const [what, re, fix] of IMG_RULES) {
        if (re.test(line)) errs.push(`${rel}:${i + 1} ${what}。規則：影像檔的種類（副檔名、MIME）與路徑只在 lib.php 處理一次，別處各寫一份，改了這份就會漏掉那份。修法：${fix}。`);
      }
    });
    lines.forEach((line, i) => {
      if (!isComment(line) && /0xFF10|0xFEE0|['"]０['"]\s*=>/i.test(line)) errs.push(`${rel}:${i + 1} 自己轉全形數字。規則：全形數字轉半形只在 lib.php 的 to_halfwidth_digits() 寫一次（前端是 app.js 的 toHalfWidth()），各寫一份行為會慢慢不一致。修法：改呼叫 to_halfwidth_digits($字串)。`);
    });
    lines.forEach((line, i) => {
      if (!isComment(line) && /['"](index|meta|pageno|pagerec|tocmap)\.json['"]/.test(line)) {
        errs.push(`${rel}:${i + 1} 手寫了資料檔名。規則：每一期的資料檔（index、meta、pageno、pagerec、tocmap）檔名只在 lib.php 的 BOOK_FILES 寫一次；打錯檔名不會報錯，只會讀到空資料。修法：用 book_file($book, 'index') 取得路徑（鍵名是 index、meta、pageno、pagerec、tocmap）。`);
      }
    });
    lines.forEach((line, i) => {
      if (/str_replace\(\s*\[\s*['"]</.test(line) || /\bstrip_tags\s*\(/.test(line)) {
        errs.push(`${rel}:${i + 1} 自己處理了 < >。${RULE} 修法：改呼叫 clean_text()。`);
      }
    });
    lines.forEach((line, i) => {
      if (/^save[A-Za-z]*\.php$/.test(path.basename(rel)) && !isComment(line) && /json_decode\s*\(.*\$_(POST|REQUEST)/.test(line)) {
        errs.push(`${rel}:${i + 1} 自己驗證 POST 的 JSON 欄位。規則：存檔端點的 JSON 欄位（大小、格式、筆數）驗證統一用 lib.php 的 read_json_post()，各寫一份訊息和上限就會不一致。修法：$in = read_json_post('欄位名', 最多幾筆);`);
      }
    });
    if (/^save[A-Za-z]*\.php$/.test(path.basename(rel)) && /\$_(POST|REQUEST)\b/.test(src) && !/\bclean_text\s*\(/.test(src)) {
      errs.push(`${rel} 讀了使用者輸入卻沒有呼叫 clean_text()。${RULE} 修法：存檔前對每個文字欄位呼叫 clean_text()（沒有文字欄位就不用讀 $_POST）。`);
    }
  }
  // 規則 8：全形數字轉半形只在 lib.php 的 to_halfwidth_digits()（PHP）與 app.js 的 toHalfWidth()（前端）各寫一次，
//         其他地方呼叫它們（兩邊的結果由 eval/tools/check-numerals.js 用同一張案例表比對）。
//
// 規則 7：PHP 的 out()／exit() 錯誤訊息要有中文（前端會直接顯示給使用者），'ok' 例外；
//         存檔端點的 JSON 欄位驗證用 lib.php 的 read_json_post()，不要各寫一份。
//
// 規則 6：影像檔的路徑與種類（img_dir、副檔名 regex、MIME 對照）只在 lib.php 處理，其他 PHP 用
//         image_path／require_image／read_image／is_image_file／image_mime／IMAGE_TYPES。
//
// 規則 5：每一期的資料檔名（index／meta／pageno／pagerec／tocmap 的 .json）只在 lib.php 的 BOOK_FILES 寫，
//         其他 PHP 用 book_file($book, '鍵名') 取得路徑。
//
// 規則 4：前端呼叫伺服器只能走 app.js 的 api()
  for (const f of fs.readdirSync(ROOT)) {
    if (!f.endsWith('.js') || f === 'app.js' || f === 'base.js') continue; // base.js 是舊版介面（jQuery），page_work/ 是獨立頁面，都不載入 app.js
    fs.readFileSync(path.join(ROOT, f), 'utf8').split(/\r?\n/).forEach((line, i) => {
      if (!isComment(line) && /\b(fetch\s*\(|XMLHttpRequest)/.test(line)) errs.push(`${f}:${i + 1} 自己呼叫了 fetch／XMLHttpRequest。規則：前端呼叫伺服器一律用 app.js 的 api()，Gemini 金鑰與錯誤處理都在那裡處理。修法：改成 await api('端點.php', { … })；要重複送同名欄位（images[]）就傳 URLSearchParams。`);
    });
  }
  // 規則 8（前端）：全形數字轉半形只在 app.js 的 toHalfWidth() 寫一次
  for (const f of fs.readdirSync(ROOT)) {
    if (!f.endsWith('.js') || f === 'app.js') continue;
    fs.readFileSync(path.join(ROOT, f), 'utf8').split(/\r?\n/).forEach((line, i) => {
      if (!isComment(line) && /0xFEE0/i.test(line)) errs.push(`${f}:${i + 1} 自己轉全形數字。規則：全形數字轉半形只在 app.js 的 toHalfWidth() 寫一次，各寫一份行為會慢慢不一致。修法：改呼叫 toHalfWidth(字串)。`);
    });
  }
  return errs;
}

// 規則 3：腳本檔的編碼與換行（cmd.exe 讀到 UTF-8 中文或 LF 換行會誤判、迴圈或中斷；上傳到 Linux 的 .sh／.service 有 CR 會壞掉）
//   - .bat：只能有 ASCII 字元，每一行都是 CRLF
//   - .sh、.service：不可以有 CR
const SKIP_DIRS = new Set(['.git', 'php', 'python', 'tesseract', 'models', 'data', 'img', 'toc', 'z', 'node_modules', '__pycache__', 'gold', 'cache', 'out']);
function scriptFiles(dir = ROOT, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    if (e.isDirectory()) { if (!SKIP_DIRS.has(e.name)) scriptFiles(path.join(dir, e.name), out); }
    else if (/\.(bat|sh|service)$/i.test(e.name)) out.push(path.join(dir, e.name));
  }
  return out;
}
function checkScripts() {
  const errs = [];
  for (const full of scriptFiles()) {
    const rel = path.relative(ROOT, full).replace(/\\/g, '/');
    const buf = fs.readFileSync(full);
    if (/\.bat$/i.test(rel)) {
      const hi = buf.findIndex(b => b > 127);
      if (hi >= 0) errs.push(`${rel} 含有非 ASCII 字元（約第 ${buf.slice(0, hi).toString('latin1').split('\n').length} 行）。規則：.bat 只能用 ASCII，cmd.exe 會誤判 UTF-8 中文。修法：把中文改成英文，或移到註解以外的說明檔。`);
      let lf = 0, bare = 0;
      for (let i = 0; i < buf.length; i++) if (buf[i] === 10) { lf++; if (i === 0 || buf[i - 1] !== 13) bare++; }
      if (bare) errs.push(`${rel} 有 ${bare} 行不是 CRLF 換行。規則：.bat 一律 CRLF，LF 會讓 cmd.exe 迴圈或中斷。修法：轉成 CRLF（.gitattributes 會在 commit／checkout 時處理，但工作目錄裡的檔案要自己轉，例如用編輯器的換行設定）。`);
    } else if (buf.includes(13)) {
      errs.push(`${rel} 含有 CR（CRLF 換行）。規則：要上傳到 Linux 主機的 .sh／.service 一律 LF，CR 會讓 shell 報錯。修法：轉成 LF。`);
    }
  }
  return errs;
}

module.exports = { check, checkScripts };

if (require.main === module) {
  const errs = check().concat(checkScripts());
  if (errs.length) { console.error(errs.join('\n')); process.exitCode = 1; }
  else console.log('慣例檢查通過');
}
