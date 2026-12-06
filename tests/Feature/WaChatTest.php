<?php

namespace Tests\Feature;

use App\Services\Connect\WaCommands;
use Tests\TestCase;

/** Owner 06-12: "Hi", "Salaam", thanks or only emoji on WhatsApp get no robot answer ("Which task?"). */
class WaChatTest extends TestCase
{
    public function test_plain_chat_is_not_a_command(): void
    {
        foreach (['Hi', 'Salaam MoreOrderz', 'I love you too', 'Thank you sir', '🌹❤️'] as $t) $this->assertTrue(WaCommands::chat($t), $t);
        foreach (['T-0012 DONE', 'done', 'ok', 'what are my tasks', 'stuck on T-4'] as $t) $this->assertFalse(WaCommands::chat($t), $t);
    }
}
