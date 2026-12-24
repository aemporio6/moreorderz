<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * Phase 10.1 (owner 05-12 04:08): one complete, dated backup set each night – nothing can be lost.
 *   database.sql.gz  the whole database (the daily dump of Backups::make – that one stays on the server as before, 14 daily + 12 monthly)
 *   files.tar.gz     every uploaded file: documents, vault pictures, labels, statements, brand logos (storage/app, without the backups and temp folders)
 *   files-list.json  every uploaded file with its size and SHA-256
 *   manifest.json    the set: when, the code version (git commit), each part's size and SHA-256 (before and after encryption), counts
 *
 * Encryption: the Owner makes the backup key once (Health › Backups › Set up the backup key). The server keeps only its PUBLIC half;
 * the secret half is handed to the Owner once as a file and never stored, logged or shown again – so a set can be opened only with his file.
 * Each set gets its own random 256-bit key; the parts are encrypted with it in AES-256-GCM, 1 MB pieces (each piece authenticated, numbered and the last
 * one marked, so a changed, swapped or cut-off piece never opens; a big file never sits in memory) and that set key is sealed with the Owner's
 * RSA-4096 public key (OAEP). OpenSSL only – the live server's PHP has no sodium (checked 05-12), and nothing on the hosting is changed for this.
 * Without a backup key the set is still made, unencrypted, and the screens say so plainly.
 *
 * Phase 10.2 folders: MoreOrderz Backups / 2026 / 12-December / 2026-12-05 Sat / 03-15-00 / {parts + manifest} (a day can hold more than one set, each by its time).
 * Kept: every day's last set for BACKUP_KEEP_DAYS days, the week's (Sunday's, else its last) for BACKUP_KEEP_WEEKS weeks, the month's first for
 * BACKUP_KEEP_MONTHS months, the year's first for good, and always the newest (Settings › Choices). Each set says why it is kept.
 */
class BackupSet
{
    public const KEY_SETTING = 'BACKUP_PUBLIC_KEY';
    /** folders of storage/app that are not uploads (the backups themselves, temporary work) */
    public const SKIP = ['backups', 'ds_tmp', 'csv_convert', 'exports', 'import_batches/tmp'];
    private const CHUNK = 1 << 20;      // 1 MB per encrypted piece

    /** tests point these at a folder of their own */
    public static ?string $setsRoot = null; public static ?string $uploadsBase = null;
    private static function base(): string { return self::$uploadsBase ?? storage_path('app'); }
    public static function uploadsDir(): string { return self::base(); }

    /** The folder of a set: <root>/2026/12-December/2026-12-05 Sat/03-15-00 */
    public static function dirOf(string $set): string
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})_(\d{2})(\d{2})(\d{2})$/', $set, $m)) throw new \InvalidArgumentException('No such backup set.');
        $t = mktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]);
        return self::root() . "/{$m[1]}/{$m[2]}-" . date('F', $t) . "/{$m[1]}-{$m[2]}-{$m[3]} " . date('D', $t) . "/{$m[4]}-{$m[5]}-{$m[6]}";
    }

    /** Once: sets of the first (flat) layout move into the year / month / day folders. */
    public static function moveFlat(): int
    {
        $n = 0;
        foreach (glob(self::root() . '/*/manifest.json') ?: [] as $f) { $old = dirname($f); $set = basename($old);
            if (! preg_match('/^\d{4}-\d{2}-\d{2}_\d{6}$/', $set)) continue; $new = self::dirOf($set);
            if (is_dir($new)) continue; @mkdir(dirname($new), 0750, true); if (@rename($old, $new)) $n++; }
        return $n;
    }

    public static function root(): string { $d = self::$setsRoot ?? Backups::dir() . '/sets'; if (! is_dir($d)) mkdir($d, 0750, true); return $d; }

    /** The Owner's public key (base64) or null; its short fingerprint for the manifest and screens. */
    public static function publicKey(): ?string { $k = (string) Settings::get(self::KEY_SETTING, 0, ''); if ($k === '') return null; $pem = (string) base64_decode($k, true); return $pem !== '' && @openssl_pkey_get_public($pem) ? $k : null; }
    public static function fingerprint(?string $pub = null): ?string { $pub ??= self::publicKey(); return $pub ? strtoupper(substr(hash('sha256', $pub), 0, 12)) : null; }

    /** A new key pair: the public half is kept, the secret half returned ONCE (the caller hands it to the Owner as a file). */
    public static function newKey(int $by): array
    {
        $res = openssl_pkey_new(['private_key_bits' => 4096, 'private_key_type' => OPENSSL_KEYTYPE_RSA]) ?: throw new \RuntimeException('The server could not make a key (OpenSSL).');
        openssl_pkey_export($res, $secPem); $pub = base64_encode((string) openssl_pkey_get_details($res)['key']); $sec = base64_encode($secPem); unset($secPem, $res);
        $old = self::fingerprint();
        Settings::set(self::KEY_SETTING, $pub, 0, $by);
        Audit::log('sys_settings', 0, 'UPDATE', ['backup_key' => [$old, self::fingerprint($pub)]], 'Backup key set up by the Owner (only its public half is kept)', 0);
        $file = "MoreOrderz backup key\nKeep this file safe and private. Every backup set made from now on can be opened only with it.\nFingerprint: " . self::fingerprint($pub) . "\nMade: " . date('Y-m-d H:i') . "\n\nSECRET:" . $sec . "\nPUBLIC:" . $pub . "\n";
        return ['fingerprint' => self::fingerprint($pub), 'file' => $file, 'replaced' => $old];
    }

    /** The code version the server runs (read from .git, no command needed). */
    public static function commit(): ?string
    {
        $g = base_path('.git'); $head = @trim((string) @file_get_contents("$g/HEAD"));
        if (preg_match('/^[0-9a-f]{40}$/', $head)) return $head;
        if (! preg_match('#^ref: (.+)$#', $head, $m)) return null;
        $ref = @trim((string) @file_get_contents("$g/{$m[1]}"));
        if (preg_match('/^[0-9a-f]{40}$/', $ref)) return $ref;
        foreach (@file("$g/packed-refs") ?: [] as $l) if (str_ends_with(trim($l), ' ' . $m[1])) return substr(trim($l), 0, 40);
        return null;
    }

    /** Every uploaded file (relative path => bytes) – what files.tar.gz holds. */
    public static function uploads(): array
    {
        $base = self::base(); $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) { if (! $f->isFile()) continue; $rel = ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($base))), '/');
            foreach (self::SKIP as $s) if ($rel === $s || str_starts_with($rel, $s . '/')) continue 2;
            if (str_starts_with(basename($rel), '.')) continue;
            $out[$rel] = $f->getSize(); }
        ksort($out); return $out;
    }

    /** What a set would hold now – sizes only, nothing written (the dry run used on live before the first real set). */
    public static function dry(): array
    {
        $u = self::uploads(); $db = (float) (DB::selectOne('SELECT SUM(data_length + index_length) b FROM information_schema.tables WHERE table_schema = DATABASE()')->b ?? 0);
        $free = @disk_free_space(self::base());
        return ['files' => count($u), 'files_bytes' => array_sum($u), 'database_bytes' => (int) $db, 'commit' => self::commit(), 'encrypted' => (bool) self::publicKey(),
            'key' => self::fingerprint(), 'free_bytes' => $free === false ? null : (int) $free];
    }

    /** Make one set: returns its manifest. */
    public static function make(?string $stamp = null, ?string $dump = null): array
    {
        $stamp ??= date('Y-m-d_His'); self::moveFlat(); $dir = self::dirOf($stamp);
        if (is_dir($dir)) throw new \RuntimeException("A backup set $stamp already exists.");
        mkdir($dir, 0750, true);
        try {
            $pub = self::publicKey();
            // 1 the database (the daily dump, kept on the server as before) – copied into the set
            $dump ??= Backups::make(str_replace('_', '-', $stamp));      // the night's own dump when it was just made (mo:backup), else a new one
            copy(str_starts_with($dump, '/') ? $dump : Backups::dir() . '/' . $dump, "$dir/database.sql.gz");
            // 2 the uploaded files + their list with checksums
            $up = self::uploads(); $list = [];
            foreach ($up as $rel => $bytes) $list[] = ['path' => $rel, 'bytes' => $bytes, 'sha256' => hash_file('sha256', self::base() . '/' . $rel)];
            file_put_contents("$dir/files-list.txt", implode("\n", array_keys($up)) . "\n");
            $tar = new Process(['tar', '-czf', "$dir/files.tar.gz", '-C', self::base(), '-T', "$dir/files-list.txt"]);
            $tar->setTimeout(3600); $tar->run(); @unlink("$dir/files-list.txt");
            if (! $tar->isSuccessful() || ! is_file("$dir/files.tar.gz")) throw new \RuntimeException('The files could not be packed: ' . mb_substr(trim($tar->getErrorOutput()), 0, 200));
            file_put_contents("$dir/files-list.json", json_encode($list, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            // 3 each part: checksum, then sealed with the set key
            $parts = []; $setKey = $pub ? random_bytes(32) : null;
            foreach (['database.sql.gz', 'files.tar.gz', 'files-list.json'] as $p) {
                $row = ['name' => $p, 'bytes' => filesize("$dir/$p"), 'sha256' => hash_file('sha256', "$dir/$p")];
                if ($setKey) { self::encryptFile("$dir/$p", "$dir/$p.enc", $setKey); unlink("$dir/$p"); $row += ['stored_as' => "$p.enc", 'stored_bytes' => filesize("$dir/$p.enc"), 'stored_sha256' => hash_file('sha256', "$dir/$p.enc")]; }
                else $row += ['stored_as' => $p, 'stored_bytes' => $row['bytes'], 'stored_sha256' => $row['sha256']];
                $parts[] = $row;
            }
            $m = ['set' => $stamp, 'made_at' => date('c'), 'app' => 'MoreOrderz', 'commit' => self::commit(), 'php' => PHP_VERSION,
                'tables' => count(DB::select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")), 'files' => count($list), 'files_bytes' => array_sum(array_column($list, 'bytes')),
                'encrypted' => (bool) $setKey, 'cipher' => $setKey ? 'AES-256-GCM in 1 MB authenticated pieces; the set key sealed with the Owner\'s RSA-4096 backup key (OAEP)' : null,
                'key_fingerprint' => $setKey ? self::fingerprint($pub) : null, 'sealed_key' => $setKey ? self::seal($setKey, $pub) : null, 'parts' => $parts];
            $setKey = null;
            file_put_contents("$dir/manifest.json", json_encode($m, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            foreach (glob("$dir/*") ?: [] as $f) @chmod($f, 0640);      // the server's own user only
            self::prune();
            return $m;
        } catch (\Throwable $e) { self::remove($dir); throw $e; }
    }

    private static function seal(string $key, string $pub): string
    {
        if (! openssl_public_encrypt($key, $out, (string) base64_decode($pub), OPENSSL_PKCS1_OAEP_PADDING)) throw new \RuntimeException('The set key could not be sealed.');
        return base64_encode($out);
    }

    /** MOBK2 | per piece: kind (M / F = last) · length (4 bytes) · nonce (12) · tag (16) · AES-256-GCM text; the piece number and kind are part of what is authenticated. */
    private static function encryptFile(string $in, string $out, string $key): void
    {
        $r = fopen($in, 'rb'); $w = fopen($out, 'wb'); fwrite($w, 'MOBK2');
        $size = filesize($in); $done = 0; $i = 0;
        do { $chunk = (string) fread($r, self::CHUNK); $done += strlen($chunk); $kind = $done >= $size ? 'F' : 'M'; $nonce = random_bytes(12); $tag = '';
            $ct = openssl_encrypt($chunk, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, pack('J', $i++) . $kind, 16);
            if ($ct === false) throw new \RuntimeException('Encryption failed.');
            fwrite($w, $kind . pack('N', strlen($ct)) . $nonce . $tag . $ct);
        } while ($kind !== 'F');
        fclose($r); fclose($w);
    }

    private static function decryptFile(string $in, string $out, string $key): void
    {
        $r = fopen($in, 'rb'); if (fread($r, 5) !== 'MOBK2') throw new \RuntimeException(basename($in) . ' is not a MoreOrderz backup part.');
        $w = fopen($out, 'wb'); $i = 0; $final = false;
        $bad = function (string $why) use ($w, $out, $in) { fclose($w); @unlink($out); throw new \RuntimeException(basename($in) . " $why"); };
        while (! $final) { $head = fread($r, 33); if ($head === '' || $head === false) break;
            if (strlen($head) < 33 || ! in_array($head[0], ['M', 'F'], true)) $bad('was changed or is damaged – it does not open.');
            $kind = $head[0]; $len = unpack('N', substr($head, 1, 4))[1]; $ct = $len > 0 ? (string) fread($r, $len) : '';
            if (strlen($ct) !== $len) $bad('is cut off.');
            $plain = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($head, 5, 12), substr($head, 17, 16), pack('J', $i++) . $kind);
            if ($plain === false) $bad('was changed or is damaged – it does not open.');
            fwrite($w, $plain); $final = $kind === 'F'; }
        fclose($r); fclose($w);
        if (! $final) { @unlink($out); throw new \RuntimeException(basename($in) . ' is cut off.'); }
    }

    public static function manifest(string $set): array
    {
        $f = self::dirOf($set) . '/manifest.json'; if (! is_file($f)) throw new \InvalidArgumentException('No such backup set.');
        return json_decode((string) file_get_contents($f), true) ?: throw new \RuntimeException('The manifest of this set cannot be read.');
    }

    /** Check a set without its key: every stored part is there with the size and checksum the manifest wrote. */
    public static function verify(string $set): array
    {
        $m = self::manifest($set); $dir = self::dirOf($set); $bad = [];
        foreach ($m['parts'] as $p) { $f = "$dir/{$p['stored_as']}";
            if (! is_file($f)) $bad[] = "{$p['stored_as']} is missing";
            elseif (filesize($f) !== (int) $p['stored_bytes'] || hash_file('sha256', $f) !== $p['stored_sha256']) $bad[] = "{$p['stored_as']} was changed or is damaged"; }
        return ['set' => $set, 'ok' => ! $bad, 'problems' => $bad, 'encrypted' => (bool) $m['encrypted'], 'parts' => count($m['parts'])];
    }

    /** Open a set with the Owner's key file text into $to (a new folder): every part decrypted and checked against its checksum, the files' list checked too. */
    public static function open(string $set, string $keyFile, string $to): array
    {
        $m = self::manifest($set); $dir = self::dirOf($set);
        $v = self::verify($set); if (! $v['ok']) throw new \RuntimeException('The set is damaged: ' . implode('; ', $v['problems']));
        if (is_dir($to) && (glob("$to/*") ?: [])) throw new \InvalidArgumentException('Open it into a new, empty folder.');
        if (! is_dir($to)) mkdir($to, 0750, true);
        $setKey = null;
        if ($m['encrypted']) {
            if (! preg_match('/^SECRET:([A-Za-z0-9+\/=]+)$/m', $keyFile, $s) || ! preg_match('/^PUBLIC:([A-Za-z0-9+\/=]+)$/m', $keyFile, $pk)) throw new \InvalidArgumentException('This is not a MoreOrderz backup key file.');
            if (self::fingerprint($pk[1]) !== $m['key_fingerprint']) throw new \InvalidArgumentException('This set was made with another backup key (fingerprint ' . $m['key_fingerprint'] . ').');
            $priv = @openssl_pkey_get_private((string) base64_decode($s[1]));
            if (! $priv || ! openssl_private_decrypt((string) base64_decode($m['sealed_key']), $setKey, $priv, OPENSSL_PKCS1_OAEP_PADDING)) throw new \InvalidArgumentException('The key file does not open this set.');
            unset($priv);
        }
        foreach ($m['parts'] as $p) {
            if ($setKey) self::decryptFile("$dir/{$p['stored_as']}", "$to/{$p['name']}", $setKey); else copy("$dir/{$p['stored_as']}", "$to/{$p['name']}");
            if (hash_file('sha256', "$to/{$p['name']}") !== $p['sha256']) throw new \RuntimeException("{$p['name']} does not match its checksum.");
        }
        $setKey = null;
        return ['set' => $set, 'folder' => $to, 'parts' => array_column($m['parts'], 'name'), 'files' => $m['files']];
    }

    /** Sets newest first, each with its manifest summary. */
    public static function all(): array
    {
        $out = [];
        self::moveFlat();
        foreach (glob(self::root() . '/*/*/*/*/manifest.json') ?: [] as $f) { $m = json_decode((string) file_get_contents($f), true); if (! $m) continue;
            $out[] = ['set' => $m['set'], 'made_at' => $m['made_at'], 'commit' => substr((string) $m['commit'], 0, 7), 'encrypted' => $m['encrypted'], 'key' => $m['key_fingerprint'],
                'files' => $m['files'], 'tables' => $m['tables'], 'bytes' => array_sum(array_column($m['parts'], 'stored_bytes')),
                'folder' => substr(dirname($f), strlen(self::root()) + 1)]; }
        usort($out, fn ($a, $b) => strcmp($b['set'], $a['set']));
        return $out;
    }

    /** Why each set is kept (set => reasons); a set without a reason goes. Days counted from $today (tests give their own). */
    public static function keep(array $sets, ?int $ent = null, ?string $today = null): array
    {
        $ent ??= self::ownerEnt();      // the nightly job has no company of its own: the Owner's choices count
        $days = max(1, (int) Choices::get('BACKUP_KEEP_DAYS', $ent)); $weeks = max(0, (int) Choices::get('BACKUP_KEEP_WEEKS', $ent)); $months = max(0, (int) Choices::get('BACKUP_KEEP_MONTHS', $ent));
        $now = strtotime(($today ?? date('Y-m-d')) . ' 00:00:00');
        $names = array_values(array_unique($sets)); sort($names);      // oldest first
        $why = []; $day = $week = $month = $year = [];
        foreach ($names as $s) { $d = substr($s, 0, 10); $t = strtotime($d);
            $day[$d] = $s;                                         // the day's LAST set
            $wk = date('o-W', $t); if (! isset($week[$wk]) || date('N', $t) === '7' || date('N', strtotime(substr($week[$wk], 0, 10))) !== '7') $week[$wk] = $s;      // Sunday's, else the week's last
            $month[substr($d, 0, 7)] ??= $s;                       // the month's FIRST set
            $year[substr($d, 0, 4)] ??= $s; }                      // the year's FIRST set
        $age = fn (string $s) => (int) floor(($now - strtotime(substr($s, 0, 10))) / 86400);
        foreach ($day as $s) if ($age($s) < $days) $why[$s][] = "a day of the last $days days";
        foreach ($week as $s) if ($age($s) < $weeks * 7) $why[$s][] = "a week of the last $weeks weeks";
        foreach ($month as $m => $s) if ((int) date('Y', $now) * 12 + (int) date('n', $now) - ((int) substr($m, 0, 4) * 12 + (int) substr($m, 5, 2)) < $months) $why[$s][] = "a month of the last $months months";
        foreach ($year as $s) $why[$s][] = 'the year\'s set – kept for good';
        if ($names) $why[end($names)][] = 'the newest set';
        // the set the Owner asked to restore must never go while the ask stands (the safety set of the restore itself used to push it out), and the safety set is the way back
        $ask = BackupRestore::asked()['set'] ?? null;
        foreach ($names as $s) { if ($s === $ask) $why[$s][] = 'asked to be restored'; if ($age($s) < $days && self::note($s, 'safety')) $why[$s][] = 'taken before a restore – the way back'; }
        return $why;
    }

    /** The Owner's own company – where his Settings › Choices for the backups are kept (the nightly job runs without a company). */
    public static function ownerEnt(): ?int
    {
        return (int) (Context::ent() ?: DB::table('t_users')->where('role_code', 'OWNER')->whereNull('custom_role')->where('f_active', 1)->orderBy('id')->value('fk_id_ent')) ?: null;
    }

    public static function prune(): int
    {
        $keep = self::keep(array_column(self::all(), 'set')); $n = 0;
        foreach (self::all() as $s) if (empty($keep[$s['set']])) { self::remove(self::dirOf($s['set'])); $n++; }
        return $n;
    }

    /** Health: year › month › day › sets, each with why it is kept. */
    public static function tree(): array
    {
        $all = self::all(); $keep = self::keep(array_column($all, 'set')); $out = [];
        foreach ($all as $s) { [$y, $mo, $d] = array_slice(explode('/', $s['folder']), 0, 3); $out[$y][$mo][$d][] = $s + ['why' => $keep[$s['set']] ?? [], 'checked' => self::checked($s['set']), 'proof' => BackupRestore::proof($s['set']), 'test' => self::note($s['set'], 'test')]; }
        return $out;
    }

    private static function remove(string $dir): void
    {
        if (! is_dir($dir) || ! str_starts_with(realpath($dir), realpath(self::root()) . '/')) return;
        foreach (glob("$dir/*") ?: [] as $f) @unlink($f); @rmdir($dir);
        for ($p = dirname($dir), $i = 0; $i < 3 && $p !== self::root() && is_dir($p) && ! (glob("$p/*") ?: []); $i++, $p = dirname($p)) @rmdir($p);      // an empty day / month / year folder goes too
    }

    /** Sets made on the days from – to (Y-m-d, both included), newest first. */
    public static function range(string $from, string $to): array
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) throw new \InvalidArgumentException('Choose the days as YYYY-MM-DD.');
        if ($from > $to) [$from, $to] = [$to, $from];
        return array_values(array_filter(self::all(), fn ($s) => substr($s['set'], 0, 10) >= $from && substr($s['set'], 0, 10) <= $to));
    }

    /** The files of the chosen sets as they lie (still encrypted): [path in the download => full path]. */
    public static function filesOf(array $sets): array
    {
        $out = [];
        foreach ($sets as $set) { $dir = self::dirOf($set); if (! is_file("$dir/manifest.json")) continue;
            foreach (glob("$dir/*") ?: [] as $f) if (is_file($f)) $out['MoreOrderz Backups/' . substr($f, strlen(self::root()) + 1)] = $f; }
        return $out;
    }

    /** The exact size of the .tar of these files (headers + data rounded to 512 + the end). */
    public static function tarSize(array $files): int
    {
        $n = 1024; foreach ($files as $f) $n += 512 + (int) (ceil(filesize($f) / 512) * 512);
        return $n;
    }

    /** Write one .tar (ustar) of the files to $out (a stream) – piece by piece, never the whole in memory. */
    public static function tarStream(array $files, $out): void
    {
        foreach ($files as $name => $f) {
            $size = filesize($f); [$prefix, $base] = strlen($name) > 100 ? [dirname($name), basename($name)] : ['', $name];
            if (strlen($base) > 100 || strlen($prefix) > 155) throw new \RuntimeException("Name too long for the archive: $name");
            $h = str_pad($base, 100, "\0") . str_pad('0000640', 7, '0', STR_PAD_LEFT) . "\0" . str_pad(decoct(0), 7, '0', STR_PAD_LEFT) . "\0" . str_pad(decoct(0), 7, '0', STR_PAD_LEFT) . "\0"
                . str_pad(decoct($size), 11, '0', STR_PAD_LEFT) . "\0" . str_pad(decoct((int) filemtime($f)), 11, '0', STR_PAD_LEFT) . "\0" . '        ' . '0' . str_repeat("\0", 100)
                . "ustar\0" . '00' . str_pad('', 32, "\0") . str_pad('', 32, "\0") . str_repeat("\0", 8) . str_repeat("\0", 8) . str_pad($prefix, 155, "\0") . str_repeat("\0", 12);
            $sum = 0; for ($i = 0; $i < 512; $i++) $sum += ord($h[$i]);
            $h = substr_replace($h, str_pad(decoct($sum), 6, '0', STR_PAD_LEFT) . "\0 ", 148, 8);
            fwrite($out, $h);
            $r = fopen($f, 'rb'); while (! feof($r)) { $c = fread($r, self::CHUNK); if ($c === '' || $c === false) break; fwrite($out, $c); } fclose($r);
            if ($size % 512) fwrite($out, str_repeat("\0", 512 - $size % 512));
        }
        fwrite($out, str_repeat("\0", 1024));
    }

    /** Check result kept per set (Check it / the nightly check) – the screen shows it without reading the files again. */
    /** A result kept beside the set (check.json, proof.json, test.json) – a cache would be wiped by every deploy (found on live 05-12). */
    public static function note(string $set, string $kind, ?array $v = null): ?array
    {
        try { $f = self::dirOf($set) . "/$kind.json"; } catch (\InvalidArgumentException) { return null; }
        if ($v !== null) { if (is_dir(dirname($f))) { file_put_contents($f, json_encode($v)); @chmod($f, 0640); } return $v; }
        return is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: null) : null;
    }
    public static function checked(string $set): ?array { return self::note($set, 'check'); }
    public static function check(string $set): array
    {
        $v = self::verify($set) + ['at' => date('Y-m-d H:i')]; return self::note($set, 'check', $v);
    }

    /** Delete one set (never the newest); logged. */
    public static function delete(string $set, int $by): void
    {
        $all = array_column(self::all(), 'set'); if (! in_array($set, $all, true)) throw new \InvalidArgumentException('No such backup set.');
        if ($set === $all[0]) throw new \InvalidArgumentException('The newest set is never deleted.');
        $m = self::manifest($set); self::remove(self::dirOf($set));
        Audit::log('sys_settings', 0, 'DELETE', ['backup_set' => [$set, null], 'files' => [$m['files'], null]], 'Backup set deleted by the Owner', 0);
    }

    /** "Back up now": asked here, made by the scheduler within a minute (mo:backup --if-asked) – never inside the web request. */
    public const ASK = 'BACKUP_NOW_ASKED';
    public static function ask(int $by): array
    {
        if (Settings::get(self::ASK, 0, '')) return ['message' => 'Already asked – the set is being made.', 'asked' => true];
        Settings::set(self::ASK, date('Y-m-d H:i:s'), 0, $by);
        return ['message' => 'Asked – the set is made in the background within a minute or two; this page shows it when it is ready.', 'asked' => true];
    }
    public static function asked(): ?string { $v = (string) Settings::get(self::ASK, 0, ''); return $v !== '' ? $v : null; }
    public static function answered(): void { Settings::set(self::ASK, '', 0); }

    /** For the Health screen: key state + the sets. */
    public static function status(): array
    {
        $j = DB::table('sys_job_runs')->where('job_code', 'BACKUP_SET')->orderByDesc('id')->first(['started_at', 'run_status', 'error_text']);
        return ['asked' => self::asked(), 'key' => self::fingerprint(), 'encrypted' => (bool) self::publicKey(), 'crypto' => function_exists('openssl_encrypt'), 'last' => $j, 'sets' => array_slice(self::all(), 0, 30), 'tree' => self::tree(), 'keep' => ['days' => (int) Choices::get('BACKUP_KEEP_DAYS', self::ownerEnt()), 'weeks' => (int) Choices::get('BACKUP_KEEP_WEEKS', self::ownerEnt()), 'months' => (int) Choices::get('BACKUP_KEEP_MONTHS', self::ownerEnt())],
            'note' => self::publicKey() ? null : 'Backup sets are NOT encrypted yet – set up the backup key (Owner, once).'];
    }
}
