<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Generic list / read / save for every registry form. One code path, so every form gets the same
 * company filter, validation, auto-correct, defaults, history and event.
 */
class RecordService
{
    /** Columns never shown or saved through the generic path. */
    private const BLOCKED = ['pass', 'password_hash', 'remember_token', 'totp_secret'];

    public static function list(string $formKey, array $p = []): array
    {
        $table = Registry::table($formKey) ?? abort(404, "Form $formKey has no table.");
        $pk = Registry::pk($table);
        $fields = self::storedFields($formKey, $table);
        $allCols = array_slice(array_values(array_unique(array_map(fn ($f) => $f['column_name'], $fields))), 0, 80);
        // the user's own choice of columns (a saved view keeps it); without one the first 12 show
        $want = array_values(array_intersect(is_array($p['cols'] ?? null) ? $p['cols'] : array_filter(explode(',', (string) ($p['cols'] ?? ''))), $allCols));
        /* R-G_CORE-108: on a master form "Complete %" is one of the columns – in the default view it takes the last of the 12 places; in a person's own choice it shows when chosen */
        $dq = isset(DqScore::masterForms()[$formKey]); $asked = is_array($p['cols'] ?? null) ? $p['cols'] : array_filter(explode(',', (string) ($p['cols'] ?? '')));
        $max = (int) ($p['max_cols'] ?? 12); $dqShow = $dq && ($want ? in_array('dq_score', $asked, true) : true);
        $cols = $want ?: array_slice($allCols, 0, $dqShow ? max(1, $max - 1) : $max);
        $q = DB::table($table);
        self::scope($q, $table);
        if (! empty($p['q'])) {
            $text = array_filter($fields, fn ($f) => in_array($f['type'], ['text', 'textarea', 'email', 'phone', 'link'], true));
            // the same search as the top box: every typed word must be somewhere in the row, in any order; synonyms count
            $ws = array_slice(preg_split('/\s+/u', trim((string) $p['q']), -1, PREG_SPLIT_NO_EMPTY), 0, 8); [$alts] = Finder::synonyms((string) $p['q'], array_map('mb_strtolower', $ws));
            foreach ($ws as $word) $q->where(function ($w) use ($text, $word, $alts) {
                foreach ($text as $f) { $w->orWhere($f['column_name'], 'like', '%' . $word . '%'); foreach ($alts[mb_strtolower($word)] ?? [] as $alt) $w->orWhere($f['column_name'], 'like', '%' . $alt . '%'); }
            });
        }
        ScreenFilters::applyRelated($formKey, $q, $table, $p);      /* brand / supplier / owner / stock / price / date of a listing … */
        self::narrow($q, $table, $fields, $p);
        $where = ListFilter::clean($p['where'] ?? null, self::byCol($fields));
        $total = (clone $q)->count();
        // totals row: every number / money column that shows, over ALL filtered rows (not only this page)
        $sumCols = array_values(array_filter($cols, fn ($c) => in_array(self::fieldByCol($fields, $c)['type'], ['number', 'money'], true) && ! str_starts_with($c, 'fk_') && ! str_ends_with($c, '_id')));
        $totals = [];
        if ($sumCols && $total && empty($p['no_totals'])) { $t = (array) (clone $q)->selectRaw(implode(', ', array_map(fn ($c) => "SUM(`$c`) as `$c`", $sumCols)))->first(); foreach ($sumCols as $c) $totals[$c] = round((float) ($t[$c] ?? 0), 2); }
        $askedSort = (string) ($p['sort'] ?? ''); $def = self::defaultSort($table, $fields);
        $sort = Registry::hasColumn($table, $askedSort) ? $askedSort : ($askedSort === 'dq_score' && $dq ? 'dq_score' : $def[0]);
        $per = max(1, min(250, (int) ($p['per_page'] ?? 100)));
        $page = max(1, (int) ($p['page'] ?? 1));
        /* R-G_CORE-108: a master form's list has the column "Complete %" (data-quality score of the record); it sorts like any column */
        $dir = $sort === $def[0] && $askedSort === '' ? $def[1] : (($p['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc');
        if ($sort === 'dq_score') $q->orderByRaw("(SELECT d.score_pct FROM sys_dq_scores d WHERE d.form_key = ? AND d.record_id = `$table`.`$pk` LIMIT 1) $dir", [$formKey])->orderBy($pk);
        else self::orderNatural($q, $table, $sort, $dir, self::fieldByCol($fields, $sort)['type'] ?? '', $pk);
        $coCol = Context::all() ? (Registry::hasColumn($table, 'fk_id_ent') ? 'fk_id_ent' : (Registry::hasColumn($table, 'company_id') ? 'company_id' : null)) : null;
        $byCo = [];      // R-G_CORE-102 a total per company + the grand total (the totals row)
        if ($coCol && $total) {
            $names = DB::table('t_enterprise')->pluck('ent_name', 'id');
            foreach ((clone $q)->groupBy("$table.$coCol")->selectRaw(implode(', ', array_merge(["`$table`.`$coCol` as co", 'COUNT(*) as n'], array_map(fn ($c) => "SUM(`$c`) as `$c`", empty($p['no_totals']) ? $sumCols : []))))->get() as $g) {
                $g = (array) $g; $byCo[] = ['company_id' => (int) $g['co'], 'company' => (int) $g['co'] ? ($names[(int) $g['co']] ?? 'Company ' . $g['co']) : 'Shared (every company)', 'figures' => ['rows' => (int) $g['n']] + array_map(fn ($v) => round((float) $v, 2), array_intersect_key($g, array_flip($sumCols)))];
            }
        }
        $coNote = null;
        if ($byCo && count(array_unique(array_map(fn ($c) => Fx::base($c['company_id'] ?: (int) Context::ent()), $byCo))) > 1) {      // another base currency: the grand total in the home base at today's rate
            $home = (int) Context::ent(); $miss = []; $totals = array_fill_keys(array_keys($totals), 0.0);
            foreach ($byCo as $c) { $f = AllCompanies::factor($c['company_id'] ?: $home, $home, date('Y-m-d')); if ($f === null) { $miss[] = $c['company']; continue; }
                foreach ($totals as $k => $v) $totals[$k] = round($v + ($c['figures'][$k] ?? 0) * $f, 2); }
            $coNote = $miss ? 'Rate missing for ' . implode(', ', $miss) . ' – its money is not in the total.' : 'Totals per company are in each company\'s own currency; the grand total is in ' . Fx::base($home) . '.';
        }
        $rows = $q->offset(($page - 1) * $per)->limit($per)->get(array_merge([$pk . ' as id'], $cols, $coCol ? ["$coCol as __co"] : []));
        if ($coCol) { $names ??= DB::table('t_enterprise')->pluck('ent_name', 'id'); $rows = $rows->map(function ($r) use ($names) { $r = (array) $r; $co = (int) $r['__co']; unset($r['__co']); return (object) (['company' => $co ? ($names[$co] ?? 'Company ' . $co) : 'Shared'] + $r); }); }
        $scores = $dqShow && $rows->count() ? DB::table('sys_dq_scores')->where('form_key', $formKey)->whereIn('record_id', $rows->pluck('id')->all())->pluck('score_pct', 'record_id') : collect();
        $labels = self::labels($fields, $rows);
        $col = fn ($c) => ['name' => $c, 'label' => self::fieldByCol($fields, $c)['label'], 'type' => self::fieldByCol($fields, $c)['type'], 'group' => ListFilter::group(self::fieldByCol($fields, $c)['type'])];
        $dqCol = ['name' => 'dq_score', 'label' => 'Complete %', 'type' => 'number', 'group' => 'number', 'computed' => true];
        $extra = self::extraColumns($table, $rows->pluck('id')->all());      // R-F_SETUP-37 a company list shows its directors (share %) and a link to its tax dashboard
        $out = [
            'form_key' => $formKey, 'title' => Registry::fields($formKey)[0]['form_title'], 'table' => $table, 'total' => $total, 'page' => $page, 'per_page' => $per, 'all_columns' => array_merge(array_map($col, $allCols), $dq ? [$dqCol] : []),
            'columns' => array_merge($coCol ? [['name' => 'company', 'label' => 'Company', 'type' => 'text', 'group' => 'text', 'computed' => true]] : [], array_map(fn ($c) => $c === 'dq_score' ? $dqCol : $col($c), $want && $dqShow ? array_values(array_filter($asked, fn ($c) => $c === 'dq_score' || in_array($c, $cols, true))) : array_merge($cols, $dqShow ? ['dq_score'] : []))) /* the person's own order */, 'totals' => $totals, 'where' => $where, 'where_text' => ListFilter::words($where, self::byCol($fields)),
            'sort' => $sort, 'dir' => $dir, 'sort_default' => $def, 'sort_label' => $sort === $pk ? 'newest first' : (collect($fields)->firstWhere('column_name', $sort)['label'] ?? ucfirst(str_replace(['account_', '_'], ['', ' '], strtolower($sort)))),      // 8.2g: what the list is ordered by (the "Sort by" box shows it)
            'locked' => SystemRows::locked($table, $rows->pluck('id')->all()),      /* R-F_SETUP-42 the lock in the list */
            'all_companies' => $coCol ? ['companies' => $byCo, 'base' => Fx::base((int) Context::ent()), 'rate_missing' => [], 'note' => $coNote] : null,
            'rows' => $rows->map(function ($r) use ($labels, $table, $dqShow, $scores) {
                $a = Vault::maskRow($table, (array) $r);
                if ($table === 't_account_banks' && isset($a['fk_id_account']) && ! PersonRules::mayPersonal(\Illuminate\Support\Facades\Auth::user()) && PersonRules::isStaff((int) $a['fk_id_account'])) foreach (PersonRules::STAFF_BANK as $sb) if (array_key_exists($sb, $a)) $a[$sb] = '(hidden)';      // D7
                foreach ($a as $k => $v) if (isset($labels[$k][(string) $v])) $a[$k . '__label'] = $labels[$k][(string) $v];
                if ($dqShow) $a['dq_score'] = isset($scores[$a['id']]) ? (int) $scores[$a['id']] : null;      /* empty until the nightly job has scored the record */
                return $a;
            })->all(),
        ];
        if ($extra) { array_splice($out['columns'], ! empty($extra['first']) ? 0 : min(2, count($out['columns'])), 0, $extra['columns']); foreach ($out['rows'] as &$row) $row += $extra['rows'][$row['id']] ?? []; unset($row); }
        /* owner 10-12 06:48: a paper (PO, shipment, payment, invoice …) is known in the LIST too, without opening it – the same face as its dropdown, first column */
        if (empty($p['no_face']) && $table !== 't_src_po' && ! in_array($table, PaperCards::TABLES, true) && ($fe = RecordFace::expr($table, RecordFace::moneyFor($formKey, $table, \Illuminate\Support\Facades\Auth::user())) ?? (in_array($table, ['cat_inventory_locations'], true) ? (Registry::LABELS[$table] ?? null) : null)) && $out['rows']) {      /* 15.11: a place is known by its path (site › zone › bin), not by bare numbers */
            try { $faces = DB::table($table . ' as t')->whereIn('t.' . $pk, array_column($out['rows'], 'id'))->selectRaw("t.$pk as id, $fe as f")->pluck('f', 'id'); } catch (\Throwable $e) { $faces = collect(); }
            if ($faces->filter()->isNotEmpty()) {
                foreach ($out['rows'] as &$row) $row['face'] = (string) ($faces[$row['id']] ?? ''); unset($row);
                array_splice($out['columns'], $coCol ? 1 : 0, 0, [['name' => 'face', 'label' => 'What it is', 'type' => 'text', 'group' => 'text', 'computed' => true]]);
            }
        }
        return $out;
    }

    /** 8.2g (owner 04-12 17:55 "order everywhere"): people, companies, shops, banks, suppliers, customers, products and every central list open A→Z / 0→9 by their code
     *  (else their name); what happens over time (orders, sales, payments, tasks) opens newest first. Either can be changed from the column heads or "Sort by". */
    public const CODE_COLS = ['account_code', 'company_code', 'supplier_code', 'customer_code', 'bank_code', 'shop_no', 'SKU_VENDOR', 'iso_code', 'code'];
    public static function defaultSort(string $table, array $fields): array
    {
        $pk = Registry::pk($table);
        $az = str_starts_with($table, 'cat_') || str_starts_with($table, 't_account') || in_array($table, ['t_branches', 't_src_suppliers', 'crm_customers', 't_product_vendors', 't_carrier_services', 'reference_items', 't_mobile_devices'], true);
        if (! $az) return [$pk, 'desc'];
        foreach (self::CODE_COLS as $c) if (Registry::hasColumn($table, $c)) return [$c, 'asc'];
        foreach (['first_name', 'display_name', 'company_name', 'shop_name', 'supplier_name', 'bank_name', 'country_name', 'brand_name'] as $c) if (Registry::hasColumn($table, $c)) return [$c, 'asc'];
        $lc = Registry::labelColumn($table); return $lc && Registry::hasColumn($table, $lc) ? [$lc, 'asc'] : [$pk, 'desc'];
    }

    /** A text column in natural order: empty last, then the letters before the number A→Z, the number as a number (001, 2, 010), then the whole text; the id keeps ties steady. */
    public static function orderNatural($q, string $table, string $col, string $dir, string $type, string $pk): void
    {
        $text = in_array($type, ['text', 'textarea', 'email', 'phone', 'link', ''], true) || in_array($col, self::CODE_COLS, true);
        if (! $text || $col === $pk) { $q->orderBy($col, $dir)->when($col !== $pk, fn ($x) => $x->orderBy($pk, $dir)); return; }
        $c = "`$table`.`$col`";
        $q->orderByRaw("($c IS NULL OR TRIM($c) = '')")->orderByRaw("LOWER(REGEXP_SUBSTR($c, '^[^0-9]*')) $dir")->orderByRaw("CAST(NULLIF(REGEXP_SUBSTR($c, '[0-9]+'), '') AS UNSIGNED) $dir")->orderByRaw("$c $dir")->orderBy($pk, $dir);
    }

    /** Columns worked out for a list (not stored): [columns, rows by id]. */
    private static function extraColumns(string $table, array $ids): ?array
    {
        if ($table === 't_src_po' && $ids) {      /* owner 10-12 07:15: where each PO is and how much is paid – worked out, never typed */
            $money = RecordFace::moneyFor('t_src_po', 't_src_po', \Illuminate\Support\Facades\Auth::user());
            $out = []; $st = PoStage::of($ids);
            foreach (PoStage::cards($ids, $money) as $id => $c) $out[$id] = ['po_card' => $c['order'], 'po_money' => $c['money'], 'po_chips' => $c['chips'], 'stage' => $st[$id][0] ?? null, 'paid_state' => $st[$id][1] ?? null];
            return ['columns' => array_values(array_filter([['name' => 'po_card', 'label' => 'Order', 'type' => 'pocard', 'group' => 'text', 'computed' => true], $money ? ['name' => 'po_money', 'label' => 'Total · Paid', 'type' => 'pomoney', 'group' => 'text', 'computed' => true] : null, ['name' => 'po_chips', 'label' => 'Status', 'type' => 'chips', 'group' => 'text', 'computed' => true]])), 'rows' => $out, 'first' => true];
        }
        if (in_array($table, PaperCards::TABLES, true) && $ids) {      /* owner 10-12 09:06: the same row card for shipments, supplier payments and cycles */
            $money = RecordFace::moneyFor(self::formOfTable($table) ?: $table, $table, \Illuminate\Support\Facades\Auth::user());
            $out = []; foreach (PaperCards::of($table, $ids, $money) as $id => $c) $out[$id] = ['po_card' => $c['card'], 'po_money' => $c['money'], 'po_chips' => $c['chips']];
            $label = PaperCards::LABEL[$table];
            return ['columns' => array_values(array_filter([['name' => 'po_card', 'label' => $label, 'type' => 'pocard', 'group' => 'text', 'computed' => true], $money && $table === 't_src_payments' ? ['name' => 'po_money', 'label' => 'Amount · PO paid', 'type' => 'pomoney', 'group' => 'text', 'computed' => true] : null, ['name' => 'po_chips', 'label' => 'Status', 'type' => 'chips', 'group' => 'text', 'computed' => true]])), 'rows' => $out, 'first' => true];
        }
        if ($table !== 'cat_company_house' || ! $ids) return null;
        $rows = DB::table('cat_company_house')->whereIn('id', $ids)->get(['id', 'fk_director_1', 'director_1_share', 'fk_director_2', 'director_2_share', 'fk_director_3', 'director_3_share']);
        $people = DB::table('t_account')->whereIn('id', $rows->flatMap(fn ($r) => [$r->fk_director_1, $r->fk_director_2, $r->fk_director_3])->filter()->unique()->all() ?: [0])->get(['id', DB::raw("TRIM(CONCAT_WS(' ', first_name, sur_name)) n")])->pluck('n', 'id');
        $tax = DB::table('tax_periods')->whereIn('fk_company_house', $ids)->where('f_active', 1)->groupBy('fk_company_house')->selectRaw('fk_company_house c, COUNT(*) n')->pluck('n', 'c');
        $out = [];
        foreach ($rows as $r) { $d = [];
            foreach ([1, 2, 3] as $i) if ($p = (int) $r->{"fk_director_$i"}) { $sh = $r->{"director_{$i}_share"}; $d[] = trim(($people[$p] ?? "#$p") . ($sh !== null && $sh !== '' ? ' ' . rtrim(rtrim(number_format((float) $sh, 2, '.', ''), '0'), '.') . '%' : '')); }
            $out[(int) $r->id] = ['directors' => implode(', ', $d) ?: null, 'tax' => '#/tax?company=' . $r->id, 'tax__text' => ($tax[$r->id] ?? 0) ? 'Tax dashboard (' . $tax[$r->id] . ')' : 'Tax dashboard'];
        }
        return ['columns' => [['name' => 'directors', 'label' => 'Directors (share %)', 'type' => 'text', 'group' => 'text', 'computed' => true], ['name' => 'tax', 'label' => 'Tax', 'type' => 'applink', 'group' => 'text', 'computed' => true]], 'rows' => $out];
    }

    private static function byCol(array $fields): array
    {
        $out = [];
        foreach ($fields as $f) $out[$f['column_name']] ??= $f;
        return $out;
    }

    /** Every filter of a list request on the query: quick filters per column, "(empty)", From / To of a date column, and the filter builder's tree. */
    private static function narrow($q, string $table, array $fields, array $p): void
    {
        foreach (($p['filter'] ?? []) as $col => $val) {
            if ($val === '' || $val === null || ! Registry::hasColumn($table, $col)) continue;
            $type = self::fieldByCol($fields, $col)['type'];
            if (is_array($val)) $q->whereIn($col, $val);
            elseif ($val === '(empty)') $q->where(fn ($w) => in_array($type, ['number', 'money', 'date'], true) ? $w->whereNull($col) : $w->whereNull($col)->orWhere($col, ''));
            elseif (in_array($type, ListFilter::TEXT, true)) str_starts_with((string) $val, '^') ? $q->where($col, 'like', substr($val, 1) . '%') : (str_starts_with((string) $val, '=') ? $q->where($col, substr($val, 1)) : $q->where($col, 'like', "%$val%"));
            else $q->where($col, str_starts_with((string) $val, '=') ? substr((string) $val, 1) : $val);      // 8.2c "=P" means exactly P for any kind of box
        }
        // date range kept in the address: <field>_start / <field>_end
        foreach ($fields as $f) if ($f['type'] === 'date') {
            $c = $f['column_name'];
            if (! empty($p[$c . '_start']) && strtotime((string) $p[$c . '_start'])) $q->where($c, '>=', date('Y-m-d 00:00:00', strtotime((string) $p[$c . '_start'])));
            if (! empty($p[$c . '_end']) && strtotime((string) $p[$c . '_end'])) $q->where($c, '<=', date('Y-m-d 23:59:59', strtotime((string) $p[$c . '_end'])));
        }
        ListFilter::apply($q, ListFilter::clean($p['where'] ?? null, self::byCol($fields)), self::byCol($fields));
    }

    /** The different values of one column (with how many rows each), under the list's other filters – for the "is any of" picker. "" = empty. */
    public static function values(string $formKey, string $col, array $p = [], int $limit = 300): array
    {
        $table = Registry::table($formKey) ?? abort(404); $fields = self::storedFields($formKey, $table); $by = self::byCol($fields);
        if (! isset($by[$col])) abort(404, 'This list has no such column.');
        if (! empty($by[$col]['secret']) || Vault::maskRow($table, [$col => 'x'])[$col] !== 'x') return ['values' => [], 'more' => false, 'secret' => true];
        $q = DB::table($table); self::scope($q, $table);
        unset($p['filter'][$col]); ScreenFilters::applyRelated($formKey, $q, $table, $p); self::narrow($q, $table, $fields, $p);
        if (! empty($p['term'])) $q->where($col, 'like', '%' . addcslashes((string) $p['term'], '%_\\') . '%');
        $rows = $q->selectRaw("COALESCE(`$col`, '') as v, COUNT(*) as n")->groupBy('v')->orderBy('v')->limit($limit + 1)->get();
        $labels = self::labels([$by[$col]], $rows->map(fn ($r) => (object) [$col => $r->v]));
        return ['more' => $rows->count() > $limit, 'values' => $rows->take($limit)->map(fn ($r) => ['v' => (string) $r->v, 'label' => (string) $r->v === '' ? '(empty)' : ($labels[$col][(string) $r->v] ?? (string) $r->v), 'n' => (int) $r->n])->all()];
    }

    public static function get(string $formKey, int $id): array
    {
        $table = Registry::table($formKey) ?? abort(404);
        $q = DB::table($table)->where(Registry::pk($table), $id);
        self::scope($q, $table);
        $row = (array) ($q->first() ?? abort(404, 'Record not found.'));
        foreach (self::BLOCKED as $b) unset($row[$b]);
        foreach (Registry::fields($formKey) as $f) if ($f['secret'] && $f['column_name'] && isset($row[$f['column_name']]) && Context::role() !== 'OWNER') $row[$f['column_name']] = '••••';
        $row = Vault::maskRow($table, $row);   // secrets are masked for every role; the Owner reveals one with "Reveal" (logged)
        if ($table === 't_product_vendors') $row = ProductFamily::forForm($row);      // R-D-1: the Parent / Alone switch from the stored code
        if ($table === 't_account') $row['account_role[]'] = PersonRoles::current($id);      /* R-C-16 the form shows the person's active roles */
        if ($table === 't_account') $row = PersonChildren::values($id) + $row;      /* 8.2b: the person's main e-mail, mobile, address, ID, bank, job, companies, shops */
        if ($table === 't_account_addresses') $row['entities[]'] = PersonRules::entities($id);      /* R-C-24 the modules the address is used for */
        return $row;
    }

    /** Audit 24-12 (A08): what hangs on a record (documents, messages, where it came from) opens only for who may open the record. */
    public static function mayOpen(string $formKey, int $id): void
    {
        $table = Registry::table($formKey) ?? abort(404); $q = DB::table($table)->where(Registry::pk($table), $id); self::scope($q, $table); if (! $q->exists()) abort(404, 'Record not found.');
    }

    /**
     * The door of a save (audit 24-12, A07): what a person may not open he may not change either – the same company and shop filter as get().
     * And a record is never put into a shop or a company that is not his.
     */
    public static function maySave(string $formKey, ?int $id, array $input): void
    {
        $table = Registry::table($formKey) ?? abort(404); $u = \Illuminate\Support\Facades\Auth::user();
        if ($id) { $q = DB::table($table)->where(Registry::pk($table), $id); self::scope($q, $table); if (! $q->exists()) {
            if ($table === 't_product_vendors' && ($o = (array) DB::table($table)->where('id', $id)->where('fk_id_ent', Context::ent())->first()) && ($why = CentralInventory::check([], $o, $id))) throw ValidationException::withMessages($why);      // a product of the central stock says so in its own words
            $new = (array) DB::table($table)->where(Registry::pk($table), $id)->first();      // the record he has just made himself, before it is given to a shop: he may finish it
            if (! ($table === 't_product_vendors' && $new && $u && (int) ($new['created_by'] ?? 0) === (int) $u->id && in_array((int) ($new['fk_id_ent'] ?? 0), Context::ents() ?: [], true))) abort(404, 'Record not found.'); } }
        foreach (Registry::fields($formKey) as $f) {
            $col = (string) $f['column_name']; $v = $input[$f['field_name']] ?? $input[$col] ?? null;
            if (is_string($v) && preg_match('/^[\s\x00-\x1f]*(javascript|vbscript|data\s*:\s*text\/html)/i', $v) && preg_match('/^[\s\x00-\x1f]*\w+\s*:/', $v)) throw ValidationException::withMessages([$f['field_name'] => 'A link starts with https:// – this one would run a program in the browser of whoever opens it.']);      // audit 24-12
            if (! is_scalar($v) || ! ctype_digit((string) $v) || (int) $v < 1) continue;
            if ($table !== 't_branches' && in_array($col, ['fk_id_branch', 'fk_id_shop', 'branch_id'], true) && ! Perm::shopAllowed($u, (int) $v)) abort(403, 'This shop is not one of your shops. Ask the Owner if you need it.');
            if ($table !== 't_enterprise' && ($col === 'fk_id_ent' || ($col === 'company_id' && str_starts_with($table, 'fin_'))) && ($mine = Perm::companiesNow($u)) !== null && ! in_array((int) $v, $mine, true)
                && DB::table('t_enterprise')->where('id', (int) $v)->exists()) abort(403, 'You cannot work in that company.');
        }
    }

    /** Values of a new record: registry defaults + anything passed in the context (e.g. the parent record). */
    public static function blank(string $formKey, array $ctx = []): array
    {
        $out = [];
        $c = ['ent' => Context::ent(), 'user' => Context::userId()] + $ctx;
        foreach (Registry::fields($formKey) as $f) {
            $v = Registry::defaultValue($f, $c);
            if ($v !== null && $f['column_name']) $out[$f['column_name']] = $v;
        }
        return array_merge($out, $ctx['values'] ?? []);
    }

    /** Insert or update. Returns ['id' => .., 'created' => bool]. Throws ValidationException with a message per field. */
    /** R-B_SOURCING-54 required fields of the sourcing module with the old messages (table.column => message). */
    public const SYSTEM_USER_FIELDS = ['t_src_cycles.requested_by', 't_src_po.requested_by', 'fin_withdrawals.requested_by'];
    public const SPEC_REQUIRED = [
        'cat_src_lov.lov_group' => 'LOV Group is required', 'cat_src_lov.lov_value' => 'LOV Value is required',
        't_product_vendors.product_name_vendor' => 'Product Name is required', 't_src_products.product_name' => 'Product Name is required', 't_src_cycle_products.product_name' => 'Product Name is required',
        't_src_cycles.sourcing_date' => 'Sourcing Date is required',
        't_src_documents.doc_name' => 'Document Name is required', 't_src_documents.drive_url' => 'Google Drive URL is required',
        't_src_forwarders.forwarder_name' => 'Forwarder Name is required', 't_src_investments.fk_id_investor' => 'Investor is required', 't_src_investors.investor_name' => 'Investor Name is required',
        't_src_payment_terms.milestone' => 'Trigger / Milestone is required', 't_src_suppliers.supplier_name' => 'Supplier Name is required',
    ];

    public static function save(string $formKey, array $input, ?int $id = null, array $opt = []): array
    {
        $table = Registry::table($formKey) ?? abort(404);
        $pk = Registry::pk($table);
        $quick = ! empty($opt['quick']);
        $data = []; $errors = []; $typed = 0; $cand = 0;
        if (! $id && ($why = BookedRecords::check($table, [], [], null))) throw ValidationException::withMessages($why);      // audit 24-12: made on its own screen, which books it too
        $old = $id ? (array) (DB::table($table)->where($pk, $id)->first() ?? abort(404)) : [];
        if ($id) AddLock::check($table, $old, \Illuminate\Support\Facades\Auth::user());      /* owner 10-12: an added value is fixed in Setup after its grace time */
        if (! $id && ($table === 't_account' || str_starts_with($table, 't_account_'))) $input = PartyDefaults::input($formKey, $table, $input);      /* R-C-12 derived defaults of a person's rows */
        foreach (self::storedFields($formKey, $table, true) as $f) {
            $col = $f['column_name'];
            if (in_array($col, self::BLOCKED, true)) continue;
            if ($f['readonly']) { if (! $id && str_starts_with((string) $f['default_rule'], 'const:')) $data[$col] = substr((string) $f['default_rule'], 6); continue; }      /* a fixed value of a quick form (kind WAREHOUSE / ZONE) is stored on a new row */
            $given = array_key_exists($f['field_name'], $input) || array_key_exists($col, $input);
            $v = $input[$f['field_name']] ?? $input[$col] ?? null;
            if (! $given && $id) continue;                        // edit: untouched fields stay as they are
            if (! $given && ! $id) $v = Registry::defaultValue($f, ['ent' => Context::ent(), 'user' => Context::userId()]);
            $v = self::clean($f, $v);
            if (! $f['default_rule'] && $f['type'] !== 'check') { $cand++; if ($given && $v !== null && $v !== '' && $v !== []) $typed++; }
            $numbered = str_starts_with((string) $f['default_rule'], 'numbering:');
            $must = $f['required'] && (! $quick || $f['in_quick']) && ! $numbered;
            if (! $must && $f['required_if']) $must = self::cond($f['required_if'], $input + $old);
            $spec = self::SPEC_REQUIRED[$table . '.' . $col] ?? null;      /* R-B_SOURCING-54 the old messages, checked on the server for every form of the table */
            if ($spec && ! $numbered && ($given || ! $id)) { $must = true; if (in_array(trim((string) $v), ['https://', 'http://'], true)) $v = ''; }      /* an untouched link prefix is empty */
            if ($must && ($v === null || $v === '')) { $errors[$f['field_name']] = $spec ?? ($f['label'] . ' is required.'); continue; }
            if ($v !== null && $v !== '') {
                if ($msg = self::invalid($f, $v)) { $errors[$f['field_name']] = $msg; continue; }
            }
            if ($v === '' ) $v = null;
            $data[$col] = is_array($v) ? implode(',', $v) : $v;
        }
        if (! $id && ! $errors && $cand > 0 && $typed === 0 && empty($opt['allow_empty'])) $errors['_form'] = 'Nothing is filled in yet – fill at least one box, then save.';      // deep audit 04-12: 78 forms ask for nothing; an empty one saved an empty line (a country without a name, an opening balance of nothing)
        /* R-B_SOURCING-62 requested by = the person logged in (a system field: what the form posts is ignored, an edit never changes it); a PRODUCT line needs its product */
        if (in_array($table . '.requested_by', self::SYSTEM_USER_FIELDS, true)) { if (! $id) $data['requested_by'] = Context::userId(); else unset($data['requested_by']); }
        if ($table === 't_src_cycle_products' && array_key_exists('fk_id_product', $data + $old) && empty($data['fk_id_product'] ?? $old['fk_id_product'] ?? null))
            $errors['fk_id_product'] = 'Pick the product (or + Add product) for this line.';      /* PO lines: FormRules */
        if ($table === 'cat_src_lov' && ($why = SrcLists::guard($data, $old))) $errors['f_active'] = $why;
        if (! $errors) $errors = SystemRows::guard($table, $data, $old, $id) + $errors;
        if (! $errors && ($table === 't_account' || str_starts_with($table, 't_account_'))) $errors = PersonKind::guard($table, $formKey, $data, $old, $id) + $errors;      /* R-C-2 a section hidden for the person's kind is not accepted */
        /* R-C-17 where-used guard: the role OWNER / SELLER of a person who is owner / seller of a shop cannot be removed (also from the profile edit); a used person is not made inactive */
        if (! $errors && $table === 't_account_in_types' && $id && ((array_key_exists('f_active', $data) && (int) ($old['f_active'] ?? 1) && ! (int) $data['f_active']) || (array_key_exists('fk_id_account_type', $data) && (int) $data['fk_id_account_type'] !== (int) ($old['fk_id_account_type'] ?? 0)))
            && ($why = PartyUse::roleGuard((int) $old['fk_id_account'], (int) $old['fk_id_account_type']))) $errors['f_active'] = $why;
        if (! $errors && $table === 't_account' && $id && array_key_exists('f_active', $data) && (int) ($old['f_active'] ?? 1) && ! (int) $data['f_active'] && ($used = PartyUse::whereUsed($id))) $errors['f_active'] = 'This person cannot be deleted – still used: ' . PartyUse::text($used) . '.';      /* R-F_SETUP-42 locked system rows */      /* R-B_SOURCING-52 */
        if ($table === 'cat_src_lov' && ! $id && SrcLists::isSystem((string) ($data['lov_group'] ?? ''), (string) ($data['lov_value'] ?? ''))) $data['f_system'] = 1;
        if ($table === 't_account_banks') { $data = BankRules::clean($data); $errors = BankRules::check($data, $old, $id) + $errors; }      /* R-C-15 the shared bank validators on every bank form */
        if ($table === 'cat_banks') { if (isset($data['bank_name'])) $data['bank_name'] = BankRules::tidyName((string) $data['bank_name']);      /* R-C-14 "+ New bank": the same name in the same country is reused */
            if (! $id && ! $errors && ($hit = BankRules::existing((string) ($data['bank_name'] ?? ''), isset($data['country_id']) ? (int) $data['country_id'] : null))) { DB::table('cat_banks')->where('id', $hit)->where('f_active', 0)->update(['f_active' => 1]); return ['id' => $hit, 'created' => false, 'note' => 'This bank is already in the list for this country – it is used, no second one is added.']; }
            if (! $id && empty($data['bank_short_name']) && ! empty($data['bank_name'])) $data['bank_short_name'] = mb_substr((string) $data['bank_name'], 0, 50);
            $bankWarn = ! $id ? BankRules::elsewhere((string) ($data['bank_name'] ?? ''), isset($data['country_id']) ? (int) $data['country_id'] : null) : null; }
        /* R-C-8 look-alike check before a new person, and before a mobile / e-mail is added to an existing one ("Save anyway" = opt dup_reason) */
        $alike = [];
        if (! $id && ! $errors && in_array($table, ['t_account', 't_account_mobiles', 't_account_emails'], true) && empty($opt['no_lookalike'])) {
            $alike = match ($table) { 't_account' => LookAlikes::find(trim(($data['first_name'] ?? '') . ' ' . ($data['sur_name'] ?? ''))),
                't_account_mobiles' => LookAlikes::find(null, [], [(string) ($data['mobile_no'] ?? '')], (int) ($data['fk_id_account'] ?? 0)), default => LookAlikes::find(null, [(string) ($data['email'] ?? '')], [], (int) ($data['fk_id_account'] ?? 0)) };
            $alike = LookAlikes::guard($alike, $opt['dup_reason'] ?? null);
        }
        $roleSet = $table === 't_account' ? PersonRoles::given($input) : null;      /* R-C-16 roles saved as a difference; at least one role stays */
        $children = $table === 't_account' ? PersonChildren::given($input) : [];      /* 8.2b: boxes kept in the person's own tables */
        if ($roleSet !== null && ! $errors && ($why = PersonRoles::check($id, $roleSet))) $errors['account_role[]'] = $why;
        PersonRules::$reason = (string) ($opt['reason'] ?? $opt['dup_reason'] ?? '');
        $errors = FormRules::check($formKey, $data, $old, $id, $errors) + $errors;      // a form's own message (old texts) wins over the general one      // typed codes, shares, uniqueness of this form (R-F_SETUP-35)
        if (! $errors) $errors = BookedRecords::check($table, $data, $old, $id);      // audit 24-12: a figure in the books or in the stock changes on its own screen only
        if ($errors) throw ValidationException::withMessages($errors);

        $data = StepFormulas::apply($table, $data, $old);      /* R-B_SOURCING-33 the live formulas, recomputed on the server */
        foreach (Registry::fields($formKey) as $hf) if (in_array($hf['type'], ['text', null, ''], true) && preg_match('/hex colou?r/i', (string) $hf['help']) && isset($data[$hf['column_name']]) && $data[$hf['column_name']] !== '') {      // R-D-69 hex #rrggbb
            $hv = strtolower(trim((string) $data[$hf['column_name']])); if (preg_match('/^[0-9a-f]{6}$/', $hv)) $hv = '#' . $hv;
            if (! preg_match('/^#[0-9a-f]{6}$/', $hv)) throw ValidationException::withMessages([$hf['column_name'] => 'Enter a colour as #rrggbb (for example #dc3545) or pick it.']); else $data[$hf['column_name']] = $hv;
        }
        if ($table === 't_product_vendors' && array_key_exists('tag_ids', $data)) {      // R-D-13 Tag 1–3 are read-only copies of the first three tags, kept in step by the system
            $t = array_values(array_unique(array_filter(array_map('intval', is_array($data['tag_ids']) ? $data['tag_ids'] : explode(',', (string) $data['tag_ids'])))));
            $data['tag_ids'] = implode(',', $t); foreach ([1, 2, 3] as $i) $data["f_tag$i"] = $t[$i - 1] ?? 0;
        }
        $data = Units::beforeSave($table, $data, $old);      /* Phase 14.3 grams / millimetres from the typed value and its unit */
        try { $data = Fx::fillRow($table, $data, $old, (int) Context::ent()); } catch (\RuntimeException $e) { throw ValidationException::withMessages(['exchange_rate' => $e->getMessage()]); }      /* R-B_SOURCING-32 */
        if ($table === 't_account_banks') $data = array_merge($data, SupplierBanks::beforeSave($data, $old, $id));      /* SUP_BANK: a new or changed supplier / forwarder bank waits for the phone check and the Owner */
        if ($table === 'drp_items') foreach (['ship_address', 'ship_phone'] as $mc) if (isset($data[$mc]) && Vault::isMasked($data[$mc])) unset($data[$mc]);      // a masked value shown to the person is never saved back over the real one
        $held = MasterChanges::hold($table, $formKey, $id, $data, $old);
        if (! $held) $held = FourEyes::hold($table, $formKey, $id, $data, $old, $opt);      // THE BIG PLAN 3.4: money typed on its form above the limit waits for a second person      /* D11 maker-checker: risky master values wait for the Owner */
        if ($held && ($held['all'] || ! $data)) return ['id' => (int) ($id ?? 0), 'created' => false, 'pending' => true, 'approval' => $held['approval'], 'note' => $held['note']];
        $vault = Vault::prepare($table, $data, $id);   // secrets go to the vault, card numbers keep 4 digits, CVV / PIN are dropped
        try {
            $res = self::write($table, $pk, $id, $data, $old, $formKey, $opt);
            if ($vault['put']) Vault::store($table, (int) $res['id'], $vault['put']);
            if ($roleSet !== null) $res['roles'] = PersonRoles::sync((int) $res['id'], $roleSet);
            if ($children) $res['children'] = PersonChildren::sync((int) $res['id'], $children);
            if ($table === 't_account_addresses' && (array_key_exists('entities[]', $input) || array_key_exists('f_used_for_all_entities', $data))) PersonRules::syncEntities((int) $res['id'], $input['entities[]'] ?? null);      // R-C-24
            if ($vault['dropped']) $res['note'] = 'Not kept on purpose (CVV / PIN are never stored): ' . implode(', ', $vault['dropped']) . '.';
            if (! empty($bankWarn)) $res['note'] = $bankWarn;
            if ($held) { $res['pending'] = true; $res['approval'] = $held['approval']; $res['note'] = trim(($res['note'] ?? '') . ' ' . $held['note']); }
            if (! $held && ! $vault['put'] && $roleSet === null && empty($opt['no_undo']) && ($un = Undo::offerRecord($formKey, $table, (int) $res['id'], (int) ($res['audit'] ?? 0), (bool) $res['created']))) $res['undo'] = $un;      // THE BIG PLAN 1.6
            unset($res['audit']);
            if ($alike) LookAlikes::logged($table === 't_account' ? (int) $res['id'] : (int) ($data['fk_id_account'] ?? 0), $alike, (string) $opt['dup_reason']);
            return $res;
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            if ($table === 'fin_fx_rates' && ! $id && ! empty($data['rate_date']) && ! empty($data['currency']) && isset($data['rate_to_gbp'])) {      // deep audit 04-12: a rate typed again for the same day and currency corrects that day's rate (it could not be changed at all)
                $w = ['rate_date' => $data['rate_date'], 'currency' => $data['currency']]; $was = DB::table('fin_fx_rates')->where($w)->value('rate_to_gbp');
                DB::table('fin_fx_rates')->where($w)->update(['rate_to_gbp' => $data['rate_to_gbp'], 'source' => $data['source'] ?? 'MANUAL']);
                Audit::log('fin_fx_rates', 0, 'UPDATE', ['rate_to_gbp' => [$was, $data['rate_to_gbp']], 'day' => [null, $data['rate_date'] . ' ' . $data['currency']]], 'rate of the day corrected', Context::ent());
                return ['id' => 0, 'created' => false, 'note' => 'The rate of ' . $data['rate_date'] . ' for ' . $data['currency'] . ' was changed from ' . (float) $was . ' to ' . (float) $data['rate_to_gbp'] . '. Records already made keep the rate they were made with.'];
            }
            throw ValidationException::withMessages(['_form' => 'A record with the same code or name already exists. Change it and save again.']);
        } catch (\Illuminate\Database\QueryException $e) {
            report($e);
            throw ValidationException::withMessages(['_form' => 'This could not be saved because a value does not fit its field. Check the marked values and try again.']);
        }
    }

    private static function write(string $table, string $pk, ?int $id, array $data, array $old, string $formKey, array $opt): array
    {
        return DB::transaction(function () use ($table, $pk, $id, $data, $old, $formKey, $opt) {
            $ent = Context::ent();
            if (isset($data['fk_id_ent']) && (int) $data['fk_id_ent'] > 0 && Registry::hasColumn($table, 'fk_id_ent') && $table !== 't_enterprise' && ! DB::table('t_enterprise')->where('id', (int) $data['fk_id_ent'])->exists()) $data['fk_id_ent'] = $id ? ($old['fk_id_ent'] ?? $ent ?? 0) : ($ent ?? 0);      // deep audit 04-12: the workspace of a record is always a real workspace – never the number of a legal company picked in a "Company" box
            if (isset($data['company_id']) && (int) $data['company_id'] > 0 && str_starts_with($table, 'fin_') && ! DB::table('t_enterprise')->where('id', (int) $data['company_id'])->exists()) $data['company_id'] = $id ? ($old['company_id'] ?? $ent ?? 0) : ($ent ?? 0);      // the same for the finance tables, whose workspace column is company_id
            if ($id) {
                $changes = [];
                foreach ($data as $k => $v) if ((string) ($old[$k] ?? '') !== (string) ($v ?? '')) $changes[$k] = [$old[$k] ?? null, $v];
                if ($changes) {
                    if (Registry::hasColumn($table, 'updated_at')) $data['updated_at'] = now();
                    if (Registry::hasColumn($table, 'updated_by')) $data['updated_by'] = Context::userId();
                    DB::table($table)->where($pk, $id)->update($data);
                    $aid = Audit::log($table, $id, 'UPDATE', $changes, $opt['reason'] ?? null, $ent);
                }
                $created = false;
            } else {
                if (Registry::hasColumn($table, 'fk_id_ent') && ! isset($data['fk_id_ent'])) $data['fk_id_ent'] = $ent ?? 0;
                if (Registry::hasColumn($table, 'created_at') && ! isset($data['created_at'])) $data['created_at'] = now();
                if (Registry::hasColumn($table, 'created_by') && ! isset($data['created_by'])) $data['created_by'] = Context::userId();
                foreach (Registry::fields($formKey) as $f) {     // own codes: PO-…, RES-…, taken when the record is first saved
                    if ($f['column_name'] && str_starts_with((string) $f['default_rule'], 'numbering:') && empty($data[$f['column_name']]) && Registry::hasColumn($table, $f['column_name'])) {
                        $data[$f['column_name']] = Numbering::next(substr($f['default_rule'], 10), (int) ($data['fk_id_ent'] ?? $ent ?? 0));
                    }
                }
                $data = self::fillNotNull($table, array_filter($data, fn ($v) => $v !== null));   // an empty field of a new record takes the column's own default
                $id = (int) DB::table($table)->insertGetId($data, $pk);
                $aid = Audit::log($table, $id, 'INSERT', $data, null, $ent);
                $created = true;
            }
            SearchIndex::put($formKey, $table, $id, $ent);
            if (! empty($opt['event'])) EventBus::fire($opt['event'], $table, $id, ['form' => $formKey, 'created' => $created], $ent);
            FormAssist::remember($formKey, $data);   // for the "you used this last time" chips
            Learn::notePicks($formKey, $data);      // owner 03-12 19:23: a dropdown always filled the same way fills itself
            if ($table === 't_src_po_lines') PoLines::sync((int) $id);
            BookedRecords::after($table, (int) $id, $data, $old, $created);      // audit 24-12: an expense / an opening balance typed on the form is in the books too
            if ($table === 't_account_banks') SupplierBanks::afterSave((int) $id);
            Payroll::inputChanged($table, (int) ($data['fk_id_ent'] ?? $ent ?? 0) ?: null);      // owner 17-12: an Off / On or a new entry works the open pay month out again
            if (str_starts_with($table, 't_src_') && $table !== 't_src_cycles' && ($cyc = (int) ($data['fk_id_cycle'] ?? $old['fk_id_cycle'] ?? 0))) CycleAlerts::repair($cyc);      // the un-skipping of a step happens here, when its record is saved – not when a screen is read
            if ($table === 'cat_company_house') { try { PersonTree::fill((int) ($data['fk_id_ent'] ?? $ent ?? Context::ent() ?? 0) ?: (int) Context::ent()); } catch (\Throwable $e) {} }      // owner 03-12 23:55: a new company gets its code from its person
            if ($table === 't_account_banks') { try { BankCodes::fill(); } catch (\Throwable $e) {} }      // owner 03-12: a new bank account gets its code
            if ($table === 'cat_company_house') self::tenantMirror((int) $id);      // R-F_SETUP-50 the company marked "main" is the tenant row's name, code, address, phone
            if ($table === 't_src_investments') SourcingCapital::sync((int) $id);      // MR-0301 capital into a cycle = the partner's CAPITAL_IN
            if ($table === 't_src_products') SourcingProducts::sync((int) $id);      // MR-1408 one product master: linked by SKU, empty fields shared both ways
            if ($table === 't_product_vendors') SourcingProducts::forProduct((int) $id);
            if ($table === 't_src_investors') foreach (DB::table('t_src_investments')->where('fk_id_investor', $id)->pluck('id') as $iv) SourcingCapital::sync((int) $iv);
            if ($table === 'cat_inventory_locations' && ! $created) WarehouseSites::afterSave((int) $id, (array) $old);      // R-H-6 rename → one shelf label
            if ($table === 't_src_payments') { PaymentTerms::sync((int) DB::table($table)->where($pk, $id)->value('fk_id_term')); if (! empty($old['fk_id_term']) && (int) $old['fk_id_term'] !== (int) ($data['fk_id_term'] ?? $old['fk_id_term'])) PaymentTerms::sync((int) $old['fk_id_term']); }      /* R-B_SOURCING-30 both terms of a moved payment */
            if ($table === 't_src_payment_terms' && $id) PaymentTerms::sync((int) $id);
            if ($table === 't_src_shipments' && $id && ($sh = DB::table($table)->where($pk, $id)->first(['fk_id_supplier', 'fk_id_forwarder', 'fk_id_ent'])) && $sh->fk_id_supplier && $sh->fk_id_forwarder && (int) ($old['fk_id_forwarder'] ?? 0) !== (int) $sh->fk_id_forwarder) Learn::note((int) $sh->fk_id_ent, 'ship.forwarder', 'supplier:' . (int) $sh->fk_id_supplier, (string) (int) $sh->fk_id_forwarder);      /* 15.10: which forwarder a supplier's goods usually go with – taught by every choice, offered on the next shipment */
            if ($table === 'tax_periods') AccHubAdmin::periodSaved((int) $id);      // R-ACC-21 / R-TAX-4 a tax period status ticks the matching filing
            if ($table === 't_product_vendors' && $created) ProductFamily::created((int) $id, (int) ($data['fk_id_ent'] ?? $ent ?? 0));      // R-D-1: a 0.00 price row per marketplace
            if ($table === 't_product_vendors' && $created) { try { Icc::run((int) $id); } catch (\Throwable $e) { \Illuminate\Support\Facades\Log::info("ICC on create: " . $e->getMessage()); }      // MR-1324 a new product gets its ICC at once (missing inputs filled by the rules; it never blocks the save)
            }
            if ($table === 'fin_partner_users') PartnerOnboarding::refresh((int) DB::table('fin_partner_users')->where($pk, $id)->value('investor_id'), 'Partner login linked');      // R-FIN-3 login_created
            if ($table === 't_account_employment') PersonRules::employmentSaved((int) $id);      // R-C-52 one active employment row
            if ($table === 't_src_suppliers') SupplierParty::ensure((int) $id);      // D2 the supplier's party (made once, the name kept in step)
            if ($table === 't_account_branches') ShopAssignments::saved((int) $id, $created);      // R-C-41: event + VA cache      // FEE / COST freight-cost row, SAMPLE row, PO total (R-B_SOURCING-6)
            if (str_starts_with($table, 't_src_') && ($uid = (int) (\Illuminate\Support\Facades\Auth::id() ?? 0))) WorkflowContext::remember($table, (int) $id, $uid);      // R-B_SOURCING-18: the cycle's carried context
            if (str_starts_with($table, 't_src_') || $table === 'fin_lots') CycleAlerts::touched();      // sourcing alerts run again after the save (R-B_SOURCING-26)
            try { FieldSuggest::learn($formKey, $data); } catch (\Throwable $e) { report($e); }      /* owner 10-12: a new value typed in a "pick or type" box joins its central list */
            return ['id' => $id, 'created' => $created, 'audit' => $aid ?? 0];
        });
    }

    /** Record page: values shown as words, parents (links out), children (links in), tasks and history. */
    public static function page(string $formKey, int $id): array
    {
        $table = Registry::table($formKey) ?? abort(404);
        $row = self::get($formKey, $id);
        $sections = []; $parents = [];
        $masked = array_flip(Mask::hidden($formKey, \Illuminate\Support\Facades\Auth::user()));      // THE BIG PLAN 1.2: a record page shows what the list shows – no cost / profit for a person without the money right
        foreach (Registry::fields($formKey) as $f) {
            $c = $f['column_name'];
            if (! $c || ! array_key_exists($c, $row) || ! Registry::visible($f, Context::role()) || (isset($masked[$c]) && empty($f['secret']))) continue;
            $v = $row[$c]; $label = null; $gone = false;
            if ($table === 't_account' && $c === 'whatsapp_number' && $v && (int) (\Illuminate\Support\Facades\Auth::user()->fk_id_account ?? 0) !== (int) $id) { $sections[$f['section'] ?: 'Details'][] = ['label' => $f['label'], 'type' => 'text', 'value' => PersonChannels::mask((string) $v), 'shown' => PersonChannels::mask((string) $v)]; continue; }      // R-G_CORE-48 masked to others
            if ($v !== null && $v !== '' && in_array($f['type'], ['select', 'multiselect'], true) && $f['source']) {
                foreach (Registry::options($f, Context::ent(), null, 2000) as [$ov, $ol]) if ((string) $ov === (string) $v) { $label = $ol; break; }
                if ($label === null && (string) $v !== '0' && ! is_array($v)) { $sl = FormAssist::savedLabels($formKey, (string) $f['field_name'], [(string) $v])[(string) $v] ?? null; if ($sl !== null && (string) $sl !== (string) $v) $label = $sl; }
                if ($label === null && ctype_digit((string) $v) && (int) $v > 0 && in_array(explode(':', (string) $f['source'])[0], ['table', 'own', 'party'], true)) { $label = 'No longer in the list (no. ' . $v . ')'; $gone = true; }      // deep audit 04-12: a saved value that is no longer offered (switched off, a carrier preset) showed as a bare number
                [$kind, $arg] = array_pad(explode(':', (string) $f['source'], 2), 2, '');
                if ($label !== null && ! $gone && in_array($kind, ['table', 'party'], true)) {
                    $pt = $kind === 'party' ? 't_account' : explode('?', $arg)[0];
                    $pf = self::formOfTable($pt);
                    if ($pf) $parents[] = ['label' => $f['label'], 'title' => $label, 'url' => "#/rec/$pf/$v"];
                }
            }
            $sections[$f['section'] ?: 'Details'][] = ['label' => $f['label'], 'type' => $f['type'], 'value' => $v, 'shown' => $label];
        }
        $children = [];
        $pk = Registry::pk($table);
        $refs = DB::table('sys_registry')->where('source', 'like', "table:$table%")->whereNotNull('column_name')->get(['form_key', 'form_title', 'table_name', 'column_name']);
        foreach ($refs as $r) {
            $ct = Registry::baseTable($r->table_name);
            if (! $ct || $ct === $table || isset($children[$ct]) || ! Registry::hasColumn($ct, $r->column_name) || Registry::table($r->form_key) !== $ct) continue;
            $n = DB::table($ct)->where($r->column_name, $id)->count();
            if ($n) $children[$ct] = ['form_key' => $r->form_key, 'title' => $r->form_title, 'count' => $n, 'url' => "#/list/{$r->form_key}?f[{$r->column_name}]=$id"];
        }
        $tasks = DB::table('tasks')->where('linked_module', $table)->where('linked_record_id', $id)->orderByDesc('id')->limit(20)->get(['id', 'title', 'status', 'priority', 'due_at', 'rule_code', 'depends_on_task_id'])->map(fn ($t) => (object) ((array) $t + ['health' => TaskHealth::of($t)]))->all();      // R-G_CORE-21
        $hist = DB::table('sys_audit_log as a')->leftJoin('t_users as u', 'u.id', '=', 'a.user_id')->where('a.table_name', $table)->where('a.record_id', $id)
            ->orderByDesc('a.id')->limit(50)->get(['a.action', 'a.changes_json', 'a.reason', 'a.created_at', 'u.display_name'])
            ->map(fn ($h) => ['action' => $h->action, 'at' => $h->created_at, 'by' => $h->display_name ?: 'System', 'reason' => $h->reason, 'changes' => $h->action === 'UPDATE' ? self::labelChanges($formKey, Mask::history($formKey, json_decode($h->changes_json ?: '[]', true), \Illuminate\Support\Facades\Auth::user())) : null])->all();      // R-G_CORE-62 hidden fields read "(hidden)"
        /* R-G_CORE-122 one time line: audit rows + field changes of sys_history (old-tool rows marked) */
        $hist = collect($hist)->merge(History::forRecord($table, $id))->sortByDesc(fn ($h) => (string) $h['at'])->take(80)->values()->all();
        if ($table === 'crm_customers') {      /* R-A_SALES-90 the customer's open cases; a passed reply-by date shows red */
            $cs = DB::table('t_sale_order_reminders')->where('fk_id_customer', $id)->where('e_status', 'PENDING')->orderBy('d_reply_by')->limit(30)->get(['ebay_order_no', 'd_reply_by', 'case_channel', 'priority']);
            if ($cs->count()) $sections['Open cases'] = $cs->map(fn ($c) => ['label' => 'Order ' . $c->ebay_order_no, 'type' => 'text', 'value' => $v = trim(implode(' · ', array_filter([SaleCases::CHANNELS[(string) $c->case_channel] ?? null, $c->priority ?: null, $c->d_reply_by ? 'reply by ' . date('d-m-Y', strtotime((string) $c->d_reply_by)) : null, $c->d_reply_by && substr((string) $c->d_reply_by, 0, 10) < date('Y-m-d') ? 'OVERDUE' : null]))) ?: 'open', 'shown' => $v,
                'alert' => (bool) ($c->d_reply_by && substr((string) $c->d_reply_by, 0, 10) < date('Y-m-d'))])->all();
        }
        if ($table === 't_account') $parents[] = ['label' => 'Everything under this person', 'title' => 'Companies, banks, brands, shops', 'url' => '#/person-tree/' . $id];      // owner 03-12 23:55
        if ($table === 'cat_company_house' && ($md = PersonTree::mainDirector((object) (DB::table('cat_company_house')->where('id', $id)->first() ?: [])))) $parents[] = ['label' => 'Belongs to', 'title' => PartnerService::name($md) . ' – everything under this person', 'url' => '#/person-tree/' . $md];
        if ($table === 'crm_customers') $parents[] = ['label' => 'Customer page', 'title' => 'All orders, refunds and cases of this buyer', 'url' => '#/customer/' . $id];      // MR-0072
        if ($table === 't_sales' && ($cu = (int) DB::table('t_sales')->where('id', $id)->value('fk_id_customer'))) $parents[] = ['label' => 'Customer', 'title' => (string) (DB::table('crm_customers')->where('id', $cu)->value('display_name') ?: 'Customer ' . $cu), 'url' => '#/customer/' . $cu];
        if ($table === 't_src_suppliers') {      // deep audit 04-12: a supplier's bank accounts are their own records (phone check + approval) – shown here, added with "＋ Bank account"
            $bk = SupplierBanks::ofSupplier($id); $st = ['APPROVED' => 'approved', 'PENDING' => 'waiting for the phone check / approval', 'REJECTED' => 'rejected'];
            $sections['Bank accounts'] = $bk ? array_map(fn ($b) => ['label' => (string) ($b['bank'] ?: 'Bank'), 'type' => 'text', 'value' => trim(($b['beneficiary'] ?: '') . ($b['last4'] ? ' · ••' . $b['last4'] : '') . ' · ' . ($st[$b['status']] ?? strtolower((string) $b['status'])), ' ·')], $bk)
                : [['label' => 'Bank accounts', 'type' => 'text', 'value' => 'None yet – press ＋ Bank account above.']];
        }
        if ($table === 'cat_company_house') $sections['Accountancy Hub (read-only here)'] = AccHub::display($id);      // kept once, in the Hub (IC-17, R-F_SETUP-35)
        if ($table === 't_branches' && ! empty($row['fk_id_mp_profile']) && ($portal = (string) DB::table('mp_profiles')->where('id', $row['fk_id_mp_profile'])->value('seller_portal_url')) !== '' && preg_match('#^https?://#i', $portal)) $parents[] = ['label' => 'Seller portal', 'title' => 'Open the seller portal', 'url' => $portal, 'external' => true];      /* R-A_SALES-90 link button on the shop page */
        if ($table === 't_account') {      /* R-C-2 only the sections and tabs of the person's kind */
            $kind = PersonKind::of($id); foreach (PersonKind::hiddenSections($kind) as $t) unset($sections[$t]);
            $hide = PersonKind::hiddenTables($kind); $children = array_filter($children, fn ($ct) => ! in_array($ct, $hide, true), ARRAY_FILTER_USE_KEY);
        }
        $lc = Registry::labelColumn($table);
        return ['form_key' => $formKey, 'table' => $table, 'id' => $id, 'form_title' => Registry::fields($formKey)[0]['form_title'], 'title' => (string) ((($le = Registry::labelExpr($table)) ? DB::table($table . ' as t')->where('t.' . Registry::pk($table), $id)->selectRaw($le . ' as l')->value('l') : null) ?: ($row[$lc] ?? null) ?: "#$id"),      /* deep audit 04-12: a product's page was headed "#3" – the same words as in the dropdowns */
            'sections' => $sections, 'parents' => $parents, 'children' => array_values($children), 'tasks' => $tasks, 'history' => $hist,
            'field_labels' => collect(Registry::fields($formKey))->filter(fn ($f) => $f['column_name'])->mapWithKeys(fn ($f) => [$f['column_name'] => $f['label']])->all()];
    }

    /** R-F_SETUP-50: one main company per tenant (another one saved as main takes the mark over); t_enterprise mirrors it and is never typed. */
    public static function tenantMirror(int $companyId): void
    {
        $c = DB::table('cat_company_house')->where('id', $companyId)->first(); if (! $c || ! (int) ($c->f_tenant_main ?? 0) || ! (int) $c->fk_id_ent) return;
        DB::table('cat_company_house')->where('fk_id_ent', $c->fk_id_ent)->where('id', '<>', $companyId)->where('f_tenant_main', 1)->update(['f_tenant_main' => 0]);
        $set = array_filter(['ent_name' => trim((string) $c->company_name) ?: null, 'iso_ent' => trim((string) $c->iso_code) ?: null, 'ent_address' => trim((string) $c->company_address) ?: null, 'ent_phone' => trim((string) ($c->company_telephone ?: $c->company_house_telephone)) ?: null], fn ($v) => $v !== null);
        if ($set) DB::table('t_enterprise')->where('id', $c->fk_id_ent)->update($set);
    }

    /** R-D-16 history in words: a changed field shows its label, a chosen record its name (not its id). */
    public static function labelChanges(string $formKey, ?array $changes): ?array
    {
        if (! $changes) return $changes; $out = [];
        $by = []; foreach (Registry::fields($formKey) as $f) if ($f['column_name']) $by[$f['column_name']] ??= $f;
        foreach ($changes as $k => $v) {
            $f = $by[$k] ?? null; $label = $f['label'] ?? $k;
            if ($f && is_array($v) && in_array($f['type'], ['select'], true) && str_starts_with((string) $f['source'], 'table:')) {
                $t = explode('?', substr((string) $f['source'], 6))[0]; $lc = Registry::hasColumn($t, 'id') ? Registry::labelColumn($t) : null;
                if ($lc && $lc !== 'id') $v = array_map(fn ($x) => is_numeric($x) && (int) $x > 0 ? (string) (DB::table($t)->where('id', (int) $x)->value($lc) ?? $x) : $x, $v);
            }
            $out[$k] = $v;      // the key stays the column; the page sends field_labels for the words
        }
        return $out;
    }

    /** The form that owns a table (the master form with the most fields on it). */
    /** A record named in words: "Shop · D1 · Demo Shop" instead of "t_branches #1" (deep audit 04-12). $module = a table name or a form key. */
    public static function refText(?string $module, $id): ?string
    {
        static $memo = []; $module = (string) $module; if ($module === '') return null; $k = $module . '#' . $id; if (array_key_exists($k, $memo)) return $memo[$k];
        try {
            $table = \Illuminate\Support\Facades\Schema::hasTable($module) ? $module : (Registry::fields($module) ? Registry::table($module) : null);
            if (! $table) return $memo[$k] = (strlen($module) <= 4 ? strtoupper($module) : ucfirst(strtolower(str_replace('_', ' ', $module)))) . ($id ? ' no. ' . $id : '');
            $form = Registry::fields($module) && ! \Illuminate\Support\Facades\Schema::hasTable($module) ? $module : self::formOfTable($table);
            $what = $form ? (string) (Registry::fields($form)[0]['form_title'] ?? '') : ''; if ($what === '') $what = ucfirst(str_replace('_', ' ', preg_replace('/^(t_|cat_|sys_|fin_|wh_)/', '', $table)));
            if (! $id) return $memo[$k] = $what;
            $lc = Registry::labelColumn($table); $pk = Registry::pk($table);
            $title = ($le = Registry::labelExpr($table)) ? DB::table($table . ' as t')->where('t.' . $pk, $id)->selectRaw($le . ' as l')->value('l') : ($lc ? DB::table($table)->where($pk, $id)->value($lc) : null);
            return $memo[$k] = $what . ((string) $title !== '' && (string) $title !== (string) $id ? ' · ' . $title : ' no. ' . $id);
        } catch (\Throwable $e) { return $memo[$k] = $module . ' no. ' . $id; }
    }

    public static function formOfTable(string $table): ?string
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach (DB::table('sys_registry')->whereNotNull('table_name')->selectRaw('form_key, table_name, COUNT(*) n, MAX(is_master) m')->groupBy('form_key', 'table_name')->orderByDesc('m')->orderByDesc('n')->get() as $r) {
                $map[Registry::baseTable($r->table_name)] ??= $r->form_key;
            }
        }
        return $map[$table] ?? null;
    }

