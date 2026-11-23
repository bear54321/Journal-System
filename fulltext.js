/* ---------- 全文分析：整頁 OCR，依 OCR 的分割區域把各區框選起來，並取得整頁全文 ----------
   資料來源：ocrBlocks.php（OCR 服務的 /blocks，Chandra 的區塊標籤、座標、文字；結果快取在 data/<期>/fulltext/）。
   座標是原圖像素，畫面上用百分比定位，所以縮放時框不會跑掉。 */

const FT = { book: '', idx: 0, data: null, cached: {}, zoom: 0, sel: -1, busy: false, stop: false, tab: 'blocks', seq: 0 };
const ftMode = () => $('app').classList.contains('mode-fulltext');
const FT_NAMES = { 'Section-Header': '標題', 'Text': '內文', 'Page-Header': '頁眉', 'Page-Footer': '頁腳', 'Image': '圖片', 'Figure': '圖片', 'Picture': '圖片',
  'Table': '表格', 'List-Group': '清單', 'Caption': '圖說', 'Footnote': '註腳', 'Equation-Block': '公式', 'Code-Block': '程式碼', 'Form': '表單', 'Table-Of-Contents': '目次', 'Complex-Block': '複合' };
const ftName = l => FT_NAMES[l] || l;
// 顏色分組：標題／內文／頁眉頁腳／圖片／表格／其他
const ftKind = l => ({ 'Section-Header': 'head', 'Text': 'text', 'List-Group': 'text', 'Caption': 'text', 'Footnote': 'text', 'Page-Header': 'page', 'Page-Footer': 'page',
  'Image': 'img', 'Figure': 'img', 'Picture': 'img', 'Table': 'table', 'Table-Of-Contents': 'table' }[l] || 'other');
const FT_KIND_NAMES = { head: '標題', text: '內文', page: '頁眉頁腳', img: '圖片', table: '表格', other: '其他' };
const ftPages = () => issue().pages;
const ftLabel = () => (ftPages()[FT.idx] || {}).label || '';

function ftEmpty(msg) {
  $('ftBoxes').replaceChildren(); $('ftBlocks').replaceChildren(); $('ftText').value = ''; FT.data = null; FT.sel = -1;
  if (msg) { const d = document.createElement('div'); d.className = 'ft-empty'; d.textContent = msg; $('ftBlocks').append(d); }
  $('ftLegend').replaceChildren();
}

// 進入全文分析、或切換資料時：重新載入頁面清單與已分析的紀錄
async function ftRender() {
  if (!ftMode()) return;
  const is = issue();
  if (!is.id || !is.loaded) { $('ftPage').replaceChildren(); ftEmpty('請先在左下角的「資料」選單選擇一筆資料。'); $('ftImg').removeAttribute('src'); $('ftInfo').textContent = ''; return; }
  if (FT.book !== is.id) { FT.book = is.id; FT.idx = 0; FT.cached = {}; FT.zoom = 0; }
  try { FT.cached = (JSON.parse(await api('ocrBlocks.php', { book: is.id, action: 'list' })).pages) || {}; } catch (e) { FT.cached = {}; }
  ftFillSelect();
  ftShow(FT.idx);
}

function ftFillSelect() {
  const sel = $('ftPage');
  sel.replaceChildren(...ftPages().map((p, i) => {
    const o = document.createElement('option'); o.value = i;
    o.textContent = (FT.cached[p.label] ? '✓ ' : '') + p.label + (p.pno ? '（頁碼 ' + p.pno + '）' : '');
    return o;
  }));
  sel.value = FT.idx;
}
function ftMark(label) { // 分析完成後，在選單裡幫該頁加上 ✓
  const i = ftPages().findIndex(p => p.label === label), o = $('ftPage').options[i];
  if (o && !o.textContent.startsWith('✓ ')) o.textContent = '✓ ' + o.textContent;
}

