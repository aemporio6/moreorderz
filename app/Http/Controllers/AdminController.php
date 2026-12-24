<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Audit;
use App\Services\Context;
use App\Services\Perm as P;
use App\Services\EventBus;
use App\Services\HomeCards;
use App\Services\Ledger;
use App\Services\Settings;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use PragmaRX\Google2FA\Google2FA;

/** Home cards, users and rights, own security (password, 2-step code), settings, audit log, system health, ledger view. */
class AdminController extends Controller
{
    private function owner(Request $r): void
    {
        \App\Services\Perm::need($r->user(), 'admin.owner');
    }

    /** THE BIG PLAN 1.5: the Control room – the last run (GET never runs the checks) / run now. */
    public function control(Request $r) { if (! in_array($r->user()->role_code, ['OWNER', 'MANAGER', 'FINANCE', 'ACCOUNTANT', 'PARTNER'], true)) abort(403, 'The Control room is for the Owner, managers and finance.'); return \App\Services\ControlRoom::page((int) Context::ent()); }
    public function controlRun(Request $r) { if (! in_array($r->user()->role_code, ['OWNER', 'MANAGER', 'FINANCE', 'ACCOUNTANT', 'PARTNER'], true)) abort(403, 'The Control room is for the Owner, managers and finance.'); return \App\Services\ControlRoom::run((int) Context::ent(), (int) $r->user()->id); }

    /** THE BIG PLAN 5.2: forecasts – demand per product and cash for 13 weeks (reads only). */
    public function forecasts(Request $r) { abort_unless(in_array($r->user()->role_code, array_merge(\App\Services\Forecasts::BUY_ROLES, \App\Services\Forecasts::MONEY_ROLES), true) || \App\Services\Perm::has($r->user(), 'money.forecast'), 403, 'Forecasts are for the Owner, managers, buying and finance.');
        return \App\Services\Forecasts::page($r->user(), (int) Context::ent(), (bool) $r->query('fresh')); }

