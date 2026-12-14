<?php
require_once __DIR__ . '/lib.php';

// 資料清單：依影像資料夾的階層（如「公報/河北省政府公報」）與已有編目資料的資料夾合併，自然排序
// 只開放期刊目次時（config.php 的 APP_MODULES）：不讀影像資料夾，選單只留期刊目次
$full = app_full();
$books = $full ? list_books() : [];
?><!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>郭廷以圖書館數位化資料編目工作臺</title>
<meta name="claude:viewport-fit-sides" content="cover">
<link rel="stylesheet" href="ui.css?v=65">
<link rel="stylesheet" href="theme.css?v=16">
<link rel="stylesheet" href="fulltext.css?v=4">
<link rel="stylesheet" href="dalib.css?v=2">
<script src="theme.js?v=1"></script>
</head>
<body>
<svg width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false"><defs><linearGradient id="aiGrad" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ff5f6d"/><stop offset=".3" stop-color="#ffb347"/><stop offset=".55" stop-color="#47d1a4"/><stop offset=".78" stop-color="#4facfe"/><stop offset="1" stop-color="#a56cff"/></linearGradient></defs></svg>
<div class="app <?= $full ? 'mode-pages' : 'mode-toc toc-only' ?>" id="app">
  <aside class="sidebar" id="sidebar" aria-label="主選單">
    <div class="sb-brand">
      <span class="logo" aria-hidden="true"><svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/><path d="M9 7h7M9 11h5"/></svg></span>
      <div><div class="sb-title">郭廷以圖書館</div><div class="sb-sub">數位化資料編目工作臺</div></div>
    </div>
    <nav class="sb-nav" id="modeSeg" role="group" aria-label="工作模式">
<?php if (!$full): ?>
      <button class="sb-item" type="button" data-m="toc" aria-pressed="true"><svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 6h13M8 12h13M8 18h13"/><path d="M3 6h.01M3 12h.01M3 18h.01"/></svg><span>期刊目次</span></button>
<?php else: ?>
      <div class="sb-group" aria-hidden="true"><svg class="icon" viewBox="0 0 24 24"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg><span>期刊數位化</span></div>
      <button class="sb-item sb-sub" type="button" data-m="info" aria-pressed="false"><svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v6M12 7.5v.01"/></svg><span>期刊資訊</span></button>
      <button class="sb-item sb-sub" type="button" data-m="pages" aria-pressed="true"><svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6h11M9 12h11M9 18h11"/><path d="M3.5 6.5l1.5 1.5 2.5-3M3.5 12.5L5 14l2.5-3M3.5 18.5L5 20l2.5-3"/></svg><span>逐頁核對</span></button>
      <button class="sb-item sb-sub" type="button" data-m="catalog" aria-pressed="false"><svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h6v4H4zM14 11h6v4h-6zM14 17h6v4h-6z"/><path d="M7 9v10h7M7 13h7"/></svg><span>篇目目錄</span></button>
      <button class="sb-item" type="button" data-m="toc" aria-pressed="false"><svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 6h13M8 12h13M8 18h13"/><path d="M3 6h.01M3 12h.01M3 18h.01"/></svg><span>期刊目次</span></button>
      <button class="sb-item" type="button" data-m="fulltext" aria-pressed="false"><svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M7 8h10M7 12h6M7 16h8"/></svg><span>全文分析</span></button>
      <button class="sb-item" type="button" data-m="dalib" aria-pressed="false" title="把 excel 資料夾的編目 Excel 上傳到數位典藏整合平台後台"><svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg><span>數位典藏上傳</span></button>
