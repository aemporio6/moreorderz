<?php

namespace Tests\Feature;

use App\Services\BackupRestore;
use App\Services\BackupSet;
use App\Services\Settings;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 10.5: a restore that is proven – the set read back and compared, loaded into a test copy, a real restore only on the Owner's ask with a safety set first. */
class BackupRestoreTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp(); \App\Services\Choices::set('SECURE_2FA', 'IF_SET_UP', 1);
        $this->tmp = sys_get_temp_dir() . '/mo-brst-' . bin2hex(random_bytes(4));
        mkdir("$this->tmp/up/private", 0777, true); file_put_contents("$this->tmp/up/private/a.pdf", random_bytes(4000)); file_put_contents("$this->tmp/up/b.png", 'PNG');
        BackupSet::$uploadsBase = "$this->tmp/up"; BackupSet::$setsRoot = "$this->tmp/sets";
        Settings::set(BackupSet::KEY_SETTING, '', 0); Settings::set(BackupRestore::ASK, '', 0); Settings::flush();
    }

    protected function tearDown(): void
    {
        BackupSet::$uploadsBase = BackupSet::$setsRoot = null; exec('rm -rf ' . escapeshellarg($this->tmp));
        parent::tearDown();
    }

    /** a query on a connection of its own (the test's own transaction cannot see a table made by the restore) */
    private function outside(string $sql): string
    {
        $c = config('database.connections.' . config('database.default'));
        $p = new \Symfony\Component\Process\Process(['mysql', '-N', '-h', $c['host'], '-P', (string) ($c['port'] ?? 3306), '-u', $c['username'], $c['database'], '-e', $sql], null, ['MYSQL_PWD' => (string) $c['password']]); $p->run();
        return trim($p->getOutput());
    }

    /** a dump that holds every live table with its live rows (as mysqldump writes it) */
    private function dump(array $drop = [], array $extraRows = []): string
    {
        $out = '';
        foreach (DB::select("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'") as $r) { $t = (string) $r->t; if (in_array($t, $drop, true)) continue;
            $n = (int) DB::table($t)->count() + ($extraRows[$t] ?? 0);
            $out .= "CREATE TABLE `$t` (\n  `id` int\n);\n" . ($n ? "INSERT INTO `$t` VALUES " . implode(',', array_fill(0, $n, '(1)')) . ";\n" : ''); }
        file_put_contents("$this->tmp/dump.sql.gz", gzencode($out . "-- Dump completed on 2026-12-05\n"));
        return "$this->tmp/dump.sql.gz";
    }

    public function test_a_set_is_proven_and_the_proof_catches_a_missing_table_and_a_changed_file(): void
    {
        BackupSet::make('2026-12-04_031500', $this->dump());
        $p = BackupRestore::prove('2026-12-04_031500');
        $this->assertTrue($p['ok'], json_encode($p['problems'])); $this->assertSame(2, $p['files']); $this->assertGreaterThan(400, $p['tables']);
        BackupSet::make('2026-12-05_031500', $this->dump(['t_users']));
        $p = BackupRestore::prove('2026-12-05_031500'); $this->assertFalse($p['ok']); $this->assertStringContainsString('t_users', implode(' ', $p['problems']));
        // a file inside the tar that no longer matches its checksum (the manifest made to agree, so only the read-back can see it)
        BackupSet::make('2026-12-06_031500', $this->dump()); $dir = BackupSet::dirOf('2026-12-06_031500');
        $l = json_decode((string) file_get_contents("$dir/files-list.json"), true); $l[0]['sha256'] = str_repeat('0', 64); file_put_contents("$dir/files-list.json", json_encode($l));
        $m = json_decode((string) file_get_contents("$dir/manifest.json"), true);
        foreach ($m['parts'] as &$x) if ($x['name'] === 'files-list.json') { $x['stored_bytes'] = $x['bytes'] = filesize("$dir/files-list.json"); $x['stored_sha256'] = $x['sha256'] = hash_file('sha256', "$dir/files-list.json"); } unset($x);
        file_put_contents("$dir/manifest.json", json_encode($m));
        $p = BackupRestore::prove('2026-12-06_031500'); $this->assertFalse($p['ok']); $this->assertStringContainsString('do not match', implode(' ', $p['problems']));
        $this->actingAs($this->owner); $tree = $this->getJson('/api/backups')->assertOk()->json('tree');
        $this->assertTrue($tree['2026']['12-December']['2026-12-04 Fri'][0]['proof']['ok'], 'the proof is shown per set');
    }

    public function test_rows_are_counted_in_both_dump_shapes(): void
    {
        file_put_contents("$this->tmp/m.sql.gz", gzencode("CREATE TABLE `a` (\n `id` int\n);\nINSERT INTO `a` VALUES (1,'x'),(2,'y'),(3,'z');\nCREATE TABLE `b` (\n `id` int\n);\nINSERT INTO `b` VALUES\n(1,'p'),\n(2,'q'),\n(3,'r'),\n(4,'s');\nINSERT INTO `b` VALUES\n(5,'t');\n-- Dump completed\n"));
        $d = BackupRestore::readDump("$this->tmp/m.sql.gz");
        $this->assertSame(['a' => 3, 'b' => 5], $d['rows']); $this->assertTrue($d['complete']);
    }

    public function test_an_encrypted_set_is_proven_by_its_checksums_and_says_so(): void
    {
        BackupSet::newKey((int) $this->owner->id); Settings::flush();
        BackupSet::make('2026-12-04_031500', $this->dump());
        $p = BackupRestore::prove('2026-12-04_031500'); $this->assertTrue($p['ok']); $this->assertNull($p['tables']); $this->assertStringContainsString('only with your backup key', $p['how']);
    }

    public function test_test_restore_loads_into_the_separate_copy_and_never_touches_live(): void
    {
        $live = (int) DB::table('t_users')->count();
        $sql = "CREATE TABLE `zz_restore_probe` (`id` int);\nINSERT INTO `zz_restore_probe` VALUES (1),(2),(3);\n-- Dump completed on 2026-12-05\n";
        file_put_contents("$this->tmp/small.sql.gz", gzencode($sql)); BackupSet::make('2026-12-04_031500', "$this->tmp/small.sql.gz");
        $db = BackupRestore::testDb(); $this->assertNotSame((string) config('database.connections.' . config('database.default') . '.database'), $db);
        $r = BackupRestore::test('2026-12-04_031500');
        $this->assertTrue($r['ok']); $this->assertSame(['tables' => 1, 'rows' => 3], ['tables' => $r['tables'], 'rows' => $r['rows']]);
        $this->assertSame('3', $this->outside("SELECT COUNT(*) FROM `$db`.zz_restore_probe"), 'loaded into the test copy');
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('zz_restore_probe'), 'live untouched'); $this->assertSame($live, (int) DB::table('t_users')->count());
        $this->outside("DROP DATABASE IF EXISTS `$db`");      // never a DDL on the test's own connection (it would end the test's transaction)
    }

    public function test_a_real_restore_only_on_the_owners_ask_with_a_safety_set_first(): void
    {
        BackupSet::make('2026-12-04_031500', $this->dump());
        try { BackupRestore::real('2026-12-04_031500'); $this->fail('restored without the ask'); } catch (\InvalidArgumentException $e) { $this->assertStringContainsString('No standing ask', $e->getMessage()); }
        $this->actingAs($this->makeUser('MANAGER'))->postJson('/api/backups/sets/2026-12-04_031500/restore')->assertForbidden();
        $this->actingAs($this->owner)->postJson('/api/backups/sets/2026-12-04_031500/restore')->assertOk()->assertJson(['asked' => true]); Settings::flush();
        $this->assertSame('2026-12-04_031500', BackupRestore::asked()['set']);
        $this->assertCount(1, BackupSet::all(), 'nothing restored or made inside the web request');
        try { BackupRestore::real('2026-12-03_031500'); $this->fail('another set'); } catch (\InvalidArgumentException $e) { $this->assertStringContainsString('No standing ask', $e->getMessage()); }
        // the real one: a safety set first, then the database and the files of the asked set
        $small = "CREATE TABLE `zz_restore_probe` (`id` int);\nINSERT INTO `zz_restore_probe` VALUES (7),(8);\n-- Dump completed on 2026-12-05\n";
        file_put_contents("$this->tmp/small.sql.gz", gzencode($small)); BackupSet::make('2026-12-04_041500', "$this->tmp/small.sql.gz");
        $this->actingAs($this->owner)->postJson('/api/backups/sets/2026-12-04_041500/restore')->assertOk(); Settings::flush();
        unlink("$this->tmp/up/b.png"); $dumps = glob(\App\Services\Backups::dir() . '/mo-*.sql.gz') ?: [];
        try {
            $r = BackupRestore::real('2026-12-04_041500');
            $this->assertContains($r['safety'], array_column(BackupSet::all(), 'set'), 'the safety set is there');
            $this->assertGreaterThan('2026-12-04_041500', $r['safety'], 'taken now – before the restore');
            $this->assertSame('2', $this->outside('SELECT COUNT(*) FROM zz_restore_probe'), 'the database of the set is back');
            $this->assertFileExists("$this->tmp/up/b.png", 'the files of the set are back');
            $this->assertNull(BackupRestore::asked(), 'the ask is used up');
            $this->assertTrue(DB::table('sys_audit_log')->where('action', 'RESTORE')->where('reason', 'like', '%safety set%')->exists());
        } finally { $this->outside('DROP TABLE IF EXISTS zz_restore_probe'); foreach (array_diff(glob(\App\Services\Backups::dir() . '/mo-*.sql.gz') ?: [], $dumps) as $f) @unlink($f); }
        $this->assertStringContainsString("data-bres", (string) file_get_contents(public_path('app/app.js')));
    }

    /** Audit 24-12: the safety set taken first pushed out an earlier set of the same day – the very one that was asked for. */
    public function test_the_asked_set_and_the_safety_set_are_never_pruned_away(): void
    {
        $day = date('Y-m-d', strtotime('-1 day'));      // the first set of the year stays anyway: ask for the second one of the day
        BackupSet::make("{$day}_010000", $this->dump()); BackupSet::make("{$day}_020000", $this->dump());
        Settings::set(BackupRestore::ASK, json_encode(['set' => "{$day}_020000", 'by' => 1, 'at' => time()]), 0); Settings::flush();
        BackupSet::make("{$day}_030000", $this->dump()); $sets = fn () => array_column(BackupSet::all(), 'set');
        $this->assertContains("{$day}_020000", $sets(), 'asked for: stays while the ask stands');
        BackupSet::note("{$day}_030000", 'safety', ['before' => "{$day}_020000"]); Settings::set(BackupRestore::ASK, '', 0); Settings::flush();
        BackupSet::make("{$day}_040000", $this->dump());
        $this->assertNotContains("{$day}_020000", $sets(), 'the ask is used up: the usual rule again'); $this->assertContains("{$day}_030000", $sets(), 'the way back stays');
    }
}
