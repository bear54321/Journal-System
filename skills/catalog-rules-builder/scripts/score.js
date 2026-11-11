// 比對 AI 辨識結果與標準答案，輸出各欄位正確率。
// 用法：node score.js <gold.json> <pred.json>
//   gold.json / pred.json 格式相同：{ "<影像編號>": { "title": "", "column": "", "author": "", "page": "" }, ... }
//   標準答案只應該包含人工確認過的頁。pred 缺少的頁算全錯，gold 沒有的頁不計分。
// 比對前會去掉空白與全形空白，因為直排辨識常多出空格，不影響內容正確與否。
const fs = require('fs');

const [goldPath, predPath] = process.argv.slice(2);
if (!goldPath || !predPath) {
  console.error('用法：node score.js <gold.json> <pred.json>');
  process.exit(1);
}
const gold = JSON.parse(fs.readFileSync(goldPath, 'utf8'));
const pred = JSON.parse(fs.readFileSync(predPath, 'utf8'));

const norm = (s) => String(s ?? '').replace(/[\s　]+/g, '');
const fields = ['title', 'column', 'author', 'page'];
const stat = Object.fromEntries(fields.map((f) => [f, { total: 0, ok: 0, wrong: [] }]));

for (const [id, g] of Object.entries(gold)) {
  const p = pred[id] || {};
  for (const f of fields) {
    if (!(f in g)) continue;
    stat[f].total++;
    if (norm(g[f]) === norm(p[f])) stat[f].ok++;
    else stat[f].wrong.push({ id, gold: g[f], pred: p[f] ?? '' });
  }
}

for (const f of fields) {
  const s = stat[f];
  if (!s.total) continue;
  console.log(`${f}: ${s.ok}/${s.total} (${((s.ok / s.total) * 100).toFixed(1)}%)`);
  for (const w of s.wrong) console.log(`   ✗ ${w.id.slice(-6)}  標準=「${w.gold}」  AI=「${w.pred}」`);
}