    /** THE BIG PLAN 5.1: ask in words (reads only). */
    public function ask(Request $r) { $d = $r->validate(['q' => 'nullable|string|max:300']); return \App\Services\Ask::answer($r->user(), (int) Context::ent(), (string) ($d['q'] ?? '')); }
    public function askRecent(Request $r) { return \App\Services\Ask::recent($r->user(), (int) Context::ent()); }
    /** 8.1b: the Owner / a Manager teaches it a question it did not understand. */
    public function askTeach(Request $r) { abort_unless(in_array($r->user()->role_code, ['OWNER', 'MANAGER'], true), 403, 'Teaching is for the Owner and managers.'); $d = $r->validate(['question' => 'required|string|max:300', 'intent' => 'required|string|max:20']);
        try { return \App\Services\Ask::teach($r->user(), (int) Context::ent(), $d['question'], $d['intent']); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    public function askForget(Request $r, int $id) { abort_unless(in_array($r->user()->role_code, ['OWNER', 'MANAGER'], true), 403); try { return \App\Services\Ask::forget((int) Context::ent(), $id); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }

    /** THE BIG PLAN 4.1: the step-by-step path of each job (per person, resumable). */
    public function paths(Request $r) { return ['paths' => \App\Services\Paths::all($r->user(), (int) Context::ent())]; }
    public function path(Request $r, string $job) { try { return \App\Services\Paths::show($r->user(), (int) Context::ent(), $job); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 404); } }
    public function pathMove(Request $r, string $job, string $go) { if (! in_array($job, \App\Services\Paths::mine($r->user()), true)) return response()->json(['message' => 'This job is not in your menu.'], 404); try { return \App\Services\Paths::move($r->user(), (int) Context::ent(), $job, $go, $r->input('reason')); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }

    /** THE BIG PLAN 3.3: alarms. */
    public function alarms(Request $r) { $this->steps($r); return \App\Services\Alarms::page((int) Context::ent(), $r->query('code') ? (string) $r->query('code') : null); }
    public function alarmsScan(Request $r) { $this->steps($r); $f = \App\Services\Alarms::scan((int) Context::ent()); return ['found' => $f] + \App\Services\Alarms::page((int) Context::ent()); }
    public function alarmDismiss(Request $r, int $id) { $this->steps($r); try { return \App\Services\Alarms::dismiss($r->user(), (int) Context::ent(), $id); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }

    /** THE BIG PLAN 3.1: automatic steps – what was done by itself, suggested, asked; accept / not this. */
    private function steps(Request $r): void { abort_unless(in_array($r->user()->role_code, ['OWNER', 'MANAGER', 'FINANCE', 'ACCOUNTANT'], true), 403, 'This screen (automatic steps, alarms) is for the Owner, managers and finance.'); }
    public function autoSteps(Request $r) { $this->steps($r); return \App\Services\Confidence::page((int) Context::ent(), $r->only(['area', 'result'])); }
    public function autoStep(Request $r, int $id, string $what)
    {
        $this->steps($r);
        try { return $what === 'accept' ? \App\Services\Confidence::accept($r->user(), (int) Context::ent(), $id) : \App\Services\Confidence::reject($r->user(), (int) Context::ent(), $id); }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    /** THE BIG PLAN 1.6: my last actions and the Undo press (only the person who did it, within Undo::MINUTES). */
    public function undoList(Request $r) { return \App\Services\Undo::mine($r->user()); }
    public function undo(Request $r, int $id) { try { return \App\Services\Undo::run($r->user(), $id); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }

    /** THE BIG PLAN 1.1: Today – one door, the work of this person only. */
    public function today(Request $r) { return \App\Services\Today::for($r->user(), (int) Context::ent()); }

    public function home(Request $r)
    {
        $u = $r->user(); $t0 = microtime(true);
        $recent = DB::table('sys_search_index as s')->join('sys_audit_log as a', fn ($j) => $j->on('a.table_name', '=', 's.entity')->on('a.record_id', '=', 's.entity_id'))
            ->where('a.user_id', $u->id)->whereIn('a.action', ['INSERT', 'UPDATE'])->groupBy('s.url', 's.title', 's.subtitle')->orderByRaw('MAX(a.id) DESC')->limit(8)
            ->get(['s.url', 's.title', 's.subtitle']);
        $tr = (int) round((microtime(true) - $t0) * 1000);
        $as = strtoupper((string) $r->query('role', '')); $seeAs = null;      // owner 26-11 21:59: the Owner opens each role's Home from the menu
        if ($as !== '' && $as !== $u->role_code && in_array($as, \App\Models\User::ROLES, true) && \App\Services\Perm::has($u, 'admin.permissions')) { $seeAs = clone $u; $seeAs->role_code = $as; $seeAs->custom_role = null; }
        $cards = HomeCards::for($seeAs ?? $u, (int) Context::ent());
        return ['cards' => $cards, 'recent' => $recent, 'as_role' => $seeAs ? $as : null, 'blocked' => \App\Services\AccessCards::blocked($seeAs ?? $u)] + ($r->query('timing') && $u->role_code === 'OWNER' ? ['timing' => ['recent' => $tr, 'cards' => HomeCards::$ms]] : []);      // owner 26-11 'slow': which card takes the time
    }

    /** R-G_CORE-103 the charts of a dashboard (reads only). */
    public function charts(Request $r, string $which)
    {
        $u = $r->user(); $ent = (int) Context::ent(); $f = $r->only(['months', 'shop', 'person', 'supplier', 'q', 'stage', 'investor', 'from', 'to']);
        $one = fn (string $card, string $label, callable $fn) => ($x = \App\Services\DashCards::run($ent, $card, $label, $fn))['ok'] ? $x['data'] : ['key' => $card, 'title' => $label, 'error' => $x['error']];
        return match ($which) {
            'home' => \App\Services\Charts::home($ent, $u, $f),
            'buying' => (\App\Services\Perm::need($u, 'buying.SEE') ?? []) + ['charts' => [$one('chart_cycles', 'Cycles chart', fn () => \App\Services\Charts::cycles($ent, $u, array_filter($f)))]],
            'money' => (\App\Services\Perm::need($u, 'money.SEE') ?? []) + ['charts' => array_values(array_filter([$one('chart_payouts', 'Payouts chart', fn () => \App\Services\Charts::payouts($ent, $u, (int) ($f['months'] ?? 12) ?: 12, (int) ($f['shop'] ?? 0) ?: null)), $one('chart_cash', 'Cash chart', fn () => \App\Services\Charts::cash($ent, $u))]))],
            'tasks' => ['charts' => [$one('chart_tasks', 'Tasks chart', fn () => \App\Services\Charts::tasks($ent, $u, $f))]],
        };
    }

    // ---- users ----
    public function users(Request $r)
    {
        \App\Services\Perm::need($r->user(), 'admin.users');
        $users = DB::table('t_users as u')->leftJoin('t_enterprise as e', 'e.id', '=', 'u.fk_id_ent')->leftJoin('t_account as a', 'a.id', '=', 'u.fk_id_account')->orderBy('u.id')
            ->get(['u.id', 'u.login_id', 'u.display_name', DB::raw('COALESCE(u.custom_role, u.role_code) as role_code'), 'u.fk_id_ent', 'e.ent_name as company', 'u.f_active', 'u.last_login_at', DB::raw('u.totp_secret IS NOT NULL as two_step'), DB::raw('u.password_hash IS NOT NULL as has_password'),
                'u.fk_id_account', DB::raw("NULLIF(TRIM(CONCAT_WS(' – ', NULLIF(a.account_code, ''), NULLIF(TRIM(CONCAT_WS(' ', a.first_name, a.sur_name)), ''))), '') as person")]);
        /* R-C-45 scope column: the marketplaces of the shops where the person is owner or seller (any shop status) or has an assignment that is open today */
        $acc = $users->pluck('fk_id_account')->filter()->unique()->all() ?: [0]; $scope = [];
        $add = function ($rows) use (&$scope) { foreach ($rows as $x) if ($x->mp !== null && $x->mp !== '') $scope[(int) $x->acc][$x->mp] = true; };
        foreach (['fk_id_owner', 'fk_id_seller'] as $c) $add(DB::table('t_branches as b')->join('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->whereIn("b.$c", $acc)->orderBy('b.id')->get(["b.$c as acc", 'm.marketplace_short as mp']));
        $add(DB::table('t_account_branches as ab')->join('t_branches as b', 'b.id', '=', 'ab.fk_id_branch')->join('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->whereIn('ab.fk_id_account', $acc)->where('ab.f_active', 1)
            ->where(fn ($w) => $w->whereNull('ab.d_to')->orWhere('ab.d_to', '>=', date('Y-m-d')))->orderBy('ab.id')->get(['ab.fk_id_account as acc', 'm.marketplace_short as mp']));
        foreach ($users as $u) $u->scope = implode(', ', array_keys($scope[(int) $u->fk_id_account] ?? []));
        return ['users' => $users,
            'roles' => array_keys(array_filter(\App\Services\Perm::roles(), fn ($x) => $x['active'])), 'companies' => DB::table('t_enterprise')->where('f_active', 1)->get(['id', 'ent_name as name'])];
    }

    /** R-C-45 action "Reset password": a one-time link goes to the person's own e-mail (and WhatsApp) on record – the administrator never sees a password or the link. */
    /** R-C-44 the Access section of a person. */
    public function personAccess(Request $r, int $id)
    {
        \App\Services\Perm::need($r->user(), 'admin.users');
        try { return $r->isMethod('post') ? \App\Services\PersonAccess::save($id, $r->all(), $r->user(), $r->ip()) + \App\Services\PersonAccess::get($id, $r->user()) : \App\Services\PersonAccess::get($id, $r->user()); }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage(), 'errors' => ['_form' => [$e->getMessage()]]], 422); }
    }

    public function userReset(Request $r, int $id)
    {
        \App\Services\Perm::need($r->user(), 'admin.users');
        try { return \App\Services\PasswordReset::byAdmin($id, $r->user(), $r->ip()); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    /** Owner 20-12: send a person his one-time sign-in link (no password needed). */
    public function userSignInLink(Request $r, int $id)
    {
        \App\Services\Perm::need($r->user(), 'admin.users');
        try { return \App\Services\SignInLink::byAdmin($id, $r->user(), $r->ip()); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    /** R-G_CORE-69: change the role of ticked users – preview first (apply = 0), then apply (one bulk job with Undo). */
    public function usersBulkRole(Request $r)
    {
        $d = $r->validate(['ids' => 'required|array|max:500', 'ids.*' => 'integer', 'role' => 'required|string|max:40', 'apply' => 'boolean']);
        try { return ! empty($d['apply']) ? \App\Services\UserBulk::apply($r->user(), $d['ids'], $d['role']) : \App\Services\UserBulk::preview($r->user(), $d['ids'], $d['role']); }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function saveUser(Request $r, ?int $id = null)
    {
        $this->owner($r);
        $d = $r->validate([
            'login_id' => ['required', 'string', 'max:100', Rule::unique('t_users', 'login_id')->ignore($id)],
            'display_name' => 'required|string|max:120', 'role_code' => ['required', Rule::in(array_keys(\App\Services\Perm::roles()))],
            'fk_id_ent' => 'required|integer|exists:t_enterprise,id', 'f_active' => 'boolean',
            'password' => ['nullable', 'string', 'min:10', 'max:200'],      // R-C-44: no password field on the screens – kept for set-up scripts only
        ], ['password.min' => 'The password needs at least 10 characters.', 'login_id.unique' => 'This login is already used.']);
        $u = $id ? User::findOrFail($id) : new User();
        if ($id && $u->id === $r->user()->id && (($d['role_code'] ?? 'OWNER') !== 'OWNER' || ! ($d['f_active'] ?? true))) {
            return response()->json(['message' => 'You cannot remove your own Owner role or switch yourself off.', 'errors' => ['role_code' => ['You cannot remove your own Owner role or switch yourself off.']]], 422);
        }
        $before = $u->only(['login_id', 'display_name', 'role_code', 'custom_role', 'fk_id_ent', 'f_active']);
        $made = \App\Services\Perm::roles()[$d['role_code']];   // a made role keeps the built-in role it copies in role_code
        $u->fill(['login_id' => $d['login_id'], 'display_name' => $d['display_name'], 'role_code' => $made['like'], 'custom_role' => $made['system'] ? null : $made['code'], 'fk_id_ent' => $d['fk_id_ent'], 'f_active' => (int) ($d['f_active'] ?? 1)]);
        if (! empty($d['password'])) $u->password_hash = Hash::make($d['password']);
        $u->save();
        $changes = [];
        foreach ($before as $k => $v) if ((string) $v !== (string) $u->$k) $changes[$k] = [$v, $u->$k];
        if (! empty($d['password'])) $changes['password'] = ['***', '***'];
        Audit::log('t_users', $u->id, $id ? 'UPDATE' : 'INSERT', $changes);
        if ($id && (isset($changes['role_code']) || isset($changes['custom_role']))) \App\Services\AccessCards::roleChanged((int) $u->id);      // Phase 9.6c one rule everywhere: a new role → the ticks come from it again
        $msg = $id ? 'User updated' : 'User created';
        $inv = [];
        if (! $id && empty($d['password']) && $u->f_active) { try { $inv = \App\Services\PasswordReset::byAdmin((int) $u->id, $r->user(), $r->ip()); $msg .= '. ' . $inv['message']; } catch (\InvalidArgumentException $e) { $msg .= '. No password yet: ' . $e->getMessage() . ' Then press "Reset password".'; } }
        return ['id' => $u->id, 'message' => $msg] + array_intersect_key($inv, array_flip(['invite_link', 'minutes', 'to']));      // owner 05-12 14:53
    }

    // ---- my security ----
    public function password(Request $r)
    {
        $d = $r->validate(['current' => 'required|string', 'new' => 'required|string|min:10|max:200|different:current'], ['new.min' => 'The new password needs at least 10 characters.']);
        $u = $r->user();
        if (! Hash::check($d['current'], (string) $u->password_hash)) return response()->json(['message' => 'The current password is not right.', 'errors' => ['current' => ['The current password is not right.']]], 422);
        if ($r->filled('again') && (string) $r->input('again') !== $d['new']) return response()->json(['message' => 'The two new passwords are not the same.'], 422);      // owner 19-12: typed twice
        if ($why = \App\Services\SelfSignup::weak($d['new'], array_merge(explode(' ', (string) $u->display_name), [strtok((string) $u->login_id, '@')]))) return response()->json(['message' => $why], 422);
        $u->password_hash = Hash::make($d['new']); $u->save();
        Audit::log('t_users', $u->id, 'UPDATE', ['password' => ['***', '***']]);
        return ['message' => 'Password changed'];
    }

    public function twoStepSetup(Request $r)
    {
        $u = $r->user(); $base = ['on' => (bool) $u->totp_secret, 'required' => \App\Services\TwoStep::required($u), 'codes_left' => \App\Services\TwoStep::codesLeft($u), 'has_password' => ! empty($u->password_hash)];
        if ($u->totp_secret) { $r->session()->forget(['totp_pending', 'totp_new_phone']); return $base; }      // already on: a new square only through "A new phone" (with the password)
        return $this->twoStepSquare($r) + $base;
    }

    private function twoStepSquare(Request $r): array
    {
        $secret = \App\Services\TwoStep::newSecret(); $r->session()->put('totp_pending', $secret); $x = \App\Services\TwoStep::setup($secret, (string) $r->user()->login_id);
        return ['secret' => $secret, 'qr_svg' => $x['qr_svg']];
    }

    /** Owner 24-12 17:05: two-step on a new phone, from My account, with his own password (or a recovery code when the login has no password). The old phone keeps working until the new one's first code is right. */
    public function twoStepNewPhone(Request $r)
    {
        $u = $r->user(); if (! $u->totp_secret) return $this->twoStepSquare($r);
        $pw = (string) $r->input('password'); $no = fn (string $m) => response()->json(['message' => $m, 'errors' => ['password' => [$m]]], 422);
        if (empty($u->password_hash)) { if (! \App\Services\TwoStep::isRecoveryShape($pw) || ! \App\Services\TwoStep::useRecovery($u, $pw)) return $no('This login has no password – write one of your recovery codes.'); }
        elseif (! Hash::check($pw, (string) $u->password_hash)) { Audit::log('t_users', $u->id, 'UPDATE', ['two_step_new_phone' => 'wrong password']); return $no('The password is not right.'); }
        $r->session()->put('totp_new_phone', time());
        return $this->twoStepSquare($r);
    }

    public function twoStepEnable(Request $r)
    {
        $d = $r->validate(['code' => 'required|string']); $u = $r->user(); $new = (bool) $u->totp_secret;
        if ($new && (int) $r->session()->get('totp_new_phone', 0) < time() - 900) return response()->json(['message' => 'Press "Set up on a new phone" and write your password first.'], 422);      // an open screen alone never changes the second step
        $secret = (string) $r->session()->get('totp_pending');
        if (! $secret || ! (new Google2FA())->verifyKey($secret, preg_replace('/\s+/', '', $d['code']), 1)) {
            return response()->json(['message' => 'That code is not right. Check the time on your phone and try the next code.', 'errors' => ['code' => ['That code is not right.']]], 422);
        }
        $codes = \App\Services\TwoStep::enable($u, $secret, (string) $d['code']);      // Phase 9.6: with 10 recovery codes, shown once
        $r->session()->forget(['totp_pending', 'totp_new_phone']);
        if ($new) Audit::log('t_users', $u->id, 'UPDATE', ['two_step' => ['old phone', 'new phone']], 'Two-step moved to a new phone');
        return ['message' => $new ? 'Two-step now runs on the new phone – the old one no longer works' : '2-step sign-in is on', 'codes' => $codes];
    }

    public function twoStepOff(Request $r, ?int $id = null)
    {
        $u = $id ? User::findOrFail($id) : $r->user();
        try { \App\Services\TwoStep::off($u, $r->user()); }      // Phase 9.6: never for oneself while it is required; the Owner resets another login
        catch (\Illuminate\Auth\Access\AuthorizationException $e) { return response()->json(['message' => $e->getMessage()], 403); }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        return ['message' => $id ? 'Two-step reset – this login sets it up again at the next sign-in.' : '2-step sign-in is off'];
    }

    /* ---------- Phase 9.7 passkeys (fingerprint / face) ---------- */
    private function pk(callable $fn) { try { return $fn(); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    public function passkeys(Request $r) { return ['passkeys' => \App\Services\Passkeys::list($r->user()), 'two_step' => \App\Services\TwoStep::has($r->user())]; }
    public function passkeyCreateOptions(Request $r) { return $this->pk(fn () => \App\Services\Passkeys::createOptions($r, $r->user())); }
    public function passkeyAdd(Request $r) { return $this->pk(fn () => \App\Services\Passkeys::register($r, $r->user(), (array) $r->input('credential', []), (string) $r->input('name', '')) + ['message' => 'Fingerprint / face added on this device.']); }
    public function passkeyRemove(Request $r, int $id) { return $this->pk(function () use ($r, $id) { \App\Services\Passkeys::remove($r->user(), $id); return ['message' => 'Removed.']; }); }
    /** Phase 9.6b: the Owner's quick fingerprint before a can-break action. */
    public function confirmOptions(Request $r) { return $this->pk(fn () => \App\Services\Passkeys::getOptions($r, $r->user(), 'confirm')); }
    public function confirm(Request $r)
    {
        return $this->pk(function () use ($r) {
            \App\Services\Passkeys::verify($r, $r->user(), (array) $r->input('credential', []), 'confirm');
            \App\Services\EasyLogin::confirmed($r, (string) $r->input('path'));
            return ['ok' => true];
        });
    }

    public function securePasskeyOptions(Request $r) { return $this->pk(fn () => \App\Services\Passkeys::getOptions($r, $r->user(), 'zone')); }
    public function securePasskey(Request $r)
    {
        return $this->pk(function () use ($r) {
            \App\Services\Passkeys::verify($r, $r->user(), (array) $r->input('credential', []), 'zone');
            $r->session()->put('secure_ok_at', time()); $r->session()->put('secure_seen', time()); $r->attributes->set('secure_prev_seen', time());
            Audit::log('t_users', $r->user()->id, 'SECURE_CODE_OK', ['by' => 'fingerprint'], null, (int) ($r->user()->fk_id_ent ?? 0));
            return ['ok' => true, 'message' => 'Opened with your fingerprint.'];
        });
    }

    public function recoveryCodes(Request $r)
    {
        if (! \App\Services\TwoStep::has($r->user())) return response()->json(['message' => 'Set up two-step first.'], 422);
        return ['codes' => \App\Services\TwoStep::newCodes($r->user()), 'message' => '10 new recovery codes – the old ones no longer work. Keep them somewhere safe; they are shown only now.'];
    }

    // ---- owner 27-11 07:24: workspaces and bank links – the Owner's own options ----
    // owner 03-12 19:23: a bank account attached to brands / companies / people (several), or left as it is; what the system has learned
    public function ownerBankAttach(Request $r, int $id) { $this->owner($r); $d = $r->validate(['brands' => 'nullable|array', 'brands.*' => 'integer', 'companies' => 'nullable|array', 'companies.*' => 'integer', 'persons' => 'nullable|array', 'persons.*' => 'integer', 'leave' => 'nullable|boolean']);
        try { return ['message' => \App\Services\BankAttach::set((int) Context::ent(), $id, $d)]; } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    public function learned(Request $r) { $this->owner($r); return \App\Services\Learn::page((int) Context::ent()); }
    public function learnedSet(Request $r, int $id) { $this->owner($r); $d = $r->validate(['action' => 'required|in:off,on,forget']);
        try { return ['message' => $d['action'] === 'forget' ? \App\Services\Learn::forget((int) Context::ent(), $id) : \App\Services\Learn::setOff((int) Context::ent(), $id, $d['action'] === 'off')]; } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    // owner 03-12 23:55: everything under one person (companies, banks, brands, shops) – by id or by code
    public function personTree(Request $r) { \App\Services\Perm::need($r->user(), 'form:t_account:VIEW'); $ent = (int) Context::ent(); \App\Services\PersonTree::fill($ent);
        if (($c = trim((string) $r->query('code'))) !== '') { $id = \App\Services\PersonTree::idOf($ent, $c); return $id ? \App\Services\PersonTree::tree($ent, $id) : response()->json(['message' => "Nobody and no company has the code $c."], 404); }
        return \App\Services\PersonTree::list($ent, $r->query('q')) + ['owner' => ($r->user()->role_code ?? '') === 'OWNER']; }
    public function personTreeOne(Request $r, int $id) { \App\Services\Perm::need($r->user(), 'form:t_account:VIEW'); try { return \App\Services\PersonTree::tree((int) Context::ent(), $id) + ['owner' => ($r->user()->role_code ?? '') === 'OWNER']; } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 404); } }
    public function personTreeSet(Request $r) { $this->owner($r); $d = $r->validate(['company' => 'nullable|integer', 'code' => 'nullable|string|max:24', 'bank' => 'nullable|integer']);
        try { return ['message' => ! empty($d['bank']) ? \App\Services\PersonTree::recodeBank((int) Context::ent(), (int) $d['bank']) : \App\Services\PersonTree::setCode((int) Context::ent(), (int) ($d['company'] ?? 0), (string) ($d['code'] ?? ''))]; } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    public function ownerOptions(Request $r) { $this->owner($r); return \App\Services\OwnerOptions::page((int) Context::ent()); }
    public function ownerWorkspace(Request $r, int $id) { $this->owner($r); $d = $r->validate(['action' => 'required|in:on,off,delete']);
        try { return ['message' => \App\Services\OwnerOptions::workspace((int) Context::ent(), $id, $d['action'])]; } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    public function ownerBank(Request $r, int $id) { $this->owner($r);
        try { return ['message' => \App\Services\OwnerOptions::bank((int) Context::ent(), $id, $r->only(['company', 'money', 'apart']))]; } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }

    /** Owner 03-12: bank account code, merge two that are one, split again. */
    public function ownerBankCode(Request $r, int $id) { $this->owner($r); $d = $r->validate(['code' => 'required|string|max:24']);
        try { return ['message' => \App\Services\BankCodes::set((int) Context::ent(), $id, $d['code'])]; } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    public function ownerBankMerge(Request $r, int $id) { $this->owner($r); $d = $r->validate(['into' => 'nullable|integer', 'split' => 'nullable|boolean']);
        try { return ['message' => ! empty($d['split']) ? \App\Services\BankCodes::split((int) Context::ent(), $id) : \App\Services\BankCodes::merge((int) Context::ent(), $id, (int) ($d['into'] ?? 0))]; }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }

    /** Owner 27-11 11:55: a SKU / PO / order / supplier / partner / lot / shop / cycle / task written on any screen opens its record. */
    public function recordLink(Request $r) { $d = $r->validate(['k' => 'required|in:' . implode(',', array_keys(\App\Services\RecordLink::KINDS)), 'v' => 'required|string|max:120']);
        $x = \App\Services\RecordLink::resolve($d['k'], $d['v'], $r->user());
        return $x ?: response()->json(['message' => 'No ' . strtolower(\App\Services\RecordLink::KINDS[$d['k']]) . ' called “' . $d['v'] . '” that you may open.'], 404); }

    /** Owner 27-11 09:26 / 09:30: logos everywhere and My brands. Seeing is for everybody signed in; changing is for the owner. */
    public function logoPack(Request $r)
    {
        if (! $r->user()) abort(401);
        return response(\App\Services\Logos::pack((int) Context::ent()), 200, ['Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="MoreOrderz_icons_' . date('Ymd') . '.zip"']);
    }
    public function brand(Request $r) { $this->owner($r); return \App\Services\Brand::state((int) Context::ent()); }
    public function brandUpload(Request $r, string $kind)
    {
        $this->owner($r); if ($kind === 'signature' && ! \App\Services\SecretLock::realOwner($r->user())) abort(403, 'Only the Owner uploads his signature.');
        if (! $r->hasFile('file')) return response()->json(['message' => 'Choose a picture.'], 422);
        try { return \App\Services\Brand::upload((int) Context::ent(), $kind, $r->file('file'), (int) $r->user()->id); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }
    /** Owner 10-12 09:27: the round MoreOrderz seal as the picture of the WhatsApp business profile – one press. */
    public function brandWhatsappPhoto(Request $r)
    {
        $this->owner($r); $d = $r->validate(['app_id' => 'nullable|string|regex:/^\d{6,20}$/']);
        return $this->guard(function () use ($d) {
            $c = DB::table('api_connections')->where('adapter', 'WHATSAPP_CLOUD')->orderByRaw("status = 'CONNECTED' DESC")->orderByDesc('id')->first() ?? throw new \InvalidArgumentException('WhatsApp is not connected yet (System › API connections).');
            $cfg = json_decode((string) $c->settings_json, true) ?: [];
            if (! empty($d['app_id']) && ($cfg['app_id'] ?? '') !== $d['app_id']) { $cfg['app_id'] = $d['app_id']; DB::table('api_connections')->where('id', $c->id)->update(['settings_json' => json_encode($cfg)]); $c->settings_json = json_encode($cfg); }
            if (empty($cfg['app_id'])) return ['ok' => false, 'need' => 'APP_ID', 'message' => 'Type the Meta app id once (the number on the app\'s dashboard – not a secret).'];
            $png = (string) file_get_contents(public_path('brand/moreorderz-seal-640.png'));      /* 640 px, on white – WhatsApp cuts it round */
            $msg = \App\Services\Connect\Connections::adapter($c)->setProfilePhoto($png, 'image/png');
            \App\Services\Audit::log('api_connections', (int) $c->id, 'UPDATE', ['whatsapp_profile_picture' => 'MoreOrderz seal'], 'WhatsApp profile picture set');
            return ['ok' => true, 'message' => $msg];
        });
    }

    public function brandRemove(Request $r, string $kind) { $this->owner($r); if ($kind === 'signature' && ! \App\Services\SecretLock::realOwner($r->user())) abort(403); return \App\Services\Brand::remove((int) Context::ent(), $kind, (int) $r->user()->id); }
    public function brandPicture(Request $r, string $kind)
    {
        $this->owner($r); if ($kind === 'signature' && ! \App\Services\SecretLock::realOwner($r->user())) abort(403);
        $p = \App\Services\Brand::own($kind, (int) Context::ent()); if (! $p) abort(404);
        return response()->file($p, ['Cache-Control' => 'private, max-age=3600']);
    }
    public function logos(Request $r) { $this->owner($r); \App\Services\Logos::sync((int) Context::ent()); return \App\Services\Logos::page((int) Context::ent()); }
    public function logoSave(Request $r, ?int $id = null) { $this->owner($r);
        try { return \App\Services\Logos::save((int) Context::ent(), $id, $r->only(['name', 'domain', 'aliases', 'kind', 'f_active', 'image', 'image_dark', 'remove_dark', 'site_icon']), $r->user()->id); }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    public function logoFetch(Request $r, int $id) { $this->owner($r); $ok = \App\Services\Logos::fetch($id);
        return ['ok' => $ok, 'message' => $ok ? 'The current logo was brought from its website.' : 'No logo was found at that web address – check it, or upload your own picture.', 'logos' => \App\Services\Logos::boot((int) Context::ent())]; }
    public function logoPicture(Request $r, int $id) { $p = \App\Services\Logos::picture($id, $r->boolean('dark')); if (! $p) abort(404);
        return response($p[0], 200, ['Content-Type' => $p[1], 'Cache-Control' => 'private, max-age=604800', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'"]); }
    public function myBrands(Request $r) { \App\Services\Logos::sync((int) Context::ent()); return ['brands' => \App\Services\MyBrands::list((int) Context::ent()), 'can_change' => \App\Services\Perm::has($r->user(), 'admin.owner')]; }
    public function myBrand(Request $r, int $id) { try { return \App\Services\MyBrands::one((int) Context::ent(), $id); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 404); } }
    public function myBrandOwn(Request $r, int $id) { $this->owner($r); $d = $r->validate(['own' => 'required|boolean']);
        try { \App\Services\MyBrands::setOwn((int) Context::ent(), $id, (bool) $d['own']); return ['ok' => true, 'brands' => \App\Services\MyBrands::list((int) Context::ent())]; } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }

    /** Owner 27-11: "+ Add carrier" where a tracking number's carrier is missing – anybody who works with parcels may add one (company-wide). */
    public function addTrackingCarrier(Request $r) { try { $id = \App\Services\TrackingLinks::add((int) Context::ent(), $r->only(['name', 'mode', 'url', 'starts']), $r->user()->id); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        return ['id' => $id, 'message' => 'Carrier added – its tracking numbers are links from now on', 'tracking' => \App\Services\TrackingLinks::catalogue((int) Context::ent())]; }
    public function trackingLink(Request $r) { $l = \App\Services\TrackingLinks::link((int) Context::ent(), (string) $r->query('no', ''), $r->query('carrier')); return $l ? ['url' => $l[0], 'carrier' => $l[1], 'how' => $l[2]] : response()->json(['message' => 'No tracking number.'], 422); }

    // ---- settings ----
    public function settings(Request $r)
    {
        $this->owner($r);
        $ent = (int) Context::ent();
        return \App\Services\SettingsMap::page($ent);      // MR-1129 every parameter of every module, its levels and where it is changed
    }

    public function saveSetting(Request $r)
    {
        $this->owner($r);
        $d = $r->validate(['key' => 'required|string|max:80|regex:/^[A-Za-z0-9_.]+$/', 'value' => 'nullable|string|max:5000', 'scope' => 'required|in:global,company']);
        if (! DB::table('sys_settings')->where('setting_key', $d['key'])->exists()) abort(404, 'Unknown setting.');
        $ent = $d['scope'] === 'company' ? (int) Context::ent() : 0;
        $old = DB::table('sys_settings')->where(['setting_key' => $d['key'], 'fk_id_ent' => $ent])->value('setting_value');
        if ($why = \App\Services\SettingsMap::wrong($d['key'], trim((string) ($d['value'] ?? '')), (int) Context::ent())) return response()->json(['message' => $why, 'errors' => ['value' => [$why]]], 422);      // audit 24-12: a word where a number belongs switched the rule off without a sign
        Settings::set($d['key'], (string) ($d['value'] ?? ''), $ent, $r->user()->id);
        Audit::log('sys_settings', 0, 'UPDATE', [$d['key'] => [$old, $d['value']]], $d['scope']);
        return ['message' => 'Setting saved'];
    }

    // ---- audit log, health, ledger ----
    public function audit(Request $r)
    {
        \App\Services\Perm::need($r->user(), 'admin.audit');
        $q = DB::table('sys_audit_log as a')->leftJoin('t_users as u', 'u.id', '=', 'a.user_id');
        if ($v = $r->query('action')) $q->where('a.action', $v);
        if ($v = $r->query('table')) $q->where('a.table_name', $v);
        if ($v = $r->query('user')) $q->where('u.login_id', 'like', "%$v%");
        if ($v = (int) $r->query('user_id')) $q->where('a.user_id', $v);      // drill-down from the team activity card (R-F_SETUP-33)
        if ($v = $r->query('from')) $q->where('a.created_at', '>=', $v . ' 00:00:00');
        if ($v = $r->query('to')) $q->where('a.created_at', '<=', $v . ' 23:59:59');
        $total = (clone $q)->count();
        $page = max(1, (int) $r->query('page', 1));
        return ['total' => $total, 'page' => $page, 'rows' => $q->orderByDesc('a.id')->offset(($page - 1) * 50)->limit(50)
            ->get(['a.id', 'a.created_at', 'a.action', 'a.table_name', 'a.record_id', 'a.changes_json', 'a.reason', 'a.ip', 'u.display_name', 'u.login_id'])
            ->map(function ($x) { $x->what = $x->table_name ? \App\Services\RecordService::refText((string) $x->table_name, (int) $x->record_id ?: null) : null; return $x; })];      // deep audit 04-12: the record in words (was "t_src_cycles #4")
    }

    /** Phase 10.1: the backup key – made only by the real Owner; the secret half goes to him once as a file and is never kept. */
    public function backupKey(Request $r)
    {
        $u = $r->user(); $this->owner($r);
        if ($u->role_code !== 'OWNER' || $u->custom_role || \App\Services\Perm::viewing()) return response()->json(['message' => 'Only the Owner himself makes the backup key.'], 403);
        if (! function_exists('openssl_pkey_new')) return response()->json(['message' => 'This server has no encryption library (OpenSSL).'], 422);
        $k = \App\Services\BackupSet::newKey((int) $u->id);
        return response()->json(['fingerprint' => $k['fingerprint'], 'replaced' => $k['replaced'], 'file' => $k['file']], 200, ['Cache-Control' => 'no-store']);
    }

    public function backupVerify(Request $r, string $set)
    {
        $this->realOwner($r);
        try { return \App\Services\BackupSet::check($set); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 404); }
    }

    /** Phase 10.3: the Backups screen – the real Owner only. */
    private function realOwner(Request $r): void
    {
        if (! \App\Services\SecretLock::realOwner($r->user())) abort(response()->json(['message' => 'This is the Owner\'s own screen.'], 403));      // recheck 05-12: Security / Exports said "Backups are…"
    }

    /** Phase 9.9: the security page – the real Owner only. */
    public function security(Request $r) { $this->realOwner($r); return \App\Services\SecurityPage::page($r->user()) + ['login_help' => \App\Services\LoginHelp::problems()]; }
    /** Owner 10-12 08:41: one press fixes a login that cannot get in. */
    public function loginFix(Request $r, int $id) { $this->realOwner($r); $d = $r->validate(['fix' => 'required|string|max:20']); return $this->guard(fn () => ['ok' => true, 'message' => \App\Services\LoginHelp::fix($id, $d['fix'], $r->user())]); }
    public function securitySignOut(Request $r, int $id) { $this->realOwner($r); return $this->guard(fn () => ['ok' => true, 'ended' => $n = \App\Services\SecurityPage::signOutAll($id, $r->user()), 'message' => $n ? "$n sign-in(s) ended" : 'Nothing was signed in']); }
    public function securityLogin(Request $r, int $id) { $this->realOwner($r); $on = (bool) $r->boolean('on'); return $this->guard(fn () => ['ok' => true, 'message' => \App\Services\SecurityPage::switchLogin($id, $on, $r->user())]); }

    /** Phase 9.8: every export and download – the real Owner only. */
    public function exports(Request $r) { $this->realOwner($r); return \App\Services\ExportLog::list($r->only(['user', 'kind', 'from', 'to', 'unusual', 'id'])); }

    public function backups(Request $r) { $this->realOwner($r); return \App\Services\BackupSet::status() + ['restore_asked' => \App\Services\BackupRestore::asked(), 'dumps' => \App\Services\Backups::status(), 'drive' => \App\Services\DriveBackup::state(), 'drive_sets' => \App\Services\DriveBackup::of(), 'archive' => \App\Services\DriveArchive::state()]; }

    /** Owner 10-12 22:53: his own Drive folder for backups, code and documents (a pasted link). */
    public function backupFolder(Request $r) { $this->realOwner($r); try { return \App\Services\DriveArchive::setRoot((string) $r->input('folder', ''), (int) $r->user()->id); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }

    /** Phase 10.4: Connect Google Drive – off to Google's own sign-in page; back with a code that becomes the lasting sign-in (vault). */
    private function driveRedirect(): string { return rtrim((string) config('app.url'), '/') . '/connect/google-drive/back'; }
    public function driveStart(Request $r)
    {
        if (! \App\Services\SecretLock::realOwner($r->user())) return redirect('/#/' . ($r->query('from') === 'google' ? 'google' : 'backups') . '?drive=owner');
        $state = bin2hex(random_bytes(16)); $r->session()->put('drive_state', $state); $r->session()->put('drive_from', $r->query('from') === 'google' ? 'google' : 'backups');
        try { return redirect()->away(\App\Services\DriveBackup::start($this->driveRedirect(), $state)); }
        catch (\InvalidArgumentException $e) { return redirect('/#/' . ($r->query('from') === 'google' ? 'google' : 'backups') . '?drive=missing'); }
    }
    private function mailRedirect(): string { return $this->driveRedirect(); }      /* 19-12: Google knows only the Drive return address (redirect_uri_mismatch on its own) – the mail sign-in comes back there and driveBack hands it on by its state */
    public function mailStart(Request $r)
    {
        if (! \App\Services\SecretLock::realOwner($r->user())) return redirect('/#/mail?mail=owner');
        $state = bin2hex(random_bytes(16)); $r->session()->put('mail_state', $state);
        try { $url = \App\Services\MailIntake::start($this->mailRedirect(), $state, (bool) $r->query('another')); $r->session()->put('mail_conn', \App\Services\MailIntake::$startedConn); return redirect()->away($url); }
        catch (\InvalidArgumentException $e) { return redirect('/#/mail?mail=missing'); }
    }
    public function mailBack(Request $r)
    {
        if (! \App\Services\SecretLock::realOwner($r->user())) return redirect('/#/mail?mail=owner');
        $state = (string) $r->session()->pull('mail_state', '');
        if ($state === '' || ! hash_equals($state, (string) $r->query('state', '')) || ! $r->query('code')) return redirect('/#/mail?mail=' . ($r->query('error') ? 'refused' : 'bad'));
        try { \App\Services\MailIntake::back((string) $r->query('code'), $this->mailRedirect(), ($cid = (int) $r->session()->pull('mail_conn', 0)) ?: null); return redirect('/#/mail?mail=ok'); }
        catch (\Throwable $e) { report($e); return redirect('/#/mail?mail=failed'); }
    }
    public function driveBack(Request $r)
    {
        $ms = (string) $r->session()->get('mail_state', '');
        if ($ms !== '' && hash_equals($ms, (string) $r->query('state', ''))) return $this->mailBack($r);
        $to = '/#/' . ((string) $r->session()->pull('drive_from', 'backups') === 'google' ? 'google' : 'backups') . '?drive=';      // owner 06-12: back to the page the sign-in started from
        if (! \App\Services\SecretLock::realOwner($r->user())) return redirect($to . 'owner');
        $state = (string) $r->session()->pull('drive_state', '');
        if ($state === '' || ! hash_equals($state, (string) $r->query('state', '')) || ! $r->query('code')) return redirect($to . ($r->query('error') ? 'refused' : 'bad'));
        try { \App\Services\DriveBackup::back((string) $r->query('code'), $this->driveRedirect()); return redirect($to . 'ok'); }
        catch (\Throwable $e) { return redirect($to . 'failed'); }
    }

    public function backupSize(Request $r)
    {
        $this->realOwner($r);
        try { $sets = \App\Services\BackupSet::range((string) $r->query('from'), (string) $r->query('to')); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        $files = \App\Services\BackupSet::filesOf(array_column($sets, 'set'));
        return ['sets' => array_column($sets, 'set'), 'bytes' => $files ? \App\Services\BackupSet::tarSize($files) : 0, 'files' => count($files)];
    }

    public function backupDownload(Request $r)
    {
        $this->realOwner($r);
        try { $sets = \App\Services\BackupSet::range((string) $r->query('from'), (string) $r->query('to')); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        if (! $sets) return response()->json(['message' => 'No backup set on those days.'], 404);
        $names = array_column($sets, 'set'); $files = \App\Services\BackupSet::filesOf($names);
        \App\Services\Audit::log('sys_settings', 0, 'EXPORT', ['backup_sets' => [null, implode(', ', $names)], 'bytes' => [null, \App\Services\BackupSet::tarSize($files)]], 'Backup sets downloaded by the Owner', 0);
        $name = 'MoreOrderz-backups-' . substr(end($names), 0, 10) . (count($names) > 1 ? '-to-' . substr($names[0], 0, 10) : '') . '.tar';
        @set_time_limit(0);
        return response()->streamDownload(function () use ($files) { $out = fopen('php://output', 'wb'); \App\Services\BackupSet::tarStream($files, $out); fclose($out); }, $name,
            ['Content-Type' => 'application/x-tar', 'Content-Length' => (string) \App\Services\BackupSet::tarSize($files), 'Cache-Control' => 'no-store']);
    }

    public function backupDelete(Request $r, string $set)
    {
        $this->realOwner($r);
        try { \App\Services\BackupSet::delete($set, (int) $r->user()->id); return ['ok' => true, 'message' => 'Backup set deleted.']; }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    /** Phase 9.4: the sensitive zone – what is in it, open or not; Close now. */
    public function zone(Request $r) { return ['open' => \App\Services\SensitiveZone::open($r)] + \App\Services\SensitiveZone::list((int) \App\Services\Context::ent() ?: null); }
    public function trustedDevices(Request $r) { return ['devices' => \App\Services\TrustedDevices::list($r->user(), $r->boolean('all'), \App\Services\TrustedDevices::current($r)?->id), 'owner' => \App\Services\SecretLock::realOwner($r->user()), 'days' => \App\Services\TrustedDevices::DAYS]; }
    public function trustedEnd(Request $r, int $id)
    {
        try { \App\Services\TrustedDevices::end($id, $r->user()); return ['ok' => true, 'message' => 'That device is signed out – it needs the password and the code again.']; }
        catch (\Illuminate\Auth\Access\AuthorizationException $e) { return response()->json(['message' => $e->getMessage()], 403); }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }
    public function zoneClose(Request $r) { \App\Services\SensitiveZone::close($r); return ['ok' => true, 'message' => 'The sensitive zone is closed – the code is asked again next time.']; }

    /** Phase 10.5: the Owner asks for a real restore – recorded only; the command mo:restore {set} --real does it (safety set first). */
    public function backupRestoreAsk(Request $r, string $set)
    {
        $this->realOwner($r);
        try { return \App\Services\BackupRestore::ask($set, $r->user()); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 404); }
    }

    public function backupNow(Request $r) { $this->realOwner($r); return \App\Services\BackupSet::ask((int) $r->user()->id); }

    public function health(Request $r)
    {
        $this->owner($r);
        return [
            'schema' => \App\Services\SchemaCheck::missing(),
            'backup' => \App\Services\Backups::status(),      // MR-0094 / MR-0095
            'backup_sets' => \App\Services\BackupSet::status(),      // Phase 10.1 complete sets (the full screen: #/backups)
            'security' => \App\Services\SecurityCheck::run(),      // MR-1547
            'server' => ['php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'opcache' => function_exists('opcache_get_status') ? (bool) ((@opcache_get_status(false) ?: [])['opcache_enabled'] ?? false) : false, 'memory_limit' => ini_get('memory_limit')],      // owner 26-11 'slow': is the PHP cache on for the web
            'temp_cleanup' => \App\Services\TempCleanup::last(), 'task_worker' => \App\Services\TaskWorker::log() /* R-G_CORE-35 */, 'warnings' => array_merge((array) \App\Services\TaskWeekly::missed(), \App\Services\TaskTemplates::health(), \App\Services\EventCatalogue::check(), \App\Services\JobLog::late(), \App\Services\TaskRoles::health()), 'jobs' => \App\Services\JobLog::overview() /* R-G_CORE-110 */,      // + R-G_CORE-25 (d)      // R-G_CORE-44 "weekly report missed"
            'events' => DB::table('sys_events')->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status'),
            'failed' => DB::table('sys_events')->where('status', 'FAILED')->orderByDesc('id')->limit(50)->get(['id', 'event_code', 'entity', 'entity_id', 'attempts', 'last_error', 'created_at']),
            'recent' => DB::table('sys_events')->orderByDesc('id')->limit(30)->get(['id', 'event_code', 'entity', 'entity_id', 'status', 'created_at'])->map(function ($x) { $x->what = \App\Services\RecordService::refText((string) $x->entity, (int) $x->entity_id ?: null); return $x; }),
            'counts' => ['records_indexed' => DB::table('sys_search_index')->count(), 'audit_rows' => DB::table('sys_audit_log')->count(), 'open_tasks' => DB::table('tasks')->whereNotIn('status', ['DONE', 'APPROVED', 'CANCELLED'])->count(), 'users' => DB::table('t_users')->where('f_active', 1)->count()],
        ];
    }

    public function retryEvents(Request $r)
    {
        $this->owner($r);
        DB::table('sys_events')->where('status', 'FAILED')->update(['available_at' => now(), 'attempts' => 0]);
        return ['message' => EventBus::runQueue() . ' events processed'];
    }

    public function choices(Request $r)
    {
        \App\Services\Perm::need($r->user(), 'admin.choices');
        return ['choices' => \App\Services\Choices::all((int) Context::ent()), 'can_edit' => \App\Services\Perm::has($r->user(), 'admin.choices_owner')];
    }

    public function saveChoice(Request $r)
    {
        \App\Services\Perm::need($r->user(), 'admin.saveChoice');
        $d = $r->validate(['key' => 'required|string|max:60', 'value' => 'nullable|string|max:500', 'shop' => 'nullable|integer']);
        try {
            if (! empty($d['shop'])) { \App\Services\Choices::setShop($d['key'], (int) $d['shop'], (string) ($d['value'] ?? ''), (int) Context::ent()); return ['message' => 'Saved for this shop – it applies from now on']; }
            \App\Services\Choices::set($d['key'], (string) ($d['value'] ?? ''), (int) Context::ent());
        } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        return ['message' => 'Default saved – it applies to every shop that has no value of its own'];
    }

    public function ledger(Request $r)
    {
        \App\Services\Perm::need($r->user(), 'admin.ledger');
        $ent = (int) Context::ent();
        $from = $r->query('from', date('Y-m-01')); $to = $r->query('to', date('Y-m-d'));
        return ['trial' => Ledger::trialBalance($ent, $to), 'pl' => Ledger::profitAndLoss($ent, $from, $to), 'from' => $from, 'to' => $to,
            'journals' => DB::table('gl_journals')->where('fk_id_ent', $ent)->orderByDesc('id')->limit(50)->get(['id', 'journal_no', 'journal_date', 'source_type', 'memo', 'reverses_id', 'reversed_by_id']),
            'locked_up_to' => Settings::get('GL_LOCKED_UPTO', $ent, '')];
    }

    /** Deep audit 27-11: an account of the balances opens its lines; a journal opens its lines and the record it came from. */
    public function ledgerLines(Request $r)
    {
        \App\Services\Perm::need($r->user(), 'admin.ledger');
        $ent = (int) Context::ent(); $jid = (int) $r->query('journal'); $code = (string) $r->query('account');
        $q = DB::table('gl_lines as l')->join('gl_journals as j', 'j.id', '=', 'l.journal_id')->join('gl_accounts as a', 'a.id', '=', 'l.account_id')->where('j.fk_id_ent', $ent)
            ->when($jid, fn ($x) => $x->where('j.id', $jid))->when(! $jid && $code !== '', fn ($x) => $x->where('a.code', $code))->orderByDesc('j.journal_date')->orderByDesc('l.id')->limit(300)
            ->get(['l.id', 'j.id as journal_id', 'j.journal_no', 'j.journal_date', 'j.source_type', 'j.source_id', 'j.memo as jmemo', 'a.code', 'a.name', 'l.debit', 'l.credit', 'l.memo']);
        $src = function ($t, $id) { $tbl = \App\Services\Lineage::JOURNAL_SOURCE[$t] ?? null; if (! $tbl || ! $id) return null; if ($tbl === 't_sale_imports') return '#/sales-import?fix=' . $id;
            $f = \App\Services\RecordService::formOfTable($tbl); return $f ? "#/rec/$f/$id" : null; };
        return ['rows' => $q->map(fn ($x) => (array) $x + ['source_url' => $src($x->source_type, (int) $x->source_id)])->all()];
    }

    // ───────────── sign-ins: sessions, tries, allowed addresses ─────────────
    private function guard(callable $fn)
    {
        try { return $fn(); }
        catch (\Illuminate\Database\QueryException $e) { if ($big = \App\Services\ErrorPages::tooBig($e)) return $big; report($e); return response()->json(['message' => 'Something went wrong on our side. Nothing was saved. The details are in the system log.'], 500); }
        catch (\InvalidArgumentException|\RuntimeException $e) { return response()->json(['message' => $e->getMessage(), 'errors' => ['_form' => [$e->getMessage()]]], 422); }
    }

    public function sessions(Request $r)
    {
        \App\Services\Perm::need($r->user(), 'admin.sessions');
        return \App\Services\Access::page((int) Context::ent(), $r->hasSession() ? \App\Services\Access::hash($r) : '') + ['my_ip' => $r->ip(), 'can_rules' => \App\Services\Perm::has($r->user(), 'admin.sessions_owner')];
    }

    public function endSession(Request $r)
    {
        \App\Services\Perm::need($r->user(), 'admin.endSession');
        $d = $r->validate(['session_id' => 'nullable|integer', 'user_id' => 'nullable|integer']);
        return $this->guard(function () use ($d, $r) { $n = \App\Services\Access::endSessions((int) Context::ent(), $d['session_id'] ?? null, $d['user_id'] ?? null, isset($d['user_id']) && $r->hasSession() ? \App\Services\Access::hash($r) : null); return ['ended' => $n, 'message' => "$n sign-in(s) ended – that device must sign in again"]; });
    }

    public function ipRule(Request $r)
    {
        $this->owner($r);
        $d = $r->validate(['scope' => 'required|in:ALL,ROLE,USER', 'role_code' => 'nullable|string|max:20', 'user_id' => 'nullable|integer', 'ip_cidr' => 'required|string|max:50', 'note' => 'nullable|string|max:150']);
        return $this->guard(function () use ($d, $r) { return ['id' => \App\Services\Access::addRule((int) Context::ent(), $d, $r->ip()), 'message' => 'Allowed address added']; });
    }

    public function ipRuleRemove(Request $r, int $id)
    {
        $this->owner($r);
        return $this->guard(function () use ($id) { \App\Services\Access::removeRule((int) Context::ent(), $id); return ['message' => 'Allowed address removed']; });
    }

    // ───────────── saved list views (per user; Owner / Manager can share one with everybody) ─────────────
    public function views(Request $r, string $page)
    {
        $u = $r->user();
        return ['views' => DB::table('sys_saved_views')->where('page_key', $page)->where(fn ($w) => $w->where('fk_id_account', $u->id)->orWhere('f_shared', 1))->orderByDesc('f_default')->orderBy('view_name')->get()
            ->map(fn ($v) => ['id' => $v->id, 'name' => $v->view_name, 'state' => json_decode($v->filters_json, true) ?: [], 'default' => (bool) $v->f_default && (int) $v->fk_id_account === (int) $u->id, 'shared' => (bool) $v->f_shared, 'mine' => (int) $v->fk_id_account === (int) $u->id]), 'can_share' => \App\Services\Perm::has($u, 'admin.views_may')];
    }

    public function saveView(Request $r)
    {
        $u = $r->user();
        $d = $r->validate(['page' => 'required|string|max:60', 'name' => 'required|string|min:1|max:80', 'state' => 'present|array', 'default' => 'nullable|boolean', 'shared' => 'nullable|boolean']);
        if (! empty($d['shared']) && ! \App\Services\Perm::has($u, 'admin.saveView_may')) abort(403, 'Only the Owner or a Manager can share a view with everybody.');
        $state = ['q' => (string) ($d['state']['q'] ?? ''), 'sort' => (string) ($d['state']['sort'] ?? ''), 'dir' => ($d['state']['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc', 'filter' => array_map('strval', array_filter((array) ($d['state']['filter'] ?? []), fn ($v) => is_scalar($v) && $v !== '')),
            'cols' => array_values(array_filter(array_map('strval', array_filter((array) ($d['state']['cols'] ?? []), 'is_scalar')), fn ($c) => preg_match('/^[A-Za-z0-9_]{1,64}$/', $c)))];
        $state['where'] = is_array($d['state']['where'] ?? null) ? $d['state']['where'] : null;   // the filter builder's tree; cleaned against the form every time it is used
        if (in_array((int) ($d['state']['per'] ?? 0), [25, 50, 100, 250], true)) $state['per'] = (int) $d['state']['per'];
        foreach ((array) ($d['state']['widths'] ?? []) as $c => $w) if (preg_match('/^[A-Za-z0-9_]{1,64}$/', (string) $c) && (int) $w >= 40 && (int) $w <= 1200) $state['widths'][$c] = (int) $w;
        return DB::transaction(function () use ($u, $d, $state) {
            if (! empty($d['default'])) DB::table('sys_saved_views')->where('fk_id_account', $u->id)->where('page_key', $d['page'])->update(['f_default' => 0]);
            $have = DB::table('sys_saved_views')->where('fk_id_account', $u->id)->where('page_key', $d['page'])->where('view_name', $d['name'])->value('id');
            $row = ['filters_json' => json_encode($state), 'f_default' => empty($d['default']) ? 0 : 1, 'f_shared' => empty($d['shared']) ? 0 : 1];
            if ($have) DB::table('sys_saved_views')->where('id', $have)->update($row); else $have = DB::table('sys_saved_views')->insertGetId($row + ['fk_id_account' => $u->id, 'page_key' => $d['page'], 'view_name' => $d['name'], 'created_at' => now()]);
            return ['id' => $have, 'message' => 'View saved'];
        });
    }

    public function deleteView(Request $r, int $id)
    {
        $u = $r->user(); $v = DB::table('sys_saved_views')->where('id', $id)->first() ?? abort(404);
        abort_unless((int) $v->fk_id_account === (int) $u->id || ($v->f_shared && \App\Services\Perm::has($u, 'admin.deleteView_owner')), 403, 'You can only remove your own views.');
        DB::table('sys_saved_views')->where('id', $id)->delete();
        return ['message' => 'View removed'];
    }

    // ───────────── first-time setup wizard (17.1) ─────────────
    public function setup(Request $r)
    {
        $this->owner($r);
        return \App\Services\SetupWizard::page((int) Context::ent());
    }

    public function setupTick(Request $r)
    {
        $this->owner($r);
        $d = $r->validate(['step' => 'required|string|max:20', 'on' => 'required|boolean', 'note' => 'nullable|string|max:200']);
        return $this->guard(function () use ($d) { \App\Services\SetupWizard::tick((int) Context::ent(), $d['step'], (bool) $d['on'], $d['note'] ?? null); return ['message' => $d['on'] ? 'Step ticked' : 'Tick taken off']; });
    }

    // ───────────── import hub, history, merges, field registry, calculator, tracking upload ─────────────
    /** Gen-2 money compare per shop / month (R-A_SALES-52). */
    public function legacyCompare(Request $r)
    {
        \App\Services\Perm::need($r->user(), 'admin.importHistory');
        $f = $r->validate(['shop' => 'nullable|integer', 'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/']]);
        return \App\Services\SalesLegacy::compare((int) \App\Services\Context::ent(), $f);
    }

    /** Owner 27-11 01:30: what of the old tool is still left – screens (register) and data (import + live count). */
    public function oldToolCheck(Request $r) { \App\Services\Perm::need($r->user(), 'admin.importHistory'); return \App\Services\OldToolCheck::page(); }

    public function importHistory(Request $r)
    {
        \App\Services\Perm::need($r->user(), 'admin.importHistory');
        $ent = (int) Context::ent();
        return ['book' => \App\Services\ImportBook::page($ent),      // MR-1414 every file of every importer, with the breakdown
            'rows' => DB::table('fin_import_batches as b')->leftJoin('t_branches as s', 's.id', '=', 'b.branch_id')->leftJoin('t_users as u', 'u.id', '=', 'b.imported_by')->where('b.company_id', $ent)->orderByDesc('b.id')->limit(300)
            ->get(['b.id', 'b.report_type', 'b.file_name', 's.shop_name as shop', 'b.period_from', 'b.period_to', 'b.rows_total', 'b.rows_new', 'b.rows_duplicate', 'b.rows_error', 'b.imported_at', 'u.login_id as by'])
            ->map(function ($b) { $b->undone = str_starts_with((string) DB::table('fin_import_batches')->where('id', $b->id)->value('file_hash'), 'UNDONE-'); return $b; }),
            'old' => DB::table('mo_import_report')->orderBy('id')->limit(400)->get(),
            'fields' => ($last = DB::table('mo_import_fields')->max('run_code')) ? DB::table('mo_import_fields')->where('run_code', $last)->orderByRaw("FIELD(status, 'DIFF', 'MASKED', 'SKIPPED', 'OK')")->orderBy('old_table')->orderBy('column_name')->limit(1000)->get() : []];
    }

    /** 12.1 Accounts dashboard: people, staff, companies, shops, bank accounts and cards; what expires soon; what is in the vault. */
    public function accounts(Request $r)
    {
        \App\Services\Perm::need($r->user(), 'admin.accounts');
        $ent = \App\Services\Context::ent(); $has = fn ($t) => DB::getSchemaBuilder()->hasTable($t);
        $q = function (string $t) use ($ent, $has) { $x = DB::table($t); if ($ent && \App\Services\Registry::hasColumn($t, 'fk_id_ent')) $x->where('fk_id_ent', $ent); return $x; };
        $count = fn (string $t, ?string $active = 'f_active') => $has($t) ? (int) (($active && \App\Services\Registry::hasColumn($t, $active)) ? $q($t)->where($active, 1) : $q($t))->count() : 0;
        $people = $has('t_account') ? $q('t_account')->get(['id', 'account_code', 'first_name', 'sur_name', 'f_active', 'current_passport_expires', 'dual_passport_expires', 'current_cnic_expires', 'dual_cnic_expires', 'resident_permit_expires', 'driving_license_expires']) : collect();
        $soon = date('Y-m-d', strtotime('+60 days')); $today = date('Y-m-d'); $due = [];
        $docs = ['current_passport_expires' => 'Passport', 'dual_passport_expires' => 'Second passport', 'current_cnic_expires' => 'ID card (CNIC)', 'dual_cnic_expires' => 'Second ID card', 'resident_permit_expires' => 'Residence permit', 'driving_license_expires' => 'Driving licence'];
        foreach ($people as $p) foreach ($docs as $c => $what) {
            $d = \App\Services\MarketplaceFiles::day((string) ($p->{$c} ?? '')); if (! $d || $d > $soon) continue;
            $due[] = ['who' => trim($p->first_name . ' ' . $p->sur_name) ?: $p->account_code, 'person_id' => $p->id, 'what' => $what, 'date' => $d, 'state' => $d < $today ? 'EXPIRED' : 'SOON', 'open' => '#/list/t_account?id=' . $p->id];
        }
        foreach (['t_account_banks' => 'Bank card', 't_account_credit_cards' => 'Credit card'] as $t => $what) {
            if (! $has($t)) continue;
            foreach (DB::table($t . ' as c')->join('t_account as a', 'a.id', '=', 'c.fk_id_account')->when($ent, fn ($x) => $x->where('a.fk_id_ent', $ent))->where('c.f_active', 1)->whereNotNull('c.valid_upto')->where('c.valid_upto', '>', '1971-01-01')->where('c.valid_upto', '<=', $soon)
                ->get(['c.valid_upto', 'c.card_last4', 'a.id', 'a.first_name', 'a.sur_name', 'a.account_code']) as $c)
                $due[] = ['who' => trim($c->first_name . ' ' . $c->sur_name) ?: $c->account_code, 'person_id' => $c->id, 'what' => $what . ($c->card_last4 ? ' •••• ' . $c->card_last4 : ''), 'date' => substr((string) $c->valid_upto, 0, 10), 'state' => $c->valid_upto < $today ? 'EXPIRED' : 'SOON', 'open' => '#/list/t_account?id=' . $c->id];
        }
        usort($due, fn ($a, $b) => strcmp($a['date'], $b['date']));
        return [
            'tiles' => [
                ['label' => 'People', 'n' => $people->where('f_active', 1)->count(), 'of' => $people->count(), 'open' => '#/list/' . (\App\Services\Registry::exists('party') ? 'party' : 't_account')],
                ['label' => 'Staff in work', 'n' => $count('t_account_employment'), 'open' => '#/list/t_account_employment'],
                ['label' => 'Companies', 'n' => $count('t_enterprise'), 'open' => '#/list/t_enterprise'],
                ['label' => 'Shops', 'n' => $count('t_branches'), 'open' => '#/list/t_branch'],
                ['label' => 'Bank accounts', 'n' => $count('t_account_banks'), 'open' => '#/list/t_account_bank'],
                ['label' => 'Credit cards', 'n' => $count('t_account_credit_cards'), 'open' => '#/list/t_account_credit_card'],
                ['label' => 'Subscriptions', 'n' => $count('t_account_subscriptions'), 'open' => '#/list/t_account_subscription'],
                ['label' => 'Secrets in the vault', 'n' => $has('sys_vault') ? (int) DB::table('sys_vault')->when($ent, fn ($x) => $x->whereIn('fk_id_ent', [0, $ent]))->count() : 0, 'open' => null],
            ],
            'due' => array_slice($due, 0, 200), 'expired' => count(array_filter($due, fn ($d) => $d['state'] === 'EXPIRED')), 'soon' => count(array_filter($due, fn ($d) => $d['state'] === 'SOON')),
            'reveals' => \App\Services\SecurityPage::reveals($ent ?: null, 20),      // Phase 9.9 one reader for the compliance and security pages
        ];
    }

    /** Owner 26-11: each person chooses the name shown at the top (instead of the e-mail). */
    public function myName(Request $r)
    {
        $d = $r->validate(['name' => 'required|string|min:2|max:120']); $u = $r->user(); $old = $u->display_name;
        $u->display_name = trim(preg_replace('/\s+/', ' ', $d['name'])); $u->save();
        \App\Services\Audit::log('t_users', $u->id, 'UPDATE', ['display_name' => [$old, $u->display_name]], null, (int) \App\Services\Context::ent());
        return ['message' => 'Name saved', 'name' => $u->display_name];
    }

    public function merges(Request $r)
    {
        \App\Services\Perm::need($r->user(), 'admin.merges');
        $e = (string) $r->query('entity', 'PARTY');
        return ['rows' => DB::table('sys_merge_map')->orderByDesc('id')->limit(500)->get(), 'entity' => $e,
            'entities' => array_map(fn ($k, $v) => ['code' => $k, 'label' => $v[1]], array_keys(\App\Services\Merges::ENTITIES), \App\Services\Merges::ENTITIES),
            'suggestions' => \App\Services\Merges::suggestions($e)];
    }

    public function mergeDo(Request $r)
    {
        \App\Services\Perm::need($r->user(), 'admin.mergeDo');
        try { return \App\Services\Merges::merge((string) $r->input('entity'), (int) $r->input('keep'), (int) $r->input('fold'), (string) $r->input('reason')); }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage(), 'errors' => ['_form' => [$e->getMessage()]]], 422); }
    }

    /** Owner 04-12 17:55 (8.2f): person codes 001, 002 … – the Owner only. */
    public function personCodes(Request $r) { abort_unless($r->user()->role_code === 'OWNER', 403, 'Person codes are changed by the Owner.'); return \App\Services\CodeRenumber::preview((int) Context::ent()); }
    public function personCodesApply(Request $r) { abort_unless($r->user()->role_code === 'OWNER', 403, 'Person codes are changed by the Owner.'); try { return \App\Services\CodeRenumber::apply((int) Context::ent(), (array) $r->input('codes', []), (int) $r->user()->id); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    public function personCodesUndo(Request $r, int $id) { abort_unless($r->user()->role_code === 'OWNER', 403); try { return \App\Services\CodeRenumber::undo((int) Context::ent(), $id); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }

    /** THE BIG PLAN 8.1f: hand over from a person who left to the one who takes his place (Owner / Manager, like merges). */
    public function handoverPreview(Request $r, int $id) { \App\Services\Perm::need($r->user(), 'admin.merges'); try { return \App\Services\Handover::preview((int) Context::ent(), $id, (int) $r->query('to'), $r->query('date') ?: null); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    public function handoverRun(Request $r, int $id) { \App\Services\Perm::need($r->user(), 'admin.mergeDo'); $d = $r->validate(['to' => 'required|integer', 'date' => 'required|date', 'groups' => 'nullable|array', 'reason' => 'required|string|max:255', 'switch_off' => 'nullable|boolean']);
        try { return \App\Services\Handover::run((int) Context::ent(), $id, (int) $d['to'], (string) $d['date'], (array) ($d['groups'] ?? []), (string) $d['reason'], (bool) ($d['switch_off'] ?? true), (int) $r->user()->id); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    public function handoverUndo(Request $r, int $id) { \App\Services\Perm::need($r->user(), 'admin.mergeUndo'); try { return \App\Services\Handover::undo((int) Context::ent(), $id); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }

    public function mergeUndo(Request $r, int $id)
    {
        \App\Services\Perm::need($r->user(), 'admin.mergeUndo');
        try { return \App\Services\Merges::undo($id); }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function mergeDismiss(Request $r)
    {
        \App\Services\Perm::need($r->user(), 'admin.mergeDismiss');
        try { \App\Services\Merges::dismiss((string) $r->input('entity'), (int) $r->input('a'), (int) $r->input('b')); return ['ok' => true]; }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function registry(Request $r)
    {
        \App\Services\Perm::need($r->user(), 'admin.registry');
        $q = trim((string) $r->query('q', ''));
        $forms = DB::table('sys_registry')->groupBy('form_key', 'form_title', 'form_kind')->selectRaw('form_key, form_title, form_kind, COUNT(*) fields, SUM(required = 1) required, MAX(table_name) tbl')->orderBy('form_key')->get();
        $fields = $q === '' ? [] : DB::table('sys_registry')->where(fn ($w) => $w->where('form_key', 'like', "%$q%")->orWhere('field_name', 'like', "%$q%")->orWhere('label', 'like', "%$q%")->orWhere('column_name', 'like', "%$q%"))->orderBy('form_key')->orderBy('section_no')->orderBy('field_no')->limit(300)
            ->get(['form_key', 'section', 'field_name', 'label', 'type', 'required', 'table_name', 'column_name', 'visible_to', 'secret']);
        return ['forms' => $forms, 'fields' => $fields, 'total_fields' => DB::table('sys_registry')->count()];
    }

    // ---- roles and rights (permission engine) ----
    public function permissions(Request $r)
    {
        P::need($r->user(), 'admin.permissions');
        $cat = P::catalogue(); $roles = P::roles(); $over = DB::table('mo_role_perms')->get()->groupBy('role_code');
        $rights = [];
        foreach ($cat as $code => [$label, $group, $def]) $rights[] = ['code' => $code, 'label' => $label, 'group' => $group];
        foreach (DB::table('sidebar_modules as m')->leftJoin('sidebar_modules as s', 's.id_module', '=', 'm.parent_id')->where('m.e_status', 'ACTIVE')->whereNotNull('m.parent_id')->orderBy('m.sort_order')->get(['m.module_key', 'm.module_name', 'm.screen_no', 's.module_name as section']) as $m)
            $rights[] = ['code' => 'menu:' . $m->module_key, 'label' => trim($m->screen_no . ' ' . AppController::simpleName((string) $m->module_name)), 'group' => 'Menu › ' . AppController::simpleName((string) $m->section)];
        // the five actions of every form – many rows, so only when the screen asks for them
        if ($r->boolean('forms')) foreach (DB::table('sys_forms')->where('f_active', 1)->orderBy('module')->orderBy('title')->get(['form_key', 'title', 'module']) as $f) {
            if (! \App\Services\Registry::exists($f->form_key)) continue;
            foreach (P::ACTIONS as $a => $word) $rights[] = ['code' => "form:{$f->form_key}:$a", 'label' => $f->title . ' – ' . $word, 'group' => 'Forms › ' . ($f->module ?: 'Other')];
        }
        $matrix = [];
        foreach ($roles as $key => $role) foreach ($rights as $x) {
            $on = P::roleCan($role['like'], $key, $x['code']);
            $matrix[$key][$x['code']] = [$on ? 1 : 0, isset($over[$key]) && $over[$key]->contains('perm_code', $x['code']) ? 1 : 0];
        }
        $users = DB::table('t_users')->orderBy('display_name')->get(['id', 'login_id', 'display_name', 'role_code', 'custom_role', 'f_active'])->map(fn ($u) => [
            'id' => $u->id, 'name' => $u->display_name ?: $u->login_id, 'role' => $u->custom_role ?: $u->role_code, 'active' => (bool) $u->f_active,
            'own' => DB::table('mo_user_perms')->where('user_id', $u->id)->get(['perm_code', 'effect', 'reason', 'until'])->map(fn ($p) => (array) $p + ['label' => P::label($p->perm_code)])->all(),
            'shops' => DB::table('mo_user_scopes')->where(['user_id' => $u->id, 'kind' => 'SHOP'])->pluck('ref_id')->all(), 'vendors' => DB::table('mo_user_scopes')->where(['user_id' => $u->id, 'kind' => 'VENDOR'])->pluck('ref_id')->all(), 'extra_roles' => P::extraRoles((int) $u->id)])->all();
        return ['roles' => array_values($roles), 'built_in' => User::ROLES, 'rights' => $rights, 'matrix' => $matrix, 'users' => $users,
            'shops' => DB::table('t_branches')->where('fk_id_ent', Context::ent())->orderBy('shop_no')->get(['id', DB::raw("CONCAT(COALESCE(shop_no,''),' ',COALESCE(shop_name,'')) as name")]),
            'vendors' => DB::table('t_account as a')->whereIn('a.id', DB::table('t_product_vendors')->where('fk_id_ent', Context::ent())->where('fk_id_vendor', '>', 0)->distinct()->select('fk_id_vendor'))->orderBy('a.first_name')->get(['a.id', DB::raw("TRIM(CONCAT_WS(' ', NULLIF(a.account_code,''), NULLIF(a.first_name,''), NULLIF(a.sur_name,''))) as name")]),
            'forms' => DB::table('sys_forms')->where('f_active', 1)->orderBy('title')->get(['form_key', 'title']),
            'field_rules' => DB::table('mo_field_rules as f')->leftJoin('t_users as u', 'u.id', '=', 'f.user_id')->orderBy('f.form_key')->get(['f.id', 'f.role_code', 'f.user_id', 'u.display_name', 'f.form_key', 'f.field_name', 'f.mode']),
            'requests' => DB::table('mo_access_requests as q')->join('t_users as u', 'u.id', '=', 'q.user_id')->orderByDesc('q.id')->limit(100)->get(['q.id', 'q.perm_code', 'q.note', 'q.status', 'q.decided_note', 'q.created_at', 'u.display_name', 'u.login_id'])
                ->map(fn ($q) => (array) $q + ['label' => P::label($q->perm_code)]),
            'view_as' => $r->hasSession() ? $r->session()->get('view_as') : null];
    }

    public function permRole(Request $r)
    {
        P::need($r->user(), 'admin.permissions');
        $d = $r->validate(['role_code' => 'required|string|max:30', 'label' => 'nullable|string|max:80', 'like_role' => 'required|string', 'copy_from' => 'nullable|string', 'notes' => 'nullable|string|max:255']);
        return $this->guard(fn () => ['role' => P::saveRole($d['role_code'], (string) ($d['label'] ?? ''), $d['like_role'], $d['copy_from'] ?? null, $d['notes'] ?? null, (int) $r->user()->id)]);
    }

    public function permSet(Request $r)
    {
        P::need($r->user(), 'admin.permissions');
        $d = $r->validate(['role' => 'required|string', 'code' => 'required|string|max:120', 'allowed' => 'nullable|boolean']);
        return $this->guard(function () use ($d, $r) { P::setRole($d['role'], $d['code'], array_key_exists('allowed', $d) && $d['allowed'] !== null ? (bool) $d['allowed'] : null, (int) $r->user()->id); return ['ok' => true]; });
    }

    public function permUser(Request $r)
    {
        P::need($r->user(), 'admin.permissions');
        $d = $r->validate(['user_id' => 'required|integer', 'code' => 'required|string|max:120', 'effect' => 'nullable|in:GRANTED,REVOKED', 'reason' => 'nullable|string|max:255', 'until' => 'nullable|date']);
        return $this->guard(function () use ($d, $r) { P::setUser((int) $d['user_id'], $d['code'], $d['effect'] ?? null, (string) ($d['reason'] ?? ''), $d['until'] ?? null, (int) $r->user()->id); return ['ok' => true]; });
    }

    /** Owner 26-11 21:31 – access cards (MY TOOL style): one card per person. */
    public function accessCards(Request $r)
    {
        P::need($r->user(), 'admin.permissions');
        return \App\Services\AccessCards::cards((int) \App\Services\Context::ent());
    }

    /** Phase 9.6c: the one access card of one login – the person's page draws the same card as Settings › Roles and rights › Access cards. */
    public function accessCard(Request $r, int $id)
    {
        P::need($r->user(), 'admin.permissions');
        $c = \App\Services\AccessCards::card($id) ?? abort(404, 'Login not found.');
        return ['card' => $c, 'roles' => \App\Services\AccessCards::roles()];
    }

    public function rolePreview(Request $r, int $id)
    {
        P::need($r->user(), 'admin.permissions');
        try { return \App\Services\AccessCards::rolePreview($id, (string) $r->query('role', '')); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function accessSave(Request $r, int $id)
    {
        P::need($r->user(), 'admin.permissions');
        $d = $r->validate(['for_days' => 'nullable|integer|min:0|max:365', 'keep_shops' => 'nullable|boolean', 'role' => 'nullable|string|max:40', 'until' => 'nullable|date', 'approve_limit' => 'nullable|numeric|min:0|max:100000000', 'reset' => 'nullable|boolean', 'ticks' => 'nullable|array', 'ticks.*' => 'boolean', 'areas' => 'nullable|array', 'areas.*' => 'in:edit,view,hidden', 'see' => 'nullable|array', 'see.*' => 'boolean', 'view_only' => 'nullable|boolean', 'may_reveal' => 'nullable|boolean', 'approvals' => 'nullable|array', 'approvals.*' => 'boolean']);
        foreach (['until', 'approve_limit'] as $k) if ($r->has($k)) $d[$k] = $r->input($k);
        if (array_key_exists('may_reveal', $d) && $d['may_reveal'] !== null && ! \App\Services\SecretLock::realOwner($r->user())) return response()->json(['message' => 'Only the Owner himself decides who may open secrets.'], 403);      // Phase 9.3
        if (\App\Services\Settings::get('RISK_CONFIRM', 0, 'ON') !== 'OFF' && ($items = \App\Services\AccessCards::risky($id, $d))) {      // Phase 11.5: a high-risk power is given only after a second, deliberate yes
            $tok = \App\Services\AccessCards::riskToken($r->user(), $id, $items);
            if (! hash_equals($tok, (string) $r->input('risk_confirm', ''))) return response()->json(['need' => 'RISK_CONFIRM', 'who' => (string) (DB::table('t_users')->where('id', $id)->value('display_name') ?: 'this person'), 'items' => $items, 'token' => $tok,
                'message' => 'High-risk access – please check before giving it.'], 428);
            \App\Services\Audit::log('t_users', $id, 'UPDATE', ['high_risk_given' => [null, implode('; ', $items)]], 'High-risk access confirmed twice', (int) ($r->user()->fk_id_ent ?? 0));
        }
        return $this->guard(fn () => ['ok' => true, 'card' => \App\Services\AccessCards::save($id, $d, $r->user())]);
    }

    public function permExtraRoles(Request $r)
    {
        P::need($r->user(), 'admin.permissions');
        $d = $r->validate(['user_id' => 'required|integer|exists:t_users,id', 'roles' => 'array', 'roles.*' => 'string|max:40']);
        return $this->guard(fn () => ['ok' => true, 'roles' => P::setExtraRoles((int) $d['user_id'], $d['roles'] ?? [], (int) $r->user()->id)]);
    }

    public function permScope(Request $r)
    {
        P::need($r->user(), 'admin.permissions');
        $d = $r->validate(['user_id' => 'required|integer|exists:t_users,id', 'kind' => 'required|in:SHOP,LOCATION,VENDOR', 'ids' => 'array', 'ids.*' => 'integer']);
        return $this->guard(function () use ($d, $r) { P::setScope((int) $d['user_id'], $d['kind'], $d['ids'] ?? [], (int) $r->user()->id); return ['ok' => true]; });
    }

    public function permField(Request $r)
    {
        P::need($r->user(), 'admin.permissions');
        $d = $r->validate(['role' => 'nullable|string', 'user_id' => 'nullable|integer', 'form_key' => 'required|string', 'field_name' => 'required|string|max:80', 'mode' => 'nullable|in:EDIT,READONLY,HIDDEN,DEFAULT']);
        return $this->guard(function () use ($d, $r) { P::setField($d['role'] ?? null, isset($d['user_id']) ? (int) $d['user_id'] : null, $d['form_key'], $d['field_name'], $d['mode'] ?? null, (int) $r->user()->id); return ['ok' => true]; });
    }

    /** Anyone: ask the Owner for a right he was refused. */
    public function permRequest(Request $r)
    {
        $d = $r->validate(['code' => 'required|string|max:120', 'note' => 'nullable|string|max:255']);
        return $this->guard(fn () => ['id' => P::request($r->user(), $d['code'], $d['note'] ?? null), 'message' => 'Sent to the Owner.']);
    }

    public function permDecide(Request $r, int $id)
    {
        P::need($r->user(), 'admin.permissions');
        $d = $r->validate(['grant' => 'required|boolean', 'note' => 'nullable|string|max:255', 'until' => 'nullable|date', 'hours' => 'nullable|numeric|min:0.5|max:8784']);
        return $this->guard(function () use ($d, $r, $id) { P::decide($id, (bool) $d['grant'], $d['note'] ?? null, $d['until'] ?? null, $r->user(), isset($d['hours']) ? (float) $d['hours'] : null); return ['ok' => true]; });
    }

    /** Why can (or cannot) a person do something – for the Owner, and for anyone about himself. */
    public function permWhy(Request $r)
    {
        $d = $r->validate(['code' => 'required|string|max:120', 'user_id' => 'nullable|integer']);
        $u = ! empty($d['user_id']) && (int) $d['user_id'] !== (int) $r->user()->id ? (P::need($r->user(), 'admin.permissions') ?? User::findOrFail($d['user_id'])) : $r->user();
        return ['allowed' => P::has($u, $d['code']), 'why' => P::explain($u, $d['code']), 'label' => P::label($d['code'])];
    }

    /** R-G_CORE-57 menu builder (Owner): order, names, per-role visibility. */
    private function mb(callable $fn) { try { $r = $fn(); return ['message' => $r]; } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    public function menuTree(Request $r) { abort_unless($r->user()->role_code === 'OWNER', 403, 'Only the Owner can change the menu.'); return \App\Services\MenuBuilder::tree(); }
    public function menuOrder(Request $r) { return $this->mb(fn () => \App\Services\MenuBuilder::order($r->user(), $r->input('parent') !== null ? (int) $r->input('parent') : null, (array) $r->input('ids', []))); }
    public function menuRename(Request $r, int $id) { return $this->mb(fn () => \App\Services\MenuBuilder::rename($r->user(), $id, (string) $r->input('name'))); }
    public function menuRole(Request $r, int $id) { return $this->mb(fn () => \App\Services\MenuBuilder::role($r->user(), $id, (string) $r->input('role'), (bool) $r->input('on'))); }

    /** R-G_CORE-61 dry-run: the old rights (roles × pages, personal GRANTED / REVOKED) against the new rights, per role and person. */
    public function permMigration(Request $r)
    {
        P::need($r->user(), 'admin.permissions');
        return \App\Services\RightsMigration::report();
    }

    /** Owner only: write the differences into the new rights, then the report again. */
    public function permMigrationApply(Request $r)
    {
        abort_unless($r->user()->role_code === 'OWNER', 403, 'Only the Owner can move the old rights.');
        return \App\Services\RightsMigration::apply((int) $r->user()->id);
    }

    /** The Owner looks at the tool as another role (read-only); empty role = back to himself. */
    public function permViewAs(Request $r)
    {
        abort_unless($r->user()->role_code === 'OWNER', 403, 'Only the Owner can view as another role.');
        $role = (string) $r->input('role', '');
        if ($role === '' || $role === 'OWNER') { $r->session()->forget('view_as'); return ['view_as' => null]; }
        $x = P::roles()[$role] ?? abort(422, 'Role not found.');
        $r->session()->put('view_as', [$x['like'], $x['code']]);
        return ['view_as' => [$x['like'], $x['code']]];
    }
}
