<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 18-12: the Accounts register – one record per marketplace account (shop): who works it, who leads, which company, which payout bank (last digits only),
 * which computer, who holds it, what must be renewed and when. NO password, NO card number, NO full bank number is kept here – there are no columns for them.
 * A change of the payout bank is asked by one person and decided by another (mo_acct_register_changes).
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('mo_acct_register')) Schema::create('mo_acct_register', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->default(1)->index(); $t->unsignedBigInteger('fk_id_branch')->nullable()->index();
            $t->string('marketplace', 60)->default(''); $t->string('shop_no', 20)->default(''); $t->string('store_name', 150)->default(''); $t->string('old_no', 20)->nullable();
            $t->string('company_name', 150)->nullable(); $t->string('va_name', 120)->nullable(); $t->string('lead_name', 120)->nullable(); $t->string('login_email', 190)->nullable(); $t->string('phone_note', 60)->nullable();
            $t->string('payout_bank', 120)->nullable(); $t->string('payout_last4', 8)->nullable(); $t->string('device', 120)->nullable(); $t->string('held_by', 120)->nullable();
            $t->string('status', 20)->default('ACTIVE'); $t->string('renew_what', 200)->nullable(); $t->date('renew_on')->nullable(); $t->string('notes', 500)->nullable();
            $t->unsignedBigInteger('created_by')->nullable(); $t->unsignedBigInteger('updated_by')->nullable(); $t->timestamps();
        });
        if (! Schema::hasTable('mo_acct_register_changes')) Schema::create('mo_acct_register_changes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_register')->index(); $t->string('payout_bank', 120)->nullable(); $t->string('payout_last4', 8)->nullable(); $t->string('old_bank', 120)->nullable(); $t->string('old_last4', 8)->nullable();
            $t->string('reason', 300)->nullable(); $t->string('state', 12)->default('PENDING'); $t->unsignedBigInteger('asked_by'); $t->dateTime('asked_at'); $t->unsignedBigInteger('decided_by')->nullable(); $t->dateTime('decided_at')->nullable();
        });
    }

    public function down(): void { Schema::dropIfExists('mo_acct_register_changes'); Schema::dropIfExists('mo_acct_register'); }
};
