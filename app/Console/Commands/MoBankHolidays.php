<?php

namespace App\Console\Commands;

use App\Services\BankHolidays;
use Illuminate\Console\Command;

/** MR-1434: bring the UK bank holidays in from gov.uk (days already in the calendar are kept). */
class MoBankHolidays extends Command
{
    protected $signature = 'mo:bank-holidays {--division= : england-and-wales | scotland | northern-ireland}';
    protected $description = 'Bring the UK bank holidays into the working-day calendar from gov.uk';

    public function handle(): int
    {
        $r = BankHolidays::pull(null, $this->option('division'));
        if (! $r['ok']) { $this->error('Bank holidays not brought in: ' . $r['error']); return 1; }
        $this->info("Bank holidays ({$r['division']}): {$r['new']} new, {$r['kept']} already there" . ($r['next'] ? '; next ' . substr((string) $r['next']->d_day, 0, 10) . ' ' . $r['next']->name : ''));
        return 0;
    }
}
