<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 20-12 05:21: more than one mailbox (e.g. the one the bank writes to) – each email knows which connected mailbox it came from. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_messages', function (Blueprint $t) { if (! Schema::hasColumn('mail_messages', 'conn_id')) $t->unsignedBigInteger('conn_id')->nullable()->index()->after('fk_id_ent'); });
        $first = DB::table('api_connections')->where('adapter', 'GOOGLE_MAIL')->orderBy('id')->value('id');
        if ($first) DB::table('mail_messages')->whereNull('conn_id')->update(['conn_id' => $first]);
    }

    public function down(): void { Schema::table('mail_messages', fn (Blueprint $t) => $t->dropColumn('conn_id')); }
};
