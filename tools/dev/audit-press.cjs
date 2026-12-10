// Full audit (owner 10-12 14:57): on every screen press every tab, every filter option and every button that only opens or shows something.
// Flags: two different tabs showing the SAME content, a tab / button that does nothing (DEAD), JS errors, API 4xx/5xx, junk text, a screen that stays empty.
// node tools/dev/audit-press.cjs <dir-with-pw> <routes.json> [out.json]   – LOCAL demo data only; buttons that change data are listed as skipped, never pressed.
const { chromium } = require('playwright'); const fs = require('fs');
const S = process.argv[2], R = JSON.parse(fs.readFileSync(process.argv[3], 'utf8')), OUT = process.argv[4] || S + '/press_out.json';
const BASE = process.env.BASE || 'http://127.0.0.1:8123', LOGIN = process.env.LOGIN || 'uicheck@demo.test', W = Number(process.env.WORKERS || 4), MAXB = Number(process.env.MAXB || 30);
const ALL = process.env.PRESS_ALL === '1';      /* pass 2 on a copy of the demo data (backed up and put back): every button is pressed, only signing out is left */
const RISKY = ALL ? /log ?out|sign ?out|^×$|wipe|erase/i : /delete|remove|void|cancel|reset|log ?out|sign ?out|archive|undo|reverse|approve|reject|send|apply|merge|\bpay\b|pay it|refund|reserve|let him|not owed|mark |confirm|import|run now|^run|sync|post|publish|disconnect|revoke|retire|deactivate|close (the )?(period|month)|save|submit|generate|print|download|export|upload|copy|done|start|stop|accept|claim|assign|move|split|book|order now|place|connect|test|retry|regenerate|rebuild|clear|fix all|one press|turn (on|off)|switch|enable|disable|lock|unlock|snooze|dismiss|hide|forget|wipe|restore/i;
(async () => {
  const b = await chromium.launch(); const queue = R.slice(); const out = []; const pats = new Set(R.map(r => r.replace(/\d+/g, 'N')));
  async function worker(n) {
    const ctx = await b.newContext({ viewport: { width: 1440, height: 900 }, acceptDownloads: false }); const p = await ctx.newPage(); p.on('dialog', d => d.dismiss().catch(() => {}));
    let errs = [], bad = []; p.on('pageerror', e => errs.push(String(e.message).slice(0, 140)));
    p.on('response', r => { const u = r.url(); if (u.includes('/api/') && r.status() >= 400 && r.status() !== 401) bad.push(r.status() + ' ' + r.request().method() + ' ' + u.replace(BASE, '').split('?')[0].slice(0, 80)); });
    await p.goto(BASE + '/'); await p.fill('#login', LOGIN); await p.fill('#password', fs.readFileSync(S + '/pw', 'utf8').trim()); await p.keyboard.press('Enter'); await p.waitForTimeout(4500);
    const settle = async (ms = 700) => { await p.waitForTimeout(ms); await p.waitForFunction(() => { const l = document.querySelector('#loader'); return !l || getComputedStyle(l).display === 'none'; }, null, { timeout: 8000 }).catch(() => {}); };
    const state = () => p.evaluate(() => { const m = document.querySelector('#main'); const tabsTxt = [...(m ? m.querySelectorAll('.tabs, [role=tablist], .seg') : [])].map(e => e.innerText).join('|'); let t = m ? m.innerText : ''; if (tabsTxt) for (const x of tabsTxt.split('|')) t = t.replace(x, '');
      const ov = [...document.querySelectorAll('body > .overlay:not(#loader), .modal, .pp-panel, .drawer')].filter(e => e.offsetWidth).length;
      return { hash: location.hash, len: t.length, sig: t.replace(/\d+/g, '#').replace(/\s+/g, ' ').slice(0, 4000), ov, junk: (t.match(/\bundefined\b|\bNaN\b|\[object Object\]|Invalid Date|Something went wrong|is not defined|Cannot read/g) || []).slice(0, 2), dl: document.querySelectorAll('a[download]').length, raw: [...document.querySelectorAll('#main select[multiple]:not([data-ap])')].filter(e => e.offsetWidth).length }; }).catch(() => ({ hash: '', len: 0, sig: '', ov: 0, junk: ['eval failed'] }));
    const load = async (route) => { await p.goto(BASE + '/' + route).catch(() => {}); await p.reload().catch(() => {}); await settle(1300); await p.evaluate(() => { const x = document.querySelector('#gnX'); if (x) x.click(); document.querySelectorAll('body > .overlay:not(#loader)').forEach(o => o.remove()); }).catch(() => {}); };
    while (queue.length) { const route = queue.shift(); const rec = { route, flags: [], tabs: 0, selects: 0, pressed: 0, skipped: 0 }; errs = []; bad = [];
      try {
        await load(route); const s0 = await state();
        if (process.env.DISCOVER !== '0') for (const h of await p.evaluate(() => [...new Set([...document.querySelectorAll('#main a[href^="#/"]')].map(a => a.getAttribute('href')).filter(h => /^#\/[a-z-]+\/\d+$|^#\/[a-z-]+\/[a-z_]+\/\d+$/.test(h)))])) { const pat = h.replace(/\d+/g, 'N'); if (!pats.has(pat)) { pats.add(pat); queue.push(h); } } if (s0.junk.length) rec.flags.push('JUNK on open: ' + s0.junk.join(',')); if (s0.len < 30) rec.flags.push('EMPTY screen'); if (s0.raw) rec.flags.push('RAW filter boxes ' + s0.raw);
        // 1. tabs: each must open its own content
        const tabs = await p.evaluate(() => [...document.querySelectorAll('#main .tabs [data-tab], #main .tabs button, #main .tabs a, #main [role=tab], #main .seg > button[data-tab], #main .seg > button[data-pt], #main [data-tab]:not(.btn)')].filter(e => e.offsetWidth && !e.closest('.modal')).map((e, i) => { e.dataset.__t = i; return e.innerText.trim().replace(/\s+/g, ' ').slice(0, 30); }));
        rec.tabs = tabs.length; const seen = {};
        for (let i = 0; i < tabs.length && i < 18; i++) { errs = []; bad = [];
          const ok = await p.evaluate(i => { const e = document.querySelector('#main [data-__t="' + i + '"]'); if (!e) return false; e.click(); return true; }, i); if (!ok) { await load(route); const again = await p.evaluate(i => { const e = [...document.querySelectorAll('#main .tabs [data-tab], #main .tabs button, #main .tabs a, #main [role=tab], #main .seg > button[data-tab], #main .seg > button[data-pt], #main [data-tab]:not(.btn)')].filter(e => e.offsetWidth && !e.closest('.modal'))[i]; if (!e) return false; e.click(); return true; }, i); if (!again) { rec.flags.push('TAB gone: ' + tabs[i]); continue; } }
          await settle(900); const s = await state();
          if (s.junk.length) rec.flags.push('TAB ' + tabs[i] + ' JUNK ' + s.junk.join(','));
          if (errs.length) rec.flags.push('TAB ' + tabs[i] + ' JS ' + errs[0]); const b5 = bad.filter(x => /^5|^4(04|22|05|19)/.test(x)); if (b5.length) rec.flags.push('TAB ' + tabs[i] + ' API ' + b5[0]);
          if (s.len < 40 && !s.ov) rec.flags.push('TAB ' + tabs[i] + ' EMPTY'); if (s.raw) { await p.waitForTimeout(600); const s3 = await state(); if (s3.raw) rec.flags.push('TAB ' + tabs[i] + ' RAW filter boxes ' + s3.raw); }
          if (s.sig && seen[s.sig] && seen[s.sig] !== tabs[i] && s.len > 60) rec.flags.push('SAME content: tab "' + tabs[i] + '" = tab "' + seen[s.sig] + '"'); else if (s.sig) seen[s.sig] = tabs[i];
          if (s.hash !== s0.hash && !s.hash.startsWith(s0.hash.split('?')[0])) { await load(route); } }
        // 2. filters: every select of the screen (not inside a form) through its options
        await load(route);
        const sels = await p.evaluate(() => [...document.querySelectorAll('#main select')].filter(e => e.offsetWidth && !e.closest('form, .modal, .fm-field, .field')).map((e, i) => { e.dataset.__s = i; return { i, label: (e.getAttribute('aria-label') || e.name || e.id || (e.previousElementSibling || {}).innerText || 'select').slice(0, 30), opts: [...e.options].map(o => o.value).slice(0, 6) }; }));
        rec.selects = sels.length;
        for (const s of sels.slice(0, 8)) for (const v of s.opts) { errs = []; bad = [];
          const ok = await p.evaluate(([i, v]) => { const e = document.querySelector('#main [data-__s="' + i + '"]'); if (!e) return false; e.value = v; e.dispatchEvent(new Event('input', { bubbles: true })); e.dispatchEvent(new Event('change', { bubbles: true })); return true; }, [s.i, v]); if (!ok) break;
          await settle(700); const st = await state(); if (errs.length) rec.flags.push('FILTER ' + s.label + '=' + v + ' JS ' + errs[0]); const b5 = bad.filter(x => /^5|^4(04|22|05|19)/.test(x)); if (b5.length) rec.flags.push('FILTER ' + s.label + '=' + v + ' API ' + b5[0]); if (st.junk.length) rec.flags.push('FILTER ' + s.label + '=' + v + ' JUNK ' + st.junk.join(','));
          if (st.hash !== (await p.evaluate(() => location.hash))) break; }
        // 3. buttons that only open / show: each must DO something
        await load(route);
        const tagB = () => p.evaluate(() => [...document.querySelectorAll('#main button, #main a[href^="#"], #main [data-act], #main .btn')].filter(e => e.offsetWidth && !e.closest('.tabs, [role=tablist], .modal, form') && !e.dataset.tab && !e.dataset.pt && !e.disabled).forEach((e, i) => { e.dataset.__b = i; })).catch(() => {});      /* after a reload the marks are gone: put them back in the same order */
        const btns = await p.evaluate(RX => { const rx = new RegExp(RX, 'i'); return [...document.querySelectorAll('#main button, #main a[href^="#"], #main [data-act], #main .btn')].filter(e => e.offsetWidth && !e.closest('.tabs, [role=tablist], .modal, form') && !e.dataset.tab && !e.dataset.pt && !e.disabled).map((e, i) => { e.dataset.__b = i; const t = (e.innerText || e.title || e.getAttribute('aria-label') || '').trim().replace(/\s+/g, ' ').slice(0, 40); return { i, t, risky: !t || rx.test(t) || rx.test(e.title || '') }; }); }, RISKY.source);
        const seenT = {};
        for (const x of btns) { if (x.risky) { rec.skipped++; continue; } if (seenT[x.t] > 1) continue; seenT[x.t] = (seenT[x.t] || 0) + 1; if (rec.pressed >= MAXB) break;
          errs = []; bad = []; const before = await state();
          const ok = await p.evaluate(i => { const e = document.querySelector('#main [data-__b="' + i + '"]'); if (!e || !e.offsetWidth) return false; e.click(); return true; }, x.i); if (!ok) continue; rec.pressed++;
          await settle(800); const after = await state();
          const changed = after.hash !== before.hash || after.ov !== before.ov || after.sig !== before.sig || after.dl !== before.dl;
          if (errs.length) rec.flags.push('BTN "' + x.t + '" JS ' + errs[0]); const b5 = bad.filter(y => /^5|^4(04|22|05|19)/.test(y)); if (b5.length) rec.flags.push('BTN "' + x.t + '" API ' + b5[0]); if (after.junk.length && !before.junk.length) rec.flags.push('BTN "' + x.t + '" JUNK ' + after.junk.join(','));
          if (!changed && !errs.length && !b5.length) rec.flags.push('DEAD? "' + x.t + '"');
          if (after.hash !== before.hash) { const s2 = after; if (s2.len < 30 && !s2.ov) rec.flags.push('BTN "' + x.t + '" opened an EMPTY screen ' + s2.hash); }
          if (changed) { await load(route); await tagB(); } }
      } catch (e) { rec.flags.push('SWEEP ' + String(e.message).slice(0, 80)); }
      out.push(rec); if (rec.flags.length) console.log(route.padEnd(36) + ' ' + rec.flags.join(' · ').slice(0, 400)); }
    await ctx.close(); }
  await Promise.all(Array.from({ length: W }, (_, n) => worker(n)));
  fs.writeFileSync(OUT, JSON.stringify(out, null, 1)); const f = out.filter(o => o.flags.length);
  console.log(`\n${out.length} screens · tabs ${out.reduce((a, o) => a + o.tabs, 0)} · filters ${out.reduce((a, o) => a + o.selects, 0)} · buttons pressed ${out.reduce((a, o) => a + o.pressed, 0)} (changing-data buttons not pressed: ${out.reduce((a, o) => a + o.skipped, 0)}) · ${f.length} screens with a flag`);
  await b.close(); })();
