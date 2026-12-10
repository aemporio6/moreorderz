<?php

namespace App\Services;

use App\Services\Connect\Connections;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * Owner 10-12 22:53: ONE Drive folder of his own holds EVERYTHING of the tool, folder inside folder, besides the server's own copy:
 *   <his folder>/1 Backups/2026/12-December/2026-12-10 Thu/03-15-56/{database, files, list, manifest}   (DriveBackup, every set)
 *   <his folder>/2 Code/2026/12-December/MoreOrderz code 2026-12-10 <commit>.zip                         (the whole program, each new version once)
 *   <his folder>/3 Documents/<kind>/<its own sub-folders>/<file>                                          (every uploaded file: invoices, statements, labels, pictures …)
 * The folder is a link the Owner pastes once (Setup › Backups, setting DRIVE_ARCHIVE_FOLDER); nothing is ever deleted there.
 * Each file goes up once (remembered in sys_drive_mirror by its path + size + checksum); a changed file goes up again as a new version.
 */
class DriveArchive
{
    public const KEY = 'DRIVE_ARCHIVE_FOLDER';
    /* owner 10-12 23:04: a name says what is inside without opening it; numbered so the order never changes */
    public const BACKUPS = '1 · Backups – the whole tool every night (data + every file)', CODE = '2 · Program code – every version (to build the tool again)', DOCS = '3 · Documents – every uploaded file, by kind';
    public const README = '0 · READ ME FIRST – what is in this folder.txt';
    /** storage folder → the name people know */
    public const KINDS = [
        'private/invoices' => 'Invoices', 'private/statements' => 'Bank and marketplace statements', 'private/uploads' => 'Uploaded documents', 'private/intake' => 'Captured (phone, Chrome, Import anything)',
        'private/weekly_reports' => 'Weekly reports', 'private/exports' => 'Exports', 'src_docs' => 'Buying papers (PO, invoices, packing lists)', 'va_statements' => 'VA statements',
        'print' => 'Labels and print', 'owner-brand-logos' => 'Brand logos', 'import' => 'Imported files', 'risk-evidence' => 'Risk evidence (screen pictures)',
    ];
    /** tests hand in a fake Drive and their own git zip */
    public static ?string $codeZip = null;

    /** The folder id from a pasted link or id; null = not set. */
    public static function root(): ?string
    {
        $v = trim((string) Settings::get(self::KEY, 0, ''));
        return $v !== '' ? $v : null;
    }

    public static function idOf(string $linkOrId): ?string
    {
        $t = trim($linkOrId);
        if (preg_match('~/folders/([A-Za-z0-9_-]{10,})~', $t, $m) || preg_match('~[?&]id=([A-Za-z0-9_-]{10,})~', $t, $m)) return $m[1];
        return preg_match('~^[A-Za-z0-9_-]{10,}$~', $t) ? $t : null;
    }

    /** The Owner pastes his folder's link once; '' takes it away (back to the tool's own MoreOrders folder). */
    public static function setRoot(string $linkOrId, int $by): array
    {
        $id = trim($linkOrId) === '' ? '' : self::idOf($linkOrId);
        if ($id === null) throw new \InvalidArgumentException('Paste the link of a Google Drive folder (…/drive/folders/…).');
        $old = self::root(); Settings::set(self::KEY, $id, 0, $by); Settings::flush();
        Audit::log('sys_settings', null, 'UPDATE', ['setting' => self::KEY, 'from' => $old, 'to' => $id], 'Main Drive folder for backups, code and documents', 0);
        return ['folder' => $id, 'message' => $id === '' ? 'Back to the tool\'s own Drive folder.' : 'Everything goes into this folder from the next run (tonight, or Back up now).'];
    }

