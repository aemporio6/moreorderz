// Phase 9.1 – sweep with "what this person may see" switches off (looks only, never saves).
// node audit-hide.cjs <S> <login>   – the login must have bank, prices, sales and partners switched off on his access card.
const { chromium } = require('playwright'); const fs = require('fs'); const [S, login] = process.argv.slice(2);
const KEYS = new Set(['account_no', 'account_number', 'iban', 'iban_no', 'sort_code', 'swift', 'bank_account', 'bank_details', 'sale_price', 'selling_price', 'list_price', 'our_price', 'min_price', 'max_price', 'rrp', 'avg_price', 'price_gbp',
  'revenue', 'sales_gbp', 'sales_30', 'units_sold', 'total_amount', 'total_amount_gbp', 'turnover', 'net_sales', 'gross_sales', 'sales_month', 'share_pct', 'share_amount']);
const COL = /(^|_)(account_no|account_number|iban|sort_code|swift_code|card_no|card_number|sale_price|selling_price|list_price|rrp|buy_box_price|total_amount|total_amount_gbp|item_price|sale_amount|payout_amount)$/i;
(async () => { const b = await chromium.launch(); const p = await (await b.newContext({ viewport: { width: 1380, height: 900 } })).newPage(); p.on('dialog', d => d.dismiss());
  const hits = []; let cur = '';
  p.on('response', async r => { const u = r.url(); if (!u.includes('/api/') || r.request().method() !== 'GET' || u.includes('/api/boot')) return; let j; try { j = await r.json(); } catch (e) { return; }
    const path = u.split('/api/')[1].slice(0, 70);
    const walk = (o, d) => { if (!o || typeof o !== 'object' || d > 12) return; for (const [k, v] of Object.entries(o)) {
      if (KEYS.has(k) && v !== null && v !== '' && typeof v !== 'boolean' && typeof v !== 'object') hits.push(`KEY ${cur} ${path} ${k}`);
      if (k === 'name' && typeof v === 'string' && COL.test(v) && ('label' in o)) hits.push(`COLUMN ${cur} ${path} ${v}`);
      if (typeof v === 'object') walk(v, d + 1); } };
    walk(j, 0); });
  await p.goto('http://127.0.0.1:8123/'); await p.fill('#login', login); await p.fill('#password', fs.readFileSync(S + '/pw', 'utf8').trim()); await p.keyboard.press('Enter'); await p.waitForTimeout(4000);
  const boot = await p.evaluate(() => fetch('/api/boot', { headers: { Accept: 'application/json' } }).then(r => r.json()));
  const routes = [...new Set((boot.menu || []).flatMap(s => (s.items || []).map(i => i.route)))];
  console.log(login, 'menu lines', routes.length);
  for (const r of routes) { cur = r; await p.goto('http://127.0.0.1:8123/' + r); await p.waitForTimeout(2000);
    if (r.startsWith('#/list/')) { const ok = await p.evaluate(() => { const tr = document.querySelector('#main table.t tbody tr[data-id]'); if (!tr) return false; tr.click(); return true; }); if (ok) await p.waitForTimeout(1800); } }
  const uniq = [...new Set(hits)]; console.log('hits', uniq.length); uniq.slice(0, 60).forEach(h => console.log(' ', h)); await b.close(); })();
