<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 20-12 02:49: highlight, right / wrong and notes on anything on any screen; and the tools behind right-click (rates of a date for the calculator / calendar).
 * Marks are shared with the team of the company; a partner sees and makes only his own.
 */
class PageMarks
{
    public const COLORS = ['yellow', 'green', 'red', 'blue'];

    private static function route(string $r): string { return mb_substr(trim(preg_replace('/[?].*$/', '', $r)) ?: '#/', 0, 160); }

    public static function list(object $u, int $ent, string $route): array
    {
        $only = FinanceRoles::partnerOf($u);
        $q = DB::table('mo_marks')->where('fk_id_ent', $ent)->whereNull('done_at')->when($route !== '*', fn ($x) => $x->where('route', self::route($route)))->when($only, fn ($x) => $x->where('user_id', $u->id));
        $names = DB::table('t_users')->pluck('display_name', 'id');
        return ['marks' => $q->orderByDesc('id')->limit(500)->get()->map(fn ($m) => ['id' => (int) $m->id, 'route' => $m->route, 'key' => $m->mkey, 'label' => $m->label, 'color' => $m->color, 'verdict' => $m->verdict, 'note' => $m->note,
            'by' => $names[$m->user_id] ?? ('#' . $m->user_id), 'mine' => (int) $m->user_id === (int) $u->id, 'at' => (string) $m->updated_at])->all()];
    }

    /** One mark per thing on a screen: putting a colour, a verdict or a note again changes it (the history keeps every change). */
    public static function put(object $u, int $ent, array $d): array
    {
        $route = self::route((string) ($d['route'] ?? '')); $key = mb_substr(trim((string) ($d['key'] ?? '')), 0, 255);
        if ($key === '') throw new \InvalidArgumentException('Nothing chosen to mark.');
        $row = DB::table('mo_marks')->where('fk_id_ent', $ent)->where('route', $route)->where('mkey', $key)->whereNull('done_at')->first();
        if ($row && FinanceRoles::partnerOf($u) && (int) $row->user_id !== (int) $u->id) $row = null;
        $set = ['updated_at' => now()];
        if (array_key_exists('color', $d)) $set['color'] = in_array($d['color'], self::COLORS, true) ? $d['color'] : null;
        if (array_key_exists('verdict', $d)) $set['verdict'] = in_array($d['verdict'], ['OK', 'WRONG'], true) ? $d['verdict'] : null;
        if (array_key_exists('note', $d)) $set['note'] = trim((string) $d['note']) === '' ? null : mb_substr(trim((string) $d['note']), 0, 2000);
        if ($row) { DB::table('mo_marks')->where('id', $row->id)->update($set); $id = (int) $row->id; }
        else $id = (int) DB::table('mo_marks')->insertGetId($set + ['fk_id_ent' => $ent, 'route' => $route, 'mkey' => $key, 'label' => mb_substr((string) ($d['label'] ?? ''), 0, 190), 'user_id' => $u->id, 'created_at' => now()]);
        $m = DB::table('mo_marks')->find($id);
        if (! $m->color && ! $m->verdict && ! $m->note) { DB::table('mo_marks')->where('id', $id)->update(['done_at' => now(), 'done_by' => $u->id]); return ['id' => $id, 'message' => 'Mark taken off.']; }
        Audit::log('mo_marks', $id, $row ? 'UPDATE' : 'INSERT', array_map(fn ($v) => [null, $v], $set + ['on' => $route . ' · ' . ($d['label'] ?? '')]), 'mark on a screen', $ent);
        return ['id' => $id, 'message' => $m->verdict === 'WRONG' ? 'Marked wrong – the team sees it on this screen.' : ($m->verdict === 'OK' ? 'Marked right.' : 'Marked.')];
    }

    public static function done(object $u, int $ent, int $id): array
    {
        $m = DB::table('mo_marks')->where('id', $id)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Not found.');
        if (FinanceRoles::partnerOf($u) && (int) $m->user_id !== (int) $u->id) throw new \Illuminate\Auth\Access\AuthorizationException('Only your own marks.');
        DB::table('mo_marks')->where('id', $id)->update(['done_at' => now(), 'done_by' => $u->id, 'updated_at' => now()]);
        return ['message' => 'Done – the mark is taken off (it stays in the history).'];
    }

    /** The rates of a date (the latest on or before it, each with its own date) – for the calculator & converter and the calendar. */
    public static function ratesOn(int $ent, string $date): array
    {
        $date = strtotime($date) ? date('Y-m-d', strtotime($date)) : date('Y-m-d'); $base = Fx::base($ent);
        $want = array_values(array_unique(array_merge(['USD', 'EUR', 'CNY', 'CAD', 'PKR', 'AED'], DB::table('fin_fx_rates')->distinct()->limit(40)->pluck('currency')->all())));
        $out = [];
        foreach ($want as $c) {
            if ($c === $base) continue;
            $r = DB::table('fin_fx_rates')->where('currency', $c)->where('rate_date', '<=', $date)->orderByDesc('rate_date')->first(['rate_to_gbp', 'rate_date', 'source']);
            if ($r) $out[] = ['currency' => $c, 'rate' => (float) $r->rate_to_gbp, 'rate_date' => $r->rate_date, 'source' => $r->source];
        }
        return ['date' => $date, 'base' => $base, 'rates' => $out];
    }
}
