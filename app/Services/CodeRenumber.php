<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 04-12 17:55 (8.2f): person codes as 001, 002, 003 … – 101 → 001, 102 → 002, 104-SO → 004-SO (the leading 1 of a 3-digit number off,
 * always 3 digits, a word before or letters after the "-" kept: ADMIN-101 → ADMIN-001, 104-VA → 004-VA). A code made by mistake from the
 * 03-12 fill (80810 …) and a code used twice (001 three times) get the next free number. Nothing changes until the Owner presses Apply:
 * the screen shows every person old → new (each line can be changed), clashes in red; Apply renames them all together with the codes made
 * from them – a company hanging under the person (116-C1 → 016-C1) and the bank accounts of the person and of those companies
 * (116-HSBC1 → 016-HSBC1, 116-C1-HSBC1 → 016-C1-HSBC1) – found by their link to the person, not by the letters alone (three people had 001).
 * Every change is kept (sys_code_renames) and Undo puts every code back.
 */
class CodeRenumber
{
    private const RE = '/^(?:([A-Z]+)-)?(\d+)(?:-([A-Z0-9]+))?$/';

    private static function people(int $ent)
    {
        return DB::table('t_account')->where('fk_id_ent', $ent)->orderByRaw("CAST(REGEXP_SUBSTR(COALESCE(account_code,''), '[0-9]+') AS UNSIGNED), account_code, id")
            ->get(['id', 'account_code', 'first_name', 'sur_name', 'l_party_type', 'f_active']);
    }

    /** The suggestion for one code (null = keep as it is). */
    public static function suggestOne(string $code): ?array
    {
        $c = strtoupper(trim($code)); if (! preg_match(self::RE, $c, $m)) return null;
        [$word, $num, $tail] = [$m[1] ?? '', $m[2], $m[3] ?? ''];
        if (strlen($num) === 3 && $num[0] === '1') $n = '0' . substr($num, 1);
        elseif (strlen($num) < 3) $n = sprintf('%03d', (int) $num);
        elseif (strlen($num) === 3) $n = $num;
        else $n = null;      // too long (80810 …): the next free number
        return ['word' => $word, 'num' => $n, 'tail' => $tail];
    }

    private static function join(string $word, string $num, string $tail): string { return ($word !== '' ? $word . '-' : '') . $num . ($tail !== '' ? '-' . $tail : ''); }