async function ftShow(i) {
  const pages = ftPages(); if (!pages.length) { ftEmpty('這筆資料沒有影像。'); return; }
  FT.idx = Math.max(0, Math.min(pages.length - 1, i)); $('ftPage').value = FT.idx;
  const label = pages[FT.idx].label, seq = ++FT.seq;
  $('ftImg').src = imgUrl(issue().id, label);
  $('ftPrev').disabled = FT.idx === 0; $('ftNext').disabled = FT.idx >= pages.length - 1;
  ftEmpty(); FT.sel = -1;
  if (FT.cached[label]) {
    try {
      const d = JSON.parse(await api('ocrBlocks.php', { book: issue().id, page: label, action: 'get' }));
      if (seq !== FT.seq) return;
      FT.data = d; ftDraw();
    } catch (e) { if (seq === FT.seq) ftEmpty('讀取已存的結果失敗：' + e.message); }
  } else {
    ftEmpty('這一頁還沒有分析。按上方「全文分析」。');
    $('ftInfo').textContent = '';
  }
}

async function ftAnalyze(force, label, quiet) {
  label = label || ftLabel(); if (!label) return false;
  const is = issue();
  try {
    const d = JSON.parse(await api('ocrBlocks.php', { book: is.id, page: label, action: 'get', force: force ? '1' : '0', tiles: $('ftTiles').value }));
    FT.cached[label] = { blocks: d.blocks.length, model: d.model, tiles: d.tiles || 1, saved_at: d.saved_at }; ftMark(label);
    if (label === ftLabel() && ftMode()) { FT.data = d; ftDraw(); }
    return true;
  } catch (e) {
    if (!quiet) toast('全文分析失敗：' + e.message);
    ftAnalyze.lastError = e.message;
    return false;
  }
}

async function ftRunOne(force) {
  if (FT.busy) return;
  const label = ftLabel(); if (!label) return;
  FT.busy = true; ftBusyUi(true, false);
  const box = $('ftStage');
  if (typeof aiScan === 'function') aiScan(box, true, '全文分析中…每頁約 30 秒');
  const t0 = Date.now();
  const ok = await ftAnalyze(force, label);
  if (typeof aiScan === 'function') aiScan(box, false);
  FT.busy = false; ftBusyUi(false, false);
  if (ok) toast('分析完成（' + Math.round((Date.now() - t0) / 1000) + ' 秒）');
}

async function ftRunAll() {
  if (FT.busy) return;
  const pages = ftPages().filter(p => !FT.cached[p.label]);
  if (!pages.length) { toast('這一期每一頁都已分析過。要重跑請用「重新分析」。'); return; }
  if (!confirm(`還有 ${pages.length} 頁沒有分析，預估約 ${Math.ceil(pages.length * 30 / 60)} 分鐘（Chandra 每頁約 30 秒；Tesseract 較快）。\n\n分析期間請保持 OCR 服務與 SSH 隧道開著；可隨時按「停止」，已完成的頁不會重跑。\n\n開始？`)) return;
  FT.busy = true; FT.stop = false; ftBusyUi(true, true);
  let done = 0, failed = 0;
  for (const p of pages) {
    if (FT.stop || !ftMode()) break;
    $('ftInfo').textContent = `分析整期：${done + failed + 1}/${pages.length}（影像 ${p.label}）`;
    if (await ftAnalyze(false, p.label, true)) done++;
    else { failed++; if (failed >= 3) { toast('連續失敗，已停止：' + (ftAnalyze.lastError || '')); break; } }
  }
  FT.busy = false; ftBusyUi(false, true);
  $('ftInfo').textContent = '';
  toast(`分析整期結束：成功 ${done} 頁` + (failed ? `，失敗 ${failed} 頁` : '') + (FT.stop ? '（已停止）' : ''));
  if (ftMode()) ftShow(FT.idx);
}

function ftBusyUi(on, batch) { // 分析中：按鈕停用；整期分析才有「停止」
  $('ftRun').disabled = $('ftRerun').disabled = $('ftAll').disabled = on;
  $('ftStop').hidden = !(on && batch);
}

// 全文：依閱讀順序串接各區塊（圖片不含；可選擇略過頁眉頁腳）
function ftFullText(data) {
  if (!data) return '';
  const skip = $('ftSkipHead').checked;
  return data.blocks.slice().sort((a, b) => a.order - b.order)
    .filter(b => ftKind(b.label) !== 'img' && !(skip && ftKind(b.label) === 'page') && b.text.trim() !== '')
    .map(b => b.text.trim()).join('\n\n');
}

