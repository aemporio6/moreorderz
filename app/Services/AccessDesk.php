<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 26-12 16:21: people and access on ONE page – give, change and take back for one person, several or all, with one Save.
 * Nothing here decides a right: Perm stays the only engine, and every change goes through the doors that were there (AccessCards, Perm::setUser, setScope …).
 * New here: the levels None / Look / Work / Full (four names for the same single rights), one Save for many people, the second "yes" asked once,
 * a warning when another Owner changed the person meanwhile, each save kept with what was before (Undo also later), and the person is told.
 */
class AccessDesk
{
    public const LEVELS = ['None', 'Look', 'Work', 'Full'];
    /** What a right is: the first rule that fits. 'see' also takes the looking rights of the access card. */
    private const KINDS = [
        'money' => '/(\.MONEY$|lots_may|waterfall|stock\.prices|saleSeeInvestor)/',
        'export' => '/(CAN_EXPORT|Export$|labelFile|csvConvert)/',
        'delete' => '/(delete|Delete|void$|deactivate|dsUndo)/',
        'see' => '/(\.SEE$|^report:|labels$|\.status$|notListed|fulfilSee|saleReports|calls$|forecast|admin\.(audit|sessions|choices|importHistory|ledger|registry|merges|accounts)$|connect\.(drive|hubs|messages|subscriptions|track)$|show_may|viewAs|tasks_may|TASK_DASH)/',
        'decide' => '/(approve|Approve|APPROVE|Decide|decide|\.PAY$|withdraw|lock$|waive|LANDED_FINAL|override|migration|settings|admin\.(users|owner|saveChoice|mergeDo|endSession)|alertRules|personal_data|payroll|setup\.|switchConnection|connections$|CONFIRM$|refunds_may|company\.all|ownership|share|setPrice|lotCost|opening|investors$|edit_central|saleRefund|mapping|partners\.EDIT)/',
    ];
    public const AREA_NAMES = ['buying' => ['Buying', 'orders to suppliers, receiving'], 'stock' => ['Stock', 'inventory, warehouse, labels'], 'selling' => ['Selling', 'orders, products, printing'], 'money' => ['Money', 'bank, expenses, VAT, pay'],
        'partners' => ['Partners', 'investors and their share'], 'work' => ['Team', 'tasks and people'], 'setup' => ['Setup', 'logins, connections, settings']];
    /** one line about each job (role) */
    private const JOBS = ['VA' => 'Orders, listings and customers of their own shops', 'TL' => 'Runs the VAs and looks after their work', 'WAREHOUSE' => 'Receives, packs, counts', 'SOURCING' => 'Suppliers, orders, goods on the way', 'FINANCE' => 'Bank entries, expenses, month close',
        'MANAGER' => 'Runs the daily business', 'ACCOUNTANT' => 'Looks at money for the accounts and the return', 'PARTNER' => 'Sees the business and their own share'];
    private const OUTSIDE_ROLES = ['ACCOUNTANT', 'PARTNER'];
    /** what the plain name does not say */
    private const WHY = ['buying.BUY' => 'New order, change lines, send to the supplier', 'buying.PAY' => 'Money leaves the company', 'buying.LANDED_FINAL' => 'Fixes the cost of the goods', 'buying.shareLink' => 'Somebody without a login can open that one order by its link', 'stock.setPrice' => 'Changes what the customer pays',
        'stock.countApprove' => 'Puts the counted number into the stock', 'orders.saleRefund' => 'Money goes back to the customer', 'orders.saleDeleteMonth' => 'A whole month of a shop at once', 'orders.vaStatementApprove' => 'The VA is paid by this', 'money.approve' => 'The last yes before money moves',
        'money.EXPENSE' => 'Enters it; approving is a separate right', 'money.payroll' => 'Works out the pay of the team', 'people.personal_data' => 'IDs, salary, bank details of the staff', 'admin.users' => 'Can make logins and change them', 'admin.owner' => 'Companies, health, backups',
        'connect.connections' => 'Keys to the marketplaces and e-mail', 'close.lock' => 'After this nobody changes the month', 'orders.saleImport' => 'One file per shop and month', 'admin.saveChoice' => 'Changes how the tool works for everybody'];

    /** The new page or the one before (Setup › Choices). AUTO: the practice copy has the new one. */
    public static function on(?int $ent = null): bool { $v = Choices::get('ACCESS_PAGE', $ent); return $v === 'NEW' || ($v !== 'OLD' && (bool) config('app.practice')); }

    public static function kind(string $code): string { foreach (self::KINDS as $k => $re) if (preg_match($re, $code)) return $k; return 'do'; }

    /** @var array|null [codes in order, code => [area, label, kind, why]] */
    private static ?array $fn = null;
    public static function functions(): array
    {
        if (self::$fn !== null) return self::$fn; $cat = Perm::catalogue(); $out = [];
        foreach (array_keys(AccessCards::AREAS) as $a) foreach (AccessCards::areaCodes($a)[0] as $c) $out[$c] = [$a, trim(preg_replace(['/ – old ".*?"/', '/ \((tasks, bosses|Partner)\)/'], '', (string) ($cat[$c][0] ?? $c))), self::kind($c), self::WHY[$c] ?? null];
        return self::$fn = $out;
    }

    /** The rights of an area at a level (money amounts, downloads and deleting are switches of their own and are not part of it). */
    private static function levelOf(array $on, string $area): array
    {
        $n = ['see' => [0, 0], 'do' => [0, 0], 'decide' => [0, 0], 'delete' => [0, 0], 'money' => [0, 0], 'export' => [0, 0]];
        foreach (self::functions() as $c => $f) if ($f[0] === $area) { $n[$f[2]][1]++; if (! empty($on[$c])) $n[$f[2]][0]++; }
        $full = fn (string $k) => $n[$k][0] === $n[$k][1]; $none = fn (string $k) => $n[$k][0] === 0;
        $l = $none('see') && $none('do') && $none('decide') && $none('delete') ? 0 : ($full('see') && $full('do') && $full('decide') ? 3 : ($none('do') && $none('decide') && $none('delete') ? 1 : 2));
        return [$l, $l === 1 ? ! $full('see') : ($l === 2 ? ! ($full('see') && $full('do') && $none('decide')) : false)];
    }

    // ---------- what a person has ----------

    /** His rights before view only / end dates / hidden things: his own changes over his roles. */
    private static function own(object $u, ?array $perms = null): array
    {
        $perms ??= DB::table('mo_user_perms')->where('user_id', $u->id)->where(fn ($q) => $q->whereNull('until')->orWhere('until', '>=', date('Y-m-d')))->pluck('effect', 'perm_code')->all();
        $out = []; foreach (self::functions() as $c => $f) $out[$c] = isset($perms[$c]) ? $perms[$c] === 'GRANTED' : Perm::rolesCan($u, $c);
        return $out;
    }

    private static function bits(array $on): string { $s = ''; foreach (self::functions() as $c => $f) $s .= empty($on[$c]) ? '0' : '1'; return $s; }
    private static function owner(object $u): bool { return $u->role_code === 'OWNER' && ! ($u->custom_role ?? null); }
    private static function name(object $u): string { return trim((string) ($u->display_name ?: $u->login_id)); }
    public static function outside(object $u): bool { return $u->outside === null ? in_array((string) ($u->custom_role ?: $u->role_code), self::OUTSIDE_ROLES, true) : (bool) $u->outside; }

    public static function board(object $by): array
    {
        $fns = self::functions(); $roles = [];
        foreach (Perm::roles() as $k => $r) { if ($k === 'OWNER' || empty($r['active'])) continue; $on = []; foreach ($fns as $c => $f) $on[$c] = Perm::roleCanAs((string) $k, $c);
            $roles[] = ['code' => (string) $k, 'label' => (string) ($r['label'] ?? $k), 'about' => self::JOBS[$k] ?? ('Made role, works like ' . ($r['like'] ?? 'VA')), 'bits' => self::bits($on), 'outside' => in_array($k, self::OUTSIDE_ROLES, true)]; }
        $shops = DB::table('t_branches as b')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->where(fn ($w) => $w->whereNull('b.f_active')->orWhere('b.f_active', 1))->orderBy('m.marketplace_short')->orderBy('b.shop_name')
            ->get(['b.id', 'b.shop_name', 'b.shop_no', 'b.fk_id_ent', 'm.marketplace_short'])->map(fn ($s) => ['id' => (int) $s->id, 'n' => trim((string) ($s->shop_name ?: 'Shop ' . $s->shop_no)), 'mp' => (string) ($s->marketplace_short ?: 'Other'), 'co' => (int) $s->fk_id_ent])->all();
        $people = []; $grants = DB::table('mo_access_grants')->whereNull('ended_at')->where('starts_at', '<=', now())->where('ends_at', '>', now())->get()->groupBy('user_id');
        foreach (DB::table('t_users')->orderByRaw("role_code = 'OWNER' DESC")->orderBy('display_name')->get() as $u) $people[] = self::person($u, $grants[$u->id] ?? null);
        $ticks = []; foreach (AccessCards::TICKS as $k => [$label, $re]) $ticks[$k] = ['label' => $label, 'codes' => array_values(array_keys(array_filter(array_keys($fns), fn ($c) => preg_match($re, $c))))];
        return ['areas' => self::AREA_NAMES, 'levels' => self::LEVELS, 'fns' => array_map(fn ($c, $f) => [$c, ...$f], array_keys($fns), $fns), 'roles' => $roles, 'shops' => $shops, 'ticks' => $ticks,
            'companies' => DB::table('t_enterprise')->where('f_active', 1)->orderBy('id')->get(['id', 'ent_name as name']), 'my_company' => self::company($by),
            'pairs' => array_map(fn ($p) => array_values($p), array_values(Duties::PAIRS)), 'people' => $people, 'look' => self::look($people), 'real_owner' => SecretLock::realOwner($by), 'today' => date('Y-m-d')];
    }

