<?php

namespace App\Console\Commands;

use App\Services\RecordService;
use App\Services\Registry;
use App\Services\SearchIndex;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MoReindex extends Command
{
    protected $signature = 'mo:reindex {--form= : only this form} {--missing : only records not in the index yet (nightly)} {--recent= : also records changed in the last N hours (hourly)}';
    protected $description = 'Rebuild "search everything" for all records (run after an import)';

    public function handle(): int
    {
        $tables = [];
        foreach (DB::table('sys_registry')->distinct()->pluck('form_key') as $key) {
            $t = Registry::table($key);
            if ($t && Registry::columns($t) && RecordService::formOfTable($t) === $key) $tables[$t] = $key;
        }
        if ($f = $this->option('form')) $tables = array_filter($tables, fn ($k) => $k === $f);
        $n = 0;
        foreach ($tables as $table => $key) {
            $pk = Registry::pk($table);
            $q = DB::table($table)->orderBy($pk)->select($pk);
            $h = (int) $this->option('recent'); $upd = $h && \Illuminate\Support\Facades\Schema::hasColumn($table, 'updated_at');
            if ($this->option('missing') && $upd) $q->where(fn ($w) => $w->whereNotIn($pk, DB::table('sys_search_index')->where('entity', $table)->select('entity_id'))->orWhere('updated_at', '>=', now()->subHours($h)));      /* owner 09-12: what an import or a job made or changed today is found within the hour */
            elseif ($this->option('missing')) $q->whereNotIn($pk, DB::table('sys_search_index')->where('entity', $table)->select('entity_id'));
            $q->chunk(500, function ($rows) use ($key, $table, $pk, &$n) {
                foreach ($rows as $r) { SearchIndex::put($key, $table, (int) $r->$pk); $n++; }
            });
        }
        $this->info("$n records indexed from " . count($tables) . ' tables');
        return 0;
    }
}
