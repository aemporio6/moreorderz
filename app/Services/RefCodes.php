<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 13.7 (owner 09-12 18:51) – one reference-code book, like a bank's payment reference list: every value of every central list
 * (sys_field_options) and every reference (reference_items) carries a short 3-letter code (SEA, AIR, DHL …) and its meaning.
 * The codes live only here, in the back end, and every dropdown shows and searches them. A new value gets its code by itself.
 */
class RefCodes
{
    /** A 3-letter code for $label that is not in $taken: initials, else the word's first letter + its next consonants, else letters + a digit. */
    public static function make(string $label, array $taken): string
    {
        $t = array_flip(array_map('strtoupper', $taken));
        $ascii = strtoupper((string) preg_replace('/[^A-Za-z0-9 ]+/', ' ', (string) (function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT', $label) : $label)));
        $words = array_values(array_filter(preg_split('/\s+/', $ascii), fn ($w) => $w !== '' && ! in_array($w, ['THE', 'OF', 'AND', 'A', 'AN', 'FOR', 'TO', 'IN', 'ON', 'BY'], true) || false));
        if (! $words) $words = array_values(array_filter(preg_split('/\s+/', $ascii))) ?: ['X'];
        $all = implode('', $words); $cands = [];
        if (count($words) >= 3) $cands[] = $words[0][0] . $words[1][0] . $words[2][0];
        $raw = array_values(array_filter(preg_split('/\s+/', $ascii))); if (count($raw) >= 3) $cands[] = $raw[0][0] . $raw[1][0] . $raw[2][0];      // Cash on delivery → COD
        if (count($words) === 2) { $cands[] = $words[0][0] . substr($words[1], 0, 2); $cands[] = substr($words[0], 0, 2) . $words[1][0]; }
        $w = $words[0]; $cands[] = substr($w, 0, 3);
        $cons = $w[0] . preg_replace('/[AEIOU]/', '', substr($w, 1)); $cands[] = substr($cons, 0, 3);
        for ($i = 1; $i < strlen($all); $i++) for ($j = $i + 1; $j < strlen($all); $j++) { $cands[] = $all[0] . $all[$i] . $all[$j]; if (count($cands) > 60) break 2; }
        foreach ($cands as $c) { $c = str_pad(substr($c, 0, 3), 3, 'X'); if (preg_match('/^[A-Z][A-Z0-9]{2}$/', $c) && ! isset($t[$c])) return $c; }
        $base = substr(str_pad($all, 2, 'X'), 0, 2); for ($n = 1; $n <= 9; $n++) if (! isset($t[$base . $n])) return $base . $n;
        for ($n = 10; $n < 1000; $n++) { $c = $all[0] . $n; if (strlen($c) === 3 && ! isset($t[$c])) return $c; }
        return 'X' . random_int(10, 99);
    }

    /** Give every value without a code its code (unique within its own list). Returns how many were given. */
    public static function fill(?string $listCode = null, ?int $refId = null): int
    {
        if (! Schema::hasColumn('sys_field_options', 'short_code')) return 0;
        $n = 0;
        $lists = DB::table('sys_field_options')->when($listCode, fn ($q) => $q->where('list_code', $listCode))->whereNull('short_code')->distinct()->pluck('list_code');
        foreach ($lists as $lc) {
            $taken = DB::table('sys_field_options')->where('list_code', $lc)->whereNotNull('short_code')->pluck('short_code')->all();
            foreach (DB::table('sys_field_options')->where('list_code', $lc)->whereNull('short_code')->orderBy('sort')->orderBy('id')->get(['id', 'value', 'label']) as $o) {
                $c = self::make((string) ($o->label ?: $o->value), $taken); $taken[] = $c; DB::table('sys_field_options')->where('id', $o->id)->update(['short_code' => $c]); $n++;
            }
        }
        $refs = DB::table('reference_items')->when($refId, fn ($q) => $q->where('fk_reference_id', $refId))->whereNull('short_code')->distinct()->pluck('fk_reference_id');
        foreach ($refs as $rid) {
            $taken = DB::table('reference_items')->where('fk_reference_id', $rid)->whereNotNull('short_code')->pluck('short_code')->all();
            foreach (DB::table('reference_items')->where('fk_reference_id', $rid)->whereNull('short_code')->orderBy('sort_no')->orderBy('id')->get(['id', 'reference_name']) as $o) {
                $c = self::make((string) $o->reference_name, $taken); $taken[] = $c; DB::table('reference_items')->where('id', $o->id)->update(['short_code' => $c]); $n++;
            }
        }
        return $n;
    }

    /** The whole book: every list with its values, code, name and meaning. Filters: q (code, name, meaning, list), list. */
    public static function book(array $f, ?object $u): array
    {
        self::fill();
        $q = trim((string) ($f['q'] ?? '')); $only = trim((string) ($f['list'] ?? ''));
        $lists = [];
        foreach (DB::table('sys_field_lists')->get(['list_code', 'title', 'note', 'f_fixed']) as $l) $lists['L:' . $l->list_code] = ['key' => 'L:' . $l->list_code, 'code' => $l->list_code, 'title' => (string) ($l->title ?: $l->list_code), 'about' => (string) ($l->note ?? ''), 'fixed' => (bool) $l->f_fixed, 'kind' => 'List', 'items' => []];
        foreach (DB::table('sys_field_options')->orderBy('sort')->orderBy('id')->get(['id', 'list_code', 'value', 'label', 'short_code', 'meaning', 'f_active']) as $o) {
            $k = 'L:' . $o->list_code; $lists[$k] ??= ['key' => $k, 'code' => $o->list_code, 'title' => ucfirst(strtolower(str_replace('_', ' ', $o->list_code))), 'about' => '', 'fixed' => false, 'kind' => 'List', 'items' => []];
            $lists[$k]['items'][] = ['src' => 'opt', 'id' => (int) $o->id, 'code' => (string) $o->short_code, 'name' => (string) ($o->label ?: $o->value), 'value' => (string) $o->value, 'meaning' => (string) ($o->meaning ?? ''), 'active' => (bool) $o->f_active];
        }
        $ent = (int) Context::ent();
        foreach (DB::table('cat_references')->whereIn('fk_id_ent', [0, $ent])->get(['id', 'ref_code', 'reference_heading', 'description']) as $r) $lists['R:' . $r->id] = ['key' => 'R:' . $r->id, 'code' => (string) $r->ref_code, 'title' => (string) ($r->reference_heading ?: $r->ref_code), 'about' => (string) ($r->description ?? ''), 'fixed' => false, 'kind' => 'Reference', 'items' => []];
        foreach (DB::table('reference_items')->whereIn('fk_id_ent', [0, $ent])->orderBy('sort_no')->orderBy('reference_name')->get(['id', 'fk_reference_id', 'reference_name', 'short_code', 'meaning', 'f_active']) as $o)
            if (isset($lists['R:' . $o->fk_reference_id])) $lists['R:' . $o->fk_reference_id]['items'][] = ['src' => 'ref', 'id' => (int) $o->id, 'code' => (string) $o->short_code, 'name' => (string) $o->reference_name, 'value' => (string) $o->id, 'meaning' => (string) ($o->meaning ?? ''), 'active' => (bool) $o->f_active];
        $all = array_values(array_filter($lists, fn ($l) => $l['items']));
        usort($all, fn ($a, $b) => strcasecmp($a['title'], $b['title']));
        $picks = array_map(fn ($l) => ['key' => $l['key'], 'title' => $l['title'], 'n' => count($l['items'])], $all);
        if ($only !== '') $all = array_values(array_filter($all, fn ($l) => $l['key'] === $only));
        if ($q !== '') {
            $all = array_values(array_filter(array_map(function ($l) use ($q) {
                if (mb_stripos($l['title'] . ' ' . $l['code'], $q) !== false) return $l;
                $l['items'] = array_values(array_filter($l['items'], fn ($i) => mb_stripos($i['code'] . ' ' . $i['name'] . ' ' . $i['meaning'] . ' ' . $i['value'], $q) !== false)); return $l;
            }, $all), fn ($l) => $l['items']));
        }
        return ['lists' => $all, 'picks' => $picks, 'total' => array_sum(array_map(fn ($l) => count($l['items']), $all)), 'can_edit' => Perm::has($u, 'admin.registry')];
    }

    /** Write a value's meaning. The code itself is never typed by a person (owner 09-12 18:54): the system makes it, unique, and it stays. */
    public static function save(?object $u, string $src, int $id, array $in): array
    {
        Perm::need($u, 'admin.registry');
        $t = $src === 'ref' ? 'reference_items' : 'sys_field_options';
        DB::table($t)->where('id', $id)->exists() || throw new \InvalidArgumentException('Value not found.');
        if (array_key_exists('code', $in)) throw new \InvalidArgumentException('The code is made by the system and cannot be changed.');
        $set = ['meaning' => mb_substr(trim((string) ($in['meaning'] ?? '')), 0, 255) ?: null];
        DB::table($t)->where('id', $id)->update($set); Audit::log($t, $id, 'UPDATE', $set);
        return ['ok' => true, 'message' => 'Saved'] + $set;
    }

    /** For the dropdowns: name (lower case) → [code, meaning], of every active value – one small map the page loads once. */
    public static function map(): array
    {
        self::fill(); $m = [];
        foreach (DB::table('sys_field_options')->where('f_active', 1)->whereNotNull('short_code')->get(['label', 'value', 'short_code', 'meaning']) as $o) { $m[mb_strtolower((string) ($o->label ?: $o->value))] ??= [$o->short_code, (string) ($o->meaning ?? '')]; }
        foreach (DB::table('reference_items')->where('f_active', 1)->whereNotNull('short_code')->whereIn('fk_id_ent', [0, (int) Context::ent()])->get(['reference_name', 'short_code', 'meaning']) as $o) $m[mb_strtolower((string) $o->reference_name)] ??= [$o->short_code, (string) ($o->meaning ?? '')];
        return $m;
    }
}
