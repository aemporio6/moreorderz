<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 26-12 16:21: one page for people and access – each save kept with what was before (Undo later), access held outside the tool, outside people. Only adds; no right changes. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mo_access_changes')) DB::statement("CREATE TABLE mo_access_changes (id BIGINT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, by_user_id INT NOT NULL, kind VARCHAR(12) NOT NULL DEFAULT 'SAVE',
            words_json LONGTEXT NULL, before_json LONGTEXT NULL, after_json LONGTEXT NULL, created_at DATETIME NOT NULL, undone_at DATETIME NULL, undone_by INT NULL, KEY ix_user (user_id, id))");
        if (! Schema::hasTable('mo_outside_access')) DB::statement("CREATE TABLE mo_outside_access (id BIGINT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, place VARCHAR(120) NOT NULL, may_do VARCHAR(190) NULL, since DATE NULL,
            created_by INT NULL, created_at DATETIME NOT NULL, back_at DATETIME NULL, back_by INT NULL, KEY ix_user (user_id, back_at))");
        if (! Schema::hasColumn('t_users', 'outside')) DB::statement('ALTER TABLE t_users ADD COLUMN outside TINYINT NULL');      // null = by the role (accountant, partner)
    }

    public function down(): void { Schema::dropIfExists('mo_access_changes'); Schema::dropIfExists('mo_outside_access'); if (Schema::hasColumn('t_users', 'outside')) DB::statement('ALTER TABLE t_users DROP COLUMN outside'); }
};
