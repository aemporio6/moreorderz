<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Audit 10-12: a task template kept under a retired event name (live: "Shipment arrived" on GRN_SAVED) never fired. Each is moved to the event's present name. */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('task_templates') || ! Schema::hasColumn('task_templates', 'trigger_event')) return; $n = 0;
        foreach (\App\Services\EventCatalogue::RETIRED as $old => $new) $n += DB::table('task_templates')->where('trigger_event', $old)->update(['trigger_event' => $new]);
        echo "DONE retired_triggers $n\n";
    }

    public function down(): void { }
};
