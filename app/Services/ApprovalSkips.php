<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 10-12 07:56: on the access card, a section "Approvals" – every approval the system can ask for, each with a tick
 * "may do this without approval". Ticked = his work is written / approved at once (logged as always); not ticked = it waits as before.
 * A list the Owner sees in one place, so a forgotten tick is visible. Stored as the person's own right "approval.skip:<CODE>".
 */
class ApprovalSkips
{
    public const FIXED = [
        'TASK_DONE' => ['Tasks he finishes', 'approved by themselves – no "waits for your approval"'],
        'LOT_COST' => ['Cost of a stock lot (set / change)', 'written at once, whatever the amount'],
    ];

    /** Every approval a person can meet: fixed ones + the maker-checker rules of the back end (sys_approval_rules) + partner onboarding for a Partner. */
    public static function items(object $u): array
    {
        $out = [];
        foreach (self::FIXED as $k => [$l, $h]) $out[$k] = [$l, $h];
        foreach (FourEyes::FORMS as [$action, , , , $label]) $out[$action] = ['Money: ' . $label . ' above the limit', 'no second person – keep this off unless you are sure'];
        foreach (DB::table('sys_approval_rules')->where('f_active', 1)->orderBy('rule_code')->get(['rule_code', 'entity_table', 'column_pattern']) as $r)
            $out[$r->rule_code] = [ucfirst(strtolower(str_replace('_', ' ', $r->rule_code))) . ' (' . (RecordService::formOfTable($r->entity_table) ? (Registry::fields(RecordService::formOfTable($r->entity_table))[0]['form_title'] ?? $r->entity_table) : $r->entity_table) . ')', 'written without waiting for the Owner'];
        if (strtoupper((string) $u->role_code) === 'PARTNER') $out['ONBOARDING'] = ['Sign in before partner onboarding is complete', 'the missing papers can follow'];
        return $out;
    }

    public static function card(object $u): array
    {
        $out = []; foreach (self::items($u) as $k => [$l, $h]) $out[] = ['key' => $k, 'label' => $l, 'help' => $h, 'on' => self::may($u, $k)];
        return $out;
    }

    public static function may(?object $u, string $code): bool
    {
        if (! $u) return false;
        /* only an explicit tick counts – an Owner is never ticked, so his own rules (FOUR_EYES_OWNER, his tasks) stay as they are */
        return (string) (DB::table('mo_user_perms')->where('user_id', (int) $u->id)->where('perm_code', 'approval.skip:' . $code)->value('effect') ?? '') === 'GRANTED';
    }

    public static function save(int $userId, array $in, object $by): void
    {
        $u = DB::table('t_users')->where('id', $userId)->first(); if (! $u) return; $items = self::items($u);
        foreach ($in as $k => $on) { if (! isset($items[$k])) continue;
            Perm::setUser($userId, 'approval.skip:' . $k, $on ? 'GRANTED' : null, 'Access card – Approvals: ' . $items[$k][0] . ($on ? ' – no approval needed' : ' – waits for approval'), null, (int) $by->id); }
        Perm::flush();
        if (! empty($in['TASK_DONE'])) foreach (DB::table('tasks')->where('owner_user_id', $userId)->where('status', 'DONE')->whereNull('approved_at')->limit(500)->pluck('id') as $tid) TaskScore::autoIfAllowed((int) $tid);      /* what already waits is approved too */
    }

    /** Owner 10-12 08:41: the whole picture in one place – every person and what he may do without approval (the Approvals page shows it; one press opens his card). */
    public static function overview(): array
    {
        $out = [];
        foreach (DB::table('t_users')->where('f_active', 1)->orderBy('display_name')->get() as $u) {
            if ($u->role_code === 'OWNER' && ! $u->custom_role) continue;
            $on = array_values(array_filter(self::card($u), fn ($x) => $x['on']));
            $out[] = ['id' => (int) $u->id, 'name' => $u->display_name ?: $u->login_id, 'role' => $u->custom_role ?: $u->role_code, 'on' => array_column($on, 'label'), 'waiting' => (int) DB::table('tasks')->where('owner_user_id', $u->id)->where('status', 'DONE')->whereNull('approved_at')->count()];
        }
        return $out;
    }

    /** The tick that answers a waiting request – so "never ask him for this again" is one press on the request itself. */
    public static function codeOf(object $approval): ?string
    {
        $a = (string) $approval->action_code;
        if ($a === MasterChanges::ACTION) return (string) ((is_array($approval->change ?? null) ? $approval->change : (json_decode((string) ($approval->change_json ?? '[]'), true) ?: []))['rule'] ?? '') ?: null;
        $a = preg_replace('/^FORM_/', '', $a);
        return in_array($a, array_merge(['LOT_COST'], array_column(FourEyes::FORMS, 0)), true) ? $a : null;
    }
}
