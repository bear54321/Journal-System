/* ---------- 數位典藏上傳：excel/ 資料夾的編目 Excel → 數位典藏整合平台後台（dalibUpload.php 執行 dalib_upload.py） ---------- */
const DL = { files: [], cur: '', busy: false, problem: '' };
const DL_MODE_LABEL = { check: '僅檢查', insert: '僅新增', update: '上傳並覆蓋' };

function dlLastText(s) {
  if (!s) return '尚未送出過';
  const what = DL_MODE_LABEL[s.mode] || s.mode;
  const bad = s.error_rows ? `，${s.rows || ''}${s.rows ? ' 列中' : ''}有 ${s.error_rows} 列錯誤：` + (s.errors || []).map(e => `${e.reason}（${e.count} 列）`).join('；') : '';
  return `${s.time}　${what}：${s.ok ? '沒有問題' : '有問題'}${s.status ? '（' + s.status + '）' : ''}${bad}${s.error ? '：' + s.error : ''}`;
}
function dlRow(f) {
  const tr = document.createElement('tr');
  tr.className = f.name === DL.cur ? 'sel' : '';
  tr.tabIndex = 0;
  const s = f.last, pill = document.createElement('span');
  pill.className = 'pill' + (s ? (s.ok ? ' ok' : ' warn') : '');
  pill.textContent = s ? (DL_MODE_LABEL[s.mode] || s.mode) + (s.ok ? ' 沒有問題' : s.error_rows ? ` ${s.error_rows} 列錯誤` : ' 失敗') : '未送出';
  const cells = [f.name, f.mtime, Math.round(f.size / 1024) + ' KB'];
  cells.forEach((t, i) => { const td = document.createElement('td'); td.textContent = t; if (i) td.className = 'num'; tr.append(td); });
  const td = document.createElement('td'); td.append(pill); tr.append(td);
  tr.onclick = () => dlSelect(f.name);
  tr.onkeydown = e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); dlSelect(f.name); } };
  return tr;
}
function dlDraw() {
  const box = $('dlTable');
  if (!DL.files.length) {
    box.innerHTML = '<div class="toc-empty">excel 資料夾裡沒有 .xlsx 檔。<br>把要上傳的編目 Excel 放進本系統的 excel 資料夾，再按「重新整理」。</div>';
  } else {
    const table = document.createElement('table');
    table.innerHTML = '<thead><tr><th>檔名</th><th>修改時間</th><th>大小</th><th>最近一次</th></tr></thead>';
    const tb = document.createElement('tbody'); DL.files.forEach(f => tb.append(dlRow(f))); table.append(tb);
    box.replaceChildren(table);
  }
  const f = DL.files.find(x => x.name === DL.cur);
  $('dlInfo').textContent = f ? f.name : (DL.files.length ? '請在下方選擇要上傳的 Excel' : '');
  $('dlStatus').textContent = DL.problem || (f ? dlLastText(f.last) : '');
  $('dlStatus').classList.toggle('dl-problem', !!DL.problem);
  const link = $('dlHistory'); const url = f && f.last && f.last.history_url;
  link.hidden = !url; if (url) link.href = url;
  ['dlCheck', 'dlUpload'].forEach(id => { $(id).disabled = DL.busy || !f || !!DL.problem; });
}
function dlSelect(name) { DL.cur = name; dlDraw(); }

async function dlRender() {
  try {
    const r = parse(await api('dalibUpload.php', { action: 'list' }), {});
    DL.files = r.files || []; DL.problem = r.problem || '';
    if (!DL.files.some(f => f.name === DL.cur)) DL.cur = DL.files.length === 1 ? DL.files[0].name : '';
  } catch (e) { DL.files = []; DL.problem = '讀不到 excel 資料夾：' + e.message; }
  dlDraw();
}