<?php endif; ?>
    </nav>
    <div class="sb-label">工具</div>
    <nav class="sb-nav" aria-label="工具">
      <button class="sb-item sb-full" id="openMeta" type="button"><svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg><span>載體編目</span></button>
      <button class="sb-item sb-full" id="openPages" type="button"><svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><line x1="4" y1="9" x2="20" y2="9"/><line x1="4" y1="15" x2="20" y2="15"/><line x1="10" y1="3" x2="8" y2="21"/><line x1="16" y1="3" x2="14" y2="21"/></svg><span>編輯頁碼</span></button>
      <button class="sb-item sb-full" id="openExport" type="button"><svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg><span>匯出與還原</span></button>
      <button class="sb-item" id="openAi" type="button" title="輸入您自己的 Gemini API 金鑰"><svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/><line x1="1" y1="14" x2="7" y2="14"/><line x1="9" y1="8" x2="15" y2="8"/><line x1="17" y1="16" x2="23" y2="16"/></svg><span>AI 設定</span></button>
    </nav>
    <div class="sb-spacer"></div>
    <div class="sb-card">
      <label class="sb-full">資料 <select id="issueSelect"></select></label>
      <label class="sb-full">資料類型 <select id="dataType" title="不同資料類型會套用不同的 AI 辨識規則"><option>一般類型</option><option>期刊</option><option>線裝書</option><option>公報</option><option>報紙</option></select></label>
      <div class="sb-tocdir sb-imgdir" id="imgDirBox"><!-- 逐頁核對、篇目目錄、全文分析：「資料」選單只列這個資料夾裡的期 -->
        <label for="imgDirInput">資料來源資料夾</label>
        <input type="text" id="imgDirInput" spellcheck="false" placeholder="預設：img 資料夾" title="放各期影像資料夾的上層資料夾，例如 D:\掃描\期刊；可從檔案總管的「複製為路徑」貼上">
        <div class="sb-tocdir-btns"><button class="btn primary" type="button" id="imgDirBrowse" title="開啟「選擇資料夾」視窗">選擇資料夾…</button></div>
        <div class="sb-tocdir-btns"><button class="btn" type="button" id="imgDirApply" title="套用上面輸入的路徑">套用路徑</button><button class="btn" type="button" id="imgDirReset" title="改回本系統的 img 資料夾">用預設</button></div>
        <div class="sb-note" id="imgDirNote"></div>
      </div>
      <div class="sb-tocdir" id="tocDirBox"><!-- 只在「期刊目次」頁籤顯示 -->
        <label for="tocDirInput">資料來源資料夾</label>
        <input type="text" id="tocDirInput" spellcheck="false" placeholder="預設：toc 資料夾" title="輸入電腦上資料夾的完整路徑，例如 D:\掃描\期刊目次；可從檔案總管的「複製為路徑」貼上">
        <div class="sb-tocdir-btns"><button class="btn primary" type="button" id="tocDirBrowse" title="開啟「選擇資料夾」視窗">選擇資料夾…</button></div>
        <div class="sb-tocdir-btns"><button class="btn" type="button" id="tocDirApply" title="套用上面輸入的路徑">套用路徑</button><button class="btn" type="button" id="tocDirReset" title="改回本系統的 toc 資料夾">用預設</button></div>
        <div class="sb-note" id="tocDirNote"></div>
      </div>
    </div>
  </aside>
  <div class="sb-backdrop" id="sbBackdrop"></div>

  <div class="content">
    <header class="page-head">
      <button class="btn icon-only menu-toggle" id="menuToggle" type="button" aria-label="開啟選單" aria-controls="sidebar"><svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <div class="ph-title">
        <h1 class="t-info">期刊資訊</h1><h1 class="t-pages">逐頁核對</h1><h1 class="t-catalog">篇目目錄</h1><h1 class="t-toc">期刊目次</h1><h1 class="t-fulltext">全文分析</h1><h1 class="t-dalib">數位典藏上傳</h1>
      </div>
      <span class="spacer"></span>
      <div class="head-actions">
        <button class="link-btn" id="pvAdoptAll" type="button" hidden></button>
        <button class="link-btn" id="pvKeyBtn" type="button" title="按一下設定 AI 金鑰"></button>
        <button class="btn" id="pvApply" type="button" title="把逐頁資料合併成篇目目錄（連續同題名的頁會併成一筆）">套用到篇目目錄</button>
        <button class="btn" id="pvStop" type="button" hidden>暫停</button>
        <button class="btn" id="pvToc" type="button" hidden title="用本期的目錄頁，檢查並校正每一篇的欄目標題">用目錄校正欄目</button>
        <button class="btn primary" id="pvBatch" type="button">分析整期</button>
      </div>
      <div class="model-badge" role="status" title="目前使用的辨識模型：<?= htmlspecialchars(OCR_LOCAL_LABEL) ?>">目前模型：<b id="modelName" data-local="<?= htmlspecialchars(OCR_LOCAL_LABEL) ?>"><?= htmlspecialchars(OCR_LOCAL_LABEL) ?></b></div>
      <div class="theme-switch" role="group" aria-label="外觀">
        <button type="button" data-theme-set="light" aria-pressed="false" title="白底版型" aria-label="白底版型"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg><span>白底</span></button>
        <button type="button" data-theme-set="dark" aria-pressed="true" title="黑底版型" aria-label="黑底版型"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg><span>黑底</span></button>
      </div>
    </header>

    <nav class="nav toolbar" aria-label="切換頁面">
      <label class="only-catalog">影像 <select id="pageSelect"></select></label>
      <span class="pno-tag only-catalog" id="pnoTag" aria-live="polite"></span>
      <button class="btn only-catalog" id="prevPage" type="button" aria-label="上一頁">‹ 上一頁</button>
      <button class="btn only-catalog" id="nextPage" type="button" aria-label="下一頁">下一頁 ›</button>
      <span class="spacer"></span>
      <button class="btn only-catalog" id="aiPage" type="button" title="用 AI 辨識這一頁的篇目，預填到表單">分析本頁</button>
      <button class="btn only-catalog" id="aiToc" type="button" title="這一頁是目錄時，用 AI 一次產生整期篇目草稿">分析目錄</button>
    </nav>

    <section class="pv" id="viewPages" aria-label="逐頁核對">
      <div class="stats" id="pvStats">
        <div class="stat"><div class="stat-h">全部頁數</div><div class="stat-v" id="stTotal">0</div><div class="pv-prog" id="pvProg" title="核對進度"></div><span class="pv-count" id="pvCount" hidden></span></div>
        <div class="stat"><div class="stat-h">已確認</div><div class="stat-row"><div class="stat-v" id="stOk">0</div><span class="pill ok" id="stOkPct">0%</span></div></div>
        <div class="stat"><div class="stat-h">待檢查</div><div class="stat-row"><div class="stat-v" id="stRev">0</div><span class="pill warn" id="stBad">缺題名 0</span></div></div>
        <div class="stat"><div class="stat-h">沿用前頁</div><div class="stat-row"><div class="stat-v" id="stInh">0</div><span class="pill" id="stNone">未分析 0</span></div></div>
      </div>
    <div class="pv-main">
      <div class="pv-list">
        <div class="pv-filters" id="pvFilters"></div>
        <div class="pv-thead" aria-hidden="true"><span>影像</span><span>頁碼</span><span>題名・作者・專欄</span><span>狀態</span></div>
        <div class="pv-rows" id="pvRows"></div>
      </div>
      <div class="pv-viewer" id="pvViewer"><img id="pvImg" alt="" draggable="false"><div class="pv-blocks" id="pvBlocks" hidden></div><span class="pv-tag" id="pvTag"></span>
        <div class="pv-zoom"><button type="button" id="pvBlk" title="用 OCR（Chandra）把這一頁切成區塊；點區塊可把文字填入左側欄位。再按一次隱藏。">區塊分割</button><button type="button" id="pvOut" aria-label="縮小">−</button><button type="button" id="pvFit">符合視窗</button><button type="button" id="pvIn" aria-label="放大">＋</button></div>
      </div>
    </div>
  </section>
  <section class="info-view" id="viewInfo" aria-label="期刊資訊">
   <div class="info-main">
    <div class="info-card">
      <p class="info-note" id="infoNote">這一期的書目與開放設定（存在 meta.json，匯出上傳用 Excel 時使用；與「工具 › 載體編目」是同一份資料）。「館藏與開放」已預先填入預設值，可直接修改。</p>
      <div id="infoBody"></div>
      <div class="info-acts"><button class="btn" type="button" id="infoReset" title="把「館藏與開放」各欄改回預設值（還沒存檔）">館藏與開放改回預設</button><button class="btn primary" type="button" id="infoSave">儲存期刊資訊</button></div>
    </div>
    <div class="info-viewer" aria-label="影像">
      <div class="info-vbar">
        <button class="btn" type="button" id="infoPrev" aria-label="上一頁">‹</button>
        <select id="infoPage" aria-label="選擇影像"></select>
        <button class="btn" type="button" id="infoNext" aria-label="下一頁">›</button>
        <span class="spacer"></span>
        <button class="btn" type="button" id="infoOut" aria-label="縮小">−</button><button class="btn" type="button" id="infoFit">符合寬度</button><button class="btn" type="button" id="infoIn" aria-label="放大">＋</button>
      </div>
      <div class="info-stage" id="infoStage"><img id="infoImg" alt="" draggable="false"></div>
      <p class="info-vnote">按「刊名」旁的 AI 按鈕：辨識<b>這裡顯示的影像</b>，自動填入刊名、刊期、出版者、出版地、卷號、出版日期（填入後仍要按「儲存期刊資訊」才會存檔）。</p>
    </div>
   </div>
  </section>
  <section class="toc-view" id="viewToc" aria-label="期刊目次">
    <div class="toc-bar">
      <span class="toc-info" id="tocInfo" aria-live="polite"></span>
      <span class="spacer"></span>
      <button class="btn" type="button" id="tocRefresh">重新整理</button>
      <button class="btn" type="button" id="tocOpen">另開視窗</button>
      <button class="btn" type="button" id="tocAi" title="用 AI 讀取封面／目錄頁，自動填入 ISSN、卷、期、號、年、月">AI 辨識</button>
      <button class="btn" type="button" id="tocBatch" title="勾選要辨識的檔案（一次最多 20 筆）；結果存成草稿，清單以 🤖 標示">批次辨識…</button>
      <button class="btn" type="button" id="tocDry"title="登入後台、找期刊、檢查重複，但不儲存">試送（不儲存）</button>
      <label class="toc-allowdup" title="預設關閉：後台已有同一期（同期刊、同年、同卷、同期）時不會新增。勾選後會略過這項檢查，後台會多出一筆重複的資料（只能到後台刪除）"><input type="checkbox" id="tocAllowDup"> 允許重複</label>
      <label class="toc-allowdup" title="預設勾選：上傳預覽上裁好的樣子（自動裁邊、手動裁切、裁掉的鄰頁殘影）；PDF 會每頁裁好後重新組成 PDF。取消勾選則上傳資料夾裡的原檔"><input type="checkbox" id="tocCropped" checked> 上傳裁切後的檔案</label>
      <button class="btn primary" type="button" id="tocUpload">上傳目次</button>
    </div>
    <p class="notice" id="tocStatus" aria-live="polite"></p>
    <div class="toc-main">
      <form class="card toc-form" id="tocForm" autocomplete="off">
        <div class="card-head"><h2>編輯目次</h2></div>
        <div class="toc-fields">
          <label for="tmName" class="req">刊名：</label><input type="text" id="tmName" placeholder="必填欄位">
          <label for="tmIssn">ISSN：</label><div class="toc-issn"><div class="toc-issn-row"><input type="text" id="tmIssn" placeholder="非必填欄位"><button class="btn" type="button" id="tmIssnFind" title="用刊名到後台查 ISSN；刊名空白時用 ISSN 帶出刊名">查詢</button></div><div class="toc-cands" id="tmIssnCands" hidden></div></div>
          <label for="tmStatus">狀態：</label>
          <select id="tmStatus"><option value="">- 請選擇 -</option><?php foreach (TOC_STATUS_OPTIONS as $val => $lab) echo '<option value="' . htmlspecialchars((string)$val) . '">' . htmlspecialchars((string)$lab) . '</option>'; ?></select>
          <label for="tmVol">卷：</label><input type="text" id="tmVol">
          <label for="tmIssue" class="req">期：</label><input type="text" id="tmIssue" placeholder="必填欄位">
          <label for="tmNo">號：</label><input type="text" id="tmNo">
          <label for="tmYear" class="req">年：</label><input type="text" id="tmYear" placeholder="必填欄位（四位數）">
          <label for="tmMonth" class="req">月：</label><input type="text" id="tmMonth" maxlength="30" placeholder="必填欄位（1～12、4-6、春、Spring）">
          <span class="lab">附件：</span>
          <div class="toc-attach"><span id="tmAttach"></span></div>
          <span class="lab">新到狀態：</span>
          <div class="toc-radio"><label class="check"><input type="checkbox" id="tmNewYes"> yes</label><label class="check"><input type="checkbox" id="tmNewNo"> no</label></div>
          <span class="lab">建立者：</span><span class="toc-val" id="tmCreator"></span>
          <span class="lab">建立時間：</span><span class="toc-val" id="tmCreated"></span>
          <span class="lab">更新者：</span><span class="toc-val" id="tmUpdater"></span>
          <span class="lab">更新時間：</span><span class="toc-val" id="tmUpdated"></span>
        </div>
        <div class="actions"><button class="btn primary" type="submit" id="tmSave">儲存</button></div>
      </form>
      <div class="toc-table" id="tocTable"></div>
    </div>
  </section>
  <section class="ft-view" id="viewFull" aria-label="全文分析">
    <div class="ft-bar">
      <label>影像 <select id="ftPage"></select></label>
      <button class="btn" type="button" id="ftPrev">‹ 上一頁</button>
      <button class="btn" type="button" id="ftNext">下一頁 ›</button>
      <select id="ftTiles" title="整頁辨識：整張影像一次辨識（較快）。上下分段：影像切成上下兩段各辨識一次再合併，用在上下兩層排版、整頁辨識時框的位置跑掉的頁面。"><option value="1">整頁辨識</option><option value="2">上下分段</option></select>
      <button class="btn primary" type="button" id="ftRun" title="用 OCR 分析這一頁：抓出全文，並把分割出的各區塊框選起來">全文分析</button>
      <button class="btn" type="button" id="ftRerun" title="重新辨識這一頁，並覆蓋已存的結果">重新分析</button>
      <button class="btn" type="button" id="ftAll" title="依序分析這一期還沒分析的頁（可隨時停止，已完成的不會重跑）">分析整期</button>
      <button class="btn" type="button" id="ftStop" hidden>停止</button>
      <span class="spacer"></span>
      <span class="ft-info" id="ftInfo" aria-live="polite"></span>
    </div>
    <div class="ft-main">
      <div class="ft-stage" id="ftStage">
        <div class="ft-scroll" id="ftScroll"><div class="ft-canvas" id="ftCanvas"><img id="ftImg" alt="" draggable="false"><div class="ft-boxes" id="ftBoxes"></div></div></div>
        <div class="ft-legend" id="ftLegend"></div>
        <div class="ft-zoom"><button type="button" id="ftOut" aria-label="縮小">−</button><button type="button" id="ftFit">符合寬度</button><button type="button" id="ftIn" aria-label="放大">＋</button></div>
      </div>
      <div class="ft-side">
        <div class="ft-tabs" id="ftTabs"><button type="button" data-t="blocks" aria-pressed="true">區塊</button><button type="button" data-t="text" aria-pressed="false">全文</button></div>
        <div class="ft-tools">
          <label><input type="checkbox" id="ftSkipHead" checked> 全文不含頁眉頁腳</label>
          <button class="btn" type="button" id="ftCopy">複製本頁</button>
          <button class="btn" type="button" id="ftExport">匯出本頁</button>
          <button class="btn" type="button" id="ftExportAll">匯出整期</button>
        </div>
        <div class="ft-blocks" id="ftBlocks"></div>
        <textarea class="ft-text" id="ftText" readonly hidden aria-label="這一頁的全文"></textarea>
      </div>
    </div>
  </section>
  <section class="dl-view" id="viewDalib" aria-label="數位典藏上傳">
    <div class="dl-bar">
      <span class="toc-info" id="dlInfo" aria-live="polite"></span>
      <span class="spacer"></span>
      <label class="dl-opt">資料類型 <select id="dlType"><option value="journal">期刊</option><option value="paper">報紙</option><option value="gazztte">公報</option><option value="clip">剪報</option><option value="book">圖書</option><option value="archives">檔案</option></select></label>
      <button class="btn" type="button" id="dlRefresh">重新整理</button>
      <button class="btn" type="button" id="dlCheck" title="後台的「僅檢查」：檢查 Excel 內容，不寫入資料">檢查（不寫入）</button>
      <label class="dl-opt" title="預設是「僅新增資源，不覆蓋已存在資源」。勾選後改成「上傳並覆蓋已存在資源」：系統編號已存在的資料會被這份 Excel 的內容覆蓋"><input type="checkbox" id="dlOverwrite"> 覆蓋已存在資源</label>
      <label class="dl-opt" title="預設關閉：同一個檔名在後台「上傳歷史紀錄」裡已上傳成功過時不會再送。勾選後略過這項檢查"><input type="checkbox" id="dlForce"> 允許重複上傳</label>
      <button class="btn primary" type="button" id="dlUpload">上傳</button>
    </div>
    <p class="notice" id="dlStatus" aria-live="polite"></p>
    <div class="dl-main">
      <div class="dl-table" id="dlTable"></div>
      <div class="card dl-log">
        <div class="card-head"><h2>執行紀錄</h2><a class="link-btn" id="dlHistory" target="_blank" rel="noopener" hidden>開啟後台結果頁</a></div>
        <pre id="dlLog">選擇清單裡的 Excel，先按「檢查（不寫入）」，沒問題再按「上傳」。</pre>
      </div>
    </div>
  </section>
  <main class="work">
    <section class="viewer-wrap" aria-label="掃描影像">
      <div class="viewer" id="viewer"><img id="pageImg" alt="" draggable="false"></div>
      <div class="viewer-bar">
        <button class="btn" id="zoomOut" type="button" aria-label="縮小">−</button>
        <button class="btn" id="zoomIn" type="button" aria-label="放大">＋</button>
        <button class="btn" id="zoomFit" type="button">符合視窗</button>
        <button class="btn" id="rotate" type="button">旋轉 90°</button>
        <span class="spacer"></span>
        <span class="readout" id="readout" aria-live="polite"></span>
      </div>
    </section>

    <div class="divider" id="divider" role="separator" aria-orientation="vertical" aria-label="調整左右寬度" tabindex="0"></div>

    <div class="side">
      <form class="card" id="entryForm" autocomplete="off">
        <div class="card-head">
          <h2>篇目</h2>
          <span class="editing-tag" id="editingTag" hidden>修改中</span>
          <span class="form-sum" id="formSum"></span>
          <label class="check level-check"><input type="checkbox" id="levelOn"> <span>啟用層級設定</span></label>
          <button class="btn ghost sm" id="formToggle" type="button" aria-expanded="true" aria-controls="entryForm" title="收合或展開表單，讓篇目目錄有更大的空間"><svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><polyline points="6 15 12 9 18 15"/></svg><span>收合</span></button>
        </div>
        <div class="fields">
          <div class="field"><label for="fTitle" class="req">主要題名</label><textarea id="fTitle" rows="2"></textarea><div class="cands" id="titleCands" hidden></div></div>
          <div class="field"><label for="fColumn">專欄名稱</label><input type="text" id="fColumn"></div>
          <div class="field"><label for="fAuthor">作者</label><input type="text" id="fAuthor"></div>
          <div class="field"><label for="fRole">作者角色頭銜</label><input type="text" id="fRole" placeholder="如：譯"></div>
          <div class="field"><label>其他</label><label class="check ad-check"><input type="checkbox" id="fAd"> 廣告</label></div>
          <div class="field field-range"><span class="lab req">影像範圍</span>
            <div class="range-grid" id="rangeBox">
              <span class="rg-l">起</span><input type="text" id="fPage1" aria-label="起始影像"><span class="rg-l">迄</span><input type="text" id="fPage2" aria-label="結束影像">
            </div>
            <div class="picked" id="pickedBox" hidden></div>
            <div hidden>
              <button class="link-btn" type="button" id="useStart">用目前影像</button><button class="link-btn" type="button" id="useEnd">用目前影像</button>
              <button class="link-btn" type="button" id="pageSetting">自訂範圍</button><button class="link-btn" type="button" id="pageReset">預設範圍</button>
            </div>
          </div>
        </div>
        <div class="error" id="formError" role="alert" hidden></div>
        <div class="inline" id="candBox" hidden></div>
        <div class="actions">
          <button class="btn primary" type="submit" id="saveBtn">存檔</button>
          <button class="btn" type="button" id="resetBtn">清空</button>
        </div>
      </form>

      <section class="card tree-card" aria-label="篇目目錄">
        <div class="card-head"><h2>篇目目錄</h2><span class="readout" id="treeCount"></span></div>
        <div class="tree-tools">
          <button class="btn" type="button" id="outdent">升一層</button>
          <button class="btn" type="button" id="indent">降一層</button>
          <span class="spacer"></span>
          <button class="btn" type="button" id="expandAll">全部展開</button>
          <button class="btn" type="button" id="collapseAll">全部收合</button>
        </div>
        <div class="tree-scroll" id="treeScroll"></div>
      </section>
    </div>
  </main>
  </div>
