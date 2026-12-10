<?php

namespace App\Services;

use App\Services\Connect\ApiError;
use App\Services\Connect\Connections;
use App\Services\Connect\DriveFolders;
use App\Services\Connect\GoogleDrive;
use Illuminate\Support\Facades\DB;

/**
 * Phase 10.4 (owner 05-12 04:08 "everything in my cloud"): every backup set also goes OFF the server, to the Owner's Google Drive (his 200 GB).
 * Built on what was there: the Google Drive connection (Connections GOOGLE_DRIVE → GoogleDrive adapter) and DriveFolders (everything the tool makes
 * sits in ONE main folder, "MoreOrders"). Inside it: MoreOrderz Backups / 2026 / 12-December / 2026-12-05 Sat / 03-15-00 / {the set's files as they lie – encrypted}.
 *  - each file goes up in 8 MB pieces (resumable) and its MD5 is compared with Google's after the upload; a mismatch or a stop = FAILED with why,
 *    tried again at the next run (after the night's set, and 04:30);
 *  - nothing on Drive is ever deleted unless the Owner chose BACKUP_DRIVE_FOLLOW = YES (then a set the server no longer keeps goes from Drive too);
 *  - no Drive connection / no sign-in yet → WAITING with the reason; the sets stay downloadable on the Backups screen meanwhile.
 */
class DriveBackup
{
    public const ROOT = 'MoreOrderz Backups';
    /** tests hand in a fake Drive */
    public static ?object $adapter = null;

    /** The Drive connection (Owner's company or shared) and whether it can upload now. */
    public static function state(): array
    {
        $c = DB::table('api_connections')->where('adapter', 'GOOGLE_DRIVE')->whereNotIn('status', ['OFF'])->orderByDesc('fk_id_ent')->first();
        if (self::$adapter) return ['connected' => true, 'signin_ready' => true, 'signed_in' => true, 'why' => null, 'id' => 0];
        if (! $c) return ['connected' => false, 'signin_ready' => false, 'signed_in' => false, 'id' => null,
            'why' => 'Google Drive is not connected yet. It needs a Google sign-in client made once (keys stage, with the developer); then one press here and you sign in to Google yourself.'];
        $s = Connections::secrets($c);
        $ready = ! empty($s['oauth_client_id']) && ! empty($s['oauth_client_secret']); $in = ! empty($s['refresh_token']) || ! empty($s['service_account_json']);
        return ['connected' => true, 'signin_ready' => $ready, 'signed_in' => $in, 'id' => (int) $c->id, 'status' => $c->status,
            'why' => $in ? null : ($ready ? 'Press Connect Google Drive and sign in to Google once.' : 'The Google sign-in client is not set up yet (keys stage, with the developer).')];
    }

    private static function conn(): ?object { return DB::table('api_connections')->where('adapter', 'GOOGLE_DRIVE')->whereNotIn('status', ['OFF'])->orderByDesc('fk_id_ent')->first(); }

    /** The folder for a path under the main folder, made once and remembered. */
    private static function folder(object $ad, object $c, array $path): string
    {
        $parent = self::$adapter ? 'root' : DriveFolders::main($c, $ad); $key = '';
        foreach ($path as $name) { $key .= '/' . $name;
            $id = DB::table('sys_drive_folders')->where(['entity' => 'BK:' . substr(md5($key), 0, 16), 'entity_id' => (int) ($c->id ?? 0)])->value('folder_id');
            if (! $id) { $f = $ad->folder($name, $parent); $id = $f['id'];
                DB::table('sys_drive_folders')->insert(['entity' => 'BK:' . substr(md5($key), 0, 16), 'entity_id' => (int) ($c->id ?? 0), 'folder_id' => $id, 'folder_url' => $f['url'] ?? '', 'created_at' => now()]); }
            $parent = $id; }
        return $parent;
    }

