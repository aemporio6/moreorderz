<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Live 19-12: emails with the same subject from one sender (e.g. "You have a new message") were put aside as copies – a copy now needs the same text too; the wrong ones come back. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('mail_messages')->where('status', 'DUP')->distinct()->pluck('fk_id_ent') as $ent) {
            try { \App\Services\Context::set((int) $ent, null); \App\Services\MailIntake::redoDups((int) $ent); } catch (\Throwable $e) { report($e); }
        }
    }

    public function down(): void {}
};