    /** The company a new person belongs to by itself: the one in use, else the Owner's own, else the first. */
    private static function company(object $by): int
    {
        $all = DB::table('t_enterprise')->where('f_active', 1)->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
        foreach ([(int) Context::ent(), (int) ($by->fk_id_ent ?? 0)] as $c) if (in_array($c, $all, true)) return $c;
        return $all[0] ?? 1;
    }

    private static function person(object $u, $grants = null): array
    {
        $o = self::owner($u); $fns = self::functions(); $own = $o ? [] : self::own($u); $has = []; if (! $o) foreach ($fns as $c => $f) $has[$c] = Perm::has($u, $c);
        $assigned = $o ? [] : ShopAssignments::shopsOfUser($u); $ticked = $o ? [] : DB::table('mo_user_scopes')->where('user_id', $u->id)->where('kind', 'SHOP')->pluck('ref_id')->map(fn ($x) => (int) $x)->all(); $sees = $o ? null : Perm::shops($u);
        $lv = []; $part = []; foreach (array_keys(self::AREA_NAMES) as $a) { [$l, $p] = $o ? [3, false] : self::levelOf($own, $a); $lv[$a] = $l; $part[$a] = $p; }
        $g = $grants ? collect($grants)->sortBy('ends_at')->first() : null;
        return ['id' => (int) $u->id, 'n' => self::name($u), 'login' => (string) $u->login_id, 'owner' => $o, 'role' => (string) ($u->custom_role ?: $u->role_code), 'person' => $u->fk_id_account ? (int) $u->fk_id_account : null, 'co' => (int) $u->fk_id_ent,
            'own' => $o ? '' : self::bits($own), 'has' => $o ? '' : self::bits($has), 'base' => $o ? '' : self::bits(array_combine(array_keys($fns), array_map(fn ($c) => Perm::rolesCan($u, $c), array_keys($fns)))), 'extra' => $o ? [] : Perm::extraRoles((int) $u->id), 'lv' => $lv, 'part' => $part,
            'shops' => $sees, 'ticked' => $ticked, 'assigned' => $assigned, 'look' => $o ? [] : ShopLevel::look($u), 'jobs' => (object) ($o ? [] : CompanyJobs::of((int) $u->id)), 'cos' => $o ? null : Perm::companies($u), 'step' => self::step($u), 'view_only' => (bool) ($u->view_only ?? 0), 'until' => $u->access_until ?: '', 'limit' => $u->approve_limit !== null ? (float) $u->approve_limit : null,
            'outside' => ! $o && self::outside($u), 'last' => $u->last_login_at ? (string) $u->last_login_at : null, 'ago' => $u->last_login_at ? (int) floor((time() - strtotime((string) $u->last_login_at)) / 86400) : null,
            'duties' => $o ? [] : array_map(fn ($d) => ['text' => $d['text'], 'key' => $d['key']], Duties::conflicts($u)), 'more' => $g ? ['id' => (int) $g->id, 'ids' => collect($grants)->pluck('id')->map(fn ($i) => (int) $i)->values()->all(), 'what' => AccessGrants::label($g->kind, $g->value) . (count($grants) > 1 ? ' and ' . (count($grants) - 1) . ' more' : ''), 'until' => AccessGrants::show($g->ends_at)] : null, 'stamp' => $o ? '' : self::stamp((int) $u->id)];
    }

    /** Where a login stands on its way in: made → password → first sign-in → approved. */
    private static function step(object $u): array
    {
        if (self::owner($u)) return ['k' => 'IN', 'text' => 'Owner', 'at' => 4];
        if (! $u->f_active) return ['k' => 'OFF', 'text' => 'Stopped', 'at' => 0];
        if (! empty($u->access_stopped_at) && ! $u->access_approved_at) return ['k' => 'OFF', 'text' => 'Stopped', 'at' => 0];
        if (empty($u->password_hash) && ! $u->last_login_at) return ['k' => 'INVITED', 'text' => 'Invitation not opened yet', 'at' => 1];
        if (DB::table('sys_login_requests')->where('user_id', $u->id)->where('status', 'PENDING')->exists()) return ['k' => 'ASKS', 'text' => 'Waits for your approval', 'at' => 3];
        if (LoginApproval::needed($u)) return ['k' => 'PASSWORD', 'text' => $u->last_login_at ? 'Your approval comes at the next sign-in' : 'Has a password, has not signed in yet', 'at' => 2];
        if (! empty($u->access_until) && $u->access_until < date('Y-m-d')) return ['k' => 'ENDED', 'text' => 'Time is over, only looks', 'at' => 4];
        return ['k' => 'IN', 'text' => $u->last_login_at ? 'Active' : 'May sign in, was never here', 'at' => 4];
    }

    /** "Needs a look": what the Owner should decide, the most serious first. Each line has its buttons. */
    private static function look(array $people): array
    {
        $by = collect($people)->keyBy('id'); $out = []; $add = function (int $w, array $p, string $title, string $sub, array $btn) use (&$out) { $out[] = ['w' => $w, 'id' => $p['id'], 'n' => $p['n'], 'title' => $title, 'sub' => $sub, 'btn' => $btn]; };
        foreach (DB::table('mo_access_requests')->where('status', 'OPEN')->orderBy('id')->get() as $q) if ($p = $by[$q->user_id] ?? null) $add(1, $p, 'asks for: ' . Perm::label($q->perm_code), $q->note ? '“' . $q->note . '”' : 'No reason written', [['Give for 1 day', 'req', $q->id, 'day'], ['Give for good', 'req', $q->id, 'good'], ['No', 'req', $q->id, 'no']]);
        foreach ($people as $p) { if (! $p['owner'] && $p['step']['k'] === 'OFF' && ($o = array_filter(self::left($p['id']), fn ($x) => ! $x['done']))) $add(2, $p, 'is stopped, but ' . count($o) . ' thing' . (count($o) === 1 ? ' is' : 's are') . ' still open', implode(' · ', array_column($o, 'title')), [['See the list', 'leave', $p['id'], '']]); }
        $rv = AccessReview::list(); if ($rv['ready']) foreach (collect($rv['rows'])->groupBy('user_id') as $id => $g) if (($p = $by[$id] ?? null) && $p['step']['k'] !== 'OFF') $add(5, $p, 'has not used ' . implode(', ', $g->pluck('area_name')->all()) . ' for ' . $rv['days'] . ' days', 'Is it still part of the work?', array_merge($g->take(3)->map(fn ($r) => ['Take ' . $r['area_name'] . ' away', 'area', $id, $r['area']])->all()));
        foreach ($people as $p) { if ($p['owner'] || $p['step']['k'] === 'OFF') continue;
            if ($p['step']['k'] === 'ASKS') $add(0, $p, 'signed in and waits for your approval', $p['login'], [['Look and answer', 'go', '#/login-approvals', '']]);
            if (count($p['duties']) === 1) $add(2, $p, $p['duties'][0]['text'], 'One person on both sides. Take the approving away, or keep it knowingly.', [['Take the approving away', 'cut', $p['id'], $p['duties'][0]['key']]]);
            elseif ($p['duties']) $add(2, $p, 'stands on both sides in ' . count($p['duties']) . ' things', implode(' · ', array_map(fn ($d) => ucfirst($d['text']), $p['duties'])) . '. One by one: Open.', [['Take all this approving away', 'cut', $p['id'], implode(',', array_column($p['duties'], 'key'))]]);
            if ($p['outside'] && ! $p['until']) $add(3, $p, 'is from outside and has no end date', $p['last'] ? 'Last here ' . $p['ago'] . ' day(s) ago' : 'Was never here', [['End in 30 days', 'end', $p['id'], date('Y-m-d', strtotime('+30 days'))], ['Stop now', 'stop', $p['id'], '']]);
            if ($p['step']['k'] === 'INVITED') $add(4, $p, 'never opened the invitation', 'Cannot get in yet', [['Send it again', 'invite', $p['id'], ''], ['Stop', 'stop', $p['id'], '']]);
            elseif (! $p['outside'] && ! $p['view_only'] && ($p['ago'] ?? 0) >= 30) $add(5, $p, 'was last here ' . $p['ago'] . ' days ago', 'Is the access still needed?', [['Look only', 'only', $p['id'], ''], ['Stop', 'stop', $p['id'], '']]); }
        usort($out, fn ($a, $b) => [$a['w'], $a['n']] <=> [$b['w'], $b['n']]);
        return $out;
    }

