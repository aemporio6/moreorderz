<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Maker-checker. A request waits in sys_approvals; a second person decides; the registered handler of the action then does (or drops) the work.
 * Limits are settings: APPROVAL_LIMIT_<ACTION> in base currency (per company). The Owner's own entries need no approval.
 */
class Approvals
{
    private static array $handlers = [];
    public const APPROVERS = ['OWNER', 'MANAGER'];

    public static function handler(string $action, callable $fn): void { self::$handlers[$action] = $fn; }

    public static function limit(int $ent, string $action, float $default): float
    {
        return (float) Settings::get('APPROVAL_LIMIT_' . $action, $ent, $default);
    }

    /** Does this amount need a second person? */
    public static function needed(int $ent, string $action, float $amountBase, float $defaultLimit): bool
    {
        return FourEyes::needed($ent, $action, $amountBase, $defaultLimit);      // THE BIG PLAN 3.4: one rule for every money action (the Owner's own as Settings › Choices FOUR_EYES_OWNER)
    }

    public static function request(int $ent, string $action, string $table, int $id, float $amountBase, array $change = [], string $title = ''): int
    {
        $aid = DB::table('sys_approvals')->insertGetId(['fk_id_ent' => $ent, 'action_code' => $action, 'entity' => $table, 'entity_id' => $id, 'entity_table' => $table, 'amount_gbp' => $amountBase,
            'requested_by' => (int) Context::userId(), 'requested_at' => now(), 'status' => 'PENDING', 'change_json' => json_encode($change), 'risk' => 'MEDIUM']);
        $task = TaskEngine::open('FIN_APPROVE', [$aid], $title ?: "Approval needed: $action " . number_format($amountBase, 2), ['ent' => $ent, 'module' => 'sys_approvals', 'record_id' => $aid, 'amount' => $amountBase, 'fix_url' => '#/approvals']);
        if ($task) DB::table('sys_approvals')->where('id', $aid)->update(['fk_id_task' => $task]);
        Notify::toRight('money.approve', 'APPROVAL', ($title ?: "Approval needed: $action") . ' · ' . number_format($amountBase, 2), '#/approvals', (int) Context::userId());
        EventBus::fire('APPROVAL_REQUESTED', 'sys_approvals', $aid, ['action' => $action, 'amount' => $amountBase], $ent);
        return $aid;
    }

