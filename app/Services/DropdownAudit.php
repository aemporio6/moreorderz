<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 10-12 02:34 ("har dropdown full-fledged ho, peeche se, koi scenario na bache"): one read-only check of every dropdown of the system.
 * It never changes anything. It reports:
 *  - empty / thin: a dropdown whose central list or reference has fewer than 3 values (binary choices like in / out are marked as such);
 *  - free text: a text box whose name says it should be a choice (status, type, reason, colour, unit …);
 *  - no label: a table dropdown whose records are shown by a bare number.
 */
class DropdownAudit
{
    public const BINARY = ['DIRECTION', 'FIN_DIRECTION', 'CREDIT_DIRECTION', 'HEALTH_DIRECTION', 'F_STATUS', 'RECORD_STATUS', 'STATUS', 'LABEL_ORIENTATION', 'PRINTER_COLOUR', 'VISIBILITY_MODE', 'KIND', 'ENTITY_TYPE', 'PARTY_TYPE', 'ACC_ENTITY_TYPE'];

    public static function run(): array
    {
        $fields = DB::table('sys_registry')->whereIn('type', ['select', 'multiselect', 'radio'])->get(['form_key', 'form_title', 'field_name', 'label', 'source']);
        $lists = DB::table('sys_field_options')->where('f_active', 1)->groupBy('list_code')->selectRaw('list_code c, COUNT(*) n')->pluck('n', 'c')->all();
        $refs = DB::table('cat_references as r')->leftJoin('reference_items as i', fn ($j) => $j->on('i.fk_reference_id', '=', 'r.id')->where('i.f_active', 1))->groupBy('r.ref_code')->selectRaw('r.ref_code c, COUNT(i.id) n')->pluck('n', 'c')->all();
        $thin = []; $nolabel = [];
        foreach ($fields as $f) {
            [$kind, $rest] = array_pad(explode(':', (string) $f->source, 2), 2, '');
            $code = strtoupper(strtok($rest, ':|') ?: '');
            if ($kind === 'list' || $kind === 'ref') {
                $n = (int) (($kind === 'list' ? $lists : $refs)[$code] ?? 0);
                if ($n < 3) $thin[$kind . ':' . $code] ??= ['source' => $kind . ':' . $code, 'values' => $n, 'binary' => $n === 2 && in_array($code, self::BINARY, true), 'used_by' => []];
                if ($n < 3) $thin[$kind . ':' . $code]['used_by'][] = $f->form_title . ' › ' . $f->label;
            } elseif ($kind === 'table' && ($t = strtok($rest, ':|')) && Registry::columns($t) && ! isset(Registry::LABELS[$t]) && in_array(Registry::labelColumn($t), [null, 'id'], true)) {
                $nolabel[$t] ??= ['table' => $t, 'used_by' => []]; $nolabel[$t]['used_by'][] = $f->form_title . ' › ' . $f->label;
            }
        }
        $free = DB::table('sys_registry')->where('type', 'text')->get(['form_title', 'field_name', 'label'])
            ->filter(fn ($f) => preg_match('/\b(status|type|kind|category|country|currency|unit|method|mode|channel|carrier|courier|incoterm|reason|grade|condition|priority|stage|role|department|colou?r|size|material)\b/i', $f->field_name . ' ' . $f->label)
                && ! preg_match('/(note|text|comment|_ref|_no$|number|code|_id$|name|symbol|column|rule|msku)/i', (string) $f->field_name))
            ->map(fn ($f) => $f->form_title . ' › ' . $f->label . ' (' . $f->field_name . ')')->values()->all();
        $real = array_values(array_filter($thin, fn ($x) => ! $x['binary']));
        return ['dropdowns' => $fields->count(), 'thin' => $real, 'binary_ok' => count($thin) - count($real), 'free_text' => $free, 'no_label' => array_values($nolabel)];
    }
}
