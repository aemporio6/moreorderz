<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Phase 10.6: the backup alarm. Built on what was there: Backups::status (the warnings on System › Health), the job lines of every backup step
 * (JobLog BACKUP / BACKUP_SET / BACKUP_DRIVE / BACKUP_PROOF), the Control room (its nightly checks → the Today of who fixes them → the morning
 * summary "CHECKS TO LOOK AT"). One check, read only:
 *   red  – no set, or the newest is older than 26 hours · a backup step failed last time · the newest set is not proven · a set failed to go to
 *          Google Drive on 2 tries (only once Drive is connected) · the server's free disk would not hold 3 more sets;
 *   amber – no backup key yet (the sets are not encrypted) · the newest set not proven yet.
 * Only the real Owner gets it (his Today and his morning summary), worked out at the moment it is shown – so it clears by itself when fixed.
 */
class BackupHealth
{
    public static ?int $freeBytes = null;      // tests set the free disk
    public static bool $quiet = false;         // the other tests run without the real server's backup state on Today

    public static function check(): array
    {
        $red = []; $amber = [];
        $sets = BackupSet::all(); $new = $sets[0] ?? null;
        if (! $new) $red[] = 'No backup set yet.';
        else { $age = time() - strtotime(str_replace('_', ' ', substr($new['set'], 0, 10)) . ' ' . substr($new['set'], 11, 2) . ':' . substr($new['set'], 13, 2) . ':' . substr($new['set'], 15, 2));
            if ($age > 26 * 3600) $red[] = 'The newest set is ' . (int) floor($age / 3600) . ' hours old (made every night at 03:15).'; }
        $drive = DriveBackup::state();
        foreach (['BACKUP' => 'the database dump', 'BACKUP_SET' => 'the backup set', 'BACKUP_PROOF' => 'reading the set back'] + ($drive['signed_in'] ? ['BACKUP_DRIVE' => 'the copy to Google Drive'] : []) as $code => $what) {
            $j = DB::table('sys_job_runs')->where('job_code', $code)->orderByDesc('id')->first(['run_status', 'error_text', 'started_at']);
            if ($j && $j->run_status === 'FAILED') $red[] = ucfirst($what) . ' failed on ' . substr((string) $j->started_at, 0, 16) . ': ' . mb_substr((string) $j->error_text, 0, 140);
        }
        if ($new) { $p = BackupRestore::proof($new['set']);
            if ($p && ! $p['ok']) $red[] = 'The newest set is not proven: ' . mb_substr(implode('; ', $p['problems']), 0, 160);
            elseif (! $p) $amber[] = 'The newest set has not been read back yet.'; }
        if ($drive['signed_in']) { $n = DB::table('sys_backup_drive')->where('status', 'FAILED')->where('tries', '>=', 2)->count();
            $why = (string) DB::table('sys_backup_drive')->where('status', 'FAILED')->where('tries', '>=', 2)->orderByDesc('backup_set')->value('why');
            if ($n) $red[] = preg_match('/expired|revoked|invalid_grant/i', $why) ? "$n set(s) did not go to Google Drive: Google cut the sign-in (expired or taken back) – Backups › Connect again, with the same backup Drive account."      /* owner 19-12: say what to do, not only the error */
                : "$n set(s) did not go to Google Drive on 2 tries: " . mb_substr($why, 0, 120); }
        if ($new) { $free = self::$freeBytes ?? (int) @disk_free_space(BackupSet::root());
            if ($free > 0 && $free < 3 * (int) $new['bytes']) $red[] = 'The server has room for fewer than 3 more sets (' . round($free / 1048576) . ' MB free, a set is ' . round($new['bytes'] / 1048576) . ' MB).'; }
        if (! BackupSet::publicKey()) $amber[] = 'No backup key yet – the sets are not encrypted (Backups › Set up the backup key, once).';
        $status = $red ? 'red' : ($amber ? 'warn' : 'ok');
        $value = $red ? count($red) . ' problem(s)' : ($amber ? count($amber) . ' to look at' : ($new ? 'Newest ' . substr($new['set'], 0, 10) . ' ' . substr($new['set'], 11, 2) . ':' . substr($new['set'], 13, 2) . ' – proven' : '–'));
        return ['status' => $status, 'value' => $value, 'detail' => implode(' ', array_merge($red, $amber)) ?: 'Every night a complete set is made, read back and kept.', 'fix' => '#/backups', 'red' => $red, 'amber' => $amber];
    }
}
