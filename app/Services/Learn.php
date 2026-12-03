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
        'po.supplier' => ['Buying', 'Product (SKU)', 'Bought from'],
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

    /** Dropdown habits are per person and per form. */
    public static function pickCtx(string $formKey, int $user): string { return mb_substr('pick:' . mb_substr($formKey, 0, 40) . ':u' . $user, 0, 60); }

    /** Only list-like dropdowns are learned (currency, country, carrier, type, status…): never a record such as a product, a supplier or a PO – that one is chosen each time. */
    public static function pickable(array $f): bool
    {
        if ($f['type'] !== 'select' || $f['secret'] || (string) $f['default_rule'] !== '' || ! empty($f['cascades_from']) || ! empty($f['readonly'])) return false;
        [$k, $a] = array_pad(explode(':', (string) $f['source'], 2), 2, '');
        return in_array($k, ['list', 'ref', 'inline'], true) || ($k === '' && ! empty($f['options_full'])) || (in_array($k, ['table', 'own'], true) && str_starts_with($a, 'cat_'));
    }

    /** After a save: what this person chose in each list-like dropdown. */
    public static function notePicks(string $formKey, array $values): void
    {
        $u = (int) (Context::userId() ?? 0); $ent = (int) (Context::ent() ?? 0); if (! $u || ! $ent) return;
        foreach (Registry::fields($formKey) as $f) { if (! self::pickable($f)) continue;
            $v = $values[$f['field_name']] ?? ($f['column_name'] ? ($values[$f['column_name']] ?? null) : null); if ($v === null || $v === '' || is_array($v) || (string) $v === '0') continue;      // deep audit 04-12: "nothing chosen" (0) was learned as a habit
            self::note($ent, self::pickCtx($formKey, $u), (string) $f['field_name'], (string) $v); }
    }

    /** A new record: the dropdowns this person always fills the same way are filled by themselves. Returns [field name => why]. */
    public static function formDefaults(string $formKey, array &$blank): array
    {
        $u = (int) (Context::userId() ?? 0); $ent = (int) (Context::ent() ?? 0); if (! $u || ! $ent) return []; $ctx = self::pickCtx($formKey, $u); $why = [];
        try { $have = DB::table('sys_learned_choices')->where('fk_id_ent', $ent)->where('context', $ctx)->where('f_off', 0)->where('times', '>=', self::autoAfter($ent))->pluck('input_key')->unique()->all(); if (! $have) return [];
            foreach (Registry::fields($formKey) as $f) { $col = $f['column_name']; if (! $col || ! in_array(self::k((string) $f['field_name']), $have, true) || ! self::pickable($f) || (isset($blank[$col]) && $blank[$col] !== '' && $blank[$col] !== null)) continue;
                $v = self::auto($ent, $ctx, (string) $f['field_name']); if ($v === null) continue;
                $t = FormAssist::sourceTable($f); if ($t && ! DB::table($t)->where(Registry::pk($t), $v)->when(Registry::hasColumn($t, 'f_active'), fn ($q) => $q->where('f_active', 1))->exists()) continue;      // what was learned is gone or switched off
                $blank[$col] = $v; $why[$f['field_name']] = 'you chose it every time before (learned – Setup › What the system has learned)'; }
        } catch (\Throwable $e) { }
        return $why;
    }

    /** The page: everything learned, by area. */
    public static function page(int $ent): array
    {
        $n = self::autoAfter($ent); $rows = DB::table('sys_learned_choices')->where('fk_id_ent', $ent)->orderByDesc('last_at')->limit(3000)->get();
        $name = ['BRAND' => DB::table('cat_brands')->pluck('brand_name', 'id'), 'COMPANY' => DB::table('cat_company_house')->pluck('company_name', 'id'), 'CAT' => DB::table('fin_categories')->pluck('name', 'code')];
        $areas = []; $users = DB::table('t_users')->pluck('display_name', 'id');
        $pick = function (string $form, string $field, string $v) { try { $f = collect(Registry::fields($form))->first(fn ($x) => self::k((string) $x['field_name']) === $field); if (! $f) return $v; $l = FormAssist::savedLabels($form, (string) $f['field_name'], [$v])[$v] ?? $v;
            if ($l === $v) foreach (Registry::options($f, Context::ent()) as $o) if ((string) $o[0] === $v) { $l = (string) $o[1]; break; } return $l; } catch (\Throwable $e) { return $v; } };
        foreach ($rows as $r) {
            $base = explode(':', $r->context)[0]; $a = self::AREAS[$base] ?? [ucfirst(str_replace(['.', '_'], ' ', strtolower($base))), 'What came', 'What was chosen'];
            $v = (string) $r->chosen_value; $shown = $v;
            if (preg_match('/^(BRAND|COMPANY|PERSON):(\d+)$/', $v, $m)) $shown = ucfirst(strtolower($m[1])) . ': ' . ($m[1] === 'PERSON' ? PartnerService::name((int) $m[2]) : trim((string) ($name[$m[1]][$m[2]] ?? '#' . $m[2])));
            elseif ($v === 'LEAVE') $shown = 'Left as it is';
            elseif ($base === 'BANK_CATEGORY') $shown = (string) ($name['CAT'][$v] ?? $v);
            elseif ($base === 'pick') { $pf = explode(':', $r->context); $shown = $pick($pf[1] ?? '', (string) $r->input_key, $v); }
            elseif ($base === 'po.supplier') $shown = (string) (DB::table('t_src_suppliers')->where('id', (int) $v)->value('supplier_name') ?: $v);
            elseif ($base === 'amazon.brand') $shown = trim((string) ($name['BRAND'][(int) $v] ?? $v));
            $areas[$base] ??= ['code' => $base, 'area' => $a[0], 'comes' => $a[1], 'chosen' => $a[2], 'rows' => []];
            $areas[$base]['rows'][] = ['id' => (int) $r->id, 'key' => $r->input_key, 'label' => $base === 'pick' ? (Registry::labelOf(explode(':', $r->context)[1] ?? '', (string) $r->input_key) ?: $r->input_key) : null, 'sub' => $base === 'pick' ? (function () use ($r, $users) { $p = explode(':', $r->context); $ft = Registry::fields($p[1] ?? '')[0]['form_title'] ?? ($p[1] ?? ''); return $ft . ' · ' . ($users[(int) ltrim($p[2] ?? '', 'u')] ?? 'person'); })() : (str_contains($r->context, ':') ? explode(':', $r->context, 2)[1] : null), 'value' => $shown, 'times' => (int) $r->times, 'last' => substr((string) $r->last_at, 0, 16),
                'off' => (bool) $r->f_off, 'state' => $r->f_off ? 'OFF' : ((int) $r->times >= $n ? 'AUTO' : 'SUGGEST')];
        }
        $all = array_merge(...array_values(array_map(fn ($a) => $a['rows'], $areas)) ?: [[]]);
        $ds = json_decode((string) Settings::get('DS_LEARNED_ALIASES', $ent, '{}'), true) ?: [];
        $more = [['name' => 'Column names of drop shipping files matched by hand', 'count' => array_sum(array_map('count', $ds)), 'where' => 'used by the next upload'],
            ['name' => 'Values used lately in forms (per person – "used lately first" in every dropdown)', 'count' => (int) DB::table('sys_recent_values')->count(), 'where' => 'every form'],
            ['name' => 'Marketplace SKUs / titles matched to a product by hand (the next sales import maps them by itself)', 'count' => (int) (\Illuminate\Support\Facades\Schema::hasTable('mo_sku_aliases') ? DB::table('mo_sku_aliases')->where('fk_id_ent', $ent)->count() : 0), 'where' => 'Sales import'],
            ['name' => 'FBA SKUs / ASINs linked to a product by hand', 'count' => (int) DB::table('t_product_listings')->where('fk_id_ent', $ent)->whereNotNull('asin')->whereNotNull('fk_id_product')->count(), 'where' => 'FBA check'],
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
