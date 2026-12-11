<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/* owner 11-12 13:17: the same file came several times (from the phone) – keep ONE copy, remove the extra copies that were never placed (and their stored file). */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('mo_intake')) return; $n = 0;
        foreach (DB::table('mo_intake')->whereNotNull('sha256')->groupBy('fk_id_ent', 'sha256')->havingRaw('COUNT(*) > 1')->get([DB::raw('fk_id_ent'), DB::raw('sha256')]) as $g) {
            $rows = DB::table('mo_intake')->where('fk_id_ent', $g->fk_id_ent)->where('sha256', $g->sha256)->orderByRaw("fk_id_document IS NULL, status = 'NEW' DESC, id DESC")->get(['id', 'path', 'fk_id_document', 'status']);
            $keep = $rows->first(); $keepPath = (string) $keep->path;
            foreach ($rows->slice(1) as $x) { if ($x->fk_id_document) continue;      // a copy that was placed stays where it went
                if ($x->path && $x->path !== $keepPath) { try { Storage::disk('local')->delete($x->path); } catch (\Throwable $e) { } }
                if (Schema::hasTable('sys_auto_steps')) DB::table('sys_auto_steps')->where('fk_id_ent', $g->fk_id_ent)->where('ref_key', 'intake:' . $x->id)->whereIn('result', ['SUGGESTED', 'ASKED'])->delete();      // its open suggestion goes with it
                DB::table('mo_intake')->where('id', $x->id)->delete(); $n++; }
        }
        echo "DONE intake same file: $n extra copies removed\n";
    }

    public function down(): void { }
};
