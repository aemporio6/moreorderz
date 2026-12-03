<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 03-12 19:23: a bank account is never forced onto a person. For each one the owner chooses: leave it as it is, or attach it to
 * brands, companies and people – as many as it serves. Bank accounts whose person is no longer in the people list (deleted in the old tool)
 * are shown too, as "no person", with the same choices.
 */
class BankAttach
{
    public const KINDS = ['BRAND' => 'cat_brands', 'COMPANY' => 'cat_company_house', 'PERSON' => 't_account'];

    /** The company that sees bank accounts without a person: the first one (they came from the old tool). */
    public static function main(): int { static $m = null; return $m ??= (int) (DB::table('t_account')->where('fk_id_ent', '>', 0)->min('fk_id_ent') ?: 1); }

    /** Bank accounts of this company (b = t_account_banks, a = its person when there is one). */
    public static function q(int $ent)
    {
        return DB::table('t_account_banks as b')->leftJoin('t_account as a', 'a.id', '=', 'b.fk_id_account')
            ->where(fn ($w) => $w->where('a.fk_id_ent', $ent)->when($ent === self::main(), fn ($x) => $x->orWhereNull('a.id')));
    }

    /** What may be chosen. */
    public static function options(int $ent): array
    {
        $how = Choices::get('PEOPLE_SHOWN_AS', $ent);
        return ['brands' => DB::table('cat_brands')->where('fk_id_ent', $ent)->where('f_active', 1)->orderByDesc('f_own')->orderBy('brand_name')->get(['id', 'brand_name'])->map(fn ($b) => ['id' => (int) $b->id, 'name' => trim((string) $b->brand_name)])->all(),
            'companies' => DB::table('cat_company_house')->whereIn('fk_id_ent', [0, $ent])->where('f_active', 1)->orderBy('company_name')->get(['id', 'company_name'])->map(fn ($c) => ['id' => (int) $c->id, 'name' => trim((string) $c->company_name)])->all(),
            'persons' => DB::table('t_account')->where('fk_id_ent', $ent)->where(fn ($w) => $w->whereNull('record_status')->orWhere('record_status', '<>', 'DRAFT'))->orderBy('first_name')->orderBy('sur_name')->limit(3000)->get(['id', 'account_code', 'first_name', 'sur_name'])
                ->map(fn ($a) => ['id' => (int) $a->id, 'name' => trim(implode(' · ', array_filter([trim((string) $a->account_code), $how === 'CODE' && trim((string) $a->account_code) !== '' ? null : trim($a->first_name . ' ' . $a->sur_name)])))])->all()];
    }

    /** [bank id => [[kind, id, name], …]] */
    public static function links(int $ent, array $bankIds): array
    {
        $rows = DB::table('t_account_bank_links')->whereIn('fk_id_bank', $bankIds ?: [0])->orderBy('id')->get(['fk_id_bank', 'kind', 'ref_id']); if ($rows->isEmpty()) return [];
        $o = self::options($ent); $name = ['BRAND' => array_column($o['brands'], 'name', 'id'), 'COMPANY' => array_column($o['companies'], 'name', 'id'), 'PERSON' => array_column($o['persons'], 'name', 'id')]; $out = [];
        foreach ($rows as $r) $out[$r->fk_id_bank][] = ['kind' => $r->kind, 'id' => (int) $r->ref_id, 'name' => $name[$r->kind][$r->ref_id] ?? ('#' . $r->ref_id)];
        return $out;
    }

    /** $d: brands[], companies[], persons[] (ids) and / or leave (true = leave it as it is: nothing attached, not asked again). */
    public static function set(int $ent, int $id, array $d): string
    {
        $b = self::q($ent)->where('b.id', $id)->first(['b.id', 'b.bank_code', 'b.fk_id_company_house', 'b.f_left_as_is']) ?? throw new \InvalidArgumentException('Bank account not found.');
        $o = self::options($ent); $ok = ['BRAND' => array_column($o['brands'], 'id'), 'COMPANY' => array_column($o['companies'], 'id'), 'PERSON' => array_column($o['persons'], 'id')];
        $want = []; foreach (['BRAND' => 'brands', 'COMPANY' => 'companies', 'PERSON' => 'persons'] as $k => $f) foreach (array_unique(array_map('intval', (array) ($d[$f] ?? []))) as $ref) {
            if (! in_array($ref, $ok[$k], true)) throw new \InvalidArgumentException('One of the chosen ' . strtolower($f) . ' is not in this company.'); $want[] = [$k, $ref]; }
        $leave = ! empty($d['leave']); if ($leave) $want = [];
        $before = DB::table('t_account_bank_links')->where('fk_id_bank', $id)->get(['kind', 'ref_id'])->map(fn ($r) => $r->kind . ':' . $r->ref_id)->all(); $after = array_map(fn ($w) => $w[0] . ':' . $w[1], $want);
        DB::transaction(function () use ($id, $want, $leave, $b) {
            DB::table('t_account_bank_links')->where('fk_id_bank', $id)->delete();
            foreach ($want as [$k, $ref]) DB::table('t_account_bank_links')->insert(['fk_id_bank' => $id, 'kind' => $k, 'ref_id' => $ref, 'created_by' => Context::userId(), 'created_at' => now()]);
            $co = array_values(array_filter($want, fn ($w) => $w[0] === 'COMPANY'));      // the one-company field other screens read follows the first company
            DB::table('t_account_banks')->where('id', $id)->update(['f_left_as_is' => (int) ($leave || ! $want ? $leave : 0), 'fk_id_company_house' => $co ? (in_array((int) $b->fk_id_company_house, array_column($co, 1), true) ? $b->fk_id_company_house : $co[0][1]) : null]);
        });
        Audit::log('t_account_banks', $id, 'UPDATE', ['attached_to' => [implode(', ', $before), implode(', ', $after)], 'left_as_is' => [(int) $b->f_left_as_is, (int) $leave]], 'Owner: bank account attached', $ent);
        foreach ($want as [$k, $ref]) Learn::note($ent, 'bank.attach', self::learnKey($id), $k . ':' . $ref);
        if ($leave) Learn::note($ent, 'bank.attach', self::learnKey($id), 'LEAVE');
        return $leave ? "{$b->bank_code} is left as it is." : ($want ? "{$b->bank_code} is attached to " . count($want) . ' ' . (count($want) === 1 ? 'place' : 'places') . '.' : "{$b->bank_code} is attached to nothing now.");
    }

    /** What the system learns a choice under: the bank's name (accounts of the same bank tend to go the same way). */
    public static function learnKey(int $bankId): string
    {
        return mb_strtolower(trim((string) DB::table('t_account_banks as b')->leftJoin('cat_banks as k', 'k.id', '=', 'b.fk_bank_id')->where('b.id', $bankId)->value('k.bank_name'))) ?: 'bank';
    }
}