function ftDraw() {
  const d = FT.data; if (!d) return;
  const W = d.width, H = d.height, kinds = new Set();
  const boxes = d.blocks.map((b, i) => {
    const [x0, y0, x1, y1] = b.bbox, k = ftKind(b.label); kinds.add(k);
    const el = document.createElement('div'); el.className = 'ft-box'; el.dataset.k = k; el.dataset.i = i;
    el.style.left = (x0 / W * 100) + '%'; el.style.top = (y0 / H * 100) + '%';
    el.style.width = (Math.max(0, x1 - x0) / W * 100) + '%'; el.style.height = (Math.max(0, y1 - y0) / H * 100) + '%';
    el.title = `#${b.order} ${ftName(b.label)}` + (b.text ? '：' + b.text.slice(0, 40) : '');
    if (b.bbox_est) { el.classList.add('est'); el.title += '\n（框的範圍是推估的：OCR 原本只框到一部分，已依墨跡擴大，請目視確認）'; }
    const badge = document.createElement('span'); badge.className = 'ft-badge'; badge.textContent = b.order; el.append(badge);
    el.onclick = e => { e.stopPropagation(); ftSelect(i, 'list'); };
    return el;
  });
  if (d.tiles === 2 && d.cut > 0) { // 分段辨識：用虛線標出切縫的位置
    const cut = document.createElement('div'); cut.className = 'ft-cut'; cut.style.top = (d.cut / H * 100) + '%'; cut.title = '分段切縫（上下兩段各自辨識）'; boxes.push(cut);
  }
  $('ftBoxes').replaceChildren(...boxes);
  const items = d.blocks.map((b, i) => {
    const it = document.createElement('div'); it.className = 'ft-item'; it.dataset.k = ftKind(b.label); it.dataset.i = i;
    const head = document.createElement('div'); head.className = 'ft-item-h';
    const chip = document.createElement('span'); chip.className = 'ft-chip'; chip.dataset.k = ftKind(b.label); chip.textContent = `#${b.order} ${ftName(b.label)}`;
    const n = document.createElement('span'); n.className = 'ft-n'; n.textContent = b.text ? b.text.replace(/\s/g, '').length + ' 字' : '';
    head.append(chip, n);
    if (b.loop_trimmed) { const w = document.createElement('span'); w.className = 'ft-warn'; w.textContent = `疑似重複輸出，已截斷（原 ${b.loop_chars} 字）`; head.append(w); }
    const body = document.createElement('div'); body.className = 'ft-item-t'; body.textContent = b.text || (ftKind(b.label) === 'img' ? '（圖片）' : '（沒有文字）');
    it.append(head, body); it.onclick = () => ftSelect(i, 'box');
    return it;
  });
  $('ftBlocks').replaceChildren(...items);
  $('ftLegend').replaceChildren(...[...kinds].map(k => { const s = document.createElement('span'); s.className = 'ft-chip'; s.dataset.k = k; s.textContent = FT_KIND_NAMES[k]; return s; }));
  $('ftText').value = ftFullText(d);
  const chars = d.blocks.reduce((n, b) => n + b.text.replace(/\s/g, '').length, 0);
  $('ftInfo').textContent = `${d.blocks.length} 個區塊・${chars} 字・${d.model || ''}${d.tiles === 2 ? '・上下分段' : ''}${d.blocks.some(b => b.bbox_est) ? '・' + d.blocks.filter(b => b.bbox_est).length + ' 個框為推估（虛線）' : ''}${d.cached ? '（已存結果）' : ''}${d.seconds ? '・' + d.seconds + ' 秒' : ''}`;
  FT.sel = -1; ftZoomApply();
}

function ftSelect(i, scrollTo) {
  FT.sel = i;
  document.querySelectorAll('#ftBoxes .ft-box').forEach(e => e.classList.toggle('sel', +e.dataset.i === i));
  document.querySelectorAll('#ftBlocks .ft-item').forEach(e => e.classList.toggle('sel', +e.dataset.i === i));
  if (scrollTo === 'list') { ftTab('blocks'); const it = $('ftBlocks').querySelector(`.ft-item[data-i="${i}"]`); if (it) it.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }
  if (scrollTo === 'box') { const bx = $('ftBoxes').querySelector(`.ft-box[data-i="${i}"]`); if (bx) bx.scrollIntoView({ block: 'center', inline: 'center', behavior: 'smooth' }); }
}

function ftTab(t) {
  FT.tab = t;
  document.querySelectorAll('#ftTabs button').forEach(b => b.setAttribute('aria-pressed', b.dataset.t === t));
  $('ftBlocks').hidden = t !== 'blocks'; $('ftText').hidden = t !== 'text';
}