    /**
     * Part 3, one leaver list: what a person still holds. Each line [key, title, words under it, done?, button]. Nothing is changed by looking.
     * E-mail boxes that belong to the work are named so that their password is changed at the mail provider – the tool cannot do that.
     */
    public static function left(int $id): array
    {
        $u = DB::table('t_users')->where('id', $id)->first(); if (! $u || self::owner($u)) return []; $acc = (int) ($u->fk_id_account ?? 0); $out = []; $n = fn (int $c, string $one, string $many) => $c . ' ' . ($c === 1 ? $one : $many);
        $off = ! $u->f_active || ($u->access_stopped_at && ! $u->access_approved_at); $add = function (string $k, string $t, string $s, bool $done, array $btn = []) use (&$out) { $out[] = ['k' => $k, 'title' => $t, 'sub' => $s, 'done' => $done, 'btn' => $btn]; };
        $add('login', 'Login to this tool', $off ? 'Stopped. Records and history stay.' : 'Signed out on every device at once. Records and history stay.', $off, $off ? [] : [['Stop the login', 'stop', $id, '']]);
        $d = DB::table('sys_devices')->where('user_id', $id)->where('status', 'ACTIVE')->whereNull('off_at')->count(); if ($d) $add('phone', $n($d, 'linked phone or browser', 'linked phones or browsers'), $off ? 'They cannot send anything while the login is stopped; switch them off for good.' : 'The phone agent or the Chrome extension', false, [['See the devices', 'go', '#/devices', '']]);
        $g = $acc ? array_filter(Handover::holds((int) ($u->fk_id_ent ?: 1), $acc)) : []; $t = $acc ? 0 : DB::table('tasks')->where('owner_user_id', $id)->whereNotIn('status', ['DONE', 'APPROVED', 'CANCELLED', 'IN_LINE'])->count(); if ($t) $g = ['His open tasks' => $t];
        if ($g) $add('work', 'Work that goes to another person', implode(' · ', array_map(fn ($c, $k) => str_replace([' he ', 'His '], [' ', ''], $k) . ': ' . $c, $g, array_keys($g))), false, $acc ? [['Hand over', 'go', '#/person-tree/' . $acc, '']] : [['See the tasks', 'go', '#/tasks?scope=all&person=' . $id, '']]);
        $l = DB::table('sys_share_links')->where('created_by', $id)->whereNull('revoked_at')->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count(); if ($l) $add('links', $n($l, 'share link made by this person', 'share links made by this person') . ' still open', 'Whoever has the link can still open it', false, [['See the links', 'go', '#/list/' . (RecordService::formOfTable('sys_share_links') ?: 'party'), '']]);
        if ($acc && ($m = DB::table('t_account_emails')->where('fk_id_account', $acc)->where('f_active', 1)->pluck('email')->all())) $add('mail', $n(count($m), 'e-mail box', 'e-mail boxes') . ' on the record', implode(', ', array_slice($m, 0, 4)) . '. If it belongs to the work: change its password at the mail provider.', false, [['Open the record', 'go', '#/rec/t_account/' . $acc, '']]);
        if ($acc && ($s = DB::table('pay_slips')->where('fk_id_account', $acc)->whereNotIn('status', ['PAID', 'CANCELLED', 'VOID'])->where('net_pay', '>', 0)->count())) $add('pay', $n($s, 'pay slip', 'pay slips') . ' not paid yet', 'What the person still gets', false, [['Open team pay', 'go', '#/payroll', '']]);
        foreach (self::outsideList($id) as $x) $add('out:' . $x['id'], $x['place'], trim(($x['may'] ? $x['may'] . '. ' : '') . ($x['back'] ? 'Taken back ' . $x['back'] : 'Take it back there, then tick.')), (bool) $x['back']);
        return $out;
    }

    /** Part 3: who works at a shop, with which job and level (for the page of the shop). */
    public static function shop(int $shop): array
    {
        $out = []; foreach (DB::table('t_users')->where('f_active', 1)->orderBy('display_name')->get() as $u) { if (self::owner($u)) continue; $s = Perm::shops($u); if ($s !== null && ! in_array($shop, $s, true)) continue; if ($s === null && ! in_array((int) DB::table('t_branches')->where('id', $shop)->value('fk_id_ent'), Perm::companies($u) ?? [], true)) continue;
            $look = in_array($shop, ShopLevel::look($u), true) || ViewOnly::is($u); $out[] = ['id' => (int) $u->id, 'n' => self::name($u), 'job' => (string) (Perm::roles()[$u->custom_role ?: $u->role_code]['label'] ?? $u->role_code), 'look' => $look, 'all' => $s === null, 'last' => $u->last_login_at ? PersonActivity::when((string) $u->last_login_at) : 'never here']; }
        return ['people' => $out];
    }

    /** Part 3: can the person of a task do it? The screen of the task must be open to him, and its shop his. null = nothing to say. */
    public static function task(object $t, ?object $u = null): ?array
    {
        $u ??= DB::table('t_users')->where('id', (int) $t->owner_user_id)->first(); if (! $u || self::owner($u)) return null; $bad = []; $btn = [];
        $url = strtok((string) ($t->fix_url ?? ''), '?');
        if ($url && str_starts_with($url, '#/')) {
            static $menu = null; if ($menu === null) { $menu = []; $all = DB::table('sidebar_modules')->where('e_status', 'ACTIVE')->orderBy('id_module')->get(); $top = $all->whereNull('parent_id')->pluck('module_name', 'id_module'); foreach ($all->whereNotNull('parent_id') as $m) { $r = strtok(\App\Http\Controllers\AppController::routeOf($m), '?'); $a = null; foreach (AccessCards::AREAS as $k => $x) if (in_array($top[$m->parent_id] ?? '', $x[3], true)) $a = $k; $menu[$r][] = ['menu:' . $m->module_key, $a, (string) $m->module_name]; } }
            $p = explode('/', $url); $k = null; while (count($p) > 1 && ! ($k = $menu[implode('/', $p)] ?? null)) array_pop($p);
            if ($k) { $open = array_filter($k, fn ($x) => Perm::has($u, $x[0])); $x = reset($open) ?: $k[0]; $miss = $open ? [] : [$x[0]]; if ($x[1] && $x[1] !== 'work' && ! Perm::has($u, AccessCards::AREAS[$x[1]][2])) $miss[] = AccessCards::AREAS[$x[1]][2];      // the screen in the menu, and the right to see that area
                if ($miss) { $bad[] = 'the screen "' . $x[2] . '" is not open to ' . self::name($u); $btn = [['Give the screen for 1 day', 'give', (int) $u->id, implode(',', $miss)], ['Give it for good', 'menu', (int) $u->id, implode(',', $miss)]]; } }
        }
        if (! $u->f_active) $bad = ['the login is stopped']; elseif (ViewOnly::is($u)) $bad[] = self::name($u) . ' only looks and cannot save anything'; elseif (empty($u->password_hash)) $bad[] = self::name($u) . ' never opened the invitation';
        return ['ok' => ! $bad, 'who' => self::name($u), 'id' => (int) $u->id, 'text' => implode('; ', $bad), 'btn' => $u->f_active ? $btn : []];
    }

