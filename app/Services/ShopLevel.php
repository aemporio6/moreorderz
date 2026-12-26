<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 26-12 17:35: "works on one shop, only looks at another". The rights of a person count for all his shops; the shops written here he only looks at.
 *
 * Where it is held: not screen by screen (several hundred doors) but where the change is written. A request of such a person runs in one transaction; the moment
 * it writes to the sales, orders, listings, money files … of a shop he only looks at, everything of that request is taken back and he is told which shop it was.
 * Warehouse and buying work is not the work of one shop (receiving, counting, packing), so it goes on as his rights say.
 */
class ShopLevel
{
    /** the papers of a shop => the column that names it */
    private const TABLES = ['t_branches' => 'id', 't_sales' => 'fk_id_branch', 't_sale_buy_main' => 'fk_id_branch', 't_sale_imports' => 'fk_id_branch', 't_sale_orders' => 'fk_id_branch', 't_sale_order_reminders' => 'fk_id_branch', 't_sale_charges' => 'fk_id_branch',
        't_sale_refund_proposals' => 'fk_id_branch', 't_product_listings' => 'fk_id_branch', 't_products_listed' => 'fk_id_branch', 't_products_branch' => 'fk_id_branch', 't_amazon_orders' => 'fk_id_branch', 't_audit_main' => 'fk_id_branch', 't_branch_params' => 'fk_id_branch',
        't_branch_reminders' => 'fk_id_branch', 't_branch_profit_routes' => 'fk_id_branch', 't_account_branches' => 'fk_id_branch', 't_account_subscriptions' => 'fk_id_branch', 'shop_month_docs' => 'fk_id_branch', 'stock_send_shops' => 'fk_id_branch', 'fba_shipments' => 'fk_id_branch',
        'mo_settlements' => 'fk_id_branch', 'mo_settlement_periods' => 'fk_id_branch', 'imp_batches' => 'fk_id_branch', 'drp_imports' => 'fk_id_branch', 'drp_items' => 'fk_id_branch', 'va_statements' => 'fk_id_branch', 'fin_expenses' => 'fk_id_branch', 'wh_return_intakes' => 'fk_id_branch',
        'mo_acct_register' => 'fk_id_branch', 'mo_shop_health' => 'fk_id_branch', 't_inv_periods' => 'fk_id_branch', 'api_connections' => 'fk_id_branch', 'fin_import_batches' => 'branch_id', 'fin_marketplace_settings' => 'branch_id', 'fin_periods' => 'branch_id',
        't_shop_feedbacks' => 'fk_id_shop', 't_shop_late_delivery_rate' => 'fk_id_shop', 't_shop_negative_feedback' => 'fk_id_shop', 't_shop_positive_feedback' => 'fk_id_shop', 't_shop_seller_level' => 'fk_id_shop', 't_shop_transaction_defect_rate' => 'fk_id_shop'];
    /** no shop of its own, but it belongs to a sale line */
    private const OF_SALE = ['t_sale_returns' => 'fk_id_sale', 'mo_sale_fulfilment' => 'fk_id_sale'];
    /** the work of the warehouse and of buying: for all shops */
    private const FREE = '#^api/(grn|qc|putaway|stock/|stock-alerts|sku-homes|inbound|shipment|po(/|$)|direct-po|quick-buy|pay$|customs|pack|pick|handover(/|$)|parcels|labels|landed|cycle|warehouse|slotting|rfq|samples|research|supplier)#';

    private static array $ids = [];
    private static ?int $hit = null;
    private static array $of = [];
    private static ?bool $ready = null;
    private static ?\WeakMap $on = null;
    public static function flush(): void { self::$of = []; self::$ready = null; }

    /** The shops this person only looks at. */
    public static function look(?object $u): array
    {
        if (! $u || ($u->role_code === 'OWNER' && ! ($u->custom_role ?? null)) || ! (self::$ready ??= Schema::hasTable('mo_user_shop_look'))) return [];
        return self::$of[(int) $u->id] ??= DB::table('mo_user_shop_look')->where('user_id', (int) $u->id)->orderBy('shop_id')->pluck('shop_id')->map(fn ($i) => (int) $i)->all();
    }

    /** Does this request have to be watched? (Reading never.) */
    public static function watch(Request $r, object $u): array
    {
        if (! $r->is('api/*') || $r->isMethod('GET') || $r->isMethod('HEAD') || preg_match(self::FREE, ltrim($r->path(), '/'))) return [];
        if (($l = self::look($u)) && (AccessGrants::allOf($u, 'ALL') || ViewOnly::allowed($r))) return [];
        return $l;
    }

