<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="icon" type="image/svg+xml" href="/app/favicon.svg?v={{ @filemtime(public_path('app/favicon.svg')) }}"><script src="/app/favicon.js?v={{ @filemtime(public_path('app/favicon.js')) }}" defer></script><link rel="manifest" href="/manifest.webmanifest"><meta name="theme-color" content="#125e52"><link rel="apple-touch-icon" href="/app/icons/icon-192.png"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="mobile-web-app-capable" content="yes">
<title>Sign in · {{ config('app.name') }}</title>
<link rel="stylesheet" href="/app/design.css">
<style>
body{display:grid;place-items:center;min-height:100vh;padding:20px}
.login{width:min(380px,100%);background:var(--surface);border:1px solid var(--line);border-radius:var(--radius);padding:26px}
.login h1{font-size:20px;margin:0 0 4px}.login p{color:var(--muted);margin:0 0 18px;font-size:13px}
.login label{display:block;font-size:12.5px;font-weight:600;margin:12px 0 5px}
.login input[type=text],.login input[type=password]{width:100%;height:38px;border:1px solid var(--line);border-radius:7px;padding:0 10px;background:var(--surface-2);color:var(--text);font:inherit}
.login .btn{width:100%;height:38px;margin-top:18px;justify-content:center}
.login .errbox{background:var(--err-bg);color:var(--err);border:1px solid var(--err-line);border-radius:7px;padding:8px 10px;font-size:13px;margin-bottom:6px}
body{background:linear-gradient(160deg,var(--accent-soft) 0%,var(--bg,#f4f6f8) 55%)}
.login{box-shadow:0 10px 30px rgba(10,82,80,.10);border-radius:14px}
.lg-head{text-align:center;margin:-4px 0 14px}.lg-head svg{width:92px;height:92px;display:block;margin:0 auto 8px;filter:drop-shadow(0 3px 6px rgba(8,63,61,.25))}
.lg-head h1{font-size:21px;margin:0}.lg-head .lg-sub{color:var(--muted);font-size:12.5px;margin-top:2px}
.lg-tabs{display:grid;grid-template-columns:repeat(auto-fit,minmax(80px,1fr));gap:6px;margin:0 0 6px}.lg-tabs button{height:40px;border:1px solid var(--line);border-radius:9px;background:var(--surface);color:var(--text);font:inherit;font-size:13.5px;cursor:pointer}
.lg-tabs button.on{background:var(--accent);border-color:var(--accent);color:#fff;font-weight:600}
.lg-pane[hidden]{display:none}.login .help{font-size:12px;color:var(--muted);margin-top:4px}
.login input[type=email]{width:100%;height:38px;border:1px solid var(--line);border-radius:7px;padding:0 10px;background:var(--surface-2);color:var(--text);font:inherit}
.okbox{background:var(--done-bg,#e7f6ee);color:var(--done,#1d6b46);border:1px solid var(--done-line,#b7e0c8);border-radius:7px;padding:8px 10px;font-size:13px;margin-bottom:6px}
</style>
<script src="/app/pwkit.js?v={{ @filemtime(public_path('app/pwkit.js')) }}"></script>
</head>
<body>
@if (\App\Services\Sandbox::site())
<div style="position:fixed;left:0;right:0;top:0;z-index:9999;background:#b45309;color:#fff;font:600 14px/1.3 system-ui,sans-serif;padding:7px 14px;text-align:center">PRACTICE COPY – this is the copy for trying. Nothing here counts and nothing leaves it (no e-mail, WhatsApp or code reaches you from here). The real tool is at app.moreorderz.com – sign in there, then My account › <b>Open the practice copy</b> brings you in here without a password.</div>
@endif
@php $badge = '<div class="lg-head"><svg viewBox="0 0 200 200" role="img" aria-label="' . e(config('app.name')) . '"><defs><linearGradient id="bg1" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#11807B"/><stop offset="1" stop-color="#083F3D"/></linearGradient><path id="arcT" d="M 30 100 A 70 70 0 0 1 170 100"/><path id="arcB" d="M 36 104 A 64 64 0 0 0 164 104"/></defs>'
  . '<circle cx="100" cy="100" r="98" fill="url(#bg1)"/><circle cx="100" cy="100" r="95" fill="none" stroke="#C2A06A" stroke-width="3"/><circle cx="100" cy="100" r="56" fill="none" stroke="#E9D9B8" stroke-width="1.6" opacity=".8"/>'
  . '<text font-family="Inter,system-ui,sans-serif" font-size="17" font-weight="800" letter-spacing="3" fill="#fff"><textPath href="#arcT" startOffset="50%" text-anchor="middle">' . e(mb_strtoupper(config('app.name'))) . '</textPath></text>'
  . '<text font-family="Inter,system-ui,sans-serif" font-size="11" font-weight="700" letter-spacing="2.5" fill="#E9D9B8"><textPath href="#arcB" startOffset="50%" text-anchor="middle">SELL · SOURCE · GROW</textPath></text>'
  . '<circle cx="34" cy="100" r="2.6" fill="#E9D9B8"/><circle cx="166" cy="100" r="2.6" fill="#E9D9B8"/>'
  . '<g transform="translate(66 64) scale(.7)" fill="#fff"><path d="M12 42 L31 36 L37 84 L22 87 Z"/><path d="M37 29 L57 23 L60 81 L44 83 Z"/><path d="M63 15 L85 9 L83 78 L67 80 Z"/></g></svg>'
  . '<h1>' . e(config('app.name')) . '</h1></div>'; @endphp
@if (($step ?? '') === 'code')
<form class="login" method="post" action="/login/code">
  @csrf
  {!! $badge !!}
  @if (($via ?? 'APP') === 'WA')<p>We sent a 6-digit code to your WhatsApp {{ $to }}. It works for 5 minutes.</p>@else<p>Enter the 6-digit code from the authenticator app on your phone – or one of your recovery codes.</p>@endif
  @if ($errors->any())<div class="errbox">{{ $errors->first() }}</div>@endif
  <label for="code">Code</label>
  <input id="code" name="code" type="text" autocomplete="one-time-code" maxlength="12" autofocus required>
  <button class="btn primary" type="submit">Continue</button>
  <button class="btn" type="button" id="pkGo" style="margin-top:8px;display:none">Use fingerprint / face</button>
  <div id="pkMsg" style="font-size:12.5px;color:var(--err);margin-top:6px"></div>
  <p style="margin-top:14px"><a href="/login">Start again</a></p>
</form>
<script>
(() => {      // Phase 9.7: the fingerprint / face instead of the code (shown when this login has one and the browser can)
  const B = s => Uint8Array.from(atob(s.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((s.length + 3) % 4)), c => c.charCodeAt(0));
  const S = b => btoa(String.fromCharCode(...new Uint8Array(b))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  const tok = document.querySelector('input[name=_token]').value, btn = document.getElementById('pkGo'), msg = document.getElementById('pkMsg');
  const post = (u, b) => fetch(u, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': tok }, body: JSON.stringify(b || {}) }).then(async r => { const j = await r.json().catch(() => ({})); if (!r.ok) throw new Error(j.message || 'Not accepted.'); return j; });
  if (!(window.PublicKeyCredential && navigator.credentials)) return;
  let opts = null;
  post('/login/passkey/options').then(o => { opts = o; btn.style.display = ''; }).catch(() => {});
  btn.onclick = async () => { msg.textContent = '';
    try { const o = opts || await post('/login/passkey/options'); opts = null;
      const c = await navigator.credentials.get({ publicKey: { ...o, challenge: B(o.challenge), allowCredentials: o.allowCredentials.map(x => ({ ...x, id: B(x.id) })) } });
      const r = await post('/login/passkey', { credential: { id: S(c.rawId), clientDataJSON: S(c.response.clientDataJSON), authenticatorData: S(c.response.authenticatorData), signature: S(c.response.signature) } });
      location.href = r.go || '/';
    } catch (e) { msg.textContent = e.message || 'The fingerprint was not given – type the code instead.'; } };
})();
</script>
@elseif (($step ?? '') === 'setup')
<form class="login" method="post" action="/login/setup" style="width:min(440px,100%)">
  @csrf
  <h1>Set up two-step sign-in</h1>
  <div class="small" style="display:flex;gap:6px;flex-wrap:wrap;margin:0 0 8px"><span class="chip done" style="">1 Sign in</span><span class="chip" style="font-weight:700">2 Phone code</span><span class="chip" style="">3 Recovery codes</span><span class="chip" style="">4 Fingerprint / face</span></div>
  <p>Once, takes a minute. Every login has it – a password alone is not enough for the company's bank and partner details. On this device you will not be asked again for {{ \App\Services\TrustedDevices::DAYS }} days.</p>
  @if ($errors->any())<div class="errbox">{{ $errors->first() }}</div>@endif
  <ol style="font-size:13px;padding-left:18px;margin:0 0 8px"><li>Open an authenticator app on your phone (Google Authenticator, Microsoft Authenticator…).</li><li>Scan this picture (or type the key below).</li><li>Type the 6-digit code it shows.</li></ol>
  <div style="background:#fff;padding:8px;border-radius:8px;width:216px;margin:6px auto">{!! $qr['qr_svg'] !!}</div>
  <p style="text-align:center;font-family:monospace;font-size:12px;word-break:break-all;margin:0 0 6px">{{ trim(chunk_split($qr['secret'], 4, ' ')) }}</p>
  <p style="text-align:center;margin:0 0 6px"><a href="{{ $qr['uri'] }}">On this phone? Open it in the authenticator app</a></p>
  <label for="code">6-digit code</label>
  <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="7" autofocus>
  <button class="btn primary" type="submit">Switch it on</button>
  @if (($later ?? 0) > 0)<button class="btn" type="submit" name="later" value="1" formnovalidate style="margin-top:8px">Later – go in now ({{ $later }} more {{ $later === 1 ? 'time' : 'times' }})</button>@endif
  <p style="margin-top:14px"><a href="/login">Start again</a></p>
</form>
@elseif (($step ?? '') === 'recovery')
<div class="login" style="width:min(440px,100%)">
  <h1>Your recovery codes</h1>
  <div class="small" style="display:flex;gap:6px;flex-wrap:wrap;margin:0 0 8px"><span class="chip done" style="">1 Sign in</span><span class="chip done" style="">2 Phone code</span><span class="chip" style="font-weight:700">3 Recovery codes</span><span class="chip" style="">4 Fingerprint / face</span></div>
  <p>If your phone is lost, each of these lets you in once instead of the 6-digit code. Write them down or keep them in a safe place – they are shown only now (My account makes new ones).</p>
  <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;font-family:monospace;font-size:15px;background:var(--surface-2);border-radius:8px;padding:12px">@foreach ($codes as $c)<span id="rc{{ $loop->index }}">{{ $c }}</span>@endforeach</div>
  <a class="btn primary" href="/#/me" id="rcDone">I have saved them – next: fingerprint / face</a>
  <p class="small muted" style="margin-top:8px">Last step (owner 20-12): on My account press "Add fingerprint / face on this device" – then you sign in with your finger or face, no password. <a href="/">Skip for now</a></p>
</div>
@elseif (($step ?? '') === 'forgot')
<form class="login" method="post" action="/forgot">
  @csrf
  {!! $badge !!}
  <p>Forgot your password? Type your e-mail (or your login) – a link to choose a new one comes to your e-mail and WhatsApp. It works once.</p>
  <label for="login">E-mail or login</label>
  <input id="login" name="login" type="text" autocomplete="username" autofocus required>
  <button class="btn primary" type="submit">Send the link</button>
  <p style="margin-top:14px"><a href="/login">Back to sign in</a></p>
</form>
@elseif (($step ?? '') === 'wait')
<div class="login" id="waitBox">
  {!! $badge !!}
  @if (in_array($status ?? '', ['REFUSED', 'EXPIRED', 'GONE'], true))
  <p>{{ ($status ?? '') === 'REFUSED' ? 'Your sign-in was not approved.' : 'Your request ran out before it was approved.' }}</p>
  <form method="post" action="/login/wait/again">@csrf<button class="btn primary" type="submit">Ask again</button></form>
  @else
  <p>Hello {{ $name }} – your sign-in is waiting for the Owner's approval. You only need it once.</p>
  <div style="display:flex;align-items:center;gap:10px;padding:10px 12px;border:1px solid var(--line);border-radius:8px;background:var(--surface-2);font-size:13px"><span class="spin" style="width:14px;height:14px;border:2px solid var(--line);border-top-color:var(--accent, #125e52);border-radius:50%;display:inline-block;animation:sp 1s linear infinite"></span><span id="waitTxt">Waiting for approval… this page goes on by itself.</span></div>
  <p style="margin-top:12px;font-size:12.5px">The request stays open for {{ $hours }} more hour(s). You can close this page – sign in again later.</p>
  @endif
  <p style="margin-top:14px"><a href="/login">Back to sign in</a></p>
</div>
<style>@keyframes sp{to{transform:rotate(360deg)}}</style>
<script>
(() => { if (!document.getElementById('waitTxt')) return; const t = document.getElementById('waitTxt');
  const ask = () => fetch('/login/wait/state', { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(r => r.json()).then(j => {
    if (j.status === 'APPROVED') { t.textContent = 'Approved – opening…'; let to = '/'; try { to = sessionStorage.getItem('mo_after_login') ? '/' + sessionStorage.getItem('mo_after_login') : '/'; sessionStorage.removeItem('mo_after_login'); } catch (e) {} location.replace(to); return; }
    if (j.status !== 'PENDING') { location.reload(); return; } setTimeout(ask, 5000); }).catch(() => setTimeout(ask, 10000));
  setTimeout(ask, 3000); })();
</script>
@elseif (($step ?? '') === 'sent')
<div class="login">
  {!! $badge !!}
  <p>{{ $message ?? '' }}</p>
  <p style="margin-top:14px"><a href="/login">Back to sign in</a></p>
</div>
@elseif (($step ?? '') === 'reset')
<form class="login" method="post" action="/reset/{{ $token }}">
  @csrf
  {!! $badge !!}
  <p>@if (!empty($first))Welcome, <b>{{ $for_name }}</b> – choose your password (at least 10 characters).@else Choose a new password for <b>{{ $for_name }}</b> (at least 10 characters). Every other sign-in of this login ends.@endif</p>
  <div style="font-size:12.5px;padding:8px 10px;border:1px solid var(--line);border-radius:7px;background:var(--surface-2);margin-bottom:6px">This link is only for the login <b>{{ $for_login }}</b>.</div>
  @if (!empty($other))<div class="errbox">You are signed in on this browser as <b>{{ $other }}</b>. This link is NOT for you – saving here signs you out of this browser and sets the password of <b>{{ $for_login }}</b>.</div>@endif
  @if ($errors->any())<div class="errbox">{{ $errors->first() }}</div>@endif
  <label for="password">New password</label>
  <input id="password" name="password" type="password" autocomplete="new-password" minlength="10" autofocus required>
  <label for="password_again">New password again</label>
  <input id="password_again" name="password_again" type="password" autocomplete="new-password" minlength="10" required>
  <button class="btn primary" type="submit">Save the new password</button>
</form>
<script>PwKit.attach(document.getElementById('password'), { meter: true, suggest: true, confirm: document.getElementById('password_again'), hints: [@json($for_login ?? '')] });</script>
@else
@php $tab = $errors->has('signup') || request('tab') === 'create' ? 'create' : (request('tab') === 'forgot' ? 'forgot' : (request('tab') === 'link' ? 'link' : 'in')); $su = \App\Services\SelfSignup::on(); @endphp
<div class="login" style="width:min(420px,100%)">
  {!! $badge !!}
  <div class="lg-tabs" role="tablist"><button type="button" data-tab="in" class="{{ $tab === 'in' ? 'on' : '' }}">Sign in</button>@if ($su)<button type="button" data-tab="create" class="{{ $tab === 'create' ? 'on' : '' }}">Create account</button>@endif<button type="button" data-tab="link" class="{{ $tab === 'link' ? 'on' : '' }}">No password</button><button type="button" data-tab="forgot" class="{{ $tab === 'forgot' ? 'on' : '' }}">Forgot?</button></div>
  <form class="lg-pane" data-pane="in" method="post" action="/login" {{ $tab === 'in' ? '' : 'hidden' }}>
    @csrf
    @if (session('status'))<div class="okbox">{{ session('status') }}</div>@endif
    @if ($errors->any() && ! $errors->has('signup'))<div class="errbox">{{ $errors->first() }}</div>@endif
    <label for="login">E-mail or login</label>
    <input id="login" name="login" type="text" value="{{ old('login', request('login')) }}" autocomplete="username" {{ $tab === 'in' ? 'autofocus' : '' }} required>
    <label for="password">Password</label>
    <input id="password" name="password" type="password" autocomplete="current-password" required>
    <label style="font-weight:400;display:flex;gap:8px;align-items:center"><input type="checkbox" name="remember" value="1" checked> Keep me signed in on this device for 30 days</label>
    <div class="help">Untick on a computer that is not yours.</div>
    <button class="btn primary" type="submit">Sign in</button>
    @if (\App\Services\Choices::get('PASSKEY_SIGNIN', 1) !== 'OFF')
    <button class="btn" type="button" id="pkFirst" style="margin-top:8px;display:none">🔐 Sign in with fingerprint / face</button>
    <div id="pkFirstMsg" class="help" style="display:none">No password needed – once you have added your fingerprint / face in My account on this phone or computer.</div>
    @endif
  </form>
  @if ($su)
  <form class="lg-pane" data-pane="create" method="post" action="/signup" {{ $tab === 'create' ? '' : 'hidden' }} autocomplete="on">
    @csrf
    @if ($errors->has('signup'))<div class="errbox">{{ $errors->first('signup') }}</div>@endif
    <label for="su_name">Your full name</label>
    <input id="su_name" name="name" type="text" value="{{ old('name') }}" autocomplete="name" maxlength="80" required>
    <div class="help">Shown in the history next to every change you make.</div>
    <label for="su_email">Your e-mail</label>
    <input id="su_email" name="email" type="email" value="{{ old('email') }}" autocomplete="email" maxlength="100" required>
    <div class="help">Use your own e-mail. You sign in with it, and a forgotten password comes to it.</div>
    <label for="su_pw">Choose a password</label>
    <input id="su_pw" name="password" type="password" autocomplete="new-password" minlength="10" maxlength="200" required>
    <label for="su_pw2">The same password again</label>
    <input id="su_pw2" name="password_again" type="password" autocomplete="new-password" minlength="10" maxlength="200" required>
    <input type="text" name="website" value="" tabindex="-1" autocomplete="off" style="position:absolute;left:-5000px" aria-hidden="true">
    <label style="font-weight:400;display:flex;gap:8px;align-items:center;margin-top:12px"><input type="checkbox" name="remember" value="1" checked> Keep me signed in on this device for 30 days</label>
    <button class="btn primary" type="submit">Create account</button>
    <div class="help" style="margin-top:10px">Next: the second step on your phone once (you get recovery codes – keep them), then the Owner approves your account and gives your role. Until then it opens nothing.</div>
  </form>
  @endif
  <form class="lg-pane" data-pane="link" method="post" action="/login/link" {{ $tab === 'link' ? '' : 'hidden' }}>
    @csrf
    <p style="margin-top:6px">No password needed. Type your e-mail (or your login): a sign-in link comes to your e-mail and WhatsApp. Open it on this phone or computer – it works once, for 15 minutes.</p>
    <label for="ln_login">E-mail or login</label>
    <input id="ln_login" name="login" type="text" autocomplete="username" required>
    <label style="font-weight:400;display:flex;gap:8px;align-items:center"><input type="checkbox" name="remember" value="1" checked> Keep me signed in on this device for 30 days</label>
    <button class="btn primary" type="submit">Send me a sign-in link</button>
  </form>
  <form class="lg-pane" data-pane="forgot" method="post" action="/forgot" {{ $tab === 'forgot' ? '' : 'hidden' }}>
    @csrf
    <p style="margin-top:6px">Type your e-mail (or your login). A link to choose a new password comes to your e-mail and WhatsApp – it works once. Lost your phone for the second step? Use one of your recovery codes on the code page.</p>
    <label for="fg_login">E-mail or login</label>
    <input id="fg_login" name="login" type="text" autocomplete="username" required>
    <button class="btn primary" type="submit">Send the link</button>
  </form>
</div>
<script>
(() => { const tabs = document.querySelectorAll('.lg-tabs [data-tab]'), panes = document.querySelectorAll('.lg-pane');
  tabs.forEach(b => b.onclick = () => { tabs.forEach(x => x.classList.toggle('on', x === b)); panes.forEach(p => p.hidden = p.dataset.pane !== b.dataset.tab); const f = document.querySelector(`.lg-pane[data-pane="${b.dataset.tab}"] input:not([type=hidden])`); if (f) f.focus(); });
  PwKit.attach(document.getElementById('password'), {});
  const pk = document.getElementById('pkFirst');      // owner 19-12 22:03: the fingerprint / face alone
  if (pk && window.PublicKeyCredential && navigator.credentials) {
    pk.style.display = ''; document.getElementById('pkFirstMsg').style.display = '';
    const B = s => Uint8Array.from(atob(s.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((s.length + 3) % 4)), c => c.charCodeAt(0));
    const S = b => btoa(String.fromCharCode(...new Uint8Array(b))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    const tok = document.querySelector('input[name=_token]').value, msg = document.getElementById('pkFirstMsg');
    const post = (u, b) => fetch(u, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': tok }, body: JSON.stringify(b || {}) }).then(async r => { const j = await r.json().catch(() => ({})); if (!r.ok) throw new Error(j.message || 'Not possible now'); return j; });
    pk.onclick = async () => { msg.style.color = ''; msg.textContent = 'Touch the fingerprint / look at the camera…';
      try { const o = await post('/login/passkey-first/options');
        const c = await navigator.credentials.get({ publicKey: { ...o, challenge: B(o.challenge), allowCredentials: [] } });
        const r = await post('/login/passkey-first', { credential: { id: S(c.rawId), clientDataJSON: S(c.response.clientDataJSON), authenticatorData: S(c.response.authenticatorData), signature: S(c.response.signature), userHandle: c.response.userHandle ? S(c.response.userHandle) : null } });
        let to = r.go || '/'; try { const h = sessionStorage.getItem('mo_after_login'); if (h && to === '/') { to = '/' + h; sessionStorage.removeItem('mo_after_login'); } } catch (e) {} location.href = to;
      } catch (e) { msg.style.color = 'var(--err)'; msg.textContent = (e && e.name === 'NotAllowedError') ? 'Not done – try again, or sign in with your password.' : (e.message || 'Not possible – sign in with your password.'); } };
  }
  const n = document.getElementById('su_name'), e = document.getElementById('su_email');
  if (n) PwKit.attach(document.getElementById('su_pw'), { meter: true, suggest: true, confirm: document.getElementById('su_pw2'), hints: () => n.value.split(' ').concat([(e.value || '').split('@')[0]]) });
})();
</script>
@endif
<script>if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js').catch(() => {});</script>
<script>/* THE BIG PLAN 2.0: the page asked for keeps waiting through the sign-in; a phone linked once (My devices) opens without the password */
(function () { try { if (location.hash && location.hash.length > 2) sessionStorage.setItem('mo_after_login', location.hash); } catch (e) {}
  var t = ''; try { t = localStorage.getItem('mo_device') || ''; if (sessionStorage.getItem('mo_signed_out') || /[?&]fresh=1/.test(location.search)) t = ''; } catch (e) {}      /* owner 06-12: after an invitation link this browser's linked phone never signs somebody else in */
  if (!t || document.querySelector('.errbox')) return;
  fetch('/device/session', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }, body: JSON.stringify({ token: t }) })
    .then(function (r) { if (r.ok) location.replace('/'); else if (r.status === 401) { try { localStorage.removeItem('mo_device'); } catch (e) {} } }).catch(function () {});
})();</script>
</body>
</html>