    /** Part 2, "why may he / why not": every step the engine takes, in its own order, in words, with who gave or took it and when. */
    public static function why(int $id, string $code): array
    {
        $f = self::functions()[$code] ?? throw new \InvalidArgumentException('This right does not exist.'); $u = DB::table('t_users')->where('id', $id)->first() ?? throw new \InvalidArgumentException('Person not found.'); $l = []; $may = Perm::has($u, $code); $names = DB::table('t_users')->pluck('display_name', 'id'); $roles = Perm::roles(); $rl = fn ($k) => (string) ($roles[$k]['label'] ?? $k);
        if (self::owner($u)) return ['may' => true, 'title' => $f[1], 'lines' => [['on', 'The Owner may do everything, always.']]];
        if (! $u->f_active) $l[] = ['off', 'The login is stopped, so nothing opens at all.'];
        if (Hide::denies($u, $code)) $l[] = ['off', 'It belongs to something that is hidden from this person everywhere (tab Money, bank).'];
        foreach (AccessGrants::active($id) as $g) if (AccessGrants::gives($u, $code)) { $l[] = ['on', 'Has more for a while: ' . AccessGrants::label($g->kind, $g->value) . ', until ' . AccessGrants::show($g->ends_at) . '.']; break; }
        if (ViewOnly::is($u) && ! ViewOnly::readCode($code)) $l[] = ['off', 'This person only looks: nothing that saves, deletes or takes out is open.'];
        if (! empty($u->access_until) && $u->access_until < date('Y-m-d')) $l[] = ['off', 'The time of this access ended on ' . substr((string) $u->access_until, 0, 10) . ', since then only looking.'];
        $m = DB::table('mo_user_perms')->where('user_id', $id)->where('perm_code', $code)->first(); if ($m && $m->until && $m->until < date('Y-m-d')) { $l[] = ['', 'It was ' . ($m->effect === 'GRANTED' ? 'given' : 'taken away') . ' by hand until ' . substr((string) $m->until, 0, 10) . '; that is over.']; $m = null; }
        if ($m) $l[] = [$m->effect === 'GRANTED' ? 'on' : 'off', ($m->effect === 'GRANTED' ? 'Given' : 'Taken away') . ' by hand' . (isset($names[$m->updated_by]) ? ' by ' . $names[$m->updated_by] : '') . ' on ' . substr((string) $m->updated_at, 0, 10) . ($m->reason ? ' (' . $m->reason . ')' : '') . '. By hand counts more than the job.'];
        $key = $u->custom_role ?: $u->role_code; $job = Perm::roleCanAs((string) $key, $code); $l[] = [$m ? '' : ($job ? 'on' : 'off'), 'The job ' . $rl($key) . ($job ? ' has it.' : ' does not have it.')];
        foreach (Perm::extraRoles($id) as $r) if (Perm::roleCanAs($r, $code)) $l[] = [$m ? '' : 'on', 'The extra job ' . $rl($r) . ' has it.'];
        foreach (CompanyJobs::of($id) as $e => $r) { $c = Perm::roleCanAs($r, $code) && ! ($m && $m->effect !== 'GRANTED'); if ($c !== $may) $l[] = ['', 'In ' . (DB::table('t_enterprise')->where('id', $e)->value('ent_name') ?: 'company ' . $e) . ' as ' . $rl($r) . ': ' . ($c ? 'yes' : 'no') . '.']; }
        if ($look = ShopLevel::look($u)) if ($f[2] !== 'see') $l[] = ['', 'Not at the shops this person only looks at: ' . implode(', ', DB::table('t_branches')->whereIn('id', $look)->limit(5)->pluck('shop_name')->all()) . (count($look) > 5 ? ' …' : '') . '.'];
        $same = DB::table('t_users')->where('f_active', 1)->where('id', '<>', $id)->whereRaw("COALESCE(NULLIF(custom_role,''), role_code) = ?", [$key])->get(); if ($same->count()) { $n = $same->filter(fn ($x) => Perm::has($x, $code))->count(); $l[] = ['', $n . ' of the ' . $same->count() . ' other' . ($same->count() === 1 ? '' : 's') . ' with this job may do it.']; }
        $w = RightUse::of($id); if (isset($w['last'][$code])) $l[] = ['', 'Last used on ' . $w['last'][$code] . '.']; elseif ($may && in_array($code, $w['known'], true)) $l[] = ['', 'Not used since the record of use began on ' . $w['since'] . '.'];
        return ['may' => $may, 'title' => $f[1], 'lines' => $l];
    }

    /** One person, everything the page needs beside the board. */
    public static function full(int $id): array
    {
        $u = DB::table('t_users')->where('id', $id)->first() ?? throw new \InvalidArgumentException('Person not found.');
        $p = self::person($u, DB::table('mo_access_grants')->where('user_id', $id)->whereNull('ended_at')->where('starts_at', '<=', now())->where('ends_at', '>', now())->get()); if ($p['owner']) return ['p' => $p];
        $d = PersonAccessPage::page($id); $names = DB::table('t_users')->pluck('display_name', 'id');
        $why = []; foreach (DB::table('mo_user_perms')->where('user_id', $id)->get(['perm_code', 'effect', 'reason', 'until', 'updated_by', 'updated_at']) as $x) $why[$x->perm_code] = ['on' => $x->effect === 'GRANTED', 'reason' => (string) $x->reason, 'until' => $x->until ? substr((string) $x->until, 0, 10) : null, 'by' => $names[$x->updated_by] ?? null, 'at' => substr((string) $x->updated_at, 0, 10)];
        $src = []; $acc = (int) ($u->fk_id_account ?? 0);
        if ($acc) { foreach (DB::table('t_branches')->where(fn ($w) => $w->where('fk_id_owner', $acc)->orWhere('fk_id_seller', $acc))->get(['id', 'fk_id_owner']) as $s) $src[$s->id] = (int) $s->fk_id_owner === $acc ? 'owner of this shop' : 'sells on this shop';
            foreach (DB::table('t_account_branches')->where('fk_id_account', $acc)->whereIn('fk_id_branch', $p['assigned'] ?: [0])->get(['fk_id_branch', 'd_from', 'd_to']) as $s) $src[$s->fk_id_branch] ??= 'shop assignment' . ($s->d_from ? ' from ' . substr((string) $s->d_from, 0, 10) : ''); }
        return ['p' => $p, 'companies' => $d['companies'], 'banks' => $d['banks'], 'banks_all' => $d['banks_all'], 'partners' => $d['partners'], 'partners_all' => $d['partners_all'], 'stock_owners' => $d['stock_owners'], 'stock_owners_all' => $d['stock_owners_all'], 'options' => $d['options'],
            'see' => $d['card']['see'] ?? [], 'approvals' => $d['card']['approvals'] ?? [], 'ticks' => $d['card']['ticks'] ?? [], 'may_reveal' => (bool) ($d['card']['may_reveal'] ?? false), 'two_step' => (bool) ($d['card']['two_step'] ?? false), 'shop_from' => (object) $src, 'why' => (object) $why,
            'outside_list' => self::outsideList($id), 'changes' => self::changes($id), 'grants' => AccessGrants::forPerson($id)['grants'], 'use' => ['last' => (object) ($w = RightUse::of($id))['last'], 'known' => $w['known'], 'since' => $w['since'], 'ready' => $w['ready']], 'left' => self::left($id)];
    }

    // ---------- save ----------

    /** Everything a save can touch, as it is now – the "before" and "after" of each change. */
    private static function snapshot(int $id): array
    {
        $u = DB::table('t_users')->where('id', $id)->first() ?? throw new \InvalidArgumentException('Person not found.');
        $sc = []; foreach (DB::table('mo_user_scopes')->where('user_id', $id)->orderBy('kind')->orderBy('ref_id')->get(['kind', 'ref_id']) as $s) $sc[$s->kind][] = (int) $s->ref_id;
        $pm = []; foreach (DB::table('mo_user_perms')->where('user_id', $id)->orderBy('perm_code')->get(['perm_code', 'effect', 'until']) as $x) $pm[$x->perm_code] = $x->effect . ($x->until ? '|' . substr((string) $x->until, 0, 10) : '');
        return ['user' => ['role_code' => $u->role_code, 'custom_role' => $u->custom_role, 'f_active' => (int) $u->f_active, 'view_only' => (int) ($u->view_only ?? 0), 'access_until' => $u->access_until ? substr((string) $u->access_until, 0, 10) : null, 'approve_limit' => $u->approve_limit !== null ? (float) $u->approve_limit : null,
                'may_reveal' => (int) ($u->may_reveal ?? 0), 'outside' => $u->outside === null ? null : (int) $u->outside, 'stopped' => $u->access_stopped_at ? 1 : 0],
            'perms' => $pm, 'scopes' => $sc, 'options' => DB::table('mo_user_options')->where('user_id', $id)->orderBy('opt')->pluck('value', 'opt')->all(), 'hide' => DB::table('mo_user_hide')->where('user_id', $id)->orderBy('hide_key')->pluck('hide_key')->all(),
            'look' => ShopLevel::look($u), 'jobs' => CompanyJobs::of($id)];
    }

    public static function stamp(int $id): string { return substr(md5((string) json_encode(self::snapshot($id))), 0, 12); }

