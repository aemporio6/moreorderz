<?php

namespace App\Http\Controllers;

use App\Services\Context;
use App\Services\RecordService;
use App\Services\Registry;
use App\Services\Rights;
use App\Services\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** JSON for the screen: boot data (user, companies, menu, Create list), forms, lists, records. */
class AppController extends Controller
{
    /** MR-0089: /r/<n> opens the record n of "search everything" (the record page checks the person's rights). */
    public function shortLink(int $n)
    {
        $url = (string) DB::table('sys_search_index')->where('id', $n)->value('url');
        return redirect('/' . (preg_match('~^#/[\w\-/?=&.]+$~', $url) ? $url : '#/home'));
    }

    /** The short link of a record page (#/rec/<form>/<id>, #/inventory/<id>, #/po/<id>): made in the search index when it is not there yet. */
    public function shortLinkOf(\Illuminate\Http\Request $r)
    {
        $u = (string) $r->query('url'); $m = null;
        if (preg_match('~^#/rec/([\w-]+)/(\d+)~', $u, $m)) { $form = $m[1]; $id = (int) $m[2]; }
        elseif (preg_match('~^#/(inventory|po|cycle)/(\d+)~', $u, $m)) { $form = \App\Services\RecordService::formOfTable(['inventory' => 't_product_vendors', 'po' => 't_src_po', 'cycle' => 't_src_cycles'][$m[1]]); $id = (int) $m[2]; }
        else return response()->json(['message' => 'This page has no short link.'], 422);
        $t = Registry::table((string) $form); abort_unless($t && \App\Services\Perm::has($r->user(), 'form:' . $form . ':VIEW'), 403);
        $row = DB::table('sys_search_index')->where('entity', $t)->where('entity_id', $id)->first(['id', 'url']);
        if (! $row) { \App\Services\SearchIndex::put((string) $form, $t, $id); $row = DB::table('sys_search_index')->where('entity', $t)->where('entity_id', $id)->first(['id', 'url']); }
        abort_unless($row, 404);
        return ['url' => url('/r/' . $row->id), 'opens' => $row->url];
    }

    public function shell()
    {
        return view('app');
    }

    /** Owner 27-11 08:00 the user guide: map, index, one screen, one form / box, search. */
    public function guide(\Illuminate\Http\Request $r)
    {
        $role = (string) (Auth::user()->role_code ?? 'OWNER'); $G = \App\Services\UserGuide::class;
        $s = (string) $r->query('s', ''); $f = (string) $r->query('form', ''); $q = (string) $r->query('q', '');
        return ['map' => $G::map($role), 'index' => $s === '' && $f === '' && $q === '' ? $G::index($role) : [], 'screen' => $s !== '' ? $G::screen($role, $s) : null,
            'form' => $f !== '' ? $G::form($f) : null, 'results' => $q !== '' ? $G::search($role, $q) : null];
    }

    public function boot()
    {
        $u = Auth::user();
        $role = $u->role_code; $va = \App\Services\Perm::viewing();
        $companies = DB::table('t_enterprise')->where('f_active', 1)->orderBy('id')->get(\Illuminate\Support\Facades\Schema::hasColumn('t_enterprise', 'f_sandbox') ? ['id', 'ent_name as name', 'ent_short as short', 'f_sandbox as practice'] : ['id', 'ent_name as name', 'ent_short as short']);
        if ($role !== 'OWNER') { $mine = \App\Services\Perm::companies($u) ?? [(int) $u->fk_id_ent]; $companies = $companies->whereIn('id', $mine)->values(); }      // Phase 13.1: his own company + the ones ticked for him
        return [
            'fx' => (function () { try { return \App\Services\FxLive::strip(); } catch (\Throwable $e) { return null; } })(),      // owner 27-11 09:33: today's rates, thin strip on the top bar
            'risk' => (function () { try { return \App\Services\RiskMap::map(); } catch (\Throwable $e) { return null; } })(),      // Phase 11.1 risk levels
            'logos' => (function () use ($u) { try { return \App\Services\Logos::boot((int) ($u->fk_id_ent ?: 1)); } catch (\Throwable $e) { return []; } })(),      // owner 27-11 09:26 logo beside every name
            'to_place' => (int) DB::table('mo_intake')->where('fk_id_ent', (int) ($u->fk_id_ent ?: 1))->where('status', 'NEW')->when(! in_array($role, ['OWNER', 'MANAGER'], true), fn ($q) => $q->where('user_id', $u->id))->count(),      // owner 27-11: shared / filed things still to put in their place
            'user' => ['id' => $u->id, 'name' => $u->display_name ?: $u->login_id, 'role' => $va ? $va[0] : $role, 'role_name' => $va ? $va[1] : ($u->custom_role ?: $role), 'no_export' => ! \App\Services\ExportLog::may($u), 'view_only' => \App\Services\ViewOnly::is($u), 'passkeys' => \App\Services\Passkeys::count($u)],
            'view_as' => $va ? $va[1] : null,
            'ent' => Context::ent(), 'all_companies' => Context::all(), 'can_all' => \App\Services\AllCompanies::may($u), 'companies' => $companies, 'tracking' => \App\Services\TrackingLinks::catalogue((int) Context::ent()),      // owner 27-11: every tracking number a link
            'focus' => \App\Services\Focus::summary($u ?? \Illuminate\Support\Facades\Auth::user()),      /* owner 09-12 20:58 */
            'shop_mp' => (function () use ($u) { try { $sc = \App\Services\Perm::shops($u);      /* 13.4: every table with a shop column gets a Marketplace filter – the shop names he may see, each with its marketplace */
                return DB::table('t_branches as b')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->whereIn('b.fk_id_ent', Context::ents() ?: [(int) Context::ent()])->when($sc !== null, fn ($q) => $q->whereIn('b.id', $sc ?: [0]))
                    ->get(['b.shop_name as n', 'b.shop_no as no', DB::raw("COALESCE(NULLIF(m.marketplace_short, ''), m.marketplace_descr, '') as mp")])->filter(fn ($r) => trim((string) $r->n) !== '' && trim((string) $r->mp) !== '')->values(); } catch (\Throwable $e) { return []; } })(),
            'file_look' => \App\Services\Choices::get('FILE_LOOK', (int) Context::ent()) !== 'OFF',      // owner 24-12
            'legal_companies' => DB::table('cat_company_house')->where('f_active', 1)->whereIn('fk_id_ent', [0, (int) Context::ent()])->orderBy('company_name')->limit(300)->get(['id', 'company_name as name']),      // owner 27-11: the companies of the old tool, in the top list too
            'words' => \App\Services\SimpleWords::MAP /* owner 26-11: the one list of easy words */, 'menu' => self::menu($va ? $va[0] : $role), 'menu_groups' => config('menu_help.groups'), 'menu_jobs' => config('menu_help.jobs'), 'why' => \App\Services\Why::table() /* THE BIG PLAN 5.3 */, 'everything' => \App\Services\Perm::has($u, 'menu.everything'),      /* THE BIG PLAN 1.3 */ 'create' => self::createCatalogue($va ? $va[0] : $role),
            'setup_open' => $role === 'OWNER' && \App\Services\SetupWizard::open((int) Context::ent()),
            'landing' => \App\Services\FinanceRoles::landing($u), 'partner_only' => \App\Services\FinanceRoles::locked($u),      // R-FIN-2 each role's first page; a partner account sees its own pages only
            'task_header' => \App\Services\TaskRoles::header($u),      // R-G_CORE-20
            'look' => ($lk = \App\Services\Choices::get('SCREEN_LOOK', (int) Context::ent())) === 'AUTO' ? 'NEW' : $lk,      // owner 24-12 19:39: on every screen, the real tool too
            'access_new' => $acNew = \App\Services\AccessDesk::on((int) Context::ent()), 'access_admin' => $acNew && \App\Services\Perm::has($u, 'admin.permissions') && ! \App\Services\Perm::viewing(),      // owner 26-12: one page for people and access
            'whats_new' => \App\Services\Features::unseen($u),      // MR-1542
            'tasks_open' => DB::table('tasks')->where('owner_user_id', $u->id)->whereNotIn('status', ['DONE', 'APPROVED', 'CANCELLED', 'IN_LINE'])->count(),
            'product_form' => RecordService::formOfTable('t_product_vendors'), 'person_forms' => \Illuminate\Support\Facades\DB::table('sys_registry')->where('table_name', 't_account')->distinct()->pluck('form_key')->all(), 'base_currency' => Settings::get('BASE_CURRENCY', Context::ent(), 'GBP'), 'today' => date('Y-m-d'),
        ];
    }