</div>

<dialog id="metaDlg" aria-labelledby="metaTitle">
  <div class="dlg-head"><h2 id="metaTitle">載體編目</h2><button class="btn ghost" type="button" data-close>關閉</button></div>
  <div class="dlg-body" id="metaBody"></div>
  <div class="dlg-foot"><button class="btn primary" type="button" id="metaSave">存檔</button></div>
</dialog>

<dialog id="pickDlg" aria-labelledby="pickTitle">
  <div class="dlg-head"><h2 id="pickTitle">自訂範圍：依勾選順序</h2><button class="btn ghost" type="button" data-close>關閉</button></div>
  <div class="dlg-body" id="pickBody"></div>
  <div class="error" id="pickError" role="alert" hidden style="margin:0 14px 8px"></div>
  <div class="dlg-foot"><button class="btn primary" type="button" id="pickSave">存檔</button></div>
</dialog>

<dialog id="pagesDlg" aria-labelledby="pagesTitle">
  <div class="dlg-head"><h2 id="pagesTitle">編輯頁碼</h2><button class="btn ghost" type="button" data-close>關閉</button></div>
  <div class="dlg-body" id="pagesBody"></div>
  <div class="error" id="pagesError" role="alert" hidden style="margin:0 14px 8px"></div>
  <div class="dlg-foot"><button class="btn primary" type="button" id="pagesSave">存檔</button></div>
