// deep audit round 2: lists → record → new form.  node r2.js <S> <route>...
const { chromium } = require('playwright'); const fs = require('fs'); const S = process.argv[2];
(async () => { const b = await chromium.launch(); const p = await (await b.newContext({ viewport: { width: 1380, height: 900 } })).newPage();
  let errs = [], bad = []; p.on('pageerror', e => errs.push(e.message.slice(0, 140))); p.on('console', m => { if (m.type() === 'error' && !/favicon|Failed to load resource/.test(m.text())) errs.push('c:' + m.text().slice(0, 140)); });
  p.on('response', r => { const u = r.url(); if (u.includes('/api/') && r.status() >= 400) bad.push(r.status() + ' ' + u.split('/api/')[1].slice(0, 60)); });
  p.on('dialog', d => d.dismiss());
  await p.goto('http://127.0.0.1:8123/'); await p.fill('#login', 'uicheck@demo.test'); await p.fill('#password', fs.readFileSync(S + '/pw', 'utf8').trim()); await p.keyboard.press('Enter'); await p.waitForTimeout(4000);
  const junk = t => (t.match(/\bundefined\b|\bNaN\b|\[object Object\]|Invalid Date|\bnull\b/g) || []).slice(0, 3);
  for (const r of process.argv.slice(3)) { errs = []; bad = []; console.log('\n== ' + r);
    await p.goto('http://127.0.0.1:8123/' + r); await p.waitForTimeout(2400); await p.evaluate(() => { const x = document.querySelector('#gnX'); if (x) x.click(); });
    const L = await p.evaluate(() => { const m = document.querySelector('#main'); const raw = {}; const rows = [...m.querySelectorAll('table.t tbody tr')];
      rows.forEach(tr => tr.querySelectorAll('td[data-cell]').forEach(td => { const c = td.dataset.cell, v = td.innerText.trim(); if (/^(fk_|.*_by$|.*_id$|owner|assigned)/.test(c) && /^\d+$/.test(v) && !td.dataset.rl) raw[c] = v; }));
      return { rows: rows.length, raw, t: m.innerText.slice(0, 6000) }; });
    console.log(' list rows ' + L.rows + (Object.keys(L.raw).length ? ' RAWID ' + JSON.stringify(L.raw) : '') + (junk(L.t).length ? ' JUNK ' + junk(L.t) : ''));
    if (L.rows) { await p.evaluate(() => { const tr = document.querySelector('#main table.t tbody tr'); const td = [...tr.querySelectorAll('td[data-cell]')].find(x => !x.dataset.rl && !x.querySelector('a,button,input')) || tr; td.click(); }); await p.waitForTimeout(2600); await p.evaluate(() => { const x = document.querySelector('#gnX'); if (x) x.click(); });
      const R = await p.evaluate(() => { const m = document.querySelector('#main'); const t = m.innerText; const raw = [];
        m.querySelectorAll('.kv, .fld, dl > div, .rec-field, tr').forEach(e => { const tx = e.innerText.trim().replace(/\s+/g, ' '); if (tx.length < 60 && /(by|supplier|owner|company|shop|product|person|partner|forwarder|country|currency|warehouse|investor)\b.{0,12} \d{1,5}$/i.test(tx)) raw.push(tx); });
        return { url: location.hash, h1: (m.querySelector('h1') || {}).innerText, t: t.slice(0, 8000), raw: [...new Set(raw)].slice(0, 8), btns: [...m.querySelectorAll('button,a.btn')].filter(e => e.offsetWidth).map(e => (e.innerText || '').trim().slice(0, 22)).filter(Boolean).slice(0, 30) }; });
      console.log(' record ' + R.url + ' "' + (R.h1 || '').slice(0, 40) + '"' + (R.raw.length ? ' RAW ' + JSON.stringify(R.raw) : '') + (junk(R.t).length ? ' JUNK ' + junk(R.t) : '') + '\n   btns: ' + R.btns.join(' · ')); }
    await p.goto('http://127.0.0.1:8123/' + r); await p.reload(); await p.waitForTimeout(3000); const ov = await p.evaluate(() => { const x = document.querySelector('#gnX'); if (x) x.click(); const o = [...document.querySelectorAll('.overlay')].filter(e => e.offsetWidth); return o.map(e => e.innerText.trim().slice(0, 80)); }); if (ov.length) { console.log(' OVERLAY on list: ' + JSON.stringify(ov)); await p.keyboard.press('Escape'); await p.waitForTimeout(400); }
    const nb = await p.$('#main button:has-text("New"), #main a.btn:has-text("New")');
    if (nb) { await nb.click({ timeout: 5000 }).catch(e => console.log(' NEW click failed')); await p.waitForTimeout(2600);
      const F = await p.evaluate(() => { const m = document.querySelector('.modal, .drawer, dialog[open]') || document.querySelector('#main'); const vis = e => !!(e.offsetWidth || e.offsetHeight);
        const sel = [...m.querySelectorAll('select')].filter(vis); const inp = [...m.querySelectorAll('input,textarea')].filter(vis);
        const numFk = inp.filter(i => /^fk_|_id$/.test(i.name || '') && (i.type === 'number' || i.type === 'text') && !i.dataset.ap && !i.closest('[data-pick],.pick,.ap')).map(i => i.name);
        const dis = [...m.querySelectorAll('[data-ddbox], input, textarea, select')].filter(e => vis(e) && (e.disabled || /not-allowed/.test(e.getAttribute('style') || ''))).map(e => { const w = e.closest('.field, .f, .fg') || e.parentElement.parentElement.parentElement; const l = w && w.querySelector('label'); return (l ? l.innerText.trim().replace(/\s+/g, ' ').slice(0, 24) : e.id); });
        return { dis, url: location.hash, where: m.id || m.className, sel: sel.length, plain: sel.filter(s => !s.dataset.ap && s.options.length > 12).map(s => s.name || s.id), inp: inp.length, numFk, req: m.querySelectorAll('.req, [required]').length, t: m.innerText.slice(0, 5000), labels: [...m.querySelectorAll('label')].filter(vis).map(l => { const w = l.closest('.f, .field, .fg, div'); const c = w && w.querySelector('select, input, textarea, [data-pick]'); return l.innerText.trim().replace(/\s+/g, ' ').slice(0, 26) + ':' + (c ? (c.tagName[0] + (c.dataset.ap ? 'ap' : '') + (c.type ? '.' + c.type.slice(0, 4) : '')) : '?'); }).slice(0, 60), save: [...m.querySelectorAll('button')].filter(vis).map(e => e.innerText.trim()).filter(x => /save|create|add/i.test(x)).slice(0, 4) }; });
      console.log(' form ' + F.url + ' [' + F.where.slice(0, 20) + '] inputs ' + F.inp + ' selects ' + F.sel + ' req ' + F.req + (F.plain.length ? ' PLAINSEL ' + F.plain : '') + (F.numFk.length ? ' NUMFK ' + F.numFk : '') + (junk(F.t).length ? ' JUNK ' + junk(F.t) : '') + (F.dis.length ? ' DISABLED ' + JSON.stringify(F.dis) : '') + ' save: ' + F.save.join('/') + (process.env.LAB ? '\n   ' + F.labels.join(' | ') : ''));
      /* never presses Save: an audit only looks (a form that asks for nothing would save an empty line) */ }
    else console.log(' no New button');
    if (errs.length || bad.length) console.log(' !! ' + [...new Set(errs)].join(' ; ') + ' API ' + [...new Set(bad)].join(' ; ')); }
  await b.close(); })();
