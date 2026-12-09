<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Phase 13.3: the menu line "Marketplace operations hubs" pointed to #/ops/{profile}, which opened nothing – it now opens #/hubs, which shows the new marketplace tabs (the old cards stay at #/hubs-cards). */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('sidebar_modules')->where('url', '#/ops/{profile}')->update(['url' => '#/hubs', 'module_name' => 'Marketplace operations', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('sidebar_modules')->where('module_name', 'Marketplace operations')->where('url', '#/hubs')->update(['url' => '#/ops/{profile}', 'module_name' => 'Marketplace operations hubs']);
    }
};