    /** All rows of a list for export (same filters), max 50,000. Returns [header, rows]. */
    /** A worked-out cell (row card, money card, chips) as plain words for a file. */
    private static function flat($v)
    {
        if (! is_array($v)) return $v;
        if (isset($v['no']) || isset($v['goods'])) return implode(' · ', array_filter([$v['no'] ?? null, $v['goods'] ?? null, ! empty($v['units']) ? $v['units'] . ' units' : null, ! empty($v['cartons']) ? $v['cartons'] . ' ctn' : null, $v['amount'] ?? null, ! empty($v['next']) ? 'Next: ' . $v['next'] : null, $v['meta'] ?? null]));
        if (array_key_exists('total', $v)) return trim(number_format((float) $v['total'], 2) . ' ' . ($v['cur'] ?? '') . (isset($v['pct']) ? ' · ' . (int) $v['pct'] . '% paid' : '') . (! empty($v['left']) ? ' · ' . number_format((float) $v['left'], 2) . ' to pay' : ''));
        return implode(', ', array_map(fn ($x) => is_scalar($x) ? (string) $x : json_encode($x), $v));
    }

    public static function export(string $formKey, array $p = []): array
    {
        $out = []; $head = [];
        $p['per_page'] = 200; $page = 1; $p['no_totals'] = 1;
        do {
            $d = self::list($formKey, $p + ['page' => $page, 'max_cols' => 60]);
            if (! empty($p['cols'])) $d['columns'] = array_values(array_filter($d['columns'], fn ($c) => ! in_array($c['type'] ?? '', ['pocard', 'pomoney', 'chips'], true)));      /* a file with chosen columns holds exactly those */
            $head = array_map(fn ($c) => $c['label'], $d['columns']);
            foreach ($d['rows'] as $r) $out[] = array_map(fn ($c) => self::flat($r[$c['name'] . '__label'] ?? ($r[$c['name']] ?? null)), $d['columns']);      /* a row card / money card / chips go into a file as plain words (an exported paper list failed before) */
            $page++;
        } while (count($d['rows']) === 200 && count($out) < 50000);
        Audit::log(Registry::table($formKey), 0, 'EXPORT', ['rows' => count($out), 'form' => $formKey]);
        return [$head, $out];
    }

