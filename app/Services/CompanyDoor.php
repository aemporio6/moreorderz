<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Audit 24-12 (part 5): a door that names a record by its number (api/tasks/12/…) asks first whose record it is. A record of a company the person does
 * not work in – or of a shop that is not his – is "not found", whatever the door behind it would do. The form door (RecordService::mayOpen / maySave)
 * already did; the screens with their own doors did not all. A number that is nobody's goes on: the door itself says that it is not there.
 */
class CompanyDoor
{
    /** path (first match counts) => [route parameter, table] */
    private const DOORS = [
        '#^api/tasks/\d#' => ['id', 'tasks'], '#^api/task-checklist/\d#' => ['id', 'task_checklist'], '#^api/task-evidence/\d#' => ['id', 'task_evidence'],
        '#^api/absence/\d#' => ['id', 'user_absence'], '#^api/delegation/\d#' => ['id', 'tm_delegations'], '#^api/users/\d#' => ['id', 't_users'],
        '#^api/(people|wa/chat)/\d#' => ['id', 't_account'], '#^api/(compliance/person|partner-view)/\d#' => ['acc', 't_account'],
        '#^api/(products|product|packaging/product|inventory|vault)/\d#' => ['id', 't_product_vendors'], '#^api/gen1/\d#' => ['id', 't_sale_buy_main'], '#^api/purchase-audit/\d#' => ['id', 't_audit_main'],
        '#^api/sales/\d#' => ['id', 't_sales'], '#^api/return-abuse/check/\d#' => ['sale', 't_sales'], '#^api/sale-cases/\d#' => ['id', 't_sale_order_reminders'], '#^api/profiles/\d#' => ['id', 't_branches'],
        '#^api/cycle/\d#' => ['id', 't_src_cycles'], '#^api/po/\d#' => ['po', 't_src_po'], '#^api/messages/(mail|wa)/\d#' => ['id', 'tm_messages'], '#^api/tax/\d#' => ['id', 'tax_periods'],
    ];
    private const COMPANY = ['fk_id_ent', 'company_id', 'fk_id_enterprise'];
    /** no company of its own → the record it belongs to: column => table */
    private const PARENT = ['task_checklist' => ['task_id' => 'tasks'], 'task_evidence' => ['task_id' => 'tasks'], 'user_absence' => ['user_id' => 't_account'], 'tm_delegations' => ['from_user_id' => 't_users'],
        't_sale_buy_main' => ['fk_id_branch' => 't_branches'], 't_audit_main' => ['fk_id_branch' => 't_branches']];
    private const BY_SHOP = ['t_sales', 't_sale_buy_main', 't_audit_main', 't_sale_order_reminders'];

    /** true = go on. */
    public static function open(Request $r, object $u): bool
    {
        $p = ltrim($r->path(), '/');
        foreach (self::DOORS as $rx => [$param, $table]) if (preg_match($rx, $p)) { $id = $r->route($param); if (! is_scalar($id) || ! ctype_digit((string) $id)) return true;
            if ($table === 'tasks' && ($t = DB::table('tasks')->where('id', (int) $id)->where('is_confidential', 1)->first()) && ! TaskVisibility::canSee($t, $u)) return false;
            return self::his($table, (int) $id, $u); }
        return true;
    }

    /** Is this record in a company (and, for sales papers, a shop) of the person? A record without a company is everybody's. */
    public static function his(string $table, int $id, object $u): bool
    {
        if ($id < 1 || ! \Illuminate\Support\Facades\Schema::hasTable($table)) return true;
        $mine = Perm::companiesNow($u); $row = (array) DB::table($table)->where('id', $id)->first(); if (! $row) return true;
        if (in_array($table, self::BY_SHOP, true) && ! empty($row['fk_id_branch']) && ! Perm::shopAllowed($u, (int) $row['fk_id_branch'])) { if ($table === 't_sales') return false; abort(403, 'This shop is not one of your shops. Ask the Owner if you need it.'); }
        if ($mine === null) return true;      // the Owner, or access to every company
        if ($table === 't_users' && $id === (int) $u->id) return true;
        for ($i = 0; $i < 4 && $row; $i++) {
            foreach (self::COMPANY as $c) if (array_key_exists($c, $row)) return ! (int) $row[$c] || in_array((int) $row[$c], $mine, true) || in_array((int) $row[$c], Context::ents(), true);
            $next = null; foreach (self::PARENT[$table] ?? [] as $col => $t) if (! empty($row[$col])) { $next = [$t, (int) $row[$col]]; break; }
            if (! $next) return true;
            $table = $next[0]; $row = (array) DB::table($table)->where('id', $next[1])->first();
        }
        return true;
    }

    /** Does this login work in that company (home company, a ticked one, or all)? */
    public static function worksIn(int $userId, int $ent): bool
    {
        $u = DB::table('t_users')->where('id', $userId)->first(); if (! $u) return false;
        $c = Perm::companies($u); return ! $ent || $c === null || ! (int) $u->fk_id_ent || in_array($ent, $c, true);
    }
}
