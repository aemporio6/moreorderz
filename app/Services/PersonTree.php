<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 03-12 23:55: everything hangs on the person's code. Person 116 → his companies 116-C1, 116-C2 … → their bank accounts 116-C1-HSBC1 …;
 * his own bank accounts stay 116-HSBC1. One page shows everything under one person: companies (with his share), each company's banks, brands and
 * shops, his own banks, his partner account. Codes are made by themselves (nightly and when a company is saved), can be changed by the owner,
 * and a code already given is never changed by the system.
 */
class PersonTree
{
    public const RE = '/^[A-Z0-9][A-Z0-9-]{0,23}$/';

    /** The person a company belongs to: the director with the largest share (the first one when they are equal or not given). */
    public static function mainDirector(object $c): ?int
    {
        $best = null; $top = -1.0;
        foreach ([1, 2, 3] as $i) { $d = (int) ($c->{"fk_director_$i"} ?? 0); if (! $d) continue; $s = (float) ($c->{"director_{$i}_share"} ?? 0); if ($s > $top) { $top = $s; $best = $d; } }
        return $best;
    }

    private static function companies(int $ent) { return DB::table('cat_company_house')->whereIn('fk_id_ent', [0, $ent])->where(fn ($w) => $w->whereNull('f_external')->orWhere('f_external', 0)); }

    /** A code for every company that has none: <person code>-C<n>. Returns how many were made. */
    public static function fill(int $ent): int
    {
        $n = 0;
        foreach (self::companies($ent)->where(fn ($w) => $w->whereNull('company_code')->orWhere('company_code', ''))->orderBy('id')->get() as $c) {
            $p = self::mainDirector($c); if (! $p) continue; $base = strtoupper(trim((string) DB::table('t_account')->where('id', $p)->value('account_code'))); if ($base === '') continue;
            for ($i = 1; $i < 500; $i++) { $code = substr($base, 0, 18) . '-C' . $i; if (! self::companies($ent)->where('company_code', $code)->exists()) break; }
            DB::table('cat_company_house')->where('id', $c->id)->update(['company_code' => $code]); $n++;
            try { if ($f = RecordService::formOfTable('cat_company_house')) SearchIndex::put($f, 'cat_company_house', (int) $c->id, $ent); } catch (\Throwable $e) { }
        }
        return $n;
    }

    public static function setCode(int $ent, int $companyId, string $code): string
    {
        $code = strtoupper(trim($code)); if (! preg_match(self::RE, $code)) throw new \InvalidArgumentException('Company code: up to 24 letters, numbers or "-" (for example 116-C1).');
        $c = self::companies($ent)->where('id', $companyId)->first(['id', 'company_code']) ?? throw new \InvalidArgumentException('Company not found.');
        if (self::companies($ent)->where('company_code', $code)->where('id', '<>', $companyId)->exists()) throw new \InvalidArgumentException("$code is already the code of another company.");
        DB::table('cat_company_house')->where('id', $companyId)->update(['company_code' => $code]); Audit::log('cat_company_house', $companyId, 'UPDATE', ['company_code' => [$c->company_code, $code]], 'Owner changed the company code', $ent);
        return "The company code is now $code.";
    }

    /** A bank account of a company takes the company's code: 116-C1-HSBC1 (asked for per account – a code already given is not changed by itself). */
    public static function recodeBank(int $ent, int $bankId): string
    {
        $b = BankAttach::q($ent)->leftJoin('cat_banks as k', 'k.id', '=', 'b.fk_bank_id')->where('b.id', $bankId)->first(['b.id', 'b.bank_code', 'b.fk_id_company_house', 'k.bank_name']) ?? throw new \InvalidArgumentException('Bank account not found.');
        $cc = $b->fk_id_company_house ? trim((string) DB::table('cat_company_house')->where('id', $b->fk_id_company_house)->value('company_code')) : ''; if ($cc === '') throw new \InvalidArgumentException('This bank account is not attached to a company with a code.');
        if (str_starts_with((string) $b->bank_code, $cc . '-')) return "{$b->bank_code} is already under $cc.";
        $base = substr($cc . '-' . BankCodes::short($b->bank_name), 0, 21); for ($i = 1; $i < 999; $i++) { $code = $base . $i; if (! BankAttach::q($ent)->where('b.bank_code', $code)->exists()) break; }
        DB::table('t_account_banks')->where('id', $bankId)->update(['bank_code' => $code]); Audit::log('t_account_banks', $bankId, 'UPDATE', ['bank_code' => [$b->bank_code, $code]], 'Re-coded under its company', $ent);
        return "The code is now $code.";
    }