    // ---- helpers ----

    /** The stored boxes of a form (what a list shows), for the filter centre. */
    public static function allStored(string $formKey): array { $table = Registry::table($formKey) ?? abort(404); return self::storedFields($formKey, $table); }

    /** Phase 14.1: the boxes of a list that can be a top filter (dropdowns, ticks, status words) – what the person may see. */
    public static function filterable(string $formKey): array
    {
        $table = Registry::table($formKey) ?? abort(404);
        return array_values(array_filter(self::storedFields($formKey, $table), fn ($f) => empty($f['secret']) && (in_array($f['type'], ScreenFilters::KINDS, true) || preg_match('/(^|_)(status|state|kind|stage|e_[a-z_]+)$/', (string) $f['column_name']))
            && ! in_array($f['type'], ['money', 'number', 'date', 'datetime', 'textarea', 'file'], true)));
    }

    private static function storedFields(string $formKey, string $table, bool $forWrite = false): array
    {
        $u = \Illuminate\Support\Facades\Auth::user(); $off = $u ? array_flip(Hide::columns($u, $table, array_column(Registry::fields($formKey), 'column_name'))) : [];      // Phase 9.1: a box switched off is not a column of his lists and is never written by him (an empty box can not wipe the real value)
        return array_values(array_filter(Registry::fields($formKey), fn ($f) => $f['column_name'] && ! isset($off[$f['column_name']]) && Registry::baseTable($f['table_name']) === $table
            && Registry::hasColumn($table, $f['column_name']) && ! in_array($f['column_name'], self::BLOCKED, true) && Registry::visible($f, Context::role())
            && (! $forWrite || Perm::fieldMode(\Illuminate\Support\Facades\Auth::user(), $formKey, (string) $f['field_name']) !== 'READONLY')));
    }

