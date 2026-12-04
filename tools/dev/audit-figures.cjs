// THE BIG PLAN 5.3 sweep: every number tile (.kpi) on every menu screen – its label, whether it opens its records, whether its "?" has its own "why".
// node tools/dev/audit-figures.cjs <dir-with-pw> [out.json] ; demo data only, opens screens and reads, never presses Save.
const { chromium } = require('playwright'); const fs = require('fs'); const S = process.argv[2], OUT = process.argv[3] || S + '/figures.json';
const EXTRA = ['#/today', '#/home', '#/forecasts', '#/forecasts?tab=demand', '#/control', '#/alarms', '#/auto-steps', '#/paths', '#/forecast', '#/icc', '#/decisions', '#/inventory', '#/partners-each', '#/close', '#/bank', '#/settlements', '#/captures', '#/undo', '#/devices'];
(async () => { const b = await chromium.launch(); const p = await (await b.newContext({ viewport: { width: 1380, height: 900 } })).newPage();
  await p.goto('http://127.0.0.1:8123/'); await p.fill('#login', 'uicheck@demo.test'); await p.fill('#password', fs.readFileSync(S + '/pw', 'utf8').trim()); await p.keyboard.press('Enter'); await p.waitForTimeout(4000);
  const boot = await p.evaluate(() => fetch('/api/boot', { headers: { Accept: 'application/json' } }).then(r => r.json()));
  const routes = [...new Set([...EXTRA, ...(boot.menu || []).flatMap(s => (s.items || []).map(i => i.route)).filter(r => r && r.startsWith('#/'))])];
  const out = [];
  for (const r of routes) {
    await p.goto('http://127.0.0.1:8123/' + r); await p.waitForTimeout(2300);
    const k = await p.evaluate(() => [...document.querySelectorAll('#main .kpi')].map(k => { const l = k.querySelector('.lbl'); const lbl = l ? [...l.childNodes].filter(n => !(n.classList && n.classList.contains('kq'))).map(n => n.textContent).join('').trim() : '';
      const viaWhy = k.title === 'Open the records behind this number';
      return { label: lbl, own: !!((k.dataset.go && !viaWhy) || k.closest('a') || k.dataset.tile || (k.style.cursor === 'pointer' && !viaWhy && !k.dataset.below)), opens: !!(k.dataset.go || k.closest('a') || k.dataset.tile || k.dataset.below || k.style.cursor === 'pointer'), why: k.dataset.why || '' }; }).filter(x => x.label));
    for (const x of k) out.push({ route: r.split('?')[0] + (r.includes('tab=') ? '?' + r.split('?')[1] : ''), ...x });
  }
  fs.writeFileSync(OUT, JSON.stringify(out, null, 1));
  const no = out.filter(x => !x.opens), nw = out.filter(x => !x.why); console.log('screens', routes.length, '· tiles', out.length, '· not opening', no.length, '· without why', nw.length, '· distinct labels', new Set(out.map(x => x.label.toLowerCase())).size);
  await b.close(); })();
