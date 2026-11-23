#!/usr/bin/env node
// 中文數字／頁碼轉換有好幾份各自的實作（JS、PHP、Python 都有）。這個檢查把同一張案例表
// （eval/sample/numeral_cases.json）丟給每一份跑一遍，結果跟表上不一樣就報錯，這樣改了其中一份、
// 忘了其他份，會馬上看得到。只讀不改。
//   node eval/tools/check-numerals.js [php 執行檔]       找不到 PHP 或 Python 時，該引擎略過並說明，不算失敗
//   node eval/tools/check-numerals.js --probe 字串…      列出每個引擎對這些字串的結果（新增案例前先看看）
//
// 案例表分兩組，每組的每一筆是 {"in": 輸入, "out": 預期結果, "outs": {引擎: 該引擎目前的結果}（和 out 不同時才寫）, "note": 說明（可省略）}：
//   page（印刷頁碼，結果是阿拉伯數字字串）：
//     pages.js         normalizeOnePageNo   看不懂回傳 null，空白回傳 ''
//     analyze.php      normalize_page_one   看不懂和空白都回傳 ''
//     eval/normalize   pageOne              看不懂和空白都回傳 ''
//     analyze_local.py _to_arabic           只處理純數字／中文數字（呼叫端先切好字串），所以只比對這種輸入；看不懂回傳 ''
//     表上的 out：成功是字串；空白是 ""；看不懂是 null（回傳 '' 的引擎，會把「非空白輸入得到 ''」當成 null）
//   toc（卷期號的中文數字，結果是整數）：
//     tocqs.js         cnToNum   看不懂回傳 NaN
//     tocLocal.php     toc_cn_to_num   看不懂回傳 null
//     表上的 out：整數；看不懂是 null
const fs = require('fs');
const os = require('os');
const path = require('path');
const vm = require('vm');
const { spawnSync } = require('child_process');

const ROOT = path.join(__dirname, '..', '..');
const TABLE = path.join(ROOT, 'eval', 'sample', 'numeral_cases.json');

// 從瀏覽器用的 .js 取出純函式的那一段（那些檔案一載入就會碰 document，不能整個 require）
function slice(file, from, to) {
  const src = fs.readFileSync(path.join(ROOT, file), 'utf8');
  const a = src.indexOf(from), b = a < 0 ? -1 : src.indexOf(to, a);
  if (a < 0 || b < a) throw new Error(`${file} 找不到「${from}」到「${to}」這一段（檔案結構變了？請同步修改 eval/tools/check-numerals.js 的 slice() 呼叫）`);
  return src.slice(a, b);
}
function loadJs() {
  // pages.js、tocqs.js 會用到 app.js 的 toHalfWidth（瀏覽器裡是全域變數），這裡一併取出來放進假環境
  const half = vm.runInNewContext('(' + slice('app.js', 'const toHalfWidth =', '\n').replace('const toHalfWidth =', '').replace(/;\s*$/, '') + ')', {});
  const page = vm.runInNewContext(slice('pages.js', 'const PNO_SPLIT', 'const pnoQueue') + '\n({ normalizeOnePageNo })', { toHalfWidth: half });
  const toc = vm.runInNewContext(slice('tocqs.js', 'const CN_DIGIT', 'function tqClose') + '\n({ cnToNum, tqClean })', { toHalfWidth: half });
  const { pageOne } = require(path.join(ROOT, 'eval', 'lib', 'normalize.js'));
  return { page, toc, pageOne, half };
}

const isBlank = s => String(s).trim() === '';
// 各引擎的原始結果 → 表上的寫法（成功＝字串／整數；空白＝""；看不懂＝null）
const fromNullable = (s, r) => r;                                        // pages.js 本來就是這個寫法
const fromEmpty = (s, r) => (r === '' && !isBlank(s) ? null : r);        // 看不懂回 '' 的引擎

// 找不到執行檔 → 略過（寫進 notes）；執行失敗、輸出不是 JSON、或印出警告 → 算錯誤（寫進 problems），因為那代表這份實作壞了
function runExternal(cmd, args, input, label, notes, problems) {
  const tmp = path.join(os.tmpdir(), `numeral_cases_${process.pid}.json`);
  fs.writeFileSync(tmp, JSON.stringify(input));
  try {
    const r = spawnSync(cmd, [...args, tmp], { encoding: 'utf8' });
    if (r.error) { notes.push(`${label}：略過（找不到 ${cmd}）`); return null; }
    const first = t => (t || '').trim().split(/\r?\n/).filter(Boolean).slice(0, 2).join(' / ');
    if (r.status !== 0) { problems.push(`${label} 執行失敗：${first(r.stderr) || first(r.stdout)}。規則：轉換函式不可以噴錯或警告。修法：修好這份實作（用 --probe 可以單獨試某個輸入）。`); return null; }
    if (r.stderr.trim()) problems.push(`${label} 輸出了警告：${first(r.stderr)}。規則：轉換函式不可以噴錯或警告。修法：修好這份實作。`);
    try { return JSON.parse(r.stdout); } catch (e) { problems.push(`${label} 的輸出不是 JSON：${first(r.stdout)}。修法：修好這份實作。`); return null; }
  } finally { fs.rmSync(tmp, { force: true }); }
}
function findPython() {
  const bundled = path.join(ROOT, 'ocr', 'python', 'python.exe');
  if (fs.existsSync(bundled)) return bundled;
  for (const c of ['python', 'python3']) if (spawnSync(c, ['--version']).status === 0) return c;
  return null;
}

