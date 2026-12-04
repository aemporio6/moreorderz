// THE BIG PLAN 1.2 – role sweep (looks only, never saves). node roles.js <S> <login> <shopScoped 0/1> <moneyBlind 0/1>
const { chromium } = require('playwright'); const fs = require('fs'); const [S, login, scoped, blind] = process.argv.slice(2);
const MARK = /LEAKORDER777|Leakshop Zeta|LEAKSKU-ZETA|Leakprod Zeta|Leakbuyer Zeta/;
const LBL = /(cost|landing|landed|profit|margin|raw price|buy rate|buy amount|purchase price|deposit|capital|freight|duty)/i;
const MONEYK = /^(cost|unit_cost|cost_gbp|landing_price|landed|landed_cost|raw_price|buy_rate|buy_amount|profit|margin|margin_pct|cogs|stock_value|value_cost|value_raw|spent|payout|balance|capital|share_amount|lost_profit|goods|cash|free_cash|amount|amount_gbp|total_cost|cost_price|purchase|purchase_cost|expected_unit_cost|our_profit|net|net_after_charges|fee|fees)$/i;
(async () => { const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 1380, height: 900 } }); const p = await ctx.newPage(); p.on('dialog', d => d.dismiss());
  let hits = []; let cur = '';
  p.on('response', async r => { const u = r.url(); if (!u.includes('/api/') || r.request().method() !== 'GET') return; let j; try { j = await r.json(); } catch (e) { return; }
    const path = u.split('/api/')[1].slice(0, 70); const s = JSON.stringify(j);
    if (scoped === '1' && MARK.test(s)) hits.push(`SHOP ${cur} ${path} ${s.match(MARK)[0]}`);
    if (blind === '1') { const walk = (o, k) => { if (o && typeof o === 'object') { if (typeof o.label === 'string' && 'value' in o && LBL.test(o.label) && o.value !== null && o.value !== '' && !isNaN(+o.value) && +o.value !== 0) hits.push(`MONEY ${cur} ${path} [${o.label}]`); for (const [kk, v] of Object.entries(o)) if (kk !== 'value' || typeof o.label !== 'string') walk(v, kk); return; } if (k && MONEYK.test(k) && o !== null && o !== '' && !isNaN(+o) && +o !== 0) hits.push(`MONEY ${cur} ${path} ${k}=${o}`); }; walk(j, ''); } });
  await p.goto('http://127.0.0.1:8123/'); await p.fill('#login', login); await p.fill('#password', fs.readFileSync(S + '/pw', 'utf8').trim()); await p.keyboard.press('Enter'); await p.waitForTimeout(4000);
  const boot = await p.evaluate(() => fetch('/api/boot', { headers: { Accept: 'application/json' } }).then(r => r.json()));
  const routes = [...new Set((boot.menu || []).flatMap(s => (s.items || []).map(i => i.route)))];
  console.log(login, 'menu lines', routes.length);
  for (const r of routes) { cur = r; await p.goto('http://127.0.0.1:8123/' + r); await p.waitForTimeout(2300);
    const jk = await p.evaluate(() => ((document.querySelector('#main') || {}).innerText || '').match(/\bNaN\b|\bundefined\b|\[object Object\]/g)); if (jk) hits.push(`JUNK ${cur} ${jk[0]}`);
    if (r.startsWith('#/list/')) { const ok = await p.evaluate(() => { const tr = document.querySelector('#main table.t tbody tr[data-id]'); if (!tr) return false; tr.click(); return true; }); if (ok) await p.waitForTimeout(2200); } }
  for (const q of ['Leak', 'LEAKORDER777', 'Zeta']) { cur = 'search:' + q; await p.evaluate(q => fetch('/api/search?q=' + q, { headers: { Accept: 'application/json' } }).then(r => r.json()).catch(() => 0), q); await p.waitForTimeout(500); const j = await p.evaluate(q => fetch('/api/search?q=' + q, { headers: { Accept: 'application/json' } }).then(r => r.text()).catch(() => ''), q); if (scoped === '1' && MARK.test(j)) hits.push(`SHOP search ${q}`); }
  const uniq = [...new Set(hits.map(h => h.replace(/=[\d.\-]+$/, '=…')))];
  console.log('leaks', uniq.length); uniq.slice(0, 120).forEach(h => console.log('  ' + h)); fs.writeFileSync(S + '/roles_' + login.split('@')[0] + '.txt', uniq.join('\n'));
  await b.close(); })();
