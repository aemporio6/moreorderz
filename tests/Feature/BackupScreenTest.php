<?php

namespace Tests\Feature;

use App\Services\BackupSet;
use App\Services\Settings;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 10.3: the Backups screen – a day or a range as one file, delete (never the newest), Back up now in the background; the real Owner only. */
class BackupScreenTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp(); \App\Services\Choices::set('SECURE_2FA', 'IF_SET_UP', 1);      // the sensitive zone (9.4) is its own test – here a login without two-step goes on
        $this->tmp = sys_get_temp_dir() . '/mo-bscr-' . bin2hex(random_bytes(4));
        mkdir("$this->tmp/up/private", 0777, true); file_put_contents("$this->tmp/up/private/a.pdf", random_bytes(1500));
        file_put_contents("$this->tmp/dump.sql.gz", gzencode("-- Dump completed\n"));
        BackupSet::$uploadsBase = "$this->tmp/up"; BackupSet::$setsRoot = "$this->tmp/sets";
        Settings::set(BackupSet::KEY_SETTING, '', 0); Settings::set(BackupSet::ASK, '', 0); Settings::flush();
        foreach (['2026-12-01_031500', '2026-12-02_031500', '2026-12-03_031500', '2026-12-04_031500'] as $s) BackupSet::make($s, "$this->tmp/dump.sql.gz");
    }

    protected function tearDown(): void
    {
        BackupSet::$uploadsBase = BackupSet::$setsRoot = null; exec('rm -rf ' . escapeshellarg($this->tmp));
        parent::tearDown();
    }

    public function test_a_range_downloads_as_one_tar_with_every_part_and_manifest(): void
    {
        $this->assertSame(['2026-12-03_031500', '2026-12-02_031500'], array_column(BackupSet::range('2026-12-02', '2026-12-03'), 'set'));
        $this->assertSame(['2026-12-03_031500', '2026-12-02_031500'], array_column(BackupSet::range('2026-12-03', '2026-12-02'), 'set'), 'either order');
        $this->actingAs($this->owner);
        $size = $this->getJson('/api/backups/size?from=2026-12-02&to=2026-12-03')->assertOk()->json();
        $this->assertSame(['2026-12-03_031500', '2026-12-02_031500'], $size['sets']); $this->assertSame(8, $size['files']);
        $r = $this->get('/api/backups/download?from=2026-12-02&to=2026-12-03')->assertOk();
        $this->assertSame('application/x-tar', $r->headers->get('Content-Type')); $this->assertStringContainsString('MoreOrderz-backups-2026-12-02-to-2026-12-03.tar', (string) $r->headers->get('Content-Disposition'));
        $body = $r->streamedContent(); $this->assertSame($size['bytes'], strlen($body), 'the size told first is the size sent');
        file_put_contents("$this->tmp/d.tar", $body); exec('tar -tf ' . escapeshellarg("$this->tmp/d.tar"), $list, $rc);
        $this->assertSame(0, $rc, 'a valid tar');
        $this->assertContains('MoreOrderz Backups/2026/12-December/2026-12-02 Wed/03-15-00/manifest.json', $list);
        $this->assertContains('MoreOrderz Backups/2026/12-December/2026-12-03 Thu/03-15-00/files.tar.gz', $list);
        $this->assertCount(8, $list);
        mkdir("$this->tmp/x"); exec('tar -xf ' . escapeshellarg("$this->tmp/d.tar") . ' -C ' . escapeshellarg("$this->tmp/x"));
        $this->assertSame(hash_file('sha256', BackupSet::dirOf('2026-12-02_031500') . '/database.sql.gz'), hash_file('sha256', "$this->tmp/x/MoreOrderz Backups/2026/12-December/2026-12-02 Wed/03-15-00/database.sql.gz"), 'byte for byte');
        $this->assertTrue(DB::table('sys_audit_log')->where('action', 'EXPORT')->where('reason', 'like', 'Backup sets downloaded%')->exists(), 'logged who and which');
        $this->getJson('/api/backups/download?from=2025-01-01&to=2025-01-02')->assertNotFound();
        $this->getJson('/api/backups/size?from=bad&to=x')->assertStatus(422);
    }

    public function test_only_the_real_owner_and_the_newest_is_never_deleted(): void
    {
        $m = $this->makeUser('MANAGER'); $co = $this->makeUser('OWNER'); DB::table('t_users')->where('id', $co->id)->update(['custom_role' => 'Co-owner']); $co->refresh();
        foreach ([$m, $co] as $u) { $this->actingAs($u);
            $this->getJson('/api/backups')->assertForbidden(); $this->get('/api/backups/download?from=2026-12-01&to=2026-12-04')->assertForbidden();
            $this->postJson('/api/backups/sets/2026-12-01_031500/delete')->assertForbidden(); $this->postJson('/api/backups/now')->assertForbidden(); }
        $this->actingAs($this->owner);
        $this->postJson('/api/backups/sets/2026-12-04_031500/delete')->assertStatus(422)->assertJson(['message' => 'The newest set is never deleted.']);
        $this->postJson('/api/backups/sets/2026-12-02_031500/delete')->assertOk();
        $this->assertNotContains('2026-12-02_031500', array_column(BackupSet::all(), 'set')); $this->assertDirectoryDoesNotExist("$this->tmp/sets/2026/12-December/2026-12-02 Wed");
        $this->assertTrue(DB::table('sys_audit_log')->where('action', 'DELETE')->where('reason', 'Backup set deleted by the Owner')->exists());
        $c = $this->postJson('/api/backups/sets/2026-12-03_031500/verify')->assertOk()->json(); $this->assertTrue($c['ok']);
        $tree = $this->getJson('/api/backups')->assertOk()->json('tree'); $this->assertTrue($tree['2026']['12-December']['2026-12-03 Thu'][0]['checked']['ok'], 'the check is kept and shown');
    }

    public function test_back_up_now_is_asked_here_and_made_by_the_scheduler(): void
    {
        $this->actingAs($this->owner);
        $this->postJson('/api/backups/now')->assertOk()->assertJson(['asked' => true]); Settings::flush();
        $this->assertNotNull(BackupSet::asked()); $this->assertNotNull($this->getJson('/api/backups')->json('asked'));
        $this->assertSame(4, count(BackupSet::all()), 'nothing made inside the web request');
        $this->assertStringContainsString("mo:backup --if-asked", (string) file_get_contents(base_path('routes/console.php')));
        $before = glob(\App\Services\Backups::dir() . '/mo-*.sql.gz') ?: [];
        try { $this->artisan('mo:backup', ['--if-asked' => true, '--no-set' => true])->assertExitCode(0); }
        finally { foreach (array_diff(glob(\App\Services\Backups::dir() . '/mo-*.sql.gz') ?: [], $before) as $f) @unlink($f); }      // the real dump this made is not kept
        Settings::flush();
        $this->assertNull(BackupSet::asked(), 'answered once');
        $this->artisan('mo:backup', ['--if-asked' => true])->assertExitCode(0);      // nothing asked → nothing done
        $this->assertStringContainsString('pageBackups', (string) file_get_contents(public_path('app/app.js')));
    }
}
