<?php

namespace App\Console\Commands;

use App\Services\Sandbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 18-12: the practice copy takes a fresh copy of the real tool's data – every screen full with real names and figures, the real tool untouched.
 * Runs ONLY on the practice copy (MO_PRACTICE=1). It reads the real database (never writes to it), fills its own database, then makes the copy harmless:
 * the vault of secrets is emptied, messages waiting to go are marked as not sent. Run it again any time: the practice data is thrown away and taken fresh.
 */
class MoPracticeRefresh extends Command
{
    protected $signature = 'mo:practice-refresh {--check : only say what would be copied}';
    protected $description = 'Practice copy only: throw the practice data away and copy the real tool\'s data in fresh (the real tool is only read)';

    public function handle(): int
    {
        if (! Sandbox::site()) { $this->error('This is not the practice copy (MO_PRACTICE is off). Nothing done.'); return 1; }
        $src = self::source((string) config('app.practice_source')); if (! $src) { $this->error('The real tool\'s settings file was not found (MO_PRACTICE_SOURCE).'); return 1; }
        $own = DB::connection()->getConfig();
        if (($src['DB_DATABASE'] ?? '') === '' || $src['DB_DATABASE'] === $own['database']) { $this->error('The practice copy must have its own database – it has the same one as the real tool. Nothing done.'); return 1; }
        if ($this->option('check')) { $this->info('Would copy the real database into ' . $own['database'] . ' (the real one is only read).'); return 0; }
        $a = self::cnf($src['DB_HOST'] ?? '127.0.0.1', $src['DB_PORT'] ?? '3306', $src['DB_USERNAME'] ?? '', $src['DB_PASSWORD'] ?? '');
        $b = self::cnf((string) $own['host'], (string) ($own['port'] ?? '3306'), (string) $own['username'], (string) $own['password']);
        try {
            $cmd = 'mysqldump --defaults-extra-file=' . escapeshellarg($a) . ' --single-transaction --quick --no-tablespaces --skip-lock-tables --routines=0 ' . escapeshellarg($src['DB_DATABASE'])
                . " | sed -E 's/DEFINER=`[^`]+`@`[^`]+`//g'"      // triggers and views of the real tool name its database user as their maker – the practice user makes them as its own
                . ' | mysql --defaults-extra-file=' . escapeshellarg($b) . ' ' . escapeshellarg((string) $own['database']) . ' 2>&1';
            $p = proc_open(['bash', '-c', 'set -o pipefail; ' . $cmd], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (! is_resource($p)) { $this->error('The copy could not start on this server.'); return 1; }
            $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); $code = proc_close($p);
            if ($code !== 0) { $this->error('The copy did not finish: ' . mb_substr(preg_replace('/\s+/', ' ', $out), 0, 300)); return 1; }
        } finally { @unlink($a); @unlink($b); }
        DB::reconnect();
        if (Schema::hasTable('sys_vault')) DB::table('sys_vault')->delete();      // no secret of the real tool lives in the practice copy
        if (Schema::hasTable('tm_messages')) DB::table('tm_messages')->whereIn('status', ['QUEUED', 'RETRY', 'SENDING'])->update(['status' => 'IGNORED', 'note' => 'Practice copy – nothing leaves the tool']);
        Artisan::call('migrate', ['--force' => true]);
        file_put_contents(storage_path('app/practice_copied.txt'), now()->format('d M Y H:i'));
        Artisan::call('cache:clear');
        $this->info('Practice copy refreshed from the real tool: ' . DB::table('information_schema.tables')->where('table_schema', $own['database'])->count() . ' tables.');
        return 0;
    }

    /** The real tool's database settings, read from its settings file (never shown, never written). */
    public static function source(string $path): ?array
    {
        if ($path === '' || ! is_file($path)) return null; $o = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) if (preg_match('/^\s*(DB_[A-Z_]+)\s*=\s*(.*)$/', $l, $m)) { $v = trim($m[2]); if (strlen($v) > 1 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) $v = stripcslashes(substr($v, 1, -1)); $o[$m[1]] = $v; }
        return $o ?: null;
    }

    /** A private, short-lived client file so no password shows in the process list. */
    private static function cnf(string $host, string $port, string $user, string $pass): string
    {
        $f = tempnam(sys_get_temp_dir(), 'mop'); chmod($f, 0600);
        file_put_contents($f, "[client]\nhost=\"$host\"\nport=\"$port\"\nuser=\"$user\"\npassword=\"" . addcslashes($pass, "\"\\") . "\"\n");
        return $f;
    }
}
