/* MoreOrderz Capture (THE BIG PLAN 2.3) – the side panel: connect once with one press, then everything is done here:
   mark / crop / blur the picture, read it, see what it is and where it goes, Do it (with Undo) or Keep it – the tool never has to be opened. */
const B = (self.MO_BASE || '').replace(/\/$/, '');
const $ = s => document.querySelector(s), $$ = s => [...document.querySelectorAll(s)];
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const main = () => $('#main');
const S = { token: '', who: null, kinds: null, item: null, blob: null, pend: null, ocr: null };
function toast(m, err) { const t = $('#toast'); t.textContent = m; t.className = err ? 'err' : ''; t.hidden = false; clearTimeout(t._t); t._t = setTimeout(() => { t.hidden = true; }, 5000); }
const store = { get: async k => (await chrome.storage.local.get(k))[k], set: (k, v) => chrome.storage.local.set({ [k]: v }), del: k => chrome.storage.local.remove(k) };

async function api(path, opt = {}) {
  const h = { Accept: 'application/json', Authorization: 'Device ' + S.token };
  if (opt.body && !(opt.body instanceof FormData)) h['Content-Type'] = 'application/json';
  const r = await fetch(B + '/api/device/' + path, { method: opt.method || 'GET', headers: h, body: opt.body ? (opt.body instanceof FormData ? opt.body : JSON.stringify(opt.body)) : undefined });
  const d = await r.json().catch(() => ({}));
  if (r.status === 401) { S.token = ''; await store.del('token'); connectView(d.message); throw new Error(d.message || 'Not connected'); }
  if (!r.ok) { const e = new Error(d.message || 'Something went wrong – nothing was saved.'); e.data = d; throw e; }
  return d;
}

// ---------- connect once (no key is typed: the tool says "Allow this device", this panel collects its own key) ----------
function connectView(why) {
  $('#who').textContent = 'not connected';
  main().innerHTML = `<div class="card"><h2>Connect to MoreOrderz</h2><p class="mute">${why ? esc(why) + '<br>' : ''}One press, once. The tool opens in a tab where you are signed in – press <b>Allow this device</b> there. This panel then stays connected (it renews itself) until you switch it off in Setup › My devices.</p>
    <button class="btn primary wide" id="conn">Connect</button><p class="mute" id="connMsg"></p><p class="mute">Tool: ${esc(B)}</p></div>`;
  $('#conn').onclick = connect;
}
async function connect() {
  $('#conn').disabled = true; const msg = t => { $('#connMsg').textContent = t; };
  try {
    const name = 'Chrome on ' + (navigator.userAgentData && navigator.userAgentData.platform || (/Mac/.test(navigator.userAgent) ? 'Mac' : /Win/.test(navigator.userAgent) ? 'Windows' : 'this computer'));
    const r = await fetch(B + '/api/device/start', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ kind: 'CHROME', name }) });
    const s = await r.json(); if (!r.ok) throw new Error(s.message || 'The tool did not answer.');
    chrome.tabs.create({ url: s.open }); msg('Press “Allow this device” in the tab that opened…');
    const until = Date.now() + (s.valid_minutes || 10) * 60000;
    while (Date.now() < until) {
      await new Promise(x => setTimeout(x, (s.poll_seconds || 2) * 1000));
      const c = await fetch(B + '/api/device/claim', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ pair: s.pair, secret: s.secret }) });
      const d = await c.json().catch(() => ({}));
      if (c.ok && d.token) { S.token = d.token; await store.set('token', d.token); toast('Connected as ' + d.user + ' – ' + d.company); return start(); }
      if (!c.ok) throw new Error(d.message || 'Not connected.');
    }
    throw new Error('No answer within 10 minutes – press Connect again.');
  } catch (e) { msg(e.message); $('#conn').disabled = false; }
}

// ---------- start: who am I, then what is waiting ----------
async function start() {
  S.token = (await store.get('token')) || ''; if (!S.token) return connectView();
  try { S.who = await api('me'); $('#who').textContent = S.who.user + ' · ' + S.who.company; } catch (e) { return; }
  if (S.who.until) { const days = (new Date(S.who.until.replace(' ', 'T')) - Date.now()) / 864e5; if (days < 150) api('rotate', { method: 'POST' }).then(r => { S.token = r.token; store.set('token', r.token); }).catch(() => {}); }      // a fresh key now and then, by itself
  const p = (await chrome.storage.session.get('pending')).pending; if (p) { await chrome.storage.session.remove('pending'); return take(p); }
  idle();
}
chrome.runtime.onMessage.addListener(async m => { if (m.pending && S.token) { const p = (await chrome.storage.session.get('pending')).pending; if (p) { await chrome.storage.session.remove('pending'); take(p); } } });