    /**
     * One Save for one or many people. Either all of it is written or nothing.
     * Returns ['need' => …] when something high-risk waits for the second yes (nothing is written then).
     */
    public static function save(array $changes, object $by, ?string $token = null): array
    {
        $ask = []; $done = []; $ids = array_map(fn ($c) => (int) ($c['id'] ?? 0), $changes);
        if (count($ids) !== count(array_unique($ids))) throw new \InvalidArgumentException('The same person stands twice in this save.');
        try {
            DB::transaction(function () use ($changes, $by, $token, &$ask, &$done) {
                foreach ($changes as $c) {
                    $id = (int) $c['id']; $u = DB::table('t_users')->where('id', $id)->lockForUpdate()->first() ?? throw new \InvalidArgumentException('Person not found.'); $name = self::name($u);
                    if (self::owner($u)) throw new \InvalidArgumentException('An Owner may do everything, always – there is nothing to set.');
                    if ($id === (int) $by->id) throw new \InvalidArgumentException('Nobody changes his own access – another Owner does.');
                    $before = self::snapshot($id);
                    if (! empty($c['stamp']) && $c['stamp'] !== self::stamp($id)) { $l = DB::table('mo_access_changes')->where('user_id', $id)->orderByDesc('id')->first(); throw new AccessMoved("$name was changed by " . (($l ? DB::table('t_users')->where('id', $l->by_user_id)->value('display_name') : null) ?: 'somebody else') . ' while this page was open. Nothing was saved. Look at the new state and change it again.'); }
                    $risk = AccessCards::risky($id, array_intersect_key($c, array_flip(['role', 'ticks', 'approvals', 'may_reveal', 'view_only', 'approve_limit']))); $was = array_column(Duties::conflicts($u), 'text'); $had = self::own($u);
                    if (! empty($c['may_reveal']) && ! SecretLock::realOwner($by)) throw new \InvalidArgumentException('Only the Owner himself decides who may open secrets.');
                    self::write($id, $c, $by); Perm::flush();
                    $u2 = DB::table('t_users')->where('id', $id)->first(); $now = self::own($u2);
                    foreach (Duties::conflicts($u2) as $d) if (! in_array($d['text'], $was, true)) $risk[] = ucfirst($d['text']) . ' – one person on both sides';
                    foreach (AccessCards::RISKY_AREAS as $a => $label) if (self::levelOf($now, $a)[0] === 3 && self::levelOf($had, $a)[0] < 3) $risk[] = $label . ': may do and decide everything there';
                    foreach (['admin.users', 'admin.owner', 'connect.connections', 'money.approve', 'buying.PAY', 'people.personal_data'] as $x) if (! empty($now[$x]) && empty($had[$x])) $risk[] = 'May: ' . self::functions()[$x][1];
                    foreach ((array) ($c['jobs'] ?? []) as $e => $j) if ($j && in_array($j, AccessCards::RISKY_ROLES, true) && ($before['jobs'][$e] ?? '') !== $j) $risk[] = 'The job ' . (Perm::roles()[$j]['label'] ?? $j) . ' in ' . (DB::table('t_enterprise')->where('id', (int) $e)->value('ent_name') ?: 'another company') . ' – with everything this job may do';
                    foreach (array_unique($risk) as $x) $ask[] = $name . ': ' . $x;
                    $after = self::snapshot($id); if ($after == $before) continue;
                    $done[] = ['id' => $id, 'name' => $name, 'words' => $w = self::words($before, $after), 'change' => self::keep($id, $by, 'SAVE', $w, $before, $after), 'active' => (bool) $u2->f_active];
                }
                if ($ask && Settings::get('RISK_CONFIRM', 0, 'ON') !== 'OFF' && ! hash_equals(AccessCards::riskToken($by, 0, $ask), (string) $token)) throw new AccessAsk('ask');
                if ($ask) Audit::log('t_users', $done[0]['id'] ?? 0, 'UPDATE', ['high_risk_given' => [null, mb_substr(implode('; ', $ask), 0, 900)]], 'High-risk access confirmed twice');
            });
        } catch (AccessAsk $e) { Perm::flush(); Hide::flush(); return ['need' => 'RISK_CONFIRM', 'who' => count($changes) === 1 ? (string) strtok($ask[0], ':') : count($changes) . ' people', 'items' => array_values(array_unique($ask)), 'token' => AccessCards::riskToken($by, 0, $ask), 'message' => 'High-risk access – please check before giving it.']; }
        catch (\Throwable $e) { Perm::flush(); Hide::flush(); throw $e; }
        foreach ($done as $x) if ($x['active']) Notify::push($x['id'], 'ACCESS', 'Your access was changed by ' . self::name($by) . ': ' . mb_substr(implode(' · ', $x['words']), 0, 380), '#/me');
        $n = count($done);
        return ['ok' => true, 'n' => $n, 'undo' => array_column($done, 'change'), 'message' => ! $n ? 'Nothing was different – nothing to save.' : ($n === 1 ? $done[0]['name'] . ': saved. ' . count($done[0]['words']) . ' change' . (count($done[0]['words']) === 1 ? '' : 's') . '.' : "Saved for $n people.")];
    }

    private static function write(int $id, array $c, object $by): void
    {
        $card = []; foreach (['role', 'ticks', 'see', 'approvals'] as $k) if (! empty($c[$k])) $card[$k] = $c[$k];
        foreach (['until', 'approve_limit', 'view_only', 'may_reveal'] as $k) if (array_key_exists($k, $c)) $card[$k] = $c[$k];
        if ($card) AccessCards::save($id, $card, $by);
        $known = self::functions(); $u = DB::table('t_users')->where('id', $id)->first();
        $cur = ! empty($c['rights']) ? self::own($u) : [];
        foreach ((array) ($c['rights'] ?? []) as $code => $on) { $code = (string) $code; if (! isset($known[$code])) throw new \InvalidArgumentException('This right does not exist.'); if (($cur[$code] ?? false) === (bool) $on) continue;
            Perm::setUser($id, $code, Perm::rolesCan($u, $code) === (bool) $on ? null : ($on ? 'GRANTED' : 'REVOKED'), 'People and access: ' . ($on ? 'given' : 'taken away'), null, (int) $by->id); }
        foreach ((array) ($c['scopes'] ?? []) as $kind => $ids) {
            if (! in_array($kind, ['COMPANY', 'SHOP', 'BANK', 'PARTNER', 'STOCK_OWNER'], true)) throw new \InvalidArgumentException('Unknown list.');
            $ids = array_values(array_unique(array_map('intval', (array) $ids)));
            if ($kind === 'COMPANY') $ids = array_values(array_diff($ids, [(int) $u->fk_id_ent]));      // his own company is always his
            if ($kind === 'SHOP') $ids = array_values(array_diff($ids, ShopAssignments::shopsOfUser($u)));      // these come from his assignment and stay there
            Perm::setScope($id, $kind, $kind === 'STOCK_OWNER' ? $ids : array_values(array_filter($ids)), (int) $by->id);
        }
        if (array_key_exists('look', $c)) ShopLevel::set($id, (array) $c['look'], (int) $by->id);
        if (array_key_exists('jobs', $c)) {      // another job in another company: the company is opened for him with it; back to the main job = the line goes
            $jobs = array_filter((array) $c['jobs']) + array_diff_key(CompanyJobs::of($id), (array) $c['jobs']); $own = (int) $u->fk_id_ent; if (isset($jobs[$own])) throw new \InvalidArgumentException('In his own company the main job counts. Change the job itself.');
            $has = DB::table('mo_user_scopes')->where('user_id', $id)->where('kind', 'COMPANY')->pluck('ref_id')->map(fn ($x) => (int) $x)->all(); $add = array_diff(array_map('intval', array_keys($jobs)), $has);
            if (isset($c['scopes']['COMPANY'])) $jobs = array_intersect_key($jobs, array_flip($has)); elseif ($add) Perm::setScope($id, 'COMPANY', array_values(array_merge($has, $add)), (int) $by->id);
            CompanyJobs::set($id, $jobs, (int) $by->id);
        } elseif (isset($c['scopes']['COMPANY']) && ($j = CompanyJobs::of($id)) && ($k = array_intersect_key($j, array_flip(array_map('intval', $c['scopes']['COMPANY'])))) !== $j) CompanyJobs::set($id, $k, (int) $by->id);      // a company taken away: its job goes with it
        foreach ((array) ($c['options'] ?? []) as $k => $v) PersonAccessPage::setOption($id, (string) $k, (string) $v, $by);
        if (array_key_exists('outside', $c)) DB::table('t_users')->where('id', $id)->update(['outside' => $c['outside'] ? 1 : 0]);
    }

    private static function keep(int $id, object $by, string $kind, array $words, array $before, array $after): int
    {
        return (int) DB::table('mo_access_changes')->insertGetId(['user_id' => $id, 'by_user_id' => (int) $by->id, 'kind' => $kind, 'words_json' => json_encode($words, JSON_UNESCAPED_UNICODE), 'before_json' => json_encode($before), 'after_json' => json_encode($after), 'created_at' => now()]);
    }

