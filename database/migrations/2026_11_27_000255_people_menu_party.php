<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** 8.2c: the menu line "People & companies (person record)" pointed at #/list/parties – a list that does not exist ("Form parties has no table"); it is the person list #/list/party. */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('sys_registry')->where('form_key', 'party')->exists()) DB::table('sidebar_modules')->where('url', '#/list/parties')->update(['url' => '#/list/party']);
    }

    public function down(): void {}
};
