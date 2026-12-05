<?php

namespace App\Console\Commands;

use App\Services\BackupRestore;
use Illuminate\Console\Command;

/**
 * Phase 10.5: mo:restore {set} --prove | --test | --real   (--key=path of the Owner's backup key file for an encrypted set)
 *   --prove  read the set back and compare (nothing loaded anywhere)
 *   --test   load it into the separate test database and compare – live is never touched
 *   --real   only while the Owner's ask for this set stands (Backups screen, with his second step): a safety set first, then database + files
 */
class MoRestore extends Command
{
    protected $signature = 'mo:restore {set} {--prove} {--test} {--real} {--key= : path of the backup key file (encrypted sets)}';
    protected $description = 'Prove a backup set, restore it into the test copy, or restore it for real (only when the Owner asked)';

    public function handle(): int
    {
        $set = (string) $this->argument('set'); $key = $this->option('key') ? (string) @file_get_contents((string) $this->option('key')) : null;
        try {
            if ($this->option('real')) { $r = BackupRestore::real($set, $key); $this->info("Restored $set. Safety set taken first: {$r['safety']}."); return 0; }
            if ($this->option('test')) { $r = BackupRestore::test($set, $key);
                $this->line(($r['ok'] ? 'TEST RESTORE OK' : 'TEST RESTORE DIFFERS') . " – {$r['tables']} tables / {$r['rows']} rows loaded into {$r['database']}" . ($r['differ'] ? '; differ: ' . implode(', ', array_keys($r['differ'])) : ''));
                return $r['ok'] ? 0 : 1; }
            $r = BackupRestore::prove($set);
            $this->line(($r['ok'] ? 'PROVEN' : 'NOT PROVEN') . " – $set: " . ($r['tables'] !== null ? "{$r['tables']} tables, {$r['rows']} rows, {$r['files']} files. " : '') . ($r['how'] ?? '') . ($r['problems'] ? ' Problems: ' . implode('; ', $r['problems']) : ''));
            return $r['ok'] ? 0 : 1;
        } catch (\Throwable $e) { $this->error($e->getMessage()); return 1; }
    }
}