    /** Menu in the order of the work (sidebar_modules), filtered by role. */
    private static function hasPortal(): bool
    {
        $u = Auth::user(); $acc = (int) ($u->fk_id_account ?? 0); if (! $acc) return false;
        try { return DB::table('t_inv_parties')->where('fk_id_account', $acc)->where('f_portal_access', 1)->where('f_active', 1)->exists(); } catch (\Throwable $e) { return false; }
    }

    public static function menu(string $role): array
    {
        $rows = DB::table('sidebar_modules')->where('e_status', 'ACTIVE')->orderBy('sort_order')->orderBy('id_module')->get();
        if (\App\Services\Choices::get('MENU_NAMES', Context::ent()) === 'SIMPLE') foreach ($rows as $m) $m->module_name = self::simpleName((string) $m->module_name);
        $secs = []; $titles = DB::table('sys_forms')->pluck('title', 'form_key');
        foreach ($rows->whereNull('parent_id') as $s) $secs[$s->id_module] = ['id' => $s->id_module, 'name' => $s->module_name, 'about' => config('menu_help.sections.' . $s->module_name), 'icon' => $s->icon, 'items' => []];
        foreach ($rows->whereNotNull('parent_id') as $m) {
            if (! isset($secs[$m->parent_id]) || ! \App\Services\Perm::has(Auth::user(), 'menu:' . $m->module_key)) continue;
            $rt = self::route($m); $soon = str_starts_with($rt, '#/screen/');
            if (in_array($rt, ['#/my-invoices', '#/my-portal', '#/my-sales'], true) && ($portal ??= (self::hasPortal() ? 'Y' : 'N')) === 'N') continue;
            if (in_array($rt, ['#/tasks?scope=weekly', '#/tasks?scope=dashboard'], true) && Auth::user() && ! \App\Services\TaskLists::boss(Auth::user())) continue;      // recheck 05-12: the weekly report and the task dashboard are a Partner's / Manager's – a VA got a menu line that answered 403      // after the deep audit: a partner's own screens show only to a login that has a partner portal
            $dup = null; foreach ($secs[$m->parent_id]['items'] ?? [] as $di => $have) if ($have['route'] === $rt && ! $soon) { $dup = $di; break; }
            if ($dup !== null) { $secs[$m->parent_id]['items'][$dup]['about'] = trim((string) ($secs[$m->parent_id]['items'][$dup]['about'] ?? '') . ' Also called: ' . $m->module_name . '.'); continue; }      // two menu names for one screen: one line, the other name kept in its help      // R-G_CORE-55: a screen not built yet = a muted "Soon" item, only the Owner sees it
            if ($soon && $role !== 'OWNER') continue;
            $fk = array_values(array_filter(array_map(fn ($f) => trim(explode('(', $f)[0]), preg_split('/[;,\s]+/', (string) $m->forms, -1, PREG_SPLIT_NO_EMPTY)), fn ($k) => Registry::exists($k) && Registry::table($k)));
            $subs = count($fk) > 1 ? array_values(array_map(fn ($k) => ['name' => (string) ($titles[$k] ?? ((Registry::fields($k)[0]['form_title'] ?? '') ?: ucfirst(str_replace('_', ' ', preg_replace('/^t_/', '', $k))))), 'route' => '#/list/' . $k], array_filter($fk, fn ($k) => \App\Services\Perm::has(Auth::user(), "form:$k:VIEW")))) : [];      // owner 26-11: a screen with several lists opens the next window (▸) with them
            $secs[$m->parent_id]['items'][] = ['subs' => $subs, 'id' => $m->id_module, 'no' => $m->screen_no, 'name' => $m->module_name, 'about' => config('menu_help.items.' . $m->module_key), 'route' => $rt, 'soon' => $soon, 'new_form' => self::newForm((string) $m->forms, $titles), 'forms' => array_values(array_filter(array_map(fn ($f) => trim(explode('(', $f)[0]), preg_split('/[;,\s]+/', (string) $m->forms, -1, PREG_SPLIT_NO_EMPTY)), fn ($k) => Registry::exists($k) && Registry::table($k)))];
        }
        return array_values(array_filter($secs, fn ($s) => $s['items']));
    }

