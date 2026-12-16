/* ---------- 期刊目次：toc/ 資料夾的圖檔與 PDF；左側編輯欄位，右側預覽，可試送／上傳到圖書館後台（uploadToc.php） ---------- */
const TOC = { files: [], cur: '' };
const tocUrl = f => 'uploadToc.php?action=file&f=' + encodeURIComponent(f);
const tocMode = () => $('app').classList.contains('mode-toc');
const TM = { 刊名: 'tmName', ISSN: 'tmIssn', 狀態: 'tmStatus', 卷: 'tmVol', 期: 'tmIssue', 號: 'tmNo', 年: 'tmYear', 月: 'tmMonth' };

function tocStatusText(s) {
  return s && s.time ? `最近${s.dry ? '試送' : '上傳'}：${s.time}，${s.ok ? '成功' : '失敗'}${s.message ? '：' + s.message : ''}` : '這個檔案尚未上傳過。';
}
function tocFillSelect() {
  $('issueSelect').replaceChildren(new Option('選擇目次檔案', '', false, !TOC.cur), ...TOC.files.map(f => new Option((f.ai ? '🤖 ' : '') + f.name, f.name, false, f.name === TOC.cur)));
}

/* ---------- 批次 AI 辨識：從目前選的檔案往下，一次最多 20 筆還沒辨識、沒儲存過的；結果存成草稿（不改檔名），清單加 🤖 ---------- */
const BATCH_MAX = 20;
// 不開檢視器，直接把檔案前幾頁轉成辨識用的 JPEG（base64）；裁切規則和預覽相同（記住的手動裁切優先，其次自動裁邊）
async function tocImagesOf(f, max) {
  const shrink = src => {
    const w = src.naturalWidth || src.width, h = src.naturalHeight || src.height, k = Math.min(1, 2000 / Math.max(w, h)), cv = document.createElement('canvas');
    cv.width = Math.round(w * k); cv.height = Math.round(h * k);
    const g = cv.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, cv.width, cv.height); g.drawImage(src, 0, 0, cv.width, cv.height);
    return cv.toDataURL('image/jpeg', 0.9).split(',')[1];
  };
  if (f.type !== 'application/pdf') {
    const im = await new Promise((ok, no) => { const x = new Image(); x.onload = () => ok(x); x.onerror = () => no(new Error('影像載入失敗')); x.src = tocUrl(f.name); });
    return [shrink(im)];
  }
  await loadPdfJs();
  const pdf = await pdfjsLib.getDocument({ url: tocUrl(f.name), cMapUrl: PDFJS + 'cmaps/', cMapPacked: true }).promise, out = [];
  try {
    for (let i = 0; i < Math.min(max, pdf.numPages); i++) {
      const pg = await pdf.getPage(i + 1), v0 = pg.getViewport({ scale: 1 }), vp = pg.getViewport({ scale: Math.min(3, 3200 / Math.max(v0.width, v0.height)) });
      const cv = document.createElement('canvas'); cv.width = vp.width; cv.height = vp.height;
      await pg.render({ canvasContext: cv.getContext('2d'), viewport: vp }).promise;
      const sv = crLoad(f.name, i);
      out.push(shrink(sv ? cropCanvas(cv, { x: sv.x * cv.width, y: sv.y * cv.height, w: sv.w * cv.width, h: sv.h * cv.height }) : autoCrop(cv)));
    }
  } finally { pdf.destroy(); }
  return out;
}
// 勾選視窗：回傳要辨識的檔案陣列，取消回傳 null。預設勾好「目前這一筆往下」最多 20 筆沒辨識、沒儲存的；
// 已儲存的不能選；已辨識（🤖）可以勾選重做（只補空欄位，不覆蓋已有的值）
function tocBatchPick() {
  return new Promise(resolve => {
    const d = make('dialog', 'toc-pick'), head = make('div', 'dlg-head'), body = make('div', 'dlg-body'), foot = make('div', 'dlg-foot');
    head.append(make('h2', '', '選擇要批次辨識的檔案'));
    const search = make('input'); search.type = 'search'; search.placeholder = '輸入檔名篩選'; search.setAttribute('aria-label', '輸入檔名篩選');
    const tools = make('div', 'toc-pick-tools'), listBox = make('div', 'toc-pick-list'), count = make('span', 'toc-pick-count'), ok = make('button', 'btn primary', '開始辨識');
    const from = Math.max(0, TOC.files.findIndex(f => f.name === TOC.cur));
    const preset = new Set(TOC.files.slice(from).filter(f => !f.ai && !f.saved).slice(0, BATCH_MAX));
    const rows = TOC.files.map(f => {
      const row = make('label', 'toc-pick-row'), box = make('input');
      box.type = 'checkbox'; box.checked = preset.has(f); box.disabled = !!f.saved;
      row.append(box, make('span', 'toc-pick-name', f.name), make('span', 'toc-pick-tag', f.saved ? '已儲存' : f.ai ? '🤖 已辨識' : ''));
      listBox.append(row);
      return { f, row, box };
    });
    const sync = () => {
      const n = rows.filter(r => r.box.checked).length;
      count.textContent = `已選 ${n} 筆（一次最多 ${BATCH_MAX} 筆）`; ok.disabled = !n;
      rows.forEach(r => { r.box.disabled = !!r.f.saved || (!r.box.checked && n >= BATCH_MAX); });
    };
    const shown = () => rows.filter(r => !r.row.hidden);
    const button = (text, fn) => { const b = make('button', 'btn', text); b.type = 'button'; b.onclick = fn; return b; };
    tools.append(search,
      button('勾選前 20 筆未辨識', () => { rows.forEach(r => { r.box.checked = false; }); shown().filter(r => !r.f.ai && !r.f.saved).slice(0, BATCH_MAX).forEach(r => { r.box.checked = true; }); sync(); }),
      button('全部取消', () => { rows.forEach(r => { r.box.checked = false; }); sync(); }));
    search.oninput = () => { const q = search.value.trim().toLowerCase(); rows.forEach(r => { r.row.hidden = !!q && !r.f.name.toLowerCase().includes(q); }); };
    listBox.onchange = sync;
    body.append(tools, listBox, make('p', 'toc-pick-note', '一筆約需數秒到半分鐘；結果存成草稿（不改檔名），請逐筆核對後按「儲存」。進行中可按「停止」。'));
    let result = null;
    ok.type = 'button'; ok.onclick = () => { result = rows.filter(r => r.box.checked).map(r => r.f); d.close(); };
    foot.append(count, make('span', 'spacer'), button('取消', () => d.close()), ok);
    d.onclose = () => { d.remove(); resolve(result); };
    d.append(head, body, foot); document.body.append(d); sync(); d.showModal();
    const first = rows.find(r => r.box.checked); if (first) first.row.scrollIntoView({ block: 'start' });
  });
}
let tocBatchStop = null;// 批次進行中＝物件；{ stop: true } 表示使用者要求停止
async function tocBatch() {
  const btn = $('tocBatch');
  if (tocBatchStop) { tocBatchStop.stop = true; btn.textContent = '停止中…'; return; }
  if (!TOC.files.length) return toast('目前的資料夾沒有可辨識的檔案');
  const list = await tocBatchPick(); // 使用者勾選要辨識哪些檔案
  if (!list) return;
  const picked = await askEngine({ crop: true });
  if (!picked) return;
  const state = tocBatchStop = { stop: false };
  const label = btn.textContent; let done = 0, failed = 0, streak = 0, lastErr = '';
  $('tocAi').disabled = true;
  // 進度圈（和單筆 AI 辨識同一套樣式）：整批的百分比 =（已完成筆數＋目前這筆的估計進度）÷ 總筆數；按鈕仍可按（停止）
  let i = 0, t0 = Date.now();
  const tau = picked === 'api' ? 5000 : 10000;
  const tick = () => {
    if (i >= list.length) return;
    const p = Math.min(99, 100 * (i + 0.92 * (1 - Math.exp(-(Date.now() - t0) / tau))) / list.length);
    btn.style.setProperty('--p', p);
    btn.textContent = state.stop ? `停止中… ${Math.round(p)}%` : `停止（${i + 1}/${list.length}）${Math.round(p)}%`;
    $('tocStatus').textContent = `批次辨識中 ${i + 1}/${list.length}（${Math.round(p)}%）：${list[i].name}`; // 切換檔案會清掉狀態列，所以每次都重寫
  };
  btn.classList.add('loading', 'prog', 'stoppable');
  const timer = setInterval(tick, 200);
  try {
    for (i = 0; i < list.length && !state.stop; i++) {
      const f = list[i];
      t0 = Date.now(); tick();
      try {
        const images = await tocImagesOf(f, 2);
        const body = new URLSearchParams(); images.forEach(x => body.append('images[]', x)); body.append('name', f.name.replace(/\.[^.]+$/, ''));
        if (picked !== 'api') body.append('engine', 'local');
        if (picked === 'localcrop') body.append('crop', '1');
        const a = parse(await api('analyzeToc.php', body), null);
        if (!a || typeof a !== 'object') throw new Error('伺服器回應不是正確的結果');
        const meta = {}; Object.keys(TM).forEach(k => { if (k !== '狀態' && a[k]) meta[k] = String(a[k]); });
        f.draft = parse(await api('uploadToc.php', { action: 'aidraft', f: f.name, meta: JSON.stringify(meta), model: a.model || '' }), meta);
        f.ai = true; done++; streak = 0; tocFillSelect();
        if (TOC.cur === f.name) { const r = parse(await api('uploadToc.php', { action: 'info', f: f.name }), {}); tocFillForm(r.meta, f); }
      } catch (e) {
        failed++; streak++; lastErr = e.message;
        if (streak >= 3) break; // 連續失敗多半是服務、金鑰或額度問題，不要繼續打
      }
    }
  } finally {
    clearInterval(timer); btn.classList.remove('loading', 'prog', 'stoppable'); btn.style.removeProperty('--p');
    tocBatchStop = null; btn.textContent = label;$('tocAi').disabled = !TOC.cur;
    const msg = `批次辨識${state.stop ? '已停止' : streak >= 3 ? '因連續失敗而中止' : '完成'}：成功 ${done} 筆${failed ? `、失敗 ${failed} 筆（${lastErr.slice(0, 80)}）` : ''}。清單有 🤖 的請逐筆核對後按「儲存」。`;
    $('tocStatus').textContent = msg; toast(msg);
  }
}
$('tocBatch').onclick = tocBatch;
function tocFillForm(m, f) {
  m = m || {};
  Object.keys(TM).forEach(k => { $(TM[k]).value = m[k] || ''; $(TM[k]).disabled = !f; });
  $('tmNewYes').checked = m['新到狀態'] ? m['新到狀態'] === 'yes' : !!f; // 後台表單預設 yes
  $('tmNewNo').checked = m['新到狀態'] === 'no';
  $('tmNewYes').disabled = $('tmNewNo').disabled = $('tmSave').disabled = !f;
  $('tmAttach').textContent = f ? f.name : '（請先從左側「資料」選擇目次檔案）';
  [['tmCreator', '建立者'], ['tmCreated', '建立時間'], ['tmUpdater', '更新者'], ['tmUpdated', '更新時間']].forEach(([id, k]) => { $(id).textContent = m[k] || ''; });
}
/* ---------- 資料來源資料夾：使用者自選（輸入完整路徑），記在伺服器 data/toc_dir.json；空白＝預設 toc/ ---------- */
function tocDirShow(d) {
  $('tocDirInput').value = d.dir || '';
  $('tocDirInput').placeholder = '預設：' + (d.default || 'toc 資料夾');
  const note = $('tocDirNote'); note.classList.remove('warn');
  if (!d.exists) { note.textContent = '找不到資料夾：' + d.effective; note.classList.add('warn'); }
  else if (!d.writable) { note.textContent = '目前：' + d.effective + '（資料夾不能寫入，無法儲存欄位或改檔名）'; note.classList.add('warn'); }
  else note.textContent = '目前：' + d.effective + (d.dir ? '' : '（預設）');
}
async function tocLoadDir() {
  try { tocDirShow(parse(await api('uploadToc.php', { action: 'getdir' }), {})); } catch (e) { $('tocDirNote').textContent = '讀取資料夾設定失敗：' + e.message; }
}
async function tocSetDir(v) {
  const btns = [$('tocDirApply'), $('tocDirReset')]; btns.forEach(b => { b.disabled = true; });
  try {
    const d = parse(await api('uploadToc.php', { action: 'setdir', dir: v }), {});
    tocDirShow(d); TOC.cur = ''; await tocRender();
    toast(d.dir ? '已改用資料夾：' + d.dir : '已改回預設的 toc 資料夾');
  } catch (e) { toast('設定資料夾失敗：' + e.message); }
  finally { btns.forEach(b => { b.disabled = false; }); }
}
// 「選擇資料夾…」：由伺服器（本機）叫出 Windows 的選擇資料夾視窗，選好就直接套用；取消就什麼都不做
$('tocDirBrowse').onclick = async () => {
  const b = $('tocDirBrowse'), label = b.textContent;
  b.disabled = true; b.textContent = '請在跳出的視窗選擇…';
  try {
    const d = parse(await api('uploadToc.php', { action: 'pickdir', dir: $('tocDirInput').value }), {});
    if (d.dir) { $('tocDirInput').value = d.dir; b.textContent = label; b.disabled = false; await tocSetDir(d.dir); return; }
  } catch (e) { toast(e.message); }
  b.disabled = false; b.textContent = label;
};
$('tocDirApply').onclick = () => tocSetDir($('tocDirInput').value);
$('tocDirReset').onclick = () => tocSetDir('');
$('tocDirInput').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); tocSetDir($('tocDirInput').value); } });
async function tocRender() {
  tocLoadDir();
  try { TOC.files = parse(await api('uploadToc.php', { action: 'list' }), []); } catch (e) { TOC.files = []; toast('讀取 toc 資料夾失敗：' + e.message); }
  if (!TOC.files.some(f => f.name === TOC.cur)) TOC.cur = '';
  tocFillSelect(); tocShow();
}
/* ---------- 影像檢視器：和逐頁核對相同的樣式與操作（滾輪縮放、拖曳移動、符合視窗）。PDF 用 pdf.js 轉成頁面影像 ---------- */
const PDFJS = 'https://cdn.jsdelivr.net/npm/pdfjs-dist@3.11.174/';
let tvObs = null;
const TV = { images: null, onKey: null }; // images(max)：目前顯示的檔案前幾頁的 base64（AI 辨識用）；onKey：手動裁切的快速鍵（Enter 套用、Esc 取消）
document.addEventListener('keydown', e => { if (TV.onKey) TV.onKey(e); });
function loadPdfJs() {
  if (window.pdfjsLib) return Promise.resolve();
  return new Promise((ok, no) => {
    const s = document.createElement('script'); s.src = PDFJS + 'build/pdf.min.js';
    s.onload = () => { window.pdfjsLib.GlobalWorkerOptions.workerSrc = PDFJS + 'build/pdf.worker.min.js'; ok(); };
    s.onerror = () => no(new Error('無法載入 PDF 檢視元件（需要網路）'));
    document.head.append(s);
  });
}
/* ---------- 自動裁邊：掃描檔常帶黑邊、鄰頁殘影（中間一條直線）和空白邊，只留本頁內容 ----------
   1) 剪掉貼著邊緣的黑色色帶  2) 偵測貫穿全高的直線（裝訂線／鄰頁交界），丟掉線外那一側  3) 取剩下墨跡的外框，留一點白邊
   找不到可靠的外框（例如整頁空白）就原圖不動。 */