</dialog>

<dialog id="xlsDlg" aria-labelledby="xlsTitle" style="width:min(760px, calc(100vw - 32px))">
  <div class="dlg-head"><h2 id="xlsTitle">匯出上傳用 Excel</h2><button class="btn ghost" type="button" data-close>關閉</button></div>
  <div class="dlg-body">
    <p class="notice">依篇目目錄每一筆產生一列，題名、作者、專欄、頁數（印刷頁碼）、影像檔名來自篇目；刊名、出版者、開放權限等來自「載體編目」。系統編號留空，由後台自動編號。</p>
    <p class="notice">每一期的卷號、出版日期請在下表確認（出版日期寫成 1960-02-29；只知道年月可寫 1960-02）。下次匯出會記得。</p>
    <div class="dl-table xls-issues" id="xlsIssues"></div>
    <p class="notice" id="xlsFile"></p>
    <div class="error" id="xlsMsg" role="alert" hidden></div>
  </div>
  <div class="dlg-foot">
    <button class="btn primary" type="button" id="xlsMake">匯出到 excel 資料夾</button>
    <button class="btn" type="button" id="xlsGo" hidden>前往「數位典藏上傳」</button>
    <span class="spacer"></span>
  </div>
</dialog>

<dialog id="exportDlg" aria-labelledby="exportTitle">
  <div class="dlg-head"><h2 id="exportTitle">匯出與還原</h2><button class="btn ghost" type="button" data-close>關閉</button></div>
  <div class="dlg-body">
    <section class="restore-box" aria-labelledby="restoreTitle">
      <h3 id="restoreTitle">還原本期到最初狀態</h3>
      <p class="notice">回到第一次用 AI 分析之前的樣子：逐頁核對資料變回「未分析」，AI 填的頁碼、篇目目錄也一併回到當時。載體編目（資料類型等）不受影響。</p>
      <p class="notice" id="restoreInfo" aria-live="polite"></p>
      <button class="btn danger" type="button" id="restoreInitial">還原本期到最初狀態</button>
    </section>
    <textarea id="exportText" readonly aria-label="匯出的 JSON 資料"></textarea>
  </div>
  <div class="dlg-foot">
    <button class="btn primary" type="button" id="copyJson">複製 JSON</button>
    <button class="btn" type="button" id="openXls" title="把這一期的篇目目錄與載體編目，匯出成數位典藏整合平台後台「上傳」用的 Excel（存進 excel 資料夾）">匯出上傳用 Excel</button>
    <span class="spacer"></span>
  </div>