    /** "Owner Home (\"Command Center\")" → "Owner Home"; "Partner Home (= My Partner Account)" → "Partner Home". Never empty. */
    public static function simpleName(string $name): string
    {
        $s = trim(preg_replace('/\s*[\(\[][^\)\]]*[\)\]]/u', '', $name)); $s = trim(preg_split('/\s+[–—]\s+|\s+=\s+/u', $s)[0] ?? $s, " \t-–—:·");
        return $s !== '' ? $s : $name;
    }

    private static function roleSees(?string $roles, string $role): bool
    {
        return Rights::sees($roles, $role);
    }

    /** Owner 26-11 22:57: the "+ New …" of a screen = its first create form, marked (C) in the menu row – [key, title] or null. */
    private static function newForm(string $forms, $titles): ?array
    {
        if (! preg_match_all('/([A-Za-z0-9_]+)\s*\(C\)/', $forms, $m)) return null;
        foreach ($m[1] as $k) if (Registry::exists($k) && Registry::table($k)) return [$k, (string) ($titles[$k] ?? (Registry::fields($k)[0]['form_title'] ?? $k))];
        return null;
    }

    /** A menu item opens the list of its first data form; special screens get their own route as they are built. */
    public static function routeOf(object $m): string { return self::route($m); }

    private static function route(object $m): string
    {
        $no = (string) $m->screen_no;
        if ($no === '' && str_starts_with((string) $m->url, '#/')) return (string) $m->url;      /* a row added after the numbered screens carries its own address (Inventory sharing, Data quality, Allocation plan, Task board) */
        if (str_starts_with($no, '1.')) return ['1.0' => '#/today', '1.2' => '#/my-account', '1.3' => '#/home?role=MANAGER', '1.4' => '#/home?role=VA', '1.5' => '#/home?role=WAREHOUSE', '1.6' => '#/home?role=FINANCE', '1.7' => '#/home?role=ACCOUNTANT'][$no] ?? '#/home';      // owner 26-11 21:59: every Home button opens its own page (all were '#/home', so a click on the page you were on did nothing)
        if ($no === '5.8') return '#/not-listed';      /* owner 03-12: Products not listed opens its own screen (per shop, listing tasks, Listing file) – it opened a bare list before */
        if ($no === '8.3') return '#/customers';      /* MR-0072 the customers list (repeat buyers first) with the customer page */
        if ($no === '3.5') return '#/old-entry';      /* R-B_SOURCING-5 / 13 old purchases */
        if ($no === '10.4') return '#/purchase-audit';      /* R-A_SALES-60 … 64 audit runs */
        if ($no === '10.7') return '#/invoices';
        if (in_array($no, ['10.11', '10.12', '10.13', '10.14', '10.15', '10.16', '10.17', '10.18'], true) && $m->url) return (string) $m->url;      /* R-G_CORE-86 Invoicing group */
        if ($no === '10.8') return '#/compliance';      /* R-ACC compliance calendar */      /* R-D-83 / 84 investor documents */
        if ($no === '13.1') return '#/tasks?scope=dashboard';      // R-G_CORE-20 boss-only dashboard
        if ($no === '13.2') return '#/tasks?scope=all';
        if ($no === '13.3') return '#/tasks';
        if ($no === '3.1' || $no === '3.3') return '#/buying';
        if ($no === '6.3') return '#/fulfilment';
        if ($no === '7.1') return '#/orders';
        if (in_array($no, ['7.2', '7.3', '7.5'], true)) return '#/work?tab=' . ['7.2' => 'pick', '7.3' => 'pack', '7.5' => 'handover'][$no];      /* deep audit 04-12: Pick lists, Pack and Courier handover all opened the orders page – each opens its own tab of the Work screen */
        if ($no === '4.3') return '#/work';
        if ($no === '6.2') return '#/sales';
        if ($no === '6.5') return '#/confirm';
        if ($no === '10.6') return '#/va-statements';
        if ($no === '6.7') return '#/ds-orders';
        if ($no === '6.8') return '#/shop-health';
        if ($no === '17.4') return '#/carriers';
        if ($no === '8.1') return '#/returns';
        if ($no === '4.6') return '#/stock';
        if ($no === '4.7') return '#/stock/ledger';
        if ($no === '4.8') return '#/stock/lots';
        if ($no === '4.9') return '#/stock/pool';
        if ($no === '4.12') return '#/stock/counts';
        if ($no === '4.13') return '#/stock/held';
        if ($no === '4.10') return '#/stock/ledger?act=transfer';
        if ($no === '11.3') return '#/waterfall';
        if ($no === '11.2') return '#/list/fin_investor_agreement';      // owner 26-11 21:59: each button its own screen (11.2 / 11.5 / 11.6 all opened the partners page)
        if ($no === '11.5') return '#/my-account';
        if ($no === '11.6') return '#/ledger';
        if (in_array($no, ['11.1', '11.4'], true)) return '#/partners';
        if ($no === '16.1') return '#/reports';
        if ($no === '10.2') return '#/close';
        if ($no === '9.1') return '#/money';
        if ($no === '10.3') return '#/profit';
        if ($no === '6.6') return '#/refunds';
        if ($no === '9.2' || $no === '9.4') return '#/bank';
        if ($no === '9.3') return '#/settlements';
        if ($no === '9.5') return '#/expenses';
        if ($no === '9.6' || $no === '13.4') return '#/approvals';
        if ($no === '9.14') return '#/ledger';
        if ($no === '7.4') return '#/print-queue';
        if ($no === '17.9') return '#/printers';
        if ($no === '17.15') return '#/permissions';
        if ($no === '17.16') return '#/sessions';
        $map = ['4.1' => '#/stock', '10.1' => '#/close', '13.1' => '#/tasks?scope=all', '6.1' => '#/orders', '5.7' => '#/reports/price_log', '15.1' => '#/import', '15.2' => '#/import-history', '7.6' => '#/tracking-upload', '6.9' => '#/calculator', '17.14' => '#/registry', '12.9' => '#/merges', '12.1' => '#/accounts', '15.5' => '#/connections', '6.4' => '#/hubs', '13.6' => '#/messages', '14.2' => '#/drive', '15.3' => '#/drive?tab=watched', '12.7' => '#/subscriptions', '9.11' => '#/loans', '9.12' => '#/budgets', '9.7' => '#/capital-calls', '11.4' => '#/statement-questions'];
        if (isset($map[$no])) return $map[$no];
        if ($no === '9.10') return '#/forecast';
        if ($no === '17.1') return '#/setup';
        if ($no === '9.20') return '#/payroll';      // owner 17-12 17:29: Team pay opens its own screen, not the first of its lists
        if ($no === '4.5') return '#/sku-homes';
        if ($no === '17.17') return '#/audit';
        if ($no === '17.18') return '#/settings';
        if ($no === '17.20') return '#/health';
        foreach (preg_split('/[;,\s]+/', (string) $m->forms, -1, PREG_SPLIT_NO_EMPTY) as $f) {
            $key = trim(explode('(', $f)[0], " `");
            if ($key && Registry::exists($key) && Registry::table($key)) return '#/list/' . $key;
        }
        if (str_starts_with((string) $m->url, '#/') && ! str_starts_with((string) $m->url, '#/screen/')) return (string) $m->url;      /* deep audit 04-12: a numbered line that carries its own address is built (Putaway, Inbound, Stock alerts, Lost parcels, Warehouse mode, Sourcing / Warehouse settings, Gen-1, Sourcing reports showed as "Coming soon") */
        return '#/screen/' . $no;
    }