// 回傳要保留的範圍 {x,y,w,h}（cv 的像素座標）；沒有可裁的或判斷不可靠就回傳 null
function autoBox(cv) {
  try {
    const W = cv.width, H = cv.height, k = Math.min(1, 1000 / Math.max(W, H));
    const aw = Math.max(1, Math.round(W * k)), ah = Math.max(1, Math.round(H * k));
    const a = document.createElement('canvas'); a.width = aw; a.height = ah;
    const ag = a.getContext('2d', { willReadFrequently: true }); ag.drawImage(cv, 0, 0, aw, ah);
    const d = ag.getImageData(0, 0, aw, ah).data, gray = new Uint8Array(aw * ah);
    for (let i = 0; i < gray.length; i++) gray[i] = (d[i * 4] * 0.299 + d[i * 4 + 1] * 0.587 + d[i * 4 + 2] * 0.114) | 0;
    const DARK = 90, INK = 165;
    let x0 = 0, y0 = 0, x1 = aw, y1 = ah; // 目前的保留範圍 [x0,x1) × [y0,y1)
    const rowFrac = (y, th) => { let c = 0; for (let x = x0; x < x1; x++) if (gray[y * aw + x] < th) c++; return c / (x1 - x0); };
    const colFrac = (x, th) => { let c = 0; for (let y = y0; y < y1; y++) if (gray[y * aw + x] < th) c++; return c / (y1 - y0); };
    // 1) 黑邊：從四邊往內，整列／整欄大半是黑的就剪掉（上下、左右各做兩輪，因為黑邊可能是 L 形）
    // 黑邊和影像邊緣之間可能還隔著一小段白邊（掃描時的邊框），所以允許邊緣先有最多 4% 的空隙
    // 黑邊很窄：從原圖邊緣算起超過 15% 還是深色的，是版面本身（黑底白字的頁面、大色塊），整條都不剪
    const gapY = Math.round(ah * 0.04), gapX = Math.round(aw * 0.04), BAND = 0.6;
    // 例外：幾乎全黑、裡面沒有字的色帶（掃描時沒蓋到的黑塊）上限放寬到 35%：色帶裡 95% 以上的列／欄，深色達 97%
    //       （算深色比例時不看兩端各 3%，那裡常有掃描白邊）。黑底上有淺色字的版面達不到，仍然保留
    const maxY = Math.round(ah * 0.15), maxX = Math.round(aw * 0.15), bigY = Math.round(ah * 0.35), bigX = Math.round(aw * 0.35);
    const rowIn = y => { const m = Math.round((x1 - x0) * 0.03); let c = 0; for (let x = x0 + m; x < x1 - m; x++) if (gray[y * aw + x] < DARK) c++; return c / (x1 - x0 - 2 * m); };
    const colIn = x => { const m = Math.round((y1 - y0) * 0.03); let c = 0; for (let y = y0 + m; y < y1 - m; y++) if (gray[y * aw + x] < DARK) c++; return c / (y1 - y0 - 2 * m); };
    // depth：剪掉後離原圖邊緣多深；[from, to)：這條色帶本身
    const isEdge = (depth, max, big, from, to, frac) => {
      if (depth <= max) return true;
      if (depth > big) return false;
      let n = 0; for (let i = from; i < to; i++) if (frac(i) >= 0.97) n++;
      return n >= (to - from) * 0.95;
    };
    for (let r = 0; r < 2; r++) {
      let y = y0, g = 0; // 上
      while (y < y1 - 10 && g <= gapY && rowFrac(y, DARK) <= BAND) { y++; g++; }
      if (y < y1 - 10 && g <= gapY && rowFrac(y, DARK) > BAND) { const s = y; while (y < y1 - 10 && rowFrac(y, DARK) > BAND) y++; if (isEdge(y, maxY, bigY, s, y, rowIn)) y0 = y; }
      y = y1 - 1; g = 0; // 下
      while (y > y0 + 10 && g <= gapY && rowFrac(y, DARK) <= BAND) { y--; g++; }
      if (y > y0 + 10 && g <= gapY && rowFrac(y, DARK) > BAND) { const e = y + 1; while (y > y0 + 10 && rowFrac(y, DARK) > BAND) y--; if (isEdge(ah - (y + 1), maxY, bigY, y + 1, e, rowIn)) y1 = y + 1; }
      let x = x0; g = 0; // 左
      while (x < x1 - 10 && g <= gapX && colFrac(x, DARK) <= BAND) { x++; g++; }
      if (x < x1 - 10 && g <= gapX && colFrac(x, DARK) > BAND) { const s = x; while (x < x1 - 10 && colFrac(x, DARK) > BAND) x++; if (isEdge(x, maxX, bigX, s, x, colIn)) x0 = x; }
      x = x1 - 1; g = 0; // 右
      while (x > x0 + 10 && g <= gapX && colFrac(x, DARK) <= BAND) { x--; g++; }
      if (x > x0 + 10 && g <= gapX && colFrac(x, DARK) > BAND) { const e = x + 1; while (x > x0 + 10 && colFrac(x, DARK) > BAND) x--; if (isEdge(aw - (x + 1), maxX, bigX, x + 1, e, colIn)) x1 = x + 1; }
    }
    // 2) 貫穿全高的直線：只看左右各 35% 內，墨跡佔該欄 55% 以上；取離內容最近的一條（左側取最右、右側取最左）
    // 只認「窄而且兩旁明顯較淡」的線（含掃描書本時的裝訂黑影，實測寬約 5%）：寬度超過 8% 的是色塊；黑底版面裡被淺色字切出來的窄條，兩旁仍然很深，也不是線
    const bw = x1 - x0, isLine = x => colFrac(x, INK) > 0.55, thin = new Set();
    const side = Math.max(4, Math.round(bw * 0.03));
    const lightSide = (from, to) => { let sum = 0, n = 0; for (let i = Math.max(x0, from); i < Math.min(x1, to); i++) { sum += colFrac(i, INK); n++; } return !n || sum / n < 0.4; };
    for (let x = x0; x < x1; x++) {
      if (!isLine(x)) continue;
      const s = x; while (x < x1 && isLine(x)) x++;
      if (x - s <= bw * 0.08 &&lightSide(s - side, s) && lightSide(x, x + side)) for (let i = s; i < x; i++) thin.add(i);
    }
    let cutL = -1, cutR = -1;
    for (let x = x0; x < x0 + bw * 0.35; x++) if (thin.has(x)) cutL = x;
    for (let x = x1 - 1; x >= x1 - bw * 0.35; x--) if (thin.has(x)) cutR = x;
    // 歪斜的細線（書本裝訂邊、鄰頁邊緣常斜 1% 左右，逐欄看每欄都不到門檻）：上面沒找到直線的那一側，
    // 再沿斜率 ±3% 掃一次。為了不誤認文字欄或欄間線，要幾乎貫穿全高（≥ 85%）、兩旁明顯較淡
    const mid = (y0 + y1) / 2;
    const along = (x, slope) => {
      let c = 0, n = 0;
      for (let y = y0; y < y1; y += 2) {
        const xx = Math.round(x + slope * (y - mid)); n++;
        for (let d = -1; d <= 1; d++) if (xx + d >= x0 && xx + d < x1 && gray[y * aw + xx + d] < INK) { c++; break; }
      }
      return c / n;
    };
    const slanted = (from, to) => { // 回傳找到的線在各高度佔到的最左、最右欄 [lo, hi]，由左到右
      const found = [];
      for (let i = -12; i <= 12; i++) {
        const slope = i * 0.0025, reach = Math.abs(slope) * (y1 - y0) / 2;
        for (let x = from; x < to; x++) {
          if (along(x, slope) < 0.85) continue;
          if (along(x - 6, slope) < 0.4 || along(x + 6, slope) < 0.4) {
            if (along(x - side, slope) < 0.4 && along(x + side, slope) < 0.4) found.push([Math.floor(x - reach), Math.ceil(x + reach)]);
          }
        }
      }
      return found;
    };
    if (cutL < 0) slanted(x0 + side, Math.floor(x0 + bw * 0.35)).forEach(l => { cutL = Math.max(cutL, l[1]); });
    if (cutR < 0) { const r = slanted(Math.ceil(x1 - bw * 0.35), x1 - side); if (r.length) cutR = Math.min(...r.map(l => l[0])); }
    if (cutL >= 0) x0 = cutL + 2;
    if (cutR >= 0) x1 = cutR - 1;
    const px0 = x0, px1 = x1, py0 = y0, py1 = y1; // 紙面範圍（黑邊、鄰頁已去掉），下面補足 A4 比例時不超出它
    // 3) 墨跡外框（忽略零星雜點：一列／欄至少要有 3 個墨點）
    const ink = (x, y) => gray[y * aw + x] < INK;
    const rowHas = y => { let c = 0; for (let x = x0; x < x1; x++) if (ink(x, y) && ++c >= 3) return true; return false; };
    const colHas = x => { let c = 0; for (let y = y0; y < y1; y++) if (ink(x, y) && ++c >= 3) return true; return false; };
    let ty0 = y0, ty1 = y1, tx0 = x0, tx1 = x1;
    while (ty0 < ty1 && !rowHas(ty0)) ty0++;
    while (ty1 > ty0 && !rowHas(ty1 - 1)) ty1--;
    while (tx0 < tx1 && !colHas(tx0)) tx0++;
    while (tx1 > tx0 && !colHas(tx1 - 1)) tx1--;
    if (tx1 - tx0 < aw * 0.2 || ty1 - ty0 < ah * 0.2) return null; // 外框太小，判斷不可靠
    const pad = Math.round(Math.max(aw, ah) * 0.02);
    x0 = Math.max(x0, tx0 - pad); x1 = Math.min(x1, tx1 + pad); y0 = Math.max(y0, ty0 - pad); y1 = Math.min(y1, ty1 + pad);
    // 4) 往外補成 A4 長寬比（直式 1:√2；紙面是橫式的跨頁就用 √2:1），只放大不縮小、不超出紙面。
    //    避免只剩中間一條字（直排封面刊名、欄位窄的目次）。紙面本身不是 A4 時，最多就補到整張紙
    const ratio = px1 - px0 > py1 - py0 ? Math.SQRT2 : Math.SQRT1_2; // 寬 ÷ 高
    const grow = (a, b, size, lo, hi) => { const w = Math.min(hi - lo, Math.max(b - a, Math.round(size))); const s = Math.max(lo, Math.min(hi - w, Math.round((a + b - w) / 2))); return [s, s + w]; };
    // 紙面不夠寬／不夠高、補不成 A4：直接保留整張紙面（不要只留一半的邊）
    if ((x1 - x0) / (y1 - y0) < ratio) { if ((y1 - y0) * ratio > px1 - px0) { x0 = px0; x1 = px1; y0 = py0; y1 = py1; } else [x0, x1] = grow(x0, x1, (y1 - y0) * ratio, px0, px1); }
    else { if ((x1 - x0) / ratio > py1 - py0) { x0 = px0; x1 = px1; y0 = py0; y1 = py1; } else [y0, y1] = grow(y0, y1, (x1 - x0) / ratio, py0, py1); }
    if (x0 <= 0 && y0 <= 0 && x1 >= aw && y1 >= ah) return null; // 沒有可裁的
    const sx = Math.floor(x0 / k), sy = Math.floor(y0 / k), sw = Math.min(W - sx, Math.ceil((x1 - x0) / k)), sh = Math.min(H - sy, Math.ceil((y1 - y0) / k));
    return { x: sx, y: sy, w: sw, h: sh };
  } catch (e) { return null; }
}
function cropCanvas(src, b) { // src：canvas 或已載入的 Image；b：{x,y,w,h}（原圖像素）
  const out = document.createElement('canvas'); out.width = Math.round(b.w); out.height = Math.round(b.h);
  const g = out.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, out.width, out.height);
  g.drawImage(src, Math.round(b.x), Math.round(b.y), out.width, out.height, 0, 0, out.width, out.height);
  return out;
}
function autoCrop(cv) { const b = autoBox(cv); return b ? cropCanvas(cv, b) : cv; }
const canvasJpeg = cv => new Promise((ok, no) => cv.toBlob(b => (b ? ok(b) : no(new Error('影像轉檔失敗'))), 'image/jpeg', 0.92));
// 把裁好的各頁 JPEG 包成 PDF（每頁一張影像，頁面大小 pw×ph 點）。上傳裁切後的 PDF 目次用，不需要另外載入程式庫。
// list：[{ jpg: Uint8Array, w, h（像素）, pw, ph（點） }]
function tocMakePdf(list) {
  const enc = new TextEncoder(), parts = [], offs = [];
  let len = 0;
  const put = x => { const b = typeof x === 'string' ? enc.encode(x) : x; parts.push(b); len += b.length; };
  const obj = (n, body) => { offs[n] = len; put(n + ' 0 obj\n'); body(); put('\nendobj\n'); };
  put('%PDF-1.4\n%âãÏÓ\n'); // 第二行放非 ASCII 字元，標示這是二進位檔
  obj(1, () => put('<< /Type /Catalog /Pages 2 0 R >>'));
  obj(2, () => put(`<< /Type /Pages /Kids [${list.map((_, i) => 3 + i * 3 + ' 0 R').join(' ')}] /Count ${list.length} >>`));
  list.forEach((p, i) => {
    const o = 3 + i * 3, w = p.pw.toFixed(2), h = p.ph.toFixed(2), cs = `q ${w} 0 0 ${h} 0 0 cm /Im0 Do Q`;
    obj(o, () => put(`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${w} ${h}] /Resources << /XObject << /Im0 ${o + 2} 0 R >> >> /Contents ${o + 1} 0 R >>`));
    obj(o + 1, () => put(`<< /Length ${cs.length} >>\nstream\n${cs}\nendstream`));
    obj(o + 2, () => { put(`<< /Type /XObject /Subtype /Image /Width ${p.w} /Height ${p.h} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ${p.jpg.length} >>\nstream\n`); put(p.jpg); put('\nendstream'); });
  });
  const total = 3 + list.length * 3, xref = len;
  put(`xref\n0 ${total}\n0000000000 65535 f \n` + offs.slice(1).map(x => String(x).padStart(10, '0') + ' 00000 n \n').join(''));
  put(`trailer\n<< /Size ${total} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`);
  return new Blob(parts, { type: 'application/pdf' });
}
/* ---------- 手動裁切的記憶：以「佔整頁的比例」存在瀏覽器，下次開同一份檔案同一頁會直接套用 ---------- */
const crKey = (name, i) => 'tocCrop:' + name + ':' + i;
function crLoad(name, i) { try { const v = JSON.parse(localStorage.getItem(crKey(name, i)) || 'null'); return v && v.w > 0 && v.h > 0 ? v : null; } catch (e) { return null; } }
function crSave(name, i, v) { try { if (v) localStorage.setItem(crKey(name, i), JSON.stringify(v)); else localStorage.removeItem(crKey(name, i)); } catch (e) {} }
// 儲存後檔案改名：記住的裁切範圍跟著搬到新檔名，不然上傳時會退回自動偵測的範圍
function crRename(from, to) {
  try {
    const a = crKey(from, ''), b = crKey(to, ''), keys = Object.keys(localStorage);
    keys.filter(k => k.startsWith(b)).forEach(k => localStorage.removeItem(k));
    keys.filter(k => k.startsWith(a)).forEach(k => { localStorage.setItem(b + k.slice(a.length), localStorage.getItem(k)); localStorage.removeItem(k); });
  } catch (e) {}
}
function tvMount(f) {
  TV.images = null; TV.cropped = null;
  if (tvObs) { tvObs.disconnect(); tvObs = null; }
  const box = $('tocTable'), vw = make('div', 'pv-viewer toc-viewer'), img = make('img'), tag = make('span', 'pv-tag'), zoom = make('div', 'pv-zoom');
  img.alt = f.name; img.draggable = false;
  const V = { x: 0, y: 0, s: 1, fit: 1, nw: 0, nh: 0, moved: false };
  let cropping = false, crSync = null; // 手動裁切模式中；crSync：縮放／移動時同步裁切框位置
  TV.onKey = null;
  const apply = () => { img.style.width = V.nw * V.s + 'px'; img.style.height = V.nh * V.s + 'px'; img.style.left = V.x + 'px'; img.style.top = V.y + 'px'; if (crSync) crSync(); maskSync(); };
  const fit = () => {
    if (!img.naturalWidth || !vw.clientWidth || !vw.clientHeight) return;
    V.nw = img.naturalWidth; V.nh = img.naturalHeight;
    const L = strip.hidden ? 0 : strip.offsetWidth + 8; // 左邊縮圖欄佔的寬度：影像排在它右邊
    V.fit = V.s = Math.min((vw.clientWidth - L - 16) / V.nw, (vw.clientHeight - 16) / V.nh);
    V.x = L + (vw.clientWidth - L - V.nw * V.s) / 2; V.y = (vw.clientHeight - V.nh * V.s) / 2; V.moved = false; apply();
  };
  const zoomBy = (k, cx, cy) => {
    const s = Math.min(8, Math.max(V.fit * 0.5, V.s * k)), r = s / V.s;
    V.x = cx - (cx - V.x) * r; V.y = cy - (cy - V.y) * r; V.s = s; V.moved = true; apply();
  };
  img.addEventListener('load', fit);
  vw.addEventListener('wheel', e => { if (e.target.closest('.toc-thumbs')) return; e.preventDefault(); const r = vw.getBoundingClientRect(); zoomBy(e.deltaY < 0 ? 1.15 : 1 / 1.15, e.clientX - r.left, e.clientY - r.top); }, { passive: false });
  let drag = null;
  vw.addEventListener('pointerdown', e => {
    if (e.target.closest('.pv-zoom') || e.target.closest('.toc-thumbs') || e.target.closest('.cr-bar') || e.target.closest('.qs-menu') || e.button === 2) return;
    if (cropping && e.button === 0 && !e.shiftKey) { crDown(e); return; } // 手動裁切：拖曳框／把手／在空白處拉新框（Shift＋拖曳或中鍵仍可移動影像）
    // 左鍵拖曳＝框選文字（本機 OCR，見 tocqs.js）；移動影像改用 Shift＋拖曳或滑鼠中鍵（和逐頁核對相同）
    if (e.button === 0 && !e.shiftKey && img.naturalWidth) { tqStart(e, vw, img, V); return; }
    tqClose();
    drag = { x: e.clientX - V.x, y: e.clientY - V.y }; vw.setPointerCapture(e.pointerId); vw.classList.add('panning');
  });
  vw.addEventListener('pointermove', e => { if (drag) { V.x = e.clientX - drag.x; V.y = e.clientY - drag.y; V.moved = true; apply(); } });
  vw.addEventListener('pointerup', () => { drag = null; vw.classList.remove('panning'); });

  const btn = (text, fn, label) => { const b = make('button', '', text); b.type = 'button'; if (label) b.setAttribute('aria-label', label); b.onclick = fn; zoom.append(b); return b; };
  const prev = btn('‹ 上一頁', () => go(idx - 1)), next = btn('下一頁 ›', () => go(idx + 1));
  btn('✂ 裁切', () => enterCrop(), '手動裁切這一頁');
  btn('−', () => zoomBy(0.8, vw.clientWidth / 2, vw.clientHeight / 2), '縮小');
  btn('符合視窗', fit);
  btn('＋', () => zoomBy(1.25, vw.clientWidth / 2, vw.clientHeight / 2), '放大');
  const strip = make('div', 'toc-thumbs'); strip.hidden = true; // 縮圖欄：放在檢視框裡的左側，多頁時才顯示
  const mask = make('div', 'cr-mask'), keep = make('div', 'cr-keep'); mask.hidden = true; mask.append(keep); // 裁掉的範圍：半透明蓋住（maskSync）
  vw.append(img, mask, tag, zoom, strip); box.replaceChildren(vw);
  tvObs = new ResizeObserver(() => { if (!V.moved) fit(); }); tvObs.observe(vw);

  let pages = [], idx = 0, pdf = null, thumbs = [];
  /* ---------- 左側縮圖欄：每頁一張縮圖（捲到才轉出來），點一下跳到那一頁，目前頁會標示 ---------- */
  function buildThumbs() {
    if (pages.length < 2) return;
    strip.hidden = false; fit(); // 縮圖欄出現後，影像要往右讓出位置
    const io = new IntersectionObserver(es => es.forEach(en => {
      if (!en.isIntersecting) return;
      io.unobserve(en.target); thumbFill(+en.target.dataset.i, en.target);
    }), { root: strip, rootMargin: '200px 0px' });
    thumbs = pages.map((_, i) => {
      const b = make('button', 'toc-thumb'), im = make('img'), n = make('span', '', String(i + 1));
      b.type = 'button'; b.dataset.i = i; b.title = '第 ' + (i + 1) + ' 頁'; b.setAttribute('aria-label', '跳到第 ' + (i + 1) + ' 頁');
      im.alt = ''; im.draggable = false; b.append(im, n); b.onclick = () => go(i); strip.append(b); io.observe(b);
      return b;
    });
    thumbs.forEach((t, j) => t.classList.toggle('on', j === idx));
  }
  async function thumbFill(i, b) {
    try {
      const pg = await pdf.getPage(i + 1), vp0 = pg.getViewport({ scale: 1 }), vp = pg.getViewport({ scale: 200 / vp0.width }); // 縮圖寬約 100px，取 2 倍讓高解析螢幕也清楚
      const cv = document.createElement('canvas'); cv.width = vp.width; cv.height = vp.height;
      await pg.render({ canvasContext: cv.getContext('2d'), viewport: vp }).promise;
      if (alive()) b.querySelector('img').src = cv.toDataURL('image/jpeg', 0.7);
    } catch (e) { /* 縮圖失敗不影響主畫面 */ }
  }
  const alive = () => TOC.cur === f.name && vw.isConnected;
  /* ---------- 預覽顯示整頁原圖，裁掉的部分蓋半透明灰色、保留範圍畫虛線框；AI 辨識仍然只用裁好的 p.url ---------- */
  const viewSrc = p => (p.box && p.full ? p.full : p.url);
  function maskSync() {
    const p = pages[idx], show = !cropping && !!p && !!p.box && !!p.full && img.getAttribute('src') === p.full;
    mask.hidden = !show;
    if (!show) return;
    mask.style.left = V.x + 'px'; mask.style.top = V.y + 'px'; mask.style.width = V.nw * V.s + 'px'; mask.style.height = V.nh * V.s + 'px';
    keep.style.left = p.box.x * V.s + 'px'; keep.style.top = p.box.y * V.s + 'px'; keep.style.width = p.box.w * V.s + 'px'; keep.style.height = p.box.h * V.s + 'px';
  }
  /* ---------- 手動裁切：在「整頁原圖」上拖出要保留的範圍，套用後這頁的預覽、AI 辨識、框選 OCR 都用裁好的圖 ---------- */
  const setSrc = u => (img.getAttribute('src') === u ? Promise.resolve() : new Promise(ok => { img.addEventListener('load', ok, { once: true }); img.addEventListener('error', ok, { once: true }); img.src = u; }));
  const loadImg = u => new Promise((ok, no) => { const x = new Image(); x.onload = () => ok(x); x.onerror = () => no(new Error('影像載入失敗')); x.src = u; });
  const cbox = make('div', 'cr-box'), cbar = make('div', 'cr-bar'), cinfo = make('span', 'cr-info');
  cbox.dataset.h = 'move';
  ['nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w'].forEach(h => { const d = make('i', 'cr-h cr-' + h); d.dataset.h = h; cbox.append(d); });
  let R = null, crAuto = false, crDrag = null; // R：目前裁切框（整頁原圖的像素）；crAuto：框是「自動偵測」的結果、使用者沒再動過
  const MINW = 24;
  const crBtn = (text, fn, cls) => { const b = make('button', cls || '', text); b.type = 'button'; b.onclick = fn; cbar.append(b); return b; };
  crBtn('套用裁切', () => crApply(), 'primary'); crBtn('自動偵測', () => crAutoSet()); crBtn('整頁', () => { R = { x: 0, y: 0, w: V.nw, h: V.nh }; crAuto = false; crSync(); }); crBtn('取消', () => exitCrop());
  cbar.append(cinfo);
  const crShow = () => { cbox.style.left = V.x + R.x * V.s + 'px'; cbox.style.top = V.y + R.y * V.s + 'px'; cbox.style.width = R.w * V.s + 'px'; cbox.style.height = R.h * V.s + 'px'; cinfo.textContent = `${Math.round(R.w)} × ${Math.round(R.h)} px・Enter 套用／Esc 取消`; };
  async function enterCrop() {
    const p = pages[idx];
    if (cropping || !p || !p.url) return;
    tqClose(); cropping = true; vw.classList.add('cropping');
    if (!p.full) p.full = p.url;
    await setSrc(p.full); fit(); // 先顯示整頁原圖
    R = p.box ? { ...p.box } : { x: 0, y: 0, w: V.nw, h: V.nh }; crAuto = !!p.box && !p.manual;
    vw.append(cbox, cbar); crSync = crShow; crShow();
  }
  async function exitCrop() {
    if (!cropping) return;
    cropping = false; crSync = null; crDrag = null; vw.classList.remove('cropping'); cbox.remove(); cbar.remove();
    await setSrc(viewSrc(pages[idx])); fit();
  }
  async function crAutoSet() {
    const p = pages[idx], im = await loadImg(p.full), cv = document.createElement('canvas'); cv.width = im.naturalWidth; cv.height = im.naturalHeight; cv.getContext('2d').drawImage(im, 0, 0);
    if (!cropping) return;
    const b = autoBox(cv); R = b ? { ...b } : { x: 0, y: 0, w: cv.width, h: cv.height }; crAuto = true; crShow();
    if (!b) toast('沒有偵測到可裁的邊，已選整頁');
  }
  async function crApply() {
    if (!cropping || !R) return;
    const p = pages[idx], i = idx, im = await loadImg(p.full), r = { x: Math.round(R.x), y: Math.round(R.y), w: Math.round(R.w), h: Math.round(R.h) };
    p.box = r; p.manual = !crAuto; p.url = cropCanvas(im, r).toDataURL('image/jpeg', 0.92);
    if (p.W) crSave(f.name, i, crAuto ? null : { x: r.x / p.W, y: r.y / p.H, w: r.w / p.W, h: r.h / p.H }); // 只有 PDF 記得（圖檔沒有固定的整頁尺寸）
    await exitCrop(); toast(crAuto ? '已套用自動裁切' : '已套用手動裁切（下次開啟這份檔案會記住）');
  }
  function crDown(e) {
    const rc = vw.getBoundingClientRect(), h = e.target.dataset ? e.target.dataset.h : '';
    const pt = ev => ({ x: Math.min(V.nw, Math.max(0, (ev.clientX - rc.left - V.x) / V.s)), y: Math.min(V.nh, Math.max(0, (ev.clientY - rc.top - V.y) / V.s)) });
    crDrag = { h: h || '', pt, p0: pt(e), r0: { ...R } };
    vw.setPointerCapture(e.pointerId); e.preventDefault();
  }
  vw.addEventListener('pointermove', e => {
    if (!crDrag || !cropping) return;
    const { h, pt, p0, r0 } = crDrag, p = pt(e); let l, t, r, b;
    if (h === 'move') {
      const x = Math.min(V.nw - r0.w, Math.max(0, r0.x + p.x - p0.x)), y = Math.min(V.nh - r0.h, Math.max(0, r0.y + p.y - p0.y));
      R = { x, y, w: r0.w, h: r0.h };
    } else {
      if (!h) { l = p0.x; t = p0.y; r = p.x; b = p.y; } // 在空白處拉新框
      else { l = r0.x; t = r0.y; r = r0.x + r0.w; b = r0.y + r0.h; if (h.includes('w')) l = p.x; if (h.includes('e')) r = p.x; if (h.includes('n')) t = p.y; if (h.includes('s')) b = p.y; }
      R = { x: Math.min(l, r), y: Math.min(t, b), w: Math.abs(r - l), h: Math.abs(b - t) };
    }
    crAuto = false; crShow();
  });
  vw.addEventListener('pointerup', () => {
    if (!crDrag) return;
    if (cropping && R && (R.w < MINW || R.h < MINW)) R = crDrag.r0; // 太小（單純點一下）：還原
    crDrag = null; if (cropping) crShow();
  });
  TV.onKey = e => {
    if (!cropping || !vw.isConnected || /^(INPUT|TEXTAREA|SELECT)$/.test((e.target || {}).tagName || '')) return;
    if (e.key === 'Enter') { e.preventDefault(); crApply(); } else if (e.key === 'Escape') { e.preventDefault(); exitCrop(); }
  };
  async function go(i) {
    if (cropping || i < 0 || i >= pages.length) return;
    idx = i; prev.disabled = i === 0; next.disabled = i === pages.length - 1;
    thumbs.forEach((t, j) => t.classList.toggle('on', j === i)); if (thumbs[i]) thumbs[i].scrollIntoView({ block: 'nearest' });
    tag.textContent = `第 ${i + 1}${pages.length > 1 ? ' / ' + pages.length : ''} 頁・${f.name}`;
    if (!pages[i].url) {
      tag.textContent += '（轉換中…）';
      await ensure(i);
      if (!alive() || idx !== i) return;
      tag.textContent = `第 ${i + 1}${pages.length > 1 ? ' / ' + pages.length : ''} 頁・${f.name}`;
    }
    mask.hidden = true; // 換頁時先收起舊的遮罩，影像載入後 fit() 會重畫
    img.src = viewSrc(pages[i]);
  }
  async function ensure(i) {
    if (pages[i].url) return;
    const pg = await pdf.getPage(i + 1), vp0 = pg.getViewport({ scale: 1 });
    const sc = Math.min(3, 3200 / Math.max(vp0.width, vp0.height)), vp = pg.getViewport({ scale: sc });
    const cv = document.createElement('canvas'); cv.width = vp.width; cv.height = vp.height;
    await pg.render({ canvasContext: cv.getContext('2d'), viewport: vp }).promise;
    const p = pages[i], sv = crLoad(f.name, i); // 有手動裁切過的就用記住的範圍，否則自動偵測
    p.full = cv.toDataURL('image/jpeg', 0.92); p.W = cv.width; p.H = cv.height; p.sc = sc; // sc：每一 PDF 點是幾個像素（組回 PDF 時用來還原頁面大小）
    p.manual = !!sv; p.box = sv ? { x: sv.x * cv.width, y: sv.y * cv.height, w: sv.w * cv.width, h: sv.h * cv.height } : autoBox(cv);
    p.url = p.box ? cropCanvas(cv, p.box).toDataURL('image/jpeg', 0.92) : p.full;
  }
  // 給 AI 辨識用：前 max 頁（封面、目錄頁）縮成長邊 2000 的 JPEG（base64）
  TV.images = async (max, onPage) => { // onPage(已完成頁數, 總頁數)：給辨識進度圈用
    const out = [], n = Math.min(max, pages.length);
    for (let i = 0; i < n; i++) {
      await ensure(i);
      const im = await new Promise((ok, no) => { const x = new Image(); x.onload = () => ok(x); x.onerror = () => no(new Error('影像載入失敗')); x.src = pages[i].url; });
      const k = Math.min(1, 2000 / Math.max(im.naturalWidth, im.naturalHeight)), cv = document.createElement('canvas');
      cv.width = Math.round(im.naturalWidth * k); cv.height = Math.round(im.naturalHeight * k);
      const g = cv.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, cv.width, cv.height); g.drawImage(im, 0, 0, cv.width, cv.height);
      out.push(cv.toDataURL('image/jpeg', 0.9).split(',')[1]);
      if (onPage) onPage(i + 1, n);
    }
    return out;
  };
  // 上傳到後台用：照預覽的裁切（自動裁邊、手動裁切、OCR 裁掉的鄰頁殘影）產生裁好的檔案。
  // PDF → 每頁裁好後重新組成 PDF；圖檔 → 裁好的 JPEG。沒有任何一頁被裁切就回 null（上傳原檔，不必重新壓縮）。
  TV.cropped = async () => {
    if (cropping) throw new Error('請先按「套用裁切」或「取消」，再上傳');
    if (!pages.length) throw new Error('影像還沒載入完成，請稍候再試');
    for (let i = 0; i < pages.length; i++) await ensure(i);
    if (!pages.some(p => p.box)) return null;
    const stem = f.name.replace(/\.[^.]+$/, '');
    if (f.type !== 'application/pdf') {
      const p = pages[0], im = await loadImg(p.full || p.url);
      return { blob: await canvasJpeg(cropCanvas(im, p.box)), name: stem + '.jpg' };
    }
    const list = [];
    for (const p of pages) {
      const im = await loadImg(p.full || p.url), b = p.box || { x: 0, y: 0, w: im.naturalWidth, h: im.naturalHeight };
      const cv = cropCanvas(im, b), k = p.sc || 1;
      list.push({ jpg: new Uint8Array(await (await canvasJpeg(cv)).arrayBuffer()), w: cv.width, h: cv.height, pw: cv.width / k, ph: cv.height / k });
    }
    return { blob: tocMakePdf(list), name: f.name };
  };
  // 「本機 OCR 分析+裁切」：cut = {x0,x1} 是「目前裁好的圖」裡要保留的橫向比例，疊加到原本的裁切框上（不寫進瀏覽器記憶，重新開檔就回到自動裁切）
  TV.applyStrip = async (i, cut) => {
    const p = pages[i];
    if (!p || !p.url || cropping || !(cut.x1 > cut.x0)) return;
    if (!p.full) p.full = p.url;
    const im = await loadImg(p.full);
    if (!alive()) return;
    const b = p.box || { x: 0, y: 0, w: im.naturalWidth, h: im.naturalHeight };
    const r = { x: Math.round(b.x + cut.x0 * b.w), y: Math.round(b.y), w: Math.round((cut.x1 - cut.x0) * b.w), h: Math.round(b.h) };
    p.box = r; p.manual = true; p.url = cropCanvas(im, r).toDataURL('image/jpeg', 0.92);
    if (i === idx) { await setSrc(viewSrc(p)); fit(); }
  };
  (async () => {
    try {
      if (f.type === 'application/pdf') {
        tag.textContent = '載入 PDF 中…';
        await loadPdfJs();
        pdf = await pdfjsLib.getDocument({ url: tocUrl(f.name), cMapUrl: PDFJS + 'cmaps/', cMapPacked: true }).promise;
        if (!alive()) return;
        pages = Array.from({ length: pdf.numPages }, () => ({ url: '' }));
      } else pages = [{ url: tocUrl(f.name) }];
      buildThumbs();
      await go(0);
    } catch (e) {
      if (!alive()) return;
      tag.textContent = '無法顯示：' + e.message;
      if (f.type === 'application/pdf') { const fr = make('iframe', 'toc-frame'); fr.title = f.name; fr.src = tocUrl(f.name); box.replaceChildren(fr); } // 備援：瀏覽器內建的 PDF 檢視
    }
  })();
}
async function tocShow() {
  const box = $('tocTable'), f = TOC.files.find(x => x.name === TOC.cur);
  $('tocInfo').textContent = f ? f.name : ''; $('tocStatus').textContent = '';
  ['tocOpen', 'tocUpload', 'tocDry', 'tocAi'].forEach(id => { $(id).disabled = !f; });
  // 有 AI 草稿就先填上：批次辨識進行中，下面的 info 請求要排隊等伺服器（php -S 一次只處理一個），欄位會空白很久
  tocFillForm(f && f.draft && !f.saved ? f.draft : null, f);
  if (!f) { box.replaceChildren(make('div', 'toc-empty', TOC.files.length ? '請從左側「資料」選擇目次檔案' : 'toc 資料夾裡沒有圖檔或 PDF')); return; }
  tvMount(f);
  try {
    const r = parse(await api('uploadToc.php', { action: 'info', f: f.name }), {});
    if (TOC.cur !== f.name) return;
    tocFillForm(r.meta, f); $('tocStatus').textContent = tocStatusText(r.upload);
    const m = r.meta || {};
    if (m['AI辨識'] && !m['建立時間']) $('tocStatus').textContent = `🤖 AI 辨識草稿（${m['AI辨識']}${m['AI模型'] ? '，' + m['AI模型'] : ''}），請核對後按「儲存」。` + $('tocStatus').textContent;
  } catch (e) {}
}

