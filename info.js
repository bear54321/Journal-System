/* 期刊資訊（模式 mode-info）：在頁面上直接編輯這一期的載體編目（meta.json）。
   欄位與預設值沿用 app.js 的 META_GROUPS／META_DEFAULT（「館藏與開放」：語言、典藏單位、主題展、目錄顯示、
   數位物件前台開放權限、數位物件開放限制、前台可否下載、是否製作浮水印），表單由 buildMeta() 產生，存檔走 saveMeta.php。 */
const infoMode = () => $('app').classList.contains('mode-info');
function infoRender() {
  const is = issue(), body = $('infoBody');
  const ok = !!is.id;
  $('infoSave').disabled = $('infoReset').disabled = !ok;
  if (!ok) { body.replaceChildren(); const p = document.createElement('p'); p.className = 'info-empty'; p.textContent = '請先在左下角「資料」選擇一期。'; body.append(p); return; }
  buildMeta(body);
  infoDecorate(body);
  infoPages();
}

/* ---------- 右側影像：逐張檢視；AI 按鈕辨識的就是這裡顯示的那一張 ---------- */
const INFO = { idx: 0, zoom: 0, book: '' };
function infoPages() {
  const is = issue(), sel = $('infoPage');
  if (INFO.book !== is.id) { INFO.book = is.id; INFO.idx = 0; } // 換期：從第一張（通常是封面）開始
  sel.replaceChildren(...is.pages.map((p, i) => new Option(`第 ${i + 1} 頁・${p.label}${p.pno ? '（頁碼 ' + p.pno + '）' : ''}`, i)));
  infoShow(INFO.idx);
}
function infoShow(i) {
  const is = issue(), n = is.pages.length;
  if (!n) { $('infoImg').removeAttribute('src'); return; }
  INFO.idx = Math.max(0, Math.min(n - 1, i));
  $('infoPage').value = INFO.idx;
  $('infoImg').src = imgUrl(is.id, is.pages[INFO.idx].label);
  $('infoPrev').disabled = INFO.idx === 0; $('infoNext').disabled = INFO.idx === n - 1;
  $('infoStage').scrollTo(0, 0);
}
const infoZoom = () => { $('infoImg').style.width = INFO.zoom ? INFO.zoom + '%' : '100%'; };
$('infoPrev').onclick = () => infoShow(INFO.idx - 1);
$('infoNext').onclick = () => infoShow(INFO.idx + 1);
$('infoPage').onchange = e => infoShow(+e.target.value);
$('infoIn').onclick = () => { INFO.zoom = Math.min(400, (INFO.zoom || 100) * 1.25); infoZoom(); };
$('infoOut').onclick = () => { INFO.zoom = Math.max(40, (INFO.zoom || 100) / 1.25); infoZoom(); };
$('infoFit').onclick = () => { INFO.zoom = 0; infoZoom(); };

/* ---------- 刊名旁的 AI 按鈕：辨識右側顯示的影像，填入多個欄位 ----------
   API（Gemini）：直接看影像讀出刊名、刊期、出版者、出版地、卷號、出版日期。
   本機 OCR：先做區塊分割（Chandra），只推測刊名與出版者。條碼號一律從影像編號的開頭取（空白時才填）。 */
function infoDecorate(body) {
  const inp = body.querySelector('[data-key="刊名"]'); if (!inp) return;
  const row = document.createElement('div'); row.className = 'fi-row'; inp.parentNode.insertBefore(row, inp);
  const btn = document.createElement('button'); btn.className = 'ai-btn'; btn.type = 'button';
  btn.title = '辨識右側顯示的影像，自動填入刊名、刊期、出版者、出版地、卷號、出版日期'; btn.setAttribute('aria-label', 'AI 辨識影像並填入欄位');
  btn.innerHTML = '<span class="ai-star" aria-hidden="true"></span>';
  row.append(btn, inp);
  btn.onclick = () => infoAi(btn);
}
async function infoAi(btn) {
  const is = issue(), p = is.pages[INFO.idx];
  if (!is.id || !p) return toast('這一筆資料沒有影像');
  const eng = await askEngine(); if (!eng) return;
  if (eng === 'api' && !hasKey()) { openAiDlg('請先輸入您的 Gemini API 金鑰，才能使用 AI 辨識。'); return; }
  btn.classList.add('busy', 'on'); btn.disabled = true;
  try {
    if (eng === 'local') await api('ocrBlocks.php', { book: is.id, page: p.label, action: 'get', force: '0', tiles: '1' });
    const res = parse(await api('analyze.php', { book: is.id, page: p.label, mode: 'meta', ...(eng === 'local' ? { engine: 'local' } : {}) }), {});
    const filled = infoFill(res, p.label);
    toast(filled.length ? `已依第 ${INFO.idx + 1} 頁填入：${filled.join('、')}（請核對後按「儲存期刊資訊」）` : `第 ${INFO.idx + 1} 頁沒有辨識到可填的資料，可換一張影像再試`);
  } catch (e) { toast(e.message || String(e)); }
  finally { btn.classList.remove('busy', 'on'); btn.disabled = false; }
}
function infoFill(res, label) {
  const body = $('infoBody'), filled = [];
  const set = (k, v, onlyEmpty) => {
    const c = body.querySelector('[data-key="' + k + '"]'); v = String(v || '').trim();
    if (!c || !v || c.value === v || (onlyEmpty && c.value.trim())) return;
    c.value = v; c.dispatchEvent(new Event('input', { bubbles: true })); // 出版日期 → 年月日 會跟著更新
    c.classList.remove('ai-filled'); void c.offsetWidth; c.classList.add('ai-filled'); filled.push(k);
  };
  ['刊名', '刊期', '出版者', '出版地', '卷號'].forEach(k => set(k, res[k]));
  const dt = normDate(res['西元出版日期(完整)']); if (dt) set('西元出版日期(完整)', dt); // 只採用完整的年月日
  const bc = String(label).match(/^(\d{10,})-/); if (bc) set('條碼號', bc[1], true);
  return filled;
}
$('infoSave').onclick = () => {
  const is = issue(); if (!is.id) return;
  if (!checkMetaDate($('infoBody'))) return;
  const meta = { ...is.meta };
  $('infoBody').querySelectorAll('[data-key]').forEach(c => { meta[c.dataset.key] = c.value.trim(); });
  api('saveMeta.php', { book: is.id, meta: JSON.stringify(meta) })
    .then(() => { is.meta = meta; toast('已儲存期刊資訊'); })
    .catch(e => toast('存檔失敗：' + e.message));
};
$('infoReset').onclick = () => {
  const body = $('infoBody'), keys = (META_GROUPS.find(g => g[0] === '館藏與開放') || [, []])[1];
  keys.forEach(k => { const c = body.querySelector('[data-key="' + k + '"]'); if (c) c.value = META_DEFAULT[k] != null ? META_DEFAULT[k] : ''; });
  toast('「館藏與開放」已改回預設值，按「儲存期刊資訊」才會存檔');
};
(function () {
  const prev = $('issueSelect').onchange;
  $('issueSelect').onchange = async function (e) { await prev.call(this, e); if (infoMode()) infoRender(); };
})();
