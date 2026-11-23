#!/usr/bin/env node
// 存檔／讀檔端點的冒煙測試：在暫時資料夾裡「存一筆、再讀回來」，確認各支端點的資料來回、< > 轉全形、錯誤碼都正常。
// 不碰真正的 data/ 與 img/，不連網，不呼叫 AI。用法：node eval/tools/smoke-test.js [php 執行檔]
// 找不到 PHP 時略過（不算失敗），由 check.bat 把 PHP 路徑傳進來。
// 這是「現況」的紀錄：改了端點、資料檔名或儲存位置之後，這裡的結果不一樣就代表行為變了。
const fs = require('fs');
const os = require('os');
const path = require('path');
const assert = require('assert');
const { spawnSync } = require('child_process');

const ROOT = path.join(__dirname, '..', '..');
const PHP = process.argv[2] || process.env.PHP || 'php';

if (spawnSync(PHP, ['-v']).error) { console.log(`找不到 PHP（${PHP}），略過冒煙測試`); process.exit(0); }

const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'journal-smoke-'));
const BOOK = '分類/測試期刊 v.1 no.2';
const JPG = Buffer.from([0xff, 0xd8, 0xff, 0xe0, 0x00, 0x10, 0x4a, 0x46, 0x49, 0x46, 0xff, 0xd9]); // 夠用的假 jpg 檔頭
fs.mkdirSync(path.join(tmp, 'data'), { recursive: true });
for (const n of ['001', '002', '003']) { fs.mkdirSync(path.join(tmp, 'img', BOOK), { recursive: true }); fs.writeFileSync(path.join(tmp, 'img', BOOK, n + '.jpg'), JPG); }