</dialog>

<dialog id="tocDlg" aria-labelledby="tocTitle" style="width:min(980px, calc(100vw - 32px))">
  <div class="dlg-head"><h2 id="tocTitle">目錄分析草稿（AI 辨識，請核對後再加入）</h2><button class="btn ghost" type="button" data-close>關閉</button></div>
  <div class="dlg-body">
    <div class="inline" style="margin-bottom:8px"><label>印刷頁碼 1 對應影像 <select id="tocBase"></select></label><span class="notice">已有頁碼對照的影像會直接依頁碼比對；沒有時才用這個換算。</span></div>
    <div id="tocRows"></div>
  </div>
  <div class="error" id="tocError" role="alert" hidden style="margin:0 14px 8px"></div>
  <div class="dlg-foot"><button class="btn primary" type="button" id="tocAdd">加入篇目樹</button><span class="notice" id="tocCount"></span></div>
</dialog>
<dialog id="aiDlg" aria-labelledby="aiTitle" style="width:min(560px, calc(100vw - 32px))">
  <div class="dlg-head"><h2 id="aiTitle">AI 設定</h2><button class="btn ghost" type="button" data-close>關閉</button></div>
  <div class="dlg-body">
    <p style="margin-top:0">整頁辨識（分析整期、重新分析、分析本頁／目錄）使用 Google Gemini；欄位旁的彩色 AI 按鈕（框選圖片文字）只用本機 OCR，不使用金鑰。每位使用者可以輸入自己的 API 金鑰，額度各自計算；沒有輸入時，會使用伺服器設定的預設金鑰（如果有的話）。</p>
    <div class="field" style="display:flex;flex-direction:column;align-items:stretch;gap:6px">
      <label for="aiKey">Gemini API 金鑰</label>
      <div class="inline"><input type="password" id="aiKey" autocomplete="off" spellcheck="false" placeholder="貼上您的金鑰" style="flex:1 1 auto"><button class="btn" type="button" id="aiShow">顯示</button></div>
    </div>
    <p id="aiState" class="notice" style="margin:8px 0"></p>
    <div class="error" id="aiError" role="alert" hidden></div>
    <p class="notice">金鑰只儲存在這個瀏覽器，辨識時才隨請求送到本系統的伺服器、再轉給 Google，不會寫入伺服器檔案。請勿在公用電腦儲存。若不是在本機使用，建議以 https 連線。<br><a href="https://aistudio.google.com/app/apikey" target="_blank" rel="noopener">到 Google AI Studio 申請金鑰</a></p>
  </div>
  <div class="dlg-foot">
    <button class="btn primary" type="button" id="aiSaveTest">測試並儲存</button>
    <button class="btn" type="button" id="aiSave">只儲存</button>
    <span class="spacer"></span>
    <button class="btn danger" type="button" id="aiClear">清除我的金鑰</button>
  </div>
