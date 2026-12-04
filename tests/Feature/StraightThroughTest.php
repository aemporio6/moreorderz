<?php

namespace Tests\Feature;

use App\Services\RecordService;
use App\Services\StraightThrough;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** THE BIG PLAN 3.2: how much of the day went through by itself – per area, on Today, Home, Automatic steps and the morning summary. */
class StraightThroughTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }

    public function test_each_area_counts_by_itself_by_hand_and_waiting(): void
    {
        $this->actingAs($this->owner); \App\Services\Context::set(1, $this->owner->id); $today = date('Y-m-d');
        $bank = $this->f('fin_bank_accounts', ['company_id' => 1, 'account_label' => 'ST bank', 'currency' => 'GBP']);
        foreach (['AUTO', 'AUTO', 'MANUAL'] as $i => $st) $this->f('fin_bank_transactions', ['bank_txn_id' => 'ST-' . $i, 'company_id' => 1, 'bank_account_id' => $bank, 'txn_date' => $today, 'amount' => -5, 'amount_gbp' => -5, 'currency' => 'GBP', 'match_status' => $st, 'matched_at' => now()]);
        $this->f('fin_bank_transactions', ['bank_txn_id' => 'ST-9', 'company_id' => 1, 'bank_account_id' => $bank, 'txn_date' => $today, 'amount' => -7, 'amount_gbp' => -7, 'currency' => 'GBP', 'match_status' => 'UNMATCHED']);
        foreach ([['active', 0], ['active', 0], ['active', 1], ['unmatched', 0]] as $i => [$src, $ed]) $this->f('t_sales', ['fk_id_ent' => 1, 'order_no' => 'ST-' . $i, 'sku' => 'ST', 'sale_source' => $src, 'f_edited' => $ed, 'created_at' => now()]);
        $po = $this->f('t_src_po', ['fk_id_ent' => 1, 'po_number' => 'PO-ST-5512', 'po_code' => 'PO-ST-5512', 'f_active' => 1]);
        $this->postJson('/api/capture', ['text' => 'Invoice for PO-ST-5512 total 12.00 USD'])->assertOk();      // placed by itself (3.1)
        $k = $this->postJson('/api/capture', ['text' => 'just a note'])->json('items.0');
        $this->postJson("/api/capture/{$k['id']}/place", ['action' => 'attach', 'entity' => 't_src_po', 'entity_id' => $po])->assertOk();      // by a hand
        $this->postJson('/api/capture', ['text' => 'another note']);      // waits
        $c = StraightThrough::count(1, $today);
        $this->assertSame([2, 1, 1], $c['bank']); $this->assertSame([2, 1, 1], $c['sales']); $this->assertSame([1, 1, 1], $c['files'], json_encode($c));

        $s = $this->getJson('/api/today')->assertOk()->json('straight');
        $this->assertSame([5, 3, 3], [$s['auto'], $s['hand'], $s['waiting']]); $this->assertSame((int) round(5 * 100 / 11), $s['pct']);
        $this->assertSame(['Bank lines', 'Sale lines', 'Files & captures'], array_slice(array_column($s['needs'], 'name'), 0, 3), 'where hands are still needed, most first');
        $this->assertNull($this->actingAs($this->makeUser('VA'))->getJson('/api/today')->json('straight'), 'a VA does not get the company figure');
        $card = collect($this->actingAs($this->owner)->getJson('/api/home')->json('cards'))->firstWhere('label', 'Done by itself today');
        $this->assertSame($s['pct'] . ' %', $card['value']);
        $this->assertSame($s['pct'], $this->getJson('/api/auto-steps')->json('straight.pct'));

        // yesterday kept for the trend and the morning summary
        DB::table('t_sales')->update(['created_at' => now()->subDay()]); DB::table('fin_bank_transactions')->update(['matched_at' => now()->subDay()]);
        $line = StraightThrough::digestLine(1);
        $this->assertStringStartsWith('DONE BY ITSELF YESTERDAY: 57 % (4 of 7) – Bank lines 67 %, Sale lines 50 %', (string) $line, (string) $line);
        $this->assertStringContainsString('DONE BY ITSELF YESTERDAY', (string) \App\Services\TaskDigest::text($this->owner->id, $today, true));
        // a rule closes its own task: counted as done by itself
        $t = \App\Services\TaskEngine::open('FIN_BANK_UNMATCHED', ['99901'], 'Audit rule task', ['ent' => 1]); $this->assertNotNull($t);
        \App\Services\TaskEngine::close('FIN_BANK_UNMATCHED', ['99901']);
        $this->assertSame(1, StraightThrough::count(1, $today)['tasks'][0]);
        $this->assertNotEmpty(collect($this->getJson('/api/auto-steps')->json('straight.trend'))->firstWhere('day', date('Y-m-d', strtotime('-1 day'))));
    }
}
