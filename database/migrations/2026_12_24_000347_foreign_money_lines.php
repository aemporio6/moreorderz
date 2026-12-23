<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 24-12 03:16: dollars were taken for pounds. A line keeps its own currency, its amount in it and the rate; one table holds the rate of each month. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['pc_losses', 'pc_item_months'] as $t) if (! Schema::hasColumn($t, 'cur')) Schema::table($t, function (Blueprint $b) { $b->string('cur', 3)->nullable(); $b->bigInteger('foreign_p')->nullable(); $b->decimal('per_gbp', 14, 6)->nullable(); });
        if (! Schema::hasTable('pc_fx_months')) Schema::create('pc_fx_months', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('fk_id_ent')->index(); $t->string('cur', 3); $t->string('month', 7); $t->decimal('per_gbp', 14, 6); $t->string('source', 120)->nullable(); $t->unsignedBigInteger('created_by')->nullable(); $t->timestamps(); $t->unique(['fk_id_ent', 'cur', 'month']); });
    }

    public function down(): void { Schema::dropIfExists('pc_fx_months'); foreach (['pc_losses', 'pc_item_months'] as $t) Schema::table($t, fn (Blueprint $b) => $b->dropColumn(['cur', 'foreign_p', 'per_gbp'])); }
};
