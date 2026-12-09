<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** A pack of 100 had the code P99 (cut at two digits) – a pack's code says its real size: P100. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('sys_field_options')->where('list_code', 'VARIANT_PACK')->get() as $o) { $n = (int) $o->value; if ($n > 99 && $n < 1000) DB::table('sys_field_options')->where('id', $o->id)->update(['short_code' => 'P' . $n]); }
    }

    public function down(): void {}
};
