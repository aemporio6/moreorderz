<?php

namespace App\Console\Commands;

use App\Services\PracticeData;
use App\Services\Sandbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Owner 18-12: the files kept in the practice copy are loaded from the server's own command line too – a big file (tens of thousands of lines) takes longer than a web page may wait.
 * Runs ONLY on the practice copy. The same loaders as the page "Practice · Real files for trying"; the result is written to the same report the page shows.
 */
class MoPracticeLoad extends Command
{
    protected $signature = 'mo:practice-load {what : ebay | notes | money | audit | supplier | link} {--apply : keep the result (without it: only a check)}';
    protected $description = 'Practice copy only: load the kept files (eBay orders, buy notes, marketplace money files)';

    public function handle(): int
    {
        if (! Sandbox::site()) { $this->error('This is not the practice copy (MO_PRACTICE is off). Nothing done.'); return 1; }
        @ini_set('memory_limit', '1024M'); @set_time_limit(0);
        $u = DB::table('t_users')->where('role_code', 'OWNER')->where('f_active', 1)->orderBy('id')->first(); if (! $u) { $this->error('No Owner found.'); return 1; }
        $u = \App\Models\User::find($u->id); $apply = (bool) $this->option('apply'); $what = (string) $this->argument('what');
        try {
            if ($what === 'notes') { $this->line(json_encode(PracticeData::readBuyNotes($u, $apply))); return 0; }
            if ($what === 'link') { $this->line(json_encode(PracticeData::linkBuys($u, $apply))); return 0; }
            $lines = match ($what) { 'ebay' => PracticeData::loadEbayOrders($u, $apply), 'money' => PracticeData::loadMoney($u, $apply), 'audit' => PracticeData::loadEbayAudit($u, $apply), 'supplier' => PracticeData::loadSupplier($u, $apply), default => throw new \InvalidArgumentException('Say what to load: ebay, notes, money, audit or supplier.') };
        } catch (\InvalidArgumentException $e) { $this->error($e->getMessage()); return 1; }
        $by = []; foreach ($lines as $l) $by[$l['state']] = ($by[$l['state']] ?? 0) + 1; ksort($by);
        $this->info(($apply ? 'Loaded' : 'Checked') . ' ' . $what . ': ' . json_encode($by)); return 0;
    }
}
