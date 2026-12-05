<?php

namespace App\Console\Commands;

use App\Services\Backups;
use App\Services\BackupSet;
use App\Services\JobLog;
use Illuminate\Console\Command;

/**
 * MR-0095 daily database backup (mo:backup) and the monthly restore drill (mo:backup --drill).
 * Phase 10.1: the night's dump then goes into one complete set with every uploaded file, the code version and the manifest (BackupSet) –
 * a failed set never undoes the dump (two run lines: BACKUP and BACKUP_SET). --dry says what a set would hold, writing nothing.
 */
class MoBackup extends Command
{
    protected $signature = 'mo:backup {--drill : test the newest backup instead of making one} {--dry : what a backup set would hold now – sizes only, nothing written} {--no-set : only the database dump} {--if-asked : only when the Owner pressed Back up now (every minute)} {--drive : only copy the sets not yet on Google Drive}';
    protected $description = 'Daily backup set (database + uploaded files + code version + manifest, encrypted with the Owner\'s key) or the monthly restore drill';

    public function handle(): int
    {
        if ($this->option('dry')) { $d = BackupSet::dry(); $mb = fn ($b) => $b === null ? '?' : number_format($b / 1048576, 1) . ' MB';
            $this->line("Would hold: database ~{$mb($d['database_bytes'])} (before gzip), {$d['files']} files {$mb($d['files_bytes'])}; code " . substr((string) $d['commit'], 0, 7) . '; ' . ($d['encrypted'] ? "encrypted (key {$d['key']})" : 'NOT encrypted (no backup key yet)') . "; free on the server {$mb($d['free_bytes'])}");
            return 0; }
        if ($this->option('drive')) { $d = null; $r = JobLog::run('BACKUP_DRIVE', null, function () use (&$d) { $d = \App\Services\DriveBackup::run(); return $d['done']; });
            $this->line('Google Drive: ' . json_encode($d)); return $r['status'] === 'OK' ? 0 : 1; }
        if ($this->option('if-asked')) { if (! BackupSet::asked()) return 0; BackupSet::answered(); }      // Phase 10.3 Back up now – the request is answered once, made here
        $drill = (bool) $this->option('drill'); $out = null;
        $r = JobLog::run($drill ? 'BACKUP_DRILL' : 'BACKUP', null, function () use ($drill, &$out) { $out = $drill ? Backups::drill() : Backups::make(); return $drill ? $out['tables'] : 1; });
        if ($r['status'] !== 'OK') { $this->error(($drill ? 'Restore drill' : 'Backup') . ': ' . $r['status'] . (isset($r['error']) ? ' – ' . $r['error'] : '')); return 1; }
        $this->info($drill ? "Restore drill passed: {$out['file']} – {$out['tables']} tables (live {$out['live_tables']}), complete." : "Backup made: $out");
        if ($drill || $this->option('no-set')) return 0;
        $dump = $out; $m = null;
        $s = JobLog::run('BACKUP_SET', null, function () use ($dump, &$m) { $m = BackupSet::make(null, $dump); return $m['files']; });
        if ($s['status'] !== 'OK') { $this->error('Backup set: ' . $s['status'] . (isset($s['error']) ? ' – ' . $s['error'] : '')); return 1; }
        try { BackupSet::check($m['set']); } catch (\Throwable) {}      // checked right away – the screen shows ✓
        $pr = null; JobLog::run('BACKUP_PROOF', null, function () use ($m, &$pr) { $pr = \App\Services\BackupRestore::prove($m['set']); if (! $pr['ok']) throw new \RuntimeException('Backup set ' . $m['set'] . ' is not proven: ' . implode('; ', $pr['problems'])); return 1; });      // Phase 10.5 read back and compared
        $d = null; JobLog::run('BACKUP_DRIVE', null, function () use (&$d) { $d = \App\Services\DriveBackup::run(); return $d['done']; });      // Phase 10.4 off the server (WAITING with its reason until Drive is connected)
        $this->info("Backup set {$m['set']}: {$m['tables']} tables, {$m['files']} files, " . ($m['encrypted'] ? "encrypted (key {$m['key_fingerprint']})" : 'not encrypted – no backup key yet'));
        return 0;
    }
}
