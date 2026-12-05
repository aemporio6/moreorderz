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
 * Each set gets its own random 256-bit key; the parts are encrypted with it (libsodium secretstream, XChaCha20-Poly1305 – 256-bit, authenticated,
 * the same strength class as AES-256-GCM, streamed so a big file never sits in memory) and that set key is sealed with the Owner's public key.
 * Without a backup key the set is still made, unencrypted, and the screens say so plainly.
 */
class BackupSet
{
    public const KEY_SETTING = 'BACKUP_PUBLIC_KEY';
    /** folders of storage/app that are not uploads (the backups themselves, temporary work) */
    public const SKIP = ['backups', 'ds_tmp', 'csv_convert', 'exports', 'import_batches/tmp'];
    private const CHUNK = 1 << 20;      // 1 MB per encrypted piece
    public const KEEP = 14;              // sets kept on the server until 10.2 (folders + retention) takes over

    /** tests point these at a folder of their own */
    public static ?string $setsRoot = null; public static ?string $uploadsBase = null;
    private static function base(): string { return self::$uploadsBase ?? storage_path('app'); }

    public static function root(): string { $d = self::$setsRoot ?? Backups::dir() . '/sets'; if (! is_dir($d)) mkdir($d, 0750, true); return $d; }

    /** The Owner's public key (base64) or null; its short fingerprint for the manifest and screens. */
    public static function publicKey(): ?string { $k = (string) Settings::get(self::KEY_SETTING, 0, ''); return $k !== '' && strlen((string) base64_decode($k, true)) === SODIUM_CRYPTO_BOX_PUBLICKEYBYTES ? $k : null; }
    public static function fingerprint(?string $pub = null): ?string { $pub ??= self::publicKey(); return $pub ? strtoupper(substr(hash('sha256', $pub), 0, 12)) : null; }

