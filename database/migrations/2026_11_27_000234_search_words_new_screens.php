<?php

use App\Services\SearchVocab;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Owner 27-11 "found however it is typed": the words of the screens built on 03-12 (listing readiness, listing file, Amazon reports, group variations, learning, customers, bank attach, pool cover, label texts) open their screen from the search. */
return new class extends Migration
{
    public function up(): void
    {
        SearchVocab::load();      // only the terms that are not there yet
        foreach (['#/list/crm_customer' => '#/customers', '#/list/t_products_shop_not_listed' => '#/not-listed'] as $old => $new) DB::table('sys_search_synonyms')->where('target_url', $old)->update(['target_url' => $new]);      // these two menu lines open their own screens now
    }

    public function down(): void
    {
        // the words keep pointing to the screens the menu opens
    }
};
