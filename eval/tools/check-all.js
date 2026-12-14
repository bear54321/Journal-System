#!/usr/bin/env node
// 一次跑完所有現有的檢查（只讀不改），由根目錄的 check.bat 呼叫：
//   1. 所有 PHP 檔案的語法（php -l）
//   2. 所有 JS 檔案的語法（node --check）
//   3. node eval/test.js（評測程式的測試，加上程式碼慣例檢查）
// 用法：node eval/tools/check-all.js [php 執行檔路徑]    沒給路徑時用環境變數 PHP，再沒有就用 PATH 裡的 php
const fs = require('fs');
const path = require('path');
const { spawnSync } = require('child_process');

const ROOT = path.join(__dirname, '..', '..');
const PHP = process.argv[2] || process.env.PHP || 'php';
const SKIP = new Set(['.git', 'php', 'python', 'tesseract', 'models', 'data', 'img', 'toc', 'z', 'node_modules', '__pycache__', 'gold', 'cache', 'out']);

function walk(dir, ext, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    if (e.isDirectory()) { if (!SKIP.has(e.name)) walk(path.join(dir, e.name), ext, out); }
    else if (e.name.endsWith(ext)) out.push(path.join(dir, e.name));
  }
  return out;
}
const rel = f => path.relative(ROOT, f).replace(/\\/g, '/');

let failed = 0;
const step = (title, fn) => { console.log('\n== ' + title); const bad = fn(); if (bad) { failed++; console.log('   → 失敗'); } };

step('PHP 語法（php -l）', () => {
  const probe = spawnSync(PHP, ['-v'], { encoding: 'utf8' });
  if (probe.error || probe.status !== 0) { console.log(`   找不到可執行的 PHP（${PHP}）。請把 PHP 放在 php/ 資料夾、加進 PATH，或把路徑當第一個參數傳進來。`); return true; }
  const files = walk(ROOT, '.php');
  let bad = 0;
  for (const f of files) {
    const r = spawnSync(PHP, ['-l', f], { encoding: 'utf8' });
    if (r.status !== 0) { bad++; console.log(`   ✘ ${rel(f)}\n     ${(r.stdout + r.stderr).trim().split(/\r?\n/)[0]}`); }
  }
  console.log(`   檢查 ${files.length} 個檔案，${bad} 個有語法錯誤`);
  return bad > 0;
});

step('JS 語法（node --check）', () => {
  const files = walk(ROOT, '.js');
  let bad = 0;
  for (const f of files) {
    const r = spawnSync(process.execPath, ['--check', f], { encoding: 'utf8' });
    if (r.status !== 0) { bad++; console.log(`   ✘ ${rel(f)}\n     ${r.stderr.trim().split(/\r?\n/).slice(0, 4).join('\n     ')}`); }
  }
  console.log(`   檢查 ${files.length} 個檔案，${bad} 個有語法錯誤`);
  return bad > 0;
});

step('中文數字轉換各份實作的結果是否一致（eval/tools/check-numerals.js）', () => {
  const r = spawnSync(process.execPath, [path.join(ROOT, 'eval', 'tools', 'check-numerals.js'), PHP], { encoding: 'utf8' });
  console.log((r.stdout + r.stderr).replace(/^/gm, '   ').trimEnd());
  return r.status !== 0;
});

step('期刊目次新到狀態交接的新舊判斷（eval/tools/check_toc_order.php）', () => {
  const r = spawnSync(PHP, [path.join(ROOT, 'eval', 'tools', 'check_toc_order.php')], { encoding: 'utf8' });
  if (r.error) { console.log(`   執行不了 PHP（${PHP}）`); return true; }
  console.log((r.stdout + r.stderr).replace(/^/gm, '   ').trimEnd());
  return r.status !== 0;
});

step('前端 api() 行為（eval/tools/check-frontend.js）', () => {
  const r = spawnSync(process.execPath, [path.join(ROOT, 'eval', 'tools', 'check-frontend.js')], { encoding: 'utf8' });
  console.log((r.stdout + r.stderr).replace(/^/gm, '   ').trimEnd());
  return r.status !== 0;
});

step('存檔／讀檔端點冒煙測試（eval/tools/smoke-test.js，用暫時資料夾，不碰 data/）', () => {
  const r = spawnSync(process.execPath, [path.join(ROOT, 'eval', 'tools', 'smoke-test.js'), PHP], { encoding: 'utf8' });
  console.log((r.stdout + r.stderr).replace(/^/gm, '   ').trimEnd());
  return r.status !== 0;
});

step('測試與程式碼慣例（node eval/test.js）', () => {
  const r = spawnSync(process.execPath, [path.join(ROOT, 'eval', 'test.js')], { encoding: 'utf8' });
  console.log((r.stdout + r.stderr).replace(/^/gm, '   ').trimEnd());
  return r.status !== 0;
});

console.log(failed ? `\n檢查失敗（${failed} 項有問題）` : '\n全部檢查通過');
process.exitCode = failed ? 1 : 0;