    private static function fieldByCol(array $fields, string $col): array
    {
        foreach ($fields as $f) if ($f['column_name'] === $col) return $f;
        return ['label' => $col, 'type' => 'text'];
    }

    /** Company filter: a user only sees rows of the company he works in (plus shared rows). */
    private static function scope($q, string $table): void
    {
        if ($table === ProductScope::TABLE) ProductScope::apply($q, \Illuminate\Support\Facades\Auth::user(), $table);      // R-D-21 who sees which product (instead of the product's own shop column)
        else Perm::scopeQuery($q, $table, \Illuminate\Support\Facades\Auth::user(), $table);
        if ($table === 't_product_vendors' && ($fb = Focus::brands())) $q->whereIn("$table.fk_id_brand", $fb);      /* Focus: brands narrow the product lists */
        $ents = Context::ents();      // R-G_CORE-102: every company the Owner may see in All companies mode
        if (! $ents) return;
        if (Registry::hasColumn($table, 'fk_id_ent')) $q->where(fn ($w) => $w->whereIn("$table.fk_id_ent", $ents)->orWhere("$table.fk_id_ent", 0)->orWhereNull("$table.fk_id_ent"));
        elseif (Registry::hasColumn($table, 'company_id')) $q->where(fn ($w) => $w->whereIn("$table.company_id", $ents)->orWhereNull("$table.company_id"));
        elseif (str_starts_with($table, 't_account_') && Registry::hasColumn($table, 'fk_id_account')) $q->where(fn ($w) => $w->whereNull("$table.fk_id_account")->orWhereNotIn("$table.fk_id_account", DB::table('t_account')->select('id')->where('fk_id_ent', '>', 0)->whereNotIn('fk_id_ent', $ents)));      // audit 24-12 (A09): the cards, IDs, e-mails … of a person of another company
    }

