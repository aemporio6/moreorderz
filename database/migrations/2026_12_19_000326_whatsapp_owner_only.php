<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Owner 19-12 20:57: WhatsApp kept for the Owner's important messages – what still waits in the queue for other people or routine alerts never goes. */
return new class extends Migration
{
    public function up(): void
    {
        $owners = DB::table('t_users')->where('role_code', 'OWNER')->whereNull('custom_role')->pluck('id')->all();
        DB::table('tm_messages')->where('channel', 'WHATSAPP')->where('status', 'QUEUED')->where(fn ($w) => $w->whereNull('user_id')->orWhereNotIn('user_id', $owners ?: [0]))->whereNotIn('rule_code', ['LOGIN_CODE'])
            ->update(['status' => 'IGNORED', 'held' => 0, 'note' => 'not sent on WhatsApp – WhatsApp is kept for the Owner (19-12); bell, app and e-mail']);
    }

    public function down(): void {}
};