    private static function bankRow(object $b): array
    {
        return ['id' => (int) $b->id, 'code' => $b->bank_code, 'bank' => $b->bank_name ?: 'Bank not set', 'number' => OwnerOptions::mask($b->account_no ?: $b->iban_no), 'active' => (bool) $b->f_active, 'merged' => (bool) $b->fk_merged_into];
    }

    /** The people of the company with what hangs under each: companies, banks. $q = code or name. */
    public static function list(int $ent, ?string $q = null): array
    {
        $cos = self::companies($ent)->get(['id', 'fk_director_1', 'fk_director_2', 'fk_director_3']); $n = [];
        foreach ($cos as $c) foreach ([1, 2, 3] as $i) if ($d = (int) $c->{"fk_director_$i"}) $n[$d] = ($n[$d] ?? 0) + 1;
        $banks = DB::table('t_account_banks')->groupBy('fk_id_account')->selectRaw('fk_id_account a, COUNT(*) n')->pluck('n', 'a');
        $rows = DB::table('t_account')->where('fk_id_ent', $ent)->where(fn ($w) => $w->whereNull('record_status')->orWhere('record_status', '<>', 'DRAFT'))
            ->when(($s = trim((string) $q)) !== '', fn ($x) => $x->where(fn ($w) => $w->where('account_code', 'like', addcslashes($s, '%_\\') . '%')->orWhereRaw("CONCAT_WS(' ', first_name, sur_name) like ?", ['%' . addcslashes($s, '%_\\') . '%'])))
            ->orderByRaw('CAST(account_code AS UNSIGNED), account_code')->limit(2000)->get(['id', 'account_code', 'first_name', 'sur_name', 'l_party_type']);
        $out = $rows->map(fn ($a) => ['id' => (int) $a->id, 'code' => $a->account_code, 'name' => trim($a->first_name . ' ' . $a->sur_name), 'kind' => $a->l_party_type === 'C' ? 'Company' : 'Person', 'companies' => (int) ($n[$a->id] ?? 0), 'banks' => (int) ($banks[$a->id] ?? 0)])->all();
        usort($out, fn ($a, $b) => ($b['companies'] + $b['banks'] > 0) <=> ($a['companies'] + $a['banks'] > 0) ?: 0);      // who has something under him first, then by code
        return ['rows' => $out, 'companies_without_code' => (int) self::companies($ent)->where(fn ($w) => $w->whereNull('company_code')->orWhere('company_code', ''))->count()];
    }

    /** By code: "116" → the person; "116-C1" → the person the company belongs to. */
    public static function idOf(int $ent, string $code): ?int
    {
        $code = strtoupper(trim($code)); if ($code === '') return null;
        if ($p = DB::table('t_account')->where('fk_id_ent', $ent)->whereRaw('UPPER(account_code) = ?', [$code])->value('id')) return (int) $p;
        $c = self::companies($ent)->where('company_code', $code)->first(); return $c ? self::mainDirector($c) : null;
    }

