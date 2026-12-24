<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 24-12 18:17: the stock goes to the marketplaces by itself – everything that needs no connection. Every shop starts OFF. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('stock_send_shops')) DB::statement("CREATE TABLE stock_send_shops (id INT AUTO_INCREMENT PRIMARY KEY, fk_id_ent INT NOT NULL, fk_id_branch INT NOT NULL, stage VARCHAR(4) NOT NULL DEFAULT 'OFF', few_json TEXT NULL,
            shown_since DATETIME NULL, held_at DATETIME NULL, held_why VARCHAR(255) NULL, once_ok TINYINT NOT NULL DEFAULT 0, last_run_at DATETIME NULL, last_full_at DATETIME NULL, last_error VARCHAR(255) NULL, errs INT NOT NULL DEFAULT 0,
            updated_by INT NULL, updated_at DATETIME NULL, UNIQUE KEY uq_shop (fk_id_branch))");
        if (! Schema::hasTable('stock_sends')) DB::statement("CREATE TABLE stock_sends (id BIGINT AUTO_INCREMENT PRIMARY KEY, fk_id_ent INT NOT NULL, fk_id_branch INT NOT NULL, fk_id_listing INT NOT NULL, sku VARCHAR(100) NULL, old_qty INT NULL, qty INT NOT NULL,
            status VARCHAR(10) NOT NULL, reason VARCHAR(12) NULL, tries INT NOT NULL DEFAULT 0, next_try_at DATETIME NULL, error VARCHAR(255) NULL, created_at DATETIME NOT NULL, done_at DATETIME NULL,
            KEY ix_shop (fk_id_branch, status, next_try_at), KEY ix_listing (fk_id_listing, id))");
        foreach ([['STOCK_SEND_HELD', 'Stock sending stopped itself – look before it goes on', 'released on the screen'], ['STOCK_SEND_FAILED', 'A marketplace refused a quantity three times', 'the quantity went through']] as [$c, $n, $close])
            if (! DB::table('sys_rules')->where('rule_code', $c)->exists()) DB::table('sys_rules')->insert(['rule_code' => $c, 'name' => $n, 'module' => 'Sales', 'level' => 'URGENT', 'assign_to' => 'role:MANAGER', 'due_days' => 0, 'handler' => 'StockSend::run', 'f_active' => 1,
                'priority' => 'HIGH', 'owner_rule' => 'role:MANAGER', 'dedupe_key' => "$c:<shop>", 'auto_close' => $close, 'fix_link' => '#/stock-send']);
        $tpl = DB::table('sidebar_modules')->where('module_key', 'M_INV_SHOP_CHECK')->first();
        if ($tpl && ! DB::table('sidebar_modules')->where('module_key', 'M_INV_STOCK_SEND')->exists()) {
            $row = (array) $tpl; unset($row['id'], $row['id_module']); $row = array_merge($row, ['module_key' => 'M_INV_STOCK_SEND', 'module_name' => 'Stock to marketplaces', 'created_at' => now()]);
            foreach (['route', 'url', 'module_url', 'href'] as $c) if (array_key_exists($c, $row)) $row[$c] = '#/stock-send';
            if (array_key_exists('sort_order', $row)) $row['sort_order'] = (int) $row['sort_order'] + 1;
            DB::table('sidebar_modules')->insert($row);
        }
    }

    public function down(): void { DB::table('sidebar_modules')->where('module_key', 'M_INV_STOCK_SEND')->delete(); DB::table('sys_rules')->whereIn('rule_code', ['STOCK_SEND_HELD', 'STOCK_SEND_FAILED'])->delete(); Schema::dropIfExists('stock_sends'); Schema::dropIfExists('stock_send_shops'); }
};