    /** A new key pair: the public half is kept, the secret half returned ONCE (the caller hands it to the Owner as a file). */
    public static function newKey(int $by): array
    {
        $pair = sodium_crypto_box_keypair();
        $pub = base64_encode(sodium_crypto_box_publickey($pair)); $sec = base64_encode(sodium_crypto_box_secretkey($pair));
        sodium_memzero($pair);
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
        $stamp ??= date('Y-m-d_His'); $dir = self::root() . '/' . $stamp;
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
            $parts = []; $setKey = $pub ? sodium_crypto_secretstream_xchacha20poly1305_keygen() : null;
            foreach (['database.sql.gz', 'files.tar.gz', 'files-list.json'] as $p) {
                $row = ['name' => $p, 'bytes' => filesize("$dir/$p"), 'sha256' => hash_file('sha256', "$dir/$p")];
                if ($setKey) { self::encryptFile("$dir/$p", "$dir/$p.enc", $setKey); unlink("$dir/$p"); $row += ['stored_as' => "$p.enc", 'stored_bytes' => filesize("$dir/$p.enc"), 'stored_sha256' => hash_file('sha256', "$dir/$p.enc")]; }
                else $row += ['stored_as' => $p, 'stored_bytes' => $row['bytes'], 'stored_sha256' => $row['sha256']];
                $parts[] = $row;
            }
            $m = ['set' => $stamp, 'made_at' => date('c'), 'app' => 'MoreOrderz', 'commit' => self::commit(), 'php' => PHP_VERSION,
                'tables' => count(DB::select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")), 'files' => count($list), 'files_bytes' => array_sum(array_column($list, 'bytes')),
                'encrypted' => (bool) $setKey, 'cipher' => $setKey ? 'libsodium secretstream XChaCha20-Poly1305 (256-bit); set key sealed with the Owner\'s backup key (crypto_box_seal)' : null,
                'key_fingerprint' => $setKey ? self::fingerprint($pub) : null, 'sealed_key' => $setKey ? base64_encode(sodium_crypto_box_seal($setKey, base64_decode($pub))) : null, 'parts' => $parts];
            if ($setKey) sodium_memzero($setKey);
            file_put_contents("$dir/manifest.json", json_encode($m, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            foreach (glob("$dir/*") ?: [] as $f) @chmod($f, 0640);      // the server's own user only
            self::prune();
            return $m;
        } catch (\Throwable $e) { self::remove($dir); throw $e; }
    }

    private static function encryptFile(string $in, string $out, string $key): void
    {
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        $r = fopen($in, 'rb'); $w = fopen($out, 'wb'); fwrite($w, "MOBK1" . $header);
        $size = filesize($in); $done = 0;
        do { $chunk = (string) fread($r, self::CHUNK); $done += strlen($chunk); $last = $done >= $size;
            fwrite($w, sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, '', $last ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE));
        } while (! $last);
        fclose($r); fclose($w);
    }

    private static function decryptFile(string $in, string $out, string $key): void
    {
        $r = fopen($in, 'rb'); if (fread($r, 5) !== 'MOBK1') throw new \RuntimeException(basename($in) . ' is not a MoreOrderz backup part.');
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(fread($r, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), $key);
        $w = fopen($out, 'wb'); $tag = null;
        while (! feof($r)) { $c = fread($r, self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES); if ($c === '' || $c === false) break;
            $res = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $c);
            if ($res === false) { fclose($w); @unlink($out); throw new \RuntimeException(basename($in) . ' was changed or is damaged – it does not open.'); }
            [$plain, $tag] = $res; fwrite($w, $plain); if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) break; }
        fclose($r); fclose($w);
        if ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) { @unlink($out); throw new \RuntimeException(basename($in) . ' is cut off.'); }
    }

    public static function manifest(string $set): array
    {
        if (! preg_match('/^[0-9_\-]+$/', $set)) throw new \InvalidArgumentException('No such backup set.');
        $f = self::root() . "/$set/manifest.json"; if (! is_file($f)) throw new \InvalidArgumentException('No such backup set.');
        return json_decode((string) file_get_contents($f), true) ?: throw new \RuntimeException('The manifest of this set cannot be read.');
    }

    /** Check a set without its key: every stored part is there with the size and checksum the manifest wrote. */
    public static function verify(string $set): array
    {
        $m = self::manifest($set); $dir = self::root() . "/$set"; $bad = [];
        foreach ($m['parts'] as $p) { $f = "$dir/{$p['stored_as']}";
            if (! is_file($f)) $bad[] = "{$p['stored_as']} is missing";
            elseif (filesize($f) !== (int) $p['stored_bytes'] || hash_file('sha256', $f) !== $p['stored_sha256']) $bad[] = "{$p['stored_as']} was changed or is damaged"; }
        return ['set' => $set, 'ok' => ! $bad, 'problems' => $bad, 'encrypted' => (bool) $m['encrypted'], 'parts' => count($m['parts'])];
    }

    /** Open a set with the Owner's key file text into $to (a new folder): every part decrypted and checked against its checksum, the files' list checked too. */
    public static function open(string $set, string $keyFile, string $to): array
    {
        $m = self::manifest($set); $dir = self::root() . "/$set";
        $v = self::verify($set); if (! $v['ok']) throw new \RuntimeException('The set is damaged: ' . implode('; ', $v['problems']));
        if (is_dir($to) && (glob("$to/*") ?: [])) throw new \InvalidArgumentException('Open it into a new, empty folder.');
        if (! is_dir($to)) mkdir($to, 0750, true);
        $setKey = null;
        if ($m['encrypted']) {
            if (! preg_match('/^SECRET:([A-Za-z0-9+\/=]+)$/m', $keyFile, $s) || ! preg_match('/^PUBLIC:([A-Za-z0-9+\/=]+)$/m', $keyFile, $pk)) throw new \InvalidArgumentException('This is not a MoreOrderz backup key file.');
            if (self::fingerprint($pk[1]) !== $m['key_fingerprint']) throw new \InvalidArgumentException('This set was made with another backup key (fingerprint ' . $m['key_fingerprint'] . ').');
            $pair = sodium_crypto_box_keypair_from_secretkey_and_publickey(base64_decode($s[1]), base64_decode($pk[1]));
            $setKey = sodium_crypto_box_seal_open(base64_decode($m['sealed_key']), $pair); sodium_memzero($pair);
            if ($setKey === false) throw new \InvalidArgumentException('The key file does not open this set.');
        }
        foreach ($m['parts'] as $p) {
            if ($setKey) self::decryptFile("$dir/{$p['stored_as']}", "$to/{$p['name']}", $setKey); else copy("$dir/{$p['stored_as']}", "$to/{$p['name']}");
            if (hash_file('sha256', "$to/{$p['name']}") !== $p['sha256']) throw new \RuntimeException("{$p['name']} does not match its checksum.");
        }
        if ($setKey) sodium_memzero($setKey);
        return ['set' => $set, 'folder' => $to, 'parts' => array_column($m['parts'], 'name'), 'files' => $m['files']];
    }

    /** Sets newest first, each with its manifest summary. */
    public static function all(): array
    {
        $out = [];
        foreach (glob(self::root() . '/*/manifest.json') ?: [] as $f) { $m = json_decode((string) file_get_contents($f), true); if (! $m) continue;
            $out[] = ['set' => $m['set'], 'made_at' => $m['made_at'], 'commit' => substr((string) $m['commit'], 0, 7), 'encrypted' => $m['encrypted'], 'key' => $m['key_fingerprint'],
                'files' => $m['files'], 'tables' => $m['tables'], 'bytes' => array_sum(array_column($m['parts'], 'stored_bytes'))]; }
        usort($out, fn ($a, $b) => strcmp($b['set'], $a['set']));
        return $out;
    }

    public static function prune(): int
    {
        $n = 0; foreach (array_slice(self::all(), self::KEEP) as $s) { self::remove(self::root() . '/' . $s['set']); $n++; }
        return $n;
    }

    private static function remove(string $dir): void
    {
        if (! is_dir($dir) || ! str_starts_with(realpath($dir), realpath(self::root()))) return;
        foreach (glob("$dir/*") ?: [] as $f) @unlink($f); @rmdir($dir);
    }

    /** For the Health screen: key state + the sets. */
    public static function status(): array
    {
        $j = DB::table('sys_job_runs')->where('job_code', 'BACKUP_SET')->orderByDesc('id')->first(['started_at', 'run_status', 'error_text']);
        return ['key' => self::fingerprint(), 'encrypted' => (bool) self::publicKey(), 'sodium' => function_exists('sodium_crypto_box_seal'), 'last' => $j, 'sets' => array_slice(self::all(), 0, 30),
            'note' => self::publicKey() ? null : 'Backup sets are NOT encrypted yet – set up the backup key (Owner, once).'];
    }
}
