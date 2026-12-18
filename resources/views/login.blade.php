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
</style>
</head>
<body>
@if (\App\Services\Sandbox::site())
<div style="position:fixed;left:0;right:0;top:0;z-index:9999;background:#b45309;color:#fff;font:600 14px/1.3 system-ui,sans-serif;padding:7px 14px;text-align:center">PRACTICE COPY – this is the copy for trying. Nothing here counts and nothing leaves it. The real tool is at app.moreorderz.com.</div>
@endif
@if (($step ?? '') === 'code')
<form class="login" method="post" action="/login/code">
  @csrf
  <h1>{{ config('app.name') }}</h1>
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
  <p>If your phone is lost, each of these lets you in once instead of the 6-digit code. Write them down or keep them in a safe place – they are shown only now (My account makes new ones).</p>
  <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;font-family:monospace;font-size:15px;background:var(--surface-2);border-radius:8px;padding:12px">@foreach ($codes as $c)<span id="rc{{ $loop->index }}">{{ $c }}</span>@endforeach</div>
  <a class="btn primary" href="/" id="rcDone">I have saved them – continue</a>
</div>
@elseif (($step ?? '') === 'forgot')
<form class="login" method="post" action="/forgot">
  @csrf
  <h1>{{ config('app.name') }}</h1>
  <p>Forgot your password? Type your login and the e-mail address on file – we send a link to choose a new one.</p>
  <label for="login">Login</label>
  <input id="login" name="login" type="text" autocomplete="username" autofocus required>
  <label for="email">E-mail</label>
  <input id="email" name="email" type="email" autocomplete="email" required>
  <button class="btn primary" type="submit">Send the link</button>
  <p style="margin-top:14px"><a href="/login">Back to sign in</a></p>
</form>
@elseif (($step ?? '') === 'wait')
<div class="login" id="waitBox">
  <h1>{{ config('app.name') }}</h1>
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
  <h1>{{ config('app.name') }}</h1>
  <p>{{ $message ?? '' }}</p>
  <p style="margin-top:14px"><a href="/login">Back to sign in</a></p>
</div>
@elseif (($step ?? '') === 'reset')
<form class="login" method="post" action="/reset/{{ $token }}">
  @csrf
  <h1>{{ config('app.name') }}</h1>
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
@else
<form class="login" method="post" action="/login">
  @csrf
  <h1>{{ config('app.name') }}</h1>
  <p>Sign in to continue.</p>
  @if (session('status'))<div class="errbox" style="background:var(--done-bg, #e7f6ee);color:var(--done, #1d6b46);border-color:var(--done-line, #b7e0c8)">{{ session('status') }}</div>@endif
  @if ($errors->any())<div class="errbox">{{ $errors->first() }}</div>@endif
  <label for="login">Login</label>
  <input id="login" name="login" type="text" value="{{ old('login', request('login')) }}" autocomplete="username" autofocus required>
  <label for="password">Password</label>
  <input id="password" name="password" type="password" autocomplete="current-password" required>
  <label style="font-weight:400;display:flex;gap:8px;align-items:center"><input type="checkbox" name="remember" value="1" checked> Keep me signed in on this device (30 days – untick on a computer that is not yours)</label>
  <button class="btn primary" type="submit">Sign in</button>
  <p style="margin-top:14px"><a href="/forgot">Forgot your password?</a></p>
</form>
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