function idle() {
  S.item = null; S.blob = null; S.pend = null;
  main().innerHTML = `<div class="card"><h2>Bring something in</h2><p class="mute">Right-click on any page: <b>selected words</b>, a <b>picture</b>, a <b>link</b>, the <b>whole page</b> – or <b>Cut a part of the screen</b>. Or here:</p>
    <label class="btn wide">📎 Choose a picture or file<input type="file" id="file" hidden></label>
    <textarea id="free" placeholder="…or write / paste words, a chat, an amount, a tracking number" style="margin-top:8px"></textarea>
    <div class="row"><button class="btn primary" id="go">Read it</button></div></div>
    <p class="mute">Connected as ${esc(S.who ? S.who.user : '')}. Switch it off any time in Setup › My devices.</p>`;
  $('#file').onchange = e => { const f = e.target.files[0]; if (f) take({ type: 'file', file: f }); };
  $('#go').onclick = () => { const t = $('#free').value.trim(); if (t) take({ type: 'text', text: t }); else toast('Write something or choose a file first', true); };
}

// ---------- one thing: edit, read ----------
async function take(p) {
  if (p.type === 'error') { toast(p.text, true); return idle(); }
  S.pend = p; S.blob = null;
  if (p.type === 'file') S.blob = p.file;
  if (p.type === 'cut' && p.data) S.blob = await (await fetch(p.data)).blob();
  if (p.type === 'image' && p.src) { try { const r = await fetch(p.src); if (!r.ok) throw 0; S.blob = await r.blob(); } catch (e) { p.link = p.src; p.note = 'The picture could not be taken from the page – its link is sent instead (or use “Cut a part of the screen”).'; } }
  const isImg = S.blob && /^image\//.test(S.blob.type);
  if (isImg && (p.type === 'cut' || p.type === 'image')) { const e = await moEditImage(S.blob, p.type === 'cut' ? 'crop' : 'pen'); if (e) S.blob = e; }
  draw();
}
function draw() {
  const p = S.pend, isImg = S.blob && /^image\//.test(S.blob.type);
  main().innerHTML = `<div class="card">${isImg ? `<img class="pic" id="pic" src="${URL.createObjectURL(S.blob)}"><div class="row"><button class="btn" id="edit">✎ Crop, mark, blur…</button></div>` : S.blob ? `<p><span class="chip">${esc(S.blob.name || 'file')}</span></p>` : ''}
    ${p.note ? `<p class="mute">${esc(p.note)}</p>` : ''}
    <textarea id="txt" placeholder="Words that go with it (optional)">${esc(p.type === 'page' ? (p.title || '') : (p.text || ''))}</textarea>
    <input id="lnk" placeholder="Link" value="${esc(p.link || '')}" style="margin-top:6px">
    <div class="row"><button class="btn" id="back">Cancel</button><button class="btn primary" id="read">Read it</button></div><p class="mute" id="note"></p></div>`;
  if ($('#edit')) $('#edit').onclick = async () => { const e = await moEditImage(S.blob, 'pen'); if (e) { S.blob = e; draw(); } };
  $('#back').onclick = idle; $('#read').onclick = read;
}
async function ocr(blob, note) {      // never stuck: "Skip reading" or 2 minutes, and it goes on without the words of the picture
  if (!self.Tesseract) return '';
  let skip; const skipped = new Promise(res => { skip = res; });
  const n = $('#note'); if (n) n.insertAdjacentHTML('afterend', '<p class="mute" id="skipBox"><a href="#" id="skipR">Skip reading the picture</a></p>');
  if ($('#skipR')) $('#skipR').onclick = e => { e.preventDefault(); skip(''); };
  const out = await Promise.race([ocrRun(blob, note), skipped, new Promise(res => setTimeout(() => res(''), 120000))]);
  if ($('#skipBox')) $('#skipBox').remove(); return out;
}
async function ocrRun(blob, note) {
  try {
    if (!S.ocr) { note('loading the picture reader (first time only)…'); S.ocr = await Tesseract.createWorker(['eng', 'chi_sim'], 1, { workerPath: chrome.runtime.getURL('tess/worker.min.js'), corePath: chrome.runtime.getURL('tess/tesseract-core-lstm.wasm.js'), workerBlobURL: false,
      logger: m => { if (m.status === 'recognizing text') note('reading the picture ' + Math.round((m.progress || 0) * 100) + ' %'); } }); }
    return ((await S.ocr.recognize(blob)).data || {}).text || '';
  } catch (e) { note('the picture could not be read here – type its key words if they matter'); return ''; }
}
async function read() {
  const p = S.pend, note = t => { $('#note').textContent = t; }; $('#read').disabled = true;
  const typed = $('#txt').value.trim(), link = $('#lnk').value.trim();
  try {
    let r;
    if (S.blob) {
      const isImg = /^image\//.test(S.blob.type); const tx = isImg ? await ocr(S.blob, note) : '';
      note('understanding…'); const fd = new FormData(); fd.append('files[0]', S.blob, S.blob.name || (p.type === 'cut' ? 'screen ' : 'picture ') + new Date().toISOString().slice(0, 16).replace('T', ' ') + (isImg ? '.jpg' : ''));
      const all = [typed, link && !typed.includes(link) ? link : '', tx].filter(Boolean).join('\n\n'); if (all) { fd.append('texts[0]', all); fd.append('readers[0]', tx ? 'OCR (Chrome)' : 'typed'); }
      r = await api('capture', { method: 'POST', body: fd });
    } else {
      const body = { text: p.type === 'page' ? [typed, p.text].filter(Boolean).join('\n\n') : typed, title: p.title || '', page: p.page || '' };
      if (p.type === 'link' || (p.type === 'image' && !S.blob)) body.link = link; else if (link && !body.text.includes(link)) body.text = (body.text ? body.text + '\n' : '') + link;
      r = await api('capture', { method: 'POST', body });
    }
    (r.errors || []).forEach(e => toast(e)); S.item = r.items[0];
    if (S.item.auto) return done({ message: S.item.auto.message, link: B + '/' + S.item.auto.link, undo: S.item.auto.undo });      // sure → put in place by itself (with Undo)
    where();
  } catch (e) { toast(e.message, true); $('#read').disabled = false; note(''); }
}

