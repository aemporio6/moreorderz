<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 06-12 20:53 – Phase 11.1 / 11.2: every screen has a risk level – 🟢 LOW, 🟠 MEDIUM, 🔴 HIGH.
 * Default from its menu group (Money, Month close, Invoicing, Partners, People & Accounts, Setup = HIGH; buying, stock, selling,
 * imports, documents, reports = MEDIUM; Home, Tasks = LOW), records by their table, a few screens named one by one;
 * the Owner changes any line (setting RISK_OVERRIDES). A HIGH screen shows a red bar to everybody but the real Owner and
 * every visit there is kept (who, when, how long) and shown to the Owner.
 */
class RiskMap
{
    public const LEVELS = ['LOW' => 'Low risk', 'MEDIUM' => 'Medium risk', 'HIGH' => 'High risk'];
    public const GROUPS = ['Money' => 'HIGH', 'Month Close & Audit' => 'HIGH', 'Invoicing' => 'HIGH', 'Partners & Investors' => 'HIGH', 'People & Accounts' => 'HIGH', 'Setup' => 'HIGH',
        'Buying' => 'MEDIUM', 'Research' => 'MEDIUM', 'Inventory' => 'MEDIUM', 'Receiving & Warehouse' => 'MEDIUM', 'Products & Listings' => 'MEDIUM', 'Selling' => 'MEDIUM', 'Dispatch' => 'MEDIUM',
        'Returns & Customers' => 'MEDIUM', 'Documents' => 'MEDIUM', 'Import Center' => 'MEDIUM', 'Reports' => 'MEDIUM', 'Home' => 'LOW', 'Tasks' => 'LOW'];
    /** screens named one by one (prefix of the address) */
    public const SCREENS = ['#/feedback' => 'LOW', '#/security' => 'HIGH', '#/backups' => 'HIGH', '#/users' => 'HIGH', '#/permissions' => 'HIGH', '#/login-approvals' => 'HIGH', '#/exports' => 'HIGH', '#/google' => 'HIGH',
        '#/connections' => 'HIGH', '#/person-codes' => 'HIGH', '#/today' => 'LOW', '#/capture' => 'LOW', '#/ask' => 'LOW', '#/paths' => 'LOW', '#/messages' => 'MEDIUM', '#/forecasts' => 'HIGH'];
    /** records / lists by their table */
    public const TABLES = [['/^(fin_|acc_|tax_|bank|vat_|close_|inv_|gl_|money_|t_account_bank|t_account_cards|t_account_paypal|t_account_docs|t_account_id|t_users|sys_)/', 'HIGH'],
        ['/^(t_account)/', 'HIGH'], ['/^(t_src_|po_|stock_|wh_|lot|orders|sale|products?|listing|t_product|cat_)/', 'MEDIUM']];

    public static function overrides(): array
    {
        return json_decode((string) Settings::get('RISK_OVERRIDES', 1, '{}'), true) ?: [];
    }

    /** The whole map for the browser: address prefix => level (overrides last), table rules. */
    public static function map(): array
    {
        $urls = [];
        $groups = DB::table('sidebar_modules')->where(fn ($q) => $q->whereNull('parent_id')->orWhere('parent_id', 0))->pluck('module_name', 'id_module');
        foreach (DB::table('sidebar_modules')->where('e_status', 'ACTIVE')->whereNotNull('url')->where('url', '<>', '')->get(['url', 'parent_id']) as $m) {
            $g = $groups[$m->parent_id] ?? null; if ($g && isset(self::GROUPS[$g])) $urls[strtok((string) $m->url, '?')] = self::GROUPS[$g];
        }
        $urls = self::SCREENS + $urls;
        foreach (self::overrides() as $k => $v) if (isset(self::LEVELS[$v])) $urls[$k] = $v;
        return ['urls' => $urls, 'tables' => array_map(fn ($r) => [trim($r[0], '/'), $r[1]], self::TABLES)];
    }

    /** The level of one address (the same rule the browser uses). */
    public static function level(string $route): string
    {
        $route = strtok($route, '?'); $m = self::map();
        if (preg_match('~^#/(?:rec|list|form|create)/([a-z0-9_]+)~', $route, $x)) {
            foreach (self::overrides() as $k => $v) if ($k === '#/list/' . $x[1] || $k === '#/rec/' . $x[1]) return $v;
            if (isset($m['urls']['#/list/' . $x[1]])) return $m['urls']['#/list/' . $x[1]];
            foreach ($m['tables'] as [$re, $lv]) if (preg_match('/' . $re . '/', $x[1])) return $lv;
            return 'MEDIUM';
        }
        $best = null; $len = 0;
        foreach ($m['urls'] as $u => $lv) if (($route === $u || str_starts_with($route, rtrim($u, '/') . '/')) && strlen($u) > $len) { $best = $lv; $len = strlen($u); }
        return $best ?? 'LOW';
    }

    /** A visit to a HIGH screen (never the real Owner's). Returns the visit id to close it with its seconds. */
    public static function visit(object $u, string $route, string $title, ?string $ip): ?int
    {
        if (SecretLock::realOwner($u)) return null;
        $lv = self::level($route); if ($lv !== 'HIGH') return null;
        try { OwnerWatch::danger($u, $route, $title); } catch (\Throwable $e) { report($e); }      // owner 16-12: told, never stopped
        return (int) DB::table('sys_risk_visits')->insertGetId(['user_id' => $u->id, 'fk_id_ent' => (int) ($u->fk_id_ent ?? 0), 'route' => mb_substr($route, 0, 190), 'title' => mb_substr($title, 0, 190),
            'level' => $lv, 'ip' => $ip, 'started_at' => now(), 'seconds' => 0]);
    }

