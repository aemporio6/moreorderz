<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Audit 24-12: the parcel lines and the lots used of one sale line are looked up by the sale – without an index each look read the whole table. */
return new class extends Migration
{
    private const IX = ['wh_parcel_lines' => 'ix_pl_sale', 'fin_lot_consumption' => 'ix_lc_sale'];
    private function has(string $t, string $ix): bool { return (bool) DB::select("SHOW INDEX FROM `$t` WHERE Key_name = ?", [$ix]); }

    public function up(): void { foreach (self::IX as $t => $ix) if (! $this->has($t, $ix)) Schema::table($t, fn (Blueprint $b) => $b->index('fk_id_sale', $ix)); }

    public function down(): void { foreach (self::IX as $t => $ix) if ($this->has($t, $ix)) Schema::table($t, fn (Blueprint $b) => $b->dropIndex($ix)); }
};
