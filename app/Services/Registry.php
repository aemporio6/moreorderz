<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The field registry is the one source of truth for every form, list and dropdown.
 * Loaded from database/meta/field_registry.csv into sys_registry by `mo:install`.
 */
class Registry
{
    /** Label columns tried, in order, when a dropdown reads another table. */
    private const LABEL_COLS = ['name', 'title', 'label', 'code', 'ent_name', 'module_name', 'reference_name', 'account_type_name', 'description'];

    private static array $colCache = [];

    public static function columns(string $table): array
    {
        return self::$colCache[$table] ??= (Schema::hasTable($table) ? Schema::getColumnListing($table) : []);
    }

    public static function hasColumn(string $table, string $col): bool
    {
        return in_array($col, self::columns($table), true);
    }

    /** All fields of one form, in section / field order. */
    private static ?array $all = null;

    public static function fields(string $formKey): array
    {
        if (! app()->runningUnitTests()) { $all = self::all(); if ($all !== null) return $all[$formKey] ?? []; }
        return Cache::store('array')->rememberForever("reg:$formKey", fn () => DB::table('sys_registry')
            ->where('form_key', $formKey)->orderBy('section_no')->orderBy('field_no')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
    }

    /** Live 26-11 'slow': the whole registry read once (one query) and kept in the file cache until it changes – a list screen asked the registry of every form (500+ queries). */
    private static function all(): ?array
    {
        if (self::$all !== null) return self::$all;
        try {
            $v = (string) ((array) (DB::select('CHECKSUM TABLE sys_registry')[0] ?? []))['Checksum'] ?? '';      // changes with any edit of any field row
            $c = Cache::store('file')->get('reg:all');
            if (! is_array($c) || ($c['v'] ?? null) !== $v) {
                $data = []; foreach (DB::table('sys_registry')->orderBy('form_key')->orderBy('section_no')->orderBy('field_no')->orderBy('id')->get() as $r) $data[$r->form_key][] = (array) $r;
                $c = ['v' => $v, 'data' => $data]; Cache::store('file')->put('reg:all', $c, 86400);
            }
            return self::$all = $c['data'];
        } catch (\Throwable $e) { report($e); return null; }
    }

    public static function exists(string $formKey): bool
    {
        return count(self::fields($formKey)) > 0;
    }

    /** The table a form saves to: the table most of its fields live in. "t_sales#MANUAL" style variants point at the same table. */
    public static function table(string $formKey): ?string
    {
        $count = [];
        foreach (self::fields($formKey) as $f) {
            $t = self::baseTable($f['table_name']);
            if ($t) $count[$t] = ($count[$t] ?? 0) + 1;
        }
        arsort($count);
        return array_key_first($count);
    }

    public static function baseTable(?string $t): ?string
    {
        return $t ? explode('#', $t)[0] : null;
    }

    /** Primary key column: old tables use `id`, the menu uses `id_module`. */
    public static function pk(string $table): string
    {
        return self::hasColumn($table, 'id') ? 'id' : (self::hasColumn($table, 'id_' . preg_replace('/^(sidebar_|t_|cat_)/', '', rtrim($table, 's'))) ? 'id_' . preg_replace('/^(sidebar_|t_|cat_)/', '', rtrim($table, 's')) : self::columns($table)[0]);
    }

    /** The one way a record is named everywhere: a hand-made label, else its face worked out by itself (RecordFace), else null (= its label column). */
    public static function labelExpr(string $table): ?string { if (isset(self::LABELS[$table])) return self::LABELS[$table]; $f = RecordService::formOfTable($table); return RecordFace::expr($table, ! $f || RecordFace::moneyFor($f, $table, \Illuminate\Support\Facades\Auth::user())); }      /* a face never shows money the person may not see */

    public static function labelColumn(string $table): ?string
    {
        $cols = self::columns($table);
        foreach (self::LABEL_COLS as $c) if (in_array($c, $cols, true)) return $c;
        if (str_starts_with($table, 'cat_')) foreach ($cols as $c) if (str_ends_with($c, '_name')) return $c;      // owner 04-12 17:43: a central list by its name before its code – the country list showed "44" (its dialling code) as the nationality; records keep their number / code
        foreach ($cols as $c) if (str_ends_with($c, '_name') || str_ends_with($c, '_code') || str_ends_with($c, '_no')) return $c;
        if (str_starts_with($table, 'cat_')) {      // 8.2b: a central list is never known by a bare company number
            foreach (['_short', '_descr', '_value', '_ref', 'descr'] as $end) foreach ($cols as $c) if (str_ends_with($c, $end) && ! str_starts_with($c, 'fk_')) return $c;
            foreach ($cols as $c) if ($c !== 'id' && ! str_starts_with($c, 'fk_') && ! str_starts_with($c, 'f_') && ! str_starts_with($c, 'd_') && ! in_array($c, ['created_at', 'updated_at', 'created_by', 'updated_by'], true)) return $c;
        }
        return $cols[1] ?? ($cols[0] ?? null);
    }

    /** Form definition sent to the screen: sections, fields, which are quick, required, defaults. */
    public static function definition(string $formKey, ?string $role = null): array
    {
        $fields = self::fields($formKey);
        if (! $fields) abort(404, "Unknown form $formKey");
        $table = self::table($formKey); $extraReq = FormRules::required($formKey);
        $sections = [];
        foreach ($fields as $f) {
            if (! self::visible($f, $role)) continue;
            $sections[$f['section_no']] ??= ['no' => $f['section_no'], 'title' => $f['section'] ?: 'Details', 'fields' => []];
            $stored = $f['column_name'] && self::baseTable($f['table_name']) === $table && self::hasColumn($table, $f['column_name']);
            $rolesEngine = $table === 't_account' && in_array($f['field_name'], PersonRoles::KEYS, true);
            $engine = $rolesEngine || ($table === 't_account' && PersonChildren::handles((string) $f['field_name']));      // 8.2b: e-mail, mobile, address, ID, bank, job, companies, shops… are written to the person's own tables (typed here, never made required by it)      // deep audit 04-12: kept by its own engine (a person's roles) – typed here though it lives in another table
            $dead = ! $stored && ! $engine && ! (bool) $f['readonly'] && ! in_array(explode(':', (string) $f['default_rule'])[0], ['calc', 'linked', 'rule', 'history', 'copy', 'numbering'], true);      // a box of another table that nothing fills: never shown empty on a new record
            $sections[$f['section_no']]['fields'][] = [
                'name' => $f['field_name'], 'col' => $f['column_name'], 'label' => $f['label'], 'type' => $f['type'], 'source' => $f['source'],
                'required' => ((bool) $f['required'] || in_array($f['field_name'], $extraReq, true)) && ! str_starts_with((string) $f['default_rule'], 'numbering:') && ($stored || $rolesEngine),      /* a box that cannot be typed here is never asked for (deep audit 04-12) */ 'quick' => (bool) $f['in_quick'] || ($stored && $f['column_name'] && $f['column_name'] === self::labelColumn($table)),      /* 8.2b: the name box of a list is always in Quick – "+ Add country" showed only Active */ 'dead' => $dead, 'readonly' => (bool) $f['readonly'] || (! $stored && ! $engine) || Perm::fieldMode(\Illuminate\Support\Facades\Auth::user(), $formKey, (string) $f['field_name']) === 'READONLY',
                'stored' => $stored, 'help' => $f['help'], 'step' => $f['step'], 'min' => $f['min'], 'max' => $f['max'],
                'cascades_from' => $f['cascades_from'], 'show_if' => $f['show_if'], 'required_if' => $f['required_if'],
                'add_form' => ($way = FormAssist::addWay($f))['form'] ?? null, 'add_inline' => ! empty($way['inline']), 'secret' => (bool) $f['secret'], 'auto_correct' => $f['auto_correct'],
                'default_why' => self::defaultWhy($f),
                'has_options' => in_array($f['type'], ['select', 'multiselect'], true),
                'suggest' => FieldSuggest::listOf($f) ? FieldSuggest::values($f, $table) : null,      /* owner 10-12: a text box that is a choice – pick or type, from the central list */
                'carrier_dd' => FormAssist::sourceTable($f) === 't_carrier_pkg_svc',      /* R-D-65: default of the first offered group for a new row, "(current: x)" for a saved value that is no longer offered */
                'numbered' => str_starts_with((string) $f['default_rule'], 'numbering:'),
                'add_preset' => str_starts_with((string) $f['source'], 'ref:') ? ['fk_reference_id' => DB::table('cat_references')->where('ref_code', substr($f['source'], 4))->value('id')] : (DirectorPickers::addPreset($formKey, (string) $f['field_name']) ?? FormStandard::partyPreset((string) $f['source']) ?? FormStandard::sourcePreset((string) $f['source'])),
                'placeholder' => DirectorPickers::placeholder($formKey, (string) $f['field_name']), 'person_field' => DirectorPickers::personField($formKey, (string) $f['field_name']),
            ];
        }
        ksort($sections);
        /* owner 09-12 21:17: Quick must hold what makes the thing work – its name box always, and never fewer than 5 boxes (the first ones that can be typed) */
        $named = false; $nq = 0;
        foreach ($sections as &$sec) foreach ($sec['fields'] as &$x) { if (! $named && $x['stored'] && $x['type'] === 'text' && preg_match('/(^|_)name(_|$)/', (string) $x['col']) && ! str_contains((string) $x['col'], 'user')) { $x['quick'] = true; $named = true; } if ($x['quick'] || $x['required']) $nq++; }
        unset($sec, $x);
        if ($nq < 5) foreach ($sections as &$sec) foreach ($sec['fields'] as &$x) { if ($nq >= 5) break 2; if (! $x['quick'] && ! $x['required'] && $x['stored'] && ! $x['dead'] && ! in_array($x['type'], ['check', 'file', 'textarea'], true) && ! $x['numbered']) { $x['quick'] = true; $nq++; } }
        unset($sec, $x);
        return ['form_key' => $formKey, 'title' => $fields[0]['form_title'], 'kind' => $fields[0]['form_kind'], 'table' => $table, 'sections' => array_values($sections),
            'lookalike' => FormAssist::lookalikeFields($formKey), 'live' => FormRules::liveFields($formKey), 'live_typing' => FormRules::liveTyping($formKey), 'calc' => FormRules::calcFields($formKey), 'after_save' => FormAssist::afterSave($formKey), 'workflow' => WorkflowContext::stepOf((string) $table)];
    }

    public static function labelOf(string $formKey, string $col): ?string { foreach (self::fields($formKey) as $f) if ($f['column_name'] === $col || $f['field_name'] === $col) return $f['label']; return null; }

    public static function visible(array $f, ?string $role): bool
    {
        $mode = Perm::fieldMode(\Illuminate\Support\Facades\Auth::user(), (string) ($f['form_key'] ?? ''), (string) ($f['field_name'] ?? ''));
        if ($mode === 'HIDDEN') return false;
        if ($mode === 'EDIT' || $mode === 'READONLY') return true;
        $v = $f['visible_to'] ?: 'all';
        if ($v === 'all' || $role === null || $role === 'OWNER') return true;
        if ($v === 'OWNER_HR') { $u = \Illuminate\Support\Facades\Auth::user(); return $u ? Perm::has($u, 'people.personal_data') : false; }      // D7 / M37 personal data: Owner and the HR right only
        return in_array($role, explode('_', $v), true) || in_array($role, array_map('trim', explode(',', $v)), true);
    }

    /** Dropdown options of one field: [value, label] pairs. $q narrows by text, $ent keeps to the company. */
    /**
     * A central list (sys_field_options) that has no values yet takes them from the fields of the register that use it (options_full) – the
     * values were in the register, but on a database where the register came in after the list step they never reached the list (live 26-11).
     * Returns how many values were added.
     */
    public static function fillList(string $code): int
    {
        if ($code === '' || DB::table('sys_field_options')->where('list_code', $code)->exists()) return 0;
        $n = 0; $seen = [];
        foreach (DB::table('sys_registry')->where('source', 'list:' . $code)->whereNotNull('options_full')->where('options_full', '<>', '')->pluck('options_full') as $raw)
            foreach (json_decode((string) $raw, true) ?: [] as $o) { $v = (string) (is_array($o) ? ($o[0] ?? '') : $o); if ($v === '' || isset($seen[$v])) continue; $seen[$v] = 1;
                DB::table('sys_field_options')->insert(['list_code' => $code, 'value' => mb_substr($v, 0, 120), 'label' => mb_substr((string) (is_array($o) ? ($o[1] ?? $v) : $v), 0, 120), 'sort' => (++$n) * 10, 'f_active' => 1]); }
        return $n;
    }

    public static function options(array $f, ?int $ent = null, ?string $q = null, int $limit = 200): array
    {
        $o = self::optionsRaw($f, $ent, $q, $limit);
        /* owner 10-12 03:07: in every "approved by" dropdown the approvers come first – every Owner login (Mo Sheikh, Ahmad Sheikh, a new one by himself), then the rest; a login without a real name stays out */
        if (preg_match('/^approv/i', (string) ($f['field_name'] ?? $f['column_name'] ?? '')) && str_starts_with((string) $f['source'], 'table:t_users')) {
            $owners = DB::table('t_users')->where('f_active', 1)->where('role_code', 'OWNER')->pluck('id')->map(fn ($x) => (string) $x)->all();
            $o = array_values(array_filter($o, fn ($x) => ! preg_match('/^\d+$/', trim((string) $x[1]))));
            usort($o, fn ($a, $b) => (int) ! in_array((string) $a[0], $owners, true) <=> (int) ! in_array((string) $b[0], $owners, true));
        }
        return $o;
    }

    private static function optionsRaw(array $f, ?int $ent = null, ?string $q = null, int $limit = 200): array
    {
        $src = (string) $f['source'];
        [$kind, $arg] = array_pad(explode(':', $src, 2), 2, '');
        if ($kind === 'inline' || ($src === '' && $f['options_full'])) {
            $o = json_decode((string) $f['options_full'], true) ?: [];
            return array_values(array_map(fn ($x) => is_array($x) ? [(string) $x[0], (string) ($x[1] ?? $x[0])] : [(string) $x, (string) $x], $o));
        }
        if ($kind === 'list') {
            if (! DB::table('sys_field_options')->where('list_code', $arg)->exists()) self::fillList($arg);      // owner 26-11 22:52: an empty central list fills itself from the register
            $code3 = Schema::hasColumn('sys_field_options', 'short_code'); if ($code3 && DB::table('sys_field_options')->where('list_code', $arg)->whereNull('short_code')->exists()) RefCodes::fill($arg);      // Phase 13.7 every value carries its system code
            return DB::table('sys_field_options')->where('list_code', $arg)->where('f_active', 1)->orderBy('sort')->orderBy('label')
                ->get($code3 ? ['value', 'label', 'short_code'] : ['value', 'label'])->map(fn ($r) => [$r->value, $r->label, '', (string) ($r->short_code ?? '')])->all();
        }
        if ($kind === 'ref') {
            $code3 = Schema::hasColumn('reference_items', 'short_code'); if ($code3 && DB::table('reference_items as i')->join('cat_references as r', 'r.id', '=', 'i.fk_reference_id')->where('r.ref_code', $arg)->whereNull('i.short_code')->exists()) RefCodes::fill(null, (int) DB::table('cat_references')->where('ref_code', $arg)->value('id'));
            return DB::table('reference_items as i')->join('cat_references as r', 'r.id', '=', 'i.fk_reference_id')->where('r.ref_code', $arg)->where('i.f_active', 1)
                ->when($q, fn ($x) => $x->where(fn ($w) => $w->where('i.reference_name', 'like', "%$q%")->when($code3, fn ($w) => $w->orWhere('i.short_code', $q))))->orderBy('i.sort_no')->orderBy('i.reference_name')->limit($limit)
                ->get($code3 ? ['i.id', 'i.reference_name', 'i.short_code'] : ['i.id', 'i.reference_name'])->map(fn ($r) => [(string) $r->id, $r->reference_name, '', (string) ($r->short_code ?? '')])->all();
        }
        if ($kind === 'party') {      // R-C-42: active people with the active role(s), sorted by first name; while nobody carries the role yet (before the roles are filled in) every person is offered
            $roles = str_starts_with($arg, '@') ? Choices::list(substr($arg, 1), $ent) : array_values(array_filter(array_map('trim', explode(',', strtoupper($arg)))));      // party:@CHOICE = the roles of a Settings › Choices multiple choice
            if (in_array('VA', $roles, true) || in_array('SELLER', $roles, true)) $roles = array_values(array_unique(array_merge($roles, ['VA', 'SELLER'])));
            $with = $roles ? DB::table('t_account_in_types as i')->join('cat_account_types as t', 't.id', '=', 'i.fk_id_account_type')->where('i.f_active', 1)->where('t.f_active', 1)->whereIn(DB::raw('UPPER(t.role_code)'), $roles)->distinct()->pluck('i.fk_id_account')->all() : [];
            if ($roles) $with = array_values(array_unique(array_merge($with, DB::table('t_users')->where('f_active', 1)->whereIn(DB::raw('UPPER(role_code)'), $roles)->where('fk_id_account', '>', 0)->pluck('fk_id_account')->map(fn ($x) => (int) $x)->all())));      /* owner 10-12: whoever has a login of the role is that role – both Owners appear wherever an Owner is chosen, a new one by himself */
            return self::tableOptions('t_account', $ent, $q, $limit, false, $with ?: null);
        }
        if ($kind === 'buyer') {      // R-C-31 buyer marketplace accounts (side Buyer): "marketplace · person · login"
            return DB::table('t_account_marketplaces as m')->join('t_account as a', 'a.id', '=', 'm.fk_id_account')->leftJoin('cat_marketplaces as c', 'c.id', '=', 'm.fk_id_marketplace')
                ->where('m.market_place_type', 'Buyer')->where(fn ($w) => $w->whereNull('m.f_active')->orWhere('m.f_active', 1))
                ->when($ent, fn ($x) => $x->where(fn ($w) => $w->where('a.fk_id_ent', $ent)->orWhere('a.fk_id_ent', 0)))->orderBy('c.marketplace_short')->orderBy('a.first_name')->limit($limit)
                ->get(['m.id', 'c.marketplace_short', 'a.first_name', 'a.sur_name', 'm.web_user_login_id'])
                ->map(fn ($r) => [(string) $r->id, implode(' · ', array_filter([$r->marketplace_short ?: 'Marketplace', trim($r->first_name . ' ' . $r->sur_name), $r->web_user_login_id]))])
                ->filter(fn ($o) => $q === null || $q === '' || mb_stripos($o[1], $q) !== false)->values()->all();
        }
        if ($kind === 'table' || $kind === 'own') {
            $w = []; if (str_contains($arg, '?')) { parse_str(explode('?', $arg, 2)[1], $w); unset($w['login']); }      // table:x?col=value narrows the list (form standard)
            return self::tableOptions(explode('?', $arg)[0], $ent, $q, $limit, str_contains($arg, 'login=1'), null, $w);
        }
        return [];
    }

    /** Form standard (owner 21 Nov 2026): a long list shows in groups – the group of each row (SQL on alias t). */
    public const GROUPS = [
        't_product_vendors' => "(SELECT g.product_type_name FROM cat_product_type g WHERE g.id = t.fk_id_product_type)",
        't_branches' => "(SELECT COALESCE(NULLIF(g.marketplace_short,''), g.marketplace_descr) FROM cat_marketplaces g WHERE g.id = t.fk_id_marketplace)",
        't_src_suppliers' => "(SELECT g.country_name FROM cat_country g WHERE g.id = t.fk_id_country)",
        'cat_banks' => "(SELECT g.country_name FROM cat_country g WHERE g.id = t.country_id)",
        'cat_inventory_locations' => 't.kind',
        't_account' => "(SELECT MIN(ct.account_type_name) FROM t_account_in_types i JOIN cat_account_types ct ON ct.id = i.fk_id_account_type WHERE i.fk_id_account = t.id AND i.f_active = 1)",
        't_src_cycles' => 't.status', 't_src_po' => 't.status',
    ];
    /** Label of a row where the plain label column is not enough. */
    public const LABELS = [
        // recheck 05-12: lists whose plain label column was a number (the bank list showed its Company as "1" – the person's company link)
        't_account_company_houses' => "COALESCE((SELECT CONCAT_WS(' · ', NULLIF(h.company_name,''), NULLIF(h.registration_no,'')) FROM cat_company_house h WHERE h.id = t.fk_company_house_id), CONCAT('Company link ', t.id))",
        't_account_photo_ids' => "CONCAT_WS(' · ', (SELECT COALESCE(NULLIF(r.reference_heading,''), r.ref_code) FROM cat_references r WHERE r.id = t.fk_photo_id), IF(t.photo_expiry_date IS NULL, NULL, CONCAT('to ', t.photo_expiry_date)))",
        't_inv_periods' => "CONCAT_WS(' · ', (SELECT b.shop_name FROM t_branches b WHERE b.id = t.fk_id_branch), CONCAT(t.d_from, ' – ', t.d_to), t.status)",
        't_src_po_lines' => "CONCAT_WS(' · ', (SELECT COALESCE(NULLIF(p.po_number,''), p.po_code) FROM t_src_po p WHERE p.id = t.fk_id_po), NULLIF(t.sku,''), CONCAT(t.qty_ordered + 0, ' pcs'))",
        't_inv_profit_splits' => "CONCAT_WS(' · ', (SELECT b.shop_name FROM t_branches b WHERE b.id = t.fk_id_branch), CONCAT('from ', t.d_effective_from))",
        'tax_periods' => "CONCAT_WS(' · ', (SELECT h.company_name FROM cat_company_house h WHERE h.id = t.fk_company_house), NULLIF(t.period_label,''))",
        'fin_capital_calls' => "CONCAT_WS(' · ', CONCAT('Capital call ', t.id), t.amount_requested + 0, t.status)",
        'fin_statements' => "CONCAT_WS(' · ', (SELECT TRIM(CONCAT_WS(' ', a.first_name, a.sur_name)) FROM t_account a WHERE a.id = t.investor_id), CONCAT('statement v', t.version))",
        'fin_periods' => "CONCAT_WS(' · ', (SELECT b.shop_name FROM t_branches b WHERE b.id = t.branch_id), CONCAT(t.period_start, ' – ', t.period_end), t.status)",
        't_product_listings' => "CONCAT_WS(' · ', (SELECT COALESCE(NULLIF(b.shop_name,''), b.iso_branch) FROM t_branches b WHERE b.id = t.fk_id_branch), COALESCE(NULLIF(t.marketplace_sku,''), NULLIF(t.asin,''), NULLIF(t.item_id,'')), NULLIF(LEFT(t.listing_title, 40),''))",
        'product_packaging' => "CONCAT_WS(' · ', (SELECT p.SKU_VENDOR FROM t_product_vendors p WHERE p.id = t.fk_id_product), CONCAT(t.pack_qty + 0, ' per pack'), NULLIF(t.box_type,''))",
        'cat_inventory_locations' => "CONCAT(CONCAT_WS(' › ', (SELECT s.location_name FROM cat_inventory_locations s WHERE s.id = t.fk_id_site AND s.id <> t.id), (SELECT z.location_name FROM cat_inventory_locations z WHERE z.id = t.fk_id_parent AND z.kind = 'ZONE'), t.location_name), CASE WHEN COALESCE(t.bin_type, '') <> '' THEN CONCAT(' (', UPPER(LEFT(REPLACE(t.bin_type, '_', ' '), 1)), LOWER(SUBSTRING(REPLACE(t.bin_type, '_', ' '), 2)), ')') ELSE '' END)",      /* R-H-2 path label WH1 › W3 › W3-B-2 (Shelf) */
        't_product_vendors' => "CONCAT_WS(' · ', NULLIF(t.SKU_VENDOR,''), NULLIF(t.product_name_vendor,''))", 'cat_banks' => "COALESCE(NULLIF(t.bank_name,''), t.bank_short_name)",
        't_src_suppliers' => "CONCAT_WS(' · ', NULLIF(t.supplier_name,''), NULLIF(t.supplier_code,''))",
        't_branches' => "CONCAT_WS(' · ', NULLIF(t.iso_branch,''), NULLIF(t.shop_name,''))",
        'cat_marketplaces' => "CONCAT_WS(' · ', NULLIF(t.marketplace_short,''), NULLIF(t.iso_code,''))",      // 8.2b: "eBay · UK", not its country code alone
        'cat_brand_registrations' => "CONCAT_WS(' · ', (SELECT b.brand_name FROM cat_brands b WHERE b.id = t.fk_id_brand), (SELECT m.marketplace_short FROM cat_marketplaces m WHERE m.id = t.fk_id_marketplace), NULLIF(t.reg_ref,''))",
        'cat_incoterm' => "CONCAT_WS(' · ', NULLIF(t.incoterm_code,''), NULLIF(t.incoterm_name,''))",
        'cat_currency' => "CONCAT_WS(' · ', NULLIF(t.currency_code,''), NULLIF(t.currency_name,''))",      // 8.2b: "GBP · Pound sterling"
        'cat_country' => "CONCAT(t.country_name, IF(COALESCE(t.iso_code,'') <> '', CONCAT(' (', t.iso_code, ')'), ''))",      // 8.2b: "United Kingdom (GB)" – found by name or ISO code, never shown as its dialling code
        'cat_references' => "COALESCE(NULLIF(t.reference_heading,''), t.ref_code)",      // a central list is known by its heading (was its description – mostly empty, so lists showed its number)
        't_account' => "TRIM(CONCAT_WS(' ', NULLIF(t.first_name,''), NULLIF(t.sur_name,'')))",      // record titles only – the people dropdown has its own rule above
        'fin_investor_agreements' => "CONCAT_WS(' · ', (SELECT TRIM(CONCAT_WS(' ', NULLIF(a.first_name,''), NULLIF(a.sur_name,''))) FROM t_account a WHERE a.id = t.investor_id), t.scope, CONCAT(TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM t.profit_share_pct)), ' %'))"];      // deep audit 04-12: a supplier is chosen by its name – the code alone said nothing

    private static function tableOptions(string $table, ?int $ent, ?string $q, int $limit, bool $loginOnly = false, ?array $onlyIds = null, array $where = []): array
    {
        if (! Schema::hasTable($table)) return [];
        $pk = self::pk($table);
        if ($table === 't_account') {
            $mid = self::hasColumn($table, 'middle_name') ? "NULLIF(middle_name,''), " : '';      // label first + middle + surname (R-F_SETUP-38)
            $label = DB::raw("TRIM(CONCAT_WS(' ', NULLIF(first_name,''), {$mid}NULLIF(sur_name,''))) as lbl");
            $x = DB::table($table . ' as t')->select('t.' . $pk . ' as id', $label);
            if ($q) $x->whereRaw("CONCAT_WS(' ', first_name, " . ($mid ? 'middle_name, ' : '') . "sur_name) like ?", ["%$q%"]);
            if ($loginOnly) $x->where('f_login', 1);
            $x->where(fn ($w) => $w->whereNull('record_status')->orWhere('record_status', '<>', 'DRAFT'));      // a draft person never appears in pickers of other forms (R-C-20)
            if ($onlyIds !== null) $x->whereIn($pk, $onlyIds);
            $x->orderBy('first_name')->orderBy('sur_name');
        } else {
            $lc = self::labelColumn($table);
            $alt = $table === 't_src_po' && $lc === 'po_code' ? 'po_number' : null;      // a PO saved without its auto code is shown by its PO number, never as a bare id
            $face = ! isset(self::LABELS[$table]) ? RecordFace::expr($table) : null;      /* owner 10-12: papers (shipments, POs, invoices, payments) are shown by their face, not a bare number */
            $expr = self::LABELS[$table] ?? $face ?? ($alt ? "COALESCE(NULLIF(t.$lc, ''), t.$alt)" : "t.$lc");
            $x = DB::table($table . ' as t')->select('t.' . $pk . ' as id', DB::raw("$expr as lbl"));
            if ($q && $face) foreach (array_filter(preg_split('/\s+/', trim($q))) as $word) $x->whereRaw("REPLACE($expr, ',', '') like ?", ['%' . str_replace(',', '', $word) . '%']);      /* a paper: every word, any order; 9193 finds 9,193.00 */
            elseif ($q) $x->where(function ($w) use ($expr, $q, $table, $ent) { $w->whereRaw("$expr like ?", ["%$q%"]); if ($table === ProductScope::TABLE) ProductFind::orListing($w, 't.id', $ent, $q, 't'); });      // owner 03-12: a product is found by ASIN / FNSKU / marketplace SKU / EAN too
            if ($table === 'cat_currency') $x->orderByRaw("FIELD(t.currency_code, 'BDT', 'INR', 'GBP', 'PKR') DESC");      // owner 17-12 14:35: Pakistani rupee and pound first, then Indian rupee and taka
            if ($table === 'cat_country' && self::hasColumn($table, 'f_order')) { $x->orderByRaw('COALESCE(t.f_order, 2)'); if (self::hasColumn($table, 'f_active')) $x->where('t.f_active', 1); }      // R-F_SETUP-40 pinned countries first, active only, everywhere
            if ($face) $x->orderByDesc('t.' . $pk); else $x->orderByRaw($expr);      /* papers: the newest first */
            if ($table === ProductScope::TABLE) { ProductScope::apply($x, \Illuminate\Support\Facades\Auth::user(), 't');      // R-D-21: product dropdowns too
                $x->addSelect(DB::raw("(SELECT MIN(pl.asin) FROM t_product_listings pl WHERE pl.fk_id_product = t.id AND pl.f_active = 1 AND pl.asin <> '') as x_asin")); }      // owner 03-12: the ASIN beside the SKU
        }
        if (isset(self::GROUPS[$table])) $x->addSelect(DB::raw(self::GROUPS[$table] . ' as grp'));
        foreach ($where as $c => $v) if (is_string($c) && self::hasColumn($table, $c)) $x->where('t.' . $c, $v);
        if ($table === 't_enterprise') { $u = \Illuminate\Support\Facades\Auth::user(); if ($u && ($u->role_code ?? '') !== 'OWNER') $x->where('t.id', (int) ($u->fk_id_ent ?: $ent)); }      // deep audit 04-12: the "Company" of a record is the workspace – a person is offered only the one(s) he works in
        if ($table === 'fin_bank_accounts' && $ent) $x->where('t.company_id', $ent);      // R-FIN-5 bank accounts of the company only
        if ($table === 'cat_company_house' && ! array_key_exists('f_external', $where) && self::hasColumn($table, 'f_external')) $x->where(fn ($w) => $w->whereNull('t.f_external')->orWhere('t.f_external', 0));      // R-C-13 a supplier company (made from a contact) never shows in the own-company pickers
        if ($ent && self::hasColumn($table, 'fk_id_ent')) $x->where(fn ($w) => $w->where('t.fk_id_ent', $ent)->orWhere('t.fk_id_ent', 0)->orWhereNull('t.fk_id_ent'));
        if (self::hasColumn($table, 'f_active')) $x->where('t.f_active', 1);
        return $x->limit($limit)->get()->map(function ($r) { if (! empty($r->x_asin)) $r->lbl = $r->lbl . ' · ' . $r->x_asin; return $r; })->map(fn ($r) => isset(self::GROUPS[$table]) ? [(string) $r->id, (string) ($r->lbl ?? $r->id), (string) ($r->grp ?? '') ?: 'Other'] : [(string) $r->id, (string) ($r->lbl ?? $r->id)])->all();
    }

    /** Why a new record already has a value in this field – shown as the "default" tag. Null = no default. */
    public static function defaultWhy(array $f): ?string
    {
        [$k, $a] = array_pad(explode(':', (string) $f['default_rule'], 2), 2, '');
        return match ($k) {
            'const' => 'the usual value', 'today' => 'today', 'session.company' => 'the company you are working in', 'session.user' => 'you',
            'setting' => 'from the setting ' . $a, default => null,
        };
    }

    /** The legal company marked "main" of a workspace (null when none is marked). */
    public static function mainCompany(int $ent): ?int
    {
        if (! $ent || ! self::hasColumn('cat_company_house', 'f_tenant_main')) return null;
        $own = fn () => DB::table('cat_company_house')->where('fk_id_ent', $ent)->where('f_active', 1)->where(fn ($w) => $w->whereNull('f_external')->orWhere('f_external', 0));
        $id = $own()->where('f_tenant_main', 1)->value('id');
        if (! $id && $own()->count() === 1) $id = $own()->value('id');      // the only company there is
        return $id ? (int) $id : null;
    }

    /** Default value of a field for a new record (registry column default_rule). */
    public static function defaultValue(array $f, array $ctx): mixed
    {
        $rule = (string) $f['default_rule'];
        if ($rule === '') return null;
        [$k, $a] = array_pad(explode(':', $rule, 2), 2, '');
        return match ($k) {
            'const' => $a === 'ZERO' ? 0 : $a,
            'today' => date('Y-m-d'),
            'session.company' => ($f['source'] ?? '') === 'table:cat_company_house' ? self::mainCompany((int) ($ctx['ent'] ?? 0)) : ($ctx['ent'] ?? null),      // deep audit 04-12: a legal-company box gets the workspace's main legal company, never the workspace number
            'session.user' => $ctx['user'] ?? null,
            'setting' => Settings::get($a, $ctx['ent'] ?? null),
            'rule' => $a === 'R-C-4' ? AccountCode::suggest((int) ($ctx['ent'] ?? Context::ent()), in_array($f['form_key'] ?? '', AccountCode::EXTERNAL_FORMS, true)) : null,      // account code suggestion
            default => null,   // rule: / calc: / linked: / history: / numbering: are filled by the module engines
        };
    }

    public static function forget(): void
    {
        self::$all = null; try { Cache::store('file')->forget('reg:all'); } catch (\Throwable $e) {}
        Cache::store('array')->flush();
        self::$colCache = [];
    }
}