// 縮放：zoom=0 符合寬度；否則是影像的顯示寬度（px）
function ftZoomApply() { $('ftCanvas').style.width = FT.zoom ? FT.zoom + 'px' : '100%'; }
function ftZoomBy(f) {
  const cur = FT.zoom || $('ftCanvas').clientWidth || 600;
  FT.zoom = Math.max(240, Math.min(5000, Math.round(cur * f))); ftZoomApply();
}

function ftDownload(name, text) {
  const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob(['﻿' + text], { type: 'text/plain;charset=utf-8' }));
  a.download = name.replace(/[\\/:*?"<>|]/g, '_') + '.txt'; document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 2000);
}
async function ftCopy() {
  const text = ftFullText(FT.data); if (!text) { toast('這一頁還沒有全文。'); return; }
  try { await navigator.clipboard.writeText(text); toast('已複製這一頁的全文'); }
  catch (e) { $('ftText').hidden = false; ftTab('text'); $('ftText').select(); toast('請按 Ctrl+C 複製'); }
}
async function ftExportAll() {
  const is = issue(), labels = ftPages().map(p => p.label).filter(l => FT.cached[l]);
  if (!labels.length) { toast('這一期還沒有分析過的頁面。'); return; }
  try {
    const res = JSON.parse(await api('ocrBlocks.php', { book: is.id, action: 'cached', pages: JSON.stringify(labels) })).pages;
    const skip = $('ftSkipHead').checked, out = [];
    ftPages().forEach(p => {
      if (!res[p.label]) return;
      out.push(`【影像 ${p.label}${p.pno ? '｜頁碼 ' + p.pno : ''}】\n` + ftFullText({ blocks: res[p.label].blocks }));
    });
    ftDownload(is.name.replace(/\//g, '_') + '_全文', out.join('\n\n————————\n\n'));
    toast(`已匯出 ${out.length} 頁（共 ${ftPages().length} 頁）` + (skip ? '，不含頁眉頁腳' : ''));
  } catch (e) { toast('匯出失敗：' + e.message); }
}

/* ---------- 事件 ---------- */
$('ftPage').onchange = e => ftShow(+e.target.value);
$('ftPrev').onclick = () => ftShow(FT.idx - 1);
$('ftNext').onclick = () => ftShow(FT.idx + 1);
$('ftRun').onclick = () => { if (FT.cached[ftLabel()] && !confirm('這一頁已經有分析結果。要重新分析並覆蓋嗎？')) { ftShow(FT.idx); return; } ftRunOne(!!FT.cached[ftLabel()]); };
$('ftRerun').onclick = () => { if (confirm('重新分析這一頁，並覆蓋已存的結果？')) ftRunOne(true); };
$('ftAll').onclick = ftRunAll;
$('ftStop').onclick = () => { FT.stop = true; $('ftStop').hidden = true; toast('將在目前這一頁完成後停止'); };
$('ftOut').onclick = () => ftZoomBy(1 / 1.25);
$('ftIn').onclick = () => ftZoomBy(1.25);
$('ftFit').onclick = () => { FT.zoom = 0; ftZoomApply(); };
$('ftCopy').onclick = ftCopy;
$('ftExport').onclick = () => { const t = ftFullText(FT.data); if (!t) { toast('這一頁還沒有全文。'); return; } ftDownload(issue().name.replace(/\//g, '_') + '_' + ftLabel(), t); };
$('ftExportAll').onclick = ftExportAll;
$('ftSkipHead').onchange = () => { $('ftText').value = ftFullText(FT.data); };
document.querySelectorAll('#ftTabs button').forEach(b => { b.onclick = () => ftTab(b.dataset.t); });
$('ftStage').addEventListener('click', () => { if (FT.sel >= 0) { FT.sel = -1; document.querySelectorAll('#viewFull .sel').forEach(e => e.classList.remove('sel')); } });
$('ftScroll').addEventListener('wheel', e => { if (e.ctrlKey) { e.preventDefault(); ftZoomBy(e.deltaY < 0 ? 1.1 : 1 / 1.1); } }, { passive: false });

// 換資料時（app.js 的 issueSelect 會先載入新的一期）：在全文分析模式下同步更新
{
  const prev = $('issueSelect').onchange;
  $('issueSelect').onchange = async function (e) { await prev.call(this, e); if (ftMode()) ftRender(); };
}
