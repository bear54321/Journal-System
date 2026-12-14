#!/usr/bin/env node
// 前端 api()（app.js）的行為檢查：金鑰什麼時候帶、什麼時候不帶、錯誤怎麼丟。只讀不改，不連網。
// 瀏覽器用的 app.js 一載入就會碰 document，不能整個 require，所以從原始碼切出 api() 那一段，放進假的環境裡跑。
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const ROOT = path.join(__dirname, '..', '..');

function load(store) {
  const src = fs.readFileSync(path.join(ROOT, 'app.js'), 'utf8');
  const a = src.indexOf('const KEY_STORE'), b = src.indexOf('const parse =');
  if (a < 0 || b < a) throw new Error('app.js 找不到「const KEY_STORE」到「const parse =」這一段（檔案結構變了？請同步修改 eval/tools/check-frontend.js）');
  const calls = [];
  const ctx = {
    URLSearchParams, FormData, Blob, Error, Promise,
    localStorage: { getItem: k => (k in store ? store[k] : null), setItem: (k, v) => { store[k] = v; }, removeItem: k => { delete store[k]; } },
    fetch: (ep, init) => { calls.push({ ep, body: init.body, keepalive: init.keepalive }); return Promise.resolve(ctx.reply || { ok: true, text: () => Promise.resolve('{}') }); },
  };
  vm.createContext(ctx);
  vm.runInContext(src.slice(a, b) + '\nthis.api = api; this.KEY_STORE = KEY_STORE;', ctx);
  return { ctx, calls };
}

const tests = [];
const t = (name, fn) => tests.push([name, fn]);
const KEY = 'AIzaFakeKeyForTest_0123456789';

t('有存金鑰：analyze.php、analyzeToc.php、lookupJournal.php 都自動帶上', async () => {
  const { ctx, calls } = load({ 'journal-gemini-key': KEY });
  for (const ep of ['analyze.php', 'analyzeToc.php', 'lookupJournal.php']) await ctx.api(ep, { book: 'b' });
  assert.deepStrictEqual(calls.map(c => c.body.get('api_key')), [KEY, KEY, KEY]);
});
t('其他端點不帶金鑰', async () => {
  const { ctx, calls } = load({ 'journal-gemini-key': KEY });
  for (const ep of ['saveMeta.php', 'giveData.php', 'uploadToc.php', 'ocrBlocks.php']) await ctx.api(ep, { book: 'b' });
  assert.ok(calls.every(c => !c.body.has('api_key')));
});
t('沒存金鑰：不帶 api_key', async () => {
  const { ctx, calls } = load({});
  await ctx.api('analyze.php', { book: 'b' });
  assert.ok(!calls[0].body.has('api_key'));
});
t('本機 OCR（engine=local）不把金鑰送出去', async () => {
  const { ctx, calls } = load({ 'journal-gemini-key': KEY });
  await ctx.api('analyzeToc.php', { engine: 'local' }); await ctx.api('analyze.php', { engine: 'local', mode: 'ocr' });
  assert.ok(calls.every(c => !c.body.has('api_key')));
});
t('呼叫端指定的 api_key 不被覆蓋（測試金鑰）', async () => {
  const { ctx, calls } = load({ 'journal-gemini-key': KEY });
  await ctx.api('analyze.php', { mode: 'test', api_key: 'typed-by-user-0123456789' });
  assert.deepStrictEqual(calls[0].body.getAll('api_key'), ['typed-by-user-0123456789']);
});
t('傳 URLSearchParams：同名欄位（images[]）全部保留，再補上金鑰', async () => {
  const { ctx, calls } = load({ 'journal-gemini-key': KEY });
  const p = new URLSearchParams(); p.append('images[]', 'AAA'); p.append('images[]', 'BBB'); p.append('name', 'x');
  await ctx.api('analyzeToc.php', p);
  assert.deepStrictEqual(calls[0].body.getAll('images[]'), ['AAA', 'BBB']);
  assert.strictEqual(calls[0].body.get('api_key'), KEY);
  assert.ok(!p.has('api_key'), '不應該改到呼叫端傳進來的物件');
});
t('回應不是 2xx：丟出 Error，訊息是伺服器回的文字', async () => {
  const { ctx } = load({});
  ctx.reply = { ok: false, status: 502, text: () => Promise.resolve('Gemini 沒有回應') };
  await assert.rejects(() => ctx.api('analyze.php', {}), e => e.message === 'Gemini 沒有回應');
  ctx.reply = { ok: false, status: 500, text: () => Promise.resolve('') };
  await assert.rejects(() => ctx.api('analyze.php', {}), e => e.message === '500');
});
t('keepalive：離開頁面時的存檔才開，太大就關', async () => {
  const { ctx, calls } = load({});
  await ctx.api('saveIndex.php', { a: 'x' }, { keepalive: true }); await ctx.api('saveIndex.php', { a: 'x' });
  await ctx.api('saveIndex.php', { a: 'x'.repeat(61000) }, { keepalive: true });
  assert.deepStrictEqual(calls.map(c => c.keepalive), [true, false, false]);
});

t('傳 FormData（附檔案）：照原樣送出，不轉成 URLSearchParams，也不開 keepalive', async () => {
  const { ctx, calls } = load({ 'journal-gemini-key': KEY });
  const fd = new FormData(); fd.append('action', 'upload'); fd.append('file', new Blob(['%PDF-']), 'a.pdf');
  await ctx.api('uploadToc.php', fd, { keepalive: true });
  assert.strictEqual(calls[0].body, fd);
  assert.ok(!fd.has('api_key'));
  assert.strictEqual(calls[0].keepalive, false);
});

(async () => {
  let bad = 0;
  for (const [name, fn] of tests) {
    try { await fn(); console.log('  ✔ ' + name); } catch (e) { bad++; console.error('  ✘ ' + name + '\n    ' + e.message.split('\n')[0]); }
  }
  console.log(bad ? `\n前端 api() 檢查失敗（${bad} 項）` : `\n前端 api() 檢查通過（${tests.length} 項）`);
  process.exitCode = bad ? 1 : 0;
})();
