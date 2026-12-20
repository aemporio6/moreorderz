<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 20-12: from the real tool into the practice copy with a one-time key – once, 2 minutes, signed, only the same login. */
class PracticeBridgeTest extends TestCase
{
    public function test_a_one_time_key_opens_the_practice_copy_once(): void
    {
        $this->actingAs($this->owner);
        config(['app.practice' => false]);
        $t = \App\Services\PracticeBridge::make($this->owner); $this->assertMatchesRegularExpression('/^[\w-]+\.[\w-]+$/', $t);
        config(['app.practice' => true, 'app.practice_bridge_key' => storage_path('app/practice_bridge.key')]);
        auth()->logout();
        $this->get('/practice-enter?t=' . rawurlencode($t))->assertRedirect();
        $this->assertSame((int) $this->owner->id, (int) auth()->id());
        auth()->logout();
        $this->get('/practice-enter?t=' . rawurlencode($t))->assertOk()->assertSee('used already');      // once
        $this->get('/practice-enter?t=' . rawurlencode($t . 'x'))->assertOk()->assertSee('not right');      // tampered
        $this->assertGuest();
        config(['app.practice' => false]);
    }
}
