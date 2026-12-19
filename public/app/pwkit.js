/* MoreOrderz – password helper (owner 19-12 19:38): show / hide, strength while typing, tips, a suggested password, caps-lock warning,
   "both the same" for the second box. Works on the sign-in page and inside the app: PwKit.attach(input, { confirm, hints, meter, suggest }). */
(function () {
  const WEAK = ['password', 'passw0rd', 'qwerty', 'abc123', '123456', 'iloveyou', 'admin', 'welcome', 'letmein', 'moreorderz', 'pakistan', 'lahore', 'karachi', 'ebay', 'amazon', 'football', 'cricket'];
  const WORDS = ['blue', 'green', 'tea', 'mango', 'river', 'cloud', 'lion', 'tiger', 'rose', 'stone', 'paper', 'lamp', 'apple', 'silver', 'gold', 'happy', 'quiet', 'brave', 'sunny', 'falcon', 'garden', 'window', 'pepper', 'orange', 'rocket', 'camel', 'pearl', 'cotton', 'ocean', 'bridge', 'candle', 'forest'];
  const pick = n => { const a = new Uint32Array(1); crypto.getRandomValues(a); return a[0] % n; };
  function suggest() { const w = () => { const x = WORDS[pick(WORDS.length)]; return x[0].toUpperCase() + x.slice(1); }; return `${w()}-${w()}-${w()}-${10 + pick(90)}${'!#?*'[pick(4)]}`; }
  /** 0..4 and the words to show – the same rules the server checks (at least 10, not a common word or one's own name, two kinds or long). */
  function score(pw, hints) {
    const low = (pw || '').toLowerCase(); if (!pw) return [0, '', ''];
    if (pw.length < 10) return [pw.length < 6 ? 0 : 1, 'Too short', 'At least 10 characters – a short sentence is easiest, e.g. "Blue tea at 7 pm!"'];
    if (/^(.)\1+$/.test(pw) || /^(0123456789|1234567890|abcdefghij|qwertyuiop)/.test(low)) return [0, 'Too easy', 'Not one letter or a row of the keyboard.'];
    let rest = low, hit = null;
    for (const w of WEAK.concat((hints || []).map(h => String(h || '').toLowerCase().trim()).filter(h => h.length >= 4))) if (rest.includes(w)) { rest = rest.split(w).join(''); hit = hit || w; }
    if (hit && rest.replace(/[\d\W_]+/g, '').length + Math.min(2, rest.replace(/[^\d\W_]+/g, '').length) < 6) return [1, 'Too easy', `Too close to "${hit}" (your name or a common word) – add words of your own.`];
    const kinds = [/[a-z]/, /[A-Z]/, /\d/, /[^A-Za-z0-9]/].filter(r => r.test(pw)).length;
    if (kinds < 2 && pw.length < 16) return [1, 'Weak', 'Mix letters with numbers or signs – or make it 16 characters or more.'];
    const s = pw.length >= 16 && kinds >= 3 ? 4 : pw.length >= 13 || kinds >= 3 ? 3 : 2;
    return [s, ['', '', 'Fair', 'Strong', 'Very strong'][s], s < 3 ? 'Good enough – one more word makes it stronger.' : ''];
  }
  const COL = ['#c0392b', '#d35400', '#b7950b', '#1e8449', '#145a32'];
  function eye(input) {
    const wrap = document.createElement('div'); wrap.style.cssText = 'position:relative'; input.parentNode.insertBefore(wrap, input); wrap.appendChild(input);
    input.style.paddingRight = '40px';
    const b = document.createElement('button'); b.type = 'button'; b.setAttribute('aria-label', 'Show password'); b.title = 'Show / hide the password';
    b.style.cssText = 'position:absolute;right:4px;top:50%;transform:translateY(-50%);border:0;background:transparent;cursor:pointer;font-size:16px;padding:4px 6px;color:inherit;opacity:.75';
    b.textContent = '👁'; b.onclick = () => { const show = input.type === 'password'; input.type = show ? 'text' : 'password'; b.textContent = show ? '🙈' : '👁'; b.setAttribute('aria-label', show ? 'Hide password' : 'Show password'); input.focus(); };
    wrap.appendChild(b); return wrap;
  }
  function line(after, css) { const d = document.createElement('div'); d.style.cssText = 'font-size:12px;margin-top:4px;' + (css || ''); after.parentNode.insertBefore(d, after.nextSibling); return d; }
  function attach(input, o) {
    o = o || {}; if (!input || input.dataset.pwkit) return; input.dataset.pwkit = 1;
    const wrap = eye(input);
    const caps = line(wrap, 'color:#b9770e;display:none'); caps.textContent = '⇪ Caps Lock is on';
    input.addEventListener('keyup', e => { if (e.getModifierState) caps.style.display = e.getModifierState('CapsLock') ? '' : 'none'; });
    if (o.meter) {
      const bar = line(caps, 'display:flex;align-items:center;gap:8px'); bar.innerHTML = '<div style="flex:1;height:5px;border-radius:3px;background:rgba(128,128,128,.25);overflow:hidden"><div data-b style="height:100%;width:0;transition:width .2s"></div></div><b data-l style="font-size:12px;min-width:74px;text-align:right"></b>';
      const tip = line(bar, 'opacity:.8'); tip.textContent = 'Tip: a short sentence you remember, e.g. "Blue tea at 7 pm!"';
      const paint = () => { const [s, l, t] = score(input.value, typeof o.hints === 'function' ? o.hints() : o.hints); const b = bar.querySelector('[data-b]'), lb = bar.querySelector('[data-l]');
        b.style.width = input.value ? (20 + s * 20) + '%' : '0'; b.style.background = COL[s]; lb.textContent = l; lb.style.color = COL[s]; tip.textContent = input.value ? (t || '✓ Good password') : 'Tip: a short sentence you remember, e.g. "Blue tea at 7 pm!"'; };
      input.addEventListener('input', paint);
      if (o.suggest) {
        const sg = line(tip, ''); sg.innerHTML = '<button type="button" style="border:0;background:none;padding:0;color:inherit;text-decoration:underline;cursor:pointer;font-size:12px">✨ Suggest a strong password</button> <span data-s style="font-family:monospace"></span>';
        sg.querySelector('button').onclick = () => { const p = suggest(); input.value = p; input.type = 'text'; wrap.querySelector('button').textContent = '🙈'; if (o.confirm) { o.confirm.value = p; o.confirm.type = 'text'; o.confirm.dispatchEvent(new Event('input')); } paint();
          sg.querySelector('[data-s]').textContent = 'Write it down or keep it in your phone – it is shown now.'; try { navigator.clipboard && navigator.clipboard.writeText(p).catch(() => {}); } catch (e) {} };
      }
    }
    if (o.confirm) {
      attach(o.confirm, {}); const ok = line(o.confirm.parentNode, '');
      const check = () => { if (!o.confirm.value) { ok.textContent = ''; return; } const same = o.confirm.value === input.value; ok.textContent = same ? '✓ Both passwords are the same' : '✗ Not the same yet'; ok.style.color = same ? '#1e8449' : '#c0392b'; };
      o.confirm.addEventListener('input', check); input.addEventListener('input', check);
    }
  }
  window.PwKit = { attach, score, suggest };
})();
