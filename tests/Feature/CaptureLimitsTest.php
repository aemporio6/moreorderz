<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** THE BIG PLAN 2.4: the capture agent only attaches; captured money waits for a person to book it; every capture is in the log; the device door opens nothing else. */
class CaptureLimitsTest extends TestCase
{
    public function test_only_attach_money_waits_for_a_person_and_everything_is_logged(): void
    {
        $sup = (int) \App\Services\RecordService::save('t_src_suppliers', ['supplier_name' => 'Limits Supplier'])['id'];
        $tok = $this->actingAs($this->owner)->postJson('/api/devices/here', ['kind' => 'PHONE', 'name' => 'Owner Samsung'])->json('token');
        auth()->logout(); $this->app['auth']->forgetGuards(); $h = ['Authorization' => 'Device ' . $tok];
        $x = $this->withHeaders($h)->postJson('/api/device/capture', ['text' => 'Payment proof: total 1,250 USD paid to Limits Supplier'])->assertOk()->json('items.0');
        foreach (['open', 'packaging', 'form', 'skip'] as $a) $this->withHeaders($h)->postJson("/api/device/capture/{$x['id']}/place", ['action' => $a, 'entity' => 't_src_suppliers', 'entity_id' => $sup])->assertStatus(422);
        $this->withHeaders($h)->postJson("/api/device/capture/{$x['id']}/place", ['action' => 'attach', 'entity' => 't_src_suppliers', 'entity_id' => $sup])->assertOk();
        $fresh = fn () => $this->app['auth']->forgetGuards();      // every real request starts without a signed-in person
        $fresh(); $this->withHeaders($h)->getJson('/api/record/t_src_suppliers/' . $sup)->assertStatus(401);      // the device door opens only its own routes
        $fresh(); $this->withHeaders($h)->postJson('/api/record/t_src_suppliers/' . $sup, ['values' => ['supplier_name' => 'x']])->assertStatus(401);

        // money: the people who book money get it on Today, a VA does not
        $line = collect($this->actingAs($this->owner)->getJson('/api/today')->json('lines'))->firstWhere('kind', 'capture_money');
        $this->assertNotNull($line); $this->assertStringContainsString('1,250.00 USD on', $line['title']); $this->assertSame($x['id'], $line['capture']);
        $va = $this->makeUser('VA'); $this->assertNull(collect($this->actingAs($va)->getJson('/api/today')->json('lines'))->firstWhere('kind', 'capture_money'));
        $this->postJson("/api/capture/{$x['id']}/money", ['state' => 'booked'])->assertStatus(422);
        $this->actingAs($this->owner)->postJson("/api/capture/{$x['id']}/money", ['state' => 'booked'])->assertOk();
        $this->assertNull(collect($this->getJson('/api/today')->json('lines'))->firstWhere('kind', 'capture_money'), 'answered – the line leaves');

        // the log: who, when, from which device, where it went
        $l = collect($this->getJson('/api/captures')->assertOk()->json('rows'))->firstWhere('id', $x['id']);
        $this->assertSame(['Linked phone', 'Owner Samsung', 'DONE', 'booked'], [$l['from'], $l['device'], $l['status'], $l['money']]);
        $this->assertStringContainsString('Limits Supplier', $l['where']);
        $this->assertCount(1, $this->getJson('/api/captures?from=PHONE')->json('rows'));
        $this->assertCount(0, $this->getJson('/api/captures?from=CHROME')->json('rows'));
        $this->assertEmpty($this->actingAs($va)->getJson('/api/captures')->json('rows'), 'a VA sees only his own captures');
    }

    /** Found 04-12: a second new kind of document could never be made (empty code, unique per company) – placing such a file failed. */
    public function test_new_kinds_of_document_are_made_one_after_the_other(): void
    {
        $f = new \ReflectionMethod(\App\Services\Intake::class, 'docType');
        $a = $f->invoke(null, 1, 'Audit kind one'); $b = $f->invoke(null, 1, 'Audit kind two');
        $this->assertNotSame($a, $b); $this->assertSame($a, $f->invoke(null, 1, 'AUDIT KIND ONE'), 'the same kind is found again');
    }
}
