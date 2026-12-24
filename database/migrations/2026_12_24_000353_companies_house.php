<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 24-12 18:17: the right dates from Companies House on every company, and a switch per company for its reminders. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('acc_company_settings', function (Blueprint $t) {
            foreach (['ch_status' => 40, 'ch_name' => 160, 'ch_note' => 160] as $c => $n) if (! Schema::hasColumn('acc_company_settings', $c)) $t->string($c, $n)->nullable();
            foreach (['ch_accounts_to', 'ch_accounts_due', 'ch_cs_date', 'ch_cs_due'] as $c) if (! Schema::hasColumn('acc_company_settings', $c)) $t->date($c)->nullable();
            if (! Schema::hasColumn('acc_company_settings', 'ch_overdue')) $t->boolean('ch_overdue')->default(0);
            if (! Schema::hasColumn('acc_company_settings', 'ch_checked_at')) $t->dateTime('ch_checked_at')->nullable();
            if (! Schema::hasColumn('acc_company_settings', 'tracked_at')) { $t->dateTime('tracked_at')->nullable(); $t->unsignedBigInteger('tracked_by')->nullable(); }
        });
    }

    public function down(): void {}
};
