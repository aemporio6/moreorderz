<?php

namespace App\Services;

/**
 * Owner 10-12 02:47: whatever is added through "+ Add" (a value of a central list, a reference value, a row of a cat_ list) goes into Setup
 * and is then used everywhere. The person who added it may still correct or undo it for a short time (Choice ADD_GRACE – 1 minute, 1 hour,
 * 1 day, 1 week); after that it is fixed: only a Setup keeper (the Owner, or whoever may change Setup) changes or removes it – always in the history.
 */
class AddLock
{
    public static function guarded(string $table): bool
    {
        return in_array($table, ['reference_items', 'sys_field_options'], true) || str_starts_with($table, 'cat_');
    }

    public static function keeper(?object $u): bool
    {
        return $u && (($u->role_code ?? '') === 'OWNER' || Perm::has($u, 'admin.saveChoice'));
    }

    /** Refuses a change of a fixed value; returns how many minutes of grace are left when the adder may still change it (null = no limit for him). */
    public static function check(string $table, array $old, ?object $u): ?int
    {
        if (! self::guarded($table) || ! $old || self::keeper($u) || ! empty($old['f_system'])) return null;      /* a system row has its own, stricter rule (SystemRows) */
        $grace = (int) Choices::get('ADD_GRACE', (int) Context::ent()) ?: 1440;
        $by = (int) ($old['created_by'] ?? 0); $at = $old['created_at'] ?? null;
        $left = $at ? $grace - (int) floor((time() - strtotime((string) $at)) / 60) : -1;
        if ($u && $by && $by === (int) $u->id && $left > 0) return $left;
        throw new \InvalidArgumentException('This value is fixed in Setup now' . ($by && $u && $by === (int) $u->id ? ' (your time to change it has passed)' : '') . ' – only Setup can change or remove it. Ask the Owner, or the person who looks after Setup.');
    }
}
