<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 04-12 17:43 (8.2c): People & Accounts the way big systems do it – one bar on top of every list of this area:
 * All · Persons · Companies · Accounts (bank accounts, cards, marketplace, PayPal, mobiles, e-mails, addresses …), each with its count, each its own list.
 * A person opens on his own page (the person record: header chips = his own lists, Everything under him = companies → banks / shops / brands);
 * a company on its own page with its directors, bank accounts, shops, brands and documents (company()).
 * Counts come from the same list the tab opens (RecordService::list), so they follow rights and the company in use.
 */
class PeopleHub
{
    /** account kinds: table => label (shown under "Accounts") */
    public const ACCOUNTS = [
        't_account_banks' => 'Bank accounts', 't_account_credit_cards' => 'Cards', 't_account_marketplaces' => 'Marketplace accounts', 't_account_paypal' => 'PayPal',
        't_account_mobiles' => 'Mobiles', 't_account_emails' => 'E-mails', 't_account_addresses' => 'Addresses', 't_account_social_media' => 'Social media',
        't_account_subscriptions' => 'Subscriptions', 't_account_ipburgers' => 'IP accounts', 't_account_pc' => 'PCs', 't_account_doc' => 'Documents',
    ];

    /** The list form of a table: the menu's own (parties / company / t_account_bank), never the person form that also writes there. */
    public const PREFER = ['t_account' => ['parties', 'party', 't_account'], 'cat_company_house' => ['company', 'cat_company_house']];
    private static function form(string $table): ?string
    {
        $keys = DB::table('sys_registry')->where('table_name', $table)->distinct()->pluck('form_key')->map(fn ($x) => (string) $x)->filter(fn ($k) => Registry::table($k) === $table)->values()->all();
        foreach (self::PREFER[$table] ?? [rtrim($table, 's'), $table] as $k) if (in_array($k, $keys, true)) return $k;
        foreach ($keys as $k) if (! in_array($k, ['party', 'parties', 'external_contact', 'supplier_bank', 'task_alerts'], true)) return $k;
        return $keys[0] ?? null;
    }
    /** every list form of the person table (parties, party, t_account) – the bar shows on each */
    private static function personForms(): array { return array_values(array_filter(self::PREFER['t_account'], fn ($k) => Registry::table($k) === 't_account')); }

    private static function count(?string $form, array $filter = []): ?int
    {
        if (! $form) return null;
        try { $u = \Illuminate\Support\Facades\Auth::user(); if ($u && ! Rights::can($u->role_code, 'VIEW', $form)) return null; return (int) RecordService::list($form, ['per_page' => 1, 'no_totals' => 1, 'filter' => $filter, 'max_cols' => 1])['total']; } catch (\Throwable $e) { return null; }
    }

    /** The bar: tabs with counts and where each opens; which tab a list belongs to. */
    public static function bar(): array
    {
        $pf = (string) self::form('t_account'); $cf = self::form('cat_company_house');
        $tabs = [
            ['key' => 'all', 'label' => 'All', 'count' => self::count($pf), 'url' => "#/list/$pf", 'forms' => [$pf]],
            ['key' => 'persons', 'label' => 'Persons', 'count' => self::count($pf, ['l_party_type' => '=P']), 'url' => "#/list/$pf?f[l_party_type]==P"],
            ['key' => 'contacts', 'label' => 'Contact companies', 'count' => self::count($pf, ['l_party_type' => '=C']), 'url' => "#/list/$pf?f[l_party_type]==C", 'hint' => 'Companies kept as a contact (supplier, forwarder, buyer…) – a record like a person'],
            ['key' => 'companies', 'label' => 'Companies', 'count' => self::count($cf), 'url' => $cf ? "#/list/$cf" : null, 'forms' => [$cf], 'hint' => 'Registered companies – each opens with its directors, bank accounts, shops and brands'],
        ];
        $accounts = []; $total = 0;
        foreach (self::ACCOUNTS as $t => $label) { $f = self::form($t); $n = self::count($f); if ($n === null) continue; $accounts[] = ['table' => $t, 'form' => $f, 'label' => $label, 'count' => $n, 'url' => "#/list/$f"]; $total += $n; }
        $tabs[] = ['key' => 'accounts', 'label' => 'Accounts', 'count' => $total, 'url' => $accounts[0]['url'] ?? null, 'forms' => array_column($accounts, 'form')];
        return ['tabs' => array_values(array_filter($tabs, fn ($t) => $t['count'] !== null && $t['url'])), 'accounts' => $accounts, 'person_form' => $pf, 'company_form' => $cf,
            'person_forms' => self::personForms(), 'forms' => array_values(array_unique(array_filter(array_merge(self::personForms(), [$pf, $cf], array_column($accounts, 'form')))))];
    }