    public static function left(object $u, int $id, int $seconds): void
    {
        DB::table('sys_risk_visits')->where('id', $id)->where('user_id', $u->id)->update(['seconds' => max(0, min(86400, $seconds))]);
    }

    public static function setLevel(string $key, ?string $level, object $by): array
    {
        if (! SecretLock::realOwner($by)) throw new \Illuminate\Auth\Access\AuthorizationException('Only the Owner sets the risk levels.');
        if (! preg_match('~^#/[a-z0-9_\-/]+(\?[a-z0-9_\-=&.]*)?$~i', $key))      /* audit 10-12: a screen with a choice in its address (#/connections?setup=whatsapp) was refused */ throw new \InvalidArgumentException('Not a screen address.');
        $o = self::overrides(); $old = $o[$key] ?? null;
        if ($level === null || $level === '') unset($o[$key]); elseif (isset(self::LEVELS[$level])) $o[$key] = $level; else throw new \InvalidArgumentException('Unknown level.');
        Settings::set('RISK_OVERRIDES', json_encode($o), 1);
        Audit::log('sys_settings', 0, 'UPDATE', ['risk:' . $key => [$old, $level]], 'Risk level of ' . $key, 1);
        return self::page();
    }

    /** The Owner's page: every menu line with its level (default / changed), and the visits of the last days. */
    public static function page(int $days = 7): array
    {
        $groups = DB::table('sidebar_modules')->where(fn ($q) => $q->whereNull('parent_id')->orWhere('parent_id', 0))->where('e_status', 'ACTIVE')->orderBy('sort_order')->get(['id_module', 'module_name']);
        $o = self::overrides(); $lines = [];
        foreach ($groups as $g) foreach (DB::table('sidebar_modules')->where('parent_id', $g->id_module)->where('e_status', 'ACTIVE')->whereNotNull('url')->where('url', '<>', '')->orderBy('sort_order')->get(['module_name', 'url']) as $m) {
            $url = strtok((string) $m->url, '?'); $def = self::SCREENS[$url] ?? (self::GROUPS[$g->module_name] ?? 'LOW');
            $lines[] = ['group' => $g->module_name, 'name' => $m->module_name, 'url' => $url, 'level' => $o[$url] ?? $def, 'default' => $def, 'changed' => isset($o[$url])];
        }
        $names = DB::table('t_users')->pluck('display_name', 'id');
        $visits = DB::table('sys_risk_visits')->where('started_at', '>=', now()->subDays($days))->orderByDesc('id')->limit(300)->get()
            ->map(fn ($v) => ['id' => (int) $v->id, 'who' => $names[$v->user_id] ?? ('#' . $v->user_id), 'user_id' => (int) $v->user_id, 'route' => $v->route, 'title' => $v->title, 'at' => (string) $v->started_at, 'seconds' => (int) $v->seconds, 'ip' => $v->ip])->all();
        return ['lines' => $lines, 'visits' => $visits, 'evidence' => self::evidenceList($days), 'levels' => self::LEVELS];
    }

    /** Phase 11.3: the picture of the screen at the moment somebody (not the real Owner) saved on a HIGH screen. */
    public static function evidence(object $u, string $route, ?string $formKey, ?int $recordId, string $dataUrl, ?string $ip): ?int
    {
        if (SecretLock::realOwner($u)) return null;
        if (self::level($route) !== 'HIGH' && ! ($formKey && self::level('#/rec/' . $formKey) === 'HIGH')) return null;
        if (! preg_match('~^data:image/(jpeg|png);base64,([A-Za-z0-9+/=]+)$~', $dataUrl, $m)) throw new \InvalidArgumentException('Not a picture.');
        $bytes = base64_decode($m[2], true); if ($bytes === false || strlen($bytes) > 4 * 1024 * 1024 || ! @getimagesizefromstring($bytes)) throw new \InvalidArgumentException('Not a picture.');
        $rel = 'risk-evidence/' . date('Y/m') . '/' . $u->id . '-' . date('His') . '-' . bin2hex(random_bytes(4)) . '.' . ($m[1] === 'png' ? 'png' : 'jpg');
        \Illuminate\Support\Facades\Storage::disk('local')->put($rel, $bytes);
        $id = (int) DB::table('sys_risk_evidence')->insertGetId(['user_id' => $u->id, 'fk_id_ent' => (int) ($u->fk_id_ent ?? 0), 'route' => mb_substr($route, 0, 190), 'form_key' => $formKey ? mb_substr($formKey, 0, 80) : null,
            'record_id' => $recordId, 'file' => $rel, 'bytes' => strlen($bytes), 'ip' => $ip, 'created_at' => now()]);
        Audit::log('sys_risk_evidence', $id, 'INSERT', ['form' => [null, $formKey], 'record' => [null, $recordId]], 'Picture of the screen kept – saved on a high-risk screen', (int) ($u->fk_id_ent ?? 0));
        return $id;
    }

    public static function evidenceList(int $days = 7): array
    {
        $names = DB::table('t_users')->pluck('display_name', 'id');
        return DB::table('sys_risk_evidence')->where('created_at', '>=', now()->subDays($days))->orderByDesc('id')->limit(200)->get()
            ->map(fn ($e) => ['id' => (int) $e->id, 'who' => $names[$e->user_id] ?? ('#' . $e->user_id), 'route' => $e->route, 'form' => $e->form_key, 'record_id' => $e->record_id, 'at' => (string) $e->created_at, 'url' => '/api/risk/evidence/' . $e->id])->all();
    }
}