</dialog>
<dialog id="engineDlg" aria-labelledby="engTitle" style="width:min(520px, calc(100vw - 32px))">
  <div class="dlg-head"><h2 id="engTitle">選擇分析方式</h2></div>
  <div class="dlg-body choices">
    <button class="choice" type="button" id="engApi"><strong>API 分析（Gemini）</strong><span>較準確，能判斷題名、作者、專欄；會耗用 API 額度，需要金鑰。逐頁核對：先做區塊分割（Chandra），Gemini 只負責判斷哪個區塊是題名、作者、專欄、頁碼。</span></button>
    <button class="choice primary" type="button" id="engLocal"><strong>本機 OCR 分析（free）</strong><span>不耗 API 額度。逐頁核對：先做區塊分割（Chandra），標為「標題」的區塊當題名、頁眉頁腳裡的數字當頁碼，較粗略；結果都會標為「待檢查」，請逐頁核對。</span></button>
    <button class="choice" type="button" id="engLocalCrop" hidden><strong>本機 OCR 分析+裁切（free）</strong><span>免費、不連網。辨識時另外裁掉左右邊緣被裝訂黑影隔開的鄰頁殘影，裁掉的部分不拿來分析；預覽會用半透明標出裁掉的範圍，可用「✂ 裁切」調整。</span></button>
  </div>
  <div class="dlg-foot"><span class="spacer"></span><button class="btn" type="button" id="engCancel">取消</button></div>