    /** Run the request; when it wrote to one of these shops, nothing of it stays. */
    public static function run(array $ids, callable $go)
    {
        $c = DB::connection(); self::$on ??= new \WeakMap(); if (! isset(self::$on[$c])) { self::$on[$c] = true; $c->beforeExecuting(fn ($sql, $bind, $con) => self::$ids ? self::check((string) $sql, (array) $bind, $con) : null); }
        $level = $c->transactionLevel(); $c->beginTransaction(); self::$ids = $ids; self::$hit = null;
        try { $res = $go(); } catch (\Throwable $e) { self::$ids = []; while ($c->transactionLevel() > $level) $c->rollBack(); if (self::$hit) return self::refuse(); throw $e; }
        self::$ids = []; if (self::$hit) { while ($c->transactionLevel() > $level) $c->rollBack(); return self::refuse(); }
        while ($c->transactionLevel() > $level) $c->commit();
        return $res;
    }

    private static function refuse(): \Illuminate\Http\JsonResponse
    {
        $n = (string) (DB::table('t_branches')->where('id', self::$hit)->value('shop_name') ?: 'this shop'); self::$hit = null;
        return response()->json(['message' => "You only look at $n. Nothing was changed. Ask the Owner if you need to work there.", 'shop_look' => true], 403);
    }

    private static function stop(int $shop): void { self::$hit = $shop; throw new \RuntimeException('You only look at this shop.'); }

    /** One statement before it runs: which shops does it write to? */
    private static function check(string $sql, array $bind, $con): void
    {
        $s = ltrim($sql); $w = strtolower(substr($s, 0, 7)); if (! str_starts_with($w, 'insert') && ! str_starts_with($w, 'update') && ! str_starts_with($w, 'delete') && ! str_starts_with($w, 'replace')) return;
        if (self::$hit) throw new \RuntimeException('You only look at this shop.');      // already refused: nothing more is written
        foreach (self::shopsOf($s, $bind, $con) as $shop) if (in_array((int) $shop, self::$ids, true)) self::stop((int) $shop);
    }

    /** The shops named or touched by a write (public for the test). */
    public static function shopsOf(string $sql, array $bind, $con): array
    {
        $s = trim($sql); $all = self::TABLES + self::OF_SALE; $ofSale = fn (array $sales) => $sales ? $con->table('t_sales')->whereIn('id', array_filter($sales))->distinct()->pluck('fk_id_branch')->all() : [];
        if (preg_match('/^(?:insert(?:\s+ignore)?|replace)\s+into\s+`?(\w+)`?\s*\(([^)]*)\)\s*values\s*/i', $s, $m)) {
            $t = $m[1]; $col = $all[$t] ?? null; if (! $col || $t === 't_branches') return []; $i = array_search($col, array_map(fn ($c) => trim($c, " `\n\r\t"), explode(',', $m[2])), true); if ($i === false) return [];
            $out = []; $q = 0; foreach (self::rows(substr($s, strlen($m[0]))) as $row) foreach ($row as $k => $v) { $mark = $v === '?'; $val = $mark ? ($bind[$q] ?? null) : trim($v, " '\""); $q += self::marks($v); if ($k === $i && is_numeric($val)) $out[] = (int) $val; }
            return isset(self::TABLES[$t]) ? array_values(array_unique($out)) : $ofSale($out);
        }
        if (preg_match('/^update\s/i', $s)) { [$from, $rest] = self::cut(substr($s, 7), 'set'); if ($rest === null) return []; [$set, $where] = self::cut($rest, 'where'); }
        elseif (preg_match('/^delete\b/i', $s)) { [, $rest] = self::cut(' ' . substr($s, 6), 'from'); if ($rest === null) return []; [$from, $where] = self::cut($rest, 'where'); $set = ''; }
        else return [];
        $f = self::marks($from); $n = self::marks($set); $b = array_values($bind); $use = array_merge(array_slice($b, 0, $f), array_slice($b, $f + $n)); $out = [];
        if ($where !== null) { [$where, $tail] = self::cut($where, 'order'); if ($tail === null) [$where, $tail] = self::cut($where, 'limit'); if ($tail !== null) $use = array_slice($use, 0, $f + self::marks($where)); }
        preg_match_all('/`?(\w+)`?(?:\s+as\s+`?(\w+)`?)?/i', preg_replace('/\([^()]*\)/', ' ', $from), $ts, PREG_SET_ORDER);
        foreach ($ts as $x) { $t = $x[1]; $col = $all[$t] ?? null; if (! $col) continue; $a = ($x[2] ?? '') ?: $t; $q = "select distinct `$a`.`$col` as s from $from" . ($where !== null ? " where $where" : '');
            $got = array_map(fn ($r) => (int) $r->s, $con->select($q, $use)); $out = array_merge($out, isset(self::TABLES[$t]) ? $got : $ofSale($got));
            if ($set !== '' && isset(self::TABLES[$t]) && $t !== 't_branches') { $q = $f; foreach (self::split($set) as $p) { if (preg_match('/^\s*(?:`?\w+`?\.)?`?' . $col . '`?\s*=\s*(\?|\d+)\s*$/i', $p, $v)) $out[] = (int) ($v[1] === '?' ? ($b[$q] ?? 0) : $v[1]); $q += self::marks($p); } } }      // moved into such a shop
        return array_values(array_unique(array_filter($out)));
    }

