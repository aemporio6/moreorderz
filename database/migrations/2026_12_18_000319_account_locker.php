<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 18-12 18:41: everything his accounts sheet holds comes into the tool. One line per thing an account has (a login, a bank, a card,
 * a phone, a computer, an address …). The line shows only what is safe; a password / full bank text goes to the vault (encrypted), a card
 * keeps its last 4 digits only. `match_key` = the value made comparable, so the same e-mail / phone / bank / computer on two accounts is found.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mo_acct_items')) Schema::create('mo_acct_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->default(1)->index(); $t->unsignedBigInteger('fk_id_register')->index();
            $t->string('kind', 12)->index(); $t->string('label', 80); $t->string('src_key', 100)->default(''); $t->string('value', 400)->nullable(); $t->string('match_key', 120)->nullable()->index();
            $t->boolean('has_secret')->default(false); $t->string('last4', 4)->nullable(); $t->string('source', 12)->default('TYPED');
            $t->unsignedBigInteger('created_by')->nullable(); $t->unsignedBigInteger('updated_by')->nullable(); $t->timestamps();
            $t->unique(['fk_id_register', 'src_key'], 'uq_acct_item_src');
        });
    }

    public function down(): void { Schema::dropIfExists('mo_acct_items'); }
};
