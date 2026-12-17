<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** A rupee is about 0.0027 of the base money: six decimals kept only four meaningful digits of its rate. Ten decimals – no rate already saved changes. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE fin_fx_rates MODIFY rate_to_gbp DECIMAL(18,10) NOT NULL');
        echo "DONE fx rate precision\n";
    }

    public function down(): void {}
};