</dialog>
<dialog id="imgPreview" class="img-preview" aria-label="影像預覽">
  <div class="img-bar"><span class="img-cap" id="imgPreviewCap"></span><span class="spacer"></span><span class="notice" id="imgPreviewHint">點圖片可放大／縮小・Esc 關閉</span><button class="btn ghost" type="button" data-close>關閉</button></div>
  <div class="img-stage" id="imgStage"><img id="imgPreviewImg" alt=""></div>
</dialog>
<div class="toast" id="toast" role="status" hidden></div>
<div class="notice-pop" id="noticePop" role="alert" hidden><button class="notice-x" type="button" aria-label="關閉提示" title="關閉">×</button><div class="notice-body"></div></div>
<script>window.BOOKS = <?= json_encode(array_values($books), JSON_UNESCAPED_UNICODE) ?>; window.SERVER_KEY = <?= GEMINI_API_KEY !== '' ? 'true' : 'false' ?>; window.SECTION_BOOKS = <?= json_encode(SECTION_TITLE_BOOKS, JSON_UNESCAPED_UNICODE) ?>; window.SECTION_SUBNUM = <?= json_encode(SECTION_SUBNUM_BOOKS, JSON_UNESCAPED_UNICODE) ?>; window.APP_TOC_ONLY = <?= $full ? 'false' : 'true' ?>;</script>
<script src="app.js?v=33"></script>
<script src="pages.js?v=66"></script>
<script src="tocqs.js?v=8"></script>
<script src="toc.js?v=38"></script>
<script src="fulltext.js?v=4"></script>
<script src="dalib.js?v=2"></script>
<script src="info.js?v=3"></script>
<?php if (!$full): ?><script>setMode('toc');</script><?php endif; ?>
</body></html>