    /** Dropdown values shown as words in lists. */
    private static function labels(array $fields, $rows): array
    {
        $out = [];
        foreach ($fields as $f) {
            if (! in_array($f['type'], ['select'], true) || ! $f['source']) continue;
            $vals = $rows->pluck($f['column_name'])->filter(fn ($v) => $v !== null && $v !== '')->unique();
            if ($vals->isEmpty()) continue;
            foreach (Registry::options($f, Context::ent(), null, 1000) as [$v, $l]) $out[$f['column_name']][$v] = $l;
            $miss = $vals->filter(fn ($v) => ! is_array($v) && (string) $v !== '0' && ! isset($out[$f['column_name']][(string) $v]))->map(fn ($v) => (string) $v)->values()->all();      // deep audit 04-12: a saved value that is no longer offered (switched off, beyond the first 1000) showed as a bare number in lists
            if ($miss && ! empty($f['form_key'])) foreach (FormAssist::savedLabels((string) $f['form_key'], (string) $f['field_name'], $miss) as $v => $l) if ((string) $l !== (string) $v) $out[$f['column_name']][$v] = $l;
            foreach ($miss as $v) if (! isset($out[$f['column_name']][$v]) && ctype_digit($v) && FormAssist::sourceTable($f)) $out[$f['column_name']][$v] = 'No longer in the list';      // recheck 05-12: a list never shows a bare number for a choice that is gone
        }
        return $out;
    }

