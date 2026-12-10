<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 10-12 22:53: his own Drive folder holds backups, the code and every document – what went up is remembered here. */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('sys_backup_drive', 'dest')) Schema::table('sys_backup_drive', fn (Blueprint $t) => $t->string('dest', 120)->nullable());
        if (! Schema::hasTable('sys_drive_mirror')) Schema::create('sys_drive_mirror', function (Blueprint $t) {
            $t->id(); $t->string('path_key', 250)->unique(); $t->string('kind', 10); $t->unsignedBigInteger('bytes')->default(0); $t->string('sha', 64)->nullable();
            $t->string('drive_id', 120)->nullable(); $t->string('status', 10)->default('DONE'); $t->string('why', 250)->nullable(); $t->dateTime('done_at')->nullable(); $t->dateTime('created_at')->nullable();
        });
        echo "DONE drive_archive\n";
    }

    public function down(): void { }
};
