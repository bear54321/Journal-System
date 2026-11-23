/* ---------- 期刊目次：toc/ 資料夾的圖檔與 PDF；左側編輯欄位，右側預覽，可試送／上傳到圖書館後台（uploadToc.php） ---------- */
const TOC = { files: [], cur: '' };
const tocUrl = f => 'uploadToc.php?action=file&f=' + encodeURIComponent(f);
const tocMode = () => $('app').classList.contains('mode-toc');
const TM = { 刊名: 'tmName', ISSN: 'tmIssn', 狀態: 'tmStatus', 卷: 'tmVol', 期: 'tmIssue', 號: 'tmNo', 年: 'tmYear', 月: 'tmMonth' };

function tocStatusText(s) {
  return s && s.time ? `最近${s.dry ? '試送' : '上傳'}：${s.time}，${s.ok ? '成功' : '失敗'}${s.message ? '：' + s.message : ''}` : '這個檔案尚未上傳過。';
}
function tocFillSelect() {
  $('issueSelect').replaceChildren(new Option('選擇目次檔案', '', false, !TOC.cur), ...TOC.files.map(f => new Option(f.name, f.name, false, f.name === TOC.cur)));
}
function tocFillForm(m, f) {
  m = m || {};
  Object.keys(TM).forEach(k => { $(TM[k]).value = m[k] || ''; $(TM[k]).disabled = !f; });
  $('tmNewYes').checked = m['新到狀態'] ? m['新到狀態'] === 'yes' : !!f; // 後台表單預設 yes
  $('tmNewNo').checked = m['新到狀態'] === 'no';
  $('tmNewYes').disabled = $('tmNewNo').disabled = $('tmSave').disabled = !f;
  $('tmAttach').textContent = f ? f.name : '（請先從左側「資料」選擇目次檔案）';
  [['tmCreator', '建立者'], ['tmCreated', '建立時間'], ['tmUpdater', '更新者'], ['tmUpdated', '更新時間']].forEach(([id, k]) => { $(id).textContent = m[k] || ''; });
}
async function tocRender() {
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
    const gapY = Math.round(ah * 0.04), gapX = Math.round(aw * 0.04), BAND = 0.6;
    for (let r = 0; r < 2; r++) {
      let y = y0, g = 0; // 上
      while (y < y1 - 10 && g <= gapY && rowFrac(y, DARK) <= BAND) { y++; g++; }
      if (y < y1 - 10 && g <= gapY && rowFrac(y, DARK) > BAND) { while (y < y1 - 10 && rowFrac(y, DARK) > BAND) y++; y0 = y; }
      y = y1 - 1; g = 0; // 下
      while (y > y0 + 10 && g <= gapY && rowFrac(y, DARK) <= BAND) { y--; g++; }
      if (y > y0 + 10 && g <= gapY && rowFrac(y, DARK) > BAND) { while (y > y0 + 10 && rowFrac(y, DARK) > BAND) y--; y1 = y + 1; }
      let x = x0; g = 0; // 左
      while (x < x1 - 10 && g <= gapX && colFrac(x, DARK) <= BAND) { x++; g++; }
      if (x < x1 - 10 && g <= gapX && colFrac(x, DARK) > BAND) { while (x < x1 - 10 && colFrac(x, DARK) > BAND) x++; x0 = x; }
      x = x1 - 1; g = 0; // 右
      while (x > x0 + 10 && g <= gapX && colFrac(x, DARK) <= BAND) { x--; g++; }
      if (x > x0 + 10 && g <= gapX && colFrac(x, DARK) > BAND) { while (x > x0 + 10 && colFrac(x, DARK) > BAND) x--; x1 = x + 1; }
    }
    // 2) 貫穿全高的直線：只看左右各 35% 內，墨跡佔該欄 55% 以上；取離內容最近的一條（左側取最右、右側取最左）
    const bw = x1 - x0, isLine = x => colFrac(x, INK) > 0.55;
    let cutL = -1, cutR = -1;
    for (let x = x0; x < x0 + bw * 0.35; x++) if (isLine(x)) cutL = x;
    for (let x = x1 - 1; x >= x1 - bw * 0.35; x--) if (isLine(x)) cutR = x;
    if (cutL >= 0) x0 = cutL + 2;
    if (cutR >= 0) x1 = cutR - 1;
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
/* ---------- 手動裁切的記憶：以「佔整頁的比例」存在瀏覽器，下次開同一份檔案同一頁會直接套用 ---------- */
const crKey = (name, i) => 'tocCrop:' + name + ':' + i;
function crLoad(name, i) { try { const v = JSON.parse(localStorage.getItem(crKey(name, i)) || 'null'); return v && v.w > 0 && v.h > 0 ? v : null; } catch (e) { return null; } }
function crSave(name, i, v) { try { if (v) localStorage.setItem(crKey(name, i), JSON.stringify(v)); else localStorage.removeItem(crKey(name, i)); } catch (e) {} }
function tvMount(f) {
  TV.images = null;
  if (tvObs) { tvObs.disconnect(); tvObs = null; }
  const box = $('tocTable'), vw = make('div', 'pv-viewer toc-viewer'), img = make('img'), tag = make('span', 'pv-tag'), zoom = make('div', 'pv-zoom');
  img.alt = f.name; img.draggable = false;
  const V = { x: 0, y: 0, s: 1, fit: 1, nw: 0, nh: 0, moved: false };
  let cropping = false, crSync = null; // 手動裁切模式中；crSync：縮放／移動時同步裁切框位置
  TV.onKey = null;
  const apply = () => { img.style.width = V.nw * V.s + 'px'; img.style.height = V.nh * V.s + 'px'; img.style.left = V.x + 'px'; img.style.top = V.y + 'px'; if (crSync) crSync(); };
  const fit = () => {
    if (!img.naturalWidth || !vw.clientWidth || !vw.clientHeight) return;
    V.nw = img.naturalWidth; V.nh = img.naturalHeight;
    V.fit = V.s = Math.min((vw.clientWidth - 16) / V.nw, (vw.clientHeight - 16) / V.nh);
    V.x = (vw.clientWidth - V.nw * V.s) / 2; V.y = (vw.clientHeight - V.nh * V.s) / 2; V.moved = false; apply();
  };
  const zoomBy = (k, cx, cy) => {
    const s = Math.min(8, Math.max(V.fit * 0.5, V.s * k)), r = s / V.s;
    V.x = cx - (cx - V.x) * r; V.y = cy - (cy - V.y) * r; V.s = s; V.moved = true; apply();
  };
  img.addEventListener('load', fit);
  vw.addEventListener('wheel', e => { e.preventDefault(); const r = vw.getBoundingClientRect(); zoomBy(e.deltaY < 0 ? 1.15 : 1 / 1.15, e.clientX - r.left, e.clientY - r.top); }, { passive: false });
  let drag = null;
  vw.addEventListener('pointerdown', e => {
    if (e.target.closest('.pv-zoom') || e.target.closest('.cr-bar') || e.target.closest('.qs-menu') || e.button === 2) return;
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
  vw.append(img, tag, zoom); box.replaceChildren(vw);
  tvObs = new ResizeObserver(() => { if (!V.moved) fit(); }); tvObs.observe(vw);

  let pages = [], idx = 0, pdf = null;
  const alive = () => TOC.cur === f.name && vw.isConnected;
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
    await setSrc(pages[idx].url); fit();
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
    tag.textContent = `第 ${i + 1}${pages.length > 1 ? ' / ' + pages.length : ''} 頁・${f.name}`;
    if (!pages[i].url) {
      tag.textContent += '（轉換中…）';
      await ensure(i);
      if (!alive() || idx !== i) return;
      tag.textContent = `第 ${i + 1}${pages.length > 1 ? ' / ' + pages.length : ''} 頁・${f.name}`;
    }
    img.src = pages[i].url;
  }
  async function ensure(i) {
    if (pages[i].url) return;
    const pg = await pdf.getPage(i + 1), vp0 = pg.getViewport({ scale: 1 });
    const sc = Math.min(3, 3200 / Math.max(vp0.width, vp0.height)), vp = pg.getViewport({ scale: sc });
    const cv = document.createElement('canvas'); cv.width = vp.width; cv.height = vp.height;
    await pg.render({ canvasContext: cv.getContext('2d'), viewport: vp }).promise;
    const p = pages[i], sv = crLoad(f.name, i); // 有手動裁切過的就用記住的範圍，否則自動偵測
    p.full = cv.toDataURL('image/jpeg', 0.92); p.W = cv.width; p.H = cv.height;
    p.manual = !!sv; p.box = sv ? { x: sv.x * cv.width, y: sv.y * cv.height, w: sv.w * cv.width, h: sv.h * cv.height } : autoBox(cv);
    p.url = p.box ? cropCanvas(cv, p.box).toDataURL('image/jpeg', 0.92) : p.full;
  }
  // 給 AI 辨識用：前 max 頁（封面、目錄頁）縮成長邊 2000 的 JPEG（base64）
  TV.images = async max => {
    const out = [];
    for (let i = 0; i < Math.min(max, pages.length); i++) {
      await ensure(i);
      const im = await new Promise((ok, no) => { const x = new Image(); x.onload = () => ok(x); x.onerror = () => no(new Error('影像載入失敗')); x.src = pages[i].url; });
      const k = Math.min(1, 2000 / Math.max(im.naturalWidth, im.naturalHeight)), cv = document.createElement('canvas');
      cv.width = Math.round(im.naturalWidth * k); cv.height = Math.round(im.naturalHeight * k);
      const g = cv.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, cv.width, cv.height); g.drawImage(im, 0, 0, cv.width, cv.height);
      out.push(cv.toDataURL('image/jpeg', 0.9).split(',')[1]);
    }
    return out;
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
  tocFillForm(null, f);
  if (!f) { box.replaceChildren(make('div', 'toc-empty', TOC.files.length ? '請從左側「資料」選擇目次檔案' : 'toc 資料夾裡沒有圖檔或 PDF')); return; }
  tvMount(f);
  try {
    const r = parse(await api('uploadToc.php', { action: 'info', f: f.name }), {});
    if (TOC.cur !== f.name) return;
    tocFillForm(r.meta, f); $('tocStatus').textContent = tocStatusText(r.upload);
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
  const name = $('tmName').value.trim(), btn = $('tmIssnFind'), cands = $('tmIssnCands');
  if (!name) { toast('請先填寫刊名，才能到後台查 ISSN'); return false; }
  btn.disabled = true; btn.textContent = '查詢中…'; cands.hidden = true; cands.replaceChildren();
  try {
    const body = new URLSearchParams({ title: name }); const k = getUserKey(); if (k) body.append('api_key', k);
    const r = await fetch('lookupJournal.php', { method: 'POST', body });
    const txt = await r.text(); if (!r.ok) throw new Error(txt || r.status);
    const d = parse(txt, { items: [] }), items = (d.items || []).filter(x => x.issn);
    if (!items.length) { toast(d.items && d.items.length ? '後台有這本期刊，但沒有登錄 ISSN' : '後台找不到「' + name + '」：請確認刊名（後台用繁體），或直接輸入 ISSN'); return false; }
    if (items.length === 1) { tocSetIssn(items[0]); if (d.note) showNotice(d.note); return true; } // 改用最佳比對時，說明採用了哪一本與相似度
    items.forEach(it => { const b2 = make('button', 'btn', it.title + '・' + it.issn); b2.type = 'button'; b2.onclick = () => tocSetIssn(it); cands.append(b2); });
    cands.hidden = false; toast(d.note || ('後台有 ' + items.length + ' 本符合，請選一本'));
    return false;
  } catch (e) { toast('查詢 ISSN 失敗：' + e.message); return false; }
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
// 儲存欄位；伺服器會依「刊名-年月-第O期」把 toc/ 裡的檔案改名，這裡同步更新畫面。回傳 {renamed, note}
async function tocSave() {
  const old = TOC.cur, f = TOC.files.find(x => x.name === old);
  const r = parse(await api('uploadToc.php', { action: 'savemeta', f: old, meta: JSON.stringify(tocMeta()) }), {});
  let renamed = false;
  if (r._name && r._name !== old && f) { // 同一個 f 物件改名，檢視器（已載入的頁面）不用重新載入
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
    const data = { action, f: TOC.cur };
    if ($('tocAllowDup').checked) data.allowdup = '1'; // 略過「後台已有這一期」的檢查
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
  const eng = await askEngine(); // 先問：API 分析（Gemini）或本機 OCR 分析（免費），和逐頁核對相同
  if (!eng) return;
  const btn = $('tocAi'), label = btn.textContent, box = $('tocTable').querySelector('.toc-viewer');
  btn.disabled = true; btn.textContent = '辨識中…'; btn.classList.add('loading');
  if (box && typeof aiScan === 'function') aiScan(box, true);
  try {
    const images = await TV.images(2);
    const body = new URLSearchParams(); images.forEach(x => body.append('images[]', x)); body.append('name', TOC.cur.replace(/\.[^.]+$/, ''));
    if (eng === 'local') body.append('engine', 'local');
    else { const k = getUserKey(); if (k) body.append('api_key', k); }
    const r = await fetch('analyzeToc.php', { method: 'POST', body });
    const txt = await r.text(); if (!r.ok) throw new Error(txt || r.status);
    const a = parse(txt, null), filled = [];
    if (!a || typeof a !== 'object') throw new Error('伺服器回應不是正確的結果（可能執行逾時）：' + String(txt).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 120));
    Object.keys(TM).forEach(key => {
      const v = (a[key] || '').trim(); if (!v || !(key in a)) return;
      const el = $(TM[key]); if (el.tagName === 'SELECT') return;
      el.value = v; filled.push(key);
      el.classList.add('ai-filled'); setTimeout(() => el.classList.remove('ai-filled'), 1800);
    });
    toast(filled.length ? `AI 已填入：${filled.join('、')}${a['刊名校正'] ? `（刊名已依後台校正：${a['刊名校正']}）` : ''}，請核對後按「儲存」` : 'AI 沒有在影像上找到卷期年月資料');
    // 封面通常不印 ISSN：讀到刊名、ISSN 還是空的，就用刊名到後台查
    if (!$('tmIssn').value.trim() && $('tmName').value.trim()) await tocFindIssn();
  } catch (e) { toast('AI 辨識失敗：' + e.message); }
  finally { if (box && typeof aiScan === 'function') aiScan(box, false); btn.disabled = false; btn.textContent = label; btn.classList.remove('loading'); }
};