    /** One press on a line of "Needs a look" or "What this person needs" – each goes through the same save, so it stands in the history and can be taken back. */
    public static function act(string $what, int $id, string $x, object $by, ?string $token = null): array
    {
        $fns = self::functions(); $one = fn (array $c) => self::save([['id' => $id] + $c], $by, $token);
        switch ($what) {
            case 'cut': $b = []; foreach (explode(',', $x) as $k) $b = array_merge($b, Duties::PAIRS[$k][1] ?? throw new \InvalidArgumentException('Unknown.')); return $one(['rights' => array_fill_keys(array_values(array_filter($b, fn ($c) => isset($fns[$c]))), false)]);
            case 'area': if (! isset(self::AREA_NAMES[$x])) throw new \InvalidArgumentException('Unknown area.'); return $one(['rights' => array_map(fn () => false, array_filter($fns, fn ($f) => $f[0] === $x))]);
            case 'set': if (! isset($fns[$x])) throw new \InvalidArgumentException('This right does not exist.'); return $one(['rights' => [$x => true]]);
            case 'end': if (! preg_match('/^\d{4}-\d\d-\d\d$/', $x)) throw new \InvalidArgumentException('Choose the day.'); return $one(['until' => $x]);
            case 'only': return $one(['view_only' => true]);
            case 'stop': return self::stop([$id], $by);
            case 'menu': $see = array_column(AccessCards::AREAS, 2); $codes = array_values(array_filter(explode(',', $x))); foreach ($codes as $c) if (! Perm::known($c) || (! str_starts_with($c, 'menu:') && ! in_array($c, $see, true))) throw new \InvalidArgumentException('This screen does not exist.');
                return DB::transaction(function () use ($id, $codes, $by) { $u = DB::table('t_users')->where('id', $id)->lockForUpdate()->first(); if (! $codes || ! $u || self::owner($u) || $id === (int) $by->id) throw new \InvalidArgumentException('Nothing to give here.'); $a = self::snapshot($id); foreach ($codes as $c) Perm::setUser($id, $c, 'GRANTED', 'Needed for a task', null, (int) $by->id); Perm::flush(); $b = self::snapshot($id);
                    $w = [implode(', ', array_map(fn ($c) => Perm::label($c), $codes)) . ': given']; Notify::push($id, 'ACCESS', 'Your access was changed by ' . self::name($by) . ': ' . $w[0], '#/me'); return ['ok' => true, 'undo' => [self::keep($id, $by, 'SAVE', $w, $a, $b)], 'message' => self::name($u) . ' has the screen now.']; });
            case 'give': $r = []; foreach (array_filter(explode(',', $x)) as $c) $r = AccessGrants::give($by, $id, 'RIGHT', $c, null, 24, 'Needed for the work') + ['ok' => true]; return $r ?: throw new \InvalidArgumentException('Nothing to give here.');
            case 'req': $day = $x === 'day'; if (! in_array($x, ['day', 'good', 'no'], true)) throw new \InvalidArgumentException('Unknown.'); $q = DB::table('mo_access_requests')->where('id', $id)->first() ?? throw new \InvalidArgumentException('This request is gone.');
                if ($x === 'good' && isset($fns[$q->perm_code])) { $r = self::save([['id' => (int) $q->user_id, 'rights' => [$q->perm_code => true]]], $by, $token); if (isset($r['need'])) return $r; }
                Perm::decide($id, $x !== 'no', $x === 'no' ? 'Not needed for this work' : null, null, $by, $day ? 24.0 : null); return ['ok' => true, 'message' => $x === 'no' ? 'Answered: no. The person sees it.' : 'Given' . ($day ? ' for 1 day.' : '.')];
        }
        throw new \InvalidArgumentException('Unknown.');
    }

    // ---------- in words ----------

    private static function onOf(array $s): array
    {
        $u = (object) ['id' => 0, 'role_code' => $s['user']['role_code'], 'custom_role' => $s['user']['custom_role']]; $p = [];
        foreach ($s['perms'] as $c => $e) { [$ef, $un] = array_pad(explode('|', $e), 2, null); if (! $un || $un >= date('Y-m-d')) $p[$c] = $ef; }
        return self::own($u, $p);
    }

    public static function words(array $a, array $b): array
    {
        $r = []; $roles = Perm::roles(); $rl = fn (array $s) => (string) ($roles[$s['user']['custom_role'] ?: $s['user']['role_code']]['label'] ?? $s['user']['role_code']); $yes = fn ($v) => $v ? 'on' : 'off';
        if ($rl($a) !== $rl($b)) $r[] = 'Job: ' . $rl($a) . ' → ' . $rl($b);
        $x = self::onOf($a); $y = self::onOf($b); $fns = self::functions();
        foreach (self::AREA_NAMES as $k => [$name]) {
            $d = array_keys(array_filter($fns, fn ($f, $c) => $f[0] === $k && $x[$c] !== $y[$c], ARRAY_FILTER_USE_BOTH)); if (! $d) continue; [$l1] = self::levelOf($x, $k); [$l2, $p2] = self::levelOf($y, $k);
            if ($l1 !== $l2 && ! $p2) { $r[] = "$name: " . self::LEVELS[$l1] . ' → ' . self::LEVELS[$l2]; continue; }
            foreach ([true, false] as $on) { $g = array_values(array_filter($d, fn ($c) => $y[$c] === $on)); if ($g) $r[] = "$name, " . ($on ? 'given' : 'taken away') . ': ' . implode(', ', array_map(fn ($c) => $fns[$c][1], array_slice($g, 0, 4))) . (count($g) > 4 ? ' and ' . (count($g) - 4) . ' more' : ''); }
        }
        foreach (array_unique(array_merge(array_keys($a['perms']), array_keys($b['perms']))) as $c) { if (isset($fns[$c]) || ($a['perms'][$c] ?? '') === ($b['perms'][$c] ?? '')) continue; $other[str_starts_with($c, 'approval.skip:') ? 'skip' : 'form'][] = $c; }
        if (! empty($other['skip'])) $r[] = 'What waits for the Owner: ' . count($other['skip']) . ' changed'; if (! empty($other['form'])) $r[] = 'Lists and forms: ' . count($other['form']) . ' right(s) changed';
        $names = ['COMPANY' => ['Companies', 't_enterprise', 'ent_name'], 'SHOP' => ['Shops', 't_branches', 'shop_name'], 'BANK' => ['Bank accounts', 'fin_bank_accounts', 'account_label'], 'PARTNER' => ['Partners', 't_account', 'first_name'], 'STOCK_OWNER' => ['Whose stock', 't_account', 'first_name']];
        foreach ($names as $k => [$label, $t, $col]) { $p = $a['scopes'][$k] ?? []; $q = $b['scopes'][$k] ?? []; if ($p === $q) continue; $nm = DB::table($t)->whereIn('id', array_merge($p, $q) ?: [0])->pluck($col, 'id'); $ls = fn ($i) => implode(', ', array_map(fn ($z) => (string) ($nm[$z] ?? '#' . $z), array_slice($i, 0, 5))) . (count($i) > 5 ? ' +' . (count($i) - 5) : '');
            $plus = array_values(array_diff($q, $p)); $minus = array_values(array_diff($p, $q)); $r[] = $label . ': ' . (! $q ? 'back to what the job gives' : trim(($plus ? 'added ' . $ls($plus) : '') . ($plus && $minus ? '; ' : '') . ($minus ? 'removed ' . $ls($minus) : ''))); }
        if (($p = $a['look'] ?? []) !== ($q = $b['look'] ?? [])) { $nm = DB::table('t_branches')->whereIn('id', array_merge($p, $q) ?: [0])->pluck('shop_name', 'id'); $ls = fn ($i) => implode(', ', array_map(fn ($z) => (string) ($nm[$z] ?? '#' . $z), array_slice(array_values($i), 0, 5))) . (count($i) > 5 ? ' +' . (count($i) - 5) : ''); if ($x = array_diff($q, $p)) $r[] = 'Only looks at: ' . $ls($x); if ($x = array_diff($p, $q)) $r[] = 'Works again at: ' . $ls($x); }
        $j1 = $a['jobs'] ?? []; $j2 = $b['jobs'] ?? []; foreach (array_unique(array_merge(array_keys($j1), array_keys($j2))) as $e) if (($j1[$e] ?? '') !== ($j2[$e] ?? '')) $r[] = 'Job in ' . (DB::table('t_enterprise')->where('id', $e)->value('ent_name') ?: 'company ' . $e) . ': ' . (empty($j2[$e]) ? 'the main job' : (string) ($roles[$j2[$e]]['label'] ?? $j2[$e]));
        $u1 = $a['user']; $u2 = $b['user'];
        if ($u1['view_only'] !== $u2['view_only']) $r[] = 'Look only: ' . $yes($u2['view_only']);
        if ($u1['access_until'] !== $u2['access_until']) $r[] = 'Ends on: ' . ($u2['access_until'] ?: 'no end');
        if ($u1['approve_limit'] !== $u2['approve_limit']) $r[] = 'Approves up to: ' . ($u2['approve_limit'] === null ? 'the limit of the job' : '£' . number_format($u2['approve_limit']));
        if ($u1['may_reveal'] !== $u2['may_reveal']) $r[] = 'May open secrets: ' . $yes($u2['may_reveal']);
        if ((int) $u1['outside'] !== (int) $u2['outside']) $r[] = $u2['outside'] ? 'Is a person from outside' : 'Belongs to our team';
        if ($u1['f_active'] !== $u2['f_active'] || $u1['stopped'] !== $u2['stopped']) $r[] = $u2['f_active'] && ! $u2['stopped'] ? 'Login: open again' : 'Login: stopped';
        foreach (['bank.balance' => 'Bank balances', 'bank.txn' => 'Bank lines'] as $k => $l) if (($a['options'][$k] ?? null) !== ($b['options'][$k] ?? null)) $r[] = $l . ': ' . ($k === 'bank.balance' ? $yes(($b['options'][$k] ?? '1') === '1') : ($b['options'][$k] ?? 'all'));
        foreach (array_merge(array_map(fn ($h) => [$h, 0], array_diff($b['hide'], $a['hide'])), array_map(fn ($h) => [$h, 1], array_diff($a['hide'], $b['hide']))) as [$h, $see]) $r[] = (Hide::KEYS[$h] ?? 'Marketplace ' . (DB::table('cat_marketplaces')->where('id', (int) substr($h, 3))->value('marketplace_short') ?: $h)) . ': ' . ($see ? 'seen' : 'hidden');
        return $r ?: ['Changed'];
    }

