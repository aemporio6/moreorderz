/* MoreOrderz – the company mailbox, read only (owner 19-12).
   Owner 16:58 / 16:59: folders as tiles – by urgency (red / orange / yellow / green), by what it is about, by company (marketplaces, suppliers, couriers,
   banks), by shop, by VA and the mailbox's own folders. A tile shows what is waiting; a click opens its emails with tick boxes (ticked = done);
   full filters (urgency, what, company, shop, VA, dates, words); a click on an email opens the whole email. Arrange: the owner's own order of tiles. */
(window.MO.mods = window.MO.mods || {}).mail = function (core) {
  const { $, $$, esc, api, busy, toast, miniForm, modal } = core;
  const PK = 'mailtiles';
  const TONE = { RED: '#d64545', ORANGE: '#ef8a17', YELLOW: '#d9a400', GREEN: '#2f9e44', GREY: '#9aa0a6', NONE: 'var(--line,#d0d5dd)' };
  const TONE_NAME = { RED: 'Danger', ORANGE: 'Important', YELLOW: 'Check', GREEN: 'Info', GREY: 'Junk' };
  const blankF = () => ({ tile: '', tick: 'open', level: '', what: '', platform: '', shop: '', va: '', from: '', to: '', q: '' });
  let F = blankF(), view = 'tiles', openId = null, arranging = false, LAY = null;
  const money = r => r.amount === null ? '' : `${esc(r.currency || '')} ${Number(r.amount).toFixed(2)}`;
  const dot = l => `<span title="${esc(TONE_NAME[l] || '')}" style="display:inline-block;width:10px;height:10px;border-radius:50%;background:${TONE[l] || TONE.NONE};vertical-align:middle"></span>`;
  const go = () => { const p = new URLSearchParams(); if (view === 'rules') p.set('view', 'rules'); else if (view === 'list') { p.set('view', 'list'); Object.entries(F).forEach(([k, v]) => { if (v && !(k === 'tick' && v === 'open')) p.set(k, v); }); } history.replaceState(null, '', '#/mail' + (p.toString() ? '?' + p : '')); pageMail(); };

  async function layout() { if (LAY) return LAY; try { LAY = (((await api('prefs/' + PK)).list) || {}).layout || {}; } catch (e) { LAY = {}; } LAY.tiles = LAY.tiles || []; LAY.order = LAY.order || []; LAY.tilesHidden = LAY.tilesHidden || []; return LAY; }
  const saveLay = () => api('prefs/' + PK, { method: 'POST', body: { layout: LAY } }).then(() => toast('Your order of tiles is saved')).catch(e => toast(e.message, 'err'));

  async function pageMail() {
    const h = new URLSearchParams((location.hash.split('?')[1] || ''));
    if (h.get('view') === 'rules') view = 'rules'; else if (h.get('view') === 'list' || h.get('tile')) { view = 'list'; const n = blankF(); Object.keys(n).forEach(k => { if (h.get(k) !== null) n[k] = h.get(k); }); F = n; } else view = 'tiles';
    if (h.get('open')) { openId = +h.get('open'); if (view === 'tiles') { view = 'list'; F = blankF(); F.tick = 'all'; } }      // a task / front-page link opens that one email
    const msg = { ok: ['done', 'The company mailbox is connected (read only).'], missing: ['err', 'The Google sign-in client is not set up yet (the same one as Google Drive).'], refused: ['err', 'Google sign-in was not allowed – nothing changed.'], bad: ['err', 'The answer from Google did not match – press Connect again.'], failed: ['err', 'Google did not accept the sign-in – press Connect again.'], owner: ['err', 'Only the Owner connects the mailbox.'] }[h.get('mail')];
    const q = view === 'list' ? Object.fromEntries(Object.entries(F).filter(([, v]) => v !== '')) : { tab: 'important' };
    if (view === 'list' && !q.tick) q.tick = 'open';
    busy(true); let d; try { d = await api('mail?' + new URLSearchParams(q)); if (view === 'tiles') await layout(); } catch (e) { busy(false); $('#main').innerHTML = `<div class="card"><div class="empty"><div>${esc(e.message)}</div></div></div>`; return; } busy(false);
    const S = d.state, C = d.counts, own = S && (window.MO.S.boot.user || {}).role === 'OWNER';
    $('#main').innerHTML = `<div class="page-head"><div><h1>Mail</h1><div class="sub">The company mailbox, read only – the tool never sends, deletes or changes an email. Every email goes into its own box: red = danger, orange = important today, yellow = check this week, green = for information. A tick = done. An email is never proof on its own – money waits for its bank line.</div></div>
        <div class="actions">${S.connected ? `<span class="chip done">Reading ${esc(S.mailbox || '')}</span> <span class="small muted">last read ${esc(S.last_pull || '–')}</span> <button class="btn" id="mlPull">Read now</button>` : ''}${own && S.connected ? ' <button class="btn" id="mlHist" title="Read older emails too – a few hundred every 15 minutes">Older emails…</button>' : ''}${own ? ` <a class="btn ${S.connected ? '' : 'primary'}" href="/connect/google-mail/start">${S.connected ? 'Connect again' : 'Connect the company mailbox'}</a>` : ''}</div></div>
      ${own && S.connected ? `<div class="card" style="margin-bottom:10px"><div class="card-b small" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center"><b>Mailboxes read:</b> ${(S.mailboxes || []).map(b => `<span class="chip ${b.connected && !b.last_error ? 'done' : 'warn'}" title="last read ${esc(b.last_pull || '–')}${b.last_error ? ' · ' + esc(b.last_error) : ''}">${esc(b.mailbox || 'not signed in yet')} · ${b.emails}</span>`).join(' ')}
        <a class="btn sm" href="/connect/google-mail/start?another=1" title="e.g. the mailbox your bank writes to – read only, you allow it on Google's own page">+ Connect another mailbox</a><span class="muted">Not Gmail? Set that mailbox to forward to one of these – it is read the same way.</span></div></div>` : ''}
      ${msg ? `<div class="card" style="margin-bottom:10px"><div class="card-b"><span class="chip ${msg[0]}">${esc(msg[1])}</span></div></div>` : ''}
      ${!S.connected ? `<div class="card" style="margin-bottom:12px;border-left:4px solid var(--warn,#e0a800)"><div class="card-b"><b>Not connected yet.</b> The Owner presses <b>Connect the company mailbox</b> and allows "read" on Google's own page. No password is typed into the tool.${S.last_error ? `<div class="small" style="color:var(--err)">${esc(S.last_error)}</div>` : ''}</div></div>` : S.last_error ? `<div class="card" style="margin-bottom:12px;border-left:4px solid var(--err)"><div class="card-b">Last read failed: ${esc(S.last_error)}</div></div>` : ''}
      ${C.suspicious ? `<div class="card" style="margin-bottom:12px;border-left:4px solid ${TONE.RED}"><div class="card-b"><b>${C.suspicious} suspicious email(s)</b> – the sender check failed or the sender only looks like a known company. Do not click their links or pay from them.</div></div>` : ''}
      <div class="card" style="padding:8px 12px;display:flex;gap:6px;flex-wrap:wrap;align-items:center">
        <button class="btn sm ${view === 'tiles' ? 'primary' : ''}" data-view="tiles">▦ Folders</button><button class="btn sm ${view === 'list' && !F.tile ? 'primary' : ''}" data-view="list">☰ All emails (filters)</button><button class="btn sm ${view === 'rules' ? 'primary' : ''}" data-view="rules">Sender rules</button>
        ${view === 'tiles' ? `<span style="flex:1"></span><button class="btn sm ${arranging ? 'primary' : ''}" id="mlArrange">${arranging ? '✓ Finish arranging' : '⇅ Arrange tiles'}</button>${arranging ? ' <button class="btn sm" id="mlArrReset">Back to the standard order</button>' : ''}` : ''}</div>
      <div id="mlBody"></div>`;
    $$('#main [data-view]').forEach(b => b.onclick = () => { view = b.dataset.view; arranging = false; if (view === 'list') F = blankF(); go(); });
    if ($('#mlHist')) $('#mlHist').onclick = () => miniForm('Read older emails', 'The tool reads backwards from the oldest email it has – a few hundred every 15 minutes. Old warnings make no tasks; they only fill the folders.', [{ name: 'days', label: 'How far back', options: [['30', '30 days'], ['90', '90 days'], ['180', '6 months'], ['365', '1 year']], value: '90' }], v => api('mail/history', { method: 'POST', body: v }), 'Start');
    if ($('#mlPull')) $('#mlPull').onclick = async () => { busy(true); try { const r = await api('mail/pull', { method: 'POST' }); toast(r.why ? r.why : `${r.new} new email(s) read.`, r.why ? 'warn' : 'ok'); } catch (e) { toast(e.message, 'err'); } busy(false); pageMail(); };
    if (view === 'rules') { $('#mlBody').innerHTML = rulesHtml(d); return wireRules(d); }
    if (view === 'tiles') return drawTiles(d);
    drawList(d);
  }

  // ---------- the tiles ----------
  function ordered(list, keyOf, order) { const pos = k => { const i = order.indexOf(k); return i < 0 ? 1e6 : i; }; return list.map((x, i) => [x, i]).sort((a, b) => (pos(keyOf(a[0])) - pos(keyOf(b[0]))) || (a[1] - b[1])).map(a => a[0]); }
  function drawTiles(d) {
    const secs = ordered(d.tiles, s => 's:' + s.key, LAY.order);
    const hid = new Set(LAY.tilesHidden);
    const tile = (t, sk) => {
      if (hid.has(t.key) && !arranging) return '';
      const junk = t.key === 'what:JUNK', c = TONE[junk ? 'GREY' : t.tone] || TONE.NONE, badge = (n, txt, col) => n ? `<span class="chip" style="background:${col}1f;color:${col};border-color:${col}55">${txt}</span>` : '';
      return `<div class="card ml-tile" data-tile="${esc(t.key)}" data-sec="${esc(sk)}" style="margin:0;padding:10px 12px;cursor:pointer;border-left:6px solid ${c};${hid.has(t.key) ? 'opacity:.45;' : ''}min-height:104px;display:flex;flex-direction:column;gap:4px">
        <div style="display:flex;align-items:center;gap:8px">${t.icon ? `<span style="font-size:18px;width:22px;text-align:center;color:${c}">${esc(t.icon)}</span>` : ''}<b style="flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="${esc(t.name)}">${esc(t.name)}</b>
          <span style="font-size:22px;font-weight:700;color:${t.open ? c : 'var(--muted,#888)'}" title="${junk ? 'kept out of sight' : 'not ticked yet'}">${junk ? t.total : t.open}</span></div>
        ${t.about ? `<div class="small muted">${esc(t.about)}</div>` : ''}
        <div style="display:flex;gap:4px;flex-wrap:wrap">${badge(t.risk, '🛡 ' + t.risk + ' risk', TONE.RED)}${badge(t.late, '⏰ ' + t.late + ' late', TONE.RED)}${badge(t.act, '⚑ ' + t.act + ' to do', TONE.ORANGE)}${badge(t.money, '💷 ' + t.money + ' money', TONE.YELLOW)}${badge(t.today, t.today + ' today', TONE.GREEN)}</div>
        <div class="small muted" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="${esc(t.last || '')}">${t.last ? esc(t.last_when.slice(5) + ' · ' + t.last) : (t.total ? '' : 'Nothing yet')}</div>
        <div class="small muted">${junk ? 'kept out of sight – nothing to do' : `${t.total} in all · ${t.total - t.open} ticked`}</div>
        ${arranging ? `<div style="display:flex;gap:4px;margin-top:2px"><button class="btn sm" data-mv="-1" title="Earlier">◀</button><button class="btn sm" data-mv="1" title="Later">▶</button><button class="btn sm" data-hide>${hid.has(t.key) ? 'Show' : 'Hide'}</button></div>` : ''}</div>`;
    };
    $('#mlBody').innerHTML = secs.map(s => {
      const tiles = ordered(s.tiles, t => t.key, LAY.tiles); const shown = tiles.filter(t => arranging || !hid.has(t.key));
      if (!shown.length) return '';
      return `<div class="ml-sec" data-s="${esc(s.key)}" style="margin:14px 0 6px"><div style="display:flex;align-items:center;gap:8px;margin-bottom:6px"><h3 style="margin:0">${esc(s.title)}</h3><span class="small muted">${shown.length} box(es)</span>
          ${arranging ? `<button class="btn sm" data-smv="-1">▲ Up</button><button class="btn sm" data-smv="1">▼ Down</button>` : ''}</div>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:10px">${shown.map(t => tile(t, s.key)).join('')}</div></div>`;
    }).join('') + (hid.size && !arranging ? `<div class="small muted" style="margin-top:10px">${hid.size} hidden tile(s) – press ⇅ Arrange tiles to show them again.</div>` : '');
    $('#mlArrange').onclick = () => { arranging = !arranging; if (!arranging) saveLay(); pageMail(); };
    if ($('#mlArrReset')) $('#mlArrReset').onclick = () => { LAY = { tiles: [], order: [], tilesHidden: [] }; saveLay(); arranging = false; pageMail(); };
    const allKeys = secs.flatMap(s => ordered(s.tiles, t => t.key, LAY.tiles).map(t => t.key));
    $$('#mlBody [data-tile]').forEach(el => el.onclick = e => {
      const k = el.dataset.tile;
      if (arranging) {
        const mv = e.target.closest('[data-mv]'), hd = e.target.closest('[data-hide]');
        if (mv) { const secKeys = ordered(secs.find(s => s.key === el.dataset.sec).tiles, t => t.key, LAY.tiles).map(t => t.key); const i = secKeys.indexOf(k), j = i + +mv.dataset.mv; if (j < 0 || j >= secKeys.length) return; [secKeys[i], secKeys[j]] = [secKeys[j], secKeys[i]]; LAY.tiles = allKeys.filter(x => !secKeys.includes(x)).concat(secKeys); drawTiles(d); }
        if (hd) { LAY.tilesHidden = LAY.tilesHidden.includes(k) ? LAY.tilesHidden.filter(x => x !== k) : LAY.tilesHidden.concat(k); drawTiles(d); }
        return;
      }
      F = blankF(); F.tile = k; view = 'list'; go();
    });
    $$('#mlBody [data-smv]').forEach(b => b.onclick = () => { const order = secs.map(s => 's:' + s.key), k = 's:' + b.closest('[data-s]').dataset.s, i = order.indexOf(k), j = i + +b.dataset.smv; if (j < 0 || j >= order.length) return; [order[i], order[j]] = [order[j], order[i]]; LAY.order = order; drawTiles(d); });
  }

  // ---------- one folder / all emails, with filters and tick boxes ----------
  function drawList(d) {
    const O = d.options;
    const sel = (k, label, opts, all) => `<label class="small" style="display:flex;flex-direction:column;gap:3px;flex:1 1 150px;min-width:140px;max-width:240px"><span class="muted">${label}</span><select data-f="${k}"><option value="">${all}</option>${opts.map(([v, l]) => `<option value="${esc(v)}" ${String(v) === String(F[k]) ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select></label>`;
    const date = (k, label) => `<label class="small" style="display:flex;flex-direction:column;gap:3px;flex:0 1 150px"><span class="muted">${label}</span><input type="date" data-f="${k}" value="${esc(F[k])}"></label>`;
    const ticks = [['open', 'Not ticked'], ['done', 'Ticked (done)'], ['all', 'All']];
    const rows = d.rows;
    $('#mlBody').innerHTML = `
      <div class="card" style="padding:10px 12px;margin-top:10px">
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px">${F.tile ? `<button class="btn sm" id="mlBack">← All folders</button><h3 style="margin:0">${esc(d.tile_name || F.tile)}</h3>` : '<h3 style="margin:0">All emails</h3>'}
          <span style="flex:1"></span>${ticks.map(([k, l]) => `<button class="btn sm ${F.tick === k ? 'primary' : ''}" data-tick="${k}">${l}</button>`).join('')}</div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
          ${sel('level', 'Urgency', Object.entries(O.levels), 'Every urgency')}${sel('what', 'About', Object.entries(O.folders), 'Everything')}${sel('platform', 'Company / marketplace / bank', O.platforms.map(p => [p, p]), 'Every company')}
          ${sel('shop', 'Shop', O.shops.map(s => [s.id, s.name]), 'Every shop')}${sel('va', 'VA', (O.vas || []).map(v => [v.id, v.name]), 'Every VA')}${date('from', 'From date')}${date('to', 'To date')}
          <label class="small" style="display:flex;flex-direction:column;gap:3px;flex:1 1 200px;min-width:180px"><span class="muted">Words (subject, sender, order / ref)</span><input data-f="q" value="${esc(F.q)}" placeholder="Type and press Enter"></label><button class="btn" id="mlClear">Clear filters</button></div></div>
      <div class="card"><div style="display:flex;gap:8px;align-items:center;padding:8px 12px;flex-wrap:wrap"><span class="small muted">${rows.length >= 500 ? 'The newest 500 – narrow with the filters' : rows.length + ' email(s)'}</span><span style="flex:1"></span>
          <button class="btn sm" id="mlTickSel" disabled>✓ Tick selected</button><button class="btn sm" id="mlUntickSel" disabled>Untick selected</button></div>
        <div class="tbl-wrap"><table class="t"><thead><tr><th style="width:34px"><input type="checkbox" id="mlAll" title="Select all shown"></th><th style="width:42px">Done</th><th>When</th><th>From</th><th>About</th><th>Subject</th><th>Shop</th><th class="num">Amount</th><th>State</th></tr></thead><tbody>
        ${rows.map(r => `<tr data-row="${r.id}" style="cursor:pointer;border-left:4px solid ${TONE[r.level] || TONE.NONE};${r.ticked ? 'opacity:.6' : ''}">
          <td><input type="checkbox" data-sel="${r.id}"></td>
          <td>${['JUNK', 'DUP'].includes(r.status) ? '' : `<button class="btn sm ${r.ticked ? 'primary' : ''}" data-tk="${r.id}" title="${r.ticked ? 'Done – press to open again' : 'Press when done'}" style="min-width:30px">${r.ticked ? '✓' : '○'}</button>`}</td>
          <td style="white-space:nowrap">${dot(r.level)} ${esc(r.when)}<div class="small muted">${r.age} day(s)</div></td>
          <td>${esc(r.platform || r.from)}<div class="small muted">${esc(r.from_addr || '')}</div></td>
          <td><span class="chip" style="border-color:${TONE[r.level]}66">${esc(r.kind_label)}</span>${r.trust === 'FAIL' ? ' <span class="chip err">suspicious</span>' : ''}${r.dups ? ` <span class="small muted">+${r.dups} copy</span>` : ''}</td>
          <td><b style="font-weight:${r.ticked ? 400 : 600}">${esc(r.subject || '(no subject)')}</b><div class="small muted" style="max-width:520px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${esc(r.snippet || '')}</div></td>
          <td>${esc(r.shop || '–')}</td><td class="num">${money(r)}</td>
          <td>${esc(r.status_label)}${r.due ? `<div class="small" style="${r.late === 'red' ? 'color:var(--err)' : ''}">answer by ${esc(r.due)}</div>` : ''}</td></tr>`).join('') || `<tr><td colspan="9"><div class="empty"><div>${d.state.connected ? (F.tick === 'open' ? 'Nothing waiting here – all ticked.' : 'Nothing here.') : 'Nothing read yet.'}</div></div></td></tr>`}</tbody></table></div></div>`;
    if ($('#mlBack')) $('#mlBack').onclick = () => { view = 'tiles'; F = blankF(); go(); };
    $$('#mlBody [data-tick]').forEach(b => b.onclick = () => { F.tick = b.dataset.tick; go(); });
    $$('#mlBody select[data-f], #mlBody input[type=date][data-f]').forEach(el => el.onchange = () => { F[el.dataset.f] = el.value; go(); });
    $('#mlBody input[data-f=q]').onkeydown = e => { if (e.key === 'Enter') { F.q = e.target.value.trim(); go(); } };
    $('#mlClear').onclick = () => { const t = F.tile; F = blankF(); F.tile = t; go(); };
    const selIds = () => $$('#mlBody [data-sel]').filter(c => c.checked).map(c => +c.dataset.sel);
    const sync = () => { const n = selIds().length; $('#mlTickSel').disabled = $('#mlUntickSel').disabled = !n; $('#mlTickSel').textContent = n ? `✓ Tick ${n} selected` : '✓ Tick selected'; };
    $('#mlAll').onchange = e => { $$('#mlBody [data-sel]').forEach(c => c.checked = e.target.checked); sync(); };
    $$('#mlBody [data-sel]').forEach(c => { c.onclick = e => e.stopPropagation(); c.onchange = sync; });
    const tick = async (ids, done) => { try { const x = await api('mail/tick', { method: 'POST', body: { ids, done: done ? 1 : 0 } }); toast(x.message); } catch (e) { toast(e.message, 'err'); } pageMail(); };
    $('#mlTickSel').onclick = () => tick(selIds(), true); $('#mlUntickSel').onclick = () => tick(selIds(), false);
    $$('#mlBody [data-tk]').forEach(b => b.onclick = e => { e.stopPropagation(); const r = rows.find(x => x.id === +b.dataset.tk); tick([r.id], !r.ticked); });
    $$('#mlBody [data-row]').forEach(tr => tr.onclick = e => { if (e.target.closest('a,button,input')) return; show(d, +tr.dataset.row); });
    if (openId) { const id = openId; openId = null; if (rows.some(r => r.id === id)) show(d, id); }
  }

  // ---------- the whole email ----------
  async function show(d, id) {
    const r = d.rows.find(x => x.id === id); if (!r) return; const shops = d.options.shops;
    const m = modal(r.subject || '(no subject)', `${TONE_NAME[r.level] || ''} · ${r.kind_label} · from ${r.from_addr || ''} · ${r.when}`,
      `<div class="small" style="display:grid;grid-template-columns:120px 1fr;gap:4px 10px">${[['Urgency', (TONE_NAME[r.level] || '') + ' – ' + ((d.options.levels || {})[r.level] || '')], ['State', r.status_label + (r.due ? ' – answer by ' + r.due : '')], ['Sender check', r.trust === 'PASS' ? 'passed (SPF / DKIM / DMARC)' : r.trust === 'FAIL' ? 'FAILED – treat as suspicious' : 'not shown by the mail server'], ['Amount', money(r) || '–'], ['Order / ref', r.ref || '–'], ['Shop', r.shop || '– not known yet'], ['Why here', r.why || '–'], ['Files', (r.files || []).map(f => f.name).join(', ') || '–']].map(([k, v]) => `<b>${k}</b><span>${esc(v)}</span>`).join('')}</div>
       <div id="mlText" style="margin-top:10px;padding:12px;border:1px solid var(--line);border-radius:8px;white-space:pre-wrap;max-height:55vh;overflow:auto;line-height:1.5">Opening the email…</div>
       <div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
         ${r.ticked ? '<button class="btn sm" id="mlReopen">Open again</button>' : '<button class="btn sm primary" id="mlDone">✓ Done…</button>'}
         <select id="mlShopSet" style="min-width:200px"><option value="">Whose shop…</option>${shops.map(s => `<option value="${s.id}" ${s.id === r.shop_id ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}</select><label class="small"><input type="checkbox" id="mlRemember" checked> remember this sender</label><button class="btn sm" id="mlLinkGo">Save shop</button>
         ${r.status === 'JUNK' ? '<button class="btn sm" id="mlNotJunk">Not junk</button>' : '<button class="btn sm" id="mlJunk">Junk</button>'}
         ${r.task ? `<a class="btn sm" href="#/tasks/${r.task}">Its task</a>` : ''}${r.link ? `<a class="btn sm" href="${esc(r.link)}">Matched record</a>` : ''}<a class="btn sm" id="mlGmail" target="_blank" rel="noopener" style="display:none">Open in Gmail ↗</a></div>`, '');
    const act = async (p, body, ok) => { try { const x = await api(p, { method: 'POST', body }); toast(x.message || ok); m.close(); pageMail(); } catch (e) { toast(e.message, 'err'); } };
    $('#mlLinkGo', m.ov).onclick = () => act(`mail/${id}/link`, { shop: $('#mlShopSet', m.ov).value || null, remember: $('#mlRemember', m.ov).checked ? 1 : 0 }, 'Saved');
    if ($('#mlDone', m.ov)) $('#mlDone', m.ov).onclick = () => { m.close(); miniForm('Done', 'What was done? (kept with the email and its task – may stay empty)', [{ name: 'note', label: 'Note' }], async v => { const x = await api(`mail/${id}/done`, { method: 'POST', body: { done: 1, note: v.note || '' } }); pageMail(); return x; }, 'Done'); };
    if ($('#mlReopen', m.ov)) $('#mlReopen', m.ov).onclick = () => act(`mail/${id}/done`, { done: 0 }, 'Opened');
    if ($('#mlJunk', m.ov)) $('#mlJunk', m.ov).onclick = () => act(`mail/${id}/junk`, { junk: 1, remember: $('#mlRemember', m.ov).checked ? 1 : 0 }, 'Junk');
    if ($('#mlNotJunk', m.ov)) $('#mlNotJunk', m.ov).onclick = () => act(`mail/${id}/junk`, { junk: 0, remember: $('#mlRemember', m.ov).checked ? 1 : 0 }, 'Back');
    try { const b = await api(`mail/${id}/body`); const box = $('#mlText', m.ov); if (!box) return; box.textContent = b.text || r.snippet || '(no text)'; if (b.why) box.insertAdjacentHTML('beforebegin', `<div class="small muted" style="margin-top:8px">${esc(b.why)}</div>`); if (b.gmail) { const g = $('#mlGmail', m.ov); g.href = b.gmail; g.style.display = ''; } }
    catch (e) { const box = $('#mlText', m.ov); if (box) box.textContent = r.snippet || e.message; }
  }

  // ---------- sender rules ----------
  function rulesHtml(d) {
    const kinds = Object.entries(d.options.kinds).concat([['MARKETPLACE', 'Marketplace (sort by words)'], ['SUPPLIER', 'Supplier (sort by words)'], ['CARRIER', 'Carrier (sort by words)'], ['BANK', 'Bank / money provider (sort by words)']]);
    window._mlKinds = kinds;
    return `<div class="card" style="margin-top:10px"><div class="card-h"><h3>Sender rules</h3><button class="btn sm primary" id="mlRuleAdd">+ Rule</button></div><div class="card-b small muted">A rule says what the emails of a sender are and which company tile they go to. "Words" (optional, separated by |) must appear in the subject or the first lines. The first fitting rule wins (lower order first). Rules learned from your choices on an email are listed too.</div>
      <div class="tbl-wrap"><table class="t"><thead><tr><th>Order</th><th>Sender</th><th>Words</th><th>What</th><th>Company</th><th>Trusted</th><th>Shop</th><th>On</th><th></th></tr></thead><tbody>${(d.rules || []).map(r => `<tr><td>${r.sort}</td><td>${esc(r.match_from)}</td><td class="small">${esc(r.match_subject || '–')}</td><td>${esc((kinds.find(k => k[0] === r.kind) || [0, r.kind])[1])}</td><td>${esc(r.platform || '')}</td><td>${+r.f_trusted ? 'yes' : 'no'}</td><td>${r.fk_id_branch ? esc((d.options.shops.find(s => s.id === +r.fk_id_branch) || {}).name || '#' + r.fk_id_branch) : ''}</td><td>${+r.f_active ? '<span class="chip done">on</span>' : '<span class="chip">off</span>'}</td><td><button class="btn sm" data-rule="${r.id}">Change</button></td></tr>`).join('')}</tbody></table></div></div>`;
  }
  function wireRules(d) {
    const form = r => miniForm(r ? 'Change rule' : 'New rule', 'Used for the next emails.', [{ name: 'match_from', label: 'Sender (domain like ebay.co.uk, or an address)', required: true, value: r ? r.match_from : '' }, { name: 'match_subject', label: 'Words (optional, separated by |)', value: r ? r.match_subject || '' : '' },
      { name: 'kind', label: 'What these emails are', required: true, options: window._mlKinds, value: r ? r.kind : '' }, { name: 'platform', label: 'Company name (its tile)', value: r ? r.platform || '' : '' }, { name: 'sort', label: 'Order (lower first)', type: 'number', value: r ? r.sort : 50 },
      { name: 'f_trusted', label: 'Trusted sender', options: [['1', 'Yes'], ['0', 'No']], value: r ? String(r.f_trusted) : '1' }, { name: 'f_active', label: 'On', options: [['1', 'On'], ['0', 'Off']], value: r ? String(r.f_active) : '1' }],
      async v => { const x = await api('mail/rule' + (r ? '/' + r.id : ''), { method: 'POST', body: { ...v, f_trusted: +v.f_trusted, f_active: +v.f_active } }); pageMail(); return x; }, 'Save');
    if (!$('#mlRuleAdd')) return;
    $('#mlRuleAdd').onclick = () => form(null);
    $$('#main [data-rule]').forEach(b => b.onclick = () => form(d.rules.find(r => +r.id === +b.dataset.rule)));
  }
  return { pageMail };
};
