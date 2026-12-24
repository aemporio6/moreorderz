/* MoreOrderz – the new look (owner 24-12 18:33: "open and easy, the screen itself helps"). First Today, Sales and the top bar; every other screen stays as it is.
   (24-12 19:39: every screen – page() below.) Nothing is taken away: every button, filter and number of the old screen is still there – the ones used all day stand in front, the rest one press behind
   (More, Filters, More numbers). The old controls themselves are moved, not copied, so they do exactly what they did. "Old look" at the bottom brings the old screen back. */
(window.MO.mods = window.MO.mods || {}).look = function (core) {
  const { $, $$, esc, api, busy, go, ic, toast, gbp, modal } = core;
  const K = { drawer: false, more: false, g: 'first', page: 0 };
  const css = document.createElement('link'); css.rel = 'stylesheet'; css.href = `/app/look.css?v=${window.MO_V || ''}`; document.head.appendChild(css);
  document.body.classList.add('nl');

  /* ---- a small menu under a button: every line says in words what it does ---- */
  let POP = null; const popClose = () => { if (POP) { POP.remove(); POP = null; document.removeEventListener('mousedown', popOut, true); document.removeEventListener('keydown', popKey, true); } };
  const popOut = e => { if (POP && !POP.contains(e.target) && !(POP.by && POP.by.contains(e.target))) popClose(); }, popKey = e => { if (e.key === 'Escape') { const b = POP && POP.by; popClose(); b && b.focus(); } };
  function pop(by, cls = '') { const same = POP && POP.by === by; popClose(); if (same) return null; const r = by.getBoundingClientRect(), p = document.createElement('div'); p.className = 'nl-pop ' + cls; p.by = by; p.setAttribute('role', 'menu'); (cls.includes('in-main') ? $('#main') : document.body).appendChild(p); POP = p;
    p.style.top = Math.round(r.bottom + 8) + 'px'; if (r.left + 340 > innerWidth) p.style.right = Math.max(12, Math.round(innerWidth - r.right)) + 'px'; else p.style.left = Math.round(r.left) + 'px';
    document.addEventListener('mousedown', popOut, true); document.addEventListener('keydown', popKey, true); return p; }
  const words = b => (b.dataset.nl || b.textContent || b.title || '').replace(/\s+/g, ' ').trim();
  function menuOf(by, items) { const p = pop(by); if (!p) return; p.innerHTML = items.map((x, i) => x === '-' ? '<hr>' : `<button type="button" role="menuitem" data-i="${i}" ${x.off ? 'disabled' : ''}>${x.icon ? `<span class="nl-mi">${x.icon}</span>` : ''}<span><b>${esc(x.t)}</b>${x.s ? `<small>${esc(x.s)}</small>` : ''}</span>${x.n ? `<em>${esc(String(x.n))}</em>` : ''}</button>`).join('');
    p.onclick = e => { const b = e.target.closest('[data-i]'); if (!b) return; const x = items[+b.dataset.i]; popClose(); x.go(); }; const f = p.querySelector('button'); f && f.focus({ preventScroll: true }); }

  /* ---- top bar: search in the middle, the bell and the person always in sight, everything else in words under one button ---- */
  function top() {
    const t = $('#top'); if (!t || t.querySelector('#nlMore')) return; const store = document.createElement('div'); store.className = 'nl-store'; store.hidden = true; t.appendChild(store);
    const take = id => { const b = $('#' + id, t); if (b) store.appendChild(b); return b; };
    const fx = t.querySelector('.tb-fx'), S = window.MO.S || {}; const place = $('#btnPlace', t); if (fx) store.appendChild(fx); ['btnFocus', 'btnHome', 'btnBack', 'btnFwd', 'btnRecent', 'btnFav', 'btnHelp', 'btnRefresh', 'btnNewTab', 'btnFull', 'btnNews', 'btnPlace'].forEach(take);
    const more = document.createElement('button'); more.type = 'button'; more.id = 'nlMore'; more.className = 'tb-btn icon'; more.title = 'More'; more.setAttribute('aria-label', 'More'); more.innerHTML = '<span class="nl-dots">•••</span>'; t.insertBefore(more, $('#btnBell', t));
    const focusOn = $('#btnFocus', store) && $('#btnFocus', store).classList.contains('focus-on'); if (focusOn) t.insertBefore($('#btnFocus', store), more);      // a narrowed view must be seen
    const press = id => () => { const b = $('#' + id, store); if (b) b.click(); };
    more.onclick = () => { const has = id => $('#' + id, store), n = place ? +($('#placeN', place) || {}).textContent || 0 : 0;
      menuOf(more, [n && { t: 'Papers to put in place', s: 'Shared and filed things that wait for you', n, go: () => go('#/import') }, has('btnFocus') && { t: 'Focus', s: 'Look only at some shops, marketplaces, companies or brands', go: press('btnFocus') }, { t: 'Recent pages and favourites', s: 'Go back to where you worked', go: press('btnRecent') }, { t: 'Keep this page as a favourite', s: 'It then stands under Recent and favourites', go: press('btnFav') }, '-',
        { t: 'Refresh the numbers', s: 'Reads everything again, keeps your filters', go: press('btnRefresh') }, { t: 'Open this page in a new tab', go: press('btnNewTab') }, { t: 'Full screen', go: press('btnFull') }, { t: 'Help on every screen', s: 'Shows or hides the guidance', go: press('btnHelp') }, $('#fbBtn') && { t: 'Tell us: missing, wrong or wanted', s: 'Goes to the owner with this page', go: () => $('#fbBtn').click() }, window.MO_INSTALL && { t: 'Install the MoreOrderz app', s: 'An icon on this computer or phone', go: () => window.MO_INSTALL() }, '-',
        fx && { t: 'Exchange rates today', s: [...fx.querySelectorAll('span')].map(x => x.textContent.trim()).filter(x => /=/.test(x)).join('   ').replace(/[▼▲]/g, ''), go: () => go('#/fx') }, has('btnNews') && { t: 'What is new', go: () => go('#/whats-new') }, { t: 'Go back to the old look', s: 'You can come back to the new one any time', go: () => sw('OLD') }].filter(Boolean)); };
    const q = $('#q', t); if (q) q.placeholder = 'Search or jump to – an order, a product, a supplier, a screen…';
  }
  /* "Guide me" stands beside the page's name, never over the work */
  function guidePill() { const h = $('#main .page-head h1'), g = $('#gnBtn'); if (!h || !g) return; let p = $('#nlGuide'); if (!p) { p = document.createElement('button'); p.type = 'button'; p.id = 'nlGuide'; p.className = 'nl-guide'; p.title = 'What to do on this screen'; p.onclick = () => $('#gnBtn').click(); h.appendChild(p); } const c = $('#gnCnt'), n = c && !c.hidden ? c.textContent.trim() : '', x = `${ic('help')}<span>Guide me</span>${n ? `<b>${esc(n)}</b>` : ''}`; if (p.dataset.n !== n || !p.innerHTML) { p.dataset.n = n; p.innerHTML = x; } }
  const sw = v => { try { localStorage.setItem('mo_look', v); } catch (e) {} location.reload(); };

  /* ---- the buttons of a page: ONE main button, at most two beside it, the rest in words under More ---- */
  function actions(main, second) {
    const a = $('#main .page-head .actions'); if (!a) return; let store = a.querySelector('.nl-store'), front = a.querySelector('.nl-front');
    if (!store) { store = document.createElement('div'); store.className = 'nl-store'; store.hidden = true; front = document.createElement('div'); front.className = 'nl-front'; a.append(front, store); }
    [...a.children].forEach(c => { if (c !== store && c !== front) store.appendChild(c); });
    if (!front.dataset.done) { front.dataset.done = '1';
      const btn = (x, cls) => { const b = document.createElement('button'); b.type = 'button'; b.className = 'btn ' + cls; b.innerHTML = x.html || esc(x.t); if (x.s) b.title = x.s; b.onclick = x.go; return b; };
      const mb = document.createElement('button'); mb.type = 'button'; mb.className = 'btn nl-moreb'; mb.innerHTML = 'More <span class="nl-car">▾</span>'; mb.setAttribute('aria-haspopup', 'true');
      mb.onclick = () => { const used = new Set((second || []).concat(main || []).map(x => x.t)); const seen = new Set();
        menuOf(mb, [...store.querySelectorAll('button,a.btn')].filter(b => !b.closest('.nl-skip') && words(b).replace(/[▾+]/g, '').trim() && !(b.style && b.style.display === 'none')).map(b => ({ t: words(b).replace(/^[?⚙+↻🔗]\s*/u, m => m.trim() === '?' ? '' : '').replace(/▾/g, '').trim(), s: b.title || '', go: () => { if (b.tagName === 'A' && !b.onclick) { const h = b.getAttribute('href') || ''; if (h.startsWith('#')) return go(h); return window.open(h, b.target || '_self'); } b.click(); } })).filter(x => !used.has(x.t) && !seen.has(x.t) && seen.add(x.t))); };
      (second || []).filter(Boolean).forEach(x => front.appendChild(btn(x, 'nl-2nd'))); front.appendChild(mb); if (main) front.appendChild(btn(main, 'primary nl-main')); }
  }
  const late = fn => { const at = location.hash.split('?')[0]; [60, 400, 1300, 2600].forEach(ms => setTimeout(() => { if (location.hash.split('?')[0] !== at) return; try { fn(); } catch (e) {} }, ms)); };      // the page's own helpers put their buttons in a little later – they go under More too

  /* a number never cut: it becomes a little smaller until it fits */
  const fit = root => $$('.nl-kpis .val', root).forEach(v => { let s = 26; v.style.fontSize = s + 'px'; while (s > 15 && v.scrollWidth > v.clientWidth + 1) v.style.fontSize = (--s) + 'px'; });
  addEventListener('resize', () => { clearTimeout(K.rt); K.rt = setTimeout(() => fit(document), 120); });

  /* ================= SALES ================= */
  const LABEL = { slMp: 'Marketplace', slShop: 'Shop', slStatus: 'Status', slBrand: 'Brand', slCat: 'Category', slFam: 'Product', slSku: 'SKU', slVar: 'Variation', slWt: 'Weight', slStk: 'Stock', slPur: 'Purchase', slAmt: 'Amount', slQty: 'Quantity', slCost: 'Cost', slCar: 'Carrier', slFul: 'Sent by', slVis: 'Pool or private', slInv: 'Investor', slCo: 'Company', slVen: 'Supplier', slVi: 'Supplier inventory', slDsp: 'Dropship platform', slBatch: 'One import (month)', slPer: 'Rows on a page' };
  const GROUPS = [['Product', ['slBrand', 'slCat', 'slFam', 'slSku', 'slVar', 'slWt', 'slStk', 'slPur']], ['Money and quantity', ['slAmt', 'slQty', 'slCost']], ['Sending', ['slCar', 'slFul']], ['Whose goods', ['slVis', 'slInv', 'slCo', 'slVen', 'slVi', 'slDsp']], ['View', ['slBatch', 'slPer']]];
  const holder = el => el.closest('.ap-wrap') || el, dd = d => { const [y, m, x] = String(d || '').split('-'); return y ? `${+x} ${['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][+m - 1]} ${y}` : ''; };

  function sales() {
    const L = window.MO.last; if (!L || L.page !== 'sales') return; const { d, f, batch } = L, m = $('#main'); if (m.querySelector('.nl-done')) return; const head = m.querySelector('.page-head'); if (!head) return; head.classList.add('nl-done');
    const C = d.counts || {}, T = d.totals || {}, money = d.rights && d.rights.see_cost, h1 = head.querySelector('h1'), sub = head.querySelector('.sub');
    if (!batch) { h1.childNodes[0].textContent = 'Sales'; sub.textContent = 'Every order of the shops you work on.'; }
    const imp = { t: 'Import sales', s: 'Bring in the file of a marketplace', go: () => go('#/sales-import') }, nsale = { t: 'New sale', s: 'Write one order by hand', go: () => { const b = $('#main #pfNew') || [...$$('#main .nl-store button')].find(x => /new sale/i.test(x.textContent)); b ? b.click() : go('#/create/sale'); } };
    const confirm = d.batch_info && d.batch_info.status !== 'Confirmed' && d.rights.confirm ? { t: 'Confirm this month', go: () => go(`#/confirm?shop=${d.batch_info.shop}&month=${d.batch_info.month}`) } : null;
    const act = () => actions(confirm || imp, [d.rights && d.rights.export && !d.need && { t: 'Export', s: 'Take these lines out as a file', go: () => $('#slExport') && $('#slExport').click() }, nsale].filter(Boolean)); act(); late(act); late(guidePill);

    /* numbers: the five that matter, the rest one press away */
    const kp = m.querySelector('.kpis'); if (kp) { kp.classList.add('nl-kpis'); const T5 = ['Records', 'Total sale', 'Profit before fee', 'Marketplace fee', 'Net profit']; const ks = [...kp.children]; const nm = k => (k.querySelector('.lbl') || {}).textContent.replace('?', '').trim();
      const rest = ks.filter(k => !T5.includes(nm(k))); ks.filter(k => nm(k) === 'Records').forEach(k => { const l = k.querySelector('.lbl'); l.childNodes[0].textContent = 'Orders'; }); ks.filter(k => nm(k) === 'Total sale').forEach(k => { k.querySelector('.lbl').childNodes[0].textContent = 'Sales'; });
      if (rest.length > 1) { rest.forEach(k => k.classList.toggle('nl-hide', !K.more)); const b = document.createElement('button'); b.type = 'button'; b.className = 'nl-link'; const lab = () => { b.textContent = K.more ? 'Fewer numbers' : `${rest.length} more number${rest.length === 1 ? '' : 's'} – ${rest.map(nm).join(', ').toLowerCase()}`; }; lab(); b.onclick = () => { K.more = !K.more; rest.forEach(k => k.classList.toggle('nl-hide', !K.more)); lab(); fit(m); }; kp.after(b); }
      fit(m); setTimeout(() => fit(m), 500); }

    const card = $('#slMp') && $('#slMp').closest('.card');
    if (card) {      // one line of filters; everything else in the drawer
      const bar = document.createElement('div'); bar.className = 'nl-bar'; const old = document.createElement('div'); old.hidden = true; old.className = 'nl-oldbar';
      const dr = document.createElement('aside'); dr.className = 'nl-drawer'; dr.setAttribute('aria-label', 'Filters'); dr.hidden = !K.drawer;
      const small = innerWidth <= 820; if (!small) ['slMp', 'slShop'].forEach(id => { const e = $('#' + id); if (e) bar.appendChild(holder(e)); });
      /* period: one button that says the period */
      const quick = [...card.querySelectorAll('[data-pq]')], months = [...card.querySelectorAll('[data-pd]')], on = quick.concat(months).find(b => b.classList.contains('primary')), fr = $('#slFrom'), to = $('#slTo');
      const pb = document.createElement('button'); pb.type = 'button'; pb.className = 'nl-sel'; pb.innerHTML = `<span>${esc(on ? on.textContent.trim() : fr && fr.value ? dd(fr.value) + ' – ' + dd(to.value) : 'All time')}</span><i>▾</i>`; bar.appendChild(pb);
      const pp = document.createElement('div'); pp.className = 'nl-period'; pp.hidden = true; pp.innerHTML = '<h4>Period</h4><div class="nl-chips" data-q></div><h4>Month</h4><div class="nl-chips" data-m></div><h4>From – to</h4><div class="nl-dates"></div>'; quick.forEach(b => pp.querySelector('[data-q]').appendChild(b)); months.forEach(b => pp.querySelector('[data-m]').appendChild(b)); if (fr) pp.querySelector('.nl-dates').append(fr, to); if (!months.length) pp.querySelectorAll('h4')[1].hidden = true;
      pb.onclick = e => { e.stopPropagation(); pp.hidden = !pp.hidden; if (!pp.hidden) { const x = ev => { if (!pp.contains(ev.target) && !pb.contains(ev.target)) { pp.hidden = true; document.removeEventListener('mousedown', x, true); } }; document.addEventListener('mousedown', x, true); } }; const pw = document.createElement('div'); pw.className = 'nl-pw'; pb.replaceWith(pw); pw.append(pb, pp);
      if ($('#slStatus') && !small) bar.appendChild(holder($('#slStatus'))); const q = $('#slQ'); if (q) { const w = document.createElement('label'); w.className = 'nl-q'; w.innerHTML = ic('search'); w.appendChild(q); q.placeholder = 'Order number, SKU or customer'; bar.appendChild(w); }

      const real = s => [...s.options].filter(o => o.value !== '').length, none = [];
      dr.innerHTML = '<div class="nl-dh"><b>Filters</b><button type="button" class="nl-x" aria-label="Close">×</button></div><div class="nl-db"></div><div class="nl-df"></div>'; const db = dr.querySelector('.nl-db');
      const sec = t => { const s = document.createElement('section'); s.innerHTML = `<h4>${esc(t)}</h4>`; return s; };
      const look = sec('Look for'), ch = document.createElement('div'); ch.className = 'nl-chips'; card.querySelectorAll('[data-sp]').forEach(b => ch.appendChild(b)); look.appendChild(ch); db.appendChild(look);
      const era = [...card.querySelectorAll('[data-era]')]; if (era.length) { const s = sec('Which sales'), c = document.createElement('div'); c.className = 'nl-chips'; era.forEach(b => c.appendChild(b)); s.appendChild(c); db.appendChild(s); }
      const GS = small ? [['Where', ['slMp', 'slShop', 'slStatus']], ...GROUPS] : GROUPS; GS.forEach(([t, ids]) => { const s = sec(t); let n = 0; ids.forEach(id => { const e = $('#' + id); if (!e) return; if (id !== 'slPer' && real(e) < 1) { none.push(LABEL[id]); return; } const w = document.createElement('div'); w.className = 'nl-f'; w.innerHTML = `<label>${esc(LABEL[id])}</label>`; w.appendChild(holder(e)); s.appendChild(w); n++; }); if (n) db.appendChild(s); });
      if (none.length) db.insertAdjacentHTML('beforeend', `<p class="nl-none">Nothing to choose from yet: ${esc(none.join(', '))}. They come here by themselves when there is something.</p>`);
      const rs = $('#slReset'); if (rs) { rs.className = 'btn'; rs.textContent = 'Clear all'; rs.title = 'Every filter goes, the period stays'; dr.querySelector('.nl-df').appendChild(rs); } const ok = document.createElement('button'); ok.type = 'button'; ok.className = 'btn primary'; ok.textContent = `Show ${(+d.total || 0).toLocaleString('en-GB')} order${+d.total === 1 ? '' : 's'}`; dr.querySelector('.nl-df').appendChild(ok);

      /* what is switched on, as chips that go away with one press */
      const chips = document.createElement('div'); chips.className = 'nl-on'; const addChip = (t, off) => { const b = document.createElement('button'); b.type = 'button'; b.innerHTML = `${esc(t)} <i>×</i>`; b.title = 'Take this filter off'; b.onclick = off; chips.appendChild(b); };
      GS.flatMap(g => g[1]).forEach(id => { const e = $('#' + id, dr); if (e && !['slPer', 'slBatch'].includes(id) && e.value) addChip(`${LABEL[id]}: ${e.selectedOptions[0].textContent.trim()}`, () => { e.value = ''; e.dispatchEvent(new Event('change', { bubbles: true })); }); });
      dr.querySelectorAll('[data-sp].primary').forEach(b => addChip(b.textContent.replace(/·.*/, '').trim(), () => b.click())); const eo = era.find(b => b.classList.contains('primary') && b.dataset.era !== 'all'); if (eo) addChip(eo.textContent.replace(/·.*/, '').trim(), () => era.find(b => b.dataset.era === 'all').click()); const n = chips.children.length;
      const fb = document.createElement('button'); fb.type = 'button'; fb.className = 'nl-sel nl-fb' + (n ? ' on' : ''); fb.innerHTML = `${ic('filter')}<span>Filters</span>${n ? `<em>${n}</em>` : ''}`; bar.appendChild(fb);
      const show = v => { K.drawer = v; dr.hidden = !v; fb.setAttribute('aria-expanded', v); document.body.classList.toggle('nl-dr', v); }; fb.onclick = () => show(dr.hidden); dr.querySelector('.nl-x').onclick = ok.onclick = () => show(false); show(K.drawer);
      const note = [...card.querySelectorAll('.small')].find(x => /^ℹ/.test(x.textContent.trim())); [...card.childNodes].forEach(x => old.appendChild(x)); card.classList.add('nl-fcard'); card.append(bar); if (n) card.append(chips); if (note) { note.classList.add('nl-note'); card.append(note); } card.append(old); m.appendChild(dr);

      /* the screen says what to do next – one line, one button */
      const chip = k => dr.querySelector(`[data-sp="${k}"]`), num = x => (+x || 0).toLocaleString('en-GB'); let nx = null;
      if (f.type === 'nm' || f.show) nx = { k: 'plain', t: f.type === 'nm' ? 'Only the orders without a product are shown.' : f.show === 'loss' ? 'Only the orders sold at a loss are shown.' : f.show === 'nocost' ? 'Only the orders without a cost are shown.' : 'Only the orders with a date outside their month are shown.', b: 'Show every order', go: () => chip(f.type === 'nm' ? 'nm' : f.show).click() };
      else if (d.need) nx = null;
      else if (+C.nm) nx = { k: 'warn', t: `<b>${num(C.nm)}</b> ${+C.nm === 1 ? 'order has' : 'orders have'} no product yet, so the cost and the profit are missing.`, b: `Show ${+C.nm === 1 ? 'it' : 'them'}`, go: () => chip('nm').click() };
      else if (+C.nocost && money) nx = { k: 'warn', t: `<b>${num(C.nocost)}</b> ${+C.nocost === 1 ? 'order has' : 'orders have'} a product without a price history.`, b: 'Show them', go: () => chip('nocost').click() };
      else if (+C.loss && money) nx = { k: 'err', t: `<b>${num(C.loss)}</b> ${+C.loss === 1 ? 'order was' : 'orders were'} sold at a loss${T.loss ? ` – ${gbp(T.loss)} in all` : ''}.`, b: 'Look at them', go: () => chip('loss').click() };
      else if (d.total) nx = { k: 'ok', t: 'Every order of this view has its product. Nothing to put right.' };
      if (nx) { const s = document.createElement('div'); s.className = 'nl-next ' + nx.k; s.innerHTML = `<span class="nl-ni">${nx.k === 'ok' ? ic('check') : ic('alert')}</span><span>${nx.t}</span>${nx.b ? `<button type="button" class="btn ${nx.k === 'plain' ? '' : 'primary'}">${esc(nx.b)}</button>` : ''}`; if (nx.b) s.querySelector('button').onclick = nx.go; card.before(s); if (kp) { s.before(kp); const lk = m.querySelector('.nl-link'); if (lk) kp.after(lk); } } else if (kp) { card.before(kp); const lk = m.querySelector('.nl-link'); if (lk) kp.after(lk); }
    }
    /* the list: quiet rows – the state is a word and a thin line, not a whole coloured row */
    const tb = $('#slTbl'); if (tb) { tb.classList.add('nl-t'); const box = tb.closest('.card'); box.classList.add('nl-tcard');
      const heads = [...tb.tHead.rows[0].cells].map(c => c.textContent.replace(/\s+/g, ' ').trim()), at = n => heads.indexOf(n), FRONT = ['Order No', 'Customer', 'Product Info', 'Qty', 'Total Amt', 'Profit', 'Status', ''], names = { 'Order No': 'Order', 'Product Info': 'Product', 'Total Amt': 'Total' };
      const cmp = d.columns && heads[0] !== 'Order No' ? 0 : -1, front = heads.map((h, k) => k === cmp || FRONT.includes(h)); let all = false; try { all = localStorage.getItem('mo_nl_cols') === 'all'; } catch (e) {}
      heads.forEach((h, k) => { const c = tb.tHead.rows[0].cells[k]; if (!front[k]) c.classList.add('nl-xc'); if (names[h]) c.childNodes[0].textContent = names[h]; });
      [...tb.tBodies[0].rows].forEach(r => { const x = d.rows.find(y => y.id === +r.dataset.id); if (!x) return; r.style.background = ''; if (x.status === 'Refunded') r.classList.add('nl-ref');
        [...r.cells].forEach((t, k) => { t.classList.add('nl-c-' + (heads[k] ? heads[k].split(' ')[0].toLowerCase().replace(/[^a-z]/g, '') : 'menu')); t.style.background = ''; t.style.borderRight = ''; t.style.borderLeft = ''; if (!front[k]) t.classList.add('nl-xc'); });
        const add = (n, h) => { const c = r.cells[at(n)]; if (c && h) c.insertAdjacentHTML('beforeend', `<div class="small muted nl-add">${h}</div>`); };
        const sm = r.cells[at('Order No')].querySelector('.small.muted'); if (sm) sm.classList.add('nl-xo'); add('Order No', `${esc(dd(x.d_order))}${x.shop_no ? ' · shop ' + esc(x.shop_no) : ''}`); add('Product Info', esc(x.sku)); if (+x.qty > 1) add('Total Amt', `${+x.qty} × ${gbp(x.sale_rate)}`);
        const mb = r.querySelector('[data-menu]'); if (mb) { mb.innerHTML = '•••'; mb.title = 'What can be done with this order'; mb.className = 'nl-row'; mb.setAttribute('aria-label', 'Actions'); }
        r.addEventListener('click', e => { if (e.target.closest('a,button,input,select,label,[data-rl]') || String(getSelection())) return; const o = r.nextElementSibling; if (o && o.classList.contains('nl-det')) { o.remove(); r.classList.remove('nl-open'); return; } if (tb.classList.contains('nl-all')) return;
          const tr = document.createElement('tr'); tr.className = 'nl-det'; const td = document.createElement('td'); td.colSpan = heads.length; td.innerHTML = `<div>${heads.map((h, k) => front[k] || !h || ['SKU', 'Order Date'].includes(h) ? '' : `<span><small>${esc(h)}</small>${r.cells[k].innerHTML.trim() || '–'}</span>`).join('')}</div>`; tr.appendChild(td); r.after(tr); r.classList.add('nl-open'); }); });
      const bar2 = document.createElement('div'); bar2.className = 'nl-lh'; bar2.innerHTML = `<span>${d.rows.length ? `Press a line to see its cost, carrier and dates` : ''}</span><button type="button" class="nl-link"></button>`; tb.closest('.tbl-wrap').before(bar2); const bl = bar2.querySelector('button'); const cols = v => { all = v; tb.classList.toggle('nl-all', v); bl.textContent = v ? 'Fewer columns' : 'All columns'; tb.querySelectorAll('.nl-det').forEach(x => x.remove()); try { localStorage.setItem('mo_nl_cols', v ? 'all' : ''); } catch (e) {} }; cols(all); bl.onclick = () => cols(!all);
      if (!d.rows.length) { const e = tb.parentNode.querySelector('.empty'); if (e) e.innerHTML = `<div class="nl-empty"><b>No order fits this view</b><p>${f.q ? 'Nothing is found for “' + esc(f.q) + '”.' : 'There may be none in this period yet, or a filter is on.'}</p><div><button type="button" class="btn" id="nlClr">Clear the filters</button> <a class="btn primary" href="#/sales-import">Import sales</a></div></div>`; if ($('#nlClr')) $('#nlClr').onclick = () => $('#slReset') && $('#slReset').click(); } }
  }

  /* ================= TODAY ================= */
  const TONE = { late: 'err', approve: 'lock', check: 'warn', decide: 'acc', today: 'warn', place: 'prog', next: 'plain' }, WHY = { late: 'Its day is over', approve: 'Somebody waits for your yes', check: 'The tool found something that does not add up', decide: 'Your decision – the figures are ready', today: 'Due today', place: 'A paper without a place', next: 'Coming in the next days' };
  function today(d, t) {
    const m = $('#main'), one = l => !!(l.approval || l.capture), hr = new Date().getHours(), hello = hr < 12 ? 'Good morning' : hr < 17 ? 'Good afternoon' : 'Good evening', first = String(d.name).split(' ')[0], N = d.lines.length;
    if (t.TODAY.g !== 'all' && t.TODAY.g !== 'one' && !d.counts[t.TODAY.g]) t.TODAY.g = 'all'; const g = t.TODAY.g, all = d.lines.map((l, i) => ({ ...l, i }));
    const top3 = g === 'all' ? all.slice(0, 3) : [], list = (g === 'all' ? all.slice(3) : g === 'one' ? all.filter(one) : all.filter(l => l.group === g)), lim = 12, cut = K.page || lim;
    const due = l => { if (!l.due) return ''; if (l.group === 'late') { const n = Math.round((Date.parse(d.date) - Date.parse(l.due)) / 864e5); return n > 0 ? `${n} day${n === 1 ? '' : 's'} late` : 'late'; } return l.due === d.date ? 'today' : 'by ' + dd(l.due).replace(/ \d{4}$/, ''); };
    const btns = (l, big) => (l.approval ? `<button class="btn primary" data-tdok="${l.approval}">Approve</button><a class="btn" href="${esc(l.url)}">Look first</a>` : l.capture ? `<button class="btn primary" data-tdcap="${l.capture}" data-st="booked">It is booked</button><button class="btn" data-tdcap="${l.capture}" data-st="not_needed">Not needed</button><a class="btn ghost" href="${esc(l.url)}">Open</a>` : `<a class="btn ${big ? 'primary' : ''}" href="${esc(l.url)}">${esc(l.button)}</a>${l.more ? `<a class="btn ghost" href="${esc(l.more)}">Details</a>` : ''}`);
    const tab = (k, lbl, n) => `<button type="button" role="tab" aria-selected="${g === k}" class="${g === k ? 'on' : ''}" data-tg="${k}">${esc(lbl)}<em>${n}</em></button>`, ones = all.filter(one).length;
    const day = new Date(d.date + 'T12:00:00').toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long' });
    m.innerHTML = `<div class="page-head nl-done"><div><h1>Today</h1></div><div class="actions"><button class="btn" id="tdRe" title="Look again for new work">Look again</button>${window.MO.owner ? '<a class="btn" href="#/home" title="Every number of the business on one page">All numbers</a>' : ''}</div></div>
      <section class="nl-hero"><div class="nl-hw"><span class="nl-day">${esc(day)}</span><h2>${hello}, ${esc(first)}</h2><p>${N ? `<b>${N}</b> thing${N === 1 ? '' : 's'} need${N === 1 ? 's' : ''} you${N > 3 ? '. Start with the first three, the rest can follow.' : '.'}` : 'Nothing needs you right now. New work comes here by itself.'}${d.done_today ? ` ${d.done_today} done today.` : ''}</p></div><div class="nl-seal" aria-hidden="true">${window.MO.seal ? window.MO.seal(150, { mono: true }) : ''}</div><div class="nl-ask">${t.askBox()}</div></section>
      <div class="nl-cols"><div class="nl-l">
        ${top3.length ? `<h3 class="nl-h">Do this first</h3><div class="nl-top3">${top3.map((l, i) => `<article class="nl-first ${TONE[l.group] || 'plain'}"><div class="nl-fn">${i + 1}</div><div class="nl-ft"><div class="nl-fm">${esc(d.groups[l.group] || '')}${due(l) ? ` · <b>${esc(due(l))}</b>` : ''}</div><h4>${esc(l.title)}</h4><p>${esc(l.why || WHY[l.group] || '')}</p></div><div class="nl-fa">${btns(l, true)}</div></article>`).join('')}</div>` : ''}
        ${N > 3 || g !== 'all' ? `<div class="nl-tabs" role="tablist">${tab('all', g === 'all' ? 'The rest' : 'All', g === 'all' ? N - 3 : N)}${ones ? tab('one', 'One press', ones) : ''}${Object.entries(d.groups).filter(([k]) => d.counts[k]).map(([k, l]) => tab(k, l, d.counts[k])).join('')}</div>
        <div class="nl-list" id="tdList">${list.slice(0, cut).map(l => `<div class="nl-li ${TONE[l.group] || 'plain'}"><i title="${esc(d.groups[l.group] || '')}"></i><div class="nl-lt"><b>${esc(l.title)}</b>${l.why ? `<small>${esc(l.why)}</small>` : ''}</div>${due(l) ? `<span class="nl-due">${esc(due(l))}</span>` : ''}<div class="nl-la">${btns(l)}</div></div>`).join('') || '<div class="nl-empty"><b>Nothing here</b></div>'}
          ${list.length > cut ? `<button type="button" class="nl-morel" id="nlMoreL">Show ${list.length - cut} more</button>` : ''}</div>` : ''}
        ${N ? '' : `<div class="nl-list"><div class="nl-empty">${ic('check')}<b>All done</b><p>Tasks, approvals, decisions and papers come here by themselves.</p></div></div>`}
      </div><aside class="nl-r">
        ${d.straight && d.straight.all ? `<a class="nl-box nl-ring" href="#/auto-steps"><span class="nl-pc" style="--p:${+d.straight.pct}"><b>${+d.straight.pct}%</b></span><span><b>done by itself today</b><small>${d.straight.auto} of ${d.straight.all}${d.straight.needs.length ? ' · by hand: ' + d.straight.needs.map(x => esc(x.name.toLowerCase()) + ' ' + (x.hand + x.waiting)).join(', ') : ' · nothing needed a hand'}</small></span></a>` : ''}
        <div class="nl-box"><h4>Quick start</h4><div class="nl-q4"><a href="#/desk">${ic('import')}<span>Bring in a paper</span></a><a href="#/sales-import">${ic('sell')}<span>Import sales</span></a><a href="#/buying">${ic('buy')}<span>Buy something</span></a><a href="#/orders">${ic('truck')}<span>Orders to send</span></a></div></div>
        <div id="nlWa"></div>
        ${d.morning ? `<div class="nl-box nl-quiet">Your morning summary comes at <b>${esc(d.morning.at)}</b>, ${esc(d.morning.ways.join(', '))}. <a href="#" id="tdMorn">See it</a>${d.morning.change ? ` · <a href="${esc(d.morning.change)}">Change</a>` : ''}</div>` : ''}
      </aside></div>`;
    late(() => { const w = $('#gnLine'), h = m.querySelector('.nl-hero'); if (w && h && h.previousElementSibling === w) h.after(w); });
    late(guidePill); const re = () => t.pageToday(); actions(null, []); late(() => actions(null, []));
    $$('[data-tg]', m).forEach(b => b.onclick = () => { t.TODAY.g = b.dataset.tg; K.page = 0; const y = scrollY; today(d, t); scrollTo(0, y); }); if ($('#nlMoreL')) $('#nlMoreL').onclick = () => { K.page = list.length; const y = scrollY; today(d, t); scrollTo(0, y); };
    if ($('#tdRe')) $('#tdRe').onclick = re; try { t.askBind(m); } catch (e) {} const q = $('#askQ'); if (q) q.placeholder = 'Ask in your own words – what should I order this week?'; try { t.wa($('#nlWa')); } catch (e) {}
    if ($('#tdMorn')) $('#tdMorn').onclick = async e => { e.preventDefault(); try { const x = await api('tasks/digest-preview'); modal('Your morning summary', 'Exactly what you get at ' + d.morning.at + '.', `<pre style="white-space:pre-wrap;font:14px/1.55 var(--font);margin:0">${esc(x.text || '')}${x.team ? '\n\n' + esc(x.team) : ''}${x.exceptions ? '\n\n' + esc(x.exceptions) : ''}</pre>`); } catch (er) { toast(er.message, 'err'); } };
    const gone = b => { const r = b.closest('.nl-first,.nl-li'); if (r) r.classList.add('nl-gone'); };
    $$('[data-tdcap]', m).forEach(b => b.onclick = async () => { b.disabled = true; try { toast((await api(`capture/${b.dataset.tdcap}/money`, { method: 'POST', body: { state: b.dataset.st } })).message); gone(b); setTimeout(re, 260); } catch (e) { b.disabled = false; toast(e.message, 'err'); } });
    $$('[data-tdok]', m).forEach(b => b.onclick = async () => { b.disabled = true; try { toast((await api('approvals/' + b.dataset.tdok, { method: 'POST', body: { approve: true } })).message || 'Approved'); gone(b); setTimeout(re, 260); } catch (e) { b.disabled = false; toast(e.message, 'err'); } });
  }

  /* ================= EVERY SCREEN (owner 24-12 19:39: "everywhere, and all of it alike") =================
     The same order on each page, worked out from what the page itself draws: name + Guide me · one main button, two beside it, the rest in words under More ·
     five numbers in front · one line of filters · quiet tables. The page's own controls are moved, never copied and never dropped. */
  const OWNHEAD = r => r === '#/sales' || r === '#/today', BOARD = r => /^#\/(home|finance-home|today|partner-home|buying\/overview)/.test(r), route = () => (location.hash || '#/today').split('?')[0];
  const isBtn = e => e.matches('button,a.btn,label.btn'), shown = e => !(e.hidden || (e.style && e.style.display === 'none')), plain = b => words(b).replace(/▾/g, '').replace(/^[^\p{L}\p{N}“"]+/u, '').trim();
  function autoActions() {
    const a = $('#main .page-head .actions') || $('#main .page-head .pf-act'); if (!a || a.querySelector('.nl-front[data-done]')) return; a.classList.add('actions'); let front = a.querySelector('.nl-front'), st = a.querySelector('.nl-st');
    if (!front) { front = document.createElement('div'); front.className = 'nl-front'; st = document.createElement('div'); st.className = 'nl-st'; st.setAttribute('aria-hidden', 'true'); a.append(front, st); a.nlN = -1; }
    const loose = [...a.children].filter(c => c !== front && c !== st); if (!loose.length && a.nlN >= 0) return;
    let mb = front.querySelector('.nl-moreb'); const all = [...front.children].filter(x => x !== mb).concat([...st.children]); loose.forEach(c => { if (!all.includes(c)) all.push(c); }); a.nlN = all.length;
    const split = all.find(e => e.matches('.pf-add')), btns = all.filter(isBtn), rest = all.filter(e => !isBtn(e) && e !== split), small = innerWidth <= 820;
    const util = b => ['pfAdd', 'pfAddMore', 'pfFresh', 'pfNew'].includes(b.id) || b.matches('.gd-btn,.lay-btn') || !plain(b) || /^(refresh|reload|look again)$/i.test(plain(b)); const own = btns.filter(b => !util(b)), id = x => btns.find(b => b.id === x);
    const add = split && split.querySelector('#pfAdd'); let main = own.find(b => b.matches('.primary') && shown(b) && !b.disabled) || own.find(b => b.matches('.primary') && shown(b)) || id('pfNew') || (add && !/^add$/i.test(plain(add)) ? split : null) || null;
    const second = own.filter(b => b !== main && shown(b)).sort((x, y) => y.matches('.danger') - x.matches('.danger')).slice(0, small ? 0 : own.length === 4 ? 3 : 2).sort((x, y) => own.indexOf(x) - own.indexOf(y));
    if (!mb) { mb = document.createElement('button'); mb.type = 'button'; mb.className = 'btn nl-moreb'; mb.innerHTML = 'More <span class="nl-car">▾</span>'; mb.setAttribute('aria-haspopup', 'true');
      mb.onclick = () => { const list = [...st.querySelectorAll('button,a.btn,label.btn')].filter(b => shown(b) && (plain(b) || b.title) && !b.closest('.nl-keep')), seen = new Set(), U = b => b.matches('.gd-btn,.lay-btn') ? 1 : 0; const it = b => ({ t: b.id === 'pfAddMore' ? 'Create something else' : b.matches('.gd-btn') ? 'Guide of this screen' : b.matches('.lay-btn') ? 'Arrange this screen' : plain(b) || b.title, s: b.id === 'pfAddMore' ? 'Everything that can be made from here' : b.disabled ? (b.title || 'Not possible now') : b.title || '', off: b.disabled, go: () => b.click() });
        const A = list.filter(b => !U(b)).map(it).filter(x => !seen.has(x.t) && seen.add(x.t)), B = list.filter(U).map(it); menuOf(mb, A.length && B.length ? [...A, '-', ...B] : [...A, ...B]); }; }
    rest.forEach(e => { if (e.matches('.seg') && e.children.length > 2) { const h = a.closest('.page-head'); $$('.nl-moved', $('#main')).forEach(x => x.remove()); e.classList.add('nl-moved', 'nl-tabs3'); h.after(e); return; }      // the places of the screen stand under its name, as on every other screen
      e.classList.add('nl-keep'); front.appendChild(e); }); second.forEach(b => { b.classList.add('nl-2nd'); b.classList.remove('nl-main'); front.appendChild(b); }); front.appendChild(mb);
    if (main) { main.classList.add('nl-main'); main.classList.remove('nl-2nd'); front.appendChild(main); } if (split && main !== split) st.appendChild(split);
    btns.forEach(b => { if (b === main || second.includes(b)) return; b.classList.remove('nl-2nd', 'nl-main'); st.appendChild(b); }); [...a.children].forEach(c => { if (c !== front && c !== st) st.appendChild(c); });
  }
  /* five numbers in front; a number that is wrong or urgent is never hidden */
  function numbers(m, r) {
    if (m.querySelector('.lay-bar')) return; $$('.kpis', m).forEach(k => { if (k.closest('.modal,.ov')) return; if (!k.classList.contains('nl-kpis')) k.classList.add('nl-kpis'); if (BOARD(r) || OWNHEAD(r) || k.nlDone) return; const T = [...k.children].filter(c => shown(c) && c.matches('.kpi,a,button,div')); if (T.length <= 6) return; k.nlDone = 1;
      let n = 0; const rest = T.filter(t => t.matches('.err,.warn') || t.querySelector('.kpi.err,.kpi.warn') ? false : ++n > 5); if (!rest.length) return; const nm = t => ((t.querySelector('.lbl') || t).textContent || '').replace('?', '').replace(/\s+/g, ' ').trim().slice(0, 26), key = 'k' + r; const b = document.createElement('button'); b.type = 'button'; b.className = 'nl-link';
      const lab = () => { rest.forEach(t => t.classList.toggle('nl-hide', !K[key])); b.textContent = K[key] ? 'Fewer numbers' : `${rest.length} more number${rest.length === 1 ? '' : 's'} – ${rest.slice(0, 3).map(nm).join(', ').toLowerCase()}${rest.length > 3 ? ' …' : ''}`; }; lab(); b.onclick = () => { K[key] = !K[key]; lab(); fit(m); }; k.after(b); });
    fit(m);
  }
  /* one line of filters: the search and four in front, the rest behind one button; a filter that is on is always seen */
  function filters(m, r) {
    $$('.pa-bar,.list-bar,.inv-bar', m).forEach(bar => { const f0 = bar.firstElementChild; if (f0 && !f0.classList.contains('nl-hide') && !f0.querySelector('input,select,button,a') && /^filters?$/i.test(f0.textContent.trim())) f0.classList.add('nl-hide'); if (bar.closest('.modal,.ov,.nl-oldbar,.nl-drawer,table') || bar.nlDone === bar.children.length) return; const kids = [...bar.children].filter(c => !c.classList.contains('nl-fb2'));
      const box = kids.filter(c => shown(c) && (c.matches('select,.ap-wrap,.pa-f') || (c.matches('label') && c.querySelector('select'))) && !c.matches('.mo-search') && !c.querySelector('input:not([type=checkbox])[data-ap-skip]')); const old = bar.querySelector(':scope > .nl-fb2'); if (box.length <= 5) { if (!old) bar.nlDone = bar.children.length; return; }
      const on = c => $$('select', c).concat(c.matches('select') ? [c] : []).some(s => s.multiple ? s.selectedOptions.length : s.selectedIndex > 0); const back = box.slice(4), key = 'f' + r; if (back.length < 2) return;
      const b = old || document.createElement('button'); b.type = 'button'; b.className = 'nl-sel nl-fb2'; const lab = () => { const o = !!K[key]; back.forEach(c => c.classList.toggle('nl-hide', !o && !on(c))); b.setAttribute('aria-expanded', o); b.innerHTML = `${ic('filter')}<span>${o ? 'Fewer filters' : `${back.length} more filters`}</span>`; }; lab(); b.onclick = e => { e.preventDefault(); K[key] = !K[key]; lab(); }; if (!old) back[back.length - 1].after(b); bar.nlDone = bar.children.length; });
  }
  /* the row of places of one screen (Filings · Calendar · Companies …) looks the same everywhere */
  function tabs(m) {
    $$('.card', m).forEach(c => { if (c.nlDone || c.parentElement !== m && !c.parentElement.matches('#main>div') || c.children.length < 4) return; const k = [...c.children]; if (!k.every(x => x.matches('a.btn,button.btn')) || k.filter(x => x.matches('.primary')).length !== 1) return; c.nlDone = 1; c.classList.add('nl-tabs3'); c.classList.remove('card'); });
    $$('.mo-tabs', m).forEach(c => c.classList.add('nl-tabs3'));
    $$('.chips,.seg,.tabs,.month-tabs', m).forEach(c => { if (c.nlDone || c.closest('.modal,.ov,.card,table,.page-head,.nl-drawer,.nl-period')) return; const k = [...c.children]; if (k.length < 2 || !k.every(x => x.matches('a.chip,button.chip,.seg>button,.seg>a'))) return; c.nlDone = 1; c.classList.add('nl-tabs3'); });
  }
  function page() {
    const m = $('#main'); if (!m) return; const r = route(); const h = m.querySelector('.page-head'), h1 = h && h.querySelector('h1');
    if (h1) { const rk = h1.querySelector('.rk-chip'); if (rk && !h1.title) h1.title = rk.textContent.trim() + (rk.title ? ' – ' + rk.title : ''); h.classList.toggle('nl-deep', !!h.querySelector('.crumb a') || r.split('/').length > 2 || /\d/.test(r)); guidePill(); }
    const sub = h && h.querySelector('.sub'); if (sub && !sub.nlDone && sub.textContent.length > 170) { sub.nlDone = 1; sub.classList.add('nl-clamp'); sub.title = 'Press to read all of it'; sub.addEventListener('click', e => { if (!e.target.closest('a,button')) sub.classList.toggle('nl-clamp'); }); }
    autoActions(); numbers(m, r); filters(m, r); tabs(m);
  }

  /* a page draws itself – as soon as it is drawn (before the eye sees it) it is put in order; what its helpers add a little later follows the same way */
  let wait = 0; const soon = () => { if (wait) return; wait = setTimeout(() => { wait = 0; try { page(); } catch (e) { console.error(e); } }, 16); };
  document.body.classList.add('nl-pg');
  new MutationObserver(() => { const r = route(); if (r !== '#/sales') document.body.classList.remove('nl-dr'); if (r === '#/sales') try { sales(); } catch (e) { console.error(e); } try { page(); } catch (e) { console.error(e); } late(page); }).observe($('#main'), { childList: true });
  new MutationObserver(l => { if (l.some(x => [...x.addedNodes].some(n => n.nodeType === 1 && !n.closest('.nl-front,.nl-st,.nl-guide')))) soon(); }).observe($('#main'), { childList: true, subtree: true });
  new MutationObserver(() => { try { top(); } catch (e) { console.error(e); } }).observe($('#top'), { childList: true }); top();
  return { today, sales, top, sw };
};
