<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 20-12: highlight / right-wrong / notes on any screen, shared with the team; the calculator and calendar take the rate of the date. */
class PageMarksTest extends TestCase
{
    public function test_marks_are_put_changed_seen_and_done(): void
    {
        $this->actingAs($this->owner);
        $this->postJson('/api/marks', ['route' => '#/x', 'key' => ''])->assertStatus(422);
        $id = $this->postJson('/api/marks', ['route' => '#/partner-capital?tab=cash', 'key' => 'T|2026-01|Money in|£7,606.00', 'label' => '£7,606.00', 'color' => 'yellow'])->assertOk()->json('id');
        $this->postJson('/api/marks', ['route' => '#/partner-capital', 'key' => 'T|2026-01|Money in|£7,606.00', 'verdict' => 'WRONG', 'note' => 'The payout report says £7,605.90'])->assertOk()->assertJsonFragment(['id' => $id]);      // one mark per thing
        $m = $this->getJson('/api/marks?route=' . urlencode('#/partner-capital'))->assertOk()->json('marks');
        $this->assertCount(1, $m); $this->assertSame(['yellow', 'WRONG', 'The payout report says £7,605.90'], [$m[0]['color'], $m[0]['verdict'], $m[0]['note']]);
        $this->postJson('/api/marks', ['route' => '#/partner-capital', 'key' => 'T|2026-01|Money in|£7,606.00', 'color' => null, 'verdict' => null, 'note' => ''])->assertOk();      // all taken off = done
        $this->assertCount(0, $this->getJson('/api/marks?route=' . urlencode('#/partner-capital'))->json('marks'));
        $id2 = $this->postJson('/api/marks', ['route' => '#/home', 'key' => 'E|Today|12', 'color' => 'green'])->assertOk()->json('id');
        $this->postJson("/api/marks/$id2/done")->assertOk(); $this->assertNotNull(DB::table('mo_marks')->where('id', $id2)->value('done_at'));
    }

    public function test_the_rate_of_a_date_is_the_latest_on_or_before_it(): void
    {
        $this->actingAs($this->owner);
        DB::table('fin_fx_rates')->insert([['rate_date' => '2026-03-02', 'currency' => 'USD', 'rate_to_gbp' => 0.79, 'source' => 'ECB'], ['rate_date' => '2026-03-09', 'currency' => 'USD', 'rate_to_gbp' => 0.77, 'source' => 'ECB']]);
        $r = collect($this->getJson('/api/rates-on?date=2026-03-05')->assertOk()->json('rates'))->firstWhere('currency', 'USD');
        $this->assertSame(['2026-03-02', 0.79], [$r['rate_date'], $r['rate']]);
        $r = collect($this->getJson('/api/rates-on?date=2026-03-09')->json('rates'))->firstWhere('currency', 'USD'); $this->assertSame(0.77, $r['rate']);
    }
}