async function dlRun(mode) {
  const f = DL.cur; if (!f || DL.busy) return;
  const btn = mode === 'check' ? $('dlCheck') : $('dlUpload'), label = btn.textContent, t0 = Date.now();
  DL.busy = true; dlDraw();
  btn.classList.add('loading');
  const tick = () => { btn.textContent = '處理中… ' + Math.round((Date.now() - t0) / 1000) + ' 秒'; };
  tick(); const timer = setInterval(tick, 1000);
  $('dlLog').textContent = '已送出，等待後台處理（一個檔案可能要幾分鐘；這段時間工作臺其他畫面會暫停回應）…';
  try {
    const data = { action: 'run', f, mode, type: $('dlType').value };
    if ($('dlForce').checked) data.force = '1';
    const r = parse(await api('dalibUpload.php', data), {});
    $('dlLog').textContent = r.log || '';
    const s = r.result || {};
    toast(s.ok ? DL_MODE_LABEL[mode] + '完成' + (s.status ? '：' + s.status : '') : s.error_rows ? `有 ${s.error_rows} 列錯誤，請看執行紀錄` : '失敗：' + (s.error || s.status || '請看執行紀錄'));
  } catch (e) { $('dlLog').textContent = e.message; toast(e.message); }
  finally {
    clearInterval(timer); btn.classList.remove('loading'); btn.textContent = label;
    DL.busy = false; await dlRender();
  }
}
$('dlRefresh').onclick = dlRender;
$('dlCheck').onclick = () => dlRun('check');
$('dlUpload').onclick = () => {
  if (!DL.cur) return;
  const update = $('dlOverwrite').checked, force = $('dlForce').checked, type = $('dlType').selectedOptions[0].textContent;
  if (!confirm('確定要把「' + DL.cur + '」上傳到數位典藏整合平台（' + type + '）嗎？\n\n'
    + (update ? '【已勾選「覆蓋已存在資源」】系統編號已存在的資料會被這份 Excel 的內容覆蓋。\n\n' : '方式：僅新增資源，不覆蓋已存在資源。\n\n')
    + (force ? '【已勾選「允許重複上傳」】這個檔名之前上傳成功過也照樣送出。\n\n' : '')
    + '這會寫入正式系統。建議先按「檢查（不寫入）」確認。')) return;
  dlRun(update ? 'update' : 'insert');
};

/* ---------- 匯出上傳用 Excel（exportExcel.php）：目前這一期 → excel/<期刊名>.xlsx，再到上面的「數位典藏上傳」檢查、上傳 ---------- */
const XLS = { issues: [], file: '' };
// 先把畫面上還沒存的篇目、頁碼送出並等它存完，匯出的才是畫面上看到的
async function xlsFlush(is) {
  flushSave();
  if (typeof pnoFlush === 'function') await pnoFlush();
  const body = JSON.stringify(flatten(is.entries, 'start', {}));
  for (let i = 0; i < 40 && is.saved !== body; i++) await new Promise(r => setTimeout(r, 100));
}
function xlsDraw() {
  const t = document.createElement('table');
  t.innerHTML = '<thead><tr><th>期別</th><th>篇數</th><th>卷號</th><th>西元出版日期(完整)</th></tr></thead>';
  const tb = document.createElement('tbody');
  XLS.issues.forEach(x => {
    const tr = document.createElement('tr');
    const td = t => { const c = document.createElement('td'); c.textContent = t; return c; };
    const inp = (k, ph) => { const c = document.createElement('td'), i = document.createElement('input'); i.type = 'text'; i.value = x[k]; i.placeholder = ph; i.oninput = () => { x[k] = i.value; }; c.append(i); return c; };
    tr.append(td(x.label), td(x.count), inp('vol', '例如 18:1'), inp('date', '例如 1960-02-29'));
    tb.append(tr);
  });
  t.append(tb); $('xlsIssues').replaceChildren(t);
}
$('openXls').onclick = async () => {
  const is = issue(); if (!is.id) return toast('請先選擇一期資料');
  $('xlsMsg').hidden = true; $('xlsGo').hidden = true; $('xlsMake').disabled = true;
  $('xlsIssues').textContent = '讀取中…'; $('xlsFile').textContent = '';
  if (!$('xlsDlg').open) $('xlsDlg').showModal();
  try {
    await xlsFlush(is);
    const r = parse(await api('exportExcel.php', { action: 'info', book: is.id }), {});
    XLS.issues = r.issues || []; XLS.file = r.file || '';
    xlsDraw();
    $('xlsFile').textContent = '存成：excel\\' + XLS.file + (r.exists ? '（已有同名檔案，匯出會取代它）' : '');
    $('xlsMake').disabled = false;
  } catch (e) { $('xlsIssues').textContent = ''; $('xlsMsg').textContent = e.message; $('xlsMsg').hidden = false; }
};
$('xlsMake').onclick = async () => {
  const is = issue(), btn = $('xlsMake'); if (!is.id) return;
  btn.disabled = true; btn.textContent = '匯出中…'; $('xlsMsg').hidden = true;
  try {
    await xlsFlush(is);
    const issues = {}; XLS.issues.forEach(x => { issues[x.key] = { vol: x.vol, date: x.date }; });
    const r = parse(await api('exportExcel.php', { action: 'make', book: is.id, issues: JSON.stringify(issues) }), {});
    $('xlsFile').textContent = `已存成 excel\\${r.file}（${r.rows} 筆篇目）` + (r.warnings && r.warnings.length ? '。請注意：' + r.warnings.join('；') : '');
    $('xlsGo').hidden = false; DL.cur = r.file;
    toast('已匯出 ' + r.rows + ' 筆');
  } catch (e) { $('xlsMsg').textContent = e.message; $('xlsMsg').hidden = false; }
  finally { btn.disabled = false; btn.textContent = '匯出到 excel 資料夾'; }
};
$('xlsGo').onclick = () => { $('xlsDlg').close(); $('exportDlg').close(); setMode('dalib'); };