    /** Copy every set not yet on Drive (oldest first); returns counts. */
    public static function run(): array
    {
        $st = self::state(); $sets = array_reverse(BackupSet::all()); $out = ['done' => 0, 'failed' => 0, 'waiting' => 0, 'removed' => 0];
        foreach ($sets as $s) DB::table('sys_backup_drive')->insertOrIgnore(['backup_set' => $s['set'], 'status' => 'WAITING', 'created_at' => now(), 'updated_at' => now()]);
        if (! $st['signed_in']) { DB::table('sys_backup_drive')->where('status', 'WAITING')->update(['why' => $st['why'], 'updated_at' => now()]); $out['waiting'] = count($sets); return $out; }
        $c = self::conn() ?? (object) ['id' => 0, 'fk_id_ent' => 0]; $ad = self::$adapter ?? Connections::adapter($c);
        $root = DriveArchive::root();      // owner 10-12 22:53: his own folder holds everything – "1 Backups / year / month / day / time"
        try {
            foreach ($sets as $s) {
                $row = DB::table('sys_backup_drive')->where('backup_set', $s['set'])->first(); if ($row && $row->status === 'DONE' && (string) ($row->dest ?? '') === (string) ($root ?? '')) continue;
                try {
                    $fid = $root ? DriveArchive::folder($ad, $root, DriveArchive::backupPath($s)) : self::folder($ad, $c, array_merge([self::ROOT], explode('/', $s['folder']))); $bytes = 0;
                    foreach (glob(BackupSet::dirOf($s['set']) . '/*') ?: [] as $f) {
                        $up = $ad->uploadFile($fid, basename($f), $f);
                        if ($up['md5'] !== '' && $up['md5'] !== md5_file($f)) throw new ApiError(basename($f) . ' arrived different from the server copy (checksum) – it is sent again next time.');
                        $bytes += filesize($f);
                    }
                    DB::table('sys_backup_drive')->where('backup_set', $s['set'])->update(['status' => 'DONE', 'why' => null, 'folder_id' => $fid, 'dest' => $root, 'bytes' => $bytes, 'done_at' => now(), 'tries' => DB::raw('tries + 1'), 'updated_at' => now()]);
                    $out['done']++;
                } catch (\Throwable $e) {
                    DB::table('sys_backup_drive')->where('backup_set', $s['set'])->update(['status' => 'FAILED', 'why' => mb_substr(self::clean($e->getMessage()), 0, 250), 'tries' => DB::raw('tries + 1'), 'updated_at' => now()]);
                    $out['failed']++;
                }
            }
            if (Choices::get('BACKUP_DRIVE_FOLLOW', BackupSet::ownerEnt()) === 'YES') {      // follow the server's keeping – only when the Owner chose it
                $kept = array_column(BackupSet::all(), 'set');
                foreach (DB::table('sys_backup_drive')->where('status', 'DONE')->whereNotIn('backup_set', $kept ?: ['-'])->get() as $r) {
                    try { $ad->delete($r->folder_id); DB::table('sys_backup_drive')->where('id', $r->id)->update(['status' => 'REMOVED', 'why' => 'No longer kept on the server – removed from Drive too (your choice)', 'updated_at' => now()]); $out['removed']++; }
                    catch (\Throwable $e) {}
                }
            }
            if ($root) { try { $a = DriveArchive::run($ad); $out['code'] = $a['code']; $out['documents'] = $a['documents']; $out['failed'] += $a['failed']; } catch (\Throwable $e) { $out['failed']++; } }      // the program and every document go with it
        } finally { if (! self::$adapter && ! empty($c->id)) Connections::keepRenewed($c, $ad); }
        return $out;
    }

    /** A reason without anything that looks like a key or token. */
    private static function clean(string $t): string { return preg_replace('/(token|secret|key|code)[=: ]+\S+/i', '$1 …', $t); }

    /** Per set for the Backups screen. */
    public static function of(): array { return DB::table('sys_backup_drive')->get(['backup_set', 'status', 'why', 'done_at', 'tries'])->keyBy('backup_set')->map(fn ($r) => (array) $r)->all(); }

    /** The Google sign-in: start (the Owner signs in at Google) and back (the code → the lasting sign-in in the vault). */
    public static function start(string $redirect, string $state): string
    {
        $c = self::conn(); $s = $c ? Connections::secrets($c) : [];
        if (empty($s['oauth_client_id']) || empty($s['oauth_client_secret'])) throw new \InvalidArgumentException('The Google sign-in client is not set up yet – it is made once in the keys stage (Phase 7) with the developer. Your sets stay downloadable on this screen meanwhile.');
        return GoogleDrive::signInUrl($s['oauth_client_id'], $redirect, $state);
    }

    public static function back(string $code, string $redirect): void
    {
        $c = self::conn() ?? throw new \InvalidArgumentException('Google Drive is not set up.');
        $ad = Connections::adapter($c); $t = $ad->exchange($code, $redirect); $scope = (string) ($t['scope'] ?? ''); unset($t['scope']);
        Connections::addSecrets($c, $t); DB::table('api_connections')->where('id', $c->id)->update(['status' => 'CONNECTED', 'last_error' => null, 'connected_at' => now()]);
        try { $who = Connections::adapter(Connections::row((int) $c->id))->whoAmI(); } catch (\Throwable $e) { $who = ''; }
        $cfg = json_decode((string) DB::table('api_connections')->where('id', $c->id)->value('settings_json'), true) ?: [];      // owner 06-12: which Google products were allowed (not secret)
        DB::table('api_connections')->where('id', $c->id)->update(['settings_json' => json_encode(['granted' => array_values(array_filter(explode(' ', $scope))), 'account' => $who, 'signed_in_at' => now()->format('Y-m-d H:i')] + $cfg)]);
        Audit::log('api_connections', (int) $c->id, 'UPDATE', ['google_signin' => 'signed in (kept in the vault)'], 'Google Drive: the Owner signed in for the backups', (int) $c->fk_id_ent);
    }
}
