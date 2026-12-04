const { chromium } = require('playwright'); const fs = require('fs'); const S = process.argv[2];
(async () => { const b = await chromium.launch();
  for (const [login, tag] of [['uicheck@demo.test', 'own'], ['rc_va@demo.test', 'va']]) { const p = await (await b.newContext({ viewport: { width: 1380, height: 900 } })).newPage();
    await p.goto('http://127.0.0.1:8123/'); await p.fill('#login', login); await p.fill('#password', fs.readFileSync(S + '/pw', 'utf8').trim()); await p.keyboard.press('Enter'); await p.waitForFunction(() => document.querySelectorAll("#side .mn-g").length > 0, null, { timeout: 60000 }).catch(() => {}); await p.waitForTimeout(1500);
    await p.evaluate(() => { const x = document.querySelector('#gnX'); if (x) x.click(); });
    console.log(tag, 'landed', await p.evaluate(() => location.hash), '| side:', await p.evaluate(() => [...document.querySelectorAll('#side .mn-g b')].map(e => e.innerText).join(' · ')));
    await p.screenshot({ path: S + '/menu_' + tag + '.png' });
    const g = await p.$('#side .mn-g:not(.mn-mode) >> nth=4'); if (g) { await g.click(); await p.waitForTimeout(700); console.log('  open 5th:', await p.evaluate(() => (document.querySelector('.mn-fly') || {}).innerText.replace(/\s+/g, ' ').slice(0, 300))); await p.screenshot({ path: S + '/menu_' + tag + '2.png' }); }
    const m = await p.$('#mnMode'); if (m) { await m.click(); await p.waitForTimeout(500); console.log('  everything:', await p.evaluate(() => [...document.querySelectorAll('#side .mn-g b')].map(e => e.innerText).join(' · '))); await (await p.$('#mnMode')).click(); }
    await p.close(); }
  await b.close(); })();