// 目次模式下，側欄的「資料」下拉選單改列 toc 資料夾的檔案
const tocOrigChange = $('issueSelect').onchange;
$('issueSelect').onchange = e => {
  if (!tocMode()) return tocOrigChange.call($('issueSelect'), e);
  TOC.cur = $('issueSelect').value; tocShow();
};

/* ---------- 用刊名到後台查 ISSN（封面沒印 ISSN 時） ---------- */
function tocSetIssn(it) {
  const el = $('tmIssn'); el.value = it.issn;
  const main = String(it.title || '').replace(/[（(].*$/, '').trim(); // 刊名一併改成後台的正式刊名（去掉「(原刊名:…)」附註）
  if (main && $('tmName').value.trim() !== main) { $('tmName').value = main; $('tmName').classList.add('ai-filled'); setTimeout(() => $('tmName').classList.remove('ai-filled'), 1800); }
  el.classList.add('ai-filled'); setTimeout(() => el.classList.remove('ai-filled'), 1800);
  $('tmIssnCands').hidden = true;
  toast('已填入 ISSN：' + it.issn + '（後台：' + it.title + '），請核對後按「儲存」');
}
// 回傳 true 表示 ISSN 欄位已填好
async function tocFindIssn() {
  const name = $('tmName').value.trim(), issn = $('tmIssn').value.trim(), btn = $('tmIssnFind'), cands = $('tmIssnCands');
  if (!name && !issn) { toast('請先填寫刊名或 ISSN，才能到後台查詢'); return false; }
  btn.disabled = true; btn.textContent = '查詢中…'; cands.hidden = true; cands.replaceChildren();
  try {
    const txt = await api('lookupJournal.php', name ? { title: name } : { issn }); // 刊名空白而有 ISSN：反過來用 ISSN 帶出刊名
    const d = parse(txt, { items: [] }), items = (d.items || []).filter(x => x.issn);
    if (!items.length) { toast(!name ? '後台找不到 ISSN「' + issn + '」的期刊：請核對 ISSN，或直接輸入刊名' : d.items && d.items.length ? '後台有這本期刊，但沒有登錄 ISSN' : '後台找不到「' + name + '」：請確認刊名（後台用繁體），或直接輸入 ISSN'); return false; }
    if (items.length === 1) { tocSetIssn(items[0]); if (d.note) showNotice(d.note); return true; } // 改用最佳比對時，說明採用了哪一本與相似度
    items.forEach(it => { const b2 = make('button', 'btn', it.title + '・' + it.issn); b2.type = 'button'; b2.onclick = () => tocSetIssn(it); cands.append(b2); });
    cands.hidden = false; toast(d.note || ('後台有 ' + items.length + ' 本符合，請選一本'));
    return false;
  } catch (e) { toast('到後台查詢失敗：' + e.message); return false; }
  finally { btn.disabled = false; btn.textContent = '查詢'; }
}
$('tmIssnFind').onclick = tocFindIssn;
$('tmNewYes').onchange = () => { if ($('tmNewYes').checked) $('tmNewNo').checked = false; };
$('tmNewNo').onchange = () => { if ($('tmNewNo').checked) $('tmNewYes').checked = false; };
function tocMeta() {
  const meta = {};
  Object.keys(TM).forEach(k => { meta[k] = $(TM[k]).value.trim(); });
  meta['新到狀態'] = $('tmNewYes').checked ? 'yes' : $('tmNewNo').checked ? 'no' : '';
  return meta;
}
// 儲存欄位；伺服器會依「刊名-年月-第x卷第x期第x號」（沒填的省略）把 toc/ 裡的檔案改名，這裡同步更新畫面。回傳 {renamed, note}
// 必填：刊名、年（四位數）、月（1～12，或季節等文字）；卷、期、號可以不填。回傳錯誤訊息（空字串＝通過），並把缺的欄位標紅、游標移到第一個
const TOC_REQUIRED = [
  ['tmName', '刊名', v => v !== ''],
  ['tmYear', '年', v => /^\d{4}$/.test(v)],
  ['tmMonth', '月', v => { // 純數字要是 1～12 或合刊範圍「4-6」；其他文字（春、Spring…）都收
    const s = toHalfWidth(v).replace(/月$/, ''), m = s.match(/^(\d{1,2})(?:-(\d{1,2}))?$/);
    if (!/^[\d\s~～－–—-]*$/.test(s)) return true;
    return !!m && +m[1] >= 1 && +m[1] <= 12 && (m[2] === undefined || (+m[2] >= +m[1] && +m[2] <= 12));
  }]
];
const TOC_REQUIRED_HINT = { 年: '年（須為四位數字，如 2026）', 月: '月（數字須為 1～12，合刊可填 4-6；也可填春、Spring 等文字）' };
function tocValidate() {
  const bad = [];
  TOC_REQUIRED.forEach(([id, label, ok]) => {
    const el = $(id), miss = !ok(el.value.trim());
    el.classList.toggle('req-miss', miss);
    if (miss) bad.push([el, TOC_REQUIRED_HINT[label] || label]);
  });
  if (!bad.length) return '';
  bad[0][0].focus();
  return '以下欄位為必填：' + bad.map(b => b[1]).join('、');
}
TOC_REQUIRED.forEach(([id]) => $(id).addEventListener('input', () => $(id).classList.remove('req-miss')));
async function tocSave() {
  const miss = tocValidate();
  if (miss) throw new Error(miss);
  const old = TOC.cur, f = TOC.files.find(x => x.name === old);
  const r = parse(await api('uploadToc.php', { action: 'savemeta', f: old, meta: JSON.stringify(tocMeta()) }), {});
  let renamed = false;
  if (r._name && r._name !== old && f) { // 同一個 f 物件改名，檢視器（已載入的頁面）不用重新載入
    crRename(old, r._name);
    f.name = r._name; TOC.cur = r._name; renamed = true;
    tocFillSelect(); $('tocInfo').textContent = r._name;
    const tag = document.querySelector('.toc-viewer .pv-tag'); if (tag) tag.textContent = tag.textContent.split(old).join(r._name);
  }
  tocFillForm(r, f);
  return { renamed, note: r._note || '' };
}
$('tocForm').onsubmit = async e => {
  e.preventDefault();
  if (!TOC.cur) return;
  try { const s = await tocSave(); toast(s.renamed ? '已儲存，檔名已改為：' + TOC.cur : s.note ? '已儲存目次資料。' + s.note : '已儲存目次資料'); } catch (err) { toast('儲存失敗：' + err.message); }
};
$('tocRefresh').onclick = tocRender;
$('tocOpen').onclick = () => { if (TOC.cur) window.open(tocUrl(TOC.cur), '_blank', 'noopener'); };
async function tocSend(action, btn, label) {
  if (!TOC.cur) return;
  btn.disabled = true; btn.textContent = '處理中…';
  try {
    if (!$('tmIssn').value.trim() && $('tmName').value.trim()) await tocFindIssn(); // 順便把查到的 ISSN 填進欄位；查不到也不擋，伺服器會直接用刊名找期刊
    await tocSave(); // 先把畫面上的欄位存起來，送出的就是畫面上看到的
    const data = new FormData(); data.append('action', action); data.append('f', TOC.cur);
    if ($('tocAllowDup').checked) data.append('allowdup', '1'); // 略過「後台已有這一期」的檢查
    // 上傳裁切後的檔案：照預覽的裁切範圍產生；試送只告訴伺服器「會用裁切後的檔」，不必真的傳檔
    if ($('tocCropped').checked && TV.cropped) {
      btn.textContent = '產生裁切後的檔案…';
      const c = await TV.cropped();
      if (c) { data.append('cropped', '1'); if (action === 'upload') data.append('file', c.blob, c.name); }
      btn.textContent = '處理中…';
    }
    const r = parse(await api('uploadToc.php', data), {});
    $('tocStatus').textContent = tocStatusText(r);
    toast(r.message || (r.ok ? '完成' : '失敗'));
  } catch (e) { $('tocStatus').textContent = '失敗：' + e.message; toast(e.message); }
  finally { btn.disabled = false; btn.textContent = label; }
}
$('tocDry').onclick = () => tocSend('dryrun', $('tocDry'), '試送（不儲存）');
$('tocUpload').onclick = () => {
  if (!TOC.cur) return;
  const dup = $('tocAllowDup').checked;
  if (!confirm('確定要把「' + TOC.cur + '」新增到圖書館後台的期刊目次嗎？\n\n' + (dup ? '【已勾選「允許重複」】即使後台已有同一期，也會再新增一筆，後台會出現重複的資料。\n\n' : '') + '送出後要到後台才能刪除。建議先按「試送」確認。')) return;
  tocSend('upload', $('tocUpload'), '上傳目次');
};

/* ---------- AI 辨識：讀封面／目錄頁，自動填入左側欄位（草稿，核對後按「儲存」） ---------- */
$('tocAi').onclick = async () => {
  if (!TOC.cur || !TV.images) return toast('影像還沒載入完成');
  const picked = await askEngine({ crop: true }); // 先問：API 分析（Gemini）、本機 OCR 分析（免費），或本機 OCR 分析+裁切
  if (!picked) return;
  const eng = picked === 'api' ? 'api' : 'local', withCrop = picked === 'localcrop', file = TOC.cur;
  const btn = $('tocAi'), label = btn.textContent, box = $('tocTable').querySelector('.toc-viewer');
  // 進度圈：分三段。①轉頁面影像 0～25%（照實際完成頁數）②等伺服器辨識 25～92%（伺服器不回報進度，依經過時間估算，越接近越慢、不會提早跑滿）③收到結果 92%，查 ISSN 完成後 100%
  let timer = null;
  const setProg = p => { btn.style.setProperty('--p', p); btn.textContent = '辨識中 ' + Math.round(p) + '%'; };
  btn.disabled = true; btn.classList.add('loading', 'prog'); setProg(2);
  if (box && typeof aiScan === 'function') aiScan(box, true);
  try {
    const images = await TV.images(2, (d, n) => setProg(2 + 23 * d / n));
    const body = new URLSearchParams(); images.forEach(x => body.append('images[]', x)); body.append('name', TOC.cur.replace(/\.[^.]+$/, ''));
    if (eng === 'local') body.append('engine', 'local');
    if (withCrop) body.append('crop', '1');
    const t0 = Date.now(), tau = eng === 'local' ? 10000 : 5000; // 本機 OCR 約十幾秒、API 約幾秒
    setProg(25); timer = setInterval(() => setProg(25 + 67 * (1 - Math.exp(-(Date.now() - t0) / tau))), 200);
    const txt = await api('analyzeToc.php', body);
    clearInterval(timer); timer = null; setProg(92);
    const a = parse(txt, null), filled = [];
    if (!a || typeof a !== 'object') throw new Error('伺服器回應不是正確的結果（可能執行逾時）：' + String(txt).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 120));
    Object.keys(TM).forEach(key => {
      const v = (a[key] || '').trim(); if (!v || !(key in a)) return;
      const el = $(TM[key]); if (el.tagName === 'SELECT') return;
      el.value = v; filled.push(key);
      el.classList.add('ai-filled'); setTimeout(() => el.classList.remove('ai-filled'), 1800);
    });
    toast(filled.length ? `AI 已填入：${filled.join('、')}${a['刊名校正'] ? `（刊名已依後台校正：${a['刊名校正']}）` : ''}，請核對後按「儲存」` : 'AI 沒有在影像上找到卷期年月資料');
    if (withCrop && TOC.cur === file) { // 把伺服器裁掉的鄰頁殘影套到預覽（半透明標出）
      const cuts = a['裁切'] || []; let n = 0;
      for (let i = 0; i < cuts.length; i++) if (cuts[i] && TV.applyStrip) { await TV.applyStrip(i, cuts[i]); n++; }
      toast((filled.length ? `AI 已填入：${filled.join('、')}，請核對後按「儲存」。` : 'AI 沒有在影像上找到卷期年月資料。') + (n ? `已裁掉 ${n} 頁的鄰頁殘影（灰色部分），不對可按「✂ 裁切」調整` : '沒有找到需要再裁的鄰頁殘影'));
    }
    const cur = TOC.files.find(x => x.name === file); // 記下「做過 AI 辨識」，清單顯示 🤖（欄位已有值的不覆蓋）
    if (cur && filled.length) {
      const meta = {}; filled.forEach(k => { meta[k] = $(TM[k]).value; });
      try { cur.draft = parse(await api('uploadToc.php', { action: 'aidraft', f: file, meta: JSON.stringify(meta), model: a.model || '' }), meta); cur.ai = true; tocFillSelect(); } catch (e) { /* 記號寫不進去不影響辨識結果 */ }
    }
    // 封面通常不印 ISSN：讀到刊名、ISSN 還是空的，就用刊名到後台查
    if (!$('tmIssn').value.trim() !== !$('tmName').value.trim()) await tocFindIssn(); // 刊名、ISSN 只有一個有值：到後台帶出另一個
    setProg(100); await new Promise(ok => setTimeout(ok, 300)); // 讓使用者看到滿圈
  } catch (e) { toast('AI 辨識失敗：' + e.message); }
  finally { if (timer) clearInterval(timer); if (box && typeof aiScan === 'function') aiScan(box, false); btn.disabled = false; btn.textContent = label; btn.classList.remove('loading', 'prog'); btn.style.removeProperty('--p'); }
};
