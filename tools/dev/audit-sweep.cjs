// deep audit sweep: node audit.js <S> <section-regex> ; demo data only
const { chromium } = require('playwright'); const fs = require('fs'); const S = process.argv[2], want = new RegExp(process.argv[3] || '.', 'i');
(async () => { const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 1380, height: 900 } }); const p = await ctx.newPage();
  let errs = [], bad = []; p.on('pageerror', e => errs.push(e.message.slice(0, 160))); p.on('console', m => { if (m.type() === 'error' && !/favicon|Failed to load resource/.test(m.text())) errs.push('console: ' + m.text().slice(0, 160)); });
  p.on('response', r => { const u = r.url(); if (u.includes('/api/') && r.status() >= 400) bad.push(r.status() + ' ' + u.split('/api/')[1].slice(0, 70)); });
  await p.goto('http://127.0.0.1:8123/'); await p.fill('#login', 'uicheck@demo.test'); await p.fill('#password', fs.readFileSync(S + '/pw', 'utf8').trim()); await p.keyboard.press('Enter'); await p.waitForTimeout(4000);
  const boot = await p.evaluate(() => fetch('/api/boot', { headers: { Accept: 'application/json' } }).then(r => r.json()));
  const secs = (boot.menu || []).map(s => ({ title: s.title || s.name || s.label, items: (s.items || []).map(i => ({ name: i.name, route: i.route })) }));
  if (process.argv[3] === 'LIST') { secs.forEach(s => console.log(s.title, '|', s.items.length, '|', s.items.map(i => i.route).join(' '))); await b.close(); return; }
  const out = [];
  for (const s of secs) { if (!want.test(s.title)) continue;
    for (const it of s.items) { errs = []; bad = [];
      await p.goto('http://127.0.0.1:8123/' + it.route); await p.waitForTimeout(2600); await p.evaluate(() => { const x = document.querySelector('#gnX'); if (x) x.click(); });
      const r = await p.evaluate(() => { const m = document.querySelector('#main'); const t = m ? m.innerText : ''; const vis = e => !!(e.offsetWidth || e.offsetHeight);
        return { h1: (m && m.querySelector('h1') || {}).innerText || '', len: t.length, sub: !!(m && m.querySelector('.page-head .sub, .page-head .small')), add: !!(m && [...m.querySelectorAll('button,a')].some(x => /^\s*(\+|＋)?\s*(add|new)\b/i.test(x.innerText || ''))),
          back: /Back/.test((document.querySelector('.back,[data-back]') || m || {}).innerText || '') || !!document.querySelector('[data-back], .btn.back'), guide: /\? Guide/.test(t),
          junk: (t.match(/\bundefined\b|\bNaN\b|\[object Object\]|Invalid Date/g) || []).slice(0, 4), empty: [...(m ? m.querySelectorAll('.empty') : [])].filter(vis).map(e => e.innerText.trim().slice(0, 70)),
          rawSel: m ? [...m.querySelectorAll('select')].filter(x => vis(x) && !x.dataset.ap && x.options.length > 12).map(x => x.id || x.name || x.className).slice(0, 4) : [],
          tables: m ? m.querySelectorAll('table.t').length : 0, rows: m ? m.querySelectorAll('table.t tbody tr').length : 0, btns: m ? m.querySelectorAll('button, a.btn').length : 0, kpis: m ? m.querySelectorAll('.kpi').length : 0,
          rawIds: (t.match(/#\d{1,6}\b/g) || []).length, first: t.replace(/\s+/g, ' ').slice(0, 110) }; });
      out.push({ sec: s.title, name: it.name, route: it.route, ...r, errs: [...new Set(errs)].slice(0, 3), bad: [...new Set(bad)].slice(0, 3) }); } }
  fs.writeFileSync(S + '/audit_out.json', JSON.stringify(out, null, 1));
  for (const o of out) { const flags = [o.errs.length ? 'JS:' + o.errs.join(' ; ') : '', o.bad.length ? 'API:' + o.bad.join(' ; ') : '', !o.h1 ? 'NO-H1' : '', !o.sub ? 'no-sub' : '', !o.add ? 'no-add' : '', !o.guide ? 'no-guide' : '', o.junk.length ? 'JUNK:' + o.junk.join(',') : '', o.len < 200 ? 'THIN(' + o.len + ')' : '', o.rawSel.length ? 'rawsel:' + o.rawSel.join(',') : '', o.empty.length ? 'empty:' + o.empty.join(' / ') : ''].filter(Boolean);
    console.log((flags.some(f => /^(JS|API|NO-H1|JUNK|THIN)/.test(f)) ? '!! ' : flags.length ? ' · ' : 'ok ') + o.route.padEnd(34) + ' ' + (o.h1 || '').slice(0, 30).padEnd(30) + ' ' + flags.join(' | ').slice(0, 260)); }
  await b.close(); })();
