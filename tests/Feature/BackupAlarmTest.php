<?php

namespace Tests\Feature;

use App\Services\BackupHealth;
use App\Services\BackupRestore;
use App\Services\BackupSet;
use App\Services\Context;
use App\Services\Settings;
use App\Services\Today;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 10.6: the backup alarm – each cause raises it, fixing clears it, only the real Owner gets it (Today and the morning summary). */
class BackupAlarmTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/mo-balm-' . bin2hex(random_bytes(4));
        mkdir("$this->tmp/up", 0777, true); file_put_contents("$this->tmp/up/a.pdf", random_bytes(500));
        file_put_contents("$this->tmp/dump.sql.gz", gzencode("-- Dump completed\n"));
        BackupSet::$uploadsBase = "$this->tmp/up"; BackupSet::$setsRoot = "$this->tmp/sets"; BackupHealth::$freeBytes = 10 * 1024 ** 3; BackupHealth::$quiet = false;
        Settings::set(BackupSet::KEY_SETTING, '', 0); Settings::flush();
    }

    protected function tearDown(): void
    {
        BackupSet::$uploadsBase = BackupSet::$setsRoot = null; BackupHealth::$freeBytes = null; exec('rm -rf ' . escapeshellarg($this->tmp));
        parent::tearDown();
    }

    private function fresh(): string
    {
        $s = date('Y-m-d_His', time() - 3600); BackupSet::make($s, "$this->tmp/dump.sql.gz");
        BackupSet::note($s, 'proof', ['ok' => true, 'problems' => [], 'at' => date('Y-m-d H:i')]);
        BackupSet::newKey((int) $this->owner->id); Settings::flush();
        return $s;
    }

    private function line(object $u): ?array { Context::set(1, $u->id); return collect(\App\Services\ControlRoom::todayLines($u, 1))->first(fn ($l) => str_starts_with($l['title'], 'Backups')); }

    public function test_every_cause_raises_it_and_fixing_clears_it(): void
    {
        $this->assertSame('red', BackupHealth::check()['status']); $this->assertContains('No backup set yet.', BackupHealth::check()['red']);
        $s = $this->fresh();
        $this->assertSame('ok', BackupHealth::check()['status'], BackupHealth::check()['detail']);
        $this->assertNull($this->line($this->owner), 'nothing on Today when all is well');
        // a step failed
        DB::table('sys_job_runs')->insert(['job_code' => 'BACKUP_SET', 'run_status' => 'FAILED', 'error_text' => 'tar not found', 'started_at' => now(), 'finished_at' => now()]);
        $this->assertStringContainsString('tar not found', BackupHealth::check()['detail']);
        DB::table('sys_job_runs')->insert(['job_code' => 'BACKUP_SET', 'run_status' => 'OK', 'started_at' => now(), 'finished_at' => now()]);
        $this->assertSame('ok', BackupHealth::check()['status'], 'cleared by the next good run');
        // not proven
        BackupSet::note($s, 'proof', ['ok' => false, 'problems' => ['1 file(s) do not match the list'], 'at' => 'x']);
        $this->assertSame('red', BackupHealth::check()['status']); BackupSet::note($s, 'proof', ['ok' => true, 'problems' => [], 'at' => 'x']);
        // no room on the disk
        BackupHealth::$freeBytes = 100; $this->assertStringContainsString('fewer than 3 more sets', BackupHealth::check()['detail']); BackupHealth::$freeBytes = 10 * 1024 ** 3;
        // no key: amber, said plainly
        Settings::set(BackupSet::KEY_SETTING, '', 0); Settings::flush();
        $b = BackupHealth::check(); $this->assertSame('warn', $b['status']); $this->assertStringContainsString('not encrypted', $b['detail']);
        BackupSet::newKey((int) $this->owner->id); Settings::flush();
        $this->assertSame('ok', BackupHealth::check()['status']);
    }

    public function test_an_old_set_is_red_and_only_the_real_owner_sees_it_on_today(): void
    {
        $old = date('Y-m-d_His', time() - 30 * 3600); BackupSet::make($old, "$this->tmp/dump.sql.gz"); BackupSet::note($old, 'proof', ['ok' => true, 'problems' => []]);
        BackupSet::newKey((int) $this->owner->id); Settings::flush();
        $b = BackupHealth::check(); $this->assertSame('red', $b['status']); $this->assertStringContainsString('hours old', $b['detail']);
        $l = $this->line($this->owner); $this->assertNotNull($l); $this->assertSame('#/backups', $l['url']); $this->assertSame('Fix', $l['button']);
        foreach (['MANAGER', 'FINANCE'] as $r) $this->assertNull($this->line($this->makeUser($r)), "$r never gets it");
        $co = $this->makeUser('OWNER'); DB::table('t_users')->where('id', $co->id)->update(['custom_role' => 'Co-owner']); $this->assertNull($this->line($co->fresh()), 'an Owner-like role does not either');
        // the morning summary carries it under CHECKS TO LOOK AT
        $text = json_encode(\App\Services\TaskDigest::today((int) $this->owner->id));
        $this->assertStringContainsString('Backups', (string) $text);
        // a new set clears it by itself
        $s = date('Y-m-d_His', time() - 600); BackupSet::make($s, "$this->tmp/dump.sql.gz"); BackupSet::note($s, 'proof', ['ok' => true, 'problems' => []]);
        $this->assertNull($this->line($this->owner));
        $this->assertArrayHasKey('backups', \App\Services\ControlRoom::CHECKS);
    }

    public function test_google_cutting_the_drive_sign_in_says_connect_again(): void
    {
        \App\Services\DriveBackup::$adapter = new class { };      // signed in, as far as the tool knows
        try {
            DB::table('sys_backup_drive')->insert(['backup_set' => '2026-12-15_031602', 'status' => 'FAILED', 'tries' => 8, 'why' => 'Google sign-in failed – HTTP 400: Token has been expired or revoked.']);
            $b = BackupHealth::check(); $this->assertSame('red', $b['status']);
            $this->assertStringContainsString('Google cut the sign-in (expired or taken back) – Backups › Connect again', $b['detail']);
            DB::table('sys_backup_drive')->insert(['backup_set' => '2026-12-16_031600', 'status' => 'FAILED', 'tries' => 2, 'why' => 'checksum differs']);
            $this->assertStringContainsString('did not go to Google Drive on 2 tries: checksum differs', BackupHealth::check()['detail'], 'another cause keeps its own words');
        } finally { \App\Services\DriveBackup::$adapter = null; }
    }
}
