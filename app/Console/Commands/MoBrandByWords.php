<?php

namespace App\Console\Commands;

use App\Services\BrandWords;
use Illuminate\Console\Command;

/** Owner 03-12: set a brand on the products whose name or SKU has given words (shows first; --save writes). */
class MoBrandByWords extends Command
{
    protected $signature = 'mo:brand-by-words {brand : brand id} {words* : words in the name or SKU} {--not=* : leave out products with this word} {--only=all : all | empty (only products without a brand)} {--company=1} {--save}';
    protected $description = 'Set a brand on the products whose name or SKU has given words';

    public function handle(): int
    {
        try { $r = BrandWords::apply((int) $this->option('company'), (int) $this->argument('brand'), (array) $this->argument('words'), ! $this->option('save'), (string) $this->option('only'), (array) $this->option('not')); }
        catch (\InvalidArgumentException $e) { $this->error($e->getMessage()); return 1; }
        $this->info(json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); return 0;
    }
}
