<?php

namespace App\Console\Commands;

use App\Services\FxLock;
use Illuminate\Console\Command;

class MoFxHistory extends Command
{
    protected $signature = 'mo:fx-history {--from= : first day (default: the oldest day a paper needs)} {--lock-only : do not fetch, only lock POs and lots}';
    protected $description = 'Fill every missing old exchange rate from the ECB history (never overwrites), then lock each PO and batch to the rate of its own day';

    public function handle(): int
    {
        if (! $this->option('lock-only')) { $h = FxLock::history($this->option('from') ?: null); $this->line($h['ok'] ? "History from {$h['from']}: {$h['days']} days, {$h['saved']} rates added" : 'History not fetched: ' . $h['error']); }
        $this->line('POs locked to their own day: ' . FxLock::lockPos() . ' · batches with their rate: ' . FxLock::lockLots());
        return 0;
    }
}
