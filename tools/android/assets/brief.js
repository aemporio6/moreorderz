/* One line about a paper, made ON THE PHONE (owner 26-12 02:20: what is it, what goods, cartons, pieces, amount) – nothing leaves the phone for it.
   The table reading is the tool's own app/Services/PaperRead.php in JavaScript: an amount is said only when the paper itself proves it;
   one that only stands behind its label carries "check"; anything else is left out. tests: PaperReadTest::test_the_phone_reads_like_the_tool and tools/android/check */
(function (root) {
  'use strict';
  const COLS = [['desc', '^product$|^products$|^article|product\\s*name|product title|full description|description of goods|goods details|item name|品名|产品名|货物|名称|^description|^goods$|title'],
    ['sku', 'seller sku|^sku|货号|型号'], ['asin', '^asin'], ['colour', 'colou?r|颜色'],
    ['ctns', '^cartons?$|^ctns?$|^box\\b|(?<!每)箱数|no\\.? of (ctn|carton)|total ctn|total carton|cartons$|^carton qty'],
    ['per', 'units per (master )?carton|qt/ctn|units?\\s*/\\s*carton|pcs\\s*/\\s*ctn|qty\\s*/\\s*ctn|装箱数|每箱|per carton|pcs/carton'],
    ['qty', 'total units|required qty|total qt\\b|t\\.qty|quantity|^qty|数量|^units$|^pcs$|total qty|total pcs|billing weight'],
    ['price', 'unite? price|unit value|单价|^price|^rate$'], ['amount', '^\\W*amount|extend(ed)? price|^total$|total prices?|line total|金额|总价|total amount|total value'],
    ['gw', 'g\\.?w|gross|毛重'], ['nw', 'n\\.?w|net w|净重'], ['dim', 'carton size|dimension|箱规|尺寸|外箱|size'], ['ctnno', '箱号|carton no|ctns? no']].map(([k, r]) => [k, new RegExp(r, 'iu')]);
  const NUM = '-?\\d{1,3}(?:,\\d{3})+(?:\\.\\d+)?|-?\\d+(?:\\.\\d+)?', str = v => typeof v === 'string', len = s => Array.from(s).length;
  const RNUM = new RegExp('^\\s*(?:RMB|USD|GBP|CNY|EUR|HKD|US|HK)?\\s*[$¥￥£€]?\\s*(' + NUM + ')\\s*[$¥￥£€]?\\s*(?:RMB|USD|GBP|CNY|EUR|HKD|元)?\\.?(?:\\s*\\([\\s\\S]*)?\\s*$', 'iu');
  const num = v => { if (typeof v === 'number') return v; if (!str(v)) return null; const m = RNUM.exec(v); return m ? parseFloat(m[1].replace(/,/g, '')) : null; };
  const flat = v => String(v === null || v === undefined ? '' : v).replace(/\s+/gu, ' ').trim(), near = (a, b) => Math.abs(a - b) <= 0.05, cut = (s, n) => Array.from(s).slice(0, n).join(''), has = v => v !== null && v !== undefined;
  const words = r => r.filter(str).join(' ');

  const MON = 'jan feb mar apr may jun jul aug sep oct nov dec'.split(' '), p2 = n => String(n).padStart(2, '0');
  function date(v) {
    v = String(v).replace(/(\d)\s*(?:st|nd|rd|th)\b/giu, '$1').replace(/\s*[,，.\/]+\s*(?=[A-Za-z]{3})|(?<=[A-Za-z]{3})\s*[,，.\/]+\s*/gu, ' '); let d;
    if ((d = /(20\d{2})[-\/.年](\d{1,2})[-\/.月](\d{1,2})/u.exec(v))) return d[1] + '-' + p2(d[2]) + '-' + p2(d[3]);
    if ((d = /(\d{1,2})[-\/. ](\d{1,2}|[A-Za-z]{3,9})[-\/., ]+(20\d{2})/.exec(v))) { let mo = /^\d+$/.test(d[2]) ? +d[2] : MON.indexOf(d[2].slice(0, 3).toLowerCase()) + 1, day = +d[1]; if (mo > 12 && day <= 12) [mo, day] = [day, mo]; if (mo >= 1 && mo <= 12 && day <= 31) return d[3] + '-' + p2(mo) + '-' + p2(day); }
    if ((d = /([A-Za-z]{3,9})\.?\s+(\d{1,2})[\s,.\/]+(20\d{2})/.exec(v))) { const mo = MON.indexOf(d[1].slice(0, 3).toLowerCase()) + 1; if (mo) return d[3] + '-' + p2(mo) + '-' + p2(d[2]); }
    return null;
  }

  function header(g) {
    let best = null; const cand = [];
    g.slice(0, 80).forEach((r, i) => { cand.push([i, r]); if (g[i + 1]) { const n = g[i + 1], m = []; for (let j = 0; j < Math.max(r.length, n.length); j++) m.push(str(n[j]) ? n[j] : str(r[j]) ? r[j] : ''); cand.push([i + 1, m]); } });
    for (const [i, r] of cand) { const m = {}, used = new Set();
      for (const [k, re] of COLS) for (let j = 0; j < r.length; j++) { const c = r[j]; if (!str(c) || len(c) >= 60 || used.has(j)) continue; const t = flat(c);
        if ((k === 'amount' && /weight|kgs?\b|cbm|重|体积/iu.test(t)) || (k === 'price' && /weight|cbm|重|体积/iu.test(t))) continue;
        if (re.test(t)) { m[k] = j; used.add(j); break; } }
      const n = used.size, s = n + (has(m.amount) || has(m.per) ? 2 : 0);
      if ((n >= 3 || (has(m.amount) && has(m.desc))) && (!best || s > best[0])) best = [s, i, m]; }
    return best ? [best[1], best[2]] : null;
  }
  function right(g, re, as, far) {
    for (const r of g) for (let j = 0; j < r.length; j++) { const c = r[j]; if (!str(c) || len(c) >= 90) continue; const t = c.trim(), m = re.exec(t); if (!m) continue;
      const inn = t.slice(m[0].length).replace(/^[ \t:：#]+|[ \t:：#]+$/g, ''); let v; if (inn !== '' && /[:：]/u.test(t) && (v = as(inn)) !== null) return v;
      for (const d of r.slice(j + 1, j + 1 + (far || 5))) { if (!has(d)) continue; if ((v = as(d)) !== null) return v; if (str(d) && len(d) > 1) break; } }
    return null;
  }
  function party(g, re) {
    for (let i = 0; i < Math.min(40, g.length); i++) for (let j = 0; j < g[i].length; j++) { const c = g[i][j]; if (str(c) && len(c) < 70 && re.test(c))
      for (let k = i; k < Math.min(i + 7, g.length); k++) for (let x = Math.max(0, j - 1); x <= j + 1; x++) if (str(g[k][x]) && /^\s*company(\s*name)?\s*[:：]?\s*$/iu.test(g[k][x])) for (const v of g[k].slice(x + 1, x + 5)) if (str(v) && len(v.trim()) > 2) return cut(flat(v), 160); }
    return null;
  }
  const CUR = { RMB: 'CNY', CNH: 'CNY', '￥': 'CNY', '¥': 'CNY', '元': 'CNY', '$': 'USD', 'HK$': 'HKD', '£': 'GBP', '€': 'EUR' };
  function currency(g, till, all) { const top = g.slice(0, till + 3).map(words).join(' '); for (const t of [top, all]) { const m = /\b(RMB|CNY|CNH|USD|GBP|HKD|EUR)\b|HK\$|[￥¥$£€]|元/u.exec(t); if (m) return CUR[m[0]] || m[0]; } return null; }
  function labelled(g, L, m, money, goods, final) {
    if (final !== null && final > 0) { let n = 0; for (const r of g) for (const c of r) { const x = num(c); if (x !== null && near(x, final)) n++; } if (n >= 2) return [final, 'twice']; }
    if (L.length === 1 && L[0].amount && goods === null && money && has(m.amount)) return [L[0].amount, 'only line'];
    if (L.length === 1 && L[0].amount && goods === null && has(m.price)) for (const r of g) { const xs = r.map(num).filter(x => x !== null && x > 1); for (let a = 0; a < xs.length; a++) for (let b = a + 1; b < xs.length; b++) if (Math.abs(xs[a] * xs[b] - L[0].amount) <= 1 && L[0].amount > 20) return [L[0].amount, 'weight x rate']; }
    const signed = new Set(); for (const r of g) for (const c of r) if (str(c)) for (const x of c.matchAll(/(?:HK\$|US\$|[$¥￥£€])\s*(\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?)/gu)) signed.add(parseFloat(x[1].replace(/,/g, '')));
    if (signed.size === 1 && [...signed][0] > 1) for (const r of g) for (const c of r) if (str(c) && /total|amount|合计|总/iu.test(c)) return [[...signed][0], 'only amount'];
    return [null, null];
  }
  function table(g, title) {
    const all = g.map(words).join(' '), head = g.slice(0, 14).map(words).join(' ').toLowerCase(), more = head + ' ' + cut(all, 1500).toLowerCase();
    const kind = /packing\s*list|装箱单/u.test(head) ? 'Packing list' : /shipping\s*way|shipping\s*fee|billing\s*weight|freight/u.test(more) && !/unit price|pro\s*forma/iu.test(head) ? 'Freight invoice' : /pro\s*-?\s*forma|quotation|形式发票|报价/u.test(head) ? 'Proforma invoice (PI)' : /invoice|发票/u.test(head) ? 'Commercial invoice' : /product\s*info|货物信息/u.test(title.toLowerCase() + ' ' + head) ? 'Product information' : null;
    const h = header(g), L = [], m = h ? h[1] : {}; let goods = null, tr = {}, stop = g.length, last = -1;
    if (h) for (let i = h[0] + 1; i < g.length; i++) {
      const r = g[i], txt = flat(words(r)), first = flat(r.find(has)), v = k => has(m[k]) && has(r[m[k]]) ? r[m[k]] : null;
      if (/^(goods\s+)?(sub\s*)?total|^合计|^总计|^grand total/iu.test(first) || /^total|total value|合计|总计/iu.test(txt)) {
        goods = num(v('amount')); for (const k in m) { const x = num(r[m[k]]); if (x !== null) tr[k] = x; }
        if (goods === null && has(m.amount)) { const xs = r.map(num).filter(x => x !== null); goods = xs.length ? xs[xs.length - 1] : null; if (goods === null && g[i + 1]) { const n = g[i + 1].filter(has); if (n.length <= 2) for (const x of n) if (num(x) !== null) { goods = num(x); break; } } }
        stop = i; break; }
      const q = num(v('qty')), p = num(v('price')), a = num(v('amount')), ct = num(v('ctns')), per = num(v('per'));
      if (a === null && q === null && ct === null && per === null) { if (L.length && last === i - 1 && txt !== '' && str(v('desc')) && !r.some(x => typeof x === 'number') && r.filter(has).length === 1 && kind !== 'Packing list') L[L.length - 1].desc = cut(L[L.length - 1].desc + ' ' + flat(v('desc')), 160); continue; }
      last = i; const sumOf = k => L.reduce((s, l) => s + (l[k] || 0), 0), same = Object.entries({ qty: q, amount: a, ctns: ct }).filter(([, x]) => x !== null && x > 0);
      if (L.length >= 2 && txt === '' && same.length && same.every(([k, x]) => Math.abs(x - sumOf(k)) <= 0.05)) { goods = a; tr = Object.fromEntries(same); stop = i; break; }
      let d = flat(v('desc')); if (d === '' || /^[\d.]+$/.test(d)) d = txt; if (kind === 'Packing list' && d === '' && L.length) d = L[L.length - 1].desc;
      let ok = q !== null && p !== null && a !== null ? Math.abs(q * p - a) <= Math.max(0.02, Math.abs(a) * 0.001) : null, fee = false; const prev = L.reduce((s, l) => s + (l.amount || 0), 0);
      if (!ok && p !== null && p > 0 && p < 1 && a) for (const w of [0, ...L.map(l => l.amount || 0)]) if (Math.abs(p * (prev - w) - a) < 0.05) { ok = true; fee = true; break; }
      if (!fee && (q === null || q === 1) && /cost|fee|freight|shipping|费|charge/iu.test(txt)) fee = true;
      L.push({ desc: cut(d, 160), qty: q, rate: p, amount: a !== null ? Math.round(a * 100) / 100 : null, raw: a, ctns: ct, per, ok, fee }); if (L.length >= 1000) break;
    }
    const col = has(m.amount) ? g.map(r => r[m.amount]).filter(has).map(String) : [], money = L.some(l => l.ok) || col.some(c => /[$¥￥£€]|RMB|USD|GBP|CNY|EUR|元/u.test(c)), bad = L.some(l => l.ok === false), sum = L.reduce((s, l) => s + (l.raw || 0), 0);
    let total = null, level = 'NONE'; const final = right(g, /^(total invoice value|grand total|invoice total|total amount (?:due|payable)|amount due)[^:：]*[:：]?/iu, num, 40);
    if (goods !== null && L.length && money && !bad && near(sum, goods)) total = goods;
    if (total !== null && final !== null && !near(final, total)) { let fee = false; for (const r of g.slice(stop + 1)) for (const c of r) { const x = num(c); if (x !== null && near(total + x, final)) fee = true; } total = fee ? final : null; }
    if (total !== null) level = 'SURE'; else { total = labelled(g, L, m, money, goods, final)[0]; if (total !== null) level = 'LIKELY'; }
    const C = L.filter(l => l.ctns !== null), ct = C.reduce((s, l) => s + l.ctns, 0), pc = L.reduce((s, l) => s + (l.fee ? 0 : l.qty !== null ? l.qty : (l.ctns || 0) * (l.per || 0)), 0), tp = has(tr.qty) ? tr.qty : has(tr.per) ? tr.per : null;
    const pack = C.length ? { ctns: ct, pcs: pc, ok: !has(tr.ctns) && tp === null ? null : (!has(tr.ctns) || tr.ctns === ct) && (tp === null || Math.abs(tp - pc) < 0.01) } : null;
    if (kind === 'Packing list' || kind === 'Product information') { total = null; level = 'NONE'; }
    const no = right(g, /^(?:pro\s*forma\s*)?(?:PI|invoice|CI)\s*(?:No\.?|number|#)\s*[:：]?/iu, x => /\d/.test(String(x)) && !/^date|日期/iu.test(String(x)) && len(String(x)) <= 40 ? String(x).trim().replace(/\s*[\r\n]+\s*/g, '') : null);
    let dt = right(g, /^(?:invoice\s*|quotation\s*)?date\s*(?:\([^)]*\))?\s*[:：]?/iu, x => date(x)); if (!dt) out: for (const r of g) for (const c of r) { const x = str(c) && /date\s*(?:\([^)]*\)|（[^）]*）)?\s*[:：]\s*(.{6,30})/iu.exec(flat(c)); if (x && (dt = date(x[1]))) break out; }
    return { kind, no, date: dt, cur: currency(g, h ? h[0] : 12, all), total: total !== null ? Math.round(total * 100) / 100 : null, level, buyer: party(g, /^\s*(?:buyer|bill to)/iu), seller: party(g, /^\s*(?:supplier|seller|from \()/iu), pack, lines: L, weight: has(m.qty) && h && /weight/i.test(words(g[h[0]].filter((x, j) => j === m.qty))), sheet: title };
  }

  const wide = s => { let n = 0; for (const c of s) n += /[\u1100-\u115f\u2e80-\ua4cf\uac00-\ud7a3\uf900-\ufaff\ufe30-\ufe6f\uff00-\uff60\uffe0-\uffe6]/u.test(c) ? 2 : 1; return n; };
  function layout(text) {
    const rows = []; for (let l of text.split(/\r\n|\n|\r|\f/).slice(0, 800)) { if (!l.trim()) continue; l = l.replace(/\t/g, '    '); const cells = []; for (const x of l.matchAll(/\S+(?: \S+)*/gu)) { const s = len(l.slice(0, x.index)); cells.push([x[0], s, s + wide(x[0])]); } rows.push(cells); }
    let best = null; const N = rows.length;
    for (let i = 0; i < N; i++) next: for (let n = 1; n <= 3 && i + n <= N; n++) {
      const cols = []; for (let k = i; k < i + n; k++) for (const [t, a, b] of rows[k]) { if (/^-?[\d,]*\.?\d+$/.test(t)) continue next; let hit = -1, ov = -1; cols.forEach((c, z) => { const o = Math.min(b, c[2]) - Math.max(a, c[1]); if (o > ov) { ov = o; hit = z; } });
        if (hit < 0) cols.push([t, a, b]); else { const c = cols[hit]; c[0] += ' ' + t; c[1] = Math.min(c[1], a); c[2] = Math.max(c[2], b); } }
      cols.sort((a, b) => a[1] - b[1]); if (cols.length < 3) continue; const f = header([cols.map(c => c[0])]); if (!f) continue; let sc = Object.keys(f[1]).length * 10; for (let k = i + 1; k < i + n; k++) sc += rows[k].length >= 3 ? 1 : -1;
      if (!best || sc > best[0]) best = [sc, i, n, cols]; }
    if (!best) return rows.map(c => c.map(x => x[0]));
    const [, i0, n0, cols] = best, g = [], as = t => new RegExp('^(?:' + NUM + ')$').test(t) ? parseFloat(t.replace(/,/g, '')) : t;
    rows.forEach((cells, i) => { if (i < i0) return g.push(cells.map(c => c[0])); if (i === i0) return g.push(cols.map(c => c[0])); if (i < i0 + n0) return;
      const r = Array(cols.length).fill(null); for (const [t, a, b] of cells) { let bz = 0, bd = Infinity; cols.forEach((c, z) => { const d = Math.max(0, Math.max(a, c[1]) - Math.min(b, c[2])) * 100 + Math.abs((a + b) / 2 - (c[1] + c[2]) / 2); if (d < bd) { bd = d; bz = z; } }); r[bz] = r[bz] === null ? as(t) : r[bz] + ' ' + t; } g.push(r); });
    return g;
  }

  const RCP = /payment\s*(booked|successful|confirmation|details)|you\s*transferred|payee\s*receives|交易成功|付款成功|转账成功|回单|贷记业务|bill\s*details|payment\s*summary|transaction\s*details/iu;
  function receipt(text) {
    text = text.replace(/(?<=\p{Script=Han})[ \t]+(?=\p{Script=Han})/gu, ''); if (!RCP.test(text)) return null;
    text = text.replace(/((?:CNY|RMB|USD|GBP|HKD|EUR|[¥￥£$€])\s?\d{1,3}),\s+(\d{3})/gu, '$1,$2').replace(/(\d)\.\s+(\d{2})(?!\d)/gu, '$1.$2'); const unpaid = /\bpay\s*now\b/iu.test(text) && !/payment\s*(successful|booked)/iu.test(text);
    const L = text.split(/\r\n|\n|\r/).filter(l => l.trim()), N = /(?<![\d.,])-?(\d{1,3}(?:,\d{3})+\.\d{2}|\d+\.\d{2})(?!\d)/g, val = l => [...(l || '').matchAll(N)].map(m => parseFloat(m[1].replace(/,/g, ''))); let amt = null, two = false;
    for (const [re, nm] of [[/you\s*send|payee\s*rece[il1]ves/iu, ''], [/^\s*pay\s*in\b/iu, ''], [/(?:transaction|billing)\s*amount/iu, 'T'], [/^\s*amount\b/iu, ''], [/实付|付款金额|订单金额|^\s*金额/iu, 'C']]) { let v = [];
      L.forEach((l, i) => { if (!re.test(l)) return; let x = val(l); if (!x.length && nm === 'T') x = val(L[i + 1]); v.push(...x); });
      if (nm === 'C') L.forEach((l, i) => { if (/交易成功|付款成功/u.test(l.replace(/\s+/gu, ''))) for (let k = i - 1; k >= Math.max(0, i - 2); k--) { const x = val(L[k]); if (x.length) { v = [x[0]]; break; } } });
      if (v.length && new Set(v).size === 1) { amt = v[0]; two = v.length >= 2; break; } }
    if (amt === null) return { kind: 'Payment receipt', total: null, level: 'NONE', cur: null, lines: [], unpaid };
    let cur = null; const f2 = amt.toFixed(2), fc = f2.replace(/\B(?=(\d{3})+(?!\d))/g, ','); for (const l of L) if (l.includes(fc) || l.includes(f2)) { const m = /(?<![A-Z])(?:CNH|CNY|RMB|USD|GBP|EUR|HKD)(?![A-Z])|HK\$|[£€¥￥$]/u.exec(l); if (m) { cur = CUR[m[0]] || m[0]; break; } }
    if (!cur && /交易成功|付款成功|支付宝/u.test(text)) cur = 'CNY'; const fl = text.replace(/\s+/gu, ' '), to = /(?:pay\s*to|beneficiary information\s*name|transferred\s*to|收款方全称)\s*[:：]?\s*(.{3,80}?)(?=\s+(?:account|amount|[\d,]+\.\d{2}|服务|订单)|\s{2}|$)/iu.exec(fl);
    return { kind: 'Payment receipt', total: amt, level: two ? 'SURE' : 'LIKELY', cur, seller: to ? to[1].trim() : null, unpaid, lines: [], pack: null };
  }

  /* the words of a kind: the file's name first, then its text (the tool's SupplierUploads::KINDS, and what the phone sees besides) */
  const KIND = [['Pay slip', /pay ?slip|payslip|工资单/u], ['Proforma invoice (PI)', /proforma|pro forma|形式发票|\bpi\b|quotation|报价/u], ['Commercial invoice', /commercial invoice|商业发票|\binvoice\b|\binv\b|发票/u], ['Packing list', /packing list|packinglist|装箱单|\bpl\b/u], ['Bill of lading / AWB', /bill of lading|提单|\bb\/?l\b|\bawb\b|airway|telex|shipping order/u],
    ['Shipping / booking paper', /\bshipping\b|\bshipment\b|\bbooking\b|\bfreight\b|\bcontainer\b|delivery note|\btracking\b|物流|运单|货运/u], ['Bank statement', /bank statement|statement of account|account statement|对账单/u], ['Payment receipt', /\breceipt\b|remittance|payment advice|\bswift\b|水单|回单/u], ['Test report', /test report|检测报告|inspection|\bqc\b|lab report|质检/u], ['Certificate', /certificate|证书|\bce\b|\bmsds\b|\bsds\b|declaration of conformity|ukca|rohs/u], ['Artwork', /artwork|carton mark|label design|\bdieline|唛头|设计稿/u], ['Contract', /contract|合同|agreement/u], ['Customs paper', /customs|报关|export declaration|c88/u], ['Price list', /price list|catalogue|catalog\b|价格表/u], ['Product information', /product info|specification|spec sheet|货物信息/u]];
  function kindOf(name, text) { for (const h of [name.replace(/\.[a-z0-9]{2,5}$/i, ''), cut(text, 3000)]) { const x = h.toLowerCase().replace(/[_.\-]+/g, ' '); if (!x.trim()) continue; let best = null; for (const [k, re] of KIND) { const m = re.exec(x); if (m && (!best || m.index < best[0])) best = [m.index, k]; } if (best) return best[1]; } return null; }

  const SHORT = { 'Commercial invoice': 'Invoice', 'Proforma invoice (PI)': 'PI / quotation', 'Freight invoice': 'Shipping bill', 'Product information': 'Product info' };
  const money = (c, n) => (c ? c + ' ' : '') + n.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ','), whole = n => String(Math.round(n * 100) / 100).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  const tidy = s => flat(s).replace(/^(?:\d+[.)]?\s+)/, '').replace(/\b(?:B0[A-Z0-9]{8})\b/g, '').replace(/https?:\S+/g, '').replace(/\s{2,}/g, ' ').replace(/^[\s,;:–\-]+|[\s,;:–\-]+$/g, '');
  const short = (s, n) => { const a = Array.from(s); if (a.length <= n) return s; const c = a.slice(0, n).join(''); const k = c.lastIndexOf(' '); return (k > n * 0.6 ? c.slice(0, k) : c).replace(/[\s,;:(–\-]+$/, '') + '…'; };
  /* names of the goods: the biggest line first, the same name in other sizes said once */
  function goods(p) {
    const by = new Map(); for (const l of p.lines) { if (l.fee) continue; const d = tidy(l.desc); if (len(d) < 3 || !/\p{L}{2}/u.test(d) || (d.match(/\p{L}/gu) || []).length < (d.match(/\d/g) || []).length || /\d\s*[*x×]\s*\d+\s*[*x×]\s*\d/i.test(d) && !/\p{L}{4}|\p{Script=Han}{2}/u.test(d.replace(/\p{L}+-\d+/gu, ''))) continue; const key = d.toLowerCase().replace(/[^\p{L}]+/gu, ' ').trim().split(' ').slice(0, 4).join(' '), w = l.amount || (l.qty !== null ? l.qty : (l.ctns || 0) * (l.per || 1)); const o = by.get(key); if (o) o[1] += w; else by.set(key, [d, w]); }
    const a = [...by.values()].sort((x, y) => y[1] - x[1]); if (!a.length) return ''; return short(a[0][0], 64) + (a.length > 1 ? ' + ' + (a.length - 1) + ' more' : '');
  }
  const DULL = /^(page \d|tel|fax|e-?mail|www|http|add(ress)?\b|date|no\.?\b|to\b|from\b|attn|dear\b|vat\b|phone|transaction id|company\b|bank\b|account|website|buyer|supplier|seller|consignee|messrs)/i, HEADS = /ctns|carton size|cartons|g\.?w|unit price|q(?:uanti)?ty|amount|箱|数量|单价|colou?r|dimension/giu;
  function firstWords(text, name, not) { const nm = name.toLowerCase(), no = (not || '').toLowerCase().slice(0, 14); for (const l of text.split(/\r\n|\n|\r|\f/).slice(0, 60)) { const t = flat(l.replace(/^## .*/, '')); if (len(t) < 6 || !/\p{L}{3}/u.test(t) && !/\p{Script=Han}{3}/u.test(t) || DULL.test(t) || (t.match(HEADS) || []).length > 2 || nm.includes(t.toLowerCase()) || no && t.toLowerCase().includes(no) || /^(?:pro\s?forma |commercial |tax )?(?:invoice|packing list|quotation|receipt|pay ?slip|statement)(?:\s*\(.*\))?$/i.test(t)) continue; return short(t, 70); } return ''; }
  const who1 = s => { s = flat(s).replace(/^(?:quotation|invoice|offer)?\s*from\s*[:：]?\s*/i, ''); const lat = s.replace(/\p{Script=Han}+/gu, ' ').trim(); return /[A-Za-z]{3,}.*[A-Za-z]{3,}/.test(lat) ? flat(lat) : s; };
  function sellerName(text) { const m = /(?:seller|supplier|exporter|shipper|vendor|beneficiary|卖方|供应商)\s*[:：]\s*([^\n]{4,80})/iu.exec(text); if (m) return m[1].replace(/\s{2,}.*$/u, '').trim(); for (const l of text.split('\n').slice(0, 40)) { if (/^\s*(?:buyer|bill to|to\b|messrs|consignee|买方|客户)/iu.test(l)) continue; const x = /^\s*(.{3,60}?(?:Co\.,?\s*Ltd\.?|Limited|LTD\.?|有限公司))/iu.exec(l); if (x) return flat(x[1]); } return ''; }
  function shipping(text) { const f = text.replace(/\s+/gu, ' '), o = [], a = /(\d{1,5})\s*(?:ctns?|cartons?|boxes|箱)\b/iu.exec(f) || /(?:total\s*)?(?:ctns?|cartons?|箱数|件数)\s*[:：]\s*(\d{1,5})\b/iu.exec(f), b = /(\d{1,4}(?:\.\d{1,3})?)\s*(?:cbm|m³|立方)/iu.exec(f), c = /(\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d{2,6}(?:\.\d+)?)\s*kgs?\b/iu.exec(f), k = /\b([A-Z]{4}\d{7})\b/.exec(f); if (a) o.push(whole(+a[1]) + (+a[1] === 1 ? ' carton' : ' cartons')); if (c) o.push(c[1] + ' kg'); if (b) o.push(b[1] + ' CBM'); if (k) o.push('container ' + k[1]); return o; }

  /** {name, text, sheets:[[title, grid]…]} → {line: what it is and of what, facts: amount · cartons · pieces · seller, look: the first words} */
  function brief(x) {
    const name = x.name || '', sheets = x.sheets || null; let text = x.text || '', p = null;
    if (sheets) { let best = null; for (const [t, g] of sheets) { const o = table(g, t); if (!o.lines.length && o.total === null) continue; const sc = (o.level === 'SURE' ? 1000 : 0) + (o.total !== null ? 500 : 0) + (o.kind ? 300 : 0) + Math.min(200, o.lines.length); if (!best || sc > best[0]) best = [sc, o]; } p = best && best[1].kind ? best[1] : null;
      text = sheets.map(([t, g]) => '## ' + t + '\n' + g.slice(0, 200).map(r => r.filter(has).join('  ')).join('\n')).join('\n'); }
    else if (text.trim()) { p = receipt(text); if (!p) { const g = layout(text), o = g.length ? table(g, '') : null; p = o && o.kind && (o.lines.length || o.total !== null) ? o : null; } }
    const facts = [], by = kindOf(name, text), rows = sheets && !p ? Math.max(...sheets.map(s => s[1].length)) : 0; let kind = p ? (p.kind === 'Commercial invoice' && by && /^(Proforma|Packing)/.test(by) && kindOf(name, '') === by ? by : p.kind) : by, what = p ? goods(p) : '', who = p && p.seller || ''; const unsure = !!sheets && sheets.some(s => s[1].some(r => r.includes(UNKNOWN))), rcpt = p && p.kind === 'Payment receipt';
    if (p) { if (p.total !== null && !p.unpaid) facts.push(money(p.cur, p.total) + (p.level === 'SURE' && !unsure ? '' : ' (check)')); else if (p.unpaid && p.total !== null) facts.push(money(p.cur, p.total) + ' – not paid yet');
      const k = p.pack; if (k && k.ok === false) facts.push('its cartons do not add up'); else if (k) { if (k.ctns > 0) facts.push(whole(k.ctns) + (k.ctns === 1 ? ' carton' : ' cartons')); if (k.pcs > 0 && !p.weight) facts.push(whole(k.pcs) + ' pcs'); } else if (!k && !p.weight) { const q = p.lines.reduce((s, l) => s + (l.fee || l.qty === null ? 0 : l.qty), 0); if (q > 0 && p.lines.some(l => l.ok && !l.fee)) facts.push(whole(q) + ' pcs'); }
      if (p.kind === 'Freight invoice' && !(k && k.ctns)) facts.push(...shipping(text)); }
    else if (kind && /Shipping|lading|Customs/.test(kind)) facts.push(...shipping(text));
    if (!who && kind && text) who = sellerName(text); who = who1(who); if (who && !(p && p.buyer === who) && !(what && who.toLowerCase() === what.toLowerCase())) facts.push((rcpt ? 'to ' : '') + short(who, 40)); if (p && p.no) facts.push('No. ' + short(p.no, 24));
    if (!what && !rcpt && !(sheets && p && p.lines.length)) { what = firstWords(text, name, who); if (what && kind) what = '“' + what + '”'; } if (!kind && rows > 1) kind = 'Table, ' + rows + ' rows'; if (!kind && !text.trim()) return { line: '', facts: '', look: '' };
    return { line: [kind ? SHORT[kind] || kind : 'Paper', what].filter(Boolean).join(' · '), facts: facts.join(' · '), look: cut(text.split('\n').map(l => l.replace(/\s+$/, '')).filter(l => l.trim() && !/^## /.test(l)).map(flat).join('\n'), 900) };
  }

  /* Excel (.xlsx): its own XML, taken out of the zip by the phone */
  const ent = s => s.replace(/&(lt|gt|amp|quot|apos|#\d+|#x[0-9a-f]+);/gi, (m, e) => ({ lt: '<', gt: '>', amp: '&', quot: '"', apos: "'" })[e] || String.fromCodePoint(/^#x/i.test(e) ? parseInt(e.slice(2), 16) : +e.slice(1))), att = (t, n) => { const m = new RegExp('(?:^|\\s)' + n + '="([^"]*)"').exec(t); return m ? ent(m[1]) : null; };
  const texts = x => { let s = ''; x = x.replace(/<rPh\b[\s\S]*?<\/rPh>/g, ''); for (const m of x.matchAll(/<(?:\w+:)?t(?:\s[^>]*)?>([\s\S]*?)<\/(?:\w+:)?t>/g)) s += ent(m[1]); return s; }, isDate = f => !!f && /[ymdh]/i.test(f.replace(/"[^"]*"|\\.|\[[^\]]*\]/g, '')) && !/^general$/i.test(f), BUILT = { 14: 1, 15: 1, 16: 1, 17: 1, 18: 1, 19: 1, 20: 1, 21: 1, 22: 1, 27: 1, 30: 1, 31: 1, 36: 1, 50: 1, 57: 1, 58: 1 };
  const serial = (v, d1904) => { const d = new Date(Date.UTC(1899, 11, 30) + Math.round((v + (d1904 ? 1462 : 0)) * 86400000)); return d.toISOString().slice(0, 10); }, trimG = g => { while (g.length && !g[g.length - 1].some(has)) g.pop(); return g; };
  function xlsx(xml) {
    const wb = xml('xl/workbook.xml') || '', rel = {}; for (const m of (xml('xl/_rels/workbook.xml.rels') || '').matchAll(/<Relationship\b([^>]*)>/g)) rel[att(m[1], 'Id')] = att(m[1], 'Target'); const d1904 = /date1904="(1|true)"/.test(wb);
    const ss = []; for (const m of (xml('xl/sharedStrings.xml') || '').matchAll(/<(?:x:)?si\b[^>]*?(?:\/>|>([\s\S]*?)<\/(?:x:)?si>)/g)) ss.push(texts(m[1] || '')); const st = xml('xl/styles.xml') || '', fm = {}; for (const m of st.matchAll(/<(?:x:)?numFmt\b([^>]*)>/g)) fm[att(m[1], 'numFmtId')] = att(m[1], 'formatCode');
    const xf = [], cx = /<(?:x:)?cellXfs\b[\s\S]*?<\/(?:x:)?cellXfs>/.exec(st); if (cx) for (const m of cx[0].matchAll(/<(?:x:)?xf\b([^>]*)>/g)) { const id = +(att(m[1], 'numFmtId') || 0); xf.push(fm[id] ? isDate(fm[id]) : !!BUILT[id]); }
    const out = []; for (const m of wb.matchAll(/<(?:x:)?sheet\b([^>]*)>/g)) { if (/hidden/i.test(att(m[1], 'state') || '')) continue; let t = rel[att(m[1], 'r:id')] || rel[(/:id="([^"]*)"/.exec(m[1]) || [])[1]]; if (!t) continue; t = t[0] === '/' ? t.slice(1) : 'xl/' + t; const x = xml(t); if (!x) continue; const g = [];
      let ri = 0; for (const r of x.matchAll(/<(?:x:)?row\b([^>]*?)(?:\/>|>([\s\S]*?)<\/(?:x:)?row>)/g)) { ri = +(att(r[1], 'r') || ri + 1); if (ri > 1200) break; const row = []; let ci = -1;
        for (const c of (r[2] || '').matchAll(/<(?:x:)?c\b([^>]*?)(?:\/>|>([\s\S]*?)<\/(?:x:)?c>)/g)) { const ref = att(c[1], 'r'); if (ref) { ci = 0; for (const ch of ref.replace(/\d+/g, '')) ci = ci * 26 + ch.charCodeAt(0) - 64; ci--; } else ci++; if (ci > 39) continue; const ty = att(c[1], 't'), vm = /<(?:x:)?v\b[^>]*>([\s\S]*?)<\/(?:x:)?v>/.exec(c[2] || ''); let v = null;
          if (ty === 's') v = vm ? ss[+vm[1]] : null; else if (ty === 'inlineStr') v = texts(c[2] || ''); else if (ty === 'str' || ty === 'e') v = vm ? ent(vm[1]) : null; else if (ty === 'b') v = vm ? (vm[1] === '1' ? 'TRUE' : 'FALSE') : null; else if (ty === 'd') v = vm ? vm[1].slice(0, 10) : null; else if (vm) { v = parseFloat(vm[1]); if (isNaN(v)) v = null; else if (v > 20000 && xf[+(att(c[1], 's') || 0)]) v = serial(v, d1904); }
          while (row.length < ci) row.push(null); row[ci] = str(v) && !v.trim() ? null : v; }
        while (g.length < ri - 1) g.push([]); g[ri - 1] = row; }
      if (trimG(g).length) out.push([att(m[1], 'name') || '', g]); }
    return out;
  }
  /* the old Excel (.xls): an OLE file with BIFF8 records */
  const UNKNOWN = '(formula)';      // the program that saved it left the answer out: never a sure total
  function xls(b) {
    const D = new DataView(b.buffer, b.byteOffset, b.byteLength), u16 = o => D.getUint16(o, true), u32 = o => D.getUint32(o, true); if (b.length < 1024 || u32(0) !== 0xE011CFD0) return [];
    const S = 1 << u16(30), at = s => (s + 1) * S, END = 0xFFFFFFFA, fat = [], dif = []; for (let i = 0; i < 109; i++) dif.push(u32(76 + i * 4)); let ds = u32(68); for (let n = u32(72); n > 0 && ds < END && at(ds) + S <= b.length; n--) { for (let i = 0; i < S / 4 - 1; i++) dif.push(u32(at(ds) + i * 4)); ds = u32(at(ds) + S - 4); }
    for (const s of dif) if (s < END && at(s) + S <= b.length) for (let i = 0; i < S / 4; i++) fat.push(u32(at(s) + i * 4));
    const chain = (s, tab, size, src, off) => { const o = [], seen = new Set(); while (s < END && !seen.has(s)) { seen.add(s); const p = off(s); if (p >= src.length) break; o.push(src.subarray(p, p + size)); s = tab[s]; if (s === undefined) break; } const r = new Uint8Array(o.reduce((n, x) => n + x.length, 0)); let k = 0; for (const x of o) { r.set(x, k); k += x.length; } return r; };
    const dir = chain(u32(48), fat, S, b, at), dv = new DataView(dir.buffer); let ent0 = null, root0 = null; for (let o = 0; o + 128 <= dir.length; o += 128) { const n = dv.getUint16(o + 64, true); let nm = ''; for (let i = 0; i < n - 2 && i < 64; i += 2) nm += String.fromCharCode(dv.getUint16(o + i, true)); const e = { s: dv.getUint32(o + 116, true), z: dv.getUint32(o + 120, true) }; if (dir[o + 66] === 5) root0 = e; else if (/^(workbook|book)$/i.test(nm) && !ent0) ent0 = e; }
    if (!ent0) return []; let w; if (ent0.z < u32(56) && root0) { const mini = chain(root0.s, fat, S, b, at), mf = chain(u32(60), fat, S, b, at), mv = new DataView(mf.buffer), mt = []; for (let i = 0; i + 4 <= mf.length; i += 4) mt.push(mv.getUint32(i, true)); w = chain(ent0.s, mt, 64, mini, s => s * 64); } else w = chain(ent0.s, fat, S, b, at); w = w.subarray(0, ent0.z);
    const W = new DataView(w.buffer, w.byteOffset, w.length), R = []; for (let o = 0; o + 4 <= w.length;) { const t = W.getUint16(o, true), n = W.getUint16(o + 2, true); if (o + 4 + n > w.length) break; R.push([t, o + 4, n]); o += 4 + n; }
    if (!R.length || R[0][0] !== 0x809 || W.getUint16(R[0][1], true) !== 0x600 || R.some(r => r[0] === 0x2F)) return [];      // an older kind or a locked one
    const ss = [], fm = {}, xf = [], sheets = []; let d1904 = false; const uni = (o, n, hi) => { let s = ''; for (let i = 0; i < n; i++) s += String.fromCharCode(hi ? W.getUint16(o + i * 2, true) : w[o + i]); return s; };
    for (let i = 0; i < R.length; i++) { const [t, o, n] = R[i]; if (t === 0x0A) break;
      if (t === 0x22) d1904 = W.getUint16(o, true) === 1; else if (t === 0x41E) fm[W.getUint16(o, true)] = uni(o + 5, W.getUint16(o + 2, true), w[o + 4] & 1); else if (t === 0xE0) { const f = W.getUint16(o + 2, true); xf.push(f); } else if (t === 0x85) { const hid = w[o + 4] & 3, ty = w[o + 5]; if (!hid && !ty) sheets.push([uni(o + 8, w[o + 6], w[o + 7] & 1), W.getUint32(o, true)]); }
      else if (t === 0xFC) { const seg = [[o + 8, o + n]]; let j = i + 1; while (R[j] && R[j][0] === 0x3C) { seg.push([R[j][1], R[j][1] + R[j][2]]); j++; } let k = 0, p = seg[0][0]; const total = W.getUint32(o + 4, true), room = () => { while (k < seg.length && p >= seg[k][1]) { k++; if (k < seg.length) p = seg[k][0]; } return k < seg.length; }, skip = n => { while (n > 0 && room()) { const c = Math.min(n, seg[k][1] - p); p += c; n -= c; } };
        for (let q = 0; q < total && room(); q++) { let c = W.getUint16(p, true), fl = w[p + 2], runs = 0, ext = 0, s = ''; p += 3; if (fl & 8) { runs = W.getUint16(p, true); p += 2; } if (fl & 4) { ext = W.getUint32(p, true); p += 4; } let hi = fl & 1; while (c > 0) { if (p >= seg[k][1]) { k++; if (k >= seg.length) break; p = seg[k][0]; hi = w[p] & 1; p++; } const m = Math.min(c, Math.floor((seg[k][1] - p) / (hi ? 2 : 1))); if (m <= 0) { p = seg[k][1]; continue; } s += uni(p, m, hi); p += m * (hi ? 2 : 1); c -= m; } skip(runs * 4 + ext); ss.push(s); } } }
    const idx = new Map(R.map((r, i) => [r[1] - 4, i])), dt = x => { const f = xf[x]; return fm[f] ? isDate(fm[f]) : !!BUILT[f]; }, rk = v => { let x; if (v & 2) x = v >> 2; else { const t = new DataView(new ArrayBuffer(8)); t.setUint32(4, v & 0xFFFFFFFC, true); x = t.getFloat64(0, true); } return v & 1 ? x / 100 : x; }, out = [];
    for (const [title, pos] of sheets) { const g = [], put = (r, c, v, x) => { if (r >= 1200 || c > 39) return; if (typeof v === 'number') { if (isNaN(v)) return; if (v > 20000 && dt(x)) v = serial(v, d1904); } if (str(v) && !v.trim()) return; while (g.length <= r) g.push([]); while (g[r].length < c) g[r].push(null); g[r][c] = v; }; let wait = null;
      for (let i = (idx.get(pos) || 0) + 1, deep = 0; i > 0 && i < R.length; i++) { const [t, o, n] = R[i]; if (t === 0x809) { deep++; continue; } if (t === 0x0A) { if (!deep) break; deep--; continue; } if (deep) continue; const r = n >= 6 ? W.getUint16(o, true) : 0, c = n >= 6 ? W.getUint16(o + 2, true) : 0, x = n >= 6 ? W.getUint16(o + 4, true) : 0;
        if (t === 0xFD) put(r, c, ss[W.getUint32(o + 6, true)], x); else if (t === 0x203) put(r, c, W.getFloat64(o + 6, true), x); else if (t === 0x27E) put(r, c, rk(W.getInt32(o + 6, true)), x); else if (t === 0xBD) for (let k = 0; k < (n - 6) / 6; k++) put(r, c + k, rk(W.getInt32(o + 6 + k * 6, true)), W.getUint16(o + 4 + k * 6, true)); else if (t === 0x204) put(r, c, uni(o + 9, W.getUint16(o + 6, true), w[o + 8] & 1), x);
        else if (t === 0x06) { if (W.getUint16(o + 12, true) === 0xFFFF) wait = w[o + 6] === 0 ? [r, c, x] : null; else { const f = W.getFloat64(o + 6, true); put(r, c, f === 0 && ((W.getUint16(o + 14, true) & 3) || w[o + 22] === 0x17) ? UNKNOWN : f, x); } } else if (t === 0x207 && wait) { put(wait[0], wait[1], uni(o + 3, W.getUint16(o, true), w[o + 2] & 1), wait[2]); wait = null; } }
      for (const r of g) for (let c = 0; c < r.length; c++) if (r[c] === undefined) r[c] = null; if (trimG(g).length) out.push([title, g]); }
    return out;
  }
  const docx = x => ent(x.replace(/<\/w:p>|<w:br\/>/g, '\n').replace(/<w:tab\/>|<\/w:tc>/g, '    ').replace(/<[^>]+>/g, '')).trim();
  function csv(b) { let t; try { t = new TextDecoder(b[0] === 255 && b[1] === 254 ? 'utf-16le' : 'utf-8', { fatal: true }).decode(b); } catch (e) { try { t = new TextDecoder('gb18030').decode(b); } catch (x) { t = new TextDecoder('windows-1252').decode(b); } } const first = t.split('\n')[0] || '', sep = ['\t', ';', ','].sort((a, c) => first.split(c).length - first.split(a).length)[0], g = []; let row = [], f = '', q = false;
    for (let i = 0; i < t.length && g.length < 1200; i++) { const c = t[i]; if (q) { if (c === '"') { if (t[i + 1] === '"') { f += '"'; i++; } else q = false; } else f += c; } else if (c === '"') q = true; else if (c === sep || c === '\n') { row.push(f); f = ''; if (c === '\n') { g.push(row); row = []; } } else if (c !== '\r') f += c; } if (f || row.length) { row.push(f); g.push(row); }
    return [['', trimG(g.map(r => r.slice(0, 40).map(v => !v.trim() ? null : /^-?\d+(\.\d+)?$/.test(v.trim()) && v.trim().length < 12 ? parseFloat(v) : v)))]]; }
  /* the words of a PDF page laid out in columns – the tool's own way (app.js pdfLayout) */
  function pdfLayout(items) {
    const it = items.filter(i => i.str && i.str.trim()).map(i => ({ s: i.str.replace(/\s+/g, ' '), x: i.transform[4], y: i.transform[5], w: i.width || 0, h: Math.abs(i.transform[3]) || Math.abs(i.transform[0]) || i.height || 8 })); if (!it.length) return '';
    const ws = it.filter(i => i.w > 0 && /^[\x20-\x7e]+$/.test(i.s)).map(i => i.w / i.s.length).sort((a, b) => a - b), cw = ws.length ? ws[Math.floor(ws.length / 2)] : 5, x0 = Math.min(...it.map(i => i.x)); it.sort((a, b) => b.y - a.y || a.x - b.x); const rows = [];
    it.forEach(i => { const r = rows[rows.length - 1]; if (r && Math.abs(r.y - i.y) <= Math.max(2, Math.min(r.h, i.h) * 0.45)) r.c.push(i); else rows.push({ y: i.y, h: i.h, c: [i] }); });
    return rows.map(r => { let l = '', end = null; r.c.sort((a, b) => a.x - b.x).forEach(i => { const col = Math.round((i.x - x0) / cw), gap = end === null ? 0 : i.x - end; if (end === null) l = ' '.repeat(Math.max(0, col)); else if (gap > cw * 1.6) l = l.trimEnd() + ' '.repeat(Math.max(2, col - l.trimEnd().length)); else if (gap > cw * 0.25 && !l.endsWith(' ')) l += ' '; l += i.s; end = i.x + i.w; }); return l.trimEnd(); }).join('\n');
  }
  async function pdf(data, lib, cmaps) { const doc = await lib.getDocument({ data, isEvalSupported: false, disableFontFace: true, useSystemFonts: false, CMapReaderFactory: cmaps, cMapUrl: 'cmaps/', cMapPacked: true, stopAtErrors: false, verbosity: 0 }).promise; let out = ''; for (let i = 1; i <= Math.min(doc.numPages, 4); i++) { const c = await (await doc.getPage(i)).getTextContent(); out += pdfLayout(c.items) + '\n\n'; } await doc.destroy(); return out; }
  root.MoBrief = { brief, table, layout, receipt, xlsx, xls, docx, csv, pdf, date, num };
})(typeof window === 'undefined' ? globalThis : window);
