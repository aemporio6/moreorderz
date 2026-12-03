<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 03-12: people are known by their code, not their name – and so are their bank accounts.
 * Bank account code = <person code>-<bank letters><n>, e.g. 12-HSBC1, 7-EX-WISE2. Made by itself for every account that has none (on the
 * Owner options page and every night); the owner can change it there. Unique per company.
 */
class BankCodes
{
    public const RE = '/^[A-Z0-9][A-Z0-9-]{0,23}$/';

    public static function short(?string $bank): string
    {
        $w = preg_split('/[^A-Za-z0-9]+/', strtoupper((string) $bank), -1, PREG_SPLIT_NO_EMPTY) ?: ['BANK'];
        $w = array_values(array_filter($w, fn ($x) => ! in_array($x, ['BANK', 'THE', 'OF', 'PLC', 'LTD', 'LIMITED', 'UK'], true))) ?: ['BANK'];
        return count($w) > 1 && strlen($w[0]) <= 4 ? substr($w[0] . $w[1], 0, 6) : substr($w[0], 0, 6);
    }

    /** Codes for every bank account without one. Returns how many were made. */
    public static function fill(?int $ent = null): int
    {
        $rows = DB::table('t_account_banks as b')->join('t_account as a', 'a.id', '=', 'b.fk_id_account')->leftJoin('cat_banks as k', 'k.id', '=', 'b.fk_bank_id')
            ->where(fn ($w) => $w->whereNull('b.bank_code')->orWhere('b.bank_code', ''))->when($ent, fn ($q) => $q->where('a.fk_id_ent', $ent))
            ->orderBy('b.id')->get(['b.id', 'a.id as acc', 'a.fk_id_ent', 'a.account_code', 'k.bank_name']);
        $n = 0;
        foreach ($rows as $r) {
            $base = strtoupper(trim((string) $r->account_code)) ?: 'P' . $r->acc; $base = substr($base . '-' . self::short($r->bank_name), 0, 21);
            for ($i = 1; $i < 999; $i++) { $c = $base . $i;
                if (! DB::table('t_account_banks as b')->join('t_account as a', 'a.id', '=', 'b.fk_id_account')->where('a.fk_id_ent', $r->fk_id_ent)->where('b.bank_code', $c)->exists()) break; }
            DB::table('t_account_banks')->where('id', $r->id)->update(['bank_code' => $c]); $n++;
        }
        return $n;
    }

    public static function set(int $ent, int $id, string $code): string
    {
        $code = strtoupper(trim($code)); if (! preg_match(self::RE, $code)) throw new \InvalidArgumentException('Bank code: up to 24 letters, numbers or "-" (for example 12-HSBC1).');
        $own = DB::table('t_account_banks as b')->join('t_account as a', 'a.id', '=', 'b.fk_id_account')->where('b.id', $id)->where('a.fk_id_ent', $ent)->first(['b.bank_code']) ?? throw new \InvalidArgumentException('Bank account not found.');
        if (DB::table('t_account_banks as b')->join('t_account as a', 'a.id', '=', 'b.fk_id_account')->where('a.fk_id_ent', $ent)->where('b.bank_code', $code)->where('b.id', '<>', $id)->exists()) throw new \InvalidArgumentException("$code is already used by another bank account.");
        DB::table('t_account_banks')->where('id', $id)->update(['bank_code' => $code]);
        Audit::log('t_account_banks', $id, 'UPDATE', ['bank_code' => [$own->bank_code, $code]], 'Owner changed the bank code', $ent);
        return "The code is now $code.";
    }

    /** Merge: $from is the same account as $into (e.g. it came twice from the old tool). $from is switched off and points to $into; nothing is deleted. */
    public static function merge(int $ent, int $from, int $into): string
    {
        if ($from === $into) throw new \InvalidArgumentException('Choose two different bank accounts.');
        $q = fn ($id) => DB::table('t_account_banks as b')->join('t_account as a', 'a.id', '=', 'b.fk_id_account')->where('b.id', $id)->where('a.fk_id_ent', $ent)->first(['b.id', 'b.bank_code', 'b.f_active', 'b.fk_merged_into', 'b.fk_id_fin_bank', 'b.fk_id_company_house']);
        $f = $q($from) ?? throw new \InvalidArgumentException('Bank account not found.'); $t = $q($into) ?? throw new \InvalidArgumentException('Bank account to merge into not found.');
        if ($t->fk_merged_into) throw new \InvalidArgumentException('That account is itself merged into another one – merge into that one.');
        $set = ['fk_merged_into' => $into, 'f_active' => 0];
        if ($f->fk_id_fin_bank && ! $t->fk_id_fin_bank) { DB::table('t_account_banks')->where('id', $into)->update(['fk_id_fin_bank' => $f->fk_id_fin_bank]); $set['fk_id_fin_bank'] = null; }      // the Money link moves with it
        if ($f->fk_id_company_house && ! $t->fk_id_company_house) DB::table('t_account_banks')->where('id', $into)->update(['fk_id_company_house' => $f->fk_id_company_house]);
        DB::table('t_account_banks')->where('fk_merged_into', $from)->update(['fk_merged_into' => $into]);      // what was merged into $from follows
        DB::table('t_account_banks')->where('id', $from)->update($set);
        Audit::log('t_account_banks', $from, 'UPDATE', ['merged_into' => [null, $into], 'f_active' => [(int) $f->f_active, 0]], "Merged into {$t->bank_code}", $ent);
        return "{$f->bank_code} is merged into {$t->bank_code} – it is kept (switched off) and can be split again.";
    }

    public static function split(int $ent, int $id): string
    {
        $b = DB::table('t_account_banks as b')->join('t_account as a', 'a.id', '=', 'b.fk_id_account')->where('b.id', $id)->where('a.fk_id_ent', $ent)->first(['b.bank_code', 'b.fk_merged_into']) ?? throw new \InvalidArgumentException('Bank account not found.');
        if (! $b->fk_merged_into) throw new \InvalidArgumentException('This bank account is not merged.');
        DB::table('t_account_banks')->where('id', $id)->update(['fk_merged_into' => null, 'f_active' => 1]);
        Audit::log('t_account_banks', $id, 'UPDATE', ['merged_into' => [$b->fk_merged_into, null], 'f_active' => [0, 1]], 'Split again', $ent);
        return "{$b->bank_code} is its own bank account again.";
    }
}
