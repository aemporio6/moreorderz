<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 23-12 18:49: the courier's own export file – the real price and VAT of every invoice, which courier account it was, and the month of the orders its labels are for. */
return new class extends Migration
{
    private const NEW = ['vat_p' => 'bigInteger', 'box' => 'string', 'months_json' => 'text'];
    public function up(): void { foreach (self::NEW as $c => $t) if (! Schema::hasColumn('pc_courier_mails', $c)) Schema::table('pc_courier_mails', fn (Blueprint $b) => $t === 'string' ? $b->string($c, 120)->nullable() : $b->$t($c)->nullable()); }
    public function down(): void { Schema::table('pc_courier_mails', fn (Blueprint $b) => $b->dropColumn(array_keys(self::NEW))); }
};
