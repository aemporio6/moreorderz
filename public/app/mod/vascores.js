/* MoreOrderz – VA scores, file reminders and "Lock all clean" (owner 19-12, taken over from Audit Desk; built on the Month-close checks). */
(window.MO.mods = window.MO.mods || {}).vascores = function (core) {
  const { $, $$, esc, api, busy, toast, miniForm } = core;
  let months = 3, chaseMonth = '';
  const tone = s => s >= 85 ? 'done' : s >= 60 ? 'warn' : 'err';
  async function pageVaScores() {
    busy(true); let d, c; try { [d, c] = await Promise.all([api('va-scores?months=' + months), api('va-scores/chase' + (chaseMonth ? '?month=' + chaseMonth : ''))]); }
    catch (e) { busy(false); $('#main').innerHTML = `<div class="card"><div class="empty"><div>${esc(e.message)}</div></div></div>`; return; } busy(false);
    const B = (window.MO && window.MO.S && window.MO.S.boot) || {}, owner = !!(B.user && B.user.role === 'OWNER');
    const mOpts = [...Array(12)].map((_, i) => { const t = new Date(); t.setDate(1); t.setMonth(t.getMonth() - 1 - i); const v = t.toISOString().slice(0, 7); return [v, t.toLocaleDateString('en-GB', { month: 'long', year: 'numeric' })]; });
    $('#main').innerHTML = `<div class="page-head"><div><div class="small muted"><a href="#/close">Month close</a> ›</div><h1>VA scores and reminders</h1><div class="sub">How each VA's shops stand at Month close, the files still missing, and one press to lock every clean month.</div></div>
        <div class="actions"><label class="small muted">Months <select class="q" id="vsM" style="min-width:0">${[1, 3, 6, 12].map(n => `<option ${n === months ? 'selected' : ''}>${n}</option>`).join('')}</select></label>${owner ? '<button class="btn primary" id="vsLock">Lock all clean months…</button>' : ''}</div></div>
      <div class="card"><div class="card-h"><h3>VA scores</h3><span class="small muted">lowest first – the one to help first</span></div><div class="tbl-wrap"><table class="t"><thead><tr><th>VA</th><th class="num">Score</th><th>Checks green</th><th>Orders file on time</th><th>Work on first</th><th>Late files</th></tr></thead><tbody>
        ${d.rows.map(r => `<tr><td><b>${esc(r.va)}</b><div class="small muted">${r.shops.map(esc).join(' · ')}</div></td><td class="num"><span class="chip ${tone(r.score)}">${r.score}</span></td><td>${esc(r.checks_green)}</td><td>${esc(r.on_time)}</td><td class="small">${r.work_on.map(esc).join('<br>') || '–'}</td><td class="small">${r.late.map(esc).join('<br>') || '–'}</td></tr>`).join('') || '<tr><td colspan="6"><div class="empty"><div>No shop had activity in these months.</div></div></td></tr>'}</tbody></table></div>
        <div class="card-b small muted">${esc(d.note)}</div></div>
      <div class="card" style="margin-top:14px"><div class="card-h"><h3>Files still missing – ready messages</h3><select class="q" id="vsCm" style="min-width:0">${mOpts.map(([v, l]) => `<option value="${v}" ${v === c.month ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select></div>
        <div class="card-b">${c.rows.map((r, i) => `<div style="border:1px solid var(--line);border-radius:8px;padding:10px;margin-bottom:10px"><b>${esc(r.va)}</b>${r.phone ? '' : ' <span class="small muted">(no WhatsApp number on this person)</span>'}
          <pre style="white-space:pre-wrap;margin:6px 0;font:inherit" id="vsT${i}">${esc(r.text)}</pre><button class="btn sm" data-cp="${i}">Copy</button> ${r.whatsapp ? `<a class="btn sm" href="${esc(r.whatsapp)}" target="_blank" rel="noopener">Open in WhatsApp</a>` : ''} <span class="small muted">You send it – the tool never sends by itself.</span></div>`).join('') || `<div class="empty"><div>No file is missing for ${esc(c.month_name)}.</div></div>`}</div></div>`;
    $('#vsM').onchange = () => { months = +$('#vsM').value; pageVaScores(); };
    $('#vsCm').onchange = () => { chaseMonth = $('#vsCm').value; pageVaScores(); };
    $$('#main [data-cp]').forEach(b => b.onclick = async () => { const t = c.rows[+b.dataset.cp].text; try { await navigator.clipboard.writeText(t); toast('Copied'); } catch (e) { const r = document.createRange(); r.selectNodeContents($('#vsT' + b.dataset.cp)); const s = getSelection(); s.removeAllRanges(); s.addRange(r); toast('Selected – press Ctrl+C', 'warn'); } });
    if ($('#vsLock')) $('#vsLock').onclick = async () => {
      busy(true); let p; try { p = await api('close/lock-all-clean', { method: 'POST', body: { apply: 0 } }); } catch (e) { busy(false); return toast(e.message, 'err'); } busy(false);
      if (!p.clean.length) return toast(p.message, 'warn');
      miniForm('Lock all clean months', `${p.message} Oldest first: ${p.clean.slice(0, 12).map(x => x.name + ' ' + x.month).join(', ')}${p.clean.length > 12 ? ' …' : ''}. A locked month never changes again.`,
        [{ name: 'note', label: "Owner's one-line note (on every statement)", required: true }],
        async v => { const r = await api('close/lock-all-clean', { method: 'POST', body: { apply: 1, note: v.note } }); pageVaScores(); return r; }, 'Lock them');
    };
  }
  return { pageVaScores };
};
