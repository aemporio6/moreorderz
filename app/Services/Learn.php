<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 03-12 19:23 "the system learns, and what it learned has one place": every choice made by hand that will come again is noted here
 * (what came → what was chosen, how often, when last). The next time the same thing comes it is suggested with "chosen N times before";
 * once it was chosen often enough (Settings › Choices LEARN_AUTO_AFTER, default 3) the system fills it by itself – still shown, still changeable.
 * One table (sys_learned_choices), one page (Setup › What the system has learned): see it, switch a line off, forget it.
 * A new kind of learning is one line in AREAS – no new screen.
 */
class Learn
{
    /** context (before ':') => [area, what comes, what is chosen] */
    public const AREAS = [
        'BANK_CATEGORY' => ['Bank lines', 'Payee on the bank line', 'Category'],
        'bank.attach' => ['Bank accounts', 'Bank', 'Attached to'],
        'amazon.brand' => ['Amazon reports', 'Brand on Amazon', 'Our brand'],
        'intake' => ['Import anything', 'Kind of file', 'Where it was put'],
        'family' => ['Group variations', 'SKU code', 'Parent'],
        'pick' => ['Dropdowns', 'Field', 'Chosen value'],
    ];

    public static function autoAfter(?int $ent): int { return max(1, (int) (Choices::get('LEARN_AUTO_AFTER', $ent) ?: 3)); }