    /** A path of folders under the Owner's folder, made once and remembered. */
    public static function folder(object $ad, string $root, array $path): string
    {
        $parent = $root; $key = $root;
        foreach ($path as $name) { $key .= '/' . $name; $k = 'AR:' . substr(md5($key), 0, 16);
            $id = DB::table('sys_drive_folders')->where(['entity' => $k, 'entity_id' => 0])->value('folder_id');
            if (! $id) { $f = $ad->folder($name, $parent); $id = $f['id'];
                DB::table('sys_drive_folders')->insert(['entity' => $k, 'entity_id' => 0, 'folder_id' => $id, 'folder_url' => $f['url'] ?? '', 'created_at' => now()]); }
            $parent = $id; }
        return $parent;
    }

    /** A set's Drive folders: 2026 › 2026-12 December › 2026-12-10 Thu › 03-15 night backup · 35 MB */
    public static function backupPath(array $s): array
    {
        $p = explode('/', (string) $s['folder']); $y = $p[0] ?? ''; $day = $p[2] ?? ''; $t = $p[3] ?? '';
        $month = preg_match('/^(\d{4})-(\d{2})/', $day, $m) ? $m[1] . '-' . $m[2] . ' ' . date('F', mktime(0, 0, 0, (int) $m[2], 1)) : ($p[1] ?? '');
        $bytes = 0; foreach (glob(BackupSet::dirOf($s['set']) . '/*') ?: [] as $f) $bytes += filesize($f);
        $hm = preg_match('/^(\d{2})-(\d{2})/', $t, $mm) ? $mm[1] . '-' . $mm[2] : $t; $h = (int) ($mm[1] ?? 0);
        $what = ($h >= 1 && $h <= 5) ? 'night backup' : 'backup made on request';
        return [self::BACKUPS, $y, $month, $day, trim("$hm $what · " . number_format($bytes / 1048576, 0) . ' MB')];
    }

    /** Code + documents (the backups go up in DriveBackup::run into "1 · Backups"). */
    public static function run(?object $ad = null): array
    {
        $out = ['code' => 0, 'documents' => 0, 'failed' => 0, 'why' => null];
        $root = self::root(); if (! $root) { $out['why'] = 'No main Drive folder chosen yet (Setup › Backups).'; return $out; }
        $c = null;
        if (! $ad) { $st = DriveBackup::state(); if (! $st['signed_in']) { $out['why'] = $st['why']; return $out; }
            $c = DB::table('api_connections')->where('adapter', 'GOOGLE_DRIVE')->whereNotIn('status', ['OFF'])->orderByDesc('fk_id_ent')->first(); $ad = DriveBackup::$adapter ?? Connections::adapter($c); }
        try {
            try { self::readmeRoot($ad, $root); } catch (\Throwable $e) { }
            try { $out['code'] = self::code($ad, $root); } catch (\Throwable $e) { $out['failed']++; $out['why'] = 'Code: ' . mb_substr($e->getMessage(), 0, 200); }
            [$n, $f] = self::documents($ad, $root); $out['documents'] = $n; $out['failed'] += $f;
        } finally { if ($c && ! DriveBackup::$adapter) Connections::keepRenewed($c, $ad); }
        return $out;
    }

