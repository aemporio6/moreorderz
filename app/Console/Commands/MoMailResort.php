<?php

namespace App\Console\Commands;

use App\Services\Context;
use App\Services\MailIntake;
use Illuminate\Console\Command;

/** Owner 24-12: open warnings, cases and bills looked at once more. Without --apply it only lists. */
class MoMailResort extends Command
{
    protected $signature = 'mo:mail-resort {--ent=1} {--apply : write (without it: list only)} {--full : every line}';
    protected $description = 'Sorts the open warnings, cases and bills of the mailbox again';

    public function handle(): int
    {
        $ent = (int) $this->option('ent'); Context::set($ent, null); $x = MailIntake::resort($ent, (bool) $this->option('apply'));
        $by = []; foreach ($x as [$id, $was, $new, $from, $sub]) { $k = "$was > $new · $from · " . preg_replace('/[0-9][0-9-]{4,}/', '#', $sub); $by[$k] = ($by[$k] ?? 0) + 1; if ($this->option('full')) $this->line("$id $was > $new · $from · $sub"); }
        arsort($by); if (! $this->option('full')) foreach ($by as $k => $n) $this->line("$n x $k"); $this->info(($this->option('apply') ? 'CHANGED ' : 'would change ') . count($x));
        return 0;
    }
}
