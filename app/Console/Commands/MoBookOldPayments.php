<?php

namespace App\Console\Commands;

use App\Services\Context;
use App\Services\OldPayments;
use Illuminate\Console\Command;

/** Owner 24-12: books the supplier payments of the old data from one bank account. Without --apply it only lists. */
class MoBookOldPayments extends Command
{
    protected $signature = 'mo:book-old-payments {--ent=1} {--bank=Wise : the bank} {--label=Wise GBP (temporary) : the account} {--apply : write (without it: list only)} {--undo : take the bookings back out}';
    protected $description = 'Books the supplier payments that came in with the old data';

    public function handle(): int
    {
        $ent = (int) $this->option('ent'); Context::set($ent, null);
        try {
            if ($this->option('undo')) { $r = OldPayments::undo($ent, (string) $this->option('bank'), (string) $this->option('label')); $this->info("{$r['back']} booking(s) taken back, account now " . number_format($r['bank_balance'], 2)); return 0; }
            $x = $this->option('apply') ? OldPayments::book($ent, (string) $this->option('bank'), (string) $this->option('label')) : OldPayments::plan($ent);
        } catch (\InvalidArgumentException $e) { $this->error($e->getMessage()); return 1; }
        foreach (collect($x['book'])->groupBy('currency') as $cur => $g) $this->line(sprintf('%s: %d payment(s), %s %s = %s', $cur, $g->count(), number_format($g->sum('amount'), 2), $cur, number_format($g->sum('base'), 2)));
        foreach ($x['left'] as $l) $this->line("left out: {$l['code']} (#{$l['id']}) – {$l['why']}");
        $this->info(($this->option('apply') ? 'BOOKED ' : 'to book ') . count($x['book']) . ', total ' . number_format($x['total'], 2) . (isset($x['bank_balance']) ? ', account now ' . number_format($x['bank_balance'], 2) : ''));
        return 0;
    }
}
