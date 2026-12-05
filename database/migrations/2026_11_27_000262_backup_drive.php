<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 10.4: which backup set is on the Owner's Google Drive (and why not). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sys_backup_drive')) Schema::create('sys_backup_drive', function (Blueprint $t) {
            $t->id(); $t->string('backup_set', 20)->unique(); $t->string('status', 10)->default('WAITING');      // WAITING | DONE | FAILED | REMOVED
            $t->string('why', 255)->nullable(); $t->unsignedInteger('tries')->default(0); $t->string('folder_id', 120)->nullable();
            $t->unsignedBigInteger('bytes')->default(0); $t->dateTime('done_at')->nullable(); $t->timestamps();
        });
    }

    public function down(): void { Schema::dropIfExists('sys_backup_drive'); }
};
