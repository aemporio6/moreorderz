<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 14.1 (owner 09-12 20:01) – the filter centre. Which filters a screen shows lives here, in the back end, never in a page's code:
 *  - a list (list:<form>) gets a filter for every dropdown / tick / status box of its form by itself – a new box brings its own filter;
 *    each filter offers only the values that are really in the list now, with how many rows each, under the other filters;
 *  - the Owner (register keepers) can hide, show and order them (sys_screen_filters); nothing else to remember.
 */
class ScreenFilters
{
    public const KINDS = ['select', 'multiselect', 'check', 'radio'];
    public const SHOWN = 6;      // the first ones show in the bar, the rest under "More filters"

    /** The settings rows of a screen: fkey => row. */
    public static function settings(string $screen): array
    {
        if (! Schema::hasTable('sys_screen_filters')) return [];
        return DB::table('sys_screen_filters')->where('screen', $screen)->get()->keyBy('fkey')->map(fn ($r) => (array) $r)->all();
    }

    /** Every filter of a list with its live options: [key, label, type, options [[v, label, n, code]], more, shown, hidden]. */
    public static function forList(string $formKey, array $p = [], bool $withHidden = false): array
    {
        $fields = RecordService::filterable($formKey); $set = self::settings('list:' . $formKey);
        $codes = RefCodes::map(); $out = []; $i = 0;
        foreach ($fields as $f) {
            $col = (string) $f['column_name']; $s = $set[$col] ?? null; $hidden = $s && ! (int) $s['f_active'];
            if ($hidden && ! $withHidden) continue;
            $out[] = ['key' => $col, 'label' => (string) ($s['label'] ?? '') ?: (string) $f['label'], 'type' => (string) $f['type'], 'sort' => $s ? (int) $s['sort'] : 1000 + $i++, 'hidden' => $hidden, 'f' => $f];
        }
        usort($out, fn ($a, $b) => $a['sort'] <=> $b['sort']);
        foreach ($out as $n => &$o) {
            $o['shown'] = $n < self::SHOWN; unset($o['f']);
            if ($o['hidden']) { $o['options'] = []; $o['more'] = false; continue; }
            try { $v = RecordService::values($formKey, $o['key'], $p, 200); } catch (\Throwable $e) { $v = ['values' => [], 'more' => false]; }
            $o['options'] = array_map(fn ($x) => [$x['v'], $o['type'] === 'check' ? ((string) $x['v'] === '1' ? 'Yes' : ((string) $x['v'] === '' ? '(empty)' : 'No')) : $x['label'], $x['n'], ($codes[mb_strtolower($x['label'])] ?? [''])[0]], $v['values'] ?? []);
            $o['more'] = (bool) ($v['more'] ?? false);
        }
        return array_values(array_filter($out, fn ($o) => $o['hidden'] || count($o['options']) > 1 || array_key_exists($o['key'], (array) ($p['filter'] ?? []))));      // a filter with only one value has nothing to choose
    }

    /** Hide / show / rename / order one filter of a screen (register keepers). */
    public static function save(?object $u, string $screen, string $key, array $in): array
    {
        Perm::need($u, 'admin.registry');
        if (! preg_match('/^[a-z]+:[A-Za-z0-9_\-]+$/', $screen) || ! preg_match('/^[A-Za-z0-9_\[\]]+$/', $key)) throw new \InvalidArgumentException('Unknown filter.');
        $row = ['screen' => $screen, 'fkey' => $key];
        $set = array_filter(['f_active' => isset($in['active']) ? (int) (bool) $in['active'] : null, 'sort' => isset($in['sort']) ? (int) $in['sort'] : null, 'label' => isset($in['label']) ? (mb_substr(trim((string) $in['label']), 0, 80) ?: null) : null], fn ($v) => $v !== null);
        $have = DB::table('sys_screen_filters')->where($row)->first();
        if ($have) DB::table('sys_screen_filters')->where('id', $have->id)->update($set + ['updated_at' => now(), 'updated_by' => $u->id ?? null]);
        else DB::table('sys_screen_filters')->insert($row + $set + ['f_active' => $set['f_active'] ?? 1, 'sort' => $set['sort'] ?? 500, 'created_at' => now(), 'updated_at' => now(), 'updated_by' => $u->id ?? null]);
        Audit::log('sys_screen_filters', 0, 'UPDATE', $row + $set);
        return ['ok' => true, 'message' => 'Saved'];
    }
}
