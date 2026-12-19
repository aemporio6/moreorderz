<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 20-12 04:18: changing an e-mail, a phone number, a SKU or a name in one place – the tool says where else the SAME value is
 * ("this e-mail is in 5 places, this phone in 3, this SKU in 12") and asks: only here · everywhere · choose the places. Nothing changes by itself.
 * History stays history: order lines, settlements, bank lines, messages, logs and imports are never searched or changed.
 */
class ValueUse
{
    /** tables never searched or changed – what happened stays as it happened */
    private const KEEP = '/(^v_|^sys_|_log|log_|audit|history|_lines?$|_line_|messages|^t_sales|settlement|bank_trans|intake|import|_raw|queue|notification|^tm_|^mo_marks|^pc_events|snapshot|password|session|cache|jobs|token)/';

    public static function kind(string $col, string $v): string
    {
        $c = strtolower($col);
        if (str_contains($v, '@') && filter_var(trim($v), FILTER_VALIDATE_EMAIL)) return 'email';
        if (preg_match('/phone|mobile|whatsapp|tel|cell|contact_no/', $c) || preg_match('/^\+?[\d\s\-()]{7,20}$/', trim($v))) return 'phone';
        if (preg_match('/sku|asin|barcode|ean|upc|code/', $c)) return 'code';
        return 'text';
    }

    private static function columns(string $kind, string $col): array
    {
        static $all = null;
        $all ??= collect(DB::select("SELECT TABLE_NAME t, COLUMN_NAME c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE IN ('varchar','char','text','tinytext','mediumtext')"))
            ->filter(fn ($r) => ! preg_match(self::KEEP, $r->t));
        $re = ['email' => '/e_?mail|login_id/', 'phone' => '/phone|mobile|whatsapp|^tel|_tel|cell|contact_no/', 'code' => '/sku|asin|barcode|ean|upc/'][$kind] ?? null;
        return $all->filter(fn ($r) => $re ? preg_match($re, strtolower($r->c)) : $r->c === $col)->map(fn ($r) => [$r->t, $r->c])->values()->all();
    }

    /** Where else the value is: [{table, column, id, what, title, link}] (this record's own box left out). */
    public static function find(int $ent, string $table, ?int $id, string $col, string $value): array
    {
        $v = trim($value); if (mb_strlen($v) < 4) return ['kind' => null, 'places' => []];
        $kind = self::kind($col, $v); if ($kind === 'text' && mb_strlen($v) < 5) return ['kind' => $kind, 'places' => []];
        $digits = preg_replace('/\D/', '', $v); $out = [];
        foreach (self::columns($kind, $col) as [$t, $c]) {
            if (! Registry::hasColumn($t, 'id')) continue;
            $q = DB::table($t);
            if ($kind === 'phone' && strlen($digits) >= 7) $q->whereRaw("REGEXP_REPLACE(`$c`, '[^0-9]', '') LIKE ?", ['%' . substr($digits, -9)]);
            else $q->whereRaw("LOWER(TRIM(`$c`)) = ?", [mb_strtolower($v)]);
            if (Registry::hasColumn($t, 'fk_id_ent')) $q->where(fn ($w) => $w->where('fk_id_ent', $ent)->orWhereNull('fk_id_ent'));
            elseif (Registry::hasColumn($t, 'company_id')) $q->where('company_id', $ent);
            if ($t === $table && $id) $q->where('id', '<>', $id);
            $label = Registry::labelColumn($t); $form = RecordService::formOfTable($t);
            foreach ($q->limit(50)->get(array_values(array_unique(array_filter(['id', $c, $label])))) as $r) {
                $out[] = ['table' => $t, 'column' => $c, 'id' => (int) $r->id, 'what' => self::what($t), 'field' => str_replace('_', ' ', $c), 'title' => $label && isset($r->$label) ? mb_substr((string) $r->$label, 0, 80) : '#' . $r->id,
                    'value' => (string) $r->$c, 'link' => $form ? '#/rec/' . $form . '/' . $r->id : null];
                if (count($out) >= 300) break 2;
            }
        }
        return ['kind' => $kind, 'places' => $out];
    }

    private static function what(string $t): string
    {
        return ['t_account' => 'Person', 't_account_emails' => 'Person e-mail', 't_account_phones' => 'Person phone', 't_users' => 'Login', 't_branches' => 'Shop', 't_account_marketplaces' => 'Marketplace account',
            't_src_suppliers' => 'Supplier', 't_product_vendors' => 'Product', 't_enterprise' => 'Company', 't_listings' => 'Listing', 'fin_bank_accounts' => 'Bank account'][$t] ?? ucfirst(str_replace(['t_', 'fin_', 'mo_', '_'], ['', '', '', ' '], $t));
    }

    /** Change the old value to the new one in the chosen places only; each place must still hold the old value; every change in the history. */
    public static function replace(object $u, int $ent, string $old, string $new, array $places): array
    {
        $old = trim($old); $new = trim($new); if ($old === '' || $new === '' || $old === $new) throw new \InvalidArgumentException('Nothing to change.');
        $done = 0; $skipped = [];
        foreach (array_slice($places, 0, 300) as $p) {
            $t = (string) ($p['table'] ?? ''); $c = (string) ($p['column'] ?? ''); $id = (int) ($p['id'] ?? 0);
            if (! $id || preg_match(self::KEEP, $t) || ! Registry::hasColumn($t, $c)) { $skipped[] = "$t #$id"; continue; }
            $form = RecordService::formOfTable($t);
            if ($form && ! Perm::has($u, "form:$form:EDIT") && ! SecretLock::realOwner($u)) { $skipped[] = self::what($t) . " #$id (no right to change it)"; continue; }
            $kind = self::kind($c, $old); $q = DB::table($t)->where('id', $id);
            if ($kind === 'phone') $q->whereRaw("REGEXP_REPLACE(`$c`, '[^0-9]', '') LIKE ?", ['%' . substr(preg_replace('/\D/', '', $old), -9)]); else $q->whereRaw("LOWER(TRIM(`$c`)) = ?", [mb_strtolower($old)]);
            if ($t === 't_users' && $c === 'login_id' && DB::table('t_users')->where('login_id', $new)->where('id', '<>', $id)->exists()) { $skipped[] = "Login #$id (the new e-mail is another login)"; continue; }
            if ($q->update([$c => $new])) { $done++; Audit::log($t, $id, 'UPDATE', [$c => [$old, $new]], 'changed everywhere it was (owner 20-12)', $ent); }
            else $skipped[] = self::what($t) . " #$id (changed meanwhile)";
        }
        return ['changed' => $done, 'skipped' => $skipped, 'message' => "Changed in $done more place(s)." . ($skipped ? ' Not changed: ' . implode(', ', array_slice($skipped, 0, 5)) . '.' : '')];
    }
}