    /** Everything under one person. */
    public static function tree(int $ent, int $personId): array
    {
        $a = DB::table('t_account')->where('id', $personId)->where('fk_id_ent', $ent)->first(['id', 'account_code', 'first_name', 'sur_name', 'l_party_type']) ?? throw new \InvalidArgumentException('This person is not in this company.');
        $bq = fn () => DB::table('t_account_banks as b')->leftJoin('cat_banks as k', 'k.id', '=', 'b.fk_bank_id')->select(['b.id', 'b.bank_code', 'b.account_no', 'b.iban_no', 'b.f_active', 'b.fk_merged_into', 'b.fk_id_company_house', 'k.bank_name']);
        $cform = RecordService::formOfTable('cat_company_house'); $bform = RecordService::formOfTable('cat_brands'); $sform = RecordService::formOfTable('t_branches'); $companies = [];
        foreach (self::companies($ent)->where(fn ($w) => $w->where('fk_director_1', $personId)->orWhere('fk_director_2', $personId)->orWhere('fk_director_3', $personId))->orderBy('company_code')->orderBy('company_name')->get() as $c) {
            $share = null; foreach ([1, 2, 3] as $i) if ((int) $c->{"fk_director_$i"} === $personId) $share = $c->{"director_{$i}_share"} !== null ? (float) $c->{"director_{$i}_share"} : null;
            $linked = DB::table('t_account_bank_links')->where('kind', 'COMPANY')->where('ref_id', $c->id)->pluck('fk_id_bank')->all();
            $others = []; foreach ([1, 2, 3] as $i) if (($d = (int) $c->{"fk_director_$i"}) && $d !== $personId) $others[] = ['id' => $d, 'name' => PartnerService::name($d), 'share' => $c->{"director_{$i}_share"} !== null ? (float) $c->{"director_{$i}_share"} : null];
            $companies[] = ['id' => (int) $c->id, 'code' => $c->company_code, 'name' => trim((string) $c->company_name), 'reg' => $c->registration_no, 'share' => $share, 'main' => self::mainDirector($c) === $personId, 'with' => $others, 'url' => $cform ? "#/rec/$cform/{$c->id}" : null,
                'banks' => $bq()->where(fn ($w) => $w->where('b.fk_id_company_house', $c->id)->orWhereIn('b.id', $linked ?: [0]))->orderBy('b.bank_code')->get()->map(fn ($b) => self::bankRow($b) + ['recode' => $c->company_code && ! str_starts_with((string) $b->bank_code, $c->company_code . '-')])->all(),
                'brands' => DB::table('cat_brands')->where('fk_id_ent', $ent)->where('fk_id_company_house', $c->id)->where('f_active', 1)->orderBy('brand_name')->get(['id', 'brand_name'])->map(fn ($b) => ['id' => (int) $b->id, 'name' => trim((string) $b->brand_name), 'url' => '#/my-brands?b=' . $b->id])->all(),
                'shops' => DB::table('t_branches')->where('fk_id_ent', $ent)->where('fk_id_company', $c->id)->orderBy('shop_name')->get(['id', 'shop_name', 'f_active'])->map(fn ($s) => ['id' => (int) $s->id, 'name' => $s->shop_name, 'active' => (bool) $s->f_active, 'url' => $sform ? "#/rec/$sform/{$s->id}" : null])->all()];
        }
        $own = $bq()->where('b.fk_id_account', $personId)->where(fn ($w) => $w->whereNull('b.fk_id_company_house')->orWhere('b.fk_id_company_house', 0))->orderBy('b.bank_code')->get()->map(fn ($b) => self::bankRow($b))->all();
        $partner = DB::table('fin_investor_agreements')->where('company_id', $ent)->where('investor_id', $personId)->exists() || DB::table('fin_investor_ledger')->where('company_id', $ent)->where('investor_id', $personId)->exists();
        $pform = RecordService::formOfTable('t_account');
        return ['handover' => Handover::of($ent, $personId) /* THE BIG PLAN 8.1f */, 'can_handover' => ($u = \Illuminate\Support\Facades\Auth::user()) ? Perm::has($u, 'admin.mergeDo') : false, 'person' => ['id' => (int) $a->id, 'code' => $a->account_code, 'name' => trim($a->first_name . ' ' . $a->sur_name), 'kind' => $a->l_party_type === 'C' ? 'Company' : 'Person', 'url' => $pform ? "#/rec/$pform/{$a->id}" : null, 'partner' => $partner ? '#/partners/' . $a->id : null],
            'companies' => $companies, 'banks' => $own,
            'counts' => ['companies' => count($companies), 'banks' => count($own) + array_sum(array_map(fn ($c) => count($c['banks']), $companies)), 'brands' => array_sum(array_map(fn ($c) => count($c['brands']), $companies)), 'shops' => array_sum(array_map(fn ($c) => count($c['shops']), $companies))]];
    }
}