let seq = 0;
function call(endpoint, post = {}, opts = {}) {
  const reqFile = path.join(tmp, `req${++seq}.json`);
  fs.writeFileSync(reqFile, JSON.stringify({ endpoint, method: opts.method || 'POST', post: opts.get ? {} : post, get: opts.get || {} }));
  const r = spawnSync(PHP, [path.join(__dirname, 'smoke_endpoint.php'), reqFile], { encoding: 'buffer', env: { ...process.env, SMOKE_DIR: tmp } });
  const err = r.stderr.toString('utf8');
  const m = /STATUS=(\d+)/.exec(err);
  const warn = err.replace(/STATUS=\d+/, '').trim();
  if (warn) throw new Error(`${endpoint} 輸出了 PHP 警告或錯誤：${warn.split(/\r?\n/)[0]}`);
  return { status: m ? +m[1] : 0, body: r.stdout.toString('utf8'), raw: r.stdout };
}
const json = r => JSON.parse(r.body);
const enc = s => encodeURIComponent(s).replace(/[!'()*]/g, c => '%' + c.charCodeAt(0).toString(16).toUpperCase());
const dataFile = name => path.join(tmp, 'data', enc(BOOK), name);

let n = 0, bad = 0;
const t = (name, fn) => { try { fn(); n++; console.log('  ✔ ' + name); } catch (e) { bad++; console.error('  ✘ ' + name + '\n    ' + e.message.split('\n')[0]); } };

try {
  t('影像清單：依編號排序，資料夾可以有階層', () => assert.deepStrictEqual(json(call('givePageNum.php', { book: BOOK })), ['001', '002', '003']));
  t('影像檔：讀得到、型別正確；找不到的編號改給預設圖', () => {
    const ok = call('giveimg.php', {}, { method: 'GET', get: { b: BOOK, p: '001' } });
    assert.strictEqual(ok.status, 200); assert.ok(ok.raw.equals(JPG), '內容不是原本的影像');
    const none = call('giveimg.php', {}, { method: 'GET', get: { b: BOOK, p: '999' } });
    assert.ok(none.status === 200 && none.raw.length > 0 && !none.raw.equals(JPG), '找不到的編號應該回預設圖');
  });
  t('篇目：沒資料回 {}；存了讀得回來，< > 變全形，資料放在網址編碼的資料夾', () => {
    assert.strictEqual(call('giveData.php', { book: BOOK }).body, '{}');
    const saved = call('saveIndex.php', { book: BOOK, tmpData: JSON.stringify({ n1: { title: '甲<b>題', column_name: '專欄', author: '張三', page1: '3', page2: '5', pid: 'start', sort: 1 } }) });
    assert.deepStrictEqual([saved.status, saved.body], [200, 'ok']);
    const d = json(call('giveData.php', { book: BOOK }));
    assert.strictEqual(d.n1.title, '甲＜b＞題'); assert.strictEqual(d.n1.page1, '3'); assert.strictEqual(d.n1.sort, 1);
    assert.ok(fs.existsSync(dataFile('index.json')), 'index.json 不在預期的位置');
  });
  t('篇目：再存一次會留下 history 備份', () => {
    call('saveIndex.php', { book: BOOK, tmpData: JSON.stringify({ n1: { title: '乙', pid: 'start' } }) });
    const h = fs.readdirSync(path.join(tmp, 'data', enc(BOOK), 'history'));
    assert.ok(h.some(f => /^index-.*\.json$/.test(f)), '沒有 history 備份：' + h.join(','));
    assert.strictEqual(json(call('giveData.php', { book: BOOK })).n1.title, '乙');
  });
  t('編目 meta：存了讀得回來，只收白名單欄位，< > 變全形', () => {
    assert.strictEqual(call('saveMeta.php', { book: BOOK, meta: JSON.stringify({ 刊名: '測試<i>刊', 語言: '中文', 不在名單: 'x' }) }).body, 'ok');
    const m = json(call('saveMeta.php', { book: BOOK, action: 'get' }));
    assert.deepStrictEqual(m, { 刊名: '測試＜i＞刊', 語言: '中文' });
    assert.ok(fs.existsSync(dataFile('meta.json')), 'meta.json 不在預期的位置');
  });
  t('印刷頁碼：存單張與一次多張，讀單張與整期', () => {
    assert.strictEqual(call('savePageno.php', { book: BOOK, page: '001', pageno: '12' }).body, 'ok');
    assert.strictEqual(call('givePageno.php', { book: BOOK, page: '001' }).body, '12');
    assert.strictEqual(call('savePageno.php', { book: BOOK, data: JSON.stringify({ '002': '13', '003': 'iv' }) }).body, 'ok');
    const all = json(call('givePageno.php', { book: BOOK, page: 'all' }));
    assert.deepStrictEqual(Object.keys(all).sort(), ['001', '002', '003']);
    assert.strictEqual(all['002'][3], '13'); assert.strictEqual(all['003'][2], 3);
    assert.strictEqual(call('givePageno.php', { book: BOOK, page: '999' }).body, '');
    assert.ok(fs.existsSync(dataFile('pageno.json')), 'pageno.json 不在預期的位置');
  });
  t('修改頁碼頁面（page_work）：讀得到存好的頁碼', () => {
    const r = call('page_work/index.php', {}, { method: 'GET', get: { no: BOOK } });
    assert.strictEqual(r.status, 200); assert.ok(r.body.includes('value="13"'), '頁面上找不到 002 的頁碼 13');
  });
  t('頁碼：不存在的影像編號、含 < 的值', () => {
    assert.strictEqual(call('savePageno.php', { book: BOOK, page: '999', pageno: '1' }).status, 400);
    call('savePageno.php', { book: BOOK, page: '001', pageno: '1<2' });
    assert.strictEqual(call('givePageno.php', { book: BOOK, page: '001' }).body, '1＜2');
  });
  t('逐頁核對：存了讀得回來；不存在的影像編號被擋', () => {
    assert.strictEqual(call('givePageRec.php', { book: BOOK }).body, '{}');
    assert.strictEqual(call('savePageRec.php', { book: BOOK, data: JSON.stringify({ '001': { title: '甲<', own: 1, ok: 1, more: [{ title: '乙', ad: 1 }] } }) }).body, 'ok');
    const r = json(call('givePageRec.php', { book: BOOK }))['001'];
    assert.strictEqual(r.title, '甲＜'); assert.strictEqual(r.ok, 1); assert.strictEqual(r.more[0].title, '乙'); assert.strictEqual(r.more[0].ad, 1);
    assert.strictEqual(call('savePageRec.php', { book: BOOK, data: JSON.stringify({ '999': { title: 'x' } }) }).status, 400);
    assert.ok(fs.existsSync(dataFile('pagerec.json')), 'pagerec.json 不在預期的位置');
  });
  t('目錄對照：存了讀得回來，空的條目被略過', () => {
    assert.strictEqual(call('giveTocMap.php', { book: BOOK }).body, '[]');
    assert.strictEqual(call('saveTocMap.php', { book: BOOK, data: JSON.stringify([{ tocPage: '3', section: '欄<目', title: '篇' }, { section: '', title: 'x' }]) }).body, 'ok');
    assert.deepStrictEqual(json(call('giveTocMap.php', { book: BOOK })), [{ tocPage: '3', section: '欄＜目', title: '篇' }]);
    assert.ok(fs.existsSync(dataFile('tocmap.json')), 'tocmap.json 不在預期的位置');
  });
  t('最初狀態：沒記下前不能還原；記下後可還原，還原前會備份目前狀態', () => {
    assert.deepStrictEqual(json(call('restoreInitial.php', { book: BOOK, info: '1' })), { exists: false });
    assert.strictEqual(call('restoreInitial.php', { book: BOOK }).status, 404);
    // 這一期已有逐頁核對資料 → 屬於「舊資料」（legacy），最初狀態取 history 裡最早的篇目備份
    assert.strictEqual(call('@ensure_initial', { book: BOOK }).body, 'ok');
    const info = json(call('restoreInitial.php', { book: BOOK, info: '1' }));
    assert.deepStrictEqual([info.exists, info.legacy], [true, true]);
    const ini = path.join(tmp, 'data', enc(BOOK), 'initial');
    assert.deepStrictEqual(fs.readdirSync(ini).sort(), ['index.json', 'info.json', 'pageno.json']);
    call('saveIndex.php', { book: BOOK, tmpData: JSON.stringify({ n1: { title: '丙', pid: 'start' } }) });
    const r = json(call('restoreInitial.php', { book: BOOK }));
    assert.strictEqual(r.ok, 1);
    assert.strictEqual(json(call('giveData.php', { book: BOOK })).n1.title, '甲＜b＞題', '應該回到最早的篇目備份');
    assert.strictEqual(call('givePageRec.php', { book: BOOK }).body, '{}', '最初狀態沒有逐頁核對資料，還原後應該清空');
    assert.strictEqual(call('giveTocMap.php', { book: BOOK }).body, '[]');
    assert.ok(fs.existsSync(path.join(tmp, 'data', enc(BOOK), 'before-restore', r.backup, 'index.json')), '還原前的備份不在');
    assert.strictEqual(call('givePageno.php', { book: BOOK, page: '002' }).body, '13', '頁碼應該保留（沒有 AI 填的）');
  });
  t('錯誤碼：不能用 GET 存檔、壞的期刊名、空題名、過大的資料', () => {
    assert.strictEqual(call('saveIndex.php', {}, { method: 'GET', get: { book: BOOK } }).status, 405);
    assert.strictEqual(call('giveData.php', { book: '../x' }).status, 400);
    assert.strictEqual(call('giveData.php', { book: '' }).status, 400);
    assert.strictEqual(call('saveIndex.php', { book: BOOK, tmpData: JSON.stringify({ n1: { title: '' } }) }).status, 400);
    assert.strictEqual(call('saveIndex.php', { book: BOOK, tmpData: 'x'.repeat(2 * 1024 * 1024 + 1) }).status, 400);
    assert.strictEqual(call('saveIndex.php', { book: BOOK, tmpData: '[1,2' }).status, 400);
    assert.strictEqual(call('savePageRec.php', { book: BOOK, data: '' }).status, 400);
    assert.strictEqual(call('saveTocMap.php', { book: BOOK, data: 'nope' }).status, 400);
    assert.strictEqual(call('saveMeta.php', { book: BOOK, meta: 'nope' }).status, 400);
  });
} finally {
  fs.rmSync(tmp, { recursive: true, force: true });
}
console.log(bad ? `\n冒煙測試失敗（${bad} 項）` : `\n冒煙測試通過（${n} 項）`);
process.exitCode = bad ? 1 : 0;
