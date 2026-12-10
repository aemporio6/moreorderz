<?php

namespace App\Console\Commands;

use App\Services\FxLock;
use Illuminate\Console\Command;

class MoFxHistory extends Command
{
    protected $signature = 'mo:fx-history {--from= : first day (default: the oldest day a paper needs)} {--lock-only : do not fetch, only lock POs and lots}';
    protected $description = 'Fill every missing old exchange rate from the ECB history (never overwrites), then give each new batch the rate of its own day (POs are never written)';

    public function handle(): int
    {
        if (! $this->option('lock-only')) { $h = FxLock::history($this->option('from') ?: null); $this->line($h['ok'] ? "History from {$h['from']}: {$h['days']} days, {$h['saved']} rates added" : 'History not fetched: ' . $h['error']); }
        $this->line('Batches with the rate of their own day: ' . FxLock::lockLots() . ' (POs are never written – their rate is read from the history of their date)');
        return 0;
    }
}
