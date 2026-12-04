<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Phase 9.1 (owner 05-12 04:08) – "what each person may see": switches on the access card. A switch OFF means the thing is GONE for that person
 * everywhere – lists, record pages, tiles, reports, search, exports, Ask, the capture window – because it is taken away at the source:
 *   bank      people's bank accounts, cards, PayPal (their lists do not open) and every account / IBAN / sort-code box
 *   personal  people's addresses, mobiles, e-mails, ID papers, jobs (their lists do not open) and birth date, passport, ID numbers, emergency contact on the person
 *   cost      cost, landed price, profit, margin, stock value (the money right – Mask::money)
 *   prices    selling prices
 *   sales     sales figures – amounts, units sold, revenue, the sales reports (the orders themselves stay: they are the work)
 *   partners  partners' and investors' accounts, agreements, capital, withdrawals
 *   mp:<id>   one marketplace: its shops, listings, orders and figures (through the shop scope every screen already follows)
 * The real Owner (role Owner, no made role) is never limited. Kept in mo_user_hide; every change is in the history of the login.
 */
class Hide
{
    public const KEYS = ['bank' => 'Bank details', 'personal' => 'Personal details (ID, address, phone, e-mail)', 'cost' => 'Cost / profit', 'prices' => 'Selling prices', 'sales' => 'Sales figures', 'partners' => "Partners' accounts"];

    /** tables whose forms do not open at all */
    public const TABLES = [
        'bank' => ['t_account_banks', 't_account_credit_cards', 't_account_paypal', 't_account_bank_questions', 'bank_questions', 't_account_bank_links'],
        'personal' => ['t_account_addresses', 't_account_mobiles', 't_account_emails', 't_account_photo_ids', 't_account_2fa', 't_account_employment', 't_account_job_history', 't_account_prev_employment', 't_account_social_media', 't_account_doc'],
        'partners' => ['fin_investor_agreements', 'fin_investor_ledger', 'fin_partner_users', 'fin_withdrawals', 'fin_capital_calls', 'fin_capital_call_responses', 't_product_investors', 't_src_investors'],
    ];
    /** boxes (columns) taken out of every form and list; 'personal' only on the people tables (a buyer's delivery address is work, not personal data of our people) */
    public const COLS = [
        'bank' => '/(^|_)(account_no|account_number|iban|iban_no|sort_code|swift|swift_code|bic|routing_no|card_no|card_number|bank_account|bank_details|vendor_bank_details)($|_)/i',
        'personal' => '/(d_birth|d_of_birth|passport|cnic|resident_permit|driving_license|emergency_|private_notes|nationality|whatsapp_number)/i',
        'prices' => '/(^|_)(sale_price|selling_price|list_price|price_gbp|price|min_price|max_price|rrp|buy_box_price)$/i',
        'sales' => '/(^|_)(total_amount|total_amount_gbp|item_price|sale_amount|net_amount|gross_amount|payout_amount)$/i',
    ];
    /** keys taken out of the answers of the built screens (a figure or a text – not a yes / no) */
    public const ANSWER_KEYS = [
        'bank' => ['account_no', 'account_number', 'iban', 'iban_no', 'sort_code', 'swift', 'bank_account', 'bank_details', 'banks', 'bank_accounts', 'own_banks', 'cards'],
        'prices' => ['sale_price', 'selling_price', 'list_price', 'price', 'our_price', 'min_price', 'max_price', 'rrp', 'avg_price', 'price_gbp'],
        'sales' => ['revenue', 'sales', 'sales_gbp', 'sales_30', 'sold', 'sold_30', 'sold_90', 'units_sold', 'units_30', 'total_amount', 'total_amount_gbp', 'turnover', 'net_sales', 'gross_sales', 'payout', 'spent', 'orders_30', 'sales_month', 'best_sellers'],
        'partners' => ['partners', 'investors', 'agreements', 'capital', 'withdrawals', 'share_pct', 'share_amount'],
        'personal' => ['d_birth', 'd_of_birth', 'passport_no', 'cnic_no', 'emergency_contact', 'emergency_number', 'private_notes', 'whatsapp_number', 'mobiles', 'emails', 'addresses', 'photo_ids'],
    ];
    /** rights (codes) refused */
    public const CODES = ['partners' => '/^(partners\.|report:partners$)/', 'sales' => '/^report:sales_/', 'bank' => '/^(people\.personal_data$)/', 'personal' => '/^(people\.personal_data$)/'];
    /** 'personal' boxes and answers count only here */
    private const PEOPLE_PATH = '#^api/(people|person|companies|list/(party|parties|t_account)|record/(party|parties|t_account)|records/(party|parties|t_account))#';

    private static array $cache = [];
    public static function flush(): void { self::$cache = []; }

    /** The switched-off keys of a person ([] = sees everything his role gives). */
    public static function of(?object $u): array
    {
        if (! $u || empty($u->id) || (($u->role_code ?? '') === 'OWNER' && empty($u->custom_role))) return [];
        $id = (int) $u->id; if (isset(self::$cache[$id])) return self::$cache[$id];
        try { return self::$cache[$id] = DB::table('mo_user_hide')->where('user_id', $id)->pluck('hide_key')->all(); } catch (\Throwable $e) { return self::$cache[$id] = []; }
    }
    public static function has(?object $u, string $key): bool { return in_array($key, self::of($u), true); }

    public static function blocksTable(?object $u, ?string $table): bool
    {
        if (! $table) return false;
        foreach (self::of($u) as $k) if (in_array($table, self::TABLES[$k] ?? [], true)) return true;
        return false;
    }