    private static function k(string $s): string { return mb_substr(mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s))), 0, 190); }

    /** A choice was made by hand: remember it. */
    public static function note(int $ent, string $context, string $key, string $value): void
    {
        $key = self::k($key); $value = mb_substr(trim($value), 0, 190); if ($key === '' || $value === '') return;
        try { $w = ['fk_id_ent' => $ent, 'context' => mb_substr($context, 0, 60), 'input_key' => $key, 'chosen_value' => $value];
            if (DB::table('sys_learned_choices')->where($w)->exists()) DB::table('sys_learned_choices')->where($w)->update(['times' => DB::raw('times + 1'), 'last_at' => now()]);
            else DB::table('sys_learned_choices')->insert($w + ['times' => 1, 'last_at' => now()]);
        } catch (\Throwable $e) { }      // learning never stops the work
    }

    /** What was chosen for this before, most often first: [['value', 'times', 'auto' (chosen often enough to be done by itself), 'why']]. */
    public static function suggest(int $ent, string $context, string $key, int $limit = 5): array
    {
        $key = self::k($key); if ($key === '') return []; $n = self::autoAfter($ent);
        return DB::table('sys_learned_choices')->where('fk_id_ent', $ent)->where('context', $context)->where('input_key', $key)->where('f_off', 0)->orderByDesc('times')->orderByDesc('last_at')->limit($limit)->get(['chosen_value', 'times'])
            ->map(fn ($r) => ['value' => $r->chosen_value, 'times' => (int) $r->times, 'auto' => (int) $r->times >= $n, 'why' => 'chosen ' . $r->times . ' time' . ((int) $r->times === 1 ? '' : 's') . ' before'])->all();
    }

    /** The one value to fill by itself: the clear favourite, chosen often enough. Null = ask / suggest only. */
    public static function auto(int $ent, string $context, string $key): ?string
    {
        $s = self::suggest($ent, $context, $key, 2); if (! $s || ! $s[0]['auto']) return null;
        return isset($s[1]) && $s[1]['times'] * 2 > $s[0]['times'] ? null : $s[0]['value'];      // two answers about as often = no favourite, keep asking
    }

    /** The page: everything learned, by area. */
    public static function page(int $ent): array
    {
        $n = self::autoAfter($ent); $rows = DB::table('sys_learned_choices')->where('fk_id_ent', $ent)->orderByDesc('last_at')->limit(3000)->get();
        $name = ['BRAND' => DB::table('cat_brands')->pluck('brand_name', 'id'), 'COMPANY' => DB::table('cat_company_house')->pluck('company_name', 'id'), 'CAT' => DB::table('fin_categories')->pluck('name', 'code')];
        $areas = [];
        foreach ($rows as $r) {
            $base = explode(':', $r->context)[0]; $a = self::AREAS[$base] ?? [ucfirst(str_replace(['.', '_'], ' ', strtolower($base))), 'What came', 'What was chosen'];
            $v = (string) $r->chosen_value; $shown = $v;
            if (preg_match('/^(BRAND|COMPANY|PERSON):(\d+)$/', $v, $m)) $shown = ucfirst(strtolower($m[1])) . ': ' . ($m[1] === 'PERSON' ? PartnerService::name((int) $m[2]) : trim((string) ($name[$m[1]][$m[2]] ?? '#' . $m[2])));
            elseif ($v === 'LEAVE') $shown = 'Left as it is';
            elseif ($base === 'BANK_CATEGORY') $shown = (string) ($name['CAT'][$v] ?? $v);
            elseif ($base === 'amazon.brand') $shown = trim((string) ($name['BRAND'][(int) $v] ?? $v));
            $areas[$base] ??= ['code' => $base, 'area' => $a[0], 'comes' => $a[1], 'chosen' => $a[2], 'rows' => []];
            $areas[$base]['rows'][] = ['id' => (int) $r->id, 'key' => $r->input_key, 'sub' => str_contains($r->context, ':') ? explode(':', $r->context, 2)[1] : null, 'value' => $shown, 'times' => (int) $r->times, 'last' => substr((string) $r->last_at, 0, 16),
                'off' => (bool) $r->f_off, 'state' => $r->f_off ? 'OFF' : ((int) $r->times >= $n ? 'AUTO' : 'SUGGEST')];
        }
        $all = array_merge(...array_values(array_map(fn ($a) => $a['rows'], $areas)) ?: [[]]);
        $ds = json_decode((string) Settings::get('DS_LEARNED_ALIASES', $ent, '{}'), true) ?: [];
        $more = [['name' => 'Column names of drop shipping files matched by hand', 'count' => array_sum(array_map('count', $ds)), 'where' => 'used by the next upload'],
            ['name' => 'Values used lately in forms (per person – "used lately first" in every dropdown)', 'count' => (int) DB::table('sys_recent_values')->count(), 'where' => 'every form'],
            ['name' => 'Things searched lately', 'count' => (int) (\Illuminate\Support\Facades\Schema::hasTable('sys_search_recent') ? DB::table('sys_search_recent')->count() : 0), 'where' => 'the search box']];
        $areasOut = array_values($areas); foreach (self::AREAS as $code => $a) if (! isset($areas[$code])) $areasOut[] = ['code' => $code, 'area' => $a[0], 'comes' => $a[1], 'chosen' => $a[2], 'rows' => []];
        return ['auto_after' => $n, 'areas' => $areasOut, 'more' => $more, 'totals' => ['learned' => count($all), 'auto' => count(array_filter($all, fn ($r) => $r['state'] === 'AUTO')), 'suggest' => count(array_filter($all, fn ($r) => $r['state'] === 'SUGGEST')), 'off' => count(array_filter($all, fn ($r) => $r['off'])),
            'uses' => array_sum(array_column($all, 'times')), 'since' => substr((string) DB::table('sys_learned_choices')->where('fk_id_ent', $ent)->min('last_at'), 0, 10) ?: null]];
    }

    public static function setOff(int $ent, int $id, bool $off): string
    {
        if (! DB::table('sys_learned_choices')->where('id', $id)->where('fk_id_ent', $ent)->update(['f_off' => (int) $off]) && ! DB::table('sys_learned_choices')->where('id', $id)->where('fk_id_ent', $ent)->exists()) throw new \InvalidArgumentException('Not found.');
        return $off ? 'Switched off – it is not suggested any more (it stays here; switch it on again any time).' : 'Switched on again.';
    }

    public static function forget(int $ent, int $id): string
    {
        $r = DB::table('sys_learned_choices')->where('id', $id)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Not found.');
        DB::table('sys_learned_choices')->where('id', $id)->delete(); Audit::log('sys_learned_choices', $id, 'DELETE', ['context' => $r->context, 'key' => $r->input_key, 'value' => $r->chosen_value, 'times' => $r->times], 'Owner: forget what was learned', $ent);
        return 'Forgotten – the system starts fresh for this.';
    }
}
