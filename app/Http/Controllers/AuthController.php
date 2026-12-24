<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class AuthController extends Controller
{
    public function form()
    {
        return Auth::check() ? redirect('/') : view('login');
    }

    public function login(Request $r)
    {
        $data = $r->validate(['login' => 'required|string|max:100', 'password' => 'required|string|max:200']);
        $key = 'login:' . strtolower($data['login']) . '|' . $r->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return back()->withErrors(['login' => 'Too many tries. Wait ' . ceil(RateLimiter::availableIn($key) / 60) . ' minute(s) and try again.'])->onlyInput('login');
        }
        $ipKey = 'login-ip:' . $r->ip(); $allKey = 'login-all:' . strtolower($data['login']);      // audit 24-12: also one network trying many logins, and one login tried from many networks (a trusted device of that login is never held up)
        if (RateLimiter::tooManyAttempts($ipKey, 40) || (RateLimiter::tooManyAttempts($allKey, 25) && ! \App\Services\TrustedDevices::current($r))) return back()->withErrors(['login' => 'Too many tries. Wait 15 minutes, or use the sign-in link / fingerprint.'])->onlyInput('login');
        $u = User::where('login_id', $data['login'])->where('f_active', 1)->first();
        if (! $u && str_contains($data['login'], '@') && ($m = \App\Services\SelfSignup::userByEmail($data['login'])) && (int) $m->f_active === 1) $u = User::find($m->id);      // owner 19-12: sign in with the login name or the e-mail
        if (! $u || ! $u->password_hash || ! Hash::check($data['password'], $u->password_hash)) {
            if (! $u || ! $u->password_hash) Hash::check($data['password'], '$2y$12$' . str_repeat('a', 21) . 'e' . str_repeat('b', 31));      // the answer takes as long as for a real login
            RateLimiter::hit($key, 900); RateLimiter::hit($ipKey, 900); RateLimiter::hit($allKey, 900); \App\Services\Access::attempt($data['login'], $r->ip(), false); \App\Services\OwnerWatch::failed($data['login'], $u, 'wrong password');      // owner 16-12: the Owners know who is stuck
            Audit::log('t_users', $u?->id, 'LOGIN_FAIL', ['login' => $data['login']], null, $u?->fk_id_ent ?? 0);
            return back()->withErrors(['login' => 'Login or password is not right.'])->onlyInput('login');
        }
        return $this->afterFirstStep($r, $u, $data['login'], $r->boolean('remember'), false);
    }


    /** The password – or a one-time sign-in link (owner 20-12 13:08) – was right: every other check of the sign-in runs the same way. */
    private function afterFirstStep(Request $r, User $u, string $login, bool $remember, bool $viaLink)
    {
        $fail = fn (string $m) => $viaLink ? redirect('/login')->withErrors(['login' => $m]) : back()->withErrors(['login' => $m])->onlyInput('login');
        if (\App\Services\SelfSignup::needsConfirm($u)) {      // Rule 0: a self-made login proves its e-mail first; a new link at most every 10 minutes
            if (! $u->email_confirm_sent_at || strtotime((string) $u->email_confirm_sent_at) < time() - 600) \App\Services\SelfSignup::sendConfirm($u);
            return $fail('Confirm your e-mail first – open the link we sent to ' . $u->login_id . ' (look in spam too). A new link was sent if the last one was older than 10 minutes.');
        }
        if (! \App\Services\Access::ipAllowed((int) $u->fk_id_ent, (int) $u->id, $u->role_code, $r->ip())) {
            \App\Services\Access::attempt($login, $r->ip(), false); Audit::log('t_users', $u->id, 'LOGIN_FAIL', ['reason' => 'address not allowed', 'ip' => $r->ip()], null, $u->fk_id_ent ?? 0); \App\Services\LoginHelp::tell($u, 'his network is not allowed');
            return $fail('Signing in from this network is not allowed for your login. Ask the Owner.');
        }
        if ($why = \App\Services\PartnerOnboarding::blocked($u)) {      // R-FIN-3 onboarding gate
            \App\Services\Access::attempt($login, $r->ip(), false); Audit::log('t_users', $u->id, 'LOGIN_FAIL', ['reason' => 'partner onboarding'], $why, $u->fk_id_ent ?? 0); \App\Services\LoginHelp::tell($u, 'partner papers are not complete');
            return $fail($why);
        }
        RateLimiter::clear('login:' . strtolower($login) . '|' . $r->ip());
        if (config('app.practice')) return $this->finish($r, $u, true);      // owner 19-12: the practice copy opens with the person's own login and password only – no phone code (messages are not sent from the practice copy), no set-up, kept signed in
        if (($u->totp_secret || \App\Services\LoginCode::target($u)) && \App\Services\TrustedDevices::skipsStep($r, $u)) return $this->finish($r, $u, true);      // Phase 9.5: this device passed the second step before – not asked again
        if ($u->totp_secret) {      // 2-step sign-in: the password was right, now ask for the code of the phone app
            $r->session()->put('login_2fa', ['id' => $u->id, 'remember' => $remember, 'at' => time()]);
            return redirect('/login/code');
        }
        if ($to = \App\Services\LoginCode::target($u)) {      // A10: Owner / Finance / Partner without the app get a WhatsApp code
            $masked = \App\Services\LoginCode::send($u, $to);
            $r->session()->put('login_2fa', ['id' => $u->id, 'remember' => $remember, 'at' => time(), 'via' => 'WA', 'to' => $masked]);
            return redirect('/login/code');
        }
        if (\App\Services\TwoStep::required($u)) {      // Phase 9.6: no second step yet → set it up once, before anything opens
            $r->session()->put('login_setup', ['id' => $u->id, 'remember' => $remember, 'at' => time(), 'secret' => \App\Services\TwoStep::newSecret()]);
            return redirect('/login/setup');
        }
        return $this->finish($r, $u, $remember);
    }

    /* ---------- owner 20-12 13:08: sign-in without a password – a one-time link by e-mail / WhatsApp ---------- */
    public function linkAsk(Request $r)
    {
        $d = $r->validate(['login' => 'required|string|max:100']);
        $msg = \App\Services\SignInLink::request($d['login'], $r->ip(), $r->boolean('remember', true));
        return redirect('/login')->with('status', $msg);
    }

    public function linkOpen(Request $r, string $token)
    {
        $row = \App\Services\SignInLink::take($token, $r->ip());
        if (! $row) return redirect('/login')->withErrors(['login' => 'This sign-in link has expired or was used already. Ask for a new one.']);
        $u = User::where('id', $row->user_id)->where('f_active', 1)->first();
        if (! $u) return redirect('/login')->withErrors(['login' => 'This login cannot sign in. Ask the Owner.']);
        Audit::log('t_users', $u->id, 'LOGIN', ['by' => 'sign-in link', 'ip' => $r->ip()], null, $u->fk_id_ent ?? 0);
        return $this->afterFirstStep($r, $u, (string) $u->login_id, (bool) $row->remember, true);
    }

    /* ---------- Phase 9.6: the one-time two-step set-up after the password ---------- */
    public function setupForm(Request $r)
    {
        $p = $r->session()->get('login_setup'); if (! $p || time() - $p['at'] > 900) return redirect('/login');
        $u = User::where('id', $p['id'])->where('f_active', 1)->firstOrFail();
        return view('login', ['step' => 'setup', 'qr' => \App\Services\TwoStep::setup($p['secret'], (string) $u->login_id), 'later' => \App\Services\TwoStep::mayLater($u) ? \App\Services\TwoStep::LATER_MAX - (int) $u->two_step_later : 0]);
    }

    public function setup(Request $r)
    {
        $p = $r->session()->get('login_setup');
        if (! $p || time() - $p['at'] > 900) { $r->session()->forget('login_setup'); return redirect('/login')->withErrors(['login' => 'That took too long. Sign in again.']); }
        $u = User::where('id', $p['id'])->where('f_active', 1)->firstOrFail();
        if ($r->input('later')) {
            if (! \App\Services\TwoStep::mayLater($u)) return back()->withErrors(['code' => 'Two-step has to be set up now.']);
            \App\Services\TwoStep::later($u); $r->session()->forget('login_setup');
            return $this->finish($r, $u, (bool) $p['remember']);
        }
        $key = 'login3:' . $u->id . '|' . $r->ip();
        if (RateLimiter::tooManyAttempts($key, 8)) return back()->withErrors(['code' => 'Too many wrong codes. Wait a few minutes and sign in again.']);
        try { $codes = \App\Services\TwoStep::enable($u, $p['secret'], (string) $r->input('code')); }
        catch (\InvalidArgumentException $e) { RateLimiter::hit($key, 600); return back()->withErrors(['code' => $e->getMessage()]); }
        RateLimiter::clear($key); $r->session()->forget('login_setup');
        $res = $this->finish($r, $u->fresh(), (bool) $p['remember']);
        $r->session()->put('recovery_once', $codes);      // shown once on the next page
        return redirect('/login/recovery')->withCookies($res->headers->getCookies());
    }

    /** Phase 9.7: the fingerprint / face instead of the 6-digit code at sign-in. */
    public function passkeyOptions(Request $r)
    {
        $p = $r->session()->get('login_2fa'); if (! $p || time() - $p['at'] > 300) return response()->json(['message' => 'Sign in again.'], 422);
        $u = User::where('id', $p['id'])->where('f_active', 1)->firstOrFail();
        try { return \App\Services\Passkeys::getOptions($r, $u, 'login'); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function passkey(Request $r)
    {
        $p = $r->session()->get('login_2fa'); if (! $p || time() - $p['at'] > 300) return response()->json(['message' => 'Sign in again.'], 422);
        $u = User::where('id', $p['id'])->where('f_active', 1)->firstOrFail();
        try { \App\Services\Passkeys::verify($r, $u, (array) $r->input('credential', []), 'login'); }
        catch (\InvalidArgumentException $e) { Audit::log('t_users', $u->id, 'LOGIN_FAIL', ['step' => 'fingerprint'], null, $u->fk_id_ent ?? 0); return response()->json(['message' => $e->getMessage()], 422); }
        $r->session()->forget('login_2fa');
        $res = $this->finish($r, $u, (bool) $p['remember']);
        return response()->json(['ok' => true, 'go' => $res->getTargetUrl()])->withCookies($res->headers->getCookies());
    }

    /* ---------- owner 19-12 22:03: fingerprint / face alone, no password ---------- */
    public function passkeyFirstOptions(Request $r)
    {
        if (\App\Services\Choices::get('PASSKEY_SIGNIN', 1) === 'OFF') return response()->json(['message' => 'Sign in with your password – fingerprint sign-in is switched off.'], 422);
        return \App\Services\Passkeys::firstOptions($r);
    }

    public function passkeyFirst(Request $r)
    {
        if (\App\Services\Choices::get('PASSKEY_SIGNIN', 1) === 'OFF') return response()->json(['message' => 'Fingerprint sign-in is switched off.'], 422);
        try { $row = \App\Services\Passkeys::whoAnswered($r, (array) $r->input('credential', [])); }
        catch (\InvalidArgumentException $e) { \App\Services\Access::attempt('(fingerprint)', $r->ip(), false); return response()->json(['message' => $e->getMessage()], 422); }
        $u = User::find($row->id);
        if (! \App\Services\Access::ipAllowed((int) $u->fk_id_ent, (int) $u->id, $u->role_code, $r->ip())) return response()->json(['message' => 'Signing in from this network is not allowed for your login. Ask the Owner.'], 422);
        if ($why = \App\Services\PartnerOnboarding::blocked($u)) return response()->json(['message' => $why], 422);
        if (\App\Services\SelfSignup::needsConfirm($u)) return response()->json(['message' => 'Confirm your e-mail first – open the link we sent you.'], 422);
        Audit::log('t_users', $u->id, 'UPDATE', ['sign_in' => 'fingerprint / face alone'], null, $u->fk_id_ent ?? 0);
        $res = $this->finish($r, $u, true);      // the Owner's one-time approval still applies; the device + fingerprint is both steps
        if ($res instanceof \Illuminate\Http\JsonResponse) return $res;
        return response()->json(['ok' => true, 'go' => $res->getTargetUrl()])->withCookies($res->headers->getCookies());
    }

    public function recovery(Request $r)
    {
        $codes = $r->session()->pull('recovery_once'); if (! $codes || ! Auth::check()) return redirect('/');
        return view('login', ['step' => 'recovery', 'codes' => $codes]);
    }

    /* ---------- owner 19-12 19:38: a person makes his own login; the Owner approves it once and gives the role ---------- */
    public function signup(Request $r)
    {
        if ($r->filled('website')) return redirect('/login');      // a robot fills the hidden box
        try { $u = \App\Services\SelfSignup::create((string) $r->input('name'), (string) $r->input('email'), (string) $r->input('password'), (string) $r->input('password_again'), $r->ip()); }
        catch (\InvalidArgumentException $e) { return redirect('/login?tab=create')->withErrors(['signup' => $e->getMessage()])->withInput($r->only('name', 'email')); }
        return view('login', ['step' => 'sent', 'message' => 'Your login is made. We sent a link to ' . $u->login_id . ' – open it to confirm your e-mail, then sign in here. After that the Owner approves your account and gives your role. (No e-mail? Look in spam, or sign in – a new link is sent.)']);
    }

    public function signupConfirm(string $token)
    {
        $login = \App\Services\SelfSignup::confirm($token);
        if (! $login) return view('login', ['step' => 'sent', 'message' => 'This link is wrong or older than 2 days. Sign in with your e-mail and password – a new link is sent.']);
        return redirect('/login?fresh=1&login=' . rawurlencode($login))->with('status', 'Your e-mail is confirmed. Sign in now – then the Owner approves your account.');
    }

    /* ---------- R-G_CORE-65 forgot password ---------- */
    public function forgotForm() { return view('login', ['step' => 'forgot']); }
    public function forgot(Request $r)
    {
        $login = trim((string) $r->input('login')); $email = trim((string) $r->input('email'));
        if ($email === '' && str_contains($login, '@') && ($m = \App\Services\SelfSignup::userByEmail($login))) { $email = $login; $login = (string) $m->login_id; }      // owner 19-12: one box – the login or the e-mail
        elseif ($email === '' && $login !== '' && ($m = DB::table('t_users')->where('login_id', $login)->first())) $email = (string) (filter_var($m->login_id, FILTER_VALIDATE_EMAIL) ? $m->login_id : ($m->fk_id_account ? DB::table('t_account_emails')->where('fk_id_account', $m->fk_id_account)->where('f_active', 1)->orderBy('id')->value('email') : ''));
        $msg = \App\Services\PasswordReset::request($login, $email, $r->ip());
        return view('login', ['step' => 'sent', 'message' => $msg]);
    }
    /** owner 06-12 21:28: the link always opens for ITS OWN login – it says whose it is, and warns when somebody else is signed in on this browser. */
    public function resetForm(string $token)
    {
        $row = \App\Services\PasswordReset::valid($token);
        if (! $row) return view('login', ['step' => 'sent', 'message' => 'This link has expired or was used already. Ask for a new one.']);
        $for = User::find($row->user_id); $me = Auth::user();
        return view('login', ['step' => 'reset', 'token' => $token, 'for_name' => $for?->display_name ?: $for?->login_id, 'for_login' => $for?->login_id, 'first' => ! $for?->password_hash,
            'other' => $me && (int) $me->id !== (int) $row->user_id ? ($me->display_name ?: $me->login_id) : null]);
    }
    public function reset(Request $r, string $token)
    {
        $row = \App\Services\PasswordReset::valid($token); $login = $row ? (string) DB::table('t_users')->where('id', $row->user_id)->value('login_id') : '';
        try { $m = \App\Services\PasswordReset::reset($token, (string) $r->input('password'), (string) $r->input('password_again')); }
        catch (\InvalidArgumentException $e) { return back()->withErrors(['password' => $e->getMessage()]); }
        if (($me = Auth::user()) && $row && (int) $me->id !== (int) $row->user_id) { \App\Services\Access::end($r); \App\Services\TrustedDevices::signedOut($r); Auth::logout(); $r->session()->invalidate(); $r->session()->regenerateToken(); }      // somebody else was signed in on this browser – he is signed out, the new login signs in itself
        return redirect('/login?fresh=1' . ($login !== '' ? '&login=' . rawurlencode($login) : ''))->with('status', $m);
    }

    public function codeForm(Request $r)
    {
        return $r->session()->has('login_2fa') ? view('login', ['step' => 'code', 'via' => $r->session()->get('login_2fa')['via'] ?? 'APP', 'to' => $r->session()->get('login_2fa')['to'] ?? null]) : redirect('/login');
    }

    public function code(Request $r)
    {
        $p = $r->session()->get('login_2fa');
        if (! $p || time() - $p['at'] > 300) { $r->session()->forget('login_2fa'); return redirect('/login')->withErrors(['login' => 'That took too long. Sign in again.']); }
        $u = User::where('id', $p['id'])->where('f_active', 1)->firstOrFail();
        $key = 'login2:' . $u->id . '|' . $r->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) return back()->withErrors(['code' => 'Too many wrong codes. Wait a few minutes and sign in again.']);
        $code = preg_replace('/\s+/', '', (string) $r->input('code'));
        $good = ($p['via'] ?? 'APP') === 'WA' ? \App\Services\LoginCode::check($u, $code) : ($u->totp_secret && (new \PragmaRX\Google2FA\Google2FA())->verifyKey(decrypt($u->totp_secret), $code, 1));
        if (! $good && \App\Services\TwoStep::isRecoveryShape((string) $r->input('code'))) $good = \App\Services\TwoStep::useRecovery($u, (string) $r->input('code'));      // Phase 9.6 a recovery code, once
        if (! $good) {
            RateLimiter::hit($key, 600);
            Audit::log('t_users', $u->id, 'LOGIN_FAIL', ['step' => 'code'], null, $u->fk_id_ent ?? 0);
            \App\Services\Access::attempt((string) $u->login_id, $r->ip(), false); \App\Services\OwnerWatch::failed((string) $u->login_id, $u, 'wrong two-step code');
            return back()->withErrors(['code' => 'That code is not right. Try the next one.']);
        }
        RateLimiter::clear($key);
        $r->session()->forget('login_2fa');
        return $this->finish($r, $u, (bool) $p['remember']);
    }

    private function finish(Request $r, User $u, bool $remember)
    {
        $newDevice = \App\Services\LoginApproval::newDevice($u, $r);      // owner 20-12: an approved login on a strange device asks again
        if (\App\Services\LoginApproval::needed($u) || $newDevice) {      // owner 06-12: the Owner approves every login once – wait here, the page goes on by itself
            if ($newDevice && ! \Illuminate\Support\Facades\DB::table('sys_login_requests')->where('user_id', $u->id)->where('status', 'PENDING')->exists()) \App\Services\LoginApproval::tellPerson($u, $r);      // told once per request, not on every try
            $req = \App\Services\LoginApproval::request($r, $u);
            $r->session()->put('login_wait', ['id' => $u->id, 'req' => (int) $req->id, 'remember' => $remember, 'at' => time()]);
            return $r->expectsJson() ? response()->json(['go' => '/login/wait']) : redirect('/login/wait');
        }
        return $this->enter($r, $u, $remember);
    }

    /** owner 06-12: the waiting page and its question every few seconds. */
    public function waitForm(Request $r)
    {
        $w = $r->session()->get('login_wait'); if (! $w) return redirect('/login');
        $u = User::find($w['id']); $st = \App\Services\LoginApproval::state((int) $w['req'], (int) $w['id']);
        return view('login', ['step' => 'wait', 'name' => $u?->display_name ?: $u?->login_id, 'status' => $st['status'], 'hours' => $st['hours'] ?? 0]);
    }

    public function waitState(Request $r)
    {
        $w = $r->session()->get('login_wait'); if (! $w) return response()->json(['status' => 'GONE', 'go' => '/login']);
        $st = \App\Services\LoginApproval::state((int) $w['req'], (int) $w['id']);
        if ($st['status'] === 'APPROVED') {
            $u = User::where('id', $w['id'])->where('f_active', 1)->first(); $r->session()->forget('login_wait');
            if (! $u || \App\Services\LoginApproval::needed($u)) return response()->json(['status' => 'GONE', 'go' => '/login']);
            $this->enter($r, $u, (bool) $w['remember']);
            return response()->json(['status' => 'APPROVED', 'go' => '/'])->withCookie((bool) $w['remember'] ? \App\Services\TrustedDevices::trust($r, $u) : cookie('mo_none', '', -1));
        }
        return response()->json($st);
    }

    /** Refused or ran out: ask once more (only shortly after the right password on this same page). */
    public function waitAgain(Request $r)
    {
        $w = $r->session()->get('login_wait'); if (! $w || time() - (int) $w['at'] > 6 * 3600) { $r->session()->forget('login_wait'); return redirect('/login')->withErrors(['login' => 'Sign in again to ask for approval.']); }
        $u = User::where('id', $w['id'])->where('f_active', 1)->first(); if (! $u) return redirect('/login');
        $req = \App\Services\LoginApproval::request($r, $u); $w['req'] = (int) $req->id; $w['at'] = time(); $r->session()->put('login_wait', $w);
        return redirect('/login/wait');
    }

    /** owner 20-12 04:29: the real tool sends the signed-in person to the practice copy with a one-time key – no second password there */
    public function practiceGo(Request $r)
    {
        try { $t = \App\Services\PracticeBridge::make($r->user()); } catch (\RuntimeException $e) { return redirect('/')->with('status', $e->getMessage()); }
        return redirect()->away(rtrim((string) \App\Services\Settings::get('PRACTICE_URL', null, 'https://practice.moreorderz.com'), '/') . '/practice-enter?t=' . rawurlencode($t));
    }
    public function practiceEnter(Request $r)
    {
        try { $u = \App\Services\PracticeBridge::check((string) $r->query('t', '')); } catch (\RuntimeException $e) { return view('login', ['step' => 'sent', 'message' => $e->getMessage()]); }
        if (($me = Auth::user()) && (int) $me->id !== (int) $u->id) { Auth::logout(); $r->session()->invalidate(); $r->session()->regenerateToken(); }
        Audit::log('t_users', $u->id, 'LOGIN', ['via' => [null, 'one-time key from the real tool']], null, $u->fk_id_ent ?? 0);
        return $this->enter($r, $u, true);
    }

    private function enter(Request $r, User $u, bool $remember)
    {
        Auth::login($u);      // Phase 9.5: staying signed in is the trusted device (30 days, renewed by use) – not Laravel's year-long remember cookie
        $r->session()->regenerate();
        $r->session()->put('ent', $u->fk_id_ent);
        \App\Services\Access::attempt((string) $u->login_id, $r->ip(), true); \App\Services\Access::start($r, $u);
        try { \App\Services\OwnerWatch::signedIn($u, \App\Services\TrustedDevices::label($r), false); } catch (\Throwable $e) { report($e); }      // owner 16-12: 🔑 the first sign-in of the day
        DB::table('t_users')->where('id', $u->id)->update(['last_login_at' => now()]);
        Audit::log('t_users', $u->id, 'LOGIN', [], null, $u->fk_id_ent ?? 0);
        $go = redirect()->intended('/');
        return $remember ? $go->withCookie(\App\Services\TrustedDevices::trust($r, $u)) : $go;
    }

    public function logout(Request $r)
    {
        if ($u = Auth::user()) { Audit::log('t_users', $u->id, 'LOGOUT', [], null, $u->fk_id_ent ?? 0); \App\Services\Access::end($r); \App\Services\TrustedDevices::signedOut($r); }
        Auth::logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();
        return redirect('/login');
    }
}