    // ---------- history and undo ----------

    public static function changes(int $id, int $n = 60): array
    {
        $names = DB::table('t_users')->pluck('display_name', 'id');
        return DB::table('mo_access_changes')->where('user_id', $id)->orderByDesc('id')->limit($n)->get()->map(fn ($c) => ['id' => (int) $c->id, 'at' => PersonActivity::when((string) $c->created_at), 'by' => (string) ($names[$c->by_user_id] ?? ''), 'words' => json_decode((string) $c->words_json, true) ?: [],
            'undone' => $c->undone_at ? PersonActivity::when((string) $c->undone_at) . ' by ' . ($names[$c->undone_by] ?? '') : null, 'can_undo' => ! $c->undone_at])->all();
    }

    /** Take one save back, also weeks later: only what is still as that save left it goes back; what was changed again since stays. */
    public static function undo(int $changeId, object $by): array
    {
        return DB::transaction(function () use ($changeId, $by) {
            $c = DB::table('mo_access_changes')->where('id', $changeId)->lockForUpdate()->first() ?? throw new \InvalidArgumentException('This change is not found.');
            if ($c->undone_at) throw new \InvalidArgumentException('This was already taken back.');
            $id = (int) $c->user_id; if ($id === (int) $by->id) throw new \InvalidArgumentException('Nobody changes his own access – another Owner does.');
            $u = DB::table('t_users')->where('id', $id)->lockForUpdate()->first(); if (! $u || self::owner($u)) throw new \InvalidArgumentException('This person is an Owner now – nothing to take back.');
            $a = json_decode((string) $c->before_json, true); $b = json_decode((string) $c->after_json, true); $now = self::snapshot($id); $kept = 0; $upd = [];
            foreach ($a['user'] as $k => $v) { if ($v === $b['user'][$k]) continue; if ($now['user'][$k] != $b['user'][$k]) { $kept++; continue; }
                if ($k === 'stopped') $upd += $v ? [] : ['access_stopped_at' => null, 'access_approved_at' => now(), 'access_approved_by' => (int) $by->id]; else $upd[$k] = $v; }
            if ($upd) DB::table('t_users')->where('id', $id)->update($upd);
            foreach (array_unique(array_merge(array_keys($a['perms']), array_keys($b['perms']))) as $code) { $x = $a['perms'][$code] ?? null; $y = $b['perms'][$code] ?? null; if ($x === $y) continue; if (($now['perms'][$code] ?? null) !== $y) { $kept++; continue; }
                [$ef, $un] = array_pad(explode('|', (string) $x), 2, null); Perm::setUser($id, $code, $x === null ? null : $ef, 'Taken back: change of ' . substr((string) $c->created_at, 0, 16), $un, (int) $by->id); }
            foreach (array_unique(array_merge(array_keys($a['scopes']), array_keys($b['scopes']))) as $k) { $x = $a['scopes'][$k] ?? []; $y = $b['scopes'][$k] ?? []; if ($x === $y) continue; if (($now['scopes'][$k] ?? []) !== $y) { $kept++; continue; } Perm::setScope($id, $k, $x, (int) $by->id); }
            foreach (array_unique(array_merge(array_keys($a['options']), array_keys($b['options']))) as $k) { $x = $a['options'][$k] ?? null; $y = $b['options'][$k] ?? null; if ($x === $y) continue; if (($now['options'][$k] ?? null) !== $y) { $kept++; continue; }
                $x === null ? DB::table('mo_user_options')->where(['user_id' => $id, 'opt' => $k])->delete() : DB::table('mo_user_options')->updateOrInsert(['user_id' => $id, 'opt' => $k], ['value' => $x, 'updated_by' => (int) $by->id, 'updated_at' => now()]); }
            if (($x = $a['look'] ?? []) !== ($y = $b['look'] ?? [])) { if ($now['look'] === $y) ShopLevel::set($id, $x, (int) $by->id); else $kept++; }
            $jobs = $now['jobs']; foreach (array_unique(array_merge(array_keys($a['jobs'] ?? []), array_keys($b['jobs'] ?? []))) as $e) { $x = $a['jobs'][$e] ?? null; $y = $b['jobs'][$e] ?? null; if ($x === $y) continue; if (($now['jobs'][$e] ?? null) !== $y) { $kept++; continue; } $jobs[$e] = $x; } if (array_filter($jobs) !== $now['jobs']) CompanyJobs::set($id, array_filter($jobs), (int) $by->id);
            $see = []; foreach (array_diff($b['hide'], $a['hide']) as $h) if (in_array($h, $now['hide'], true)) $see[$h] = true; foreach (array_diff($a['hide'], $b['hide']) as $h) if (! in_array($h, $now['hide'], true)) $see[$h] = false; if ($see) Hide::save($id, $see, (int) $by->id);
            Perm::flush(); Hide::flush(); $after = self::snapshot($id);
            if ($after == $now) throw new \InvalidArgumentException('Everything in it was changed again since – there is nothing left to take back.');
            $w = self::words($now, $after); DB::table('mo_access_changes')->where('id', $changeId)->update(['undone_at' => now(), 'undone_by' => (int) $by->id]);
            self::keep($id, $by, 'UNDO', $w, $now, $after); Audit::log('t_users', $id, 'UPDATE', ['access' => [null, mb_substr(implode(' · ', $w), 0, 500)]], 'Access change of ' . substr((string) $c->created_at, 0, 16) . ' taken back');
            if ((int) DB::table('t_users')->where('id', $id)->value('f_active')) Notify::push($id, 'ACCESS', 'A change of your access was taken back: ' . mb_substr(implode(' · ', $w), 0, 380), '#/me');
            return ['ok' => true, 'message' => self::name($u) . ': taken back.' . ($kept ? " $kept thing(s) were changed again since and stay as they are." : '')];
        });
    }

    // ---------- stop, open again, new person, outside the tool ----------

    /** Stop: out everywhere now, cannot sign in. His records, his work and his history stay. */
    public static function stop(array $ids, object $by): array
    {
        $n = 0; $ch = []; $names = [];
        DB::transaction(function () use ($ids, $by, &$n, &$ch, &$names) {
            foreach (array_unique(array_map('intval', $ids)) as $id) {
                $u = DB::table('t_users')->where('id', $id)->lockForUpdate()->first(); if (! $u || self::owner($u)) throw new \InvalidArgumentException('An Owner login is never stopped here.'); if ($id === (int) $by->id) throw new \InvalidArgumentException('You cannot stop yourself.');
                $a = self::snapshot($id); if (! $a['user']['f_active'] && $a['user']['stopped']) continue;
                LoginApproval::stop($id, $by); DB::table('t_users')->where('id', $id)->update(['f_active' => 0]); Perm::flush(); $b = self::snapshot($id);
                $ch[] = self::keep($id, $by, 'STOP', self::words($a, $b), $a, $b); $names[] = self::name($u); $n++;
            }
        });
        return ['ok' => true, 'undo' => $ch, 'message' => ! $n ? 'Was stopped already.' : ($n === 1 ? $names[0] . ' is stopped and signed out everywhere.' : "$n logins are stopped and signed out everywhere.")];
    }

