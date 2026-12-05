<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 06-12 02:31: the message log in the standard shape (from, to, queued, sent, delivered, read, late, failed, free or paid) and WhatsApp only free unless the Owner says otherwise. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tm_messages', function (Blueprint $t) {
            if (! Schema::hasColumn('tm_messages', 'from_address')) $t->string('from_address', 190)->nullable();
            if (! Schema::hasColumn('tm_messages', 'billable')) $t->boolean('billable')->nullable();
            if (! Schema::hasColumn('tm_messages', 'price_category')) $t->string('price_category', 30)->nullable();
            if (! Schema::hasColumn('tm_messages', 'held')) $t->boolean('held')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('tm_messages', function (Blueprint $t) { foreach (['from_address', 'billable', 'price_category', 'held'] as $c) if (Schema::hasColumn('tm_messages', $c)) $t->dropColumn($c); });
    }
};
