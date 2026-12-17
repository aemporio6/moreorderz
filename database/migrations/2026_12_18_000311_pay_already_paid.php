<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Team pay part 4: "Already paid" is its own pay item (money that left the bank before the slip is never paid twice);
 *  old-sheet names can be marked "not ours" so they stop showing as names to match; the pay slip message. */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('pay_items')->whereNull('fk_id_ent')->where('code', 'ALREADY_PAID')->exists())
            DB::table('pay_items')->insert(['fk_id_ent' => null, 'code' => 'ALREADY_PAID', 'name' => 'Already paid from the bank', 'kind' => 'RECOVERY', 'f_shop_cost' => 0, 'default_amount' => null, 'default_currency' => null, 'f_every_month' => 0, 'sort_no' => 195, 'f_system' => 1, 'f_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        if (Schema::hasTable('pay_import_rows') && ! Schema::hasColumn('pay_import_rows', 'f_skip'))
            Schema::table('pay_import_rows', function (Blueprint $t) { $t->tinyInteger('f_skip')->default(0); });
        if (Schema::hasTable('wa_templates'))      // the pay slip goes to the person by itself after approval
            DB::table('wa_templates')->updateOrInsert(['code' => 'PAY_SLIP'], ['title' => 'Pay slip', 'audience' => 'VA', 'body' => 'Your pay slip for {month} is approved: net pay {net} {currency}. The slip is attached. {link}', 'f_active' => 1]);
        echo "DONE pay already paid\n";
    }

    public function down(): void {}
};