    /** + Create: every active entry of sys_forms the role may add, grouped by department. New modules appear by themselves. */
    /** A menu name that makes something. */
    public const MAKES = '/^(new|add|create|import|record|book|file|move|transfer|upload|load|request|make|start|receive|raise|send|quick|enter|count|bulk|direct|old purchase|back-?dated)\b/i';

    /** owner 06-12 22:39: what a screen makes goes into + Add / Create too, even when the screen's menu name does not start with "Add": [menu route => [[title, where it opens], …]]. A new screen that makes something adds its line here. */
    public const SCREEN_MAKES = [
        '#/logos' => [['Add a logo (small picture for the text, like an emoji)', '#/logos?add=1'], ['Upload your stamp, logo or signature for every file', '#/logos']],
        '#/shop-month' => [['Add a paper to a shop month file (screenshot, report, bank proof)', '#/shop-month'], ['Set a shop\'s monthly rent and handling', '#/shop-month']],
        '#/google' => [['Make a Google Sheet, Doc or Meet meeting', '#/google']],
        '#/risk-map' => [['Set the risk level of a screen', '#/risk-map']],
    ];

    /** A screen tells which of its buttons make something (owner 07-12 00:33). Only real "make" words, only screens on the person's own menu, kept once per route + label. */
    public function createHarvest(\Illuminate\Http\Request $r)
    {
        $route = mb_substr(trim((string) $r->input('route')), 0, 190); if (! preg_match('~^#/[\w\-/?=&.%]+$~', $route) || preg_match('~[?&](id|q|search)=~', $route)) return ['kept' => 0];
        $route = preg_replace('~/\d+(?=/|$|\?)~', '', $route) ?: $route;      // the screen, not one record of it
        $n = 0; $now = now();
        foreach (array_slice((array) $r->input('items', []), 0, 40) as $i) {
            $label = trim(preg_replace('/\s+/', ' ', (string) ($i['label'] ?? ''))); $label = mb_substr(preg_replace('/^[+\s]+/', '', $label), 0, 120); $label = trim(preg_replace('/\s*[£$€]?\s?-?\d[\d,.]*\s*$/u', '', $label)); $label = preg_replace('/^add the first one$/i', 'Add new', $label);
            if (preg_match('/[?›»▾…]|\bguide\b|\d+\s*\w+\(s\)/iu', $label) || mb_strlen($label) > 40) continue;      // a button holding other words (menus, counters) is not one clean action      // "Book 50.00" is the Book button whatever the amount
            if ($label === '' || mb_strlen($label) < 4 || ! preg_match(self::MAKES, $label) || preg_match('/\b(list|history|report|log)\b/i', $label)) continue;
            $id = preg_match('/^[\w\-]{1,80}$/', (string) ($i['id'] ?? '')) && ! in_array($i['id'], ['pfAdd', 'pfAddMore', 'pfNew', 'pfFresh'], true) ? (string) $i['id'] : null;
            $ex = \Illuminate\Support\Facades\DB::table('sys_create_harvest')->where('route', $route)->where('label', $label)->first(['id']);
            if ($ex) { \Illuminate\Support\Facades\DB::table('sys_create_harvest')->where('id', $ex->id)->update(['last_seen' => $now, 'seen' => \Illuminate\Support\Facades\DB::raw('seen + 1')] + ($id ? ['btn_id' => $id] : [])); continue; }
            \Illuminate\Support\Facades\DB::table('sys_create_harvest')->insert(['route' => $route, 'label' => $label, 'btn_id' => $id, 'screen_name' => mb_substr((string) $r->input('screen', ''), 0, 120) ?: null, 'first_seen' => $now, 'last_seen' => $now]); $n++;
        }
        return ['kept' => $n];
    }