    /** Every person with the suggested new code, clashes marked, and what else changes with it. */
    public static function preview(int $ent): array
    {
        $rows = []; $taken = []; $later = []; $cand = [];
        foreach (self::people($ent) as $p) {
            $old = strtoupper(trim((string) $p->account_code)); $s = $old === '' ? ['word' => '', 'num' => null, 'tail' => ''] : self::suggestOne($old);
            $cand[] = [$p, $old, $s, $s && $s['num'] !== null ? self::join($s['word'], $s['num'], $s['tail']) : null];
        }
        // the owner's series first (101 → 001 …), then codes already in the new form (an old 001 keeps it only while it is free), then the next free number
        usort($cand, fn ($x, $y) => [($x[3] !== null && $x[3] === $x[1]) ? 1 : 0, (int) $x[0]->id] <=> [($y[3] !== null && $y[3] === $y[1]) ? 1 : 0, (int) $y[0]->id]);
        foreach ($cand as [$p, $old, $s, $new]) {
            if ($new === null || isset($taken[$new])) { $later[] = [$p, $old, $s]; continue; }      // a second 001, or 80810…: the next free number below
            $taken[$new] = true; $rows[(int) $p->id] = [$p, $old, $new];
        }
        $next = function (string $word, string $tail) use (&$taken): string { for ($i = 1; $i < 1000; $i++) { $c = self::join($word, sprintf('%03d', $i), $tail); if (! isset($taken[$c])) { $taken[$c] = true; return $c; } } return ''; };
        foreach ($later as [$p, $old, $s]) $rows[(int) $p->id] = [$p, $old, $s ? $next($s['word'], $s['tail']) : ($old === '' ? $next('', '') : $old)];
        uasort($rows, fn ($x, $y) => [preg_replace('/\D/', '', $x[2]) === '' ? 9999 : (int) preg_replace('/\D.*$/', '', preg_replace('/^[A-Z]+-/', '', $x[2])), $x[2]] <=> [preg_replace('/\D/', '', $y[2]) === '' ? 9999 : (int) preg_replace('/\D.*$/', '', preg_replace('/^[A-Z]+-/', '', $y[2])), $y[2]]);      // shown 001, 002 … in order
        $out = []; $count = [];
        foreach ($rows as [$p, $old, $new]) $count[$new] = ($count[$new] ?? 0) + 1;
        foreach ($rows as [$p, $old, $new]) {
            $deps = $old !== '' && $new !== $old ? self::dependents($ent, (int) $p->id, $old) : ['companies' => [], 'banks' => []];
            $out[] = ['id' => (int) $p->id, 'name' => trim($p->first_name . ' ' . $p->sur_name), 'kind' => $p->l_party_type === 'C' ? 'Company' : 'Person', 'active' => (bool) $p->f_active,
                'old' => $old, 'new' => $new, 'change' => $new !== $old, 'clash' => ($count[$new] ?? 0) > 1, 'with' => count($deps['companies']) + count($deps['banks']),
                'with_list' => array_slice(array_merge(array_map(fn ($c) => $c[1] . ' → ' . self::swap($c[1], $old, $new), $deps['companies']), array_map(fn ($b) => $b[1] . ' → ' . self::swap($b[1], $old, $new), $deps['banks'])), 0, 6)];
        }
        $dups = collect($out)->groupBy('old')->filter(fn ($g, $k) => $k !== '' && $g->count() > 1)->map->count()->all();
        return ['rows' => $out, 'changes' => count(array_filter($out, fn ($r) => $r['change'])), 'dups_now' => $dups, 'history' => self::history($ent)];
    }

    private static function swap(string $code, string $old, string $new): string { return str_starts_with($code, $old . '-') ? $new . substr($code, strlen($old)) : $code; }

    /** Codes made from a person's code: companies he is a director of, bank accounts of him and of those companies – starting with "<old>-". */
    private static function dependents(int $ent, int $person, string $old): array
    {
        $like = str_replace(['%', '_'], ['\\%', '\\_'], $old) . '-%';
        $cos = DB::table('cat_company_house')->whereIn('fk_id_ent', [0, $ent])->where('company_code', 'like', $like)
            ->where(fn ($w) => $w->where('fk_director_1', $person)->orWhere('fk_director_2', $person)->orWhere('fk_director_3', $person))->get(['id', 'company_code'])->map(fn ($c) => [(int) $c->id, (string) $c->company_code])->all();
        $coIds = array_column($cos, 0);
        $banks = DB::table('t_account_banks')->where('bank_code', 'like', $like)->where(fn ($w) => $w->where('fk_id_account', $person)->when($coIds, fn ($x) => $x->orWhereIn('fk_id_company_house', $coIds)))
            ->get(['id', 'bank_code'])->map(fn ($b) => [(int) $b->id, (string) $b->bank_code])->all();
        return ['companies' => $cos, 'banks' => $banks];
    }

