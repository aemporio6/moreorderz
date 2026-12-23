/* MoreOrderz – Partner capital by ventures (owner 20-12, claude/PARTNER_CAPITAL_DESIGN.md).
   One pool and ventures inside it; turnover is not capital – only money in / out and profit / loss change it; a month's profit is shared by capital × days
   (whose money ran from which date counts by itself) or by fixed %; a partner joining a venture brings a share of his pool capital. Every figure shows its source. */
(window.MO.mods = window.MO.mods || {}).partnercapital = function (core) {
  const { $, $$, esc, api, busy, toast, modal } = core;
  const P = n => { const v = (Number(n) || 0) / 100; return (v < 0 ? '−£' : '£') + Math.abs(v).toLocaleString('en-GB', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
  const TABS = [['overview', 'Overview'], ['where', 'Where it is now'], ['people', 'People & expenses'], ['ventures', 'Ventures & partners'], ['money', 'Money & profit lines'], ['cash', 'Pool cash'], ['statement', 'Capital statement'], ['vat', 'VAT by quarter'], ['products', 'Products: whose stock'], ['audit', 'Partner Audit 2026 figures']];
  const KIND_HELP = { OPEN: 'What he had in it at the start (e.g. 31 Dec 2025).', IN: 'Money he put in – e.g. when the pool\'s cash ran out and his money paid the buying. From this date his share grows.', OUT: 'Money he took out (or paid back to him at exit). His capital and share go down from this date.',
    PROFIT: 'The month\'s profit (minus = loss) of this venture. It is shared by capital × days, or by the fixed %.', JOIN: 'He joins this venture with this % of his capital in the pool above it – that part leaves the pool and enters here.', LEAVE: 'He leaves this venture – this % of his capital here goes back to the pool.' };
  let PAPER = null;      // owner 20-12 01:44: a paper from the document desk fills the form; the line keeps it
  const pb = () => PAPER ? { paper_id: PAPER.id } : {};
  const setv = (ov, map, pre) => Object.entries(map).forEach(([k, id]) => { if (pre[k] !== undefined && pre[k] !== null && $(id, ov)) $(id, ov).value = pre[k]; });
  const paperLink = id => id ? ` <a href="/api/intake/${id}/file" target="_blank" title="Open the paper it was read from">📄</a>` : '';
  const pOpts = (sel, pre = '') => { const g = (on, l) => { const xs = D.partners.filter(x => !!x.is_partner === on); return xs.length ? `<optgroup label="${l}">${xs.map(x => `<option value="${x.id}" ${x.id === sel ? 'selected' : ''}>${pre}${esc(x.name)}</option>`).join('')}</optgroup>` : ''; }; return g(true, '⭐ Partners') + g(false, 'Everyone else'); };
  const newP = id => D.can_edit ? ` <button type="button" class="btn sm" data-newp="${id}" title="A partner not in the tool yet">+ New partner</button>` : '';
  const wireNewP = ov => $$('[data-newp]', ov).forEach(b => b.onclick = () => core.miniForm('New partner', 'His full name – he is made as a person and comes in every list.', [{ name: 'name', label: 'Full name', required: true }], async v => {
    const r = await api('partner-capital/party', { method: 'POST', body: v }); if (!D.partners.find(x => x.id === r.id)) D.partners.unshift({ id: r.id, name: r.name || v.name, is_partner: true });
    const sel = $('#' + b.dataset.newp, ov); if (sel && sel.tagName === 'SELECT') { sel.insertAdjacentHTML('beforeend', `<option value="${r.id}">${esc(r.name || v.name)}</option>`); sel.value = r.id; }
    else { const box = $(`[data-multi="${b.dataset.newp}"]`, ov); if (box) box.insertAdjacentHTML('beforeend', `<label class="small" style="display:flex;gap:6px;align-items:center;padding:2px 0" data-row><input type="checkbox" value="${r.id}" checked> ${esc(r.name || v.name)}</label>`); }
    return r; }, 'Make'));
  let SC = 0;      // 0 = Actual · 1 = What-if (lines on top of Actual, never mixed into it)
  let T = 'overview', F = { venture: '', partner: '', from: '', to: '', kind: '', source: '' }, D = null;
  const srcChip = (s, d) => { const x = d.sources[s] || [s, '#888']; return `<span class="chip" title="${esc(x[0])}" style="border-color:${x[1]}66;color:${x[1]};background:${x[1]}14">● ${esc(x[0])}</span>`; };
  const vName = id => (D.ventures.find(v => v.id === +id) || {}).name || '#' + id;
  const vColor = v => v.color || ['#1f6fb2', '#1e8449', '#b7950b', '#6c3483', '#d35400', '#117a65', '#922b21'][v.id % 7];

  async function page() {
    const h = new URLSearchParams(location.hash.split('?')[1] || ''); if (h.get('tab')) T = h.get('tab');
    busy(true); try { D = await api('partner-capital' + (SC ? '?scenario=' + SC : '')); } catch (e) { busy(false); $('#main').innerHTML = `<div class="card"><div class="empty">${esc(e.message)}</div></div>`; return; } busy(false);
    $('#main').innerHTML = `<div class="page-head"><div><h1>Partner capital</h1><div class="sub">One pool and the ventures inside it. <b>Turnover is not capital</b> – the same money goes round; capital changes only by money put in or taken out and by profit or loss. A month's profit is shared by <b>capital × days</b> (so whose money ran from which date counts by itself) or by a fixed %. Every figure shows where it comes from.</div></div>
      <div class="actions">${D.can_edit ? '<label class="btn" title="A report, screenshot, invoice or bank statement – it opens on the document desk with the boxes filled; you can also drop or paste it anywhere on this page">📎 Bring a paper<input type="file" id="pcPaper" multiple hidden></label> ' : ''}<span class="seg" style="display:inline-flex" title="What-if: try lines (a partner joins, more money, another profit) without touching the real figures"><button class="btn sm ${SC ? '' : 'primary'}" data-sc="0">Actual</button><button class="btn sm ${SC ? 'primary' : ''}" data-sc="1">🧪 What-if</button></span> <button class="btn" id="pcPrint">🖨 Print</button>${D.can_edit ? ' <button class="btn primary" id="pcAdd">+ Add</button>' : ''}</div></div>
      <div class="card" style="padding:8px 12px;display:flex;gap:6px;flex-wrap:wrap">${TABS.map(([k, l]) => `<button class="btn sm ${T === k ? 'primary' : ''}" data-t="${k}">${l}</button>`).join('')}</div>
      <div id="pcBody"></div>`;
    $$('#main [data-t]').forEach(b => b.onclick = () => { T = b.dataset.t; history.replaceState(null, '', '#/partner-capital?tab=' + T); page(); });
    if ($('#pcAdd')) $('#pcAdd').onclick = () => { const m = modal('Add', 'What do you want to add?', `<div style="display:grid;gap:8px">${[['venture', '🏢 A venture or pool', 'e.g. Vartleaves (pool), TikTok inside it, Amazon beside it'], ['member', '👥 Partners to a venture', 'with their fixed % or the share of their pool capital they bring'], ['event', '💷 Money or profit line', 'opening capital, money in / out, a month\'s profit, a join'], ['product', '📦 A product: whose stock', 'partnership or an owner\'s, and how it counts when sold'], ['shared', '🧾 A shared cost', 'one bill for many ventures – split by sales, units, equally or your %']].map(([k, t, s]) => `<button class="btn" data-a="${k}" style="text-align:left;padding:10px"><b>${t}</b><div class="small muted">${s}</div></button>`).join('')}</div>`, '');
      $$('[data-a]', m.ov).forEach(b => b.onclick = () => { m.close(); ({ venture: () => formVenture(), member: () => formMember(), event: () => formEvent(), product: () => formProduct(), shared: () => formShared() })[b.dataset.a](); }); };
    ({ overview, where, people, ventures, money, cash, statement, vat, products, audit })[T]();
    $('#pcPrint').onclick = printAsk;
    $$('#main [data-sc]').forEach(b => b.onclick = () => { SC = +b.dataset.sc; page(); });
    if (SC && D.compare) { $('#pcBody').insertAdjacentHTML('afterbegin', `<div class="card" style="margin-top:10px;border-left:6px solid #6c3483;background:#6c34830d"><div class="card-h" style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap"><h3>🧪 What-if – ${D.compare.lines} line(s) on top of Actual</h3>
      ${D.can_edit ? '<span><button class="btn sm" id="wiClr">Clear the What-if</button></span>' : ''}</div><div class="card-b small muted">Every figure on this page now includes the What-if lines. Lines you add now go into the What-if only. The real figures are untouched – switch back to Actual any time.</div>
      <div class="tbl-wrap"><table class="t"><thead><tr><th>Partner</th><th class="num">Actual</th><th class="num">What-if</th><th class="num">Difference</th></tr></thead><tbody>${D.compare.rows.map(r => `<tr><td>${esc(r.name)}</td><td class="num">${P(r.actual)}</td><td class="num">${P(r.whatif)}</td><td class="num" style="color:${r.diff < 0 ? '#c0392b' : r.diff > 0 ? '#1e8449' : ''}"><b>${r.diff ? (r.diff > 0 ? '+' : '') + P(r.diff) : '–'}</b></td></tr>`).join('')}</tbody></table></div></div>`);
      if ($('#wiClr')) $('#wiClr').onclick = async () => { try { toast((await api('partner-capital/what-if/clear', { method: 'POST', body: { scenario: SC } })).message); page(); } catch (e) { toast(e.message, 'err'); } }; }
    if ($('#pcPaper')) $('#pcPaper').onchange = e => { const fs = [...e.target.files]; e.target.value = ''; if (fs.length) core.deskUpload(fs); };
    if (D.can_edit && !page.wired) { page.wired = true;      // drop or paste a paper anywhere on this page → the document desk
      const here = () => location.hash.startsWith('#/partner-capital') && !document.querySelector('.overlay, .modal-ov');
      document.addEventListener('dragover', e => { if (here() && e.dataTransfer && [...e.dataTransfer.types].includes('Files')) e.preventDefault(); });
      document.addEventListener('drop', e => { if (!here()) return; const fs = [...((e.dataTransfer || {}).files || [])]; if (fs.length) { e.preventDefault(); core.deskUpload(fs); } });
      document.addEventListener('paste', e => { if (!here() || /INPUT|TEXTAREA/.test((document.activeElement || {}).tagName || '')) return; const fs = [...((e.clipboardData || {}).files || [])]; if (fs.length) { e.preventDefault(); core.deskUpload(fs.map(f => new File([f], 'screenshot ' + new Date().toISOString().slice(0, 16).replace('T', ' ') + '.png', { type: f.type }))); } }); }
    if (window.MO.pcPaper) { const x = window.MO.pcPaper; window.MO.pcPaper = null; PAPER = { id: x.id }; const pre = x.preset || {};
      ({ cash: () => formCash(pre.venture_id || ((D.cash || [])[0] || {}).venture_id, pre), event: () => formEvent(pre), owner: () => formOwnerSale(pre) })[x.do](); }
  }

  // ---------- overview ----------
  function overview() {
    const legend = Object.entries(D.sources).map(([k]) => srcChip(k, D)).join(' ');
    setTimeout(() => {
      if ($('#pcChecks')) $('#pcChecks').onclick = () => modal('Checks – to the penny', 'Each total is worked out a second way, from the statement lines. A ❌ shows the difference.', `<div class="tbl-wrap"><table class="t"><thead><tr><th>Check</th><th class="num">Worked out</th><th class="num">Second way</th><th>Result</th></tr></thead><tbody>${D.proofs.map(p => `<tr><td>${esc(p.check)}</td><td class="num">${P(p.a)}</td><td class="num">${P(p.b)}</td><td>${p.ok ? '✅' : '❌ ' + P(p.a - p.b)}</td></tr>`).join('')}</tbody></table></div>`, '');
      if ($('#pcConf')) $('#pcConf').onclick = () => modal('Where the money comes from', 'Every £ on the money lines (taken-out lines left out), by its proof. Reports, invoices and bank lines count as "straight from reports".', `<div class="tbl-wrap"><table class="t"><thead><tr><th>Source</th><th class="num">Lines</th><th class="num">£</th><th class="num">Share</th></tr></thead><tbody>${D.confidence.by.map(b => `<tr><td><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:${b.color}"></span> ${esc(b.label)}</td><td class="num">${b.lines}</td><td class="num">${P(b.amount)}</td><td class="num">${b.pct}%</td></tr>`).join('')}</tbody></table></div>`, '');
    }, 0);
    $('#pcBody').innerHTML = `
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:10px;margin-top:10px">
        <div class="card" style="margin:0;padding:12px"><div class="small muted">All partners' capital now</div><div style="font-size:26px;font-weight:700">${P(D.total)}</div><div class="small muted">opening ${P(D.totals.open)} + in ${P(D.totals.in)} − out ${P(D.totals.out)} + profit ${P(D.totals.profit)}</div></div>
        ${(() => { const bad = D.proofs.filter(p => !p.ok); return `<div class="card" style="margin:0;padding:12px;border-left:5px solid ${bad.length ? '#c0392b' : '#1e8449'};cursor:pointer" id="pcChecks"><div class="small muted">Checks – every total worked out a second way</div><b>${bad.length ? `❌ ${bad.length} of ${D.proofs.length} checks differ` : `✅ All ${D.proofs.length} checks match to the penny`}</b><div class="small muted">Click to see them</div></div>`; })()}
        ${D.confidence ? `<div class="card" style="margin:0;padding:12px;cursor:pointer" id="pcConf"><div class="small muted">Confidence</div><b>${D.confidence.pct}% of £ straight from reports</b><div style="display:flex;height:8px;border-radius:4px;overflow:hidden;margin:6px 0">${D.confidence.by.map(b => `<span title="${esc(b.label)} ${b.pct}%" style="width:${b.pct}%;background:${b.color}"></span>`).join('')}</div><div class="small muted">reports, invoices and bank lines · click for the rest</div></div>` : ''}
        ${(D.cash || []).map(c => `<div class="card" style="margin:0;padding:12px;border-left:5px solid ${c.lowest.amount < 0 ? '#c0392b' : '#1f6fb2'}"><div class="small muted">💷 Whose money was used · ${esc(c.name)}</div><b>${c.lowest.amount >= 0 ? 'The pool always had cash' : 'The pool ran out of cash'} – lowest ${P(c.lowest.amount)} on ${esc(c.lowest.date || '')}</b><div class="small muted">${c.funder ? (() => { const own = (c.funder_in || []).filter(x => !x.at_start), st = (c.funder_in || []).filter(x => x.at_start); return `${esc(c.funder)}'s own money in: ${P(own.reduce((t, x) => t + x.amount, 0))}${own.length ? ' (' + own.map(x => esc(String(x.date).slice(0, 7)) + ' ' + P(x.amount)).join(' · ') + ')' : ''}${st.length ? ` · plus ${P(st.reduce((t, x) => t + x.amount, 0))} his part of the money held at the start` : ''}`; })() : 'No funder chosen (Ventures › Edit the pool)'}${(c.inside || []).filter(x => x.peak_used > 0).map(x => `<br>${esc(x.name)} used up to ${P(x.peak_used)} of pool money at once${x.on ? ' (' + esc(x.on) + ')' : ''}`).join('')}</div></div>`).join('')}
      </div>
      ${D.ventures.length ? `<div class="card" style="margin-top:10px"><div class="card-h"><h3>📖 The story – from the opening to now</h3></div><div class="tbl-wrap"><table class="t"><tbody>
        <tr><td>1</td><td><b>Partners put in at the start</b> <span class="small muted">opening capital${D.ventures.filter(v => v.opening_cash != null || v.opening_goods != null).map(v => ` · ${esc(v.name)}: cash ${P(v.opening_cash || 0)} + goods ${P(v.opening_goods || 0)}`).join('')}</span></td><td class="num">${P(D.totals.open)}</td></tr>
        <tr><td>2</td><td><b>Money put in later</b> <span class="small muted">e.g. when the pool's cash ran out</span></td><td class="num">${P(D.totals.in)}</td></tr>
        <tr><td>3</td><td><b>Paid back / taken out</b></td><td class="num">${D.totals.out ? '(' + P(D.totals.out) + ')' : P(0)}</td></tr>
        ${D.ventures.filter(v => v.profit).map((v, i) => `<tr><td>${4 + i}</td><td><b>${esc(v.name)} profit</b> <span class="small muted">${{ FIXED: 'shared by fixed %', POOL: 'on the pool\'s money – by its partners\' pool capital × days' }[v.method] || 'shared by capital × days'}</span></td><td class="num" style="color:${v.profit < 0 ? '#c0392b' : ''}">${P(v.profit)}</td></tr>`).join('')}
        <tr><th></th><th>= Partners' capital now ${D.proofs.every(p => p.ok) ? '✅' : '❌'}</th><th class="num">${P(D.total)}</th></tr></tbody></table></div></div>` : ''}
      ${D.warnings.length ? `<div class="card" style="border-left:5px solid #d35400;margin-top:10px"><div class="card-b">${D.warnings.map(w => '⚠ ' + esc(w)).join('<br>')}</div></div>` : ''}
      <h3 style="margin:16px 0 6px">Ventures</h3>
      <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:10px">${D.ventures.map(v => `<div class="card" style="margin:0;padding:12px;border-left:6px solid ${vColor(v)};cursor:pointer" data-v="${v.id}">
          <div style="display:flex;justify-content:space-between;gap:8px"><b>${esc(v.name)}</b><span class="chip" title="${{ FIXED: 'Profit shared by the agreed %', POOL: 'Runs on the pool\'s money – profit by its partners\' pool capital × days' }[v.method] || 'Profit shared by capital × days'}">${{ FIXED: 'fixed %', POOL: 'on the pool\'s money' }[v.method] || 'by capital'}</span></div>
          <div class="small muted">${v.parent_id ? 'inside ' + esc(vName(v.parent_id)) : 'a pool'} · since ${esc(v.start)}</div>
          <div style="font-size:20px;font-weight:700;margin-top:4px">${P(v.capital)}</div><div class="small">profit so far ${P(v.profit)}</div>
          <div style="margin-top:6px">${v.partners.map(p => `<div class="small" style="display:flex;gap:6px;align-items:center"><span style="flex:1">${esc(p.name)}</span><span style="width:90px;height:6px;background:#e5e7eb;border-radius:3px;overflow:hidden"><span style="display:block;height:100%;width:${Math.max(0, Math.min(100, p.pct))}%;background:${vColor(v)}"></span></span><b style="width:54px;text-align:right">${p.pct}%</b></div>`).join('') || '<div class="small muted">No capital yet – add partners and their opening capital.</div>'}</div></div>`).join('') || '<div class="card"><div class="empty">No venture yet. Press + Add › A venture or pool – start with the pool (e.g. Vartleaves, 31 Dec 2025).</div></div>'}</div>
      <div class="card" style="margin-top:12px"><div class="card-b small"><b>What the colours say (where a figure comes from):</b> ${legend}<div class="muted" style="margin-top:4px">Green = proven by a report, invoice or bank line · blue = worked out from proven figures · yellow = the partners' decision · purple = the owner's Partner Audit figures · orange = typed by hand, always with its reason.</div></div></div>`;
    $$('#pcBody [data-v]').forEach(c => c.onclick = () => { F.venture = c.dataset.v; T = 'statement'; page(); });
  }

  // ---------- where it is now (owner 23-12): goods and money by place – the whole and each partner ----------
  let W = { date: '', off: {}, open: {} };
  const KC = { GOODS: ['📦', '#1f6fb2'], MONEY: ['💷', '#1e8449'], OWED: ['🔁', '#b7950b'], DUE: ['🧾', '#c0392b'] };
  async function where() {
    const el = $('#pcBody'); el.innerHTML = '<div class="card" style="margin-top:10px"><div class="empty">Loading…</div></div>';
    let H; try { H = await api('partner-capital/holdings' + (W.date ? '?date=' + W.date : '')); } catch (e) { el.innerHTML = `<div class="card"><div class="empty">${esc(e.message)}</div></div>`; return; }
    if (T !== 'where' || !document.contains(el)) return;
    const roots = D.ventures.filter(v => !v.parent_id);
    const bar = `<div class="card" style="margin-top:10px;padding:10px 12px;display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
      ${H.dates.length ? `<label class="small" style="display:flex;flex-direction:column;gap:3px"><span class="muted">As it was on</span><select id="whD">${H.dates.map(d => `<option ${d === H.date ? 'selected' : ''}>${esc(d)}</option>`).join('')}</select></label>` : ''}
      <span style="flex:1"></span>${D.can_edit ? `${roots.map(v => `<button class="btn" data-whpull="${v.id}" title="Stock by place at cost and the pool's cash, as the tool has them now">↻ Bring today from the tool${roots.length > 1 ? ' – ' + esc(v.name) : ''}</button>`).join(' ')} <button class="btn primary" id="whAdd">+ Add a line</button>` : ''}</div>`;
    const pool = p => {
      const show = p.partners.filter(x => !W.off[x.id]), cols = show.length, num = (n, b) => `<td class="num" style="${n < 0 ? 'color:#c0392b' : ''}">${b ? '<b>' : ''}${n ? P(n) : '–'}${b ? '</b>' : ''}</td>`;
      const sumK = (k, id) => id ? ((p.kinds[k] || {}).parts || {})[id] || 0 : (p.kinds[k] || {}).total || 0;
      const card = (name, id, total) => `<div class="card" style="margin:0;padding:12px;${id ? '' : 'border-left:5px solid #6c3483'}"><div class="small muted">${esc(name)}</div><div style="font-size:21px;font-weight:700">${P(total)}</div>${Object.keys(H.kinds).filter(k => p.kinds[k]).map(k => `<div class="small" style="display:flex;justify-content:space-between;gap:8px"><span>${KC[k][0]} ${esc(H.kinds[k])}</span><b style="color:${KC[k][1]}">${P(sumK(k, id))}</b></div>`).join('')}</div>`;
      const body = Object.keys(H.kinds).filter(k => p.kinds[k]).map(k => { const rs = p.rows.filter(r => r.kind === k), places = [...new Set(rs.map(r => r.place))];
        return `<tr style="background:${KC[k][1]}12"><td><b>${KC[k][0]} ${esc(H.kinds[k])}</b></td><td></td>${num(sumK(k), 1)}${show.map(x => num(sumK(k, x.id), 1)).join('')}</tr>` + places.map(pl => { const ls = rs.filter(r => r.place === pl), key = p.id + k + pl, one = ls.length === 1, op = W.open[key], un = ls.some(r => r.units !== null) ? ls.reduce((t, r) => t + (r.units || 0), 0) : null;
          const line = (r, child) => `<tr><td style="padding-left:${child ? 40 : 22}px">${esc(child ? (r.item || r.note || r.place) : r.place)}${!child && r.item ? ` <span class="small muted">${esc(r.item)}</span>` : ''}${r.venture_id !== p.id ? ` <span class="chip">${esc(r.venture)}</span>` : ''}<div class="small muted">${srcChip(r.source, D)} ${esc([child && !r.item ? '' : r.note, r.ref].filter(Boolean).join(' · '))}${D.can_edit ? ` <a href="#" data-whrv="${r.id}">take out</a>` : ''}</div></td><td class="num">${r.units !== null ? r.units.toLocaleString('en-GB') : ''}</td>${num(r.amount)}${show.map(x => num((r.parts || {})[x.id] || 0)).join('')}</tr>`;
          return one ? line(ls[0], false) : `<tr style="cursor:pointer" data-whop="${esc(key)}"><td style="padding-left:22px">${op ? '▾' : '▸'} ${esc(pl)} <span class="small muted">${ls.length} lines</span></td><td class="num">${un !== null ? un.toLocaleString('en-GB') : ''}</td>${num(ls.reduce((t, r) => t + r.amount, 0))}${show.map(x => num(ls.reduce((t, r) => t + ((r.parts || {})[x.id] || 0), 0))).join('')}</tr>` + (op ? ls.map(r => line(r, true)).join('') : ''); }).join(''); }).join('');
      return `<div class="card" style="margin-top:10px"><div class="card-h" style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap"><h3>${esc(p.name)} – ${esc(H.date)}</h3><span class="small">${p.gap === 0 ? '✅ What is there = the partners\' capital, to the penny' : `⚠ ${P(p.gap)} of the capital ${P(p.capital)} is not found in any place yet`}</span></div>
        <div class="card-b" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(215px,1fr));gap:10px">${D.partners.length === 1 && p.partners.length === 1 ? '' : card('The whole business', 0, p.held)}${show.map(x => card(x.name, x.id, x.held)).join('')}</div>
        ${p.partners.length > 1 ? `<div class="card-b small" style="display:flex;gap:10px;flex-wrap:wrap"><span class="muted">Show:</span><a href="#" data-whall="1">All</a>${p.partners.map(x => `<label><input type="checkbox" data-whp="${x.id}" ${W.off[x.id] ? '' : 'checked'}> ${esc(x.name)}</label>`).join('')}</div>` : ''}
        <div class="tbl-wrap"><table class="t"><thead><tr><th>Where</th><th class="num">Units</th><th class="num">Total</th>${show.map(x => `<th class="num">${esc(x.name)}</th>`).join('')}</tr></thead><tbody>${body}</tbody>
        <tfoot><tr><th>= All together</th><th></th><th class="num">${P(p.held)}</th>${show.map(x => `<th class="num">${P(x.held)}</th>`).join('')}</tr>${p.gap ? `<tr><td>Not found in any place yet</td><td></td>${num(p.gap)}${show.map(x => num(x.gap)).join('')}</tr>` : ''}
        <tr><td>Capital on that date</td><td></td>${num(p.capital)}${show.map(x => num(x.capital)).join('')}</tr></tfoot></table></div>
        <div class="card-b small muted">Nobody owns a certain box: each partner has his part of everything. A line marked with a venture is shared only by that venture's partners, by their capital in it; every other line by the rest of each partner's capital. So each column adds up to that partner's own capital.</div></div>`; };
    el.innerHTML = bar + (H.pools.map(pool).join('') || `<div class="card" style="margin-top:10px"><div class="empty">${H.date ? 'Nothing on this date.' : 'No lines yet. Press "Bring today from the tool" for the stock and the pool\'s cash, then add what marketplaces hold, what is owed to us and the VAT to pay.'}</div></div>`);
    if ($('#whD')) $('#whD').onchange = e => { W.date = e.target.value; where(); };
    if ($('#whAdd')) $('#whAdd').onclick = () => formHold(H);
    $$('[data-whpull]').forEach(b => b.onclick = async () => { busy(true); try { const r = await api('partner-capital/holdings/pull/' + b.dataset.whpull, { method: 'POST', body: {} }); W.date = r.date; toast(r.message); } catch (e) { toast(e.message, 'err'); } busy(false); where(); });
    $$('[data-whop]').forEach(r => r.onclick = () => { W.open[r.dataset.whop] = !W.open[r.dataset.whop]; where(); });
    $$('[data-whp]').forEach(c => c.onchange = () => { W.off[c.dataset.whp] = !c.checked; where(); });
    $$('[data-whall]').forEach(a => a.onclick = e => { e.preventDefault(); W.off = {}; where(); });
    $$('[data-whrv]').forEach(a => a.onclick = e => { e.preventDefault(); core.miniForm('Take this line out', 'It stays in the history; the figures are worked out again.', [{ name: 'why', label: 'Why', required: true }], async v => { const r = await api(`partner-capital/holdings/${a.dataset.whrv}/reverse`, { method: 'POST', body: v }); where(); return r; }, 'Take out'); });
  }
  function formHold(H) {
    const m = form('What is where', 'One line for one place: goods at cost, money, what others owe us, or what we still have to pay.', `<div style="display:grid;gap:10px">
      ${field('Date', `<input type="date" id="whfD" value="${H.date || new Date().toISOString().slice(0, 10)}">`, 'All lines of one date make one picture.')}
      ${field('Venture', `<select id="whfV">${D.ventures.map(v => `<option value="${v.id}">${esc(v.name)}${v.parent_id ? ' – only its partners share it' : ' – all partners share it'}</option>`).join('')}</select>`)}
      ${field('What is it', `<select id="whfK">${Object.entries(H.kinds).map(([k, l]) => `<option value="${k}">${esc(l)}</option>`).join('')}</select>`)}
      ${field('Where is it', '<input id="whfP" list="whfL" placeholder="choose or type a place"><datalist id="whfL"></datalist>')}
      ${field('Product (if one)', '<input id="whfI">')}${field('Units', '<input type="number" step="1" id="whfU">')}${field('Amount (£)', '<input type="number" step="0.01" id="whfA">')}
      ${field('Where it comes from', `<select id="whfS">${Object.entries(D.sources).map(([k, v]) => `<option value="${k}" ${k === 'REPORT' ? 'selected' : ''}>${esc(v[0])}</option>`).join('')}</select>`)}
      ${field('Reference', '<input id="whfR">')}${field('Note', '<input id="whfN" placeholder="needed when typed by hand">')}</div>`,
      async ov => { const g = id => $(id, ov).value; const r = await api('partner-capital/holdings', { method: 'POST', body: { date: g('#whfD'), venture_id: g('#whfV'), kind: g('#whfK'), place: g('#whfP'), item: g('#whfI'), units: g('#whfU'), amount: g('#whfA'), source: g('#whfS'), ref: g('#whfR'), note: g('#whfN') } }); W.date = g('#whfD'); return r; });
    const seen = {}; H.pools.forEach(p => p.rows.forEach(r => (seen[r.kind] = seen[r.kind] || []).push(r.place)));
    const fill = () => { const k = $('#whfK', m.ov).value; $('#whfL', m.ov).innerHTML = [...new Set([...(H.places[k] || []), ...(seen[k] || [])])].map(x => `<option value="${esc(x)}">`).join(''); }; $('#whfK', m.ov).onchange = fill; fill();
  }

  // ---------- people & expenses (owner 23-12): whose % or salary, of which account, from which month – all of it his own setting ----------
  let Q = { from: '', to: '', people: null, accounts: null, types: null, state: '' };
  async function people() {
    const el = $('#pcBody'); el.innerHTML = '<div class="card" style="margin-top:10px"><div class="empty">Loading…</div></div>';
    let X; try { X = await api('partner-capital/people'); } catch (e) { el.innerHTML = `<div class="card" style="margin-top:10px"><div class="empty">${esc(e.message)}</div></div>`; return; }
    if (T !== 'people' || !document.contains(el)) return;
    const NOP = '(no person)', NOA = '(no account)', act = (w, b, id) => api(`partner-capital/people/do/${w}${id ? '/' + id : ''}`, { method: 'POST', body: b || {} });
    const allP = [...X.people.map(p => p.name), NOP], allA = [...X.accounts, NOA], allT = [...new Set([...X.lines.map(l => l.type)])];
    const has = (set, v) => !set || set.includes(v), months = [...new Set(X.lines.map(l => l.month))].sort();
    const L = X.lines.filter(l => (!Q.from || l.month >= Q.from) && (!Q.to || l.month <= Q.to) && has(Q.people, l.person || NOP) && (!Q.accounts || (l.accounts.length ? l.accounts : [NOA]).some(a => Q.accounts.includes(a))) && has(Q.types, l.type) && (!Q.state || l.state === Q.state));
    const ms = months.filter(m => L.some(l => l.month === m)), sum = a => a.reduce((t, l) => t + l.amount, 0), cell = n => `<td class="num">${n ? P(n) : '–'}</td>`;
    const pick = (k, label, list) => `<details class="small" style="position:relative"><summary class="btn sm" style="list-style:none">${label}: <b>${Q[k] ? Q[k].length + ' of ' + list.length : 'All'}</b> ▾</summary><div style="position:absolute;z-index:30;background:var(--card,#fff);border:1px solid var(--line);border-radius:8px;padding:8px;min-width:230px;box-shadow:0 8px 24px rgba(0,0,0,.15)" data-pk="${k}">${multi('pk_' + k, list.map(x => [x, x]), Q[k] || list)}<button class="btn sm primary" data-pkok="${k}" style="margin-top:6px">Show</button></div></details>`;
    const chip = st => `<span class="chip" title="${esc(X.states[st])}" style="color:${{ COUNTED: '#1e8449', NOTE: '#b7950b', ADD: '#c0392b' }[st]}">${{ COUNTED: 'in the profit', NOTE: 'only shown', ADD: 'to take off' }[st]}</span>`;
    const range = r => `${esc(r.from_month)} → ${r.to_month ? esc(r.to_month) : 'open'}`;
    const persons = X.people.filter(p => has(Q.people, p.name)).map(p => { const mine = L.filter(l => l.person_id === p.id), rule = mine.filter(l => l.of === 'PAY'), inB = sum(mine.filter(l => l.state === 'COUNTED')), due = sum(rule), paid = sum(mine.filter(l => l.of === 'COST')); return { p, mine, due, paid, inB, now: X.rules.filter(r => r.person_id === p.id) }; });
    const grid = (title, groups) => `<div class="card" style="margin-top:10px"><div class="card-h"><h3>${title}</h3></div><div class="tbl-wrap"><table class="t"><thead><tr><th></th>${ms.map(m => `<th class="num">${esc(m)}</th>`).join('')}<th class="num">Total</th></tr></thead><tbody>${groups.map(([n, ls, sub]) => `<tr><td><b>${esc(n)}</b>${sub ? `<div class="small muted">${sub}</div>` : ''}</td>${ms.map(m => cell(sum(ls.filter(l => l.month === m)))).join('')}<td class="num"><b>${P(sum(ls))}</b></td></tr>`).join('') || `<tr><td colspan="${ms.length + 2}"><div class="empty">Nothing with these filters.</div></td></tr>`}</tbody></table></div></div>`;
    const payG = []; persons.forEach(x => X.rules.filter(r => r.person_id === x.p.id).forEach(r => { const ls = L.filter(l => l.of === 'PAY' && l.id === r.id); if (ls.length) payG.push([x.p.name, ls, `${+r.pct ? +r.pct + '% of ' + esc((X.bases[r.basis] || '').toLowerCase()) + ' · ' + esc(r.accounts.join(', ')) : ''}${r.fixed_p ? ' + salary ' + P(r.fixed_p) : ''} · ${chip(r.state)}`]); }));
    const cost = L.filter(l => l.of === 'COST'), costG = [...new Set(cost.map(l => l.type + '|' + l.item + '|' + l.state))].map(k => { const [t, i, st] = k.split('|'), ls = cost.filter(l => l.type === t && l.item === i && l.state === st); return [i, ls, `${esc(t)}${ls[0].person ? ' · ' + esc(ls[0].person) : ''}${ls[0].accounts[0] ? ' · ' + esc(ls[0].accounts[0]) : ''} · ${chip(st)}`]; });
    const pt = Object.entries(X.partners).map(([id, n]) => [n, ['COUNTED', 'NOTE', 'ADD'].map(st => L.filter(l => l.state === st).reduce((t, l) => t + ((l.parts || {})[id] || 0), 0))]);
    el.innerHTML = `<div class="card" style="margin-top:10px;padding:10px 12px;display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
        <label class="small" style="display:flex;flex-direction:column;gap:3px"><span class="muted">From month</span><input type="month" data-q="from" value="${esc(Q.from)}"></label><label class="small" style="display:flex;flex-direction:column;gap:3px"><span class="muted">To month</span><input type="month" data-q="to" value="${esc(Q.to)}"></label>
        ${pick('people', 'People', allP)}${pick('accounts', 'Accounts', allA)}${pick('types', 'Types', allT)}
        <select data-q="state" class="small"><option value="">In the profit or not: all</option>${Object.entries(X.states).map(([k, v]) => `<option value="${k}" ${Q.state === k ? 'selected' : ''}>${esc(v)}</option>`).join('')}</select><button class="btn sm" id="ppClr">Clear</button>
        <span style="flex:1"></span><button class="btn" id="ppFig">Account figures</button><button class="btn" id="ppCost">+ Expense</button><button class="btn primary" id="ppRule">+ A person's % or salary</button></div>
      ${X.to_book ? `<div class="card" style="margin-top:10px;border-left:5px solid #c0392b"><div class="card-b" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><span style="flex:1"><b>${X.to_book} line(s) wait to be taken off the partners' profit.</b> <span class="small muted">Nothing has changed yet. Look first, then book.</span></span><button class="btn primary" id="ppBook">See and book</button></div></div>` : ''}
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:10px;margin-top:10px">${persons.map(x => `<div class="card" style="margin:0;padding:12px"><div style="display:flex;justify-content:space-between;gap:6px"><b>${esc(x.p.name)}</b><a href="#" class="small" data-ppn="${x.p.id}">change name</a></div><div class="small muted">${esc(x.p.work || '')}</div>
          <div class="small" style="display:flex;justify-content:space-between"><span>By his % / salary</span><b>${P(x.due)}</b></div><div class="small" style="display:flex;justify-content:space-between"><span>Written as paid</span><b>${P(x.paid)}</b></div>${x.due && x.paid ? `<div class="small" style="display:flex;justify-content:space-between"><span>Difference</span><b>${P(x.due - x.paid)}</b></div>` : ''}<div class="small" style="display:flex;justify-content:space-between"><span>Inside the profit already</span><b>${P(x.inB)}</b></div>
          <div style="margin-top:6px;border-top:1px solid var(--line);padding-top:6px">${x.now.map(r => `<div class="small"><b>${+r.pct ? +r.pct + '%' : ''}${r.fixed_p ? (+r.pct ? ' + ' : '') + P(r.fixed_p) + ' a month' : ''}</b> ${esc(r.accounts.join(', '))} <span class="muted">${range(r)}</span> <a href="#" data-ppr="${r.id}">change</a> · <a href="#" data-ppro="${r.id}">take out</a></div>`).join('') || '<span class="small muted">No % or salary set.</span>'}</div></div>`).join('') || '<div class="card" style="margin:0"><div class="empty">Nobody yet. Press "+ A person\'s % or salary".</div></div>'}</div>
      ${grid('👥 What each person earned', payG)}${grid('🧾 Expenses', costG)}
      ${pt.length ? `<div class="card" style="margin-top:10px"><div class="card-h"><h3>Each partner's part of what is shown here</h3></div><div class="tbl-wrap"><table class="t"><thead><tr><th>Partner</th><th class="num">Already inside the profit</th><th class="num">Only shown</th><th class="num">To take off</th></tr></thead><tbody>${pt.map(([n, v]) => `<tr><td>${esc(n)}</td>${v.map(cell).join('')}</tr>`).join('')}</tbody></table></div><div class="card-b small muted">By each month's own shares of that profit. "Only shown" does not touch anyone's capital.</div></div>` : ''}
      ${X.costs.length ? `<div class="card" style="margin-top:10px"><div class="card-h"><h3>Expense lines – change or take out</h3></div><div class="tbl-wrap"><table class="t"><thead><tr><th>What for</th><th>Type</th><th>Person</th><th>Months</th><th class="num">A month</th><th></th><th></th></tr></thead><tbody>${X.costs.map(c => `<tr><td>${esc(c.item)}${c.note ? `<div class="small muted">${esc(c.note)}</div>` : ''}</td><td>${esc(c.type)}</td><td>${esc((X.people.find(p => p.id === c.person_id) || {}).name || '')}</td><td>${range(c)}</td><td class="num">${P(c.amount_p)}</td><td>${chip(c.state)}</td><td><button class="btn sm" data-ppc="${c.id}">Change</button> <button class="btn sm" data-ppco="${c.id}">Take out</button></td></tr>`).join('')}</tbody></table></div></div>` : ''}`;
    wireMulti(el);
    $$('[data-q]', el).forEach(i => i.onchange = () => { Q[i.dataset.q] = i.value; people(); });
    $$('[data-pkok]', el).forEach(b => b.onclick = () => { const k = b.dataset.pkok, list = { people: allP, accounts: allA, types: allT }[k], on = $$(`[data-multi="pk_${k}"] input[type=checkbox]:checked`, el).map(c => c.value); Q[k] = on.length === list.length ? null : on; people(); });
    $('#ppClr').onclick = () => { Q = { from: '', to: '', people: null, accounts: null, types: null, state: '' }; people(); };
    const again = async (f) => { const r = await f; people(); return r; }, by = (list, id) => list.find(x => x.id === +id);
    $$('[data-ppn]', el).forEach(a => a.onclick = e => { e.preventDefault(); const p = by(X.people, a.dataset.ppn); core.miniForm('Change the name', 'The new name shows everywhere, also in the months before.', [{ name: 'name', label: 'Name', value: p.name, required: true }, { name: 'work', label: 'His work', value: p.work || '' }], v => again(act('person', v, p.id))); });
    const out = (w, id) => core.miniForm('Take this line out', 'It stays in the history. If it was booked, "See and book" puts the profit back.', [{ name: 'why', label: 'Why', required: true }], v => again(act(w, v, id)), 'Take out');
    $$('[data-ppro]', el).forEach(a => a.onclick = e => { e.preventDefault(); out('out-rule', a.dataset.ppro); }); $$('[data-ppco]', el).forEach(b => b.onclick = () => out('out-cost', b.dataset.ppco));
    $$('[data-ppr]', el).forEach(a => a.onclick = e => { e.preventDefault(); formRule(X, by(X.rules, a.dataset.ppr)); }); $$('[data-ppc]', el).forEach(b => b.onclick = () => formCost(X, by(X.costs, b.dataset.ppc)));
    $('#ppRule').onclick = () => formRule(X); $('#ppCost').onclick = () => formCost(X); $('#ppFig').onclick = () => formFigures(X);
    if ($('#ppBook')) $('#ppBook').onclick = async () => { try { const p = await act('book', { preview: 1 }); const m = modal('Before you book', 'These lines will change the partners\' profit. Each can be taken out again later.', `<div class="tbl-wrap"><table class="t"><thead><tr><th>Month</th><th>What</th><th>From the profit of</th><th class="num">Profit changes by</th></tr></thead><tbody>${p.do.map(x => `<tr><td>${esc(x.month)}</td><td>${x.take_out ? '↩ taken out: ' : ''}${esc(x.text)}</td><td>${esc(vName(x.venture_id))}</td><td class="num">${P(x.amount)}</td></tr>`).join('')}</tbody><tfoot><tr><th colspan="3">All together</th><th class="num">${P(p.total)}</th></tr></tfoot></table></div>`, '<button class="btn" data-x>Cancel</button><button class="btn primary" data-ok>Book them</button>');
      $('[data-x]', m.ov).onclick = () => m.close(); $('[data-ok]', m.ov).onclick = async () => { try { toast((await act('book')).message); m.close(); page(); } catch (e) { toast(e.message, 'err'); } }; } catch (e) { toast(e.message, 'err'); } };
  }
  const ventSel = (id, v) => `<select id="${id}">${D.ventures.map(x => `<option value="${x.id}" ${x.id === v ? 'selected' : ''}>${esc(x.name)}</option>`).join('')}</select>`;
  const stSel = (id, X, v) => `<select id="${id}">${Object.entries(X.states).map(([k, l]) => `<option value="${k}" ${k === (v || 'NOTE') ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select>`;
  const whoBox = (X, v) => { const n = (X.people.find(p => p.id === v) || {}).name || ''; return `<input id="ppfW" list="ppfWl" value="${esc(n)}" placeholder="choose, or type a new name"><datalist id="ppfWl">${X.people.map(p => `<option value="${esc(p.name)}">`).join('')}</datalist>`; };
  const whoId = async (X, name) => { name = name.trim(); if (!name) return null; const p = X.people.find(x => x.name.toLowerCase() === name.toLowerCase()); if (p) return p.id; const r = await api('partner-capital/people/do/person', { method: 'POST', body: { name } }); X.people.push({ id: r.id, name: r.name }); return r.id; };
  function formRule(X, r) {
    const n = r || {}, lastM = X.figures.map(f => f.month).sort().pop() || new Date().toISOString().slice(0, 7);
    const m = form(r ? 'Change his % or salary' : 'A person\'s % or salary', r ? 'Choose the month the change starts. The months before it keep the old %.' : 'Any %, any account, from any month. You see the result below before you save.', `<div style="display:grid;gap:10px">
      ${field('Person', whoBox(X, n.person_id))}
      ${field('Accounts his % is of', multi('ppacc', X.accounts.map(a => [a, a]), n.accounts || []) + '<input id="ppfNa" placeholder="another account – type its name" style="margin-top:6px">')}
      ${field('%', `<div style="display:flex;gap:6px;flex-wrap:wrap"><input type="number" step="0.01" min="0" max="100" id="ppfP" value="${n.pct ? +n.pct : ''}" style="flex:1;min-width:110px">${[5, 10, 20, 25, 30, 40, 50].map(x => `<button type="button" class="btn sm" data-pc="${x}">${x}%</button>`).join('')}</div>`)}
      ${field('% of what', `<select id="ppfB">${Object.entries(X.bases).map(([k, l]) => `<option value="${k}" ${k === (n.basis || 'PROFIT') ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select>`)}
      ${field('In a loss month', `<select id="ppfL">${Object.entries(X.loss).map(([k, l]) => `<option value="${k}" ${k === (n.loss_rule || 'MONTH') ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select>`)}
      ${field('Salary a month (£), if any', `<input type="number" step="0.01" id="ppfF" value="${n.fixed_p ? n.fixed_p / 100 : ''}">`)}
      ${field('From month', `<input type="month" id="ppfFr" value="${esc(n.from_month || lastM)}">`)}${field('To month (empty = goes on)', `<input type="month" id="ppfTo" value="${esc(n.to_month || '')}">`)}
      ${field('It comes from the profit of', ventSel('ppfV', n.venture_id))}${field('In the partners\' profit', stSel('ppfS', X, n.state))}${field('Note', `<input id="ppfN" value="${esc(n.note || '')}">`)}<div id="ppfPv" class="small"></div></div>`,
      async ov => { const b = body(ov); b.person_id = await whoId(X, $('#ppfW', ov).value); return api('partner-capital/people/do/rule' + (r ? '/' + r.id : ''), { method: 'POST', body: b }); });
    const body = ov => ({ accounts: [...$$('[data-multi="ppacc"] input[type=checkbox]:checked', ov).map(c => c.value), $('#ppfNa', ov).value].filter(Boolean), pct: $('#ppfP', ov).value, basis: $('#ppfB', ov).value, loss: $('#ppfL', ov).value, fixed: $('#ppfF', ov).value, from: $('#ppfFr', ov).value, to: $('#ppfTo', ov).value, venture_id: $('#ppfV', ov).value, state: $('#ppfS', ov).value, note: $('#ppfN', ov).value });
    wireMulti(m.ov); let t; const pv = () => { clearTimeout(t); t = setTimeout(async () => { const box = $('#ppfPv', m.ov); try { const x = await api('partner-capital/people/do/preview', { method: 'POST', body: body(m.ov) }); box.innerHTML = `<b>He would get ${P(x.total)}</b><table class="t"><thead><tr><th>Month</th><th class="num">Figure the % is of</th><th class="num">His part</th></tr></thead><tbody>${Object.entries(x.months).map(([k, v]) => `<tr><td>${esc(k)}</td><td class="num">${v.base === null ? 'no figure yet' : P(v.base)}</td><td class="num">${P(v.amount)}</td></tr>`).join('')}</tbody></table>`; } catch (e) { box.textContent = e.message; } }, 350); };
    $$('[data-pc]', m.ov).forEach(b => b.onclick = () => { $('#ppfP', m.ov).value = b.dataset.pc; pv(); }); m.ov.addEventListener('input', pv); m.ov.addEventListener('change', pv); m.ov.addEventListener('click', e => { if (e.target.matches('[data-all],[data-none]')) pv(); }); pv();
  }
  function formCost(X, c) {
    const n = c || {}, open = c && !c.to_month;
    form(c ? 'Change an expense' : 'An expense', 'One month, some months, or every month until you end it.', `<div style="display:grid;gap:10px">
      ${field('What for', `<input id="pceI" value="${esc(n.item || '')}" placeholder="e.g. Storage">`)}${field('Type', `<input id="pceT" list="pceTl" value="${esc(n.type || '')}" placeholder="choose or type"><datalist id="pceTl">${X.types.map(t => `<option value="${esc(t)}">`).join('')}</datalist>`)}
      ${field('Amount (£)', `<input type="number" step="0.01" id="pceA" value="${n.amount_p ? n.amount_p / 100 : ''}">`, 'For one month.')}
      ${field('From month', `<input type="month" id="pceF" value="${esc(n.from_month || new Date().toISOString().slice(0, 7))}">`)}${field('To month (empty = only that month)', `<input type="month" id="pceTo" value="${esc(n.to_month || '')}">`)}<label class="small"><input type="checkbox" id="pceO" ${open ? 'checked' : ''}> Every month until I end it</label>
      ${field('Whose (if a person\'s)', whoBox(X, n.person_id))}${field('For which account (if one)', `<input id="pceAc" list="pceAl" value="${esc(n.account || '')}"><datalist id="pceAl">${X.accounts.map(a => `<option value="${esc(a)}">`).join('')}</datalist>`)}
      ${field('It comes from the profit of', ventSel('pceV', n.venture_id))}${field('In the partners\' profit', stSel('pceS', X, n.state), 'Choose "Already inside" when the profit lines have it, so it is never counted twice.')}
      ${field('Where it comes from', `<select id="pceSo">${Object.entries(D.sources).map(([k, v]) => `<option value="${k}" ${k === (n.source || 'MANUAL') ? 'selected' : ''}>${esc(v[0])}</option>`).join('')}</select>`)}${field('Note', `<input id="pceN" value="${esc(n.note || '')}">`)}</div>`,
      async ov => { const g = i => $(i, ov).value; return api('partner-capital/people/do/cost' + (c ? '/' + c.id : ''), { method: 'POST', body: { item: g('#pceI'), type: g('#pceT'), amount: g('#pceA'), from: g('#pceF'), to: $('#pceO', ov).checked ? 'open' : g('#pceTo'), person_id: await whoId(X, g('#ppfW')), account: g('#pceAc'), venture_id: g('#pceV'), state: g('#pceS'), source: g('#pceSo'), note: g('#pceN') } }); });
  }
  function formFigures(X) {
    const m = modal('Account figures', 'The sales and profit a % is worked out on, a line per account and month.', `<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:8px"><button class="btn sm primary" data-fa>+ Add or correct a month</button><button class="btn sm" data-fp>↻ Bring the tool's locked months</button></div><div class="tbl-wrap" style="max-height:55vh"><table class="t"><thead><tr><th>Account</th><th>Month</th><th class="num">Sales</th><th class="num">Gross profit</th><th class="num">Profit before his share</th><th>Source</th></tr></thead><tbody>${X.figures.map(f => `<tr><td>${esc(f.account)}</td><td>${esc(f.month)}</td><td class="num">${f.sales_p ? P(f.sales_p) : '–'}</td><td class="num">${P(f.gross_p)}</td><td class="num">${P(f.profit_p)}</td><td>${srcChip(f.source, D)}</td></tr>`).join('') || '<tr><td colspan="6"><div class="empty">No figures yet.</div></td></tr>'}</tbody></table></div>`, '');
    $('[data-fp]', m.ov).onclick = async () => { try { toast((await api('partner-capital/people/do/figures', { method: 'POST', body: {} })).message); m.close(); people(); } catch (e) { toast(e.message, 'err'); } };
    $('[data-fa]', m.ov).onclick = () => { m.close(); core.miniForm('An account\'s month', 'If the month is there already, it is corrected (the old figure stays in the history).', [{ name: 'account', label: 'Account', required: true }, { name: 'month', label: 'Month', type: 'month', required: true }, { name: 'sales', label: 'Sales (£)', type: 'number' }, { name: 'gross', label: 'Gross profit (£)', type: 'number' }, { name: 'profit', label: 'Profit before his share (£)', type: 'number', required: true }, { name: 'note', label: 'Note' }], async v => { const r = await api('partner-capital/people/do/figure', { method: 'POST', body: v }); people(); return r; }); };
  }

  // ---------- ventures ----------
  function ventures() {
    const tree = (parent, depth) => D.ventures.filter(v => (v.parent_id || null) === parent).map(v => `<tr><td style="padding-left:${8 + depth * 22}px">${depth ? '↳ ' : ''}<b style="border-left:4px solid ${vColor(v)};padding-left:6px">${esc(v.name)}</b><div class="small muted">${esc(v.note || '')}</div></td>
        <td>${{ FIXED: 'Fixed %', POOL: 'Pool capital × days (profit kept in this venture)' }[v.method] || 'Capital × days'}</td><td>${esc(v.start)}</td><td class="num">${P(v.capital)}</td>
        <td>${v.members.map(m => `<div class="small">${esc(m.name)}${m.fixed_pct !== null ? ' · ' + m.fixed_pct + '%' : ''} <span class="muted">${esc(m.from)}${m.to ? ' → ' + esc(m.to) : ''}</span></div>`).join('') || '<span class="small muted">none</span>'}</td>
        <td>${D.can_edit ? `<button class="btn sm" data-ev="${v.id}">Edit</button> <button class="btn sm" data-em="${v.id}">+ Partners</button> <button class="btn sm" data-pull="${v.id}" title="Each month's profit of its shops' locked months">Bring profit</button>` : ''}</td></tr>` + tree(v.id, depth + 1)).join('');
    $('#pcBody').innerHTML = `<div class="card" style="margin-top:10px"><div class="card-b small muted">A <b>pool</b> holds the partners' money (e.g. Vartleaves, opening 31 Dec 2025). A <b>venture inside it</b> (TikTok, OnBuy, eBay, Temu) is paid from the pool: a partner who joins brings that share of his pool capital. A venture beside it (Amazon with its own investors) has its own money.</div>
      <div class="tbl-wrap"><table class="t"><thead><tr><th>Venture</th><th>Profit shared by</th><th>Since</th><th class="num">Capital now</th><th>Partners</th><th></th></tr></thead><tbody>${tree(null, 0) || '<tr><td colspan="6"><div class="empty">No venture yet.</div></td></tr>'}</tbody></table></div></div>`;
    $$('[data-ev]').forEach(b => b.onclick = () => formVenture(D.ventures.find(v => v.id === +b.dataset.ev)));
    $$('[data-em]').forEach(b => b.onclick = () => formMember(+b.dataset.em));
    $$('[data-pull]').forEach(b => b.onclick = async () => { try { const r = await api(`partner-capital/venture/${b.dataset.pull}/pull`, { method: 'POST', body: { from: '2026-01-01' } }); toast(r.message); page(); } catch (e) { toast(e.message, 'err'); } });
  }

  // ---------- money & profit lines ----------
  function filterBar(withKind) {
    const opt = (k, l, list, all) => `<label class="small" style="display:flex;flex-direction:column;gap:3px;flex:1 1 160px;min-width:150px;max-width:240px"><span class="muted">${l}</span><select data-f="${k}"><option value="">${all}</option>${list.map(([v, t]) => `<option value="${esc(v)}" ${String(v) === String(F[k]) ? 'selected' : ''}>${esc(t)}</option>`).join('')}</select></label>`;
    return `<div class="card" style="padding:10px 12px;margin-top:10px;display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
      ${opt('venture', 'Venture', D.ventures.map(v => [v.id, v.name]), 'Every venture')}${opt('partner', 'Partner', D.with_capital.map(p => [p.id, p.name]), 'Every partner')}
      ${withKind ? opt('kind', 'What', Object.entries(D.kinds), 'Everything') + opt('source', 'Source', Object.entries(D.sources).map(([k, v]) => [k, v[0]]), 'Every source') : ''}
      <label class="small" style="display:flex;flex-direction:column;gap:3px"><span class="muted">From month</span><input type="month" data-f="from" value="${esc(F.from)}"></label>
      <label class="small" style="display:flex;flex-direction:column;gap:3px"><span class="muted">To month</span><input type="month" data-f="to" value="${esc(F.to)}"></label>
      <button class="btn" id="pcClr">Clear</button></div>`;
  }
  const wireFilters = redraw => { $$('#pcBody [data-f]').forEach(el => el.onchange = () => { F[el.dataset.f] = el.value; redraw(); }); $('#pcClr').onclick = () => { F = { venture: '', partner: '', from: '', to: '', kind: '', source: '' }; redraw(); }; };
  const inRange = m => (!F.from || m >= F.from) && (!F.to || m <= F.to);

  function money() {
    const rows = D.events.filter(e => (!F.venture || e.venture_id === +F.venture) && (!F.partner || e.party_id === +F.partner) && (!F.kind || e.kind === F.kind) && (!F.source || e.source === F.source) && inRange(e.date.slice(0, 7)));
    $('#pcBody').innerHTML = filterBar(true) + `<div class="card"><div class="tbl-wrap"><table class="t"><thead><tr><th>Date</th><th>Venture</th><th>Partner</th><th>What</th><th class="num">Amount</th><th>Source</th><th>Note / proof</th><th></th></tr></thead><tbody>
      ${rows.map(e => `<tr style="${e.reversed || e.is_reversal ? 'opacity:.5;text-decoration:line-through' : ''}"><td>${esc(e.date)}</td><td>${esc(vName(e.venture_id))}</td><td>${esc(e.name || 'all partners')}</td><td title="${esc(KIND_HELP[e.kind] || '')}">${esc(D.kinds[e.kind] || e.kind)}</td>
        <td class="num">${e.kind === 'JOIN' || e.kind === 'LEAVE' ? e.pct + '% of his capital' : P(e.amount)}</td><td>${srcChip(e.source, D)}</td><td class="small">${esc(e.note || '')}${paperLink(e.paper)}${e.ref ? `<div class="muted">${esc(e.ref)}</div>` : ''}</td>
        <td>${D.can_edit && !e.reversed && !e.is_reversal ? `<button class="btn sm" data-rv="${e.id}" title="A fact is never changed – it is taken out by a reversal line">Take out</button>` : ''}</td></tr>`).join('') || '<tr><td colspan="8"><div class="empty">Nothing here.</div></td></tr>'}</tbody></table></div></div>`;
    wireFilters(money);
    $$('[data-rv]').forEach(b => b.onclick = () => core.miniForm('Take this line out', 'It stays in the history, crossed out; the figures are worked out again.', [{ name: 'why', label: 'Why', required: true }], async v => { const r = await api(`partner-capital/event/${b.dataset.rv}/reverse`, { method: 'POST', body: v }); page(); return r; }, 'Take out'));
  }

  // ---------- the pool's cash ----------
  function cash() {
    const pools = D.cash || [];
    if (!pools.length) { $('#pcBody').innerHTML = '<div class="card" style="margin-top:10px"><div class="empty">No pool with an opening cash yet. Ventures & partners › Edit the pool › type its opening cash (the cash part of the opening), who pays when it runs out, and its bank accounts.</div></div>'; return; }
    $('#pcBody').innerHTML = pools.map(c => `<div class="card" style="margin-top:10px"><div class="card-h" style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap"><h3>${esc(c.name)} – cash</h3>
      ${D.can_edit ? `<span><button class="btn sm" data-cadd="${c.venture_id}">+ Cash line</button> <button class="btn sm" data-bank="${c.venture_id}" title="Its bank accounts' lines, each once">⟳ Bring bank lines</button></span>` : ''}</div>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:10px;padding:0 12px 10px">
        <div><div class="small muted">Opening cash ${esc(c.since)}</div><b style="font-size:18px">${P(c.opening)}</b></div>
        <div><div class="small muted">Cash now</div><b style="font-size:18px">${P(c.now)}</b></div>
        <div><div class="small muted">Lowest point</div><b style="font-size:18px;color:${c.lowest.amount < 0 ? '#c0392b' : ''}">${P(c.lowest.amount)}</b> <span class="small muted">${esc(c.lowest.date)}</span></div>
        <div style="border-left:5px solid ${c.ran_out.length ? '#c0392b' : '#1e8449'};padding-left:8px"><div class="small muted">Did it run out?</div><b>${c.ran_out.length ? '❗ ' + c.ran_out.length + ' day(s) – ' + P(c.ran_out.reduce((t, x) => t + x.amount, 0)) + ' needed' : '✅ Never – the pool always had cash'}</b></div></div>
      ${c.ran_out.length ? `<div class="card-b small" style="background:#c0392b10">The cash (with the sales money back in) ran out on: ${c.ran_out.map(x => `<b>${esc(x.date)}</b> (${P(x.amount)})`).join(', ')}. From those dates ${c.funder ? '<b>' + esc(c.funder) + '</b>\'s' : 'the payer\'s'} money paid – his capital and share grow from that date.
        ${D.can_edit ? (c.funder ? `<button class="btn sm primary" data-fund="${c.venture_id}">Make his money-in lines</button>` : ' Choose who pays (Ventures › Edit).') : ''}</div>` : ''}
      <div class="tbl-wrap"><table class="t"><thead><tr><th>Month</th><th class="num">Money in</th><th class="num">Money out</th><th class="num">Paid in when it ran out</th><th class="num">Cash at month end</th></tr></thead><tbody>
      ${c.months.map(m => `<tr><td>${esc(m.month)}</td><td class="num">${P(m.in)}</td><td class="num">${P(m.out)}</td><td class="num">${m.funded ? P(m.funded) : ''}</td><td class="num" style="color:${m.end < 0 ? '#c0392b' : ''}"><b>${P(m.end)}</b></td></tr>`).join('') || '<tr><td colspan="5"><div class="empty">No cash line yet.</div></td></tr>'}</tbody></table></div>
      <details style="padding:6px 12px"><summary class="small">Every cash line (${c.lines.length})</summary><div class="tbl-wrap"><table class="t"><thead><tr><th>Date</th><th class="num">Amount</th><th>Counts as</th><th>Source</th><th>Ref / note</th><th></th></tr></thead><tbody>
      ${c.lines.map(l => `<tr style="${l.kind === 'PARTNER' ? 'opacity:.6' : ''}"><td>${esc(l.date)}</td><td class="num">${P(l.amount)}</td><td>${l.kind === 'PARTNER' ? 'partner money (not pool cash)' : 'pool cash'}${l.venture_id && l.venture_id !== c.venture_id ? ` <span class="small" style="color:${vColor(D.ventures.find(x => x.id === l.venture_id) || {})}">· ${esc((D.ventures.find(x => x.id === l.venture_id) || {}).name || '')}</span>` : ''}</td><td>${srcChip(l.source, D)}</td><td class="small">${esc(l.ref || '')} <span class="muted">${esc(l.note || '')}</span>${paperLink(l.paper)}</td>
        <td>${D.can_edit ? `<button class="btn sm" data-mk="${l.id}" data-k="${l.kind === 'PARTNER' ? 'TRADE' : 'PARTNER'}">${l.kind === 'PARTNER' ? 'Pool cash' : 'Partner money'}</button> <button class="btn sm" data-crv="${l.id}">Take out</button>` : ''}</td></tr>`).join('')}</tbody></table></div></details></div>`).join('');
    const post = async (url, body) => { try { toast((await api(url, { method: 'POST', body: body || {} })).message); page(); } catch (e) { toast(e.message, 'err'); } };
    $$('[data-bank]').forEach(b => b.onclick = () => post(`partner-capital/venture/${b.dataset.bank}/bank`));
    $$('[data-fund]').forEach(b => b.onclick = () => post(`partner-capital/venture/${b.dataset.fund}/fund`));
    $$('[data-mk]').forEach(b => b.onclick = () => post(`partner-capital/cash/${b.dataset.mk}/mark`, { kind: b.dataset.k }));
    $$('[data-crv]').forEach(b => b.onclick = () => core.miniForm('Take this cash line out', 'It stays in the history; the cash is worked out again.', [{ name: 'why', label: 'Why', required: true }], async v => { const r = await api(`partner-capital/cash/${b.dataset.crv}/reverse`, { method: 'POST', body: v }); page(); return r; }, 'Take out'));
    $$('[data-cadd]').forEach(b => b.onclick = () => formCash(+b.dataset.cadd));
  }

  function formCash(vid, pre) {
    const m = form('Cash line', '+ money came in (payouts) · − money went out (buying, costs). Partner money goes in Money & profit lines.', `<div style="display:grid;gap:10px">
      ${(() => { const kids = D.ventures.filter(x => x.parent_id === +vid); return kids.length ? field('Whose cash', `<select id="ccV"><option value="${vid}">${esc((D.ventures.find(x => x.id === +vid) || {}).name || 'The pool')} – the pool itself</option>${kids.map(x => `<option value="${x.id}">${esc(x.name)} – inside the pool (shows how much pool money it used)</option>`).join('')}</select>`) : ''; })()}
      ${field('Date', `<input type="date" id="ccD" value="${new Date().toISOString().slice(0, 10)}">`)}${field('Amount (£)', `<input type="number" step="0.01" id="ccA" placeholder="e.g. 7606 or −11532">`)}
      ${field('Where it comes from', `<select id="ccS">${Object.entries(D.sources).map(([k, v]) => `<option value="${k}" ${k === 'BANK' ? 'selected' : ''}>${esc(v[0])}</option>`).join('')}</select>`)}
      ${field('Reference', `<input id="ccR">`)}${field('Note', `<input id="ccN" placeholder="needed when typed by hand">`)}</div>`,
      ov => api('partner-capital/cash', { method: 'POST', body: { venture_id: ($('#ccV', ov) || {}).value || vid, ...pb(), date: $('#ccD', ov).value, amount: $('#ccA', ov).value, source: $('#ccS', ov).value, ref: $('#ccR', ov).value, note: $('#ccN', ov).value } }));
    if (pre) setv(m.ov, { date: '#ccD', amount: '#ccA', source: '#ccS', ref: '#ccR', note: '#ccN' }, pre);
  }

  // ---------- VAT by quarter and platform ----------
  function vat() {
    const V = D.vat || { periods: [] }, gbp = n => P(Math.round((n || 0) * 100));
    if (!V.periods.length) { $('#pcBody').innerHTML = `<div class="card" style="margin-top:10px"><div class="empty">${esc(V.error || 'No VAT period yet.')}</div></div>`; return; }
    $('#pcBody').innerHTML = `<div class="card" style="margin-top:10px"><div class="card-b small muted">Each VAT period of the company (${esc((V.plan || [])[2] || '')}): per platform its sales and the output VAT on its settlement reports; the input VAT from the bank lines; the net to pay. Each venture carries a share of the net by the sales of its shops – as the Partner Audit's "VAT share". Give a venture its shops (Ventures › Edit) to see its share.</div></div>
      ${V.periods.map(p => `<div class="card"><div class="card-h" style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:6px"><h3>${esc(p.from)} → ${esc(p.to)}</h3><span class="small">${p.all_locked ? '✅ every month locked' : '⏳ not every month locked yet'}${p.obligation ? ` · return ${esc(p.obligation.status || '')} · due ${esc(p.obligation.due || '')}` : ''}</span></div>
        <div class="tbl-wrap"><table class="t"><thead><tr><th>Platform</th><th class="num">Sales (incl VAT)</th><th class="num">Output VAT (reports)</th></tr></thead><tbody>
        ${p.platforms.map(r => `<tr><td>${esc(r.platform)}</td><td class="num">${gbp(r.sales)}</td><td class="num">${gbp(r.output_vat)}</td></tr>`).join('') || '<tr><td colspan="3" class="muted">No sales in this period.</td></tr>'}</tbody>
        <tfoot><tr><th>Output VAT</th><th></th><th class="num">${gbp(p.output_vat)}</th></tr><tr><th>− Input VAT (bank lines)</th><th></th><th class="num">${gbp(p.input_vat)}</th></tr><tr><th>= Net</th><th></th><th class="num"><b>${gbp(p.net)}</b></th></tr></tfoot></table></div>
        ${p.ventures.length ? `<div class="tbl-wrap"><table class="t"><thead><tr><th>Venture</th><th class="num">Its sales</th><th class="num">Share</th><th class="num">Its VAT share</th></tr></thead><tbody>${p.ventures.map(v => `<tr><td>${esc(v.name)}</td><td class="num">${gbp(v.sales)}</td><td class="num">${v.share_pct}%</td><td class="num">${gbp(v.vat_share)}</td></tr>`).join('')}</tbody></table></div>` : ''}</div>`).join('')}
      ${D.snapshot && D.snapshot.data && D.snapshot.data.pages && D.snapshot.data.pages.VAT ? '<div class="card"><div class="card-b small">The Partner Audit\'s own VAT figures are beside it: tab "Partner Audit 2026 figures" › VAT.</div></div>' : ''}`;
  }

  // ---------- statement ----------
  function statement() {
    const rows = D.statement.filter(r => (!F.venture || r.venture_id === +F.venture) && (!F.partner || r.party_id === +F.partner) && inRange(r.month)).sort((a, b) => a.venture_id - b.venture_id || a.name.localeCompare(b.name) || a.month.localeCompare(b.month));
    const sum = k => rows.reduce((t, r) => t + (r[k] || 0), 0);
    $('#pcBody').innerHTML = filterBar(false) + `<div class="card"><div class="card-b small muted">Each line: <b>opening + money in − money out ± moved between pool and venture + share of profit = closing</b>. "Share" is the part of that month's profit he got – by capital × days (who had how much money in, for how many days) or by the fixed %.</div>
      <div style="padding:0 12px 8px"><button class="btn sm" id="pcCsv">⬇ CSV</button></div>
      <div class="tbl-wrap"><table class="t"><thead><tr><th>Venture</th><th>Partner</th><th>Month</th><th class="num">Opening</th><th class="num">Money in</th><th class="num">Money out</th><th class="num">Moved pool ↔ venture</th><th class="num">Share %</th><th class="num">Profit share</th><th class="num">Closing</th></tr></thead><tbody>
      ${rows.map(r => `<tr><td>${esc(vName(r.venture_id))}</td><td>${esc(r.name)}</td><td>${esc(r.month)}</td><td class="num">${P(r.opening)}</td><td class="num">${r.in ? P(r.in) : ''}</td><td class="num">${r.out ? P(r.out) : ''}</td><td class="num">${r.join ? P(r.join) : ''}</td><td class="num">${r.pct !== null ? r.pct.toFixed(2) + '%' : ''}</td><td class="num" style="color:${r.profit < 0 ? '#c0392b' : ''}">${r.profit ? P(r.profit) : ''}</td><td class="num"><b>${P(r.closing)}</b></td></tr>`).join('') || '<tr><td colspan="10"><div class="empty">Nothing yet.</div></td></tr>'}
      </tbody><tfoot><tr><th colspan="4">Total of the lines shown</th><th class="num">${P(sum('in'))}</th><th class="num">${P(sum('out'))}</th><th class="num">${P(sum('join'))}</th><th></th><th class="num">${P(sum('profit'))}</th><th></th></tr></tfoot></table></div></div>`;
    wireFilters(statement);
    $('#pcCsv').onclick = () => { const head = ['Venture', 'Partner', 'Month', 'Opening', 'In', 'Out', 'Moved', 'Share %', 'Profit', 'Closing']; const csv = [head].concat(rows.map(r => [vName(r.venture_id), r.name, r.month, r.opening / 100, r.in / 100, r.out / 100, r.join / 100, r.pct ?? '', r.profit / 100, r.closing / 100])).map(a => a.map(x => `"${String(x).replace(/"/g, '""')}"`).join(',')).join('\n');
      const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv' })); a.download = 'partner-capital.csv'; a.click(); };
  }

  // ---------- products ----------
  function products() {
    $('#pcBody').innerHTML = `<div class="card" style="margin-top:10px"><div class="card-b small">Which products are the <b>partnership's</b> and which are an <b>owner's own stock</b>. When an owner's product sells in a partnership account it counts one of three ways: ${Object.entries(D.treatments).map(([k, t]) => `<div>• <b>${k}</b> – ${esc(t)}</div>`).join('')}</div>
      <div class="tbl-wrap"><table class="t"><thead><tr><th>Product</th><th>Found by the words</th><th>Whose</th><th>When sold in a partnership account</th><th>From → to</th><th>Note</th><th></th></tr></thead><tbody>
      ${D.products.map(p => `<tr><td><b>${esc(p.name)}</b></td><td class="small">${esc(p.words)}</td><td>${p.owner_party_id ? '👤 ' + esc(p.owner) : '🤝 The partnership'}</td><td>${p.owner_party_id ? `<span class="chip">${esc(p.treatment)}</span> <span class="small muted">${esc(D.treatments[p.treatment])}</span>` : '<span class="small muted">its own sale – shared by the venture\'s partners</span>'}</td><td class="small">${esc(p.from || '')}${p.to ? ' → ' + esc(p.to) : ''}</td><td class="small muted">${esc(p.note || '')}</td><td>${D.can_edit ? `<button class="btn sm" data-ep="${p.id}">Edit</button>` : ''}</td></tr>`).join('')}</tbody></table></div></div>`;
    $$('[data-ep]').forEach(b => b.onclick = () => formProduct(D.products.find(p => p.id === +b.dataset.ep)));
    const os = D.owner_sales || [], sum = k => os.reduce((t, r) => t + r[k], 0);
    $('#pcBody').insertAdjacentHTML('beforeend', `<div class="card"><div class="card-h" style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap"><h3>Owners' products sold in partnership accounts</h3>
      ${D.can_edit ? '<span><button class="btn sm" id="osPull" title="From the sales of each venture\'s shops, by the product\'s words">⟳ Work out from the sales</button> <button class="btn sm" id="osAdd">+ Type a month</button></span>' : ''}</div>
      <div class="card-b small muted">Owed to the owner = by the treatment: COST = units × landed cost · SHARE = landed cost + his % of (money after fees − landed cost) · OWNER = all the money after fees. Switch a product's treatment and every month is worked out again.</div>
      ${D.products.filter(p => p.owner_party_id).map(p => `<div style="padding:4px 12px" class="small"><b>${esc(p.name)}</b> (${esc(p.owner)}): ${Object.keys(D.treatments).map(t => `<button class="btn sm ${p.treatment === t ? 'primary' : ''}" data-tr="${p.id}" data-t="${t}" ${D.can_edit ? '' : 'disabled'}>${t}</button>`).join(' ')}</div>`).join('')}
      <div class="tbl-wrap"><table class="t"><thead><tr><th>Month</th><th>Product</th><th>Owner</th><th>Sold by</th><th class="num">Units</th><th class="num">Sales</th><th class="num">After fees</th><th class="num">Landed each</th><th>Treatment</th><th class="num">Owed to owner</th><th class="num">Partnership keeps</th><th>Source</th></tr></thead><tbody>
      ${os.map(r => `<tr><td>${esc(r.month)}</td><td>${esc(r.product)}</td><td>${esc(r.owner || '')}</td><td>${esc(r.venture || '')}</td><td class="num">${r.units}</td><td class="num">${P(r.sales)}</td><td class="num">${P(r.net)}</td><td class="num">${P(r.landed_each)}</td><td>${esc(r.treatment)}${r.treatment === 'SHARE' ? ' ' + (r.owner_share_pct ?? 50) + '%' : ''}</td><td class="num"><b>${P(r.owed)}</b></td><td class="num">${P(r.partnership_keeps)}</td><td>${srcChip(r.source, D)}${paperLink(r.paper)}</td></tr>`).join('') || '<tr><td colspan="12"><div class="empty">Nothing yet – choose each owner product\'s owner and landed cost, then ⟳.</div></td></tr>'}
      </tbody><tfoot><tr><th colspan="4">Total</th><th class="num">${sum('units')}</th><th class="num">${P(sum('sales'))}</th><th class="num">${P(sum('net'))}</th><th></th><th></th><th class="num">${P(sum('owed'))}</th><th class="num">${P(sum('partnership_keeps'))}</th><th></th></tr></tfoot></table></div></div>`);
    if ($('#osPull')) $('#osPull').onclick = async () => { try { toast((await api('partner-capital/owner-sales/pull', { method: 'POST', body: {} })).message); page(); } catch (e) { toast(e.message, 'err'); } };
    if ($('#osAdd')) $('#osAdd').onclick = () => formOwnerSale();
    $$('[data-tr]').forEach(b => b.onclick = async () => { try { toast((await api(`partner-capital/product/${b.dataset.tr}/treatment`, { method: 'POST', body: { treatment: b.dataset.t } })).message); page(); } catch (e) { toast(e.message, 'err'); } });
  }

  function formOwnerSale(pre) {
    const own = D.products.filter(p => p.owner_party_id); if (!own.length) return toast('First choose the owner of a product (Edit › Whose stock)', 'err');
    const m = form('An owner product\'s month', 'e.g. from a report or the Partner Audit – the owed amount is worked out by the treatment.', `<div style="display:grid;gap:10px">
      ${field('Product', `<select id="osP">${own.map(p => `<option value="${p.id}">${esc(p.name)} (${esc(p.owner)})</option>`).join('')}</select>`)}
      ${field('Sold by', `<select id="osV"><option value="">—</option>${D.ventures.map(v => `<option value="${v.id}">${esc(v.name)}</option>`).join('')}</select>`)}
      ${field('Month', `<input type="month" id="osM" value="${new Date().toISOString().slice(0, 7)}">`)}
      ${field('Units sold', `<input type="number" id="osU" min="1">`)}${field('Sales (£)', `<input type="number" step="0.01" id="osS">`)}${field('Money after fees (£)', `<input type="number" step="0.01" id="osN">`)}
      ${field('Landed cost of one (£)', `<input type="number" step="0.0001" id="osL">`, 'Empty = the product\'s own landed cost.')}
      ${field('Treatment', `<select id="osT">${Object.entries(D.treatments).map(([k, t]) => `<option value="${k}">${k} – ${esc(t)}</option>`).join('')}</select>`)}
      ${field('Where it comes from', `<select id="osSr">${Object.entries(D.sources).map(([k, v]) => `<option value="${k}" ${k === 'REPORT' ? 'selected' : ''}>${esc(v[0])}</option>`).join('')}</select>`)}
      ${field('Note', `<input id="osX">`)}
      <div class="small" id="osHint" style="color:#1f6fb2"></div></div>`,
      ov => api('partner-capital/owner-sales', { method: 'POST', body: { product_id: $('#osP', ov).value, venture_id: $('#osV', ov).value || null, month: $('#osM', ov).value, ...pb(), units: $('#osU', ov).value, sales: $('#osS', ov).value, net: $('#osN', ov).value, landed_each: $('#osL', ov).value || undefined, treatment: $('#osT', ov).value, source: $('#osSr', ov).value, note: $('#osX', ov).value } }));
    const prod = () => D.products.find(p => p.id === +$('#osP', m.ov).value) || {};
    const hint = () => { const p = prod(), u = +$('#osU', m.ov).value || 0, n = Math.round((+$('#osN', m.ov).value || 0) * 100), l = Math.round((+$('#osL', m.ov).value || (p.landed_each || 0) / 100) * 100), t = $('#osT', m.ov).value, c = u * l;
      const owed = t === 'OWNER' ? n : t === 'SHARE' ? c + Math.round((n - c) * (p.owner_share_pct ?? 50) / 100) : c; $('#osHint', m.ov).textContent = u ? `Owed to the owner ${P(owed)} · the partnership keeps ${P(n - owed)}` : ''; };
    $('#osT', m.ov).value = prod().treatment || 'COST'; $('#osP', m.ov).onchange = () => { $('#osT', m.ov).value = prod().treatment || 'COST'; hint(); };
    $$('input,select', m.ov).forEach(el => el.addEventListener('input', hint));
    if (pre) { setv(m.ov, { product_id: '#osP', venture_id: '#osV', month: '#osM', units: '#osU', sales: '#osS', net: '#osN', source: '#osSr', note: '#osX' }, pre); $('#osT', m.ov).value = prod().treatment || 'COST'; hint(); }
  }

  // ---------- the Partner Audit's own figures ----------
  function audit() {
    const s = D.snapshot; if (!s) { $('#pcBody').innerHTML = '<div class="card" style="margin-top:10px"><div class="empty">The Partner Audit 2026 figures are not brought in yet.</div></div>'; return; }
    const d = s.data || {}, tbl = (head, rows) => `<div class="tbl-wrap"><table class="t"><thead><tr>${head.map(h => `<th>${esc(h)}</th>`).join('')}</tr></thead><tbody>${rows.map(r => `<tr>${r.map((c, i) => `<td class="${i && /^[−\-(]?£|^\(?£|^\d/.test(String(c)) ? 'num' : ''}">${esc(c)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`;
    const ours = Object.fromEntries((D.with_capital || []).map(p => [p.name.toLowerCase(), D.ventures.reduce((t, v) => t + ((v.partners.find(x => x.id === p.id) || {}).capital || 0), 0)]));
    $('#pcBody').innerHTML = `<div class="card" style="margin-top:10px;border-left:5px solid #6c3483"><div class="card-b"><b>${esc(s.title)}</b> – the owner's own audit, kept here exactly as it was read on ${esc(String(s.taken_at).slice(0, 16))} (read only; the original app was only looked at, nothing changed there). <span class="small muted">${esc(s.source)}</span></div></div>
      ${d.headline ? `<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px">${d.headline.map(([k, v, sub]) => `<div class="card" style="margin:0;padding:12px"><div class="small muted">${esc(k)}</div><div style="font-size:22px;font-weight:700">${esc(v)}</div><div class="small muted">${esc(sub || '')}</div></div>`).join('')}</div>` : ''}
      ${d.story ? `<div class="card"><div class="card-h"><h3>The story</h3></div>${tbl(['#', 'Step', 'What', 'Amount'], d.story)}</div>` : ''}
      ${d.partners ? `<div class="card"><div class="card-h"><h3>Who owns it (30 Nov 2026)</h3><span class="small muted">beside it: the same person's capital in MoreOrderz now</span></div>${tbl(d.partners_head.concat(['MoreOrderz now']), d.partners.map(r => r.concat([ours[String(r[0]).toLowerCase()] !== undefined ? P(ours[String(r[0]).toLowerCase()]) : '—'])))}</div>` : ''}
      ${d.vat_quarters ? `<div class="card"><div class="card-h"><h3>VAT – ${esc(d.vat_company || '')}</h3></div>${tbl(['Quarter', 'Box 5', 'State'], d.vat_quarters)}${d.vat_platforms ? tbl(['Platform', 'Sales incl VAT', 'VAT on sales', 'VAT back', 'To pay'], d.vat_platforms) : ''}${d.vat_in_audit ? tbl(['Quarter', 'VAT cost in the audit', 'Amazon share', 'Vartleaves share', 'Source'], d.vat_in_audit) : ''}</div>` : ''}
      ${d.proofs ? `<div class="card"><div class="card-h"><h3>Its proofs</h3></div>${tbl(['Proof', 'Difference', 'Result'], d.proofs)}</div>` : ''}
      ${d.issues ? `<div class="card"><div class="card-h"><h3>Its open issues</h3></div>${tbl(['Issue', 'Impact', 'Default used'], d.issues)}</div>` : ''}
      ${d.checks ? `<div class="card"><div class="card-h"><h3>Its checks</h3></div>${tbl(['Check', 'Way 1', 'Way 2', 'Difference'], d.checks)}</div>` : ''}
      ${d.pages ? `<div class="card" style="padding:8px 12px;display:flex;gap:6px;flex-wrap:wrap">${Object.keys(d.pages).map((k, i) => `<button class="btn sm" data-pg="${i}">${esc(k)}</button>`).join('')}</div><div id="pcPg"></div>` : ''}`;
    if (d.pages) {
      const keys = Object.keys(d.pages), show = i => { $$('#pcBody [data-pg]').forEach(b => b.classList.toggle('primary', +b.dataset.pg === i));
        $('#pcPg').innerHTML = (d.pages[keys[i]] || []).filter(t => t.length).map(t => `<div class="card">${tbl(t[0], t.slice(1))}</div>`).join('') || '<div class="card"><div class="empty">This page has no table – only text.</div></div>'; };
      $$('#pcBody [data-pg]').forEach(b => b.onclick = () => show(+b.dataset.pg)); show(0);
    }
  }

  // ---------- print (owner 20-12 01:44: a print-out for any partner) ----------
  function printOut(title, html) {
    const w = window.open('', '_blank'); if (!w) return toast('Allow pop-ups for this site to print', 'err');
    w.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>${esc(title)}</title><style>body{font:12px/1.45 system-ui,Arial,sans-serif;color:#111;margin:24px}h1{font-size:20px;margin:0 0 4px}h2{font-size:15px;margin:18px 0 6px}.muted{color:#666}table{border-collapse:collapse;width:100%;margin:6px 0 12px}th,td{border:1px solid #ccc;padding:4px 6px;text-align:left;vertical-align:top}th{background:#f3f4f6}.num{text-align:right;white-space:nowrap}.sign{display:flex;gap:40px;margin-top:40px}.sign div{flex:1;border-top:1px solid #333;padding-top:4px}button,.btn,details summary,[data-rv],[data-crv],[data-mk]{display:none!important}@media print{body{margin:10mm}}</style></head><body>
      <h1>${esc(title)}</h1><div class="muted">MoreOrderz · printed ${new Date().toLocaleString('en-GB')} · every figure shows its source</div>${html}</body></html>`);
    w.document.close(); setTimeout(() => { w.focus(); w.print(); }, 400);
  }
  function printAsk() {
    const ps = D.with_capital || [];
    const m = modal('Print', 'Choose what to print.', `<div style="display:grid;gap:8px"><button class="btn" data-pr="tab" style="text-align:left;padding:10px"><b>🖨 This tab as it is</b><div class="small muted">${esc((TABS.find(t => t[0] === T) || [])[1] || '')} – with the filters you chose</div></button>
      ${ps.length ? `<div class="card" style="margin:0;padding:10px"><b>👤 A partner's capital statement</b><div class="small muted">Each venture: opening, money in / out, moved, share %, profit, closing – with a signature line.</div>
        <div style="display:flex;gap:8px;margin-top:8px;flex-wrap:wrap"><select id="prP" style="flex:1;min-width:160px">${ps.map(p => `<option value="${p.id}">${esc(p.name)}</option>`).join('')}</select><button class="btn primary" data-pr="partner">Print</button></div></div>` : ''}</div>`, '');
    $$('[data-pr]', m.ov).forEach(b => b.onclick = () => { if (b.dataset.pr === 'tab') { m.close(); return printOut('Partner capital – ' + ((TABS.find(t => t[0] === T) || [])[1] || ''), $('#pcBody').innerHTML); }
      const pid = +$('#prP', m.ov).value, p = ps.find(x => x.id === pid) || {}; m.close(); printOut('Capital statement – ' + p.name, statementHtml(pid)); });
  }
  function statementHtml(pid) {
    const rows = D.statement.filter(r => r.party_id === pid && inRange(r.month)), byV = {};
    rows.forEach(r => (byV[r.venture_id] = byV[r.venture_id] || []).push(r));
    const total = D.ventures.reduce((t, v) => t + ((v.partners.find(x => x.id === pid) || {}).capital || 0), 0);
    return `<h2>Summary</h2><table><tr><th>Venture</th><th class="num">Capital now</th><th class="num">Share of the venture</th><th class="num">Profit share in the period</th></tr>
      ${D.ventures.filter(v => byV[v.id] || v.partners.some(x => x.id === pid)).map(v => { const p = v.partners.find(x => x.id === pid) || {}; return `<tr><td>${esc(v.name)}</td><td class="num">${P(p.capital || 0)}</td><td class="num">${p.pct ?? 0}%</td><td class="num">${P(p.profit || 0)}</td></tr>`; }).join('')}
      <tr><th>Total</th><th class="num">${P(total)}</th><th></th><th class="num">${P(rows.reduce((t, r) => t + r.profit, 0))}</th></tr></table>
      ${Object.entries(byV).map(([v, rs]) => `<h2>${esc(vName(v))}</h2><table><tr><th>Month</th><th class="num">Opening</th><th class="num">Money in</th><th class="num">Money out</th><th class="num">Moved pool ↔ venture</th><th class="num">Share %</th><th class="num">Profit share</th><th class="num">Closing</th></tr>
        ${rs.sort((a, b) => a.month.localeCompare(b.month)).map(r => `<tr><td>${esc(r.month)}</td><td class="num">${P(r.opening)}</td><td class="num">${r.in ? P(r.in) : ''}</td><td class="num">${r.out ? P(r.out) : ''}</td><td class="num">${r.join ? P(r.join) : ''}</td><td class="num">${r.pct !== null ? r.pct.toFixed(2) + '%' : ''}</td><td class="num">${r.profit ? P(r.profit) : ''}</td><td class="num"><b>${P(r.closing)}</b></td></tr>`).join('')}</table>`).join('')}
      <div class="muted">Checks: ${D.proofs.every(p => p.ok) ? `all ${D.proofs.length} match to the penny ✓` : D.proofs.filter(p => !p.ok).map(p => '✗ ' + esc(p.check) + ' (' + P(p.a - p.b) + ')').join(' · ')}${D.confidence ? ` · ${D.confidence.pct}% of £ straight from reports` : ''}</div>
      <div class="sign"><div>Partner</div><div>For the partnership</div><div>Date</div></div>`;
  }

  // ---------- forms ----------
  function form(title, sub, body, save) {
    if (PAPER) body = `<div class="card" style="margin:0 0 10px;padding:8px 10px;border-left:5px solid #1f6fb2;background:#1f6fb20f"><b>📄 Filled from paper #${PAPER.id}</b> – check each box, change what is wrong, then Save. The paper is kept with the line and in Documents. <a href="/api/intake/${PAPER.id}/file" target="_blank">Open the paper</a></div>` + body;
    const m = modal(title, sub, body, '<button class="btn" data-x>Cancel</button><button class="btn primary" data-ok>Save</button>');
    $('[data-x]', m.ov).onclick = () => { PAPER = null; m.close(); };
    const x = $('.x', m.ov); if (x) x.addEventListener('click', () => { PAPER = null; });
    wireNewP(m.ov);
    $('[data-ok]', m.ov).onclick = async () => { const miss = missing(m.ov); if (miss.length) return toast('Fill in first: ' + miss.join(', '), 'err'); try { const r = await save(m.ov); PAPER = null; toast(r.message || 'Saved'); m.close(); page(); } catch (e) { toast(e.message, 'err'); } };
    return m;
  }
  // Form Standard: these boxes must be filled – marked * and checked before the form is sent.
  const MUST = ['Date', 'Amount (£)', 'Name', 'Month', 'Venture', 'Product', 'Split by', 'What is it', 'Where is it', 'Person', 'From month', 'What for', 'Account'];
  const field = (label, html, help) => { const req = MUST.includes(label); return `<label style="display:flex;flex-direction:column;gap:3px" ${req ? `data-req="${label}"` : ''}><span class="small"><b>${label}</b>${req ? ' <span style="color:#c0392b">*</span>' : ''}</span>${html}${help ? `<span class="small muted">${help}</span>` : ''}</label>`; };
  const missing = ov => $$('[data-req]', ov).filter(l => l.offsetParent !== null).filter(l => { const i = $('input,select,textarea', l); const empty = !i || String(i.value).trim() === ''; if (i) i.style.outline = empty ? '2px solid #c0392b' : ''; return empty; }).map(l => l.dataset.req);
  const multi = (name, list, picked) => `<div data-multi="${name}" style="border:1px solid var(--line);border-radius:8px;padding:6px;max-height:220px;overflow:auto"><div style="display:flex;gap:6px;margin-bottom:4px"><input placeholder="Find…" data-mq style="flex:1"><button type="button" class="btn sm" data-all>All</button><button type="button" class="btn sm" data-none>None</button></div>${list.map(([v, t]) => `<label class="small" style="display:flex;gap:6px;align-items:center;padding:2px 0" data-row><input type="checkbox" value="${esc(v)}" ${(picked.includes(+v) || picked.includes(v)) ? 'checked' : ''}> ${esc(t)}</label>`).join('')}</div>`;
  const wireMulti = ov => $$('[data-multi]', ov).forEach(box => { $('[data-mq]', box).oninput = e => $$('[data-row]', box).forEach(r => r.hidden = !r.textContent.toLowerCase().includes(e.target.value.toLowerCase())); $('[data-all]', box).onclick = () => $$('[data-row]:not([hidden]) input', box).forEach(c => c.checked = true); $('[data-none]', box).onclick = () => $$('input[type=checkbox]', box).forEach(c => c.checked = false); });
  const picked = (ov, name) => $$(`[data-multi="${name}"] input[type=checkbox]:checked`, ov).map(c => +c.value);

  function formVenture(v) {
    v = v || {}; const sc = v.scope || {};
    const m = form(v.id ? 'Change venture' : 'New venture or pool', 'A pool holds the partners\' money; a venture inside it is paid from the pool.', `<div style="display:grid;gap:10px">
      ${field('Name', `<input id="fvN" value="${esc(v.name || '')}" placeholder="e.g. Vartleaves, TikTok, Amazon">`)}
      ${field('Inside which pool', `<select id="fvP"><option value="">— none: it is a pool itself (or stands beside one) —</option>${D.ventures.filter(x => x.id !== v.id).map(x => `<option value="${x.id}" ${x.id === v.parent_id ? 'selected' : ''}>${esc(x.name)}</option>`).join('')}</select>`, 'TikTok, OnBuy, eBay, Temu: inside the pool. Amazon with its own 5 investors: none.')}
      ${field('Profit shared by', `<select id="fvM"><option value="CAPITAL" ${v.method !== 'FIXED' ? 'selected' : ''}>Capital × days – whose money is in it, for how long (suggested)</option><option value="FIXED" ${v.method === 'FIXED' ? 'selected' : ''}>A fixed % per partner (an agreement)</option><option value="POOL" ${v.method === 'POOL' ? 'selected' : ''}>On the pool's money – profit by its partners' pool capital × days (the pool's money is not moved; the profit is this venture's own)</option></select>`, 'e.g. Amazon (5 investors) and Vartleaves trading (Omer + Aashiq) both run on the one pool: choose "On the pool\'s money" and tick their partners.')}
      ${field('Since', `<input type="date" id="fvS" value="${esc(v.start || '2026-01-01')}">`)}
      ${field('Its shops (their locked months bring its profit)', multi('shops', D.shops.map(s => [s.id, s.name]), sc.shops || []), 'Tick one or many; "All" ticks the ones shown.')}
      ${field('Opening cash of the pool (£)', `<input type="number" step="0.01" id="fvOc" value="${v.opening_cash != null ? v.opening_cash / 100 : ''}" placeholder="e.g. 23400 – the cash part of the opening">`, 'Only for a pool: the cash it had on its start date (the rest was goods). Then its cash is watched day by day.')}
      ${field('Opening goods of the pool (£)', `<input type="number" step="0.01" id="fvOg" value="${v.opening_goods != null ? v.opening_goods / 100 : ''}" placeholder="e.g. 31655 – stock on the start date">`, 'Cash + goods = the opening (e.g. 23,400 + 31,655 = 55,055 on 1 Jan 2026).')}
      ${field('Who pays when the pool\'s cash runs out', `<select id="fvF"><option value="">— nobody chosen —</option>${pOpts(v.funder_party_id)}</select>${newP('fvF')}`, 'From the day the cash (with the sales money back in) runs out, his money paid – his capital and share grow from that date.')}
      ${field('Its bank accounts (bring their lines as pool cash)', multi('banks', (D.banks || []).map(b => [b.id, b.name]), sc.banks || []))}
      ${field('Colour', `<input type="color" id="fvC" value="${esc(v.color || '#1f6fb2')}">`, 'Its colour everywhere on this page.')}
      ${field('Note', `<input id="fvO" value="${esc(v.note || '')}">`)}</div>`,
      ov => api('partner-capital/venture' + (v.id ? '/' + v.id : ''), { method: 'POST', body: { name: $('#fvN', ov).value, parent_id: $('#fvP', ov).value || null, method: $('#fvM', ov).value, start: $('#fvS', ov).value, shops: picked(ov, 'shops'), color: $('#fvC', ov).value, note: $('#fvO', ov).value, opening_cash: $('#fvOc', ov).value, opening_goods: $('#fvOg', ov).value, funder_party_id: $('#fvF', ov).value || null, banks: picked(ov, 'banks') } }));
    wireMulti(m.ov);
  }

  function formMember(ventureId) {
    const v = D.ventures.find(x => x.id === +ventureId) || D.ventures[0]; if (!v) return toast('Add a venture first', 'err');
    const m = form('Partners to a venture', 'Tick one or many. In a venture inside a pool they can bring a share of their pool capital.', `<div style="display:grid;gap:10px">
      ${field('Venture', `<select id="fmV">${D.ventures.map(x => `<option value="${x.id}" ${x.id === v.id ? 'selected' : ''}>${esc(x.name)}</option>`).join('')}</select>`)}
      ${field('Partners', multi('parties', D.partners.map(p => [p.id, (p.is_partner ? '⭐ ' : '') + p.name]), []) + newP('parties'))}
      ${field('From', `<input type="date" id="fmF" value="${new Date().toISOString().slice(0, 10)}">`)}
      ${field('Fixed % (only for a fixed-% venture)', `<input type="number" step="0.0001" min="0" max="100" id="fmP" placeholder="e.g. 50">`)}
      ${field('They bring this % of their capital in the pool', `<input type="number" step="0.01" min="0" max="100" id="fmJ" placeholder="e.g. 100 = all of it, 50 = half">`, 'Leave empty when they bring new money instead (add it as "Money put in").')}
      <div class="small" id="fmHint" style="color:#1f6fb2"></div></div>`,
      ov => api('partner-capital/member', { method: 'POST', body: { venture_id: $('#fmV', ov).value, party_ids: picked(ov, 'parties'), from: $('#fmF', ov).value, fixed_pct: $('#fmP', ov).value, join_pct: $('#fmJ', ov).value } }));
    wireMulti(m.ov);
    const hint = () => { const vv = D.ventures.find(x => x.id === +$('#fmV', m.ov).value); $('#fmHint', m.ov).textContent = vv && vv.method === 'FIXED' ? 'This venture shares by fixed % – type each partner\'s % (all together should be 100%).' : (vv && vv.parent_id ? `Inside ${vName(vv.parent_id)}: "bring %" moves that part of each one's pool capital here on the From date.` : 'A pool: add their opening capital next (Money & profit lines › Opening capital).'); };
    $('#fmV', m.ov).onchange = hint; hint();
  }

  function formEvent(pre) {
    if (!D.ventures.length) return toast('Add a venture first', 'err');
    const m = form('Money or profit line', 'A line is a fact: it is never changed, only taken out by a reversal.', `<div style="display:grid;gap:10px">
      ${field('Venture', `<select id="feV">${D.ventures.map(x => `<option value="${x.id}" ${String(x.id) === String(F.venture) ? 'selected' : ''}>${esc(x.name)}</option>`).join('')}</select>`)}
      ${field('What happened', `<select id="feK">${Object.entries(D.kinds).map(([k, l]) => `<option value="${k}">${esc(l)}</option>`).join('')}</select>`, '<span id="feKh"></span>')}
      <div id="fePw">${field('Whose', `<select id="feP"><option value="">—</option>${pOpts(null)}</select>${newP('feP')}`)}</div>
      <div id="feAw">${field('Amount (£)', `<input type="number" step="0.01" id="feA" placeholder="e.g. 17000 or −250 for a loss">`)}</div>
      <div id="fePcw" hidden>${field('% of his capital that moves', `<input type="number" step="0.01" min="0" max="100" id="fePc">`)}</div>
      ${field('Date', `<input type="date" id="feD" value="${new Date().toISOString().slice(0, 10)}">`, 'A month\'s profit is put on the last day of its month by itself.')}
      ${field('Where it comes from', `<select id="feS">${Object.entries(D.sources).map(([k, v]) => `<option value="${k}" ${k === 'REPORT' ? 'selected' : ''}>${esc(v[0])}</option>`).join('')}</select>`)}
      ${field('Proof / reference', `<input id="feR" placeholder="e.g. bank line 12 Mar, OnBuy balance report Jun">`)}
      ${field('Note', `<input id="feN" placeholder="needed when typed by hand">`)}</div>`,
      ov => api('partner-capital/event', { method: 'POST', body: { venture_id: $('#feV', ov).value, kind: $('#feK', ov).value, party_id: $('#feP', ov).value || null, amount: $('#feA', ov).value, ...pb(), scenario: SC, pct: $('#fePc', ov).value || null, date: $('#feD', ov).value, source: $('#feS', ov).value, ref: $('#feR', ov).value, note: $('#feN', ov).value } }));
    const sync = () => { const k = $('#feK', m.ov).value; $('#feKh', m.ov).textContent = KIND_HELP[k] || ''; $('#fePw', m.ov).hidden = k === 'PROFIT'; $('#feAw', m.ov).hidden = k === 'JOIN' || k === 'LEAVE'; $('#fePcw', m.ov).hidden = !(k === 'JOIN' || k === 'LEAVE'); };
    if (pre) setv(m.ov, { venture_id: '#feV', kind: '#feK', party_id: '#feP', amount: '#feA', date: '#feD', source: '#feS', ref: '#feR', note: '#feN' }, pre);
    $('#feK', m.ov).onchange = sync; sync();
  }

  function formShared() {
    if (D.ventures.length < 2) return toast('Make at least two ventures first', 'err');
    const m = form('A shared cost', 'One bill that belongs to several ventures (software, rent, a VA, the accountant). Each venture gets a minus profit line for its part – the parts add up to the penny.', `<div style="display:grid;gap:10px">
      ${field('What is it', `<input id="scN" placeholder="e.g. Seller Board – December">`)}
      ${field('Amount (£)', `<input type="number" step="0.01" id="scA">`)}${field('Month', `<input type="month" id="scM" value="${new Date().toISOString().slice(0, 7)}">`)}
      ${field('Split between', multi('scv', D.ventures.map(v => [v.id, v.name]), D.ventures.map(v => v.id)))}
      ${field('Split by', `<select id="scB">${Object.entries(D.bases || {}).map(([k, t]) => `<option value="${k}">${esc(t)}</option>`).join('')}</select>`)}
      <div id="scPc" hidden></div><div id="scPv" class="small"></div></div>`,
      ov => api('partner-capital/shared-cost', { method: 'POST', body: body(ov) }));
    const body = ov => { const vs = picked(ov, 'scv'), pc = {}; $$('[data-pc]', ov).forEach(i => pc[i.dataset.pc] = +i.value || 0); return { note: $('#scN', ov).value, amount: $('#scA', ov).value, month: $('#scM', ov).value, ventures: vs, basis: $('#scB', ov).value, pcts: pc, scenario: SC, ...pb() }; };
    const pcs = () => { const fx = $('#scB', m.ov).value === 'FIXED', vs = picked(m.ov, 'scv'); $('#scPc', m.ov).hidden = !fx; if (fx) $('#scPc', m.ov).innerHTML = vs.map(v => `<label class="small" style="display:flex;gap:8px;align-items:center;margin:3px 0"><span style="flex:1">${esc(vName(v))}</span><input type="number" step="0.01" data-pc="${v}" value="${(100 / vs.length).toFixed(2)}" style="width:90px"> %</label>`).join(''); };
    let t; const prev = () => { clearTimeout(t); t = setTimeout(async () => { const b = body(m.ov); if (!(+b.amount > 0) || b.ventures.length < 2) { $('#scPv', m.ov).textContent = 'Type the amount and choose two or more ventures to see the split.'; return; }
      try { const r = await api('partner-capital/shared-cost', { method: 'POST', body: { ...b, preview: 1 } }); $('#scPv', m.ov).innerHTML = `<table class="t"><thead><tr><th>Venture</th><th class="num">Basis</th><th class="num">Share</th><th class="num">Its part</th></tr></thead><tbody>${r.parts.map(x => `<tr><td>${esc(x.name)}</td><td class="num">${x.weight}</td><td class="num">${x.pct}%</td><td class="num"><b>${P(x.amount)}</b></td></tr>`).join('')}</tbody><tfoot><tr><th colspan="3">Total ${r.proof ? '✅ equal to the penny' : '❌'}</th><th class="num">${P(r.amount)}</th></tr></tfoot></table>`; }
      catch (e) { $('#scPv', m.ov).innerHTML = `<span style="color:#c0392b">${esc(e.message)}</span>`; } }, 300); };
    $('#scB', m.ov).onchange = () => { pcs(); prev(); }; m.ov.addEventListener('input', prev); m.ov.addEventListener('change', e => { if (e.target.type === 'checkbox') { pcs(); prev(); } }); pcs(); prev();
  }

  function formProduct(p) {
    p = p || {};
    form(p.id ? 'Change product' : 'New product', 'Whose stock it is, and how it counts when it sells in a partnership account.', `<div style="display:grid;gap:10px">
      ${field('Product', `<input id="fpN" value="${esc(p.name || '')}" placeholder="e.g. Window handles">`)}
      ${field('Words that find it in SKUs and titles', `<input id="fpW" value="${esc(p.words || '')}" placeholder="e.g. window handle | handle lock">`, 'Separate with |')}
      ${field('Whose stock', `<select id="fpO"><option value="">🤝 The partnership's</option>${pOpts(p.owner_party_id, '👤 ')}</select>${newP('fpO')}`)}
      ${field('When an owner\'s product sells in a partnership account', `<select id="fpT">${Object.entries(D.treatments).map(([k, t]) => `<option value="${k}" ${k === (p.treatment || 'SHARE') ? 'selected' : ''}>${k} – ${esc(t)}</option>`).join('')}</select>`)}
      ${field('Landed cost of one sold unit (£)', `<input type="number" step="0.0001" id="fpL" value="${p.landed_each != null ? p.landed_each / 100 : ''}" placeholder="e.g. 2.12 for a pack of 2">`, 'Buying + freight of the arrived orders ÷ units. A pack of 2 = two units\' cost.')}
      ${field('Owner\'s % of the profit (only for SHARE)', `<input type="number" step="0.01" min="0" max="100" id="fpS" value="${p.owner_share_pct ?? ''}" placeholder="e.g. 50">`)}
      ${field('From', `<input type="date" id="fpF" value="${esc(p.from || '')}">`)}${field('To', `<input type="date" id="fpTo" value="${esc(p.to || '')}">`)}
      ${field('Note', `<input id="fpX" value="${esc(p.note || '')}">`)}</div>`,
      ov => api('partner-capital/product' + (p.id ? '/' + p.id : ''), { method: 'POST', body: { name: $('#fpN', ov).value, words: $('#fpW', ov).value, owner_party_id: $('#fpO', ov).value || null, treatment: $('#fpT', ov).value, landed_each: $('#fpL', ov).value, owner_share_pct: $('#fpS', ov).value, from: $('#fpF', ov).value, to: $('#fpTo', ov).value, note: $('#fpX', ov).value } }));
  }

  return { page };
};
