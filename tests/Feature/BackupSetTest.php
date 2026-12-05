<?php

namespace Tests\Feature;

use App\Services\BackupSet;
use App\Services\Settings;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 10.1 (owner 05-12 04:08): one complete set – database + every uploaded file + code version + manifest with checksums, encrypted with the Owner's key. */
class BackupSetTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp(); \App\Services\Choices::set('SECURE_2FA', 'IF_SET_UP', 1);      // the sensitive zone (9.4) is its own test – here a login without two-step goes on
        $this->tmp = sys_get_temp_dir() . '/mo-bset-' . bin2hex(random_bytes(4));
        mkdir("$this->tmp/up/private/documents", 0777, true); mkdir("$this->tmp/up/backups", 0777, true); mkdir("$this->tmp/up/ds_tmp", 0777, true);
        file_put_contents("$this->tmp/up/private/documents/invoice 1.pdf", '%PDF invoice ' . random_bytes(2500000));      // 2.5 MB that does not pack smaller: three encrypted pieces
        file_put_contents("$this->tmp/up/owner-logo.png", 'PNGDATA');
        file_put_contents("$this->tmp/up/ds_tmp/work.csv", 'temporary');
        file_put_contents("$this->tmp/up/backups/old.sql.gz", 'not twice');
        file_put_contents("$this->tmp/dump.sql.gz", gzencode("CREATE TABLE `x` (id int);\n-- Dump completed\n"));
        BackupSet::$uploadsBase = "$this->tmp/up"; BackupSet::$setsRoot = "$this->tmp/sets";
        Settings::set(BackupSet::KEY_SETTING, '', 0); Settings::flush();
    }

    protected function tearDown(): void
    {
        BackupSet::$uploadsBase = BackupSet::$setsRoot = null;
        exec('rm -rf ' . escapeshellarg($this->tmp));
        parent::tearDown();
    }

    public function test_a_set_without_a_key_is_complete_and_says_it_is_not_encrypted(): void
    {
        $m = BackupSet::make('2026-12-05_031500', "$this->tmp/dump.sql.gz");
        $this->assertFalse($m['encrypted']); $this->assertSame(['database.sql.gz', 'files.tar.gz', 'files-list.json'], array_column($m['parts'], 'name'));
        $this->assertSame(2, $m['files'], 'the two uploads – never the backups or the temporary folders');
        $this->assertSame(BackupSet::commit(), $m['commit']); $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', (string) $m['commit']);
        $list = json_decode((string) file_get_contents(BackupSet::dirOf('2026-12-05_031500') . "/files-list.json"), true);
        $this->assertSame(['owner-logo.png', 'private/documents/invoice 1.pdf'], array_column($list, 'path'));
        $this->assertSame(hash('sha256', 'PNGDATA'), $list[0]['sha256']);
        exec('tar -tzf ' . escapeshellarg(BackupSet::dirOf('2026-12-05_031500') . "/files.tar.gz"), $inTar);
        $this->assertSame(['owner-logo.png', 'private/documents/invoice 1.pdf'], $inTar);
        $this->assertTrue(BackupSet::verify('2026-12-05_031500')['ok']);
        $this->assertStringContainsString('NOT encrypted', BackupSet::status()['note']);
    }

    public function test_encrypted_set_opens_only_with_the_owners_key_and_a_changed_part_is_caught(): void
    {
        $k = BackupSet::newKey((int) $this->owner->id); Settings::flush();
        $this->assertStringNotContainsString(explode('SECRET:', $k['file'])[1], json_encode(DB::table('sys_settings')->get()), 'the secret half is never kept');
        $this->assertStringNotContainsString('SECRET', json_encode(DB::table('sys_audit_log')->latest('id')->first()), 'nor written in the history');
        $m = BackupSet::make('2026-12-05_031600', "$this->tmp/dump.sql.gz");
        $this->assertTrue($m['encrypted']); $this->assertSame($k['fingerprint'], $m['key_fingerprint']);
        $dir = BackupSet::dirOf('2026-12-05_031600');
        $this->assertSame(['database.sql.gz.enc', 'files-list.json.enc', 'files.tar.gz.enc', 'manifest.json'], array_map('basename', glob("$dir/*")), 'only encrypted parts and the manifest');
        $this->assertStringNotContainsString('invoice 1.pdf', (string) file_get_contents("$dir/manifest.json"), 'not even the file names are readable');
        $this->assertStringNotContainsString('%PDF invoice', (string) file_get_contents("$dir/files.tar.gz.enc"));

        $r = BackupSet::open('2026-12-05_031600', $k['file'], "$this->tmp/open1");
        $this->assertSame(2, $r['files']);
        $this->assertSame("CREATE TABLE `x` (id int);\n-- Dump completed\n", gzdecode((string) file_get_contents("$this->tmp/open1/database.sql.gz")));
        exec('tar -xzf ' . escapeshellarg("$this->tmp/open1/files.tar.gz") . ' -C ' . escapeshellarg("$this->tmp/open1"));
        $this->assertSame(hash_file('sha256', "$this->tmp/up/private/documents/invoice 1.pdf"), hash_file('sha256', "$this->tmp/open1/private/documents/invoice 1.pdf"), 'the file comes back exactly');

        $other = BackupSet::newKey((int) $this->owner->id); Settings::flush();
        try { BackupSet::open('2026-12-05_031600', $other['file'], "$this->tmp/open2"); $this->fail('another key opened it'); } catch (\InvalidArgumentException $e) { $this->assertStringContainsString('another backup key', $e->getMessage()); }
        $this->assertTrue(BackupSet::open('2026-12-05_031600', $k['file'], "$this->tmp/open3")['files'] === 2, 'the old key file still opens the sets made with it');

        $f = fopen("$dir/files.tar.gz.enc", 'r+b'); fseek($f, 2000); fwrite($f, 'X'); fclose($f);      // one byte changed
        $v = BackupSet::verify('2026-12-05_031600'); $this->assertFalse($v['ok']); $this->assertSame(['files.tar.gz.enc was changed or is damaged'], $v['problems']);
        try { BackupSet::open('2026-12-05_031600', $k['file'], "$this->tmp/open4"); $this->fail('a damaged set opened'); } catch (\RuntimeException $e) { $this->assertStringContainsString('damaged', $e->getMessage()); }
        // even when somebody also rewrites the manifest's checksum, the piece itself does not open (it is authenticated)
        $mf = "$dir/manifest.json"; $mm = json_decode((string) file_get_contents($mf), true);
        foreach ($mm['parts'] as &$p) if ($p['stored_as'] === 'files.tar.gz.enc') $p['stored_sha256'] = hash_file('sha256', "$dir/files.tar.gz.enc"); unset($p);
        file_put_contents($mf, json_encode($mm));
        try { BackupSet::open('2026-12-05_031600', $k['file'], "$this->tmp/open5"); $this->fail('a changed piece opened'); } catch (\RuntimeException $e) { $this->assertStringContainsString('does not open', $e->getMessage()); }
        // a part cut short (its last piece gone) never opens as if it were whole
        $db = "$dir/database.sql.gz.enc"; $h = fopen($db, 'r+b'); ftruncate($h, 5); fclose($h);      // only the header left
        foreach ($mm['parts'] as &$p) if ($p['stored_as'] === 'database.sql.gz.enc') { $p['stored_sha256'] = hash_file('sha256', $db); $p['stored_bytes'] = 5; } unset($p);
        file_put_contents($mf, json_encode($mm)); clearstatcache();
        try { BackupSet::open('2026-12-05_031600', $k['file'], "$this->tmp/open6"); $this->fail('a cut-off part opened'); } catch (\RuntimeException $e) { $this->assertStringContainsString('cut off', $e->getMessage()); }
    }

    public function test_the_owner_makes_the_key_on_health_and_nobody_else_can(): void
    {
        $this->actingAs($this->owner);
        $h = $this->getJson('/api/health')->assertOk()->json('backup_sets'); $this->assertFalse($h['encrypted']); $this->assertTrue($h['crypto']);
        $r = $this->postJson('/api/backups/key')->assertOk(); $this->assertSame('no-store, private', $r->headers->get('Cache-Control'));
        $this->assertStringContainsString('SECRET:', $r->json('file')); Settings::flush();
        $h = $this->getJson('/api/health')->json('backup_sets'); $this->assertTrue($h['encrypted']); $this->assertSame($r->json('fingerprint'), $h['key']);
        $this->assertStringNotContainsString('SECRET', json_encode($h));
        $this->actingAs($this->makeUser('MANAGER'))->postJson('/api/backups/key')->assertForbidden();
        BackupSet::make('2026-12-05_031700', "$this->tmp/dump.sql.gz");
        $this->actingAs($this->owner)->postJson('/api/backups/sets/2026-12-05_031700/verify')->assertOk()->assertJson(['ok' => true]);
        $this->postJson('/api/backups/sets/..%2F..%2Fetc/verify')->assertNotFound();
        $this->assertStringContainsString("'#hKeyGo'", (string) file_get_contents(public_path('app/app.js')));
    }

    public function test_dry_run_writes_nothing_and_sets_live_in_year_month_day_folders(): void
    {
        $d = BackupSet::dry(); $this->assertSame(2, $d['files']); $this->assertFalse(is_dir("$this->tmp/sets") && glob("$this->tmp/sets/*"));
        BackupSet::make('2026-12-05_031500', "$this->tmp/dump.sql.gz"); BackupSet::make('2026-12-05_140210', "$this->tmp/dump.sql.gz");
        $this->assertFileExists("$this->tmp/sets/2026/12-December/2026-12-05 Sat/03-15-00/manifest.json");
        $this->assertFileExists("$this->tmp/sets/2026/12-December/2026-12-05 Sat/14-02-10/manifest.json", 'a second set the same day sits beside it by its time');
        // a set of the first (flat) layout is moved once
        mkdir("$this->tmp/sets/2026-11-30_031500"); file_put_contents("$this->tmp/sets/2026-11-30_031500/manifest.json", json_encode(['set' => '2026-11-30_031500', 'made_at' => '', 'commit' => null, 'encrypted' => false, 'key_fingerprint' => null, 'files' => 0, 'tables' => 1, 'parts' => []]));
        $this->assertContains('2026-11-30_031500', array_column(BackupSet::all(), 'set'));
        $this->assertDirectoryDoesNotExist("$this->tmp/sets/2026-11-30_031500"); $this->assertFileExists("$this->tmp/sets/2026/11-November/2026-11-30 Mon/03-15-00/manifest.json");
        $tree = BackupSet::tree(); $this->assertArrayHasKey('2026-12-05 Sat', $tree['2026']['12-December']);
    }

    public function test_retention_over_two_years_days_weeks_months_years_and_the_newest_never_goes(): void
    {
        $sets = []; for ($t = strtotime('2024-11-01'); $t <= strtotime('2026-12-05'); $t += 86400) $sets[] = date('Y-m-d', $t) . '_031500';
        $sets[] = '2026-12-05_140000';      // a second set today
        $k = BackupSet::keep($sets, null, '2026-12-05');
        $kept = array_keys($k); sort($kept);
        $this->assertArrayHasKey('2026-12-05_140000', $k); $this->assertContains('the newest set', $k['2026-12-05_140000']);
        $this->assertArrayNotHasKey('2026-12-05_031500', $k, 'a day keeps its last set');
        foreach (range(0, 29) as $i) $this->assertArrayHasKey(date('Y-m-d', strtotime("2026-12-05 -$i days")) . ($i ? '_031500' : '_140000'), $k, "day -$i");
        $this->assertArrayNotHasKey('2026-11-05_031500', $k, 'a Thursday 30 days ago is gone');
        $this->assertArrayHasKey('2026-09-20_031500', $k, 'a Sunday 11 weeks ago is kept'); $this->assertContains('a week of the last 12 weeks', $k['2026-09-20_031500']);
        $this->assertArrayNotHasKey('2026-08-30_031500', $k, 'a Sunday 14 weeks ago (not a month\'s first) is gone');
        $this->assertArrayHasKey('2025-01-01_031500', $k, 'the first of a month within 24 months'); $this->assertArrayNotHasKey('2025-01-02_031500', $k);
        $this->assertArrayHasKey('2024-11-01_031500', $k, 'the year\'s first – for good (also the oldest month)');
        $this->assertArrayNotHasKey('2024-12-01_031500', $k, 'a month beyond 24 months and not the year\'s first goes');
        $this->assertSame(['the year\'s set – kept for good', ], array_values(array_filter($k['2024-11-01_031500'], fn ($x) => str_contains($x, 'year'))));
        $n = count($kept); $this->assertLessThan(80, $n); $this->assertGreaterThan(55, $n);
        // the settings change it
        \App\Services\Settings::set('BACKUP_KEEP_DAYS', '14', 0); \App\Services\Settings::flush();
        $k2 = BackupSet::keep($sets, null, '2026-12-05'); $this->assertArrayNotHasKey('2026-11-19_031500', $k2, 'Thursday 16 days ago goes with 14 days');
        $this->assertArrayHasKey('2026-11-22_031500', $k2, 'a Sunday stays as the week\'s');
        // prune on real folders: never the newest, an emptied day folder goes too
        foreach (['2024-06-04_031500', '2024-06-05_031500', '2026-12-04_031500'] as $x) BackupSet::make($x, "$this->tmp/dump.sql.gz");
        BackupSet::prune();      // (each make prunes too)
        $left = array_column(BackupSet::all(), 'set'); $this->assertContains('2026-12-04_031500', $left); $this->assertContains('2024-06-04_031500', $left, 'the year\'s first');
        $this->assertNotContains('2024-06-05_031500', $left); $this->assertDirectoryDoesNotExist("$this->tmp/sets/2024/06-June/2024-06-05 Wed");
    }
}