// ---------- where it goes ----------
async function where() {
  const x = S.item, f = x.facts || {}; if (!S.kinds) { try { S.kinds = (await api('capture/kinds')).kinds; } catch (e) { S.kinds = []; } }
  const props = (x.proposals || []).filter(q => ['attach', 'vault'].includes(q.action));
  const facts = [f.kind && `<span class="chip">${esc(f.kind)}</span>`, f.supplier && `Supplier <b>${esc(f.supplier)}</b>`, f.pos && `PO <b>${esc(f.pos.join(', '))}</b>`, f.amount && `Amount <b>${esc(f.amount)} ${esc(f.currency || '')}</b>`, f.date && `Date <b>${esc(f.date)}</b>`, f.refs && `Ref <b>${esc(f.refs.slice(0, 3).join(', '))}</b>`].filter(Boolean).join(' · ');
  main().innerHTML = `<div class="card"><h2>What it is</h2><div>${facts || '<span class="mute">Not sure yet – choose the place below.</span>'}</div>
      <details style="margin-top:6px"><summary class="mute">What it says – correct it, then Read again</summary><textarea id="says">${esc(x.preview || '')}</textarea><button class="btn" id="again" style="margin-top:6px">Read again</button></details></div>
    <div class="card"><h2>Where it goes</h2>
      ${props.map((q, i) => `<label class="prop ${i ? '' : 'on'}"><input type="radio" name="p" value="${i}" ${i ? '' : 'checked'}><span><b>${esc(q.title)}</b>${q.level ? ` <span class="chip">${{ SURE: 'Sure', LIKELY: 'Fairly sure', ASK: 'Not sure' }[q.level]} ${Math.min(100, +q.score || 0)} %</span>` : ''}<small>${esc(q.why || '')}</small></span></label>`).join('')}
      <label class="prop ${props.length ? '' : 'on'}"><input type="radio" name="p" value="other" ${props.length ? '' : 'checked'}><span><b>Another place…</b><small>choose the kind, find it – or add a new one</small></span></label>
      <div id="other" ${props.length ? 'hidden' : ''} style="margin-top:8px"><select id="kind"><option value="">Any kind</option>${S.kinds.map(k => `<option value="${esc(k.form)}">${esc(k.label)}</option>`).join('')}</select>
        <input id="q" placeholder="Find: PO, supplier, SKU, order, name…" style="margin-top:6px" autocomplete="off"><div class="found" id="found"></div><div id="add"></div></div>
      <div class="row"><button class="btn" id="keep" title="It waits under To place in the tool">Keep it</button><button class="btn primary" id="do">✓ Do it</button></div></div>`;
  let other = null, tm;
  $$('[name=p]').forEach(r => r.onchange = () => { $$('.prop').forEach(l => l.classList.toggle('on', l.contains(r) && r.checked)); $('#other').hidden = r.value !== 'other'; });
  const addBox = () => { const k = S.kinds.find(z => z.form === $('#kind').value), q = $('#q').value.trim(); $('#add').innerHTML = k && k.add ? `<button class="btn wide" id="new" style="margin-top:6px">＋ New ${esc(k.label.toLowerCase())}${q ? ': ' + esc(q) : ''}</button>` : ''; if ($('#new')) $('#new').onclick = () => add(k, q); };
  const search = () => { clearTimeout(tm); addBox(); tm = setTimeout(async () => { const q = $('#q').value.trim(); if (q.length < 2) { $('#found').innerHTML = ''; return; }
    try { const d = await api(`capture/find?q=${encodeURIComponent(q)}&kind=${encodeURIComponent($('#kind').value)}`);
      $('#found').innerHTML = d.items.length ? d.items.map((i, k) => `<a href="#" data-k="${k}">${esc(i.title)} <span class="mute">${esc(i.kind)}</span></a>`).join('') : '<span class="mute">Nothing found – add it as new</span>';
      $$('#found a').forEach(a => a.onclick = e => { e.preventDefault(); other = d.items[+a.dataset.k]; $$('#found a').forEach(z => z.classList.remove('on')); a.classList.add('on'); }); } catch (e) {} }, 250); };
  $('#q').oninput = search; $('#kind').onchange = search;
  $('#again').onclick = async () => { try { S.item = await api(`capture/${x.id}/text`, { method: 'POST', body: { text: $('#says').value } }); where(); } catch (e) { toast(e.message, true); } };
  $('#keep').onclick = async () => { try { done(await api(`capture/${x.id}/place`, { method: 'POST', body: { action: 'keep' } })); } catch (e) { toast(e.message, true); } };
  $('#do').onclick = async () => { const v = ($('[name=p]:checked') || {}).value; let body;
    if (v === 'other') { if (!other) return toast('Find and click the place first – or add a new one', true); body = { action: 'attach', entity: other.entity, entity_id: other.entity_id }; }
    else { const q = props[+v]; body = { action: q.action, entity: q.entity, entity_id: q.entity_id, kind: q.kind, category: q.category }; }
    try { done(await api(`capture/${x.id}/place`, { method: 'POST', body })); } catch (e) { toast(e.message, true); } };
}
async function add(k, name) {
  if (!name) return toast('Write its name in the box first', true);
  try { const r = await api(`capture/${S.item.id}/add`, { method: 'POST', body: { kind: k.form, name } });
    if (r.needs_form) { toast(r.message); if (r.open) chrome.tabs.create({ url: r.open }); return; }
    done(r); } catch (e) { toast(e.message, true); }
}
function done(r) {
  main().innerHTML = `<div class="card" style="border-left:4px solid var(--ok)"><h2>${esc(r.message)}</h2>${r.where ? `<p class="mute">${esc(r.where)}</p>` : ''}
    <div class="row">${r.link ? '<button class="btn" id="open">Open in MoreOrderz</button>' : ''}${r.undo ? '<button class="btn" id="undo">↶ Undo</button>' : ''}</div>
    <div class="row"><button class="btn primary wide" id="more">Bring in another</button></div></div>`;
  if ($('#open')) $('#open').onclick = () => chrome.tabs.create({ url: r.link });
  if ($('#undo')) $('#undo').onclick = async () => { try { const u = await api('undo/' + r.undo.id, { method: 'POST' }); toast(u.message); idle(); } catch (e) { toast(e.message, true); } };
  $('#more').onclick = idle;
}
start();
