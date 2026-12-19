/* MoreOrderz – tools on every screen (owner 20-12 02:49, his Partner Audit as the reference, taken further):
   • right-click (or long-press on a phone) anything: 🧮 calculator & converter, 📅 calendar with that day's rates, 🖍 highlight, ✅ right / ❌ wrong, 📝 note, 📋 copy;
   • the converter uses the rate OF THE DATE (the row's date, or any date you pick) – the latest rate on or before it, with its own date shown;
   • a click on a date in a table opens the calendar; Alt + C opens the calculator anywhere; Shift + right-click keeps the browser's own menu;
   • marks are kept per screen and seen by the team ("🖍 n marks" at the bottom) – done when sorted, the history keeps them. */
(window.MO.mods = window.MO.mods || {}).tools = function (core) {
  const { $, $$, esc, api, toast } = core;
  const CUR = { GBP: '£', USD: '$', EUR: '€', CNY: '¥', CAD: 'C$', PKR: 'Rs ', AED: 'AED ' };
  const COLORS = { yellow: '#fde68a', green: '#bbf7d0', red: '#fecaca', blue: '#bfdbfe' };
  const DATE_RE = /^(\d{4}-\d{2}-\d{2})(?:[ T]\d{2}:\d{2}.*)?$|^(\d{1,2})[ \/.-]([A-Za-z]{3,9}|\d{1,2})[ \/.-](\d{4})$/;
  const route = () => (location.hash || '#/').split('?')[0];
  let MARKS = [], marksFor = null, rateCache = {}, pop = null;

  const css = `.mt-pop{position:fixed;z-index:9999;background:var(--card,#fff);color:inherit;border:1px solid var(--line,#d1d5db);border-radius:12px;box-shadow:0 12px 32px rgba(0,0,0,.18);padding:10px;max-width:min(380px,94vw);max-height:86vh;overflow:auto;font-size:13px}
    .mt-menu button{display:flex;gap:8px;align-items:center;width:100%;text-align:left;background:none;border:0;padding:7px 8px;border-radius:8px;cursor:pointer;color:inherit;font:inherit}.mt-menu button:hover{background:rgba(31,111,178,.1)}
    .mt-menu hr{border:0;border-top:1px solid var(--line,#e5e7eb);margin:4px 0}.mt-sw{display:inline-block;width:16px;height:16px;border-radius:4px;border:1px solid rgba(0,0,0,.15)}
    .mt-h{display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:6px}.mt-h b{font-size:14px}.mt-x{border:0;background:none;font-size:18px;cursor:pointer;color:inherit}
    .mt-t{width:100%;border-collapse:collapse}.mt-t td{padding:4px 6px;border-bottom:1px solid var(--line,#eee)}.mt-t td:nth-child(2){text-align:right;font-family:ui-monospace,monospace;font-weight:600}
    .mt-big{font:700 22px ui-monospace,monospace;margin:4px 0}.mt-row{display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin:6px 0}.mt-row input,.mt-row select{padding:5px 6px;border:1px solid var(--line,#d1d5db);border-radius:6px;background:transparent;color:inherit}
    .mt-chip{border:1px solid var(--line,#d1d5db);background:none;border-radius:999px;padding:3px 9px;cursor:pointer;color:inherit;font-size:12px}
    .mt-cal{display:grid;grid-template-columns:repeat(7,1fr);gap:2px;text-align:center}.mt-cal div{padding:5px 0;border-radius:6px;cursor:pointer}.mt-cal .h{font-weight:600;cursor:default;opacity:.6}.mt-cal .on{background:#1f6fb2;color:#fff}.mt-cal .td{outline:1px solid #1f6fb2}.mt-cal .o{opacity:.35}
    [data-mtmark]{position:relative}[data-mtv="OK"]::after{content:"✅";font-size:11px;margin-left:3px}[data-mtv="WRONG"]::after{content:"❌";font-size:11px;margin-left:3px}[data-mtn]::before{content:"📝";font-size:11px;margin-right:3px;cursor:help}
    #mtBadge{position:fixed;left:12px;bottom:46px;z-index:900;border:1px solid var(--line,#d1d5db);background:var(--card,#fff);color:inherit;border-radius:999px;padding:6px 12px;box-shadow:0 4px 14px rgba(0,0,0,.12);cursor:pointer;font-size:13px}
    .mt-date{text-decoration:underline dotted;cursor:pointer}`;

  // ---------- helpers ----------
  const close = () => { if (pop) { pop.remove(); pop = null; } };
  function place(el, x, y) { document.body.appendChild(el); const w = el.offsetWidth, h = el.offsetHeight; el.style.left = Math.max(6, Math.min(x, innerWidth - w - 6)) + 'px'; el.style.top = Math.max(6, Math.min(y, innerHeight - h - 6)) + 'px'; }
  function open(html, x, y) { close(); pop = document.createElement('div'); pop.className = 'mt-pop'; pop.innerHTML = html; place(pop, x, y); const xb = $('.mt-x', pop); if (xb) xb.onclick = close; return pop; }
  const parseMoney = t => { t = String(t || '').trim(); const neg = /^\(.*\)$|^[−-]/.test(t); const cur = /C\$/.test(t) ? 'CAD' : /\$|USD/.test(t) ? 'USD' : /€|EUR/.test(t) ? 'EUR' : /¥|RMB|CNY/.test(t) ? 'CNY' : /Rs|PKR/.test(t) ? 'PKR' : 'GBP';
    const m = t.replace(/,/g, '').match(/\d+(?:\.\d+)?/); return m ? { v: (neg ? -1 : 1) * parseFloat(m[0]), cur } : null; };
  const isMoney = t => /^[(−-]?\s*(?:£|\$|€|¥|C\$|Rs\.?\s?|GBP|USD|EUR|CNY|RMB|PKR)\s?[\d,]+(?:\.\d+)?\)?$|^[(−-]?[\d,]+(?:\.\d+)?\s?(?:GBP|USD|EUR|CNY|RMB|PKR)\)?$/.test(String(t).trim());
  const toDate = t => { t = String(t || '').trim(); const m = t.match(DATE_RE); if (!m) return null; if (m[1]) return m[1]; const mo = isNaN(m[3]) ? new Date('1 ' + m[3] + ' 2000').getMonth() + 1 : +m[3]; if (!mo || mo > 12 || +m[2] > 31) return null; return `${m[4]}-${String(mo).padStart(2, '0')}-${String(m[2]).padStart(2, '0')}`; };
  const fmt = (v, c) => (CUR[c] || c + ' ') + (Math.round(v * 100) / 100).toLocaleString('en-GB', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const calc = s => { s = String(s).replace(/[£$€¥,\s]/g, '').replace(/[×x]/g, '*').replace(/÷/g, '/').replace(/−/g, '-'); if (!/^[\d+\-*/().%]*$/.test(s) || !s) return null;
    s = s.replace(/(\d+(?:\.\d+)?)%/g, '($1/100)'); try { const v = Function('"use strict";return (' + s + ')')(); return isFinite(v) ? v : null; } catch (e) { return null; } };
  async function rates(date) { date = date || new Date().toISOString().slice(0, 10); if (!rateCache[date]) { try { rateCache[date] = await api('rates-on?date=' + date); } catch (e) { rateCache[date] = { date, base: 'GBP', rates: [] }; } } return rateCache[date]; }
  function rowDate(el) { const tr = el && el.closest && el.closest('tr'); if (!tr) return null; for (const c of tr.cells) { const d = toDate(c.textContent); if (d) return d; } return null; }
  const copy = async t => { try { await navigator.clipboard.writeText(String(t)); toast('Copied: ' + t); } catch (e) { toast('Select and copy: ' + t, 'warn'); } };

  // ---------- 🧮 calculator & converter ----------
  async function calculator(x, y, value, cur, date, target) {
    const p = open(`<div class="mt-h"><b>🧮 Calculator &amp; converter</b><button class="mt-x" title="Close">×</button></div>
      <div class="small muted">Type a sum: + − × ÷ ( ) and %. The rates are those of the date – the latest on or before it.</div>
      <div class="mt-row"><input id="mtE" style="flex:1;min-width:150px;font:600 15px ui-monospace,monospace" value="${esc(value ?? '')}"><select id="mtC">${Object.keys(CUR).map(c => `<option ${c === cur ? 'selected' : ''}>${c}</option>`).join('')}</select></div>
      <div class="mt-row"><span class="small">Rate of</span><input type="date" id="mtD" value="${esc(date || new Date().toISOString().slice(0, 10))}"><span class="small muted" id="mtDn"></span></div>
      <div class="mt-big" id="mtR">–</div>
      <div class="mt-row">${[['+20% VAT', v => v * 1.2], ['VAT out ÷1.2', v => v / 1.2], ['VAT in it (÷6)', v => v / 6], ['×2', v => v * 2], ['½', v => v / 2]].map(([l], i) => `<button class="mt-chip" data-q="${i}">${l}</button>`).join('')}</div>
      <table class="mt-t" id="mtT"></table>
      <div class="mt-row" style="margin-top:8px"><b class="small">Quantity</b> units <input id="mtU" type="number" min="0" value="1" style="width:70px"> × pack of <select id="mtP">${[1, 2, 3, 4, 5, 6, 10, 12, 20, 24, 50, 100].map(n => `<option>${n}</option>`).join('')}</select></div>
      <div class="small" id="mtQ"></div>
      <div class="mt-row" style="margin-top:6px"><button class="mt-chip" id="mtCp">📋 Copy</button>${target ? '<button class="mt-chip" id="mtPut" style="border-color:#1f6fb2;color:#1f6fb2">⤵ Put in the box</button>' : ''}</div>`, x, y);
    const quick = [v => v * 1.2, v => v / 1.2, v => v / 6, v => v * 2, v => v / 2];
    let val = null;
    const draw = async () => {
      val = calc($('#mtE', p).value); const c = $('#mtC', p).value, d = $('#mtD', p).value; $('#mtR', p).textContent = val === null ? '–' : fmt(val, c);
      const R = await rates(d); const base = R.base || 'GBP'; const map = { [base]: { rate: 1, rate_date: d } }; R.rates.forEach(r => map[r.currency] = r);
      if (!map[c]) { $('#mtT', p).innerHTML = `<tr><td colspan="3" class="muted">No rate for ${esc(c)} on or before ${esc(d)} – add it under Money › FX rates.</td></tr>`; return; }
      const inBase = (val || 0) * map[c].rate;
      $('#mtT', p).innerHTML = Object.keys(CUR).filter(k => map[k]).map(k => `<tr><td>${k}</td><td>${fmt(inBase / map[k].rate, k)}</td><td class="small muted">${k === base ? 'base' : `1 ${k} = ${CUR[base] || ''}${map[k].rate.toFixed(4)} · ${esc(map[k].rate_date)}`}</td></tr>`).join('');
      $('#mtDn', p).textContent = R.rates.length ? '' : 'no rates kept for this date';
      const u = +$('#mtU', p).value || 0, k = +$('#mtP', p).value || 1, pcs = u * k;
      $('#mtQ', p).innerHTML = val === null || !u ? '' : `${u} × ${k} = <b>${pcs} pieces</b> · ${fmt(val / u, c)} a pack · ${fmt(val / pcs, c)} a piece`;
    };
    $('#mtE', p).oninput = draw; $('#mtC', p).onchange = draw; $('#mtD', p).onchange = draw; $('#mtU', p).oninput = draw; $('#mtP', p).onchange = draw;
    $$('[data-q]', p).forEach(b => b.onclick = () => { if (val === null) return; $('#mtE', p).value = String(Math.round(quick[+b.dataset.q](val) * 10000) / 10000); draw(); });
    $('#mtCp', p).onclick = () => val !== null && copy(Math.round(val * 100) / 100);
    if (target) $('#mtPut', p).onclick = () => { if (val === null) return; target.value = Math.round(val * 100) / 100; target.dispatchEvent(new Event('input', { bubbles: true })); target.dispatchEvent(new Event('change', { bubbles: true })); close(); };
    draw(); setTimeout(() => { $('#mtE', p).focus(); $('#mtE', p).select(); }, 30);
  }

  // ---------- 📅 calendar ----------
  async function calendar(x, y, date, target) {
    let cur = new Date((date || new Date().toISOString().slice(0, 10)) + 'T12:00:00'); const picked = date;
    const p = open(`<div class="mt-h"><b>📅 Calendar</b><button class="mt-x" title="Close">×</button></div><div id="mtCal"></div><div id="mtCR" style="margin-top:8px"></div>`, x, y);
    const iso = d => d.toISOString().slice(0, 10);
    const draw = async () => {
      const y0 = cur.getFullYear(), m0 = cur.getMonth(), first = new Date(y0, m0, 1, 12), start = new Date(first); start.setDate(1 - ((first.getDay() + 6) % 7));
      const today = iso(new Date()), sel = iso(cur), days = [];
      for (let i = 0; i < 42; i++) { const d = new Date(start); d.setDate(start.getDate() + i); days.push(d); }
      const diff = Math.round((new Date(sel + 'T12:00:00') - new Date(today + 'T12:00:00')) / 86400000);
      $('#mtCal', p).innerHTML = `<div class="mt-row" style="justify-content:space-between"><button class="mt-chip" data-m="-12">«</button><button class="mt-chip" data-m="-1">‹</button><b>${first.toLocaleDateString('en-GB', { month: 'long', year: 'numeric' })}</b><button class="mt-chip" data-m="1">›</button><button class="mt-chip" data-m="12">»</button></div>
        <div class="mt-cal">${['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'].map(d => `<div class="h">${d}</div>`).join('')}${days.map(d => `<div data-d="${iso(d)}" class="${iso(d) === sel ? 'on' : ''} ${iso(d) === today ? 'td' : ''} ${d.getMonth() !== m0 ? 'o' : ''}">${d.getDate()}</div>`).join('')}</div>
        <div class="small" style="margin-top:6px"><b>${cur.toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })}</b> · ${diff === 0 ? 'today' : diff < 0 ? -diff + ' days ago' : 'in ' + diff + ' days'} · week ${weekNo(cur)} · Q${Math.floor(m0 / 3) + 1}</div>
        <div class="mt-row"><button class="mt-chip" id="mtCd">📋 Copy date</button>${target ? '<button class="mt-chip" id="mtSet" style="border-color:#1f6fb2;color:#1f6fb2">⤵ Put this date in</button>' : ''}<button class="mt-chip" id="mtTd">Today</button></div>`;
      $$('[data-m]', p).forEach(b => b.onclick = () => { cur.setMonth(cur.getMonth() + +b.dataset.m); draw(); });
      $$('[data-d]', p).forEach(c => c.onclick = () => { cur = new Date(c.dataset.d + 'T12:00:00'); draw(); });
      $('#mtCd', p).onclick = () => copy(sel); $('#mtTd', p).onclick = () => { cur = new Date(); draw(); };
      if (target) $('#mtSet', p).onclick = () => { target.value = sel; target.dispatchEvent(new Event('change', { bubbles: true })); close(); };
      const R = await rates(sel); $('#mtCR', p).innerHTML = R.rates.length ? `<div class="small muted">Rates that day (the latest on or before it):</div><table class="mt-t">${R.rates.filter(r => CUR[r.currency]).map(r => `<tr><td>1 ${r.currency}</td><td>${CUR[R.base] || ''}${r.rate.toFixed(4)}</td><td class="small muted">${esc(r.rate_date)}${r.rate_date !== sel ? ' (last kept)' : ''}</td></tr>`).join('')}</table>` : '<div class="small muted">No rates kept for this date.</div>';
    };
    draw();
  }
  const weekNo = d => { const t = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate())); const n = t.getUTCDay() || 7; t.setUTCDate(t.getUTCDate() + 4 - n); return Math.ceil(((t - new Date(Date.UTC(t.getUTCFullYear(), 0, 1))) / 86400000 + 1) / 7); };

  // ---------- 🖍 marks ----------
  const own = el => (el.childElementCount ? [...el.childNodes].filter(n => n.nodeType === 3).map(n => n.textContent).join(' ') : el.textContent).replace(/\s+/g, ' ').trim().slice(0, 80);
  function keyOf(el) {
    const cell = el.closest('td,th'), tr = el.closest('tr');
    if (cell && tr) { const tb = tr.closest('table'), heads = tb ? [...tb.querySelectorAll('thead th')] : []; const col = (heads[cell.cellIndex] || {}).textContent || 'c' + cell.cellIndex;
      return ['T', (tr.cells[0] || {}).textContent.replace(/\s+/g, ' ').trim().slice(0, 50), col.replace(/\s+/g, ' ').trim().slice(0, 40), cell.textContent.replace(/\s+/g, ' ').trim().slice(0, 60)].join('|'); }
    const card = el.closest('.card'); const h = card ? (card.querySelector('h3,h2,b') || {}).textContent || '' : '';
    return ['E', h.replace(/\s+/g, ' ').trim().slice(0, 50), own(el)].join('|');
  }
  function target(el) { if (!el || !el.closest) return null; const t = el.closest('td,th,b,strong,h1,h2,h3,label,.chip,.num,div,span,p,li'); return t && $('#main').contains(t) ? t : null; }
  async function loadMarks() {
    const r = route(); if (marksFor !== r) { marksFor = r; try { MARKS = (await api('marks?route=' + encodeURIComponent(r))).marks || []; } catch (e) { MARKS = []; } }
    paint();
  }
  let painting = false;
  function paint() {
    if (painting) return; painting = true;
    try {
      $$('#main [data-mtmark]').forEach(e => { e.removeAttribute('data-mtmark'); e.removeAttribute('data-mtv'); e.removeAttribute('data-mtn'); e.style.background = ''; e.title = e.dataset.mttitle || e.title; });
      if (MARKS.length) { const want = new Map(MARKS.map(m => [m.key, m]));
        $$('#main td, #main th, #main b, #main strong, #main h1, #main h2, #main h3, #main .chip, #main .num, #main span, #main div').forEach(el => {
          if (el.closest('.mt-pop') || el.childElementCount > 4) return; const k = keyOf(el), m = want.get(k); if (!m) return;
          el.setAttribute('data-mtmark', m.id); if (m.color) el.style.background = COLORS[m.color]; if (m.verdict) el.setAttribute('data-mtv', m.verdict); if (m.note) el.setAttribute('data-mtn', '1');
          el.dataset.mttitle = el.title || ''; el.title = [m.verdict === 'WRONG' ? '❌ marked wrong' : m.verdict === 'OK' ? '✅ marked right' : '', m.note ? '📝 ' + m.note : '', '— ' + m.by + ', ' + m.at.slice(0, 16)].filter(Boolean).join('\n'); want.delete(k); });
      }
      let b = $('#mtBadge'); if (!MARKS.length) { if (b) b.remove(); } else { if (!b) { b = document.createElement('button'); b.id = 'mtBadge'; document.body.appendChild(b); b.onclick = list; } b.textContent = `🖍 ${MARKS.length} mark${MARKS.length === 1 ? '' : 's'} on this screen`; }
    } finally { setTimeout(() => painting = false, 0); }
  }
  async function putMark(el, body) {
    try { const r = await api('marks', { method: 'POST', body: { route: route(), key: keyOf(el), label: el.textContent.replace(/\s+/g, ' ').trim().slice(0, 120), ...body } }); toast(r.message); marksFor = null; loadMarks(); } catch (e) { toast(e.message, 'err'); }
  }
  function note(el, x, y) {
    const m = MARKS.find(z => z.key === keyOf(el)) || {};
    const p = open(`<div class="mt-h"><b>📝 Note</b><button class="mt-x" title="Close">×</button></div><div class="small muted">On: ${esc(el.textContent.replace(/\s+/g, ' ').trim().slice(0, 80))} – the team sees it on this screen.</div>
      <textarea id="mtN" rows="4" style="width:100%;margin-top:6px;padding:6px;border:1px solid var(--line,#d1d5db);border-radius:8px;background:transparent;color:inherit" placeholder="e.g. This is wrong – the invoice says £1,250">${esc(m.note || '')}</textarea>
      <div class="mt-row"><button class="mt-chip" data-v="">Just a note</button><button class="mt-chip" data-v="OK">✅ Right</button><button class="mt-chip" data-v="WRONG">❌ Wrong</button></div>`, x, y);
    $$('[data-v]', p).forEach(b => b.onclick = () => { const body = { note: $('#mtN', p).value }; if (b.dataset.v) body.verdict = b.dataset.v; if (!m.color && b.dataset.v === 'WRONG') body.color = 'red'; close(); putMark(el, body); });
    setTimeout(() => $('#mtN', p).focus(), 30);
  }
  async function list() {
    let d; try { d = await api('marks?route=' + encodeURIComponent(route())); } catch (e) { return toast(e.message, 'err'); }
    const p = open(`<div class="mt-h"><b>🖍 Marks on this screen</b><button class="mt-x" title="Close">×</button></div>${(d.marks || []).map(m => `<div style="border-left:5px solid ${COLORS[m.color] || (m.verdict === 'WRONG' ? '#fecaca' : '#e5e7eb')};padding:6px 8px;margin:6px 0">
      <div>${m.verdict === 'WRONG' ? '❌ ' : m.verdict === 'OK' ? '✅ ' : ''}<b>${esc(m.label || '')}</b></div>${m.note ? `<div class="small">📝 ${esc(m.note)}</div>` : ''}<div class="small muted">${esc(m.by)} · ${esc(m.at.slice(0, 16))}</div>
      <div class="mt-row"><button class="mt-chip" data-go="${m.id}">Show</button><button class="mt-chip" data-done="${m.id}">✔ Done</button></div></div>`).join('') || '<div class="muted">No marks.</div>'}`, 16, innerHeight - 420);
    $$('[data-go]', p).forEach(b => b.onclick = () => { const el = $(`#main [data-mtmark="${b.dataset.go}"]`); if (!el) return toast('Not on the screen now – change the filters or the tab', 'warn'); close(); el.scrollIntoView({ block: 'center', behavior: 'smooth' }); el.animate([{ outline: '3px solid #1f6fb2' }, { outline: '3px solid transparent' }], { duration: 1600, iterations: 2 }); });
    $$('[data-done]', p).forEach(b => b.onclick = async () => { try { toast((await api(`marks/${b.dataset.done}/done`, { method: 'POST', body: {} })).message); marksFor = null; close(); loadMarks(); } catch (e) { toast(e.message, 'err'); } });
  }

  // ---------- the right-click menu ----------
  function menu(e) {
    const el = target(e.target); const input = e.target.closest && e.target.closest('input,textarea,select');
    const txt = (window.getSelection() + '').trim() || (input ? input.value : el ? el.textContent.replace(/\s+/g, ' ').trim() : '');
    const money = input ? (input.type === 'number' || /amount|price|cost|£|rate|total|fee/i.test((input.name || '') + (input.id || '') + (input.placeholder || ''))) : isMoney(txt) || (/^[(−-]?[\d,]+\.\d{2}\)?$/.test(txt));
    const date = input ? (input.type === 'date' ? input.value || new Date().toISOString().slice(0, 10) : null) : toDate(txt);
    const items = [];
    if (money || (input && !date)) items.push(['🧮', 'Calculator & converter', () => { const m = parseMoney(input ? input.value : txt); calculator(e.clientX, e.clientY, m ? m.v : (input ? input.value : ''), m ? m.cur : 'GBP', rowDate(e.target), input && !input.readOnly ? input : null); }]);
    if (date) items.push(['📅', 'Calendar & that day\'s rates', () => calendar(e.clientX, e.clientY, date, input && input.type === 'date' ? input : null)]);
    if (!money && !date && !input) items.push(['🧮', 'Calculator & converter', () => calculator(e.clientX, e.clientY, '', 'GBP', rowDate(e.target), null)]);
    if (el && !input) {
      items.push(null);
      items.push(['', '<span style="display:flex;gap:6px">' + Object.entries(COLORS).map(([k, c]) => `<span class="mt-sw" data-c="${k}" title="Highlight ${k}" style="background:${c};cursor:pointer"></span>`).join('') + '<span class="mt-sw" data-c="" title="No colour" style="background:transparent;cursor:pointer">×</span></span> Highlight', null]);
      items.push(['✅', 'Mark right', () => putMark(el, { verdict: 'OK' })]);
      items.push(['❌', 'Mark wrong…', () => note(el, e.clientX, e.clientY)]);
      items.push(['📝', 'Note…', () => note(el, e.clientX, e.clientY)]);
      if (el.hasAttribute('data-mtmark')) items.push(['🧹', 'Take the mark off', () => putMark(el, { color: null, verdict: null, note: '' })]);
    }
    items.push(null); items.push(['📋', 'Copy “' + esc(txt.slice(0, 28)) + (txt.length > 28 ? '…' : '') + '”', () => copy(txt)]);
    items.push(['🖍', 'Marks on this screen', list]);
    const p = open(`<div class="mt-menu">${items.map((it, i) => it === null ? '<hr>' : `<button data-i="${i}">${it[0] ? `<span style="width:20px">${it[0]}</span>` : ''}${it[1]}</button>`).join('')}<div class="small muted" style="padding:4px 8px">Shift + right-click = the browser's own menu</div></div>`, e.clientX, e.clientY);
    $$('[data-i]', p).forEach(b => b.onclick = ev => { const it = items[+b.dataset.i]; if (ev.target.dataset.c !== undefined) { close(); return putMark(el, { color: ev.target.dataset.c || null }); } if (it && it[2]) { close(); it[2](); } });
  }

  function start() {
    if (start.done) return; start.done = true;
    const st = document.createElement('style'); st.textContent = css; document.head.appendChild(st);
    document.addEventListener('contextmenu', e => { if (e.shiftKey || !$('#main') || !$('#main').contains(e.target) || e.target.closest('.mt-pop,a[href^="http"],img,video,canvas')) return; e.preventDefault(); menu(e); });
    document.addEventListener('mousedown', e => { if (pop && !pop.contains(e.target)) close(); }, true);
    document.addEventListener('keydown', e => { if (e.key === 'Escape') close(); if (e.altKey && (e.key === 'c' || e.key === 'C')) { e.preventDefault(); const a = document.activeElement; calculator(innerWidth / 2 - 180, 90, a && a.value && !isNaN(parseFloat(a.value)) ? a.value : '', 'GBP', null, a && a.matches && a.matches('input:not([type=date])') ? a : null); } });
    document.addEventListener('click', e => { const td = e.target.closest && e.target.closest('#main td'); if (!td || e.target.closest('a,button,input,select,label') || td.childElementCount > 1) return; const d = toDate(td.textContent); if (d) calendar(e.clientX, e.clientY, d, null); });
    let t; new MutationObserver(() => { if (painting) return; clearTimeout(t); t = setTimeout(() => { $$('#main td').forEach(td => { if (!td.classList.contains('mt-date') && td.childElementCount <= 1 && toDate(td.textContent)) td.classList.add('mt-date'); }); loadMarks(); }, 250); }).observe(document.body, { childList: true, subtree: true });
    window.addEventListener('hashchange', () => { marksFor = null; close(); });
    loadMarks();
  }
  return { start, calculator, calendar };
};
