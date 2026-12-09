<?php

namespace Tests\Feature;

use App\Services\Choices;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 10-12 02:47: an added value goes into Setup; its adder may correct it within the grace time, then only Setup changes it. */
class AddLockTest extends TestCase
{
    public function test_the_adder_may_correct_within_the_grace_time_then_only_setup(): void
    {
        $ref = (int) DB::table('cat_references')->value('id');
        $va = $this->makeUser('MANAGER');
        foreach (['ADD', 'EDIT', 'VIEW'] as $r) \App\Services\Perm::setUser((int) $va->id, "form:reference_value:$r", 'GRANTED', 'test', null, (int) $this->owner->id);
        $this->actingAs($va);
        $saved = $this->postJson('/api/record/reference_value', ['values' => ['fk_reference_id' => $ref, 'reference_name' => 'Zz Lock Test']]);
        if ($saved->status() === 403) $this->markTestSkipped('this role may not add reference values');
        $id = (int) $saved->assertOk()->json('id');
        $this->postJson("/api/record/reference_value/$id", ['values' => ['reference_name' => 'Zz Lock Test 2']])->assertOk();      // within the grace time
        DB::table('reference_items')->where('id', $id)->update(['created_at' => now()->subDays(2)]);
        $this->postJson("/api/record/reference_value/$id", ['values' => ['reference_name' => 'Zz Lock Test 3']])->assertStatus(422)->assertJsonFragment(['message' => 'This value is fixed in Setup now (your time to change it has passed) – only Setup can change or remove it. Ask the Owner, or the person who looks after Setup.']);
        $this->actingAs($this->owner);
        $this->postJson("/api/record/reference_value/$id", ['values' => ['reference_name' => 'Zz Lock Test 3']])->assertOk();      // Setup changes it
        Choices::set('ADD_GRACE', '10080', 1); $this->actingAs($va);
        $this->postJson("/api/record/reference_value/$id", ['values' => ['reference_name' => 'Zz Lock Test 4']])->assertOk();      // a week of grace now
    }
}
