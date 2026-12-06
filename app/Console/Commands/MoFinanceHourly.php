<?php

namespace App\Console\Commands;

use App\Services\Context;
use App\Services\JobLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** R-FIN-32 hourly finance plan: auto-match, money tasks, FX tasks – one lock, one run-log line per company. */
class MoFinanceHourly extends Command
{
    protected $signature = 'mo:finance-hourly';
    protected $description = 'Hourly finance jobs (auto-match, unmatched / stale tasks, missing-rate tasks) with lock and run log';

    public function handle(): int
    {
        foreach (DB::table('t_enterprise')->where('f_active', 1)->pluck('id') as $ent) {
            Context::set((int) $ent, null);
            $r = JobLog::run('FIN_HOURLY', (int) $ent, fn () => JobLog::financeHourly((int) $ent));
            try { \App\Services\Alarms::scan((int) $ent); } catch (\Throwable $e) { report($e); }      // THE BIG PLAN 3.3: alarms every hour
            try { \App\Services\LoginApproval::sweep(); } catch (\Throwable $e) { report($e); }
            try { \App\Services\RiskActivity::sweep(); } catch (\Throwable $e) { report($e); }      // Phase 11.4: odd things ring the Owner's bell once      // owner 06-12: sign-in requests run out after 48 h, one reminder after 12 h
            try { \App\Services\Google::syncTasks((int) $ent); } catch (\Throwable $e) { report($e); }      // owner 06-12: tasks into Google Calendar (choice GOOGLE_TASKS_CALENDAR)
            $this->line("Company $ent: {$r['status']}" . (isset($r['items']) ? " ({$r['items']} matched / closed)" : ''));
        }
        return 0;
    }
}
