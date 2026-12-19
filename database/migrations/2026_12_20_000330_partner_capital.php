<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 20-12 00:37 / 00:56 / 01:02 – partner capital by ventures (claude/PARTNER_CAPITAL_DESIGN.md):
 * one pool, ventures inside it (TikTok, OnBuy, eBay, Temu, Amazon …), each with its own partners; turnover is not capital, only profit / loss and money in / out change it;
 * a partner's share follows his capital by days; a partner joining a venture brings that share of his pool capital; owner stock vs partnership stock per product.
 * Facts are events (never edited, only reversed); every figure carries its source.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pc_ventures')) Schema::create('pc_ventures', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->index(); $t->string('name', 80); $t->unsignedBigInteger('parent_id')->nullable();      // null = a pool
            $t->string('method', 10)->default('CAPITAL');      // CAPITAL = share by capital × days · FIXED = agreed % of the members
            $t->string('color', 9)->nullable(); $t->json('scope_json')->nullable();      // which shops / platforms / products are this venture's
            $t->date('start_date'); $t->string('status', 10)->default('ACTIVE'); $t->string('note', 255)->nullable(); $t->timestamps();
        });
        if (! Schema::hasTable('pc_members')) Schema::create('pc_members', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('venture_id')->index(); $t->unsignedBigInteger('party_id');      // t_account (the partner)
            $t->decimal('fixed_pct', 7, 4)->nullable(); $t->date('date_from'); $t->date('date_to')->nullable(); $t->string('note', 255)->nullable(); $t->timestamps();
        });
        if (! Schema::hasTable('pc_events')) Schema::create('pc_events', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->index(); $t->unsignedBigInteger('venture_id')->index(); $t->unsignedBigInteger('party_id')->nullable();
            $t->date('event_date')->index(); $t->string('kind', 10);      // OPEN · IN · OUT · PROFIT · JOIN · LEAVE
            $t->bigInteger('amount_p')->default(0);      // pence; JOIN / LEAVE use pct
            $t->decimal('pct', 7, 4)->nullable(); $t->string('source', 10)->default('MANUAL');      // REPORT · INVOICE · BANK · CALC · DECISION · MANUAL · SNAPSHOT
            $t->string('ref', 120)->nullable(); $t->string('note', 255)->nullable(); $t->unsignedBigInteger('scenario_id')->default(0)->index();
            $t->unsignedBigInteger('reverses_id')->nullable(); $t->unsignedBigInteger('created_by')->nullable(); $t->timestamps();
        });
        if (! Schema::hasTable('pc_products')) Schema::create('pc_products', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->index(); $t->string('name', 120); $t->string('match_words', 255);      // words that find it in SKUs / titles, | between
            $t->unsignedBigInteger('owner_party_id')->nullable();      // null = the partnership's
            $t->string('treatment', 8)->default('SHARE');      // SHARE · COST · OWNER (when an owner's product sells in a partnership account)
            $t->date('date_from')->nullable(); $t->date('date_to')->nullable(); $t->string('note', 255)->nullable(); $t->timestamps();
        });
        if (! Schema::hasTable('pc_snapshots')) Schema::create('pc_snapshots', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->index(); $t->string('title', 120); $t->string('source', 255); $t->dateTime('taken_at');
            $t->longText('data_json'); $t->unsignedBigInteger('created_by')->nullable(); $t->timestamps();
        });
        // the partnership's products the owner named (20-12): every kind of batana, soaps, ear wax remover, dehumidifier, argan oil, honey bee creams – not silver / gold leaf (2025)
        if (! DB::table('pc_products')->exists()) {
            $now = now(); $rows = [];
            foreach ([['Batana (raw, 60 ml, 118 ml, rug gripper, shampoo)', 'batana'], ['Soap', 'soap'], ['Turmeric soap', 'turmeric'], ['Ear wax remover', 'ear wax|earwax'], ['Dehumidifier', 'dehumidifier'], ['Argan oil', 'argan'], ['Honey bee cream', 'honey bee|bee honey|honey cream']] as [$n, $w])
                $rows[] = ['fk_id_ent' => 1, 'name' => $n, 'match_words' => $w, 'owner_party_id' => null, 'treatment' => 'SHARE', 'note' => 'Partnership product (owner 20-12)', 'created_at' => $now, 'updated_at' => $now];
            foreach ([['Window handles', 'window handle'], ['Toilet brush', 'toilet brush']] as [$n, $w])
                $rows[] = ['fk_id_ent' => 1, 'name' => $n, 'match_words' => $w, 'owner_party_id' => null, 'treatment' => 'SHARE', 'note' => 'The owner\'s own stock – choose its owner and SHARE / COST / OWNER (owner 20-12)', 'created_at' => $now, 'updated_at' => $now];
            DB::table('pc_products')->insert($rows);
        }
        if (! DB::table('sidebar_modules')->where('module_key', 'M_11_CAPITAL')->exists()) {
            $parent = DB::table('sidebar_modules')->where('module_key', 'SEC_11')->value('id_module');
            if ($parent) DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_11_CAPITAL', 'module_name' => 'Partner capital', 'icon' => 'pie', 'url' => '#/partner-capital', 'parent_id' => $parent,
                'sort_order' => 2, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => null, 'f_new_tab' => 0, 'roles' => 'OWNER, FINANCE, PARTNER (own)', 'screen_no' => null, 'forms' => null]);
        }
    }

    public function down(): void
    {
        foreach (['pc_snapshots', 'pc_products', 'pc_events', 'pc_members', 'pc_ventures'] as $t) Schema::dropIfExists($t);
        DB::table('sidebar_modules')->where('module_key', 'M_11_CAPITAL')->delete();
    }
};