    /** Apply: [person id => new code]. Checked first (format, nobody twice); then all together, written down for Undo. */
    public static function apply(int $ent, array $map, ?int $by = null): array
    {
        $people = self::people($ent)->keyBy('id'); $final = [];
        foreach ($people as $id => $p) $final[(int) $id] = strtoupper(trim((string) $p->account_code));
        $changes = [];
        foreach ($map as $id => $new) { $id = (int) $id; $new = strtoupper(trim((string) $new)); if (! isset($final[$id]) || $new === '' || $new === $final[$id]) continue;
            if (! preg_match(AccountCode::RE, $new)) throw new \InvalidArgumentException("$new: up to 10 letters, numbers or \"-\".");
            $changes[$id] = [$final[$id], $new]; $final[$id] = $new; }
        if (! $changes) throw new \InvalidArgumentException('Nothing to change.');
        $twice = array_keys(array_filter(array_count_values(array_filter($final, fn ($c) => $c !== '')), fn ($n) => $n > 1));
        $twiceNow = array_values(array_filter($twice, fn ($c) => collect($changes)->contains(fn ($x) => $x[1] === $c)));
        if ($twiceNow) throw new \InvalidArgumentException('Used twice after the change: ' . implode(', ', array_slice($twiceNow, 0, 8)) . ' – give each person his own code.');
        return DB::transaction(function () use ($ent, $changes, $by) {
            $log = [];
            foreach ($changes as $id => [$old, $new]) {
                $deps = $old !== '' ? self::dependents($ent, $id, $old) : ['companies' => [], 'banks' => []];
                DB::table('t_account')->where('id', $id)->update(['account_code' => $new]); $log[] = ['t' => 't_account', 'c' => 'account_code', 'id' => $id, 'old' => $old, 'new' => $new];
                foreach ($deps['companies'] as [$cid, $code]) { $nc = self::swap($code, $old, $new); DB::table('cat_company_house')->where('id', $cid)->update(['company_code' => $nc]); $log[] = ['t' => 'cat_company_house', 'c' => 'company_code', 'id' => $cid, 'old' => $code, 'new' => $nc]; }
                foreach ($deps['banks'] as [$bid, $code]) { $nb = self::swap($code, $old, $new); DB::table('t_account_banks')->where('id', $bid)->update(['bank_code' => $nb]); $log[] = ['t' => 't_account_banks', 'c' => 'bank_code', 'id' => $bid, 'old' => $code, 'new' => $nb]; }
            }
            $rid = (int) DB::table('sys_code_renames')->insertGetId(['fk_id_ent' => $ent, 'people' => count($changes), 'rows' => count($log), 'log_json' => json_encode($log), 'created_by' => $by, 'created_at' => now()]);
            Audit::log('t_account', null, 'UPDATE', ['codes_renamed' => count($changes), 'with' => count($log) - count($changes), 'batch' => $rid], 'Person codes 001, 002 …', $ent);
            return ['id' => $rid, 'people' => count($changes), 'with' => count($log) - count($changes), 'message' => count($changes) . ' person code' . (count($changes) === 1 ? '' : 's') . ' changed' . (count($log) > count($changes) ? ', with ' . (count($log) - count($changes)) . ' company and bank code' . (count($log) - count($changes) === 1 ? '' : 's') . ' made from them' : '') . '. Undo puts every code back.'];
        });
    }

    public static function undo(int $ent, int $id): array
    {
        $r = DB::table('sys_code_renames')->where('id', $id)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Not found.');
        if ($r->undone_at) throw new \InvalidArgumentException('Already undone.');
        return DB::transaction(function () use ($r, $ent) {
            $back = 0; $kept = 0;
            foreach (array_reverse(json_decode((string) $r->log_json, true) ?: []) as $l) { $n = DB::table($l['t'])->where('id', $l['id'])->where($l['c'], $l['new'])->update([$l['c'] => $l['old']]); $n ? $back++ : $kept++; }
            DB::table('sys_code_renames')->where('id', $r->id)->update(['undone_at' => now()]);
            Audit::log('t_account', null, 'RESTORE', ['codes_back' => $back, 'kept' => $kept, 'batch' => (int) $r->id], 'Person codes – undone', $ent);
            return ['message' => "$back code" . ($back === 1 ? '' : 's') . ' back as they were' . ($kept ? " · $kept changed by somebody since – left as they are" : '') . '.'];
        });
    }

    private static function history(int $ent): array
    {
        return DB::table('sys_code_renames')->where('fk_id_ent', $ent)->orderByDesc('id')->limit(10)->get(['id', 'people', 'rows', 'created_at', 'undone_at'])->map(fn ($r) => (array) $r)->all();
    }
}