    public static function open(int $id, object $by): array
    {
        $u = DB::table('t_users')->where('id', $id)->first() ?? throw new \InvalidArgumentException('Person not found.'); $a = self::snapshot($id);
        DB::table('t_users')->where('id', $id)->update(['f_active' => 1, 'access_stopped_at' => null, 'access_approved_at' => now(), 'access_approved_by' => (int) $by->id]); Perm::flush(); $b = self::snapshot($id);
        Audit::log('t_users', $id, 'UPDATE', ['login' => ['stopped', 'open']], 'Login opened again', (int) ($u->fk_id_ent ?? 0));
        return ['ok' => true, 'undo' => [self::keep($id, $by, 'OPEN', self::words($a, $b), $a, $b)], 'message' => self::name($u) . ' may sign in again, with the same access as before.'];
    }

    /** A new login with its access in one go; the invitation goes out after all of it is written. */
    public static function create(array $d, object $by, ?string $ip, ?string $token = null): array
    {
        $login = trim((string) $d['login']); $name = trim((string) $d['name']);
        if (DB::table('t_users')->where('login_id', $login)->exists()) throw new \InvalidArgumentException('This e-mail has a login already.');
        $roles = Perm::roles(); $r = $roles[$d['role']] ?? null; if (! $r || $d['role'] === 'OWNER') throw new \InvalidArgumentException('Choose the job.');
        $id = 0; $ask = null;
        try {
            DB::transaction(function () use ($d, $by, $login, $name, $r, $token, &$id, &$ask) {
                $id = (int) DB::table('t_users')->insertGetId(['login_id' => $login, 'display_name' => $name, 'role_code' => $r['like'], 'custom_role' => ! empty($r['system']) ? null : $r['code'], 'fk_id_ent' => (int) $d['company'], 'f_active' => 1, 'outside' => ! empty($d['outside']) ? 1 : 0]);
                Audit::log('t_users', $id, 'INSERT', ['login_id' => [null, $login], 'display_name' => [null, $name], 'role_code' => [null, $d['role']]], 'New login from People and access'); Perm::flush();
                if (! empty($d['like']) && ($x = DB::table('t_users')->where('id', (int) $d['like'])->first()) && ! self::owner($x)) {      // exactly like somebody: his own changes and lists too, never his secrets
                    foreach (DB::table('mo_user_perms')->where('user_id', $x->id)->whereNull('until')->get() as $p) if (Perm::known($p->perm_code)) Perm::setUser($id, $p->perm_code, $p->effect, 'The same as ' . self::name($x), null, (int) $by->id);
                    foreach (['COMPANY', 'BANK', 'PARTNER', 'STOCK_OWNER', 'VENDOR', 'LOCATION'] as $k) if ($l = DB::table('mo_user_scopes')->where('user_id', $x->id)->where('kind', $k)->pluck('ref_id')->all()) Perm::setScope($id, $k, $l, (int) $by->id);
                    foreach (DB::table('mo_user_hide')->where('user_id', $x->id)->pluck('hide_key') as $h) DB::table('mo_user_hide')->insert(['user_id' => $id, 'hide_key' => $h, 'created_by' => (int) $by->id, 'created_at' => now()]);
                    foreach (DB::table('mo_user_options')->where('user_id', $x->id)->pluck('value', 'opt') as $k => $v) DB::table('mo_user_options')->insert(['user_id' => $id, 'opt' => $k, 'value' => $v, 'updated_by' => (int) $by->id, 'updated_at' => now()]);
                    if ($l = ShopLevel::look($x)) ShopLevel::set($id, $l, (int) $by->id); if ($l = array_diff_key(CompanyJobs::of((int) $x->id), [(int) $d['company'] => 1])) CompanyJobs::set($id, $l, (int) $by->id);
                    if (DB::table('mo_user_roles')->where('user_id', $x->id)->exists()) Perm::setExtraRoles($id, Perm::extraRoles((int) $x->id), (int) $by->id); Perm::flush(); Hide::flush();
                }
                $c = ['id' => $id] + array_intersect_key($d, array_flip(['rights', 'scopes', 'look'])) + (! empty($d['until']) ? ['until' => $d['until']] : []) + (! empty($d['view_only']) ? ['view_only' => true] : []);
                /* a new person: the risky powers are asked about the finished state, once */
                self::write($id, $c, $by); Perm::flush(); $u = DB::table('t_users')->where('id', $id)->first(); $on = self::own($u); $risk = in_array($d['role'], AccessCards::RISKY_ROLES, true) ? ['The job ' . $r['label'] . ' – with everything this job may do'] : [];
                foreach (Duties::conflicts($u) as $x) $risk[] = ucfirst($x['text']) . ' – one person on both sides';
                foreach (AccessCards::RISKY_AREAS as $a => $label) if (self::levelOf($on, $a)[0] === 3) $risk[] = $label . ': may do and decide everything there';
                if ($risk && Settings::get('RISK_CONFIRM', 0, 'ON') !== 'OFF' && ! hash_equals($t = AccessCards::riskToken($by, 0, $risk), (string) $token)) { $ask = ['need' => 'RISK_CONFIRM', 'who' => $name, 'items' => $risk, 'token' => $t, 'message' => 'High-risk access – please check before giving it.']; throw new AccessAsk('ask'); }
                $s = self::snapshot($id); self::keep($id, $by, 'NEW', ['New: ' . $r['label'] . (! empty($d['like']) ? ', the same as ' . self::name($x ?? $u) : '')], $s, $s);
            });
        } catch (AccessAsk $e) { Perm::flush(); Hide::flush(); return $ask; }
        catch (\Throwable $e) { Perm::flush(); Hide::flush(); throw $e; }
        $msg = "$name has access as " . $r['label'] . '.'; $inv = [];
        if (! empty($d['invite'])) try { $inv = PasswordReset::byAdmin($id, $by, $ip); $msg .= ' ' . $inv['message']; } catch (\InvalidArgumentException $e) { $msg .= ' The invitation did not go out: ' . $e->getMessage(); }
        return ['ok' => true, 'id' => $id, 'message' => $msg] + array_intersect_key($inv, array_flip(['invite_link', 'minutes', 'to', 'text', 'phone', 'valid', 'email', 'wa_tool', 'account_id']));
    }

    public static function outsideList(int $id): array
    {
        $n = DB::table('t_users')->pluck('display_name', 'id');
        return DB::table('mo_outside_access')->where('user_id', $id)->orderByRaw('back_at IS NOT NULL')->orderByDesc('id')->get()->map(fn ($x) => ['id' => (int) $x->id, 'place' => $x->place, 'may' => (string) $x->may_do, 'since' => $x->since ? substr((string) $x->since, 0, 10) : null, 'by' => (string) ($n[$x->created_by] ?? ''),
            'back' => $x->back_at ? PersonActivity::when((string) $x->back_at) . ' by ' . ($n[$x->back_by] ?? '') : null])->all();
    }

    public static function outsideAdd(int $id, string $place, ?string $may, ?string $since, object $by): array
    {
        if (! DB::table('t_users')->where('id', $id)->exists()) throw new \InvalidArgumentException('Person not found.'); if (trim($place) === '') throw new \InvalidArgumentException('Write where, for example "Amazon, shop name".');
        if (preg_match('/pass(word|wort)?\s*[:=]|\bpin\s*[:=]/i', $place . ' ' . $may)) throw new \InvalidArgumentException('Never write a password here – only where the access is and what it may do.');
        DB::table('mo_outside_access')->insert(['user_id' => $id, 'place' => mb_substr(trim($place), 0, 120), 'may_do' => $may ? mb_substr(trim($may), 0, 190) : null, 'since' => $since ?: date('Y-m-d'), 'created_by' => (int) $by->id, 'created_at' => now()]);
        Audit::log('t_users', $id, 'UPDATE', ['outside_access' => [null, trim($place)]], 'Access outside the tool written down');
        return ['message' => 'Written down.', 'list' => self::outsideList($id)];
    }

    public static function outsideBack(int $rowId, bool $back, object $by): array
    {
        $x = DB::table('mo_outside_access')->where('id', $rowId)->first() ?? throw new \InvalidArgumentException('Not found.');
        DB::table('mo_outside_access')->where('id', $rowId)->update($back ? ['back_at' => now(), 'back_by' => (int) $by->id] : ['back_at' => null, 'back_by' => null]);
        Audit::log('t_users', (int) $x->user_id, 'UPDATE', ['outside_access' => $back ? [$x->place, 'taken back'] : ['taken back', $x->place]], 'Access outside the tool');
        return ['message' => $back ? $x->place . ': taken back.' : $x->place . ' is on the list again.', 'list' => self::outsideList((int) $x->user_id)];
    }
}
