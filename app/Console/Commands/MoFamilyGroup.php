<?php

namespace App\Console\Commands;

use App\Services\FamilyGroup;
use Illuminate\Console\Command;

/** Owner 03-12: families found by SKU (shows them); with codes and --save puts those families under one parent. */
class MoFamilyGroup extends Command
{
    protected $signature = 'mo:family-group {codes?* : family codes to put together} {--company=1} {--save}';
    protected $description = 'Products of one family standing alone: show them, or put them under one parent';

    public function handle(): int
    {
        $ent = (int) $this->option('company'); $codes = (array) $this->argument('codes');
        if (! $codes) { foreach (FamilyGroup::suggest($ent) as $f) $this->line($f['code'] . ' [' . ($f['brand_name'] ?? 'no brand') . '] → ' . ($f['parent']['sku'] ?? $f['new_parent_sku'] . ' (new)') . ' : ' . implode(', ', array_column($f['members'], 'sku'))); return 0; }
        foreach ($codes as $c) {
            try { $r = FamilyGroup::group($ent, $c, null, ! $this->option('save')); $this->info(json_encode($r, JSON_UNESCAPED_UNICODE)); }
            catch (\InvalidArgumentException $e) { $this->error($e->getMessage()); }
        }
        return 0;
    }
}
