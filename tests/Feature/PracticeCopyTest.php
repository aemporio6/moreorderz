<?php

namespace Tests\Feature;

use App\Console\Commands\MoPracticeRefresh;
use App\Services\Connect\Messenger;
use App\Services\Sandbox;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 18-12: the practice copy – the whole tool copied into its own folder and database; nothing leaves it; the real tool is only read. */
class PracticeCopyTest extends TestCase
{
    public function test_the_real_tool_is_never_a_practice_copy_and_the_refresh_refuses_there(): void
    {
        $this->assertFalse(Sandbox::site()); $this->assertNull(Sandbox::copiedAt());
        $this->artisan('mo:practice-refresh')->expectsOutputToContain('not the practice copy')->assertExitCode(1);
        $this->get('/')->assertDontSee('PRACTICE COPY');
    }

    public function test_on_the_practice_copy_nothing_leaves_and_the_same_database_is_refused(): void
    {
        config(['app.practice' => true]); $this->assertTrue(Sandbox::site()); $this->assertTrue(Sandbox::is(1));
        $this->get('/login')->assertOk()->assertSee('PRACTICE COPY'); config(['app.practice' => false]); $this->get('/login')->assertOk()->assertDontSee('PRACTICE COPY'); config(['app.practice' => true]);      // the sign-in page says which copy this is
        $id = Messenger::queueEmail(1, null, 'someone@example.test', 'Hello', 'Body', null, 'TEST', null, null); $this->assertSame('IGNORED', DB::table('tm_messages')->where('id', $id)->value('status'));
        $this->artisan('mo:practice-refresh')->expectsOutputToContain('settings file was not found')->assertExitCode(1);
        $own = DB::connection()->getConfig(); $f = tempnam(sys_get_temp_dir(), 'env'); file_put_contents($f, "APP_NAME=x\nDB_HOST=127.0.0.1\nDB_DATABASE=\"{$own['database']}\"\nDB_USERNAME=u\nDB_PASSWORD='p w'\n");
        $this->assertSame(['DB_HOST' => '127.0.0.1', 'DB_DATABASE' => $own['database'], 'DB_USERNAME' => 'u', 'DB_PASSWORD' => 'p w'], MoPracticeRefresh::source($f));
        config(['app.practice_source' => $f]); $this->artisan('mo:practice-refresh')->expectsOutputToContain('must have its own database')->assertExitCode(1); unlink($f);
        $this->actingAs($this->owner)->get('/')->assertSee('PRACTICE COPY');
    }
}