    /** The whole program as one zip, each new version once (git archive of what runs now – no keys: .env is never in git). */
    private static function code(object $ad, string $root): int
    {
        $commit = self::$codeZip ? 'test' : trim((string) @shell_exec('cd ' . escapeshellarg(base_path()) . ' && git rev-parse --short HEAD 2>/dev/null'));
        if ($commit === '') throw new \RuntimeException('No git version found on the server.');
        $key = 'code:' . $commit;
        if (DB::table('sys_drive_mirror')->where('path_key', $key)->where('status', 'DONE')->exists()) return 0;
        $zip = self::$codeZip;
        if (! $zip) {
            $zip = sys_get_temp_dir() . '/moreorderz-code-' . $commit . '.zip';
            $p = new Process(['git', 'archive', '--format=zip', '-o', $zip, 'HEAD'], base_path()); $p->setTimeout(300); $p->run();
            if (! $p->isSuccessful() || ! is_file($zip)) throw new \RuntimeException('The code could not be packed: ' . mb_substr(trim($p->getErrorOutput()), 0, 150));
        }
        try {
            $now = now(); $fid = self::folder($ad, $root, [self::CODE, $now->format('Y'), $now->format('Y-m F')]);
            if (! DB::table('sys_drive_mirror')->where('path_key', 'code:readme')->exists()) {
                $tmp = tempnam(sys_get_temp_dir(), 'mo-readme'); file_put_contents($tmp, self::readme());
                $top = self::folder($ad, $root, [self::CODE]); $ad->uploadFile($top, 'HOW TO PUT THE TOOL BACK.txt', $tmp, 'text/plain'); @unlink($tmp);
                DB::table('sys_drive_mirror')->insert(['path_key' => 'code:readme', 'kind' => 'CODE', 'bytes' => 0, 'status' => 'DONE', 'done_at' => now(), 'created_at' => now()]);
            }
            $name = $now->format('Y-m-d') . ' · version ' . $commit . ' · MoreOrderz program code.zip';
            $up = $ad->uploadFile($fid, $name, $zip, 'application/zip');
            if (($up['md5'] ?? '') !== '' && $up['md5'] !== md5_file($zip)) throw new \RuntimeException('The code zip arrived different (checksum) – sent again next time.');
            DB::table('sys_drive_mirror')->updateOrInsert(['path_key' => $key], ['kind' => 'CODE', 'bytes' => filesize($zip), 'sha' => $commit, 'drive_id' => $up['id'] ?? null, 'status' => 'DONE', 'why' => null, 'done_at' => now(), 'created_at' => now()]);
            return 1;
        } finally { if (! self::$codeZip) @unlink($zip); }
    }

    /** Every uploaded file into "3 Documents/<kind>/<its sub-folders>", each once; a changed file again as "(changed <date>)". */
    private static function documents(object $ad, string $root): array
    {
        $n = 0; $failed = 0; $base = BackupSet::uploadsDir();
        foreach (BackupSet::uploads() as $rel => $bytes) {
            $abs = $base . '/' . $rel; if (! is_file($abs)) continue;
            $sha = sha1_file($abs); $key = 'doc:' . $rel;
            $row = DB::table('sys_drive_mirror')->where('path_key', mb_substr($key, 0, 250))->first();
            if ($row && $row->status === 'DONE' && $row->sha === $sha) continue;
            [$kind, $sub] = self::kindOf($rel);
            try {
                $fid = self::folder($ad, $root, array_merge([self::DOCS, $kind], $sub));
                $name = basename($rel) . ($row && $row->status === 'DONE' ? ' (changed ' . now()->format('Y-m-d') . ')' : '');
                $up = $ad->uploadFile($fid, $name, $abs);
                if (($up['md5'] ?? '') !== '' && $up['md5'] !== md5_file($abs)) throw new \RuntimeException('arrived different (checksum)');
                DB::table('sys_drive_mirror')->updateOrInsert(['path_key' => mb_substr($key, 0, 250)], ['kind' => 'DOC', 'bytes' => $bytes, 'sha' => $sha, 'drive_id' => $up['id'] ?? null, 'status' => 'DONE', 'why' => null, 'done_at' => now(), 'created_at' => now()]);
                $n++;
            } catch (\Throwable $e) {
                DB::table('sys_drive_mirror')->updateOrInsert(['path_key' => mb_substr($key, 0, 250)], ['kind' => 'DOC', 'bytes' => $bytes, 'sha' => $row->sha ?? null, 'status' => 'FAILED', 'why' => mb_substr($e->getMessage(), 0, 250), 'created_at' => now()]);
                $failed++;
            }
        }
        return [$n, $failed];
    }