    /** One company's own page: directors, bank accounts, shops, brands, documents – each with its own list. */
    public static function company(int $ent, int $id): array
    {
        $c = DB::table('cat_company_house')->where('id', $id)->whereIn('fk_id_ent', [0, $ent])->first() ?? throw new \InvalidArgumentException('This company is not in this company list.');
        $pf = (string) RecordService::formOfTable('t_account'); $bf = self::form('t_account_banks'); $sf = RecordService::formOfTable('t_branches'); $brf = RecordService::formOfTable('cat_brands');
        $dirs = [];
        foreach ([1, 2, 3] as $i) if ($p = (int) $c->{"fk_director_$i"}) { $a = DB::table('t_account')->where('id', $p)->first(['id', 'account_code', 'first_name', 'sur_name']);
            $dirs[] = ['id' => $p, 'code' => $a->account_code ?? null, 'name' => $a ? trim($a->first_name . ' ' . $a->sur_name) : '#' . $p, 'share' => $c->{"director_{$i}_share"} !== null ? (float) $c->{"director_{$i}_share"} : null, 'url' => "#/rec/$pf/$p", 'tree' => "#/person-tree/$p"]; }
        $linked = DB::table('t_account_bank_links')->where('kind', 'COMPANY')->where('ref_id', $id)->pluck('fk_id_bank')->all();
        $banks = DB::table('t_account_banks as b')->leftJoin('cat_banks as k', 'k.id', '=', 'b.fk_bank_id')->where(fn ($w) => $w->where('b.fk_id_company_house', $id)->orWhereIn('b.id', $linked ?: [0]))
            ->orderBy('b.bank_code')->get(['b.id', 'b.bank_code', 'b.account_no', 'b.f_active', 'k.bank_name'])
            ->map(fn ($b) => ['id' => (int) $b->id, 'code' => $b->bank_code, 'name' => trim(($b->bank_name ?: 'Bank') . ' ••' . substr(preg_replace('/\D/', '', (string) $b->account_no), -4)), 'active' => $b->f_active === null || (int) $b->f_active === 1, 'url' => $bf ? "#/rec/$bf/{$b->id}" : null])->all();
        $shops = DB::table('t_branches')->where('fk_id_ent', $ent)->where('fk_id_company', $id)->orderBy('shop_name')->get(['id', 'shop_no', 'shop_name', 'f_active'])
            ->map(fn ($s) => ['id' => (int) $s->id, 'name' => trim($s->shop_no . ' ' . $s->shop_name), 'active' => (bool) $s->f_active, 'url' => $sf ? "#/rec/$sf/{$s->id}" : null])->all();
        $brands = DB::table('cat_brands')->where('fk_id_ent', $ent)->where('fk_id_company_house', $id)->orderBy('brand_name')->get(['id', 'brand_name', 'f_active'])
            ->map(fn ($b) => ['id' => (int) $b->id, 'name' => (string) $b->brand_name, 'active' => (bool) $b->f_active, 'url' => '#/my-brands?b=' . $b->id])->all();
        $docs = (int) DB::table('sys_document_links')->whereIn('entity', ['cat_company_house', (string) RecordService::formOfTable('cat_company_house')])->where('entity_id', $id)->count();
        $people = DB::table('t_account_company_houses')->where('fk_company_house_id', $id)->where(fn ($w) => $w->whereNull('f_active')->orWhere('f_active', 1))->distinct()->pluck('fk_id_account')->map(fn ($x) => (int) $x)->diff(array_column($dirs, 'id'))->values();
        $others = DB::table('t_account')->whereIn('id', $people->all() ?: [0])->orderBy('account_code')->get(['id', 'account_code', 'first_name', 'sur_name'])
            ->map(fn ($a) => ['id' => (int) $a->id, 'code' => $a->account_code, 'name' => trim($a->first_name . ' ' . $a->sur_name), 'url' => "#/rec/$pf/{$a->id}"])->all();
        return ['company' => ['id' => $id, 'code' => $c->company_code ?? null, 'name' => trim((string) $c->company_name), 'reg' => $c->registration_no ?? null],
            'directors' => $dirs, 'people' => $others, 'banks' => $banks, 'shops' => $shops, 'brands' => $brands, 'documents' => $docs,
            'lists' => ['banks' => $bf ? "#/list/$bf?f[fk_id_company_house]=$id" : null, 'shops' => $sf ? "#/list/$sf?f[fk_id_company]=$id" : null, 'brands' => $brf ? "#/list/$brf?f[fk_id_company_house]=$id" : null]];
    }
}
