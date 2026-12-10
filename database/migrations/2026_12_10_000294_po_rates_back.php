<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner 10-12 06:48: the old POs are his history – never written by the system. The rate 000293 / FxLock put on old POs is taken off again;
 *  the rate of a PO's own day is read from the rate history (filled once, never changed), so every screen shows the same figure without touching the PO. */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('t_src_po', 'rate_locked_at')) return;
        $ids = DB::table('t_src_po')->whereNotNull('rate_locked_at')->pluck('id')->all();
        if ($ids) {
            DB::table('t_src_po')->whereIn('id', $ids)->update(['exchange_rate' => null, 'rate_locked_at' => null]);
            foreach (DB::table('t_src_po')->whereIn('id', $ids)->get(['id', 'fk_id_ent']) as $p) \App\Services\Audit::log('t_src_po', (int) $p->id, 'UPDATE', ['exchange_rate' => null, 'why' => 'the rate the system put on this old PO is taken off again – the PO is as it was'], 'FX lock undone', (int) $p->fk_id_ent);
        }
        echo 'DONE po_rates_back ' . count($ids) . "\n";
    }

    public function down(): void {}
};