    public static function createCatalogue(string $role): array
    {
        $out = \App\Services\FormStandard::createCatalogue($role);      // owner's form standard (f): built from the registry, every main form appears by itself
        // owner 27-11 01:36: and every menu screen that MAKES something (New …, Add …, Import …, Record …, Book …, Move …) – from the root, so a new module is in Create by itself
        $have = array_map(fn ($x) => mb_strtolower($x['title']), $out);
        if (Auth::user()) foreach (self::menu($role) as $sec) foreach ($sec['items'] as $it) {
            if ($it['soon'] || ! preg_match(self::MAKES, (string) $it['name']) || preg_match('/\b(history|progress|list|report|log)\b/i', (string) $it['name']) || preg_match('~^#/(list|create|new)/~', (string) $it['route']) || ! empty($it['new_form']) || in_array(mb_strtolower((string) $it['name']), $have, true)) continue;
            $out[] = ['key' => 'screen:' . $it['route'], 'title' => (string) $it['name'], 'dept' => (string) $sec['name'], 'quick' => false, 'screen' => (string) $it['route']]; $have[] = mb_strtolower((string) $it['name']);
        }
        if (Auth::user()) { $routes = []; foreach (self::menu($role) as $sec) foreach ($sec['items'] as $it) if (empty($it['soon'])) $routes[(string) $it['route']] = (string) $sec['name'];
            foreach (self::SCREEN_MAKES as $route => $makes) if (isset($routes[$route])) foreach ($makes as [$title, $go]) if (! in_array(mb_strtolower($title), $have, true)) { $out[] = ['key' => 'screen:' . $go . '#' . count($out), 'title' => $title, 'dept' => $routes[$route], 'quick' => false, 'screen' => $go]; $have[] = mb_strtolower($title); } }
        // owner 09-12 23:23 ("+ Add mein cheezein nahi"): a new value for each kind of variation (colour, pack, weight …) and a new kind – from the central list VARIANT_AXIS, so a new kind shows here by itself
        if (($u = Auth::user()) && \App\Services\Perm::has($u, 'stock.variations')) {
            try { foreach (\App\Services\VariationBuilder::axes() as $ax) { $t = 'Variation value – ' . $ax['label']; if (! in_array(mb_strtolower($t), $have, true)) { $out[] = ['key' => 'screen:#/variation-value/' . $ax['axis'], 'title' => $t, 'dept' => 'Inventory', 'quick' => true, 'screen' => '#/variation-value/' . $ax['axis']]; $have[] = mb_strtolower($t); } }
                $out[] = ['key' => 'screen:#/variation-value/AXIS', 'title' => 'Kind of variation (new)', 'dept' => 'Inventory', 'quick' => false, 'screen' => '#/variation-value/AXIS']; } catch (\Throwable $e) { report($e); }
        }
        // owner 07-12 00:33: and every "Add / New / Upload / Book / Import …" button any screen showed – reported by the screen itself the first time it opens (sys_create_harvest). Nothing to remember.
        if (Auth::user() && \Illuminate\Support\Facades\Schema::hasTable('sys_create_harvest')) { $routes = []; foreach (self::menu($role) as $sec) foreach ($sec['items'] as $it) if (empty($it['soon'])) $routes[strtok((string) $it['route'], '?')] = [(string) $sec['name'], (string) $it['name']];
            foreach (\Illuminate\Support\Facades\DB::table('sys_create_harvest')->where('f_active', 1)->orderBy('route')->get() as $h) { if (preg_match('/[?›»▾…]|\bguide\b/iu', $h->label) || mb_strlen($h->label) > 40) continue; $base = strtok($h->route, '?'); $m = $routes[$base] ?? null;
                if (! $m) { foreach ($routes as $rt => $x) if ($rt !== '#/' && str_starts_with($base, $rt . '/')) { $m = $x; break; } } if (! $m) continue;      // only screens on this person's menu
                $title = $h->label . ' – ' . $m[1]; if (in_array(mb_strtolower($title), $have, true)) continue;
                $out[] = ['key' => 'harvest:' . $h->id, 'title' => $title, 'dept' => $m[0], 'quick' => false, 'screen' => $h->route, 'click' => $h->btn_id ?: $h->label]; $have[] = mb_strtolower($title); } }
        return $out;
    }

    /** Live check of one typed field while the person types (R-F_SETUP-35: ISO code "already exists", code formats). */
    public function formLive(\Illuminate\Http\Request $r, string $key)
    {
        Rights::check('VIEW', $key);
        return \App\Services\FormRules::live($key, (string) $r->query('field'), (string) $r->query('value'), (int) $r->query('id') ?: null, array_filter($r->only(['country_id', 'fk_id_country'])));
    }

    /** Job history of a person (R-C-39): newest first, renewal amber within 30 days. */
    public function securityHealth(\Illuminate\Http\Request $r, int $id) { Rights::check('VIEW', 't_account'); return ['rows' => \App\Services\SecurityQuestions::health($id)]; }

