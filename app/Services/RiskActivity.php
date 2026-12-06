<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Phase 11.4 – the Owner's "Risk activity" page: per person what they did on 🔴 screens and tables (visits, time, changes, pictures, deletes, exports),
 * and the odd things a security team looks for: work at night, many deletes in a day, exports of data, a new place (IP) on a 🔴 screen, very long stays.
 * Odd things ring the Owner's bell once each (hourly sweep). Reads only – nothing here changes a record.
 */
class RiskActivity
{
    public const NIGHT_FROM = 23; public const NIGHT_TO = 6; public const MANY_DELETES = 10; public const BIG_EXPORT = 500; public const LONG_STAY = 1800;

    private static function highTable(string $t): bool
    {
        foreach (RiskMap::TABLES as [$re, $lvl]) if (preg_match($re, $t)) return $lvl === 'HIGH';
        return false;
    }

    private static function owners(): array { return DB::table('t_users')->where('role_code', 'OWNER')->whereNull('custom_role')->pluck('id')->map(fn ($i) => (int) $i)->all(); }

    public static function page(int $days = 7): array
    {
        $days = max(1, min(90, $days)); $since = now()->subDays($days); $own = self::owners();
        $names = DB::table('t_users')->pluck('display_name', 'id');
        $audit = DB::table('sys_audit_log')->where('created_at', '>=', $since)->where('user_id', '>', 0)->whereNotIn('user_id', $own ?: [0])->orderByDesc('id')->limit(20000)->get(['id', 'table_name', 'record_id', 'action', 'reason', 'user_id', 'ip', 'created_at', 'changes_json']);
        $visits = DB::table('sys_risk_visits')->where('started_at', '>=', $since)->whereNotIn('user_id', $own ?: [0])->get(['user_id', 'route', 'title', 'ip', 'started_at', 'seconds']);
        $pics = DB::table('sys_risk_evidence')->where('created_at', '>=', $since)->whereNotIn('user_id', $own ?: [0])->get(['user_id']);
        $people = [];
        $p = function (int $u) use (&$people, $names) { return $people[$u] ??= ['user_id' => $u, 'who' => $names[$u] ?? ('#' . $u), 'visits' => 0, 'minutes' => 0, 'pictures' => 0, 'changes' => 0, 'high_changes' => 0, 'deletes' => 0, 'exports' => 0, 'night' => 0, 'last' => null]; };
        foreach ($visits as $v) { $p((int) $v->user_id); $people[(int) $v->user_id]['visits']++; $people[(int) $v->user_id]['minutes'] += intdiv((int) $v->seconds, 60); }
        foreach ($pics as $e) { $p((int) $e->user_id); $people[(int) $e->user_id]['pictures']++; }
        foreach ($audit as $a) { $u = (int) $a->user_id; $p($u); $r = &$people[$u];
            if (in_array($a->action, ['INSERT', 'UPDATE', 'DELETE'], true)) { $r['changes']++; if (self::highTable((string) $a->table_name)) $r['high_changes']++; }
            if ($a->action === 'DELETE') $r['deletes']++; if ($a->action === 'EXPORT') $r['exports']++; if (self::night((string) $a->created_at)) $r['night']++;
            if (! $r['last'] || $a->created_at > $r['last']) $r['last'] = (string) $a->created_at; unset($r); }
        $rows = collect($people)->sortByDesc(fn ($r) => $r['high_changes'] * 3 + $r['deletes'] * 5 + $r['exports'] * 5 + $r['night'] * 2 + $r['visits'])->values()->all();
        $recent = $audit->filter(fn ($a) => self::highTable((string) $a->table_name) && in_array($a->action, ['INSERT', 'UPDATE', 'DELETE'], true))->take(150)
            ->map(fn ($a) => ['at' => (string) $a->created_at, 'who' => $names[$a->user_id] ?? ('#' . $a->user_id), 'table' => $a->table_name, 'record' => (int) $a->record_id, 'action' => $a->action, 'reason' => mb_substr((string) $a->reason, 0, 160)])->values()->all();
        return ['days' => $days, 'review' => AccessReview::list(), 'duties' => Duties::matrix(), 'people' => $rows, 'odd' => self::odd($days), 'recent' => $recent, 'rules' => ['night' => self::NIGHT_FROM . ':00–0' . self::NIGHT_TO . ':00', 'deletes' => self::MANY_DELETES, 'export' => self::BIG_EXPORT, 'long_minutes' => self::LONG_STAY / 60]];
    }

    /** Times are kept in UTC; night is the Owner's night (setting OWNER_TIMEZONE, default Asia/Karachi). */
    private static function local(string $at): \DateTimeImmutable { static $tz; $tz ??= new \DateTimeZone((string) Settings::get('OWNER_TIMEZONE', 1, 'Asia/Karachi') ?: 'Asia/Karachi'); return (new \DateTimeImmutable($at, new \DateTimeZone('UTC')))->setTimezone($tz); }
    private static function night(string $at): bool { $h = (int) self::local($at)->format('G'); return $h >= self::NIGHT_FROM || $h < self::NIGHT_TO; }

