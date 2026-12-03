// every form of the Create list: required boxes that cannot be typed in.  node dead.js <S> [key...]
const { chromium } = require('playwright'); const fs = require('fs'); const S = process.argv[2];
(async () => { const b = await chromium.launch(); const p = await (await b.newContext({ viewport: { width: 1380, height: 900 } })).newPage(); p.on('dialog', d => d.dismiss()); let errs = []; p.on('pageerror', e => errs.push(e.message.slice(0, 120)));
  await p.goto('http://127.0.0.1:8123/'); await p.fill('#login', 'uicheck@demo.test'); await p.fill('#password', fs.readFileSync(S + '/pw', 'utf8').trim()); await p.keyboard.press('Enter'); await p.waitForTimeout(4000);
  const boot = await p.evaluate(() => fetch('/api/boot', { headers: { Accept: 'application/json' } }).then(r => r.json()));
  let keys = process.argv.slice(3); if (!keys.length) keys = (boot.create || []).map(c => c.key).filter(Boolean);
  console.log('forms', keys.length);
  for (const k of keys) { errs = []; await p.goto('http://127.0.0.1:8123/#/create/' + k); await p.reload(); await p.waitForTimeout(2600); await p.evaluate(() => { const x = document.querySelector('#gnX'); if (x) x.click(); });
    const r = await p.evaluate(() => { const m = document.querySelector('.modal'); if (!m) return { none: location.hash + ' ' + ((document.querySelector('#main h1') || {}).innerText || '') }; const full = [...m.querySelectorAll('button')].find(b => b.innerText.trim() === 'Full'); if (full) full.click();
      const vis = e => !!(e.offsetWidth || e.offsetHeight); const dead = [], deadOpt = [];
      m.querySelectorAll('[data-ddbox], input, textarea, select').forEach(e => { if (!vis(e) || !(e.disabled || /not-allowed/.test(e.getAttribute('style') || ''))) return; const w = e.closest('.fld') || e.parentElement.parentElement.parentElement; const l = w && w.querySelector('label'); const t = l ? l.innerText.trim().replace(/\s+/g, ' ').replace(/ \?.*$/, '').slice(0, 26) : '?'; (/\*/.test(l ? l.innerText : '') ? dead : deadOpt).push(t); });
      return { title: (m.querySelector('h2') || {}).innerText, dead: [...new Set(dead)], deadOpt: [...new Set(deadOpt)].length }; });
    if (r.none) console.log(k.padEnd(28) + ' → ' + r.none.slice(0, 60)); else if (r.dead.length || r.deadOpt > 3 || errs.length) console.log(k.padEnd(28) + ' DEAD-REQ ' + JSON.stringify(r.dead) + ' dead-optional ' + r.deadOpt + (errs.length ? ' ERR ' + errs[0] : '')); }
  await b.close(); })();
