// Full audit (owner 10-12 14:38): every in-app link written anywhere in the code must open a working screen.
// node tools/dev/audit-links.cjs <dir-with-pw> <links.json> [out.json] – demo data, opens and reads, never presses Save.
const { chromium } = require('playwright'); const fs = require('fs'); const S = process.argv[2], L = JSON.parse(fs.readFileSync(process.argv[3], 'utf8')).full, OUT = process.argv[4] || S + '/links_out.json';
const BASE = process.env.BASE || 'http://127.0.0.1:8123', LOGIN = process.env.LOGIN || 'uicheck@demo.test';
(async () => { const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: 1440, height: 900 } });
  let errs = [], bad = []; p.on('pageerror', e => errs.push(String(e.message).slice(0, 140)));
  p.on('response', r => { const u = r.url(); if (u.includes('/api/') && r.status() >= 400 && r.status() !== 401) bad.push(r.status() + ' ' + r.request().method() + ' ' + u.replace(BASE, '').slice(0, 90)); });
  await p.goto(BASE + '/'); await p.fill('#login', LOGIN); await p.fill('#password', fs.readFileSync(S + '/pw', 'utf8').trim()); await p.keyboard.press('Enter'); await p.waitForTimeout(4500);
  const out = [];
  for (const route of L) { if (/logout|sign-out/.test(route)) continue; errs = []; bad = [];
    try { await p.goto(BASE + '/' + route); await p.waitForTimeout(Number(process.env.WAIT || 1200)); await p.waitForFunction(() => { const l = document.querySelector('#loader'); return !l || getComputedStyle(l).display === 'none'; }, null, { timeout: 9000 }).catch(() => {}); } catch (e) { errs.push('nav: ' + e.message.slice(0, 80)); }
    const r = await p.evaluate(() => { const m = document.querySelector('#main'); const t = m ? m.innerText : ''; const x = /Page not found|has no table|Something went wrong|Not on your access card|is not defined|Cannot read|undefined is not/.exec(t); return { h1: ((m && m.querySelector('h1')) || {}).innerText || '', bad: x ? x[0] : '', empty: !m || t.trim().length < 20, hash: location.hash, modal: document.querySelectorAll('body > .overlay:not(#loader)').length }; }).catch(e => ({ h1: '', bad: 'eval failed', empty: true }));
    const fail = []; if (r.bad) fail.push(r.bad); if (r.empty) fail.push('empty screen'); if (!r.h1 && !r.modal && !r.empty) fail.push('no title'); if (errs.length) fail.push('JS: ' + errs[0]); const b5 = bad.filter(x => /^5/.test(x)), b4 = bad.filter(x => /^4(04|22|05|19)/.test(x)); if (b5.length) fail.push(b5[0]); if (b4.length) fail.push(b4[0]);
    out.push({ route, h1: r.h1.slice(0, 40), fail }); await p.evaluate(() => document.querySelectorAll('body > .overlay:not(#loader)').forEach(o => o.remove())).catch(() => {}); }
  fs.writeFileSync(OUT, JSON.stringify(out, null, 1)); const f = out.filter(o => o.fail.length);
  for (const o of f) console.log(o.route.padEnd(38) + ' ' + o.fail.join(' · ').slice(0, 170)); console.log(`\n${out.length} links · ${out.length - f.length} fine · ${f.length} with a problem`); await b.close(); })();
