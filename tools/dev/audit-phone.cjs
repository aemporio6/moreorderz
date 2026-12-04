// THE BIG PLAN 6.1 phone sweep: the phone-first screens at phone sizes – sideways scroll, tap targets under 44 px, inputs under 16 px, the main action in thumb reach.
// node tools/dev/audit-phone.cjs <dir-with-pw> [out.json] ; demo data only, opens and reads, never presses Save.
const { chromium } = require('playwright'); const fs = require('fs'); const S = process.argv[2], OUT = process.argv[3] || S + '/phone.json';
const SCREENS = ['#/today', '#/capture', '#/work', '#/putaway', '#/inbound', '#/approvals', '#/orders', '#/paths', '#/path/send', '#/ask', '#/stock/counts', '#/returns',
  '#/inventory', '#/inventory/' + (process.env.PRODUCT || '1'), '#/sales', '#/customers', '#/forecasts', '#/alarms'];      // 8.1c
const SIZES = [['iPhone', 390, 844], ['S25 Ultra', 412, 915]];
(async () => { const b = await chromium.launch(); const out = [];
  for (const [dev, w, h] of SIZES) {
    const ctx = await b.newContext({ viewport: { width: w, height: h }, isMobile: true, hasTouch: true, deviceScaleFactor: 1 }); const p = await ctx.newPage();
    await p.goto('http://127.0.0.1:8123/'); await p.fill('#login', 'uicheck@demo.test'); await p.fill('#password', fs.readFileSync(S + '/pw', 'utf8').trim()); await p.keyboard.press('Enter'); await p.waitForTimeout(4000);
    for (const r of SCREENS) {
      await p.goto('http://127.0.0.1:8123/' + r); await p.waitForTimeout(2400); await p.evaluate(() => { const x = document.querySelector('#gnX'); if (x) x.click(); });
      const res = await p.evaluate(() => { const vis = e => { const s = getComputedStyle(e), r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none'; };
        const m = document.querySelector('#main'); const sideways = document.documentElement.scrollWidth - innerWidth;
        const taps = [...m.querySelectorAll('button, a.btn, a.chip, input[type=checkbox], input[type=radio], select')].filter(vis).filter(e => !e.closest('.tbl-wrap, table, .kq'));
        const small = taps.filter(e => { const r = e.getBoundingClientRect(); return r.height < 44 || r.width < 44; }).map(e => (e.innerText || e.value || e.type || e.tagName).trim().slice(0, 24));
        const inputs = [...m.querySelectorAll('input:not([type=checkbox]):not([type=radio]):not([type=file]):not([type=hidden]), select, textarea')].filter(vis);
        const tinyIn = inputs.filter(e => parseFloat(getComputedStyle(e).fontSize) < 16).map(e => e.id || e.name || e.placeholder || e.tagName);
        const wide = [...m.querySelectorAll('table')].filter(vis).filter(t => t.getBoundingClientRect().width > innerWidth + 2).length;
        const prim = [...m.querySelectorAll('.btn.primary')].filter(vis); const p0 = prim[0] ? prim[0].getBoundingClientRect() : null;
        const pb = document.querySelector('#pthBar'); const pthTop = pb ? Math.round(pb.getBoundingClientRect().top) : null; const bar = document.querySelector('#phBar'); const bt = bar ? [...bar.querySelectorAll('.btn')].map(x => x.innerText.trim()) : [];
        return { sideways, pthTop, barBtns: bt, cards: !!document.body.classList.contains('ph-first'), taps: taps.length, small: small.length, smallEx: [...new Set(small)].slice(0, 6), inputs: inputs.length, tinyIn: tinyIn.length, tinyEx: tinyIn.slice(0, 4), wide, primary: p0 ? Math.round(p0.top) : null, h: innerHeight, bar: !!document.querySelector('.ph-bar') }; });
      out.push({ dev, route: r, ...res });
    }
    await ctx.close();
  }
  fs.writeFileSync(OUT, JSON.stringify(out, null, 1));
  for (const o of out) console.log(`${o.dev.padEnd(9)} ${o.route.padEnd(14)} side ${String(o.sideways).padStart(4)} · small ${String(o.small).padStart(3)}/${o.taps} ${o.smallEx.join(',').slice(0, 70)} · in<16 ${o.tinyIn}/${o.inputs} · wide tables ${o.wide} · primary@${o.primary} · bar ${o.bar ? o.barBtns.join(' | ') : 'NONE'}${o.pthTop !== null ? ' · path bar @' + o.pthTop : ''}`);
  await b.close(); })();