    /** "private/invoices/2026/x.pdf" → ['Invoices', ['2026']] */
    public static function kindOf(string $rel): array
    {
        $parts = explode('/', $rel); array_pop($parts);
        foreach (self::KINDS as $p => $name) { $pp = explode('/', $p); if (array_slice($parts, 0, count($pp)) === $pp) return [$name, array_slice($parts, count($pp))]; }
        $first = $parts ? array_shift($parts) : 'Other';
        if ($first === 'private' && $parts) $first = array_shift($parts);
        return [ucfirst(str_replace(['_', '-'], ' ', $first)), $parts];
    }

    /** What is in the folder, for the Backups screen. */
    public static function state(): array
    {
        $root = self::root();
        $q = fn ($k) => DB::table('sys_drive_mirror')->where('kind', $k);
        return ['folder' => $root, 'url' => $root ? 'https://drive.google.com/drive/folders/' . $root : null,
            'code' => ['versions' => $q('CODE')->where('status', 'DONE')->where('path_key', 'like', 'code:%')->where('path_key', '!=', 'code:readme')->count(), 'last' => $q('CODE')->where('path_key', '!=', 'code:readme')->max('done_at')],
            'documents' => ['done' => $q('DOC')->where('status', 'DONE')->count(), 'failed' => $q('DOC')->where('status', 'FAILED')->count(), 'bytes' => (int) $q('DOC')->where('status', 'DONE')->sum('bytes'), 'last' => $q('DOC')->max('done_at')]];
    }

    /** "0 · READ ME FIRST" right in his folder, once. */
    private static function readmeRoot(object $ad, string $root): void
    {
        if (DB::table('sys_drive_mirror')->where('path_key', 'root:readme:' . $root)->exists()) return;
        $tmp = tempnam(sys_get_temp_dir(), 'mo-readme');
        file_put_contents($tmp, "MoreOrderz – what is in this folder\n\n"
            . self::BACKUPS . "\n  The whole tool, every night at 03:15: the data (database.sql.gz) and every uploaded file (files.tar.gz), with their checksums.\n"
            . "  Folders: year › year-month › day › time. Pick the day you need – any day, month or period stays here (nothing is deleted).\n"
            . "  The server keeps its own copy too (Setup › Backups downloads a day or a range from – to).\n\n"
            . self::CODE . "\n  The whole program, each new version once, by day. With a backup it builds the tool again (see the HOW TO file inside).\n\n"
            . self::DOCS . "\n  Every uploaded document by its kind (invoices, statements, buying papers, labels …), each in its own folder; a changed file comes again as a new version.\n\n"
            . "Safety: the tool only ADDS here – it never changes or deletes anything. Please do not move or rename these folders (the tool finds them by itself).\n"
            . "Keep this folder for the Owner only (Share › only you as Editor); give anybody else at most Viewer.\n");
        $ad->uploadFile($root, self::README, $tmp, 'text/plain'); @unlink($tmp);
        DB::table('sys_drive_mirror')->insert(['path_key' => 'root:readme:' . $root, 'kind' => 'CODE', 'bytes' => 0, 'status' => 'DONE', 'done_at' => now(), 'created_at' => now()]);
    }

    private static function readme(): string
    {
        return "MoreOrderz – how to put the tool back from this folder\n\n"
            . "2 Code: each zip is the whole program at that day (the last part of the name is its version). Unzip it on a PHP 8.3 server with MariaDB,\n"
            . "  then: composer install --no-dev; copy .env.example to .env and fill the database and mail settings (keys are never kept here);\n"
            . "  php artisan key:generate; php artisan migrate --force.\n"
            . "1 Backups: each day's folder has database.sql.gz (all the data) and files.tar.gz (every uploaded file). Load the database:\n"
            . "  gunzip -c database.sql.gz | mysql <database>; unpack the files into storage/app: tar -xzf files.tar.gz -C storage/app.\n"
            . "  If the set is locked (encrypted) it opens only with the Owner's backup key file: php artisan mo:restore <set> --real --key=<file>.\n"
            . "3 Documents: every uploaded document by its kind – open any of them directly here.\n";
    }
}