    /** [before the word, after it] – only where the word stands outside brackets and quotes; null when it is not there. */
    private static function cut(string $s, string $word): array
    {
        $d = 0; $q = ''; $n = strlen($s); $w = strlen($word);
        for ($i = 0; $i < $n; $i++) { $c = $s[$i]; if ($q !== '') { if ($c === '\\') $i++; elseif ($c === $q) $q = ''; continue; } if ($c === "'" || $c === '"' || $c === '`') { $q = $c; continue; } if ($c === '(') $d++; elseif ($c === ')') $d--;
            elseif ($d === 0 && ctype_space($c) && strcasecmp(substr($s, $i + 1, $w), $word) === 0 && ($i + 1 + $w >= $n || ctype_space($s[$i + 1 + $w]))) return [substr($s, 0, $i), substr($s, $i + 1 + $w)]; }
        return [$s, null];
    }

    /** the parts between commas, outside brackets and quotes */
    private static function split(string $s): array
    {
        $o = []; $p = ''; $d = 0; $q = ''; for ($i = 0, $n = strlen($s); $i < $n; $i++) { $c = $s[$i]; if ($q !== '') { $p .= $c; if ($c === '\\') $p .= $s[++$i] ?? ''; elseif ($c === $q) $q = ''; continue; } if ($c === "'" || $c === '"' || $c === '`') $q = $c; elseif ($c === '(') $d++; elseif ($c === ')') $d--; if ($c === ',' && $d === 0) { $o[] = $p; $p = ''; } else $p .= $c; }
        $o[] = $p; return $o;
    }

    private static function rows(string $s): array
    {
        $out = []; foreach (self::split($s) as $r) { $r = trim($r); if (! str_starts_with($r, '(')) break; $d = 0; $q = ''; $e = strlen($r); for ($i = 0; $i < $e; $i++) { $c = $r[$i]; if ($q !== '') { if ($c === '\\') $i++; elseif ($c === $q) $q = ''; continue; } if ($c === "'" || $c === '"') $q = $c; elseif ($c === '(') $d++; elseif ($c === ')' && --$d === 0) break; } $out[] = array_map('trim', self::split(substr($r, 1, $i - 1))); if ($i < $e - 1) break; }
        return $out;
    }

    private static function marks(string $s): int { return substr_count(preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", '', $s), '?'); }

    public static function set(int $userId, array $shops, int $by): void
    {
        $new = array_values(array_unique(array_filter(array_map('intval', $shops)))); sort($new); $was = DB::table('mo_user_shop_look')->where('user_id', $userId)->orderBy('shop_id')->pluck('shop_id')->map(fn ($i) => (int) $i)->all(); if ($new === $was) return;
        if ($new && DB::table('t_branches')->whereIn('id', $new)->count() !== count($new)) throw new \InvalidArgumentException('This shop does not exist.');
        DB::table('mo_user_shop_look')->where('user_id', $userId)->delete(); foreach ($new as $s) DB::table('mo_user_shop_look')->insert(['user_id' => $userId, 'shop_id' => $s, 'created_by' => $by, 'created_at' => now()]);
        Audit::log('mo_user_shop_look', $userId, 'UPDATE', ['kind' => 'SHOP', 'ids' => [implode(', ', $was) ?: null, implode(', ', $new) ?: null]], 'Shops this person only looks at'); self::flush();
    }
}