// inputs: {page:[…], toc:[…]} → { 引擎名: 結果陣列 }；notes 收集略過的引擎
function runAll(inputs, phpBin, notes = [], problems = []) {
  const js = loadJs();
  const res = {
    'pages.js': inputs.page.map(s => fromNullable(s, js.page.normalizeOnePageNo(s))),
    'eval/normalize.js': inputs.page.map(s => fromEmpty(s, js.pageOne(s))),
    'tocqs.js': inputs.toc.map(s => { const n = js.toc.cnToNum(s); return Number.isNaN(n) ? null : n; }),
    'tqClean(tocqs.js)': (inputs.tqclean || []).map(([key, raw]) => js.toc.tqClean(key, raw)),
    'toHalfWidth(app.js)': (inputs.halfwidth || []).map(s => js.half(s)),
  };
  const php = runExternal(phpBin || 'php', [path.join(ROOT, 'eval', 'tools', 'numeral_runner.php')], inputs, 'PHP（analyze/tocLocal）', notes, problems);
  if (php) { res['analyze.php'] = php.page.map((r, i) => fromEmpty(inputs.page[i], r)); res['tocLocal.php'] = php.toc; res['to_halfwidth_digits(lib.php)'] = php.halfwidth; }
  const py = findPython();
  if (!py) notes.push('Python（analyze_local.py）：略過（找不到 Python）');
  else {
    const out = runExternal(py, [path.join(ROOT, 'eval', 'tools', 'numeral_runner.py')], inputs, 'Python（analyze_local.py）', notes, problems);
    if (out) res['analyze_local.py'] = out.page.map((r, i) => fromEmpty(inputs.page[i], r));
  }
  return res;
}

// analyze_local.py 的 _to_arabic 只會收到純數字／中文數字，其他輸入（羅馬數字、括號等）不在它的範圍
const PY_DOMAIN = /^[0-9〇零一二兩三四五六七八九十百廿卅]+$/;
const GROUPS = { page: ['pages.js', 'analyze.php', 'eval/normalize.js', 'analyze_local.py'], toc: ['tocqs.js', 'tocLocal.php'], tqclean: ['tqClean(tocqs.js)'], halfwidth: ['toHalfWidth(app.js)', 'to_halfwidth_digits(lib.php)'] };

function check(phpBin) {
  const table = JSON.parse(fs.readFileSync(TABLE, 'utf8'));
  const inputs = { page: table.page.map(c => c.in), toc: table.toc.map(c => c.in), tqclean: (table.tqclean || []).map(c => c.in), halfwidth: (table.halfwidth || []).map(c => c.in) };
  const notes = [], errs = [];
  const res = runAll(inputs, phpBin, notes, errs);
  for (const [group, engines] of Object.entries(GROUPS)) {
    (table[group] || []).forEach((c, i) => {
      for (const eng of engines) {
        if (!res[eng] || (eng === 'analyze_local.py' && !PY_DOMAIN.test(c.in))) continue;
        const got = res[eng][i];
        const want = c.outs && eng in c.outs ? c.outs[eng] : c.out;
        if (got !== want) errs.push(`${eng} 對「${c.in}」得到 ${JSON.stringify(got)}，案例表（${path.relative(ROOT, TABLE).replace(/\\/g, '/')}）預期 ${JSON.stringify(want)}。規則：同一件事的各份實作結果要一致。修法：改這份實作讓它和預期一致；若是預期本身要改，就同步修改案例表，並確認其他引擎也一起改。`);
      }
    });
  }
  return { errs, notes, engines: Object.keys(res), count: table.page.length + table.toc.length + (table.tqclean || []).length + (table.halfwidth || []).length };
}

module.exports = { check, runAll };

if (require.main === module) {
  const args = process.argv.slice(2);
  if (args[0] === '--probe') {
    const strs = args.slice(1);
    const notes = [];
    const res = runAll({ page: strs, toc: strs }, process.env.PHP, notes);
    strs.forEach((s, i) => console.log(JSON.stringify(s) + '  ' + Object.entries(res).map(([k, v]) => `${k}=${JSON.stringify(v[i])}`).join('  ')));
    notes.forEach(n => console.log(n));
  } else {
    const r = check(args[0] || process.env.PHP);
    console.log(`案例 ${r.count} 筆，比對的引擎：${r.engines.join('、')}`);
    r.notes.forEach(n => console.log('  ' + n));
    if (r.errs.length) { console.error(r.errs.join('\n')); process.exitCode = 1; }
    else console.log('中文數字轉換檢查通過');
  }
}
