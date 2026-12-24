<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Phase 11.10 – the monthly access review ("least privilege", as audit teams do it every month):
 * "Jameela may change Money but has not opened it in 30 days – remove?" – one press. Use = she opened a screen of that area (sys_area_use)
 * or changed a record there. Suggestions start once 30 days of use are collected. The real Owner is never listed.
 */
class AccessReview
{
    public const DAYS = 30;

    /** The screen just opened → its area (menu group → access card area). One line per person, area and day. */
    public static function touch(object $u, string $route): ?string
    {
        $url = strtok($route, '?'); if (! preg_match('~^#/[\w\-/]+$~', $url)) return null;
        $area = Cache::remember('area_of:' . $url, 3600, function () use ($url) {
            $m = DB::table('sidebar_modules')->where('url', $url)->where('e_status', 'ACTIVE')->first(['parent_id']);
            if (! $m) { $parts = explode('/', $url); while (count($parts) > 2 && ! $m) { array_pop($parts); $m = DB::table('sidebar_modules')->where('url', implode('/', $parts))->first(['parent_id']); } }
            $g = $m ? DB::table('sidebar_modules')->where('id_module', $m->parent_id)->value('module_name') : null; if (! $g) return '';
            foreach (AccessCards::AREAS as $k => $a) if (in_array($g, $a[3], true)) return $k;
            return '';
        });
        if (! $area) return null;
        DB::table('sys_area_use')->upsert([['user_id' => $u->id, 'area' => $area, 'd' => date('Y-m-d'), 'hits' => 1]], ['user_id', 'area', 'd'], ['hits' => DB::raw('hits + 1')]);
        return $area;
    }

    public static function list(): array
    {
        $first = DB::table('sys_area_use')->min('d'); $ready = $first && $first <= now()->subDays(self::DAYS)->format('Y-m-d');
        $since = now()->subDays(self::DAYS)->format('Y-m-d'); $out = [];
        if ($ready) foreach (DB::table('t_users')->where('f_active', 1)->get() as $u) {
            if (SecretLock::realOwner($u) || (string) DB::table('sys_audit_log')->where('table_name', 't_users')->where('record_id', $u->id)->where('action', 'INSERT')->min('created_at') > $since) continue;      // a login younger than 30 days is not reviewed yet
            $c = AccessCards::card((int) $u->id); if (! $c || ($c['owner'] ?? false)) continue;
            foreach ($c['areas'] ?? [] as $a) { if (($a['level'] ?? 'hidden') === 'hidden') continue;
                $last = DB::table('sys_area_use')->where('user_id', $u->id)->where('area', $a['key'])->max('d');
                if ($last && $last >= $since) continue;
                $out[] = ['user_id' => (int) $u->id, 'who' => (string) $u->display_name, 'area' => $a['key'], 'area_name' => AccessCards::AREAS[$a['key']][0], 'level' => $a['level'], 'last' => $last,
                    'text' => $u->display_name . ' may ' . ($a['level'] === 'edit' ? 'change' : 'see') . ' ' . AccessCards::AREAS[$a['key']][0] . ' but ' . ($last ? 'last opened it on ' . $last : 'never opened it') . ' – remove?']; }
        }
        return ['ready' => (bool) $ready, 'collecting_since' => $first, 'days' => self::DAYS, 'rows' => $out];
    }

    /** One press: the area goes to hidden (or view only, when the person still looks but never changes). Written in the history. */
    public static function apply(int $userId, string $area, object $by, string $to = 'hidden'): array
    {
        if (! isset(AccessCards::AREAS[$area]) || ! in_array($to, ['hidden', 'view'], true)) throw new \InvalidArgumentException('Unknown area.');
        $card = AccessCards::save($userId, ['areas' => [$area => $to]], $by);
        Audit::log('t_users', $userId, 'UPDATE', ['access_review' => [null, AccessCards::AREAS[$area][0] . ' → ' . $to]], 'Monthly access review: not used in ' . self::DAYS . ' days');
        return $card;
    }

    /** On the 1st of the month: the Owner's bell, once, when there is something to review. */
    public static function monthly(): int
    {
        if ((int) date('j') !== 1) return 0; $l = self::list(); if (! $l['rows'] || ! Cache::add('access_review:' . date('Y-m'), 1, now()->addDays(40))) return 0;
        foreach (DB::table('t_users')->where('f_active', 1)->where('role_code', 'OWNER')->whereNull('custom_role')->pluck('id') as $o) Notify::push((int) $o, 'ACCESS', 'Monthly access review: ' . count($l['rows']) . ' right(s) not used in 30 days – remove with one press', '#/risk-activity', null, true, 'DAY');
        return count($l['rows']);
    }
}