    private static function clean(array $f, mixed $v): mixed
    {
        if (is_string($v)) {
            $v = trim($v);
            if ($f['auto_correct'] === 'upper') $v = mb_strtoupper($v);
            if ($f['auto_correct'] === 'lower') $v = mb_strtolower($v);
            if ($f['auto_correct'] === 'nospace') $v = preg_replace('/\s+/u', '', $v);
            if ($f['auto_correct'] === 'upper_nospace') $v = mb_strtoupper(preg_replace('/\s+/u', '', $v));
        }
        if ($f['type'] === 'check') return in_array($v, [1, '1', true, 'true', 'on', 'Y'], true) ? 1 : 0;
        if ($f['type'] === 'month_year' && is_string($v) && $v !== '') return self::monthYear($f, $v);
        if (in_array($f['type'], ['number', 'money'], true) && is_string($v) && $v !== '') $v = str_replace([',', '£', '$', '€', ' '], '', $v);
        return $v;
    }

    /** R-G_CORE-71 month_year: "0726", "07/2026", "7/26", "072026", "2026-07" → stored as a date (valid from = the 1st, an expiry = the last day) when the column is a date, else "MM/YYYY". A bad month stays "MM/YYYY" for the check. */
    public static function monthYear(array $f, string $v): string
    {
        $v = trim($v);
        if (preg_match('/^(\d{4})-(\d{2})(-\d{2})?$/', $v, $m)) [$mm, $yy] = [$m[2], $m[1]];
        elseif (preg_match('/^(\d{1,2})\s*[\/\-.]\s*(\d{2}|\d{4})$/', $v, $m)) [$mm, $yy] = [$m[1], $m[2]];
        elseif (preg_match('/^(\d{2})(\d{2}|\d{4})$/', $v, $m)) [$mm, $yy] = [$m[1], $m[2]];
        else return $v;
        $mm = str_pad($mm, 2, '0', STR_PAD_LEFT); $yy = strlen($yy) === 2 ? '20' . $yy : $yy;
        if ((int) $mm < 1 || (int) $mm > 12) return "$mm/$yy";
        if (! self::isDateColumn($f)) return "$mm/$yy";
        return self::isExpiry($f) ? date('Y-m-t', strtotime("$yy-$mm-01")) : "$yy-$mm-01";
    }

