<?php

namespace App\Console\Commands;

use App\Services\DropdownAudit;
use Illuminate\Console\Command;

class MoDropdownAudit extends Command
{
    protected $signature = 'mo:dropdown-audit {--json : the whole report as JSON}';
    protected $description = 'Read-only: every dropdown of the system – empty or thin lists, text boxes that should be choices, records shown by a bare number';

    public function handle(): int
    {
        $r = DropdownAudit::run();
        if ($this->option('json')) { $this->line(json_encode($r, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)); return 0; }
        $this->line("Dropdowns: {$r['dropdowns']} · thin lists: " . count($r['thin']) . " · two-way choices (fine): {$r['binary_ok']} · text boxes that look like a choice: " . count($r['free_text']) . ' · shown by a number: ' . count($r['no_label']));
        foreach ($r['thin'] as $t) $this->line("THIN {$t['source']} ({$t['values']}): " . implode('; ', array_slice($t['used_by'], 0, 3)));
        foreach ($r['free_text'] as $f) $this->line("TEXT $f");
        foreach ($r['no_label'] as $n) $this->line("NUMBER {$n['table']}: " . implode('; ', array_slice($n['used_by'], 0, 3)));
        return 0;
    }
}
