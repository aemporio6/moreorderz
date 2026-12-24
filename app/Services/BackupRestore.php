<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * Phase 10.5 (owner 05-12 04:08 "nothing lost"): a restore that is PROVEN, not hoped for.
 * Built on what was there: Backups::drill (MR-0095 – once a month the newest dump is read end to end and its tables compared with live),
 * BackupSet::verify (each part's checksum) and BackupSet::open (a set opened with the Owner's key file, every checksum checked).
 *   1. prove($set) – each night after the set: an unencrypted set is read back fully (the dump end to end: complete, every live table in it,
 *      rows per table against live; every file of files-list.json found in files.tar.gz with its size and SHA-256); an encrypted set is proven
 *      by its checksums only (it cannot be opened without the Owner's key file – said so on the screen).
 *   2. test($set) – mo:restore {set} --test: the dump is loaded into a SEPARATE database (never live) and its tables / rows compared.
 *   3. real – the Owner asks on the Backups screen (with his second step); only the command mo:restore {set} --real does it, and only while
 *      that ask stands (24 h): a fresh safety set first, then the database and the files; every step logged.
 */
class BackupRestore
{
    public const ASK = 'BACKUP_RESTORE_ASKED';

    private static function tmp(): string { $d = sys_get_temp_dir() . '/mo-prove-' . bin2hex(random_bytes(5)); mkdir($d, 0700, true); return $d; }
    private static function rm(string $d): void { if (is_dir($d) && str_starts_with($d, sys_get_temp_dir())) (new Process(['rm', '-rf', $d]))->run(); }

    /** Read a dump: tables and rows per table (rows = the tuples of its INSERT lines), and whether it is complete. */
    public static function readDump(string $gz): array
    {
        $fh = gzopen($gz, 'r') ?: throw new \RuntimeException('The database part cannot be opened.');
        $rows = []; $last = ''; $cur = null; $ins = false;
        while (($line = gzgets($fh, 1 << 22)) !== false) {
            if (preg_match('/^CREATE TABLE `([^`]+)`/', $line, $m)) { $rows[$m[1]] = 0; $cur = $m[1]; }
            elseif (preg_match('/^INSERT INTO `([^`]+)`(?: \([^)]*\))? VALUES\s*(.*)$/s', $line, $m)) {      // MySQL: all rows on the line; MariaDB: "VALUES" then one row per line
                $cur = $m[1]; $rest = trim($m[2]); $rows[$cur] = $rows[$cur] ?? 0;
                if ($rest !== '') $rows[$cur] += substr_count($rest, '),(') + 1;
                $ins = ! str_ends_with(rtrim($line), ';'); }
            elseif (! empty($ins) && $cur && str_starts_with($line, '(')) { $rows[$cur] += substr_count($line, '),(') + 1; if (str_ends_with(rtrim($line), ';')) $ins = false; }
            if (trim($line) !== '') $last = $line;
        }
        $whole = gzeof($fh); gzclose($fh);
        return ['rows' => $rows, 'complete' => $whole && str_contains($last, 'Dump completed')];
    }

    /** Reading the test copy goes through a connection of its own (another session than the caller's – never mixed with its transaction). */
    private static function conn(?string $db): \Illuminate\Database\Connection
    {
        if (! $db) return DB::connection();
        if (! config('database.connections.mo_restore_check')) config(['database.connections.mo_restore_check' => config('database.connections.' . config('database.default'))]);
        return DB::connection('mo_restore_check');
    }

    private static function liveTables(?string $db = null): array
    {
        $out = [];
        foreach (self::conn($db)->select('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = ' . ($db ? '?' : 'DATABASE()') . " AND table_type = 'BASE TABLE'", $db ? [$db] : []) as $r) $out[] = (string) $r->t;
        sort($out); return $out;
    }

    private static function liveRows(string $t, ?string $db = null): int { return (int) self::conn($db)->table(($db ? "$db." : '') . $t)->count(); }

    /** Compare dump rows with a database: tables missing, tables whose rows differ (changes since the dump are normal on live). */
    private static function compare(array $rows, ?string $db, bool $exact): array
    {
        $live = self::liveTables($db); $missing = array_values(array_diff($live, array_keys($rows))); $diff = [];
        foreach ($rows as $t => $n) { if (! in_array($t, $live, true)) continue; $l = self::liveRows($t, $db);
            if ($exact ? $l !== $n : abs($l - $n) > max(50, (int) ($n * 0.05))) $diff[$t] = [$n, $l]; }
        return ['missing' => $missing, 'differ' => $diff, 'live_tables' => count($live)];
    }

    /** 1. Prove one set; the result is kept for the screen. */
    public static function prove(string $set): array
    {
        $m = BackupSet::manifest($set); $v = BackupSet::verify($set); $dir = BackupSet::dirOf($set);
        $r = ['set' => $set, 'at' => date('Y-m-d H:i'), 'encrypted' => (bool) $m['encrypted'], 'problems' => $v['problems'], 'tables' => null, 'files' => null, 'rows' => null];
        if ($m['encrypted']) { $r['how'] = 'Encrypted – proven by its checksums (it opens only with your backup key file).'; }
        elseif ($v['ok']) {
            $d = self::readDump("$dir/database.sql.gz");
            if (! $d['complete']) $r['problems'][] = 'The database part is cut off.';
            $c = self::compare($d['rows'], null, false);
            if ($c['missing']) $r['problems'][] = count($c['missing']) . ' table(s) of today are not in it: ' . implode(', ', array_slice($c['missing'], 0, 5));
            $r['tables'] = count($d['rows']); $r['rows'] = array_sum($d['rows']); $r['differ'] = count($c['differ']);
            // every file of the list is in the tar with its size and SHA-256
            $list = json_decode((string) file_get_contents("$dir/files-list.json"), true) ?: []; $tmp = self::tmp();
            try {
                $p = new Process(['tar', '-xzf', "$dir/files.tar.gz", '-C', $tmp]); $p->setTimeout(1800); $p->run();
                if (! $p->isSuccessful()) $r['problems'][] = 'The files part cannot be unpacked.';
                $bad = []; foreach ($list as $f) { $x = "$tmp/{$f['path']}"; if (! is_file($x) || filesize($x) !== (int) $f['bytes'] || hash_file('sha256', $x) !== $f['sha256']) $bad[] = $f['path']; }
                if ($bad) $r['problems'][] = count($bad) . ' file(s) do not match the list: ' . implode(', ', array_slice($bad, 0, 3));
                $r['files'] = count($list);
            } finally { self::rm($tmp); }
            $r['how'] = 'Read back fully: the database end to end, every file against its checksum.';
        }
        $r['ok'] = ! $r['problems'];
        BackupSet::note($set, 'proof', $r);
        return $r;
    }

    public static function proof(string $set): ?array { return BackupSet::note($set, 'proof'); }

    /** The separate database a test restore goes into (never live). */
    public static function testDb(): string
    {
        $live = (string) config('database.connections.' . config('database.default') . '.database');
        return (string) (env('DB_RESTORE_TEST_DATABASE') ?: $live . '_restoretest');
    }

    /** One SQL statement through the mysql client (its own connection). */
    private static function sql(string $sql): void
    {
        $c = config('database.connections.' . config('database.default'));
        $p = new Process(['mysql', '-h', $c['host'], '-P', (string) ($c['port'] ?? 3306), '-u', $c['username'], '-e', $sql], null, ['MYSQL_PWD' => (string) $c['password']]);
        $p->setTimeout(600); $p->run();
        if (! $p->isSuccessful()) throw new \RuntimeException(mb_substr(trim($p->getErrorOutput()), 0, 300));
    }

    private static function mysql(string $db, string $gz): void
    {
        $c = config('database.connections.' . config('database.default'));
        $p = new Process(['bash', '-c', 'set -o pipefail; gunzip -c "$IN" | mysql -h "$H" -P "$PORT" -u "$U" "$DB"'], null,
            ['H' => $c['host'], 'PORT' => (string) ($c['port'] ?? 3306), 'U' => $c['username'], 'DB' => $db, 'MYSQL_PWD' => (string) $c['password'], 'IN' => $gz]);
        $p->setTimeout(7200); $p->run();
        if (! $p->isSuccessful()) throw new \RuntimeException('Loading the database failed: ' . mb_substr(trim($p->getErrorOutput()), 0, 300));
    }

    /** The dump of a set as a plain file (opened with the key file when encrypted). Returns [gz path, temp folder]. */
    private static function dumpOf(string $set, ?string $keyFile): array
    {
        $m = BackupSet::manifest($set); $tmp = self::tmp();
        if ($m['encrypted']) { if (! $keyFile) { self::rm($tmp); throw new \InvalidArgumentException('This set is encrypted – give your backup key file (--key=path).'); }
            BackupSet::open($set, $keyFile, "$tmp/open"); return ["$tmp/open/database.sql.gz", $tmp]; }
        return [BackupSet::dirOf($set) . '/database.sql.gz', $tmp];
    }

    /** 2. Load the set into the separate test database and compare (never live). */
    public static function test(string $set, ?string $keyFile = null): array
    {
        $db = self::testDb(); $live = (string) config('database.connections.' . config('database.default') . '.database');
        if ($db === $live) throw new \InvalidArgumentException('The test copy must be another database than live.');
        try { self::sql('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '', $db) . '`'); }      // on a connection of its own – a DDL here would end the caller's transaction
        catch (\Throwable $e) { throw new \RuntimeException("The server does not allow making the test database \"$db\" here (shared hosting usually makes databases only in cPanel). Make it once in cPanel › MySQL Databases, give the tool's user all rights on it, set DB_RESTORE_TEST_DATABASE – then run this again."); }
        [$gz, $tmp] = self::dumpOf($set, $keyFile);
        try {
            if ($old = self::liveTables($db)) self::sql('SET FOREIGN_KEY_CHECKS=0; ' . implode(' ', array_map(fn ($t) => "DROP TABLE IF EXISTS `$db`.`$t`;", $old)));      // the test copy starts empty
            self::mysql($db, $gz);
            $d = self::readDump($gz); $c = self::compare($d['rows'], $db, true);
            $r = ['set' => $set, 'database' => $db, 'tables' => count($d['rows']), 'rows' => array_sum($d['rows']), 'loaded_tables' => $c['live_tables'],
                'missing' => $c['missing'], 'differ' => $c['differ'], 'ok' => $c['live_tables'] === count($d['rows']) && ! $c['differ'], 'at' => date('Y-m-d H:i')];
            BackupSet::note($set, 'test', $r);
            Audit::log('sys_settings', 0, 'RESTORE', ['backup_set' => [null, $set], 'into' => [null, 'test copy ' . $db], 'ok' => [null, $r['ok']]], 'Backup restored into the test copy (live untouched)', 0);
            return $r;
        } finally { self::rm($tmp); }
    }

    /** 3a. The Owner asks for a real restore (the web request only records the ask). */
    public static function ask(string $set, object $by): array
    {
        if (! SecretLock::realOwner($by)) throw new \Illuminate\Auth\Access\AuthorizationException('Only the Owner restores a backup.');
        BackupSet::manifest($set);
        Settings::set(self::ASK, json_encode(['set' => $set, 'by' => (int) $by->id, 'at' => time()]), 0, (int) $by->id);
        Audit::log('sys_settings', 0, 'UPDATE', ['restore_asked' => [null, $set]], 'The Owner asked to restore a backup set', 0);
        return ['message' => "Restore of $set asked. It is done by the command mo:restore $set --real (a fresh safety set is taken first). The ask stands for 24 hours.", 'asked' => true];
    }

    public static function asked(): ?array { $a = json_decode((string) Settings::get(self::ASK, 0, ''), true); return $a && time() - (int) $a['at'] < 86400 ? $a : null; }

    /** 3b. The real restore – only from the command, only while the Owner's ask for this set stands. */
    public static function real(string $set, ?string $keyFile = null): array
    {
        $a = self::asked();
        if (! $a || $a['set'] !== $set) throw new \InvalidArgumentException("No standing ask of the Owner for $set – the Owner asks on the Backups screen first (with his second step).");
        $safety = BackupSet::make(null);      // a fresh set of how things are now – the way back
        BackupSet::note($safety['set'], 'safety', ['before' => $set, 'at' => date('Y-m-d H:i')]);
        $m = BackupSet::manifest($set); $tmp = self::tmp();
        try {
            if ($m['encrypted']) { if (! $keyFile) throw new \InvalidArgumentException('This set is encrypted – give the backup key file (--key=path).'); BackupSet::open($set, $keyFile, "$tmp/open"); $src = "$tmp/open"; }
            else $src = BackupSet::dirOf($set);
            self::mysql((string) config('database.connections.' . config('database.default') . '.database'), "$src/database.sql.gz");
            $p = new Process(['tar', '-xzf', "$src/files.tar.gz", '-C', BackupSet::uploadsDir()]); $p->setTimeout(3600); $p->run();
            if (! $p->isSuccessful()) throw new \RuntimeException('The files could not be put back: ' . mb_substr(trim($p->getErrorOutput()), 0, 200));
        } finally { self::rm($tmp); }
        Settings::set(self::ASK, '', 0);
        Audit::log('sys_settings', 0, 'RESTORE', ['backup_set' => [null, $set], 'safety_set' => [null, $safety['set']]], 'Backup restored for real (the Owner asked); a safety set was taken first', 0);
        return ['set' => $set, 'safety' => $safety['set'], 'files' => $m['files']];
    }
}