    private static function isExpiry(array $f): bool { return (bool) preg_match('/upto|expir|valid_to|_until/i', (string) ($f['column_name'] ?? $f['field_name'] ?? '')); }

    private static function isDateColumn(array $f): bool
    {
        static $c = [];
        $k = ($f['table_name'] ?? '') . '.' . ($f['column_name'] ?? '');
        if (! isset($c[$k])) { try { $c[$k] = in_array(strtolower((string) \Illuminate\Support\Facades\Schema::getColumnType((string) $f['table_name'], (string) $f['column_name'])), ['date', 'datetime', 'timestamp'], true); } catch (\Throwable) { $c[$k] = false; } }
        return $c[$k];
    }

    private static function invalid(array $f, mixed $v): ?string
    {
        $l = $f['label'];
        switch ($f['type']) {
            case 'number': case 'money':
                if (! is_numeric($v)) return "$l must be a number.";
                if ($f['min'] !== null && $f['min'] !== '' && is_numeric($f['min']) && $v < $f['min']) return "$l cannot be less than {$f['min']}.";
                if ($f['max'] !== null && $f['max'] !== '' && is_numeric($f['max']) && $v > $f['max']) return "$l cannot be more than {$f['max']}.";
                break;
            case 'date':
                if (! preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $v) || ! strtotime((string) $v)) return "$l must be a date (YYYY-MM-DD).";
                break;
            case 'month_year':      // R-G_CORE-71
                if (preg_match('/^(\d{2})\/(\d{4})$/', (string) $v, $m)) { if ((int) $m[1] < 1 || (int) $m[1] > 12) return "$l: month 01–12."; $first = "$m[2]-$m[1]-01"; }
                elseif (preg_match('/^(\d{4})-(\d{2})-\d{2}$/', (string) $v, $m)) $first = "$m[1]-$m[2]-01";
                else return "$l must be a month and year (MM/YYYY).";
                if (self::isExpiry($f) && $first < date('Y-m-01')) return "$l is in the past.";
                break;
            case 'email':
                if (! filter_var($v, FILTER_VALIDATE_EMAIL)) return "Please enter a valid email address.";      // R-C-7 the old message word for word
                break;
            case 'link':
                if (! preg_match('#^https?://#i', (string) $v)) return "$l must start with http:// or https://.";
                break;
        }
        return null;
    }

    /** Conditions of the registry: "field=VALUE", "field!=VALUE", "field!=" (not empty), "field>1". */
    public static function cond(string $expr, array $vals): bool
    {
        if (! preg_match('/^([\w.]+)\s*(!=|=|>|<)\s*(.*)$/', $expr, $m)) return false;
        $have = (string) ($vals[preg_replace('/^parent\./', '', $m[1])] ?? '');
        return match ($m[2]) {
            '=' => $have === $m[3], '!=' => $have !== $m[3], '>' => (float) $have > (float) $m[3], '<' => (float) $have < (float) $m[3],
        };
    }

    /** Old tables have NOT NULL columns without defaults: give them an empty value so a quick create never fails. */
    public static function fillNotNull(string $table, array $data): array
    {
        static $meta = [];
        $meta[$table] ??= DB::select('SELECT column_name c, data_type t, column_type ct FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND is_nullable = "NO" AND column_default IS NULL AND extra NOT LIKE "%auto_increment%"', [$table]);
        foreach ($meta[$table] as $m) {
            if (array_key_exists($m->c, $data) && $data[$m->c] !== null) continue;
            $data[$m->c] = match (true) {
                in_array($m->t, ['int', 'tinyint', 'smallint', 'bigint', 'mediumint', 'decimal', 'float', 'double'], true) => 0,
                $m->t === 'date' => date('Y-m-d'),
                in_array($m->t, ['datetime', 'timestamp'], true) => now(),
                $m->t === 'enum' => trim(explode(',', substr($m->ct, 5, -1))[0], "'"),
                default => '',
            };
        }
        return $data;
    }
}
