<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 19-12 16:58: Mail as folders (tiles) – the mailbox's own folders (Gmail labels) are kept with each email. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('mail_messages', 'labels_json')) Schema::table('mail_messages', fn (Blueprint $t) => $t->text('labels_json')->nullable());
        if (! Schema::hasColumn('mail_messages', 'body_text')) Schema::table('mail_messages', fn (Blueprint $t) => $t->mediumText('body_text')->nullable());      // the whole email (not for security / junk)
    }

    public function down(): void
    {
        foreach (['labels_json', 'body_text'] as $c) if (Schema::hasColumn('mail_messages', $c)) Schema::table('mail_messages', fn (Blueprint $t) => $t->dropColumn($c));
    }
};
