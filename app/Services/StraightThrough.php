<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * THE BIG PLAN 3.2 (owner 04-12-2026): "done by itself" – each day, how much of the work went through without a hand.
 * Per area: auto (done by itself), hand (a person did it), waiting (still needs a person – it is on Today).
 *   bank   – bank lines matched by the rules vs matched / said by a person (matched that day); waiting = lines not matched
 *   sales  – sale lines that came in that day linked to their product by themselves vs corrected / linked by hand; waiting = not linked
 *   files  – files and captures placed by themselves (3.1) vs placed by a person; waiting = still "to place"
 *   tasks  – tasks the rules closed by themselves (problem gone) vs closed by a person
 * Each night the days are kept (sys_straight_days) for the 30-day trend; today is counted live. Shown on Today, Home, Automatic steps
 * and in the morning summary of the people who run the company.
 */
class StraightThrough
{
    public const AREAS = ['bank' => 'Bank lines', 'sales' => 'Sale lines', 'files' => 'Files & captures', 'tasks' => 'Tasks closed'];
    public const ROLES = ['OWNER', 'MANAGER', 'FINANCE', 'ACCOUNTANT'];

    /** Counted from the records of that day. */
    public static function count(int $ent, string $day): array
    {
        $out = [];
        $b = DB::table('fin_bank_transactions')->where('company_id', $ent)->whereDate('matched_at', $day)->selectRaw("SUM(match_status = 'AUTO') a, SUM(match_status <> 'AUTO' AND match_status <> 'UNMATCHED') h")->first();
        $out['bank'] = [(int) $b->a, (int) $b->h, $day === date('Y-m-d') ? DB::table('fin_bank_transactions')->where('company_id', $ent)->where('match_status', 'UNMATCHED')->count() : 0];
        $s = DB::table('t_sales')->where('fk_id_ent', $ent)->whereDate('created_at', $day)->selectRaw("SUM(sale_source <> 'unmatched' AND COALESCE(f_edited,0) = 0) a, SUM(sale_source <> 'unmatched' AND COALESCE(f_edited,0) = 1) h, SUM(sale_source = 'unmatched') w")->first();
        $out['sales'] = [(int) $s->a, (int) $s->h, (int) $s->w];
        $auto = DB::table('sys_auto_steps')->where('fk_id_ent', $ent)->where('area', 'file')->where('result', 'AUTO')->whereDate('updated_at', $day)->pluck('ref_id')->map(fn ($x) => (int) $x)->all();
        $f = DB::table('mo_intake')->where('fk_id_ent', $ent)->whereDate('created_at', $day)->get(['id', 'status']);
        $out['files'] = [$f->filter(fn ($x) => in_array((int) $x->id, $auto, true))->count(), $f->filter(fn ($x) => $x->status !== 'NEW' && ! in_array((int) $x->id, $auto, true))->count(), $f->where('status', 'NEW')->count()];
        $done = DB::table('tasks')->where('fk_id_ent', $ent)->whereIn('status', ['DONE', 'APPROVED'])->whereDate('done_at', $day)->pluck('id');
        $autoT = $done->isEmpty() ? 0 : DB::table('task_history')->whereIn('task_id', $done->all())->where('new_value', 'AUTO_CLOSED')->distinct()->count('task_id');
        $out['tasks'] = [$autoT, max(0, $done->count() - $autoT), 0];
        return $out;
    }

    /** Keep a day (the night job keeps yesterday and today; the first look keeps the last 30 days). */
    public static function keep(int $ent, string $day): void
    {
        foreach (self::count($ent, $day) as $area => [$a, $h, $w])
            DB::table('sys_straight_days')->updateOrInsert(['fk_id_ent' => $ent, 'day' => $day, 'area' => $area], ['auto' => $a, 'hand' => $h, 'waiting' => $w, 'updated_at' => now()]);
    }

    public static function nightly(int $ent): int
    {
        if (! DB::table('sys_straight_days')->where('fk_id_ent', $ent)->exists()) { for ($i = 30; $i >= 1; $i--) self::keep($ent, date('Y-m-d', strtotime("-$i day"))); }
        else self::keep($ent, date('Y-m-d', strtotime('-1 day')));
        return 1;
    }

    private static function pct(int $a, int $h, int $w): ?int { $all = $a + $h + $w; return $all ? (int) round($a * 100 / $all) : null; }

    /** Today (live) with each area, yesterday, and the last 30 kept days. */
    public static function summary(int $ent): array
    {
        $now = self::count($ent, date('Y-m-d')); $a = $h = $w = 0; $areas = [];
        foreach ($now as $k => [$x, $y, $z]) { $a += $x; $h += $y; $w += $z; $areas[] = ['area' => $k, 'name' => self::AREAS[$k], 'auto' => $x, 'hand' => $y, 'waiting' => $z, 'pct' => self::pct($x, $y, $z)]; }
        if (! DB::table('sys_straight_days')->where('fk_id_ent', $ent)->exists()) self::nightly($ent);
        $trend = DB::table('sys_straight_days')->where('fk_id_ent', $ent)->where('day', '>=', date('Y-m-d', strtotime('-30 day')))->where('day', '<', date('Y-m-d'))
            ->groupBy('day')->orderBy('day')->selectRaw('day, SUM(auto) a, SUM(hand) h, SUM(waiting) w')->get()->map(fn ($r) => ['day' => (string) $r->day, 'pct' => self::pct((int) $r->a, (int) $r->h, (int) $r->w), 'auto' => (int) $r->a, 'all' => (int) $r->a + (int) $r->h + (int) $r->w])->all();
        $yest = collect($trend)->firstWhere('day', date('Y-m-d', strtotime('-1 day')));
        $needs = collect($areas)->filter(fn ($x) => $x['hand'] + $x['waiting'] > 0)->sortByDesc(fn ($x) => $x['hand'] + $x['waiting'])->values()->all();
        return ['pct' => self::pct($a, $h, $w), 'auto' => $a, 'hand' => $h, 'waiting' => $w, 'all' => $a + $h + $w, 'areas' => $areas, 'needs' => $needs, 'yesterday' => $yest, 'trend' => $trend];
    }

    /** One line for the morning summary: yesterday's figure per area. */
    public static function digestLine(int $ent): ?string
    {
        $d = date('Y-m-d', strtotime('-1 day')); self::keep($ent, $d);
        $rows = DB::table('sys_straight_days')->where('fk_id_ent', $ent)->where('day', $d)->get(); $a = (int) $rows->sum('auto'); $all = $a + (int) $rows->sum('hand') + (int) $rows->sum('waiting');
        if (! $all) return null;
        $parts = $rows->filter(fn ($r) => $r->auto + $r->hand + $r->waiting > 0)->map(fn ($r) => (self::AREAS[$r->area] ?? $r->area) . ' ' . self::pct((int) $r->auto, (int) $r->hand, (int) $r->waiting) . ' %')->implode(', ');
        return 'DONE BY ITSELF YESTERDAY: ' . self::pct($a, $all - $a, 0) . " % ($a of $all) – $parts";
    }
}