    /** The odd things, newest first. Each has a stable key so the bell rings once. */
    public static function odd(int $days = 7): array
    {
        $since = now()->subDays(max(1, min(90, $days))); $own = self::owners(); $names = DB::table('t_users')->pluck('display_name', 'id'); $out = [];
        $who = fn ($u) => $names[$u] ?? ('#' . $u);
        $audit = DB::table('sys_audit_log')->where('created_at', '>=', $since)->where('user_id', '>', 0)->whereNotIn('user_id', $own ?: [0]);
        foreach ((clone $audit)->whereIn('action', ['INSERT', 'UPDATE', 'DELETE', 'EXPORT'])->get(['user_id', 'created_at', 'table_name'])->filter(fn ($a) => self::night((string) $a->created_at))
            ->groupBy(fn ($a) => $a->user_id . '|' . self::local((string) $a->created_at)->modify('-' . self::NIGHT_TO . ' hours')->format('Y-m-d')) as $k => $g) { [$u, $d] = explode('|', $k);
            $out[] = ['key' => "NIGHT:$k", 'kind' => 'NIGHT', 'at' => (string) $g->max('created_at'), 'who' => $who((int) $u), 'user_id' => (int) $u, 'text' => $who((int) $u) . ' worked at night (' . $g->count() . ' change(s) between ' . self::local((string) $g->min('created_at'))->format('H:i') . ' and ' . self::local((string) $g->max('created_at'))->format('H:i') . ' Pakistan time, on ' . $g->pluck('table_name')->unique()->take(3)->implode(', ') . ').']; }
        foreach ((clone $audit)->where('action', 'DELETE')->selectRaw('user_id, DATE(created_at) d, COUNT(*) n, MAX(created_at) at')->groupBy('user_id', DB::raw('DATE(created_at)'))->having('n', '>=', self::MANY_DELETES)->get() as $g)
            $out[] = ['key' => "DEL:{$g->user_id}|{$g->d}", 'kind' => 'DELETES', 'at' => (string) $g->at, 'who' => $who((int) $g->user_id), 'user_id' => (int) $g->user_id, 'text' => $who((int) $g->user_id) . " deleted {$g->n} records on {$g->d}."];
        foreach ((clone $audit)->where('action', 'EXPORT')->get(['id', 'user_id', 'table_name', 'changes_json', 'created_at']) as $e) {
            $rows = (int) (json_decode((string) $e->changes_json, true)['rows'] ?? 0);
            $out[] = ['key' => "EXP:{$e->id}", 'kind' => $rows >= self::BIG_EXPORT ? 'BIG_EXPORT' : 'EXPORT', 'at' => (string) $e->created_at, 'who' => $who((int) $e->user_id), 'user_id' => (int) $e->user_id, 'text' => $who((int) $e->user_id) . ' took data out of the tool (' . $e->table_name . ($rows ? ", $rows rows" : '') . ').'];
        }
        $vis = DB::table('sys_risk_visits')->where('started_at', '>=', $since)->whereNotIn('user_id', $own ?: [0])->orderBy('id')->get(['id', 'user_id', 'route', 'title', 'ip', 'started_at', 'seconds']);
        foreach ($vis->whereNotNull('ip')->groupBy(fn ($v) => $v->user_id . '|' . $v->ip) as $k => $g) { $f = $g->first();
            $before = DB::table('sys_risk_visits')->where('user_id', $f->user_id)->where('ip', $f->ip)->where('started_at', '<', $f->started_at)->where('started_at', '>=', now()->subDays(60))->exists();
            $any = DB::table('sys_risk_visits')->where('user_id', $f->user_id)->where('started_at', '<', $f->started_at)->exists();
            if (! $before && $any) $out[] = ['key' => "IP:$k", 'kind' => 'NEW_PLACE', 'at' => (string) $f->started_at, 'who' => $who((int) $f->user_id), 'user_id' => (int) $f->user_id, 'text' => $who((int) $f->user_id) . ' opened a 🔴 screen (' . ($f->title ?: $f->route) . ') from a new place (' . $f->ip . ').']; }
        foreach ($vis->where('seconds', '>=', self::LONG_STAY) as $v)
            $out[] = ['key' => "LONG:{$v->id}", 'kind' => 'LONG_STAY', 'at' => (string) $v->started_at, 'who' => $who((int) $v->user_id), 'user_id' => (int) $v->user_id, 'text' => $who((int) $v->user_id) . ' stayed ' . intdiv((int) $v->seconds, 60) . ' minutes on ' . ($v->title ?: $v->route) . '.'];
        usort($out, fn ($a, $b) => strcmp($b['at'], $a['at']));
        return array_slice($out, 0, 200);
    }

    /** Hourly: ring the real Owner's bell once for each new odd thing of the last day. */
    public static function sweep(): int
    {
        $n = 0; $own = self::owners(); if (! $own) return 0;
        foreach (self::odd(1) as $o) { if (! Cache::add('risk_odd:' . $o['key'], 1, now()->addDays(3))) continue;
            foreach ($own as $u) Notify::push($u, 'ACCESS', '🔴 ' . $o['text'], '#/risk-activity'); $n++; }
        return $n;
    }
}