    public static function decide(int $approvalId, bool $approve, ?string $reason = null): object
    {
        return DB::transaction(function () use ($approvalId, $approve, $reason) {
            $a = DB::table('sys_approvals')->where('id', $approvalId)->where('fk_id_ent', Context::ent())->lockForUpdate()->first() ?? throw new \InvalidArgumentException('Approval not found.');
            if ($a->status !== 'PENDING') throw new \InvalidArgumentException('This request was already decided.');
            $u = \Illuminate\Support\Facades\Auth::user();
            $viaDelegation = $u && ! Perm::has($u, 'money.approve') && Choices::get('DELEGATION_ALL_MONEY', (int) (Context::ent() ?: 0) ?: null) === '1' && DB::table('tm_delegations')->where('to_user_id', $u->id)->where('rights', 'ALL')->where('from_date', '<=', date('Y-m-d'))->where(fn ($w) => $w->whereNull('to_date')->orWhere('to_date', '>=', date('Y-m-d')))
                ->pluck('from_user_id')->contains(fn ($f) => ($x = \App\Models\User::find($f)) && Perm::has($x, 'money.approve') && (int) $f !== (int) $a->requested_by);      // R-G_CORE-17 (new): an ALL delegation covers money approvals too
            if ($a->action_code === 'SUP_BANK') SupplierBanks::canDecide($a, $approve, $u);      /* SUP_BANK: the Owner, and only after the phone check of a second person */
            $oldEntry = $a->action_code === 'SRC_HISTORICAL' && $u;      /* R-B_SOURCING-55 an old purchase entry is decided by sourcing.approve_old_entry (Owner / Partner), not by the money approvers */
            if (! $oldEntry && ! $viaDelegation && ! ($u ? Perm::has($u, 'money.approve') : in_array(Context::role(), self::APPROVERS, true))) throw new \InvalidArgumentException('Only the Owner or a Manager can decide this.');
            if ($a->action_code === 'SRC_HISTORICAL' && $u && ! Perm::has($u, 'sourcing.approve_old_entry')) throw new \InvalidArgumentException('Partner / Manager only');      /* R-B_SOURCING-55 */
            if ($a->action_code === MasterChanges::ACTION) MasterChanges::canDecide($a, $u);      /* D11: a master change is decided by the rule's approver (Owner) */
            elseif ($u && ($max = self::decideLimit($u, (string) $a->action_code, (int) $a->fk_id_ent)) !== null && (float) $a->amount_gbp > $max + 0.0001)
                throw new \InvalidArgumentException('Above your approval limit of ' . number_format($max, 2) . ' – the Owner decides this one.');      /* E8 sys_approval_limits: VA 500, Finance 2,500, above → Owner */
            if ((int) $a->requested_by === (int) Context::userId()) throw new \InvalidArgumentException('You asked for this yourself – a second person must decide it.');
            if (! $approve && ! trim((string) $reason)) throw new \InvalidArgumentException('Give the reason for saying no.');
            DB::table('sys_approvals')->where('id', $a->id)->update(['status' => $approve ? 'APPROVED' : 'REJECTED', 'decided_by' => Context::userId(), 'decided_at' => now(), 'reason' => $reason]);
            if (isset(self::$handlers[$a->action_code])) (self::$handlers[$a->action_code])($a, $approve, $reason);
            TaskEngine::close('FIN_APPROVE', [$a->id], $approve ? 'Approved' : 'Rejected');
            Notify::push((int) $a->requested_by, 'APPROVAL', ($approve ? 'Approved: ' : 'Rejected: ') . strtolower(str_replace('_', ' ', (string) $a->action_code)) . ' ' . number_format((float) $a->amount_gbp, 2) . ($reason ? ' – ' . $reason : ''), '#/approvals');
            Audit::log('sys_approvals', $a->id, $approve ? 'APPROVE' : 'REJECT', ['action' => $a->action_code, 'amount' => $a->amount_gbp], $reason, (int) $a->fk_id_ent);
            EventBus::fire($approve ? 'APPROVAL_APPROVED' : 'APPROVAL_REJECTED', 'sys_approvals', $a->id, ['action' => $a->action_code], (int) $a->fk_id_ent);
            return DB::table('sys_approvals')->where('id', $a->id)->first();
        });
    }

    /** E8 the most a person may approve (sys_approval_limits of the role, the action's own row before the general "*" one); null = no limit (Owner, Partner, roles without a row). */
    public static function decideLimit(object $u, string $action, int $ent): ?float
    {
        $role = (string) ($u->role_code ?? '');
        if (in_array($role, ['OWNER', 'PARTNER'], true)) return null;
        $own = $u->approve_limit ?? (isset($u->id) ? DB::table('t_users')->where('id', $u->id)->value('approve_limit') : null);      // access card: "approve up to £" for this one person
        if ($own !== null) return (float) $own;
        $v = DB::table('sys_approval_limits')->where('role_code', $role)->whereIn('fk_id_ent', [0, $ent])->whereIn('action_code', [$action, '*'])
            ->orderByRaw('action_code = ? DESC', [$action])->orderByDesc('fk_id_ent')->value('max_amount_gbp');
        return $v === null ? null : (float) $v;
    }

    public static function pending(int $ent): array
    {
        return DB::table('sys_approvals as a')->leftJoin('t_users as u', 'u.id', '=', 'a.requested_by')->leftJoin('t_users as d', 'd.id', '=', 'a.decided_by')->where('a.fk_id_ent', $ent)
            ->orderByRaw("a.status = 'PENDING' DESC")->orderByDesc('a.id')->limit(200)
            ->get(['a.id', 'a.action_code', 'a.entity_table', 'a.entity_id', 'a.amount_gbp', 'a.status', 'a.requested_at', 'a.requested_by', 'a.decided_at', 'a.reason', 'a.change_json', 'u.display_name as by', 'd.display_name as decided_by_name'])
            ->map(function ($a) { $a->change = json_decode($a->change_json ?: '[]', true); unset($a->change_json); return $a; })->all();
    }
}