    /** A right this person is refused because of a switch (asked by Perm::has before the role is looked at). */
    public static function denies(?object $u, string $code): bool
    {
        $keys = self::of($u); if (! $keys) return false;
        if (preg_match('/^form:([^:]+):/', $code, $m)) return self::blocksTable($u, Registry::table($m[1]));
        foreach ($keys as $k) if (isset(self::CODES[$k]) && preg_match(self::CODES[$k], $code)) return true;
        if (in_array('cost', $keys, true) && ($code === 'see_money' || preg_match('/(\.MONEY$|^money\.SEE$|\.COST$|LANDED|lotCost|waterfall)/', $code))) return true;
        if (str_starts_with($code, 'menu:')) {      // a menu line whose every form is closed, or a partners line
            static $mods = null; $mods ??= DB::table('sidebar_modules')->get(['module_key', 'module_name', 'department', 'forms', 'url'])->keyBy('module_key')->all();      // read once per request
            $m = $mods[substr($code, 5)] ?? null;
            if ($m) { if (in_array('partners', $keys, true) && (stripos((string) $m->department . ' ' . $m->module_name, 'partner') !== false || preg_match('#^\#/(partners?|each-partner|investor|capital|withdraw)#i', (string) $m->url))) return true;
                $forms = array_filter(array_map(fn ($f) => trim(explode('(', $f)[0], ' `'), preg_split('/[;,\s]+/', (string) $m->forms, -1, PREG_SPLIT_NO_EMPTY)));
                if ($forms && ! array_filter($forms, fn ($f) => ! self::blocksTable($u, Registry::table($f)))) return true; }
        }
        return false;
    }

    /** Column names of a form's table this person may not see. */
    public static function columns(?object $u, string $table, array $columns): array
    {
        $out = []; $people = $table === 't_account' || str_starts_with($table, 't_account_');
        foreach (self::of($u) as $k) { if (! isset(self::COLS[$k]) || ($k === 'personal' && ! $people)) continue;
            foreach ($columns as $c) if ($c && preg_match(self::COLS[$k], $c) && ! ($k === 'prices' && preg_match(Mask::COST_RX, $c))) $out[] = $c; }
        return array_values(array_unique($out));
    }

    /** The answer of a screen without the hidden keys. */
    public static function strip($d, ?object $u, string $path = '')
    {
        $keys = self::of($u); if (! $keys || ! is_array($d)) return $d;
        $drop = []; foreach ($keys as $k) { if ($k === 'personal' && ! preg_match(self::PEOPLE_PATH, $path)) continue; foreach (self::ANSWER_KEYS[$k] ?? [] as $a) $drop[$a] = true; }
        return $drop ? self::walk($d, $drop) : $d;
    }
    private static function walk(array $d, array $drop): array
    {
        foreach ($d as $k => $v) {
            if (is_string($k) && isset($drop[$k]) && ! is_bool($v)) { unset($d[$k]); continue; }
            if (is_array($v)) $d[$k] = self::walk($v, $drop);
        }
        return $d;
    }

    /** Shops this person may not see because their marketplace is switched off (null = none). */
    public static function hiddenMarketplaces(?object $u): array
    {
        return array_values(array_filter(array_map(fn ($k) => str_starts_with($k, 'mp:') ? (int) substr($k, 3) : 0, self::of($u))));
    }

    /** The switches of one login for the access card. */
    public static function card(object $u): array
    {
        $mine = self::of($u); $out = [];
        foreach (self::KEYS as $k => $label) $out[] = ['key' => $k, 'label' => $label, 'see' => ! in_array($k, $mine, true)];
        $ent = (int) ($u->fk_id_ent ?? 0);
        foreach (DB::table('cat_marketplaces as m')->whereExists(fn ($q) => $q->from('t_branches as b')->whereColumn('b.fk_id_marketplace', 'm.id')->where('b.f_active', 1))->orderBy('m.marketplace_short')->get(['m.id', 'm.marketplace_short', 'm.marketplace_descr']) as $m)
            $out[] = ['key' => 'mp:' . $m->id, 'label' => trim(($m->marketplace_short ?: $m->marketplace_descr) . '') ?: self::mpShops((int) $m->id), 'see' => ! in_array('mp:' . $m->id, $mine, true), 'marketplace' => true];
        return $out;
    }

    /** A marketplace kept without a name is shown by its shops ("Shops 81 Leakshop, 82 …"), never as an empty box. */
    private static function mpShops(int $id): string
    {
        $s = DB::table('t_branches')->where('fk_id_marketplace', $id)->where('f_active', 1)->orderBy('shop_no')->limit(3)->get(['shop_no', 'shop_name'])->map(fn ($b) => trim($b->shop_no . ' ' . $b->shop_name))->implode(', ');
        return 'Marketplace no. ' . $id . ($s !== '' ? ' (' . $s . ')' : '');
    }

    /** Save the switches of one login: [key => true (sees) | false (hidden)]. */
    public static function save(int $userId, array $see, int $by): void
    {
        $changed = [];
        foreach ($see as $k => $on) {
            $k = (string) $k; if (! isset(self::KEYS[$k]) && ! preg_match('/^mp:\d+$/', $k)) continue;
            $has = DB::table('mo_user_hide')->where(['user_id' => $userId, 'hide_key' => $k])->exists();
            if (! $on && ! $has) { DB::table('mo_user_hide')->insert(['user_id' => $userId, 'hide_key' => $k, 'created_by' => $by, 'created_at' => now()]); $changed[$k] = ['sees', 'hidden']; }
            if ($on && $has) { DB::table('mo_user_hide')->where(['user_id' => $userId, 'hide_key' => $k])->delete(); $changed[$k] = ['hidden', 'sees']; }
        }
        if ($changed) { Audit::log('t_users', $userId, 'UPDATE', $changed, 'Access card: what this person may see'); self::flush(); Perm::flush(); }
    }
}