    /** Shop assignments of a person (R-C-41). */
    /** Person header: count chips and health (R-C-18). */
    /** R-C-10: the External Contact quick form (roles pills, repeatable rows, company, banks, PayPal, payment terms). */
    /** R-C-30 the shop's Account kit (seller accounts with their health). */
    public function shopKit(\Illuminate\Http\Request $r, int $id) { Rights::check('VIEW', (string) RecordService::formOfTable('t_branches')); try { return \App\Services\ShopKit::kit((int) \App\Services\Context::ent(), $id); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 404); } }

    public function externalList(\Illuminate\Http\Request $r) { Rights::check('VIEW', (string) RecordService::formOfTable('t_account')); return \App\Services\PersonLinks::external((int) \App\Services\Context::ent(), $r->query('role')); }
    public function companyPreview(\Illuminate\Http\Request $r, int $id) { Rights::check('VIEW', (string) RecordService::formOfTable('t_account')); return \App\Services\PersonLinks::companyPreview($id, $r->integer('person') ?: null) ?? response()->json(['message' => 'Company not found.'], 404); }

    /** R-C-1: people / companies filtered by party type and by managed / external, each on its own. */
    public function parties(\Illuminate\Http\Request $r) { Rights::check('VIEW', (string) RecordService::formOfTable('t_account')); try { return ['rows' => \App\Services\Party::find((int) \App\Services\Context::ent(), $r->only(['party_type', 'kind', 'role', 'q']))]; } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    public function externalForm(\Illuminate\Http\Request $r) { Rights::check('ADD', 'external_contact'); return \App\Services\ExternalContact::meta((int) \App\Services\Context::ent()); }
    public function externalSave(\Illuminate\Http\Request $r)
    {
        Rights::check('ADD', 'external_contact');
        try { return \App\Services\ExternalContact::create((int) \App\Services\Context::ent(), $r->all(), (int) \Illuminate\Support\Facades\Auth::id()); }
        catch (\App\Services\ValidationErrors $e) { return response()->json(['status' => 'invalid', 'message' => 'Please fix ' . count($e->errors) . ' thing(s) before saving.', 'errors' => array_map(fn ($m) => [$m], $e->errors)], 422); }
        catch (\App\Services\QuickSaveFailed $e) { return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500); }      /* R-C-9 */
        catch (\App\Services\LookAlikeFound $e) { return response()->json(['message' => $e->getMessage(), 'status' => 'duplicate', 'people' => $e->matches], 409); }      /* R-C-8 */
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }
    public function externalProgress(\Illuminate\Http\Request $r) { Rights::check('ADD', 'external_contact'); return \App\Services\ExternalContact::progress($r->all()); }      /* R-C-11 reads only */
    /** 8.2e web research into a product: search links, read a link (kept, nothing put in), take one part on a press. */
    private function prodForm(): string { return (string) (RecordService::formOfTable('t_product_vendors') ?: 't_product_vendor'); }
    public function webResearch(\Illuminate\Http\Request $r, int $id) { Rights::check('VIEW', $this->prodForm()); try { return \App\Services\WebResearch::page((int) \App\Services\Context::ent(), $id); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 404); } }
    public function webRead(\Illuminate\Http\Request $r, int $id) { Rights::check('VIEW', $this->prodForm()); try { return \App\Services\WebResearch::read((int) \App\Services\Context::ent(), $id, (string) $r->input('url'), $r->user()); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    public function webTake(\Illuminate\Http\Request $r, int $id) { Rights::check('EDIT', $this->prodForm()); try { return \App\Services\WebResearch::take((int) \App\Services\Context::ent(), $id, $r->all(), $r->user()); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    /** 8.2c People & Accounts bar (All · Persons · Companies · Accounts with counts) and a company's own page. Reads only. */
    public function peopleHub(\Illuminate\Http\Request $r) { Rights::check('VIEW', (string) RecordService::formOfTable('t_account')); return \App\Services\ReadCache::remember('peoplehub:' . \App\Services\Context::ent() . ':' . $r->user()->id, 120, fn () => \App\Services\PeopleHub::bar()); }      // recheck 05-12: 2.8 s on live – counted again only after a save
    public function companyHub(\Illuminate\Http\Request $r, int $id) { Rights::check('VIEW', (string) RecordService::formOfTable('cat_company_house')); try { return \App\Services\PeopleHub::company((int) \App\Services\Context::ent(), $id); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 404); } }
    public function personHeader(\Illuminate\Http\Request $r, int $id) { $f = (string) RecordService::formOfTable('t_account'); Rights::check('VIEW', $f); RecordService::get($f, $id);
        $h = \App\Services\PersonHeader::for($id); $hideForms = array_filter(array_map(fn ($t) => RecordService::formOfTable($t), \App\Services\PersonKind::hiddenTables(\App\Services\PersonKind::of($id))));
        $h['chips'] = array_values(array_filter($h['chips'], fn ($c) => ! $c['url'] || ! in_array(explode('?', substr($c['url'], 7))[0], $hideForms, true)));      /* R-C-2 only the tabs of the person's kind */
        return $h + ['can_convert' => \App\Services\Perm::has($r->user(), 'people.convert'), 'kind_code' => ($k = \App\Services\PersonKind::of($id)), 'kind_badge' => \App\Services\PersonKind::BADGE[$k], 'convert_to' => $k === 'E' ? 'M' : 'E', 'convert_text' => \App\Services\PersonKind::CONFIRM[$k === 'E' ? 'M' : 'E'], 'kind_log' => \App\Services\PersonKind::log($id), 'hidden_tables' => \App\Services\PersonKind::hiddenTables($k), 'can_delete' => \App\Services\Perm::has($r->user(), 'admin.accounts'), 'deleted' => ! (int) DB::table('t_account')->where('id', $id)->value('f_active')]; }
    /** R-C-16 People list › Add role to selected. */
    public function peopleRoles() { return ['roles' => array_map(fn ($r) => ['id' => $r['id'], 'name' => $r['name']], \App\Services\ExternalContact::roles((int) \App\Services\Context::ent()))]; }
    public function peopleAddRole(\Illuminate\Http\Request $r) { try { return \App\Services\PersonRoles::addToMany((array) $r->input('ids', []), (int) $r->input('role'), $r->user()); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    /** R-C-2 convert Managed ↔ External (POST), its log, and the sections each kind shows (Settings). */
    public function personConvert(\Illuminate\Http\Request $r, int $id) { try { return \App\Services\PersonKind::convert($id, (string) $r->input('to'), $r->input('note'), $r->user()); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    public function personSections(\Illuminate\Http\Request $r) { \App\Services\Perm::need($r->user(), 'people.convert'); return ['rows' => \App\Services\PersonKind::rows(), 'kinds' => ['ALL' => 'Everyone', 'M' => 'Managed Account only', 'E' => 'External Contact only']]; }
    public function personSectionSet(\Illuminate\Http\Request $r, int $id) { try { return \App\Services\PersonKind::setVisible($id, (string) $r->input('visible_kind'), $r->user()); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    /** R-C-17 where a person is used (reads only); soft delete to the recycle bin (POST) – refused with the list when used; restore. */
    public function personUsed(\Illuminate\Http\Request $r, int $id) { $f = (string) RecordService::formOfTable('t_account'); Rights::check('VIEW', $f); RecordService::get($f, $id); $u = \App\Services\PartyUse::whereUsed($id); return ['used' => array_map(fn ($x, $k) => ['key' => $k, 'label' => $x[0], 'count' => $x[1], 'names' => $x[2]], $u, array_keys($u)), 'text' => \App\Services\PartyUse::text($u)]; }
    public function personDelete(\Illuminate\Http\Request $r, int $id) { try { $x = \App\Services\PartyUse::delete($id, $r->user()); return response()->json($x, $x['deleted'] ? 200 : 409); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    public function personRestore(\Illuminate\Http\Request $r, int $id) { try { return \App\Services\PartyUse::restore($id, $r->user()); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }

    public function personShops(\Illuminate\Http\Request $r, int $id)
    {
        Rights::check('VIEW', 't_account_branch');
        return ['rows' => \App\Services\ShopAssignments::cards($id), 'roles' => \App\Services\ShopAssignments::ROLES, 'can_edit' => \App\Services\Perm::has($r->user(), 'form:t_account_branch:EDIT'),
            'marketplaces' => DB::table('cat_marketplaces')->where('f_active', 1)->orderBy('id')->get(['id', DB::raw("COALESCE(NULLIF(marketplace_short,''), marketplace_descr) as name")]),
            'shops' => DB::table('t_branches')->orderByDesc('f_active')->orderBy('shop_no')->get(['id', 'fk_id_marketplace as mp', 'f_active', DB::raw("TRIM(CONCAT_WS(' ', shop_no, shop_name)) as name")]),      // every shop, inactive ones greyed (R-C-42)
            'linked' => \App\Services\ShopAssignments::linked($id)];
    }
    public function personShopSave(\Illuminate\Http\Request $r, int $id, ?int $aid = null)
    {
        Rights::check($aid ? 'EDIT' : 'ADD', 't_account_branch');
        try { return \App\Services\ShopAssignments::save(['fk_id_account' => $id] + $r->only(['fk_id_branch', 'role_code', 'd_from', 'd_to']), $aid); }
        catch (\App\Services\ValidationErrors $e) { return response()->json(['message' => $e->getMessage(), 'errors' => array_map(fn ($m) => [$m], $e->errors)], 422); }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }
    public function personShopRemove(\Illuminate\Http\Request $r, int $id, int $aid) { Rights::check('EDIT', 't_account_branch'); abort_unless(DB::table('t_account_branches')->where('id', $aid)->where('fk_id_account', $id)->exists(), 404); return \App\Services\ShopAssignments::remove($aid); }

    public function jobs(\Illuminate\Http\Request $r, int $id)
    {
        Rights::check('VIEW', 't_account_job_history');
        $rows = \Illuminate\Support\Facades\DB::table('t_account_job_history as j')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'j.fk_id_marketplace')->leftJoin('t_branches as b', 'b.id', '=', 'j.fk_id_branch')->leftJoin('cat_currency as c', 'c.id', '=', 'j.fk_id_currency')
            ->where('j.fk_id_account', $id)->where('j.f_active', 1)->orderByDesc('j.id')->get(['j.*', 'm.marketplace_short as marketplace', 'b.shop_no', 'b.shop_name', 'c.currency_code']);
        $rd = (int) \App\Services\Choices::get('CONTRACT_RENEWAL_DAYS', (int) Context::ent() ?: null) ?: 30; $soon = date('Y-m-d', strtotime("+$rd days"));      // Settings › Choices
        $ent = (int) \App\Services\Context::ent(); $today = date('Y-m-d');
        $out = $rows->map(fn ($j) => (array) $j + ['renewal_soon' => $j->d_contract_renewal_date && $j->d_contract_renewal_date <= $soon && ! $j->d_end_date, 'running' => ! $j->d_end_date || $j->d_end_date >= $today, 'salary_gbp' => \App\Services\JobPay::salaryGbp($j, $ent, $today)])->all();
        $run = array_filter($out, fn ($j) => $j['running'] && (! $j['d_job_start_date'] || $j['d_job_start_date'] <= $today));
        return ['form' => 't_account_job_history', 'rows' => $out, 'totals' => ['running' => count($run), 'monthly_gbp' => round(array_sum(array_map(fn ($j) => (float) $j['salary_gbp'], $run)), 2)]];
    }

    public function formCalc(\Illuminate\Http\Request $r, string $key) { Rights::check('VIEW', $key); return \App\Services\FormRules::calc($key, (array) $r->input('values', [])); }

    public function form(string $key)
    {
        Rights::check('VIEW', $key);
        $def = Registry::definition($key, Context::role()); $blank = RecordService::blank($key);
        if ($why = \App\Services\Learn::formDefaults($key, $blank)) foreach ($def['sections'] as &$sec) foreach ($sec['fields'] as &$fl) if (isset($why[$fl['name']])) $fl['default_why'] = $why[$fl['name']];      // owner 03-12 19:23: learned defaults
        if (($tb = Registry::table($key))) $def['undo_note'] = ['new' => \App\Services\Undo::never($tb, true), 'edit' => \App\Services\Undo::never($tb, false)];      // THE BIG PLAN 1.6: what cannot be undone says so before
        unset($sec, $fl);
        if (($u = \Illuminate\Support\Facades\Auth::user()) && \App\Services\Hide::of($u)) {      // Phase 9.1: a box switched off is not on his form at all
            $off = array_flip(\App\Services\Mask::hidden($key, $u));
            foreach ($def['sections'] as $i => $sec) $def['sections'][$i]['fields'] = array_values(array_filter($sec['fields'], fn ($fl) => ! isset($off[$fl['col'] ?? $fl['name']])));
            $blank = array_diff_key($blank, $off);
        }
        return $def + ['blank' => $blank];
    }

    /** Options of a dropdown: narrowed by what is typed (q) and by the fields it follows (parent[field]=value); with the person's last used values. */
    public function options(Request $r, string $key, string $field)
    {
        Rights::check('VIEW', $key);
        return \App\Services\FormAssist::options($key, $field, $r->query('q') !== null ? (string) $r->query('q') : null, (array) $r->query('parent', []));
    }

    /** "+ Add" for a dropdown that has its own small list: the value is saved to the list and comes back selected. */
    /** R-B_SOURCING-23 names of saved values that are not in the option list any more (reads only). */
    public function savedLabels(Request $r, string $key, string $field) { Rights::check('VIEW', $key); return ['labels' => \App\Services\FormAssist::savedLabels($key, $field, array_slice(explode(',', (string) $r->query('ids', '')), 0, 50))]; }
    public function addOption(Request $r, string $key, string $field)
    {
        Rights::check('ADD', $key);
        try { [$v, $l, $new] = \App\Services\FormAssist::addOption($key, $field, (string) $r->input('label')); return ['value' => $v, 'label' => $l, 'message' => $new ? 'Added and selected' : 'It was already in the list – selected']; }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    /** Up to 2 suggestion chips for a field (from the linked record · you used this last time · used most). Old answer shape "values" kept. */
    public function suggest(Request $r, string $key, string $field)
    {
        Rights::check('VIEW', $key);
        $chips = \App\Services\FormAssist::chips($key, $field, (array) $r->query('form', []));
        return ['chips' => $chips, 'values' => array_column($chips, 'value')];
    }

    /** Records that look like what is being typed in a name / code field – shown before a duplicate is saved. */
    public function lookalike(Request $r, string $key)
    {
        Rights::check('VIEW', $key);
        return ['matches' => \App\Services\FormAssist::lookalike($key, (string) $r->query('field'), (string) $r->query('value'), $r->query('id') ? (int) $r->query('id') : null)];
    }

    public function list(Request $r, string $key)
    {
        Rights::check('VIEW', $key);
        if ($need = \App\Services\SecureStep::page($r, $key)) return response()->json($need, 428);      // R-G_CORE-59 secure page
        return RecordService::list($key, $r->query());
    }

    /** Owner 09-12 20:58: the Focus picker (shops, marketplaces, our companies, people, brands) – narrows every screen for the session. */
    public function focus(Request $r) { return \App\Services\Focus::options($r->user()); }
    public function setFocus(Request $r) { return \App\Services\Focus::set($r->user(), $r->only(['shops', 'marketplaces', 'companies', 'people', 'brands'])); }

    /** Phase 14.5: hints on the boxes of an open form (what looks wrong + the fix as one click). Reads only. */
    public function formHints(Request $r, string $key) { return ['hints' => \App\Services\FormHints::check($key, (array) $r->input('values', []), $r->input('id') ? (int) $r->input('id') : null)]; }

    /** Phase 14.1: the top filters of a list, from the filter centre (back end), with live options and counts. */
    public function listFilters(Request $r, string $key)
    {
        Rights::check('VIEW', $key);
        return ['filters' => \App\Services\ScreenFilters::forList($key, $r->query(), $r->boolean('all') && \App\Services\Perm::has($r->user(), 'admin.registry')), 'can_edit' => \App\Services\Perm::has($r->user(), 'admin.registry')];
    }

    public function saveScreenFilter(Request $r)
    {
        try { return \App\Services\ScreenFilters::save($r->user(), (string) $r->input('screen'), (string) $r->input('key'), $r->only(['active', 'sort', 'label'])); }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    /** The different values of one column under the list's other filters (for the filter's "is any of" picker). */
    public function listValues(Request $r, string $key)
    {
        Rights::check('VIEW', $key);
        return RecordService::values($key, (string) $r->query('col'), $r->query());
    }

    /** What the filter builder offers: operators per type and the date presets. */
    public function filterMeta()
    {
        return ['ops' => \App\Services\ListFilter::OPS, 'presets' => \App\Services\ListFilter::PRESETS, 'per_page' => [25, 50, 100, 250]];
    }

    public function record(Request $r, string $key, int $id)
    {
        Rights::check('VIEW', $key);
        if ($need = \App\Services\SecureStep::page($r, $key)) return response()->json($need, 428);      // R-G_CORE-59 secure page
        $table = \App\Services\Registry::table($key);
        $kinds = $table ? \App\Services\Vault::kinds($table) : [];
        return ['values' => \App\Services\Mask::row($key, RecordService::get($key, $id), \Illuminate\Support\Facades\Auth::user()),      // R-G_CORE-62 a hidden field is not in the answer
             'vault' => array_keys(array_filter($kinds, fn ($k) => $k === 'VAULT')), 'card' => array_keys(array_filter($kinds, fn ($k) => $k === 'CARD')),
            'never' => array_keys(array_filter($kinds, fn ($k) => $k === 'NEVER')), 'may_reveal' => \App\Services\Vault::mayReveal(Context::role())];
    }

    /** R-G_CORE-98: the code of the phone app opens secrets for this session. */
    public function secureCode(Request $r)
    {
        try { return \App\Services\SecureStep::verify($r, $r->user(), (string) $r->input('code')); }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    /** Reveal one secret of a record (logged as REVEAL: SHOWN or DENIED; never the value). */
    public function reveal(Request $r, string $key, int $id)
    {
        if (! \App\Services\SecretLock::may($r->user())) { try { \App\Services\Vault::reveal($key, $id, (string) $r->input('field')); } catch (\Throwable) {} return response()->json(['message' => 'Only the Owner and the people he named may open secrets. Every attempt is logged.'], 403); }      // Phase 9.3 (the attempt is logged DENIED)
        if ($need = \App\Services\SecretLock::step($r, $r->user())) return response()->json($need, 428);      // R-G_CORE-59 / 98 2FA before a secret – Phase 9.3: his own step, never optional for a named person
        try { return \App\Services\Vault::reveal($key, $id, (string) $r->input('field')); }
        catch (\Illuminate\Auth\Access\AuthorizationException $e) { return response()->json(['message' => $e->getMessage()], 403); }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    /** "+ Add" of an own item on a person not yet saved: the person is saved as a DRAFT first (R-C-20). */
    public function draft(Request $r, string $key)
    {
        Rights::check('ADD', $key);
        try { return ['id' => \App\Services\OwnItems::draft($key, (array) $r->input('values', [])), 'message' => 'The person is saved as a draft – finish the form and press Save.']; }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function save(Request $r, string $key, ?int $id = null)
    {
        Rights::check($id ? 'EDIT' : 'ADD', $key); RecordService::maySave($key, $id, (array) $r->input('values', []));
        try { $res = RecordService::save($key, (array) $r->input('values', []), $id, ['quick' => $r->boolean('quick'), 'reason' => $r->input('reason'), 'dup_reason' => $r->input('dup_reason')]); }
        catch (\App\Services\LookAlikeFound $e) { return response()->json(['message' => $e->getMessage(), 'status' => 'duplicate', 'people' => $e->matches], 409); }      /* R-C-8 */
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        $title = Registry::fields($key)[0]['form_title'];
        // the label and code of what was saved: a dropdown that opened "+ Add" selects it, and the toast says what it is
        $table = Registry::table($key); $label = null; $code = null; $row = [];
        if ($table && ($row = (array) DB::table($table)->where(Registry::pk($table), $res['id'])->first())) {
            $lc = Registry::labelColumn($table); $label = $lc ? (string) ($row[$lc] ?? '') : '';
            if ($table === 't_account') $label = trim(($row['first_name'] ?? '') . ' ' . ($row['sur_name'] ?? ''));
            foreach (Registry::fields($key) as $f) if (str_starts_with((string) $f['default_rule'], 'numbering:') && ! empty($row[$f['column_name']])) { $code = (string) $row[$f['column_name']]; break; }
        }
        if ($table === 't_account' && ! empty($res['id']) && empty($res['pending'])) return $res + ['label' => $label ?: '#' . $res['id'], 'code' => $row['account_code'] ?? null, 'message' => 'Saved · ' . ($row['account_code'] ?? $res['id']), 'open' => "#/rec/$key/{$res['id']}", 'open_record' => "#/rec/$key/{$res['id']}"];      // R-C-5: stay on the person's profile
        if (! empty($res['pending'])) return $res + ['label' => $label ?: '#' . $res['id'], 'code' => $code, 'message' => $res['note'], 'open' => "#/approvals", 'open_record' => $res['id'] ? "#/rec/$key/{$res['id']}" : '#/approvals'];      // D11 the change waits for the Owner
        return $res + ['label' => $label !== '' && $label !== null ? $label : ($code ?: '#' . $res['id']), 'code' => $code, 'message' => ($res['created'] ? 'Saved in ' : 'Updated in ') . $title . ($code ? ' · ' . $code : ''), 'open' => "#/list/$key", 'open_record' => "#/rec/$key/{$res['id']}"];
    }

    public function company(Request $r)
    {
        $u = Auth::user();
        if ($r->input('ent') === 'all') {      // R-G_CORE-102
            abort_unless(\App\Services\AllCompanies::may($u), 403, 'Only the Owner (right "All companies") can see all companies together.');
            $r->session()->put('ent_all', 1);
            return ['ent' => 'all'];
        }
        $r->session()->forget('ent_all');
        $id = (int) $r->input('ent');
        abort_unless(\App\Services\Perm::has($u, 'app.company_owner') || $id === (int) $u->fk_id_ent || in_array($id, \App\Services\Perm::companies($u) ?? [], true), 403, 'You cannot work in that company.');      // Phase 13.1: or a company ticked on his page
        abort_unless(DB::table('t_enterprise')->where('id', $id)->where('f_active', 1)->exists(), 404);
        $r->session()->put('ent', $id);
        return ['ent' => $id];
    }
}
