// Phase 15.11 ease sweep (owner 10-12: "easy to use, easy to see, easy to observe – things go toward Done, never stuck").
// Opens every menu screen as the demo Owner and scores the marks a machine can see. Demo data only; opens and reads, never presses Save.
//   node tools/dev/audit-ease.cjs <dir-with-pw> [out.json]      (server: php artisan serve --port=8123; LOGIN=owner@demo.test by default)
// Marks per screen: opens (no "not found", no page error) · rows say what they are (card / face) · rows say "Next:" · filters on top ·
// an empty list offers its first step · nothing that floats covers the page · a row opens beside the list (papers) or its record.
const { chromium } = require('playwright'); const fs = require('fs'); const S = process.argv[2], OUT = process.argv[3] || S + '/ease.json';
const BASE = process.env.BASE || 'http://127.0.0.1:8123', LOGIN = process.env.LOGIN || 'owner@demo.test';
(async () => { const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 1440, height: 900 } }); const p = await ctx.newPage();
  const errs = []; p.on('pageerror', e => errs.push(String(e.message).slice(0, 120)));
  await p.goto(BASE + '/'); await p.fill('#login', LOGIN); await p.fill('#password', fs.readFileSync(S + '/pw', 'utf8').trim()); await p.keyboard.press('Enter'); await p.waitForTimeout(4500);
  const routes = await p.evaluate(async () => { const b = await fetch('/api/boot', { headers: { Accept: 'application/json' } }).then(r => r.json()); const out = [];
    const walk = (a, top) => (a || []).forEach(x => { const lab = x.label || x.title || x.name || ''; const rt = x.route || x.url || ''; if (rt && String(rt).startsWith('#/')) out.push([top || lab, lab, String(rt)]); walk(x.children || x.items || x.lines || x.sub, top || lab); });
    walk(b.menu, ''); const seen = new Set(); return out.filter(r => !seen.has(r[2]) && seen.add(r[2])); });
  const only = process.env.ONLY ? new RegExp(process.env.ONLY) : null; const out = [];
  for (const [top, label, route] of routes) { if (only && !only.test(route)) continue; if (/logout|#\/guide/.test(route)) continue;
    errs.length = 0; await p.goto(BASE + '/' + route); await p.waitForTimeout(Number(process.env.WAIT || 1800)); await p.waitForFunction(() => { const l = document.querySelector('#loader'); return !l || getComputedStyle(l).display === 'none'; }, null, { timeout: 8000 }).catch(() => {});
    const r = await p.evaluate(() => { const m = document.querySelector('#main'); if (!m) return { opens: false, why: 'no page' };
      const vis = e => { const s = getComputedStyle(e), q = e.getBoundingClientRect(); return q.width > 0 && q.height > 0 && s.visibility !== 'hidden' && s.display !== 'none'; };
      const txt = m.innerText || ''; const bad = /Page not found|has no table|Something went wrong|Not on your access card/.exec(txt);
      const tables = [...m.querySelectorAll('table')].filter(vis); const big = tables.sort((a, c) => c.querySelectorAll('tbody tr').length - a.querySelectorAll('tbody tr').length)[0];
      const rows = big ? [...big.querySelectorAll('tbody tr')].filter(tr => tr.children.length > 1) : [];
      const heads = big ? [...big.querySelectorAll('thead th')].map(x => x.innerText.trim()) : [];
      const work = heads.some(x => /^(status|state|step|stage|due|dispatch by|where it is|paid)$/i.test(x));      /* a list of work (papers, orders, tasks) – a reference list or a report has no "next" */
      const named = rows.slice(0, 5).every(tr => [...tr.children].slice(0, 3).some(td => /[A-Za-z]{3}/.test(td.innerText || '')));      /* a name or a code with letters in the first cells – not a bare number */
      const card = !!(big && big.querySelector('.po-card, .face, [class*="face"], td a[href^="#/"]')) || named;
      const next = /(^|\s)(Next( step)?:|Done –|Nothing to do)/i.test(big ? big.innerText : '') || /NEXT STEP|What to do now|Next:/i.test(txt);
      const filters = !!m.querySelector('.lf-bar, .lf-groups, [class*="rf-"], .list-bar select, .list-bar input, input.q, select.q, [data-ibf], input[type=search], input[placeholder*="earch"], input[placeholder*="ind"]') || /Filters/.test(txt);
      const emptyHelp = rows.length ? null : !![...m.querySelectorAll('.empty .btn, .empty a, .page-head .btn.primary, .actions .btn')].filter(vis).length;
      const vw = innerWidth, vh = innerHeight, mr = m.getBoundingClientRect();
      const cover = [...document.body.querySelectorAll('*')].filter(e => { const s = getComputedStyle(e); if (s.position !== 'fixed' || !vis(e)) return false; if (e.closest('#top, #side, #main') || e.id === 'top' || e.id === 'side') return false; const q = e.getBoundingClientRect(); const w = Math.max(0, Math.min(q.right, vw) - Math.max(q.left, mr.left)), h = Math.max(0, Math.min(q.bottom, vh) - Math.max(q.top, 56)); return w * h > vw * vh * 0.04; })
        .map(e => (e.id || e.className || e.tagName).toString().slice(0, 30));
      const h1 = (m.querySelector('h1') || {}).innerText || '';
      return { opens: !bad && !!h1, why: bad ? bad[0] : (h1 ? '' : 'no title'), title: h1.trim().slice(0, 40), rows: rows.length, work, card, next, filters, emptyHelp, cover }; });
    const fail = []; if (!r.opens) fail.push('does not open: ' + r.why); if (errs.length) fail.push('page error: ' + errs[0]);
    if (r.opens) { if (r.rows > 0 && !r.card) fail.push('rows are not known at a glance'); if (r.rows > 0 && r.work && !r.next) fail.push('no "Next:" on its rows'); if (r.rows > 5 && !r.filters) fail.push('no filters'); if (r.rows === 0 && r.emptyHelp === false) fail.push('empty, with no first step'); if ((r.cover || []).length) fail.push('covered by ' + r.cover.join(', ')); }
    out.push({ top, label, route, ...r, fail }); }
  fs.writeFileSync(OUT, JSON.stringify(out, null, 1));
  const n = out.length, bad = out.filter(o => o.fail.length);
  for (const o of bad) console.log(`${o.route.padEnd(34)} ${String(o.rows ?? '').padStart(4)}  ${o.fail.join(' · ')}`);
  const count = k => out.filter(o => o.fail.some(f => f.startsWith(k))).length;
  console.log(`\n${n} screens · ${n - bad.length} pass every mark · does not open ${count('does not open')} · page error ${count('page error')} · not known at a glance ${count('rows are not')} · no Next ${count('no "Next')} · no filters ${count('no filters')} · empty without a first step ${count('empty')} · covered ${count('covered')}`);
  await b.close(); })();
