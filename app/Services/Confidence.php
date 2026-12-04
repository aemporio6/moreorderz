<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * THE BIG PLAN 3.1 (owner 04-12-2026): ONE confidence scale for every automatic step – bank lines, payouts, sale SKUs, the kind of a file,
 * where a capture goes. Each step gives a score 0–100 and its reason:
 *   SURE   (≥ Settings › Choices CONF_SURE, 90)   → done by itself, shown here with its reason (and its Undo / reversing step);
 *   LIKELY (≥ CONF_LIKELY, 60)                     → suggested – one press "Accept" (or "Not this");
 *   ASK    (below)                                 → the tool does not guess, a person decides.
 * Every answer teaches it: an accepted SKU becomes a remembered alias (next time SURE), an accepted file place is learned (Learn),
 * a bank payee keeps its category (BankCategoryHint). A step never moves money past the approvals: what it books is what was already
 * booked or confirmed (a payout of a confirmed statement, a payment already made) – a suggestion only links.
 * The rows also give 3.2 "done by itself" its figure.
 */
class Confidence
{
    public const LEVELS = ['SURE' => 'Sure – done by itself', 'LIKELY' => 'Fairly sure – suggested', 'ASK' => 'Not sure – asked'];
    public const AREAS = ['bank' => 'Bank line', 'payout' => 'Marketplace payout', 'sku' => 'Sale SKU', 'file' => 'Kind of a file / where it goes'];

    public static function sure(?int $ent = null): int { return (int) (Choices::get('CONF_SURE', $ent ?? (Context::ent() ?: null)) ?: 90); }
    public static function likely(?int $ent = null): int { return (int) (Choices::get('CONF_LIKELY', $ent ?? (Context::ent() ?: null)) ?: 60); }
    public static function level(int $score, ?int $ent = null): string { return $score >= self::sure($ent) ? 'SURE' : ($score >= self::likely($ent) ? 'LIKELY' : 'ASK'); }

    /** Record what a step did / suggests / asks – one row per thing (area + key), updated when it comes again. Returns the level. */
    public static function note(int $ent, string $area, string $key, int $score, string $title, string $reason, ?string $refType = null, ?int $refId = null, ?array $suggest = null, ?string $done = null): string
    {
        $lv = self::level($score, $ent); $result = $done ?? ['SURE' => 'AUTO', 'LIKELY' => 'SUGGESTED', 'ASK' => 'ASKED'][$lv];
        $w = ['fk_id_ent' => $ent, 'area' => $area, 'ref_key' => mb_substr($key, 0, 190)];
        $was = DB::table('sys_auto_steps')->where($w)->first();
        if ($was && in_array($was->result, ['ACCEPTED', 'REJECTED', 'BY_HAND'], true) && $result !== 'AUTO') return $lv;      // a person already answered – never asked again
        $row = ['ref_type' => $refType, 'ref_id' => $refId, 'score' => max(0, min(100, $score)), 'level' => $lv, 'result' => $result, 'title' => mb_substr($title, 0, 255), 'reason' => mb_substr($reason, 0, 255),
            'suggest_json' => $suggest ? json_encode($suggest) : null, 'updated_at' => now()];
        if ($was) DB::table('sys_auto_steps')->where('id', $was->id)->update($row); else DB::table('sys_auto_steps')->insert($w + $row + ['created_at' => now()]);
        return $lv;
    }

    /** A step that was asked / suggested was done by a person in its own screen: it is closed here too. */
    public static function byHand(int $ent, string $area, string $key, ?int $by = null): void
    {
        DB::table('sys_auto_steps')->where(['fk_id_ent' => $ent, 'area' => $area, 'ref_key' => mb_substr($key, 0, 190)])->whereIn('result', ['SUGGESTED', 'ASKED'])->update(['result' => 'BY_HAND', 'resolved_at' => now(), 'resolved_by' => $by, 'updated_at' => now()]);
    }

    public static function page(int $ent, array $f = []): array
    {
        $q = DB::table('sys_auto_steps')->where('fk_id_ent', $ent)->orderByRaw("FIELD(result,'SUGGESTED','ASKED') DESC")->orderByDesc('updated_at');
        if (! empty($f['area'])) $q->where('area', $f['area']); if (! empty($f['result'])) $q->where('result', strtoupper($f['result']));
        $rows = $q->limit(300)->get()->map(fn ($r) => ['id' => (int) $r->id, 'area' => $r->area, 'area_name' => self::AREAS[$r->area] ?? $r->area, 'score' => (int) $r->score, 'level' => $r->level, 'result' => $r->result,
            'title' => $r->title, 'reason' => $r->reason, 'at' => (string) $r->updated_at, 'can_accept' => $r->result === 'SUGGESTED' && $r->suggest_json, 'link' => self::link($r)])->all();
        $today = DB::table('sys_auto_steps')->where('fk_id_ent', $ent)->where('updated_at', '>=', today())->groupBy('result')->selectRaw('result, COUNT(*) n')->pluck('n', 'result');
        return ['straight' => StraightThrough::summary($ent), 'rows' => $rows, 'sure' => self::sure($ent), 'likely' => self::likely($ent), 'today' => $today, 'areas' => self::AREAS, 'levels' => self::LEVELS];
    }

