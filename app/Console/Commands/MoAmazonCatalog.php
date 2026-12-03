<?php

namespace App\Console\Commands;

use App\Services\AmazonCatalog;
use Illuminate\Console\Command;

/** Owner 03-12: load the Amazon listings (ASIN, SKU, pictures, price, FBA stock) of one shop from the Seller Central reports put together. */
class MoAmazonCatalog extends Command
{
    protected $signature = 'mo:amazon-catalog {file : the reports as one JSON list (kept outside the code)} {--shop= : shop id} {--company=1} {--brand= : brand id for every SKU} {--brand-prefix=* : PREFIX=brand id, e.g. "LN=2"} {--brand-name=* : brand name on Amazon=brand id, e.g. "We Art Leaves=4"} {--save : write (without it: only count)}';
    protected $description = 'Load a shop\'s Amazon listings: products, parent / child, pictures, listing per ASIN, FBA stock';

    public function handle(): int
    {
        $d = json_decode((string) @file_get_contents($this->argument('file')), true); if (! is_array($d) || empty($d['skus'])) { $this->error('The file has no SKUs.'); return 1; }
        $pre = []; foreach ((array) $this->option('brand-prefix') as $x) { [$a, $b] = array_pad(explode('=', $x, 2), 2, null); if ($a !== '' && $b) $pre[$a] = (int) $b; }
        $nm = []; foreach ((array) $this->option('brand-name') as $x) { [$a, $b] = array_pad(explode('=', $x, 2), 2, null); if ($a !== '' && $b) $nm[$a] = (int) $b; }
        try { $r = AmazonCatalog::load((int) $this->option('company'), (int) $this->option('shop'), $d['skus'], array_filter(['brand' => $this->option('brand'), 'brand_prefix' => $pre, 'brand_name' => $nm, 'date' => $d['date'] ?? null]), ! $this->option('save')); }
        catch (\InvalidArgumentException $e) { $this->error($e->getMessage()); return 1; }
        $this->info(json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