    private static function link(object $r): ?string
    {
        return match ($r->area) { 'bank', 'payout' => '#/bank', 'sku' => '#/sales?unmatched=1', 'file' => $r->ref_id ? '#/import' : null, default => null };
    }

    /** One press on a suggestion: do what was suggested – and teach it. */
    public static function accept(object $u, int $ent, int $id): array
    {
        $r = DB::table('sys_auto_steps')->where('id', $id)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Not found.');
        if ($r->result !== 'SUGGESTED' || ! $r->suggest_json) throw new \InvalidArgumentException('This is not waiting for an answer any more.');
        $s = json_decode((string) $r->suggest_json, true) ?: [];
        $msg = match ($r->area) {
            'bank', 'payout' => self::acceptBank($ent, (int) $r->ref_id, $s),
            'sku' => self::acceptSku($u, $ent, $s),
            'file' => Intake::decide($ent, (int) $r->ref_id, ['action' => $s['action'] ?? 'attach', 'entity' => $s['entity'] ?? '', 'entity_id' => (int) ($s['entity_id'] ?? 0), 'category' => $s['category'] ?? null, 'kind' => $s['kind'] ?? null], $u)['message'],
            default => throw new \InvalidArgumentException('Nothing to do.'),
        };
        DB::table('sys_auto_steps')->where('id', $id)->update(['result' => 'ACCEPTED', 'resolved_at' => now(), 'resolved_by' => $u->id, 'updated_at' => now()]);
        return ['message' => $msg];
    }

    public static function reject(object $u, int $ent, int $id): array
    {
        $n = DB::table('sys_auto_steps')->where('id', $id)->where('fk_id_ent', $ent)->whereIn('result', ['SUGGESTED', 'ASKED'])->update(['result' => 'REJECTED', 'resolved_at' => now(), 'resolved_by' => $u->id, 'updated_at' => now()]);
        if (! $n) throw new \InvalidArgumentException('This is not waiting for an answer any more.');
        return ['message' => 'Not suggested again – do it on its own screen.'];
    }

    private static function acceptBank(int $ent, int $lineId, array $s): string
    {
        $l = DB::table('fin_bank_transactions')->where('id', $lineId)->where('company_id', $ent)->first() ?? throw new \InvalidArgumentException('Bank line not found.');
        if ($l->match_status !== 'UNMATCHED') throw new \InvalidArgumentException('This bank line is already matched.');
        if (($s['type'] ?? '') === 'PAYOUT') { MoneyService::matchPayout($ent, $lineId, (int) $s['branch'], (string) $s['pay_key']); return 'Matched to the payout.'; }
        if (in_array($s['type'] ?? '', ['PAYMENT', 'EXPENSE'], true)) { MoneyService::linkExisting($ent, $lineId, (string) $s['type'], (int) $s['id']); return 'Matched to the ' . strtolower((string) $s['type']) . '.'; }
        throw new \InvalidArgumentException('Nothing to match.');
    }

    private static function acceptSku(object $u, int $ent, array $s): string
    {
        $sku = (string) ($s['product_sku'] ?? ''); $n = 0;
        foreach (DB::table('t_sales')->where('fk_id_ent', $ent)->where('sale_source', 'unmatched')->where('status', 'Pending')->where('f_locked', 0)->where('fk_id_marketplace', (int) ($s['marketplace'] ?? 0))
            ->whereRaw('LOWER(TRIM(sku)) = ?', [mb_strtolower(trim((string) $s['sale_sku']))])->pluck('id') as $sid) { SalesImport::link((int) $sid, $sku, $u); $n++; }
        if (! $n) {      // no line waiting (a later import, or confirmed): remember it for the next import
            DB::table('mo_sku_aliases')->updateOrInsert(['fk_id_ent' => $ent, 'fk_id_marketplace' => (int) ($s['marketplace'] ?? 0), 'kind' => 'SKU', 'alias_key' => mb_substr(mb_strtolower(trim((string) $s['sale_sku'])), 0, 190)],
                ['fk_id_product' => (int) $s['product'], 'created_by' => $u->id, 'updated_at' => now(), 'created_at' => now()]);
        }
        return $n ? "Linked $n sale line" . ($n === 1 ? '' : 's') . " to $sku – remembered for the next import." : "Remembered: {$s['sale_sku']} = $sku from the next import on.";
    }

    // ---------------- the scores of each step (one table, so every step uses the same scale) ----------------
    /** Sale SKU → product, by how it was found. */
    public static function skuScore(string $how): int
    {
        return match (true) { $how === 'exact' => 100, $how === 'alias' => 97, $how === 'listing SKU' => 95, str_starts_with($how, 'ASIN') => 92, $how === 'SKU without the shop prefix' => 90,
            $how === 'listing SKU without the shop prefix' => 88, str_starts_with($how, 'item id') => 85, default => 70 };
    }
}
