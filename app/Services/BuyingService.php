<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Buying: research → GO → cycle → RFQ → PO → payments → shipment → GRN → landed cost (RULES_B_SOURCING).
 * Money rules: a supplier payment is an advance (1300) until goods arrive; GRN post puts the goods into stock (1200)
 * against the supplier payable (2000) and then uses the advances; landed cost adds freight and duty to the lot cost.
 */
class BuyingService
{
    public const RESEARCH_FLOW = ['IDEA', 'RESEARCHING', 'SHORTLIST', 'GO', 'NO_GO', 'PARKED'];

    // ---------------------------------------------------------------- research

    /** R-B_SOURCING-68: margin % = (sell − cost × FX − freight − sell × (fee % + ad %)) ÷ sell × 100. */
    public static function margin(float $sell, float $cost, float $freight, float $feePct, float $adPct, float $fx = 1.0): ?float
    {
        if ($sell <= 0) return null;
        return round(($sell - $cost * $fx - $freight - $sell * ($feePct + $adPct) / 100) / $sell * 100, 2);
    }

    /** R-B_SOURCING-70 what the research became: its cycle and POs, the landed cost per unit, and – once it sells – the real margin of each month next to the estimate. */
    public static function researchOutcome(object $x): array
    {
        $ent = (int) $x->fk_id_ent; $pid = (int) $x->fk_id_product;
        $pos = $x->fk_id_cycle ? DB::table('t_src_po')->where('fk_id_cycle', $x->fk_id_cycle)->where('f_active', 1)->orderBy('id')->get(['id', 'po_number', 'status'])->map(fn ($p) => ['id' => (int) $p->id, 'po' => $p->po_number, 'status' => $p->status])->all() : [];
        $landed = $pid ? DB::table('fin_lots')->where('company_id', $ent)->where('fk_id_product', $pid)->where('source', 'GRN')->orderByDesc('received_date')->value('unit_cost_gbp') : null;
        $months = ! $pid ? collect() : DB::table('t_sales as s')->leftJoin('fin_lot_consumption as c', 'c.fk_id_sale', '=', 's.id')->where('s.fk_id_ent', $ent)->where('s.fk_product_id', $pid)->where('s.status', 'Confirmed')->where('s.sale_source', 'active')
            ->groupBy(DB::raw("DATE_FORMAT(s.d_order, '%Y-%m')"))->orderBy(DB::raw("DATE_FORMAT(s.d_order, '%Y-%m')"))->selectRaw("DATE_FORMAT(s.d_order, '%Y-%m') m, SUM(s.total_amount_gbp) sales, SUM(COALESCE(c.qty * c.unit_cost_gbp, 0)) cost, SUM(s.qty) units")->get();
        $est = $x->est_margin_pct !== null ? (float) $x->est_margin_pct : null;
        return ['pos' => $pos, 'landed_unit' => $landed !== null ? round((float) $landed, 4) : null, 'estimate' => $est,
            'months' => $months->map(function ($r) use ($est) { $sales = (float) $r->sales; $real = $sales > 0 ? round(($sales - (float) $r->cost) / $sales * 100, 1) : null;
                return ['month' => $r->m, 'units' => (int) $r->units, 'sales' => round($sales, 2), 'real' => $real, 'diff' => $real !== null && $est !== null ? round($real - $est, 1) : null]; })->all(),
            'note' => 'Real margin = sales less the cost of the units sold (before marketplace fees), per month of confirmed sales.'];
    }

    public static function refreshMargin(int $researchId): ?float
    {
        $r = DB::table('src_research')->where('id', $researchId)->first() ?? throw new \RuntimeException('Research not found.');
        $fx = $r->currency && $r->currency !== Fx::base((int) $r->fk_id_ent) ? Fx::rate($r->currency, date('Y-m-d'), (int) $r->fk_id_ent) : 1.0;
        $m = self::margin((float) $r->target_sell_price, (float) $r->est_unit_cost, (float) $r->est_freight_per_unit, (float) $r->est_fee_pct, (float) $r->est_ad_pct, $fx);
        DB::table('src_research')->where('id', $researchId)->update(['est_margin_pct' => $m]);
        return $m;
    }

    public static function researchStatus(int $researchId, string $status, ?string $reason = null): void
    {
        if (! in_array($status, self::RESEARCH_FLOW, true) || $status === 'GO') throw new \InvalidArgumentException('Use GO – start sourcing for the GO decision.');
        if (in_array($status, ['NO_GO', 'PARKED'], true) && trim((string) $reason) === '') throw new \InvalidArgumentException('Give the reason for this decision.');
        $r = self::research($researchId);
        if ($r->status === 'GO') throw new \RuntimeException('This research already started sourcing; its status cannot change.');
        DB::table('src_research')->where('id', $researchId)->update(['status' => $status, 'decision_reason' => $reason ?? $r->decision_reason] + (in_array($status, ['NO_GO', 'PARKED'], true) ? ['decided_by' => Context::userId(), 'decided_at' => now()] : []));
        Audit::log('src_research', $researchId, 'UPDATE', ['status' => [$r->status, $status]], $reason, (int) $r->fk_id_ent);
        EventBus::fire('RESEARCH_SAVED', 'src_research', $researchId, ['status' => $status], (int) $r->fk_id_ent);
        TaskEngine::close('RES_STALE', [$researchId], 'Status changed');
    }

    /**
     * R-B_SOURCING-69: GO starts sourcing without typing twice – one transaction: draft product, cycle, one RFQ per supplier candidate.
     * $opt: qty, cycle_type (FULL / QUICK), reason (needed when the margin is under the minimum or a risk flag is set), product (link an existing one).
     */
    public static function go(int $researchId, array $opt = []): array
    {
        return DB::transaction(function () use ($researchId, $opt) {
            $r = DB::table('src_research')->where('id', $researchId)->where('fk_id_ent', Context::ent())->lockForUpdate()->first() ?? throw new \RuntimeException('Research not found.');
            $ent = (int) $r->fk_id_ent;
            if ($r->status === 'GO' || $r->fk_id_cycle) throw new \RuntimeException('This research already started a cycle. For a repeat order use Direct PO.');
            if (! in_array(Context::role(), ['OWNER', 'MANAGER', 'PARTNER'], true)) throw new \RuntimeException('GO needs a Manager, Partner or Owner.');
            $margin = self::refreshMargin($researchId); $min = (float) Settings::get('RESEARCH_MIN_MARGIN', $ent, 25);
            if ((($margin !== null && $margin < $min) || trim((string) $r->risk_flags) !== '') && trim((string) ($opt['reason'] ?? '')) === '') {
                throw new \InvalidArgumentException($margin !== null && $margin < $min ? "The estimated margin ($margin %) is under the minimum ($min %). Write why it is still a GO." : 'A risk flag is set. Write why it is still a GO.');
            }
            $qty = (float) ($opt['qty'] ?? $r->est_monthly_units ?? 0);
            $productId = $opt['product'] ?? null;
            if (! $productId) {
                $productId = DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => $ent, 'product_name_vendor' => $r->title, 'SKU_VENDOR' => 'DRAFT-' . $r->research_code,
                    'fk_id_brand' => $r->fk_id_brand, 'f_active' => 0, 'stock' => 0, 'd_created' => date('Y-m-d'), 'created_by' => Context::userId(), 'e_product_type' => 'pool']));
                Audit::log('t_product_vendors', $productId, 'INSERT', ['from_research' => $r->research_code], null, $ent);
                SearchIndex::put((string) RecordService::formOfTable('t_product_vendors'), 't_product_vendors', $productId, $ent);
            }
            $cycleId = DB::table('t_src_cycles')->insertGetId(['fk_id_ent' => $ent, 'cycle_code' => Numbering::next('CYC', $ent), 'sourcing_date' => date('Y-m-d'), 'requested_by' => Context::userId(), 'brand' => $r->fk_id_brand,
                'product_name' => $r->title, 'target_qty' => $qty, 'target_unit_cost' => $r->est_unit_cost, 'priority' => 'NORMAL', 'status' => 'OPEN', 'created_by' => Context::userId(), 'f_active' => 1, 'created_at' => now(),
                'cycle_type' => $opt['cycle_type'] ?? 'FULL', 'fk_id_owner' => $r->fk_id_owner, 'fk_id_research' => $researchId]);
            DB::table('t_src_cycle_products')->insert(['fk_id_ent' => $ent, 'fk_id_cycle' => $cycleId, 'fk_id_brand' => $r->fk_id_brand, 'fk_id_product' => $productId, 'product_name' => $r->title, 'target_qty' => $qty,
                'target_unit_cost' => $r->est_unit_cost, 'row_status' => 'ACTIVE', 'created_by' => Context::userId(), 'f_active' => 1, 'created_at' => now()]);
            $rfqs = [];
            foreach (DB::table('src_research_suppliers')->where('fk_id_research', $researchId)->orderBy('id')->get() as $c) {
                $supplierId = $c->fk_id_supplier ?: DB::table('t_src_suppliers')->insertGetId(['fk_id_ent' => $ent, 'supplier_code' => substr(Numbering::next('SUP', $ent), 0, 30), 'supplier_name' => $c->supplier_name_text ?: 'New supplier', 'website' => $c->source_url ? mb_substr($c->source_url, 0, 300) : null,
                    'moq' => $c->moq, 'production_lead_days' => $c->lead_days, 'created_by' => Context::userId(), 'f_active' => 1, 'created_at' => now()]);
                if (! $c->fk_id_supplier) DB::table('src_research_suppliers')->where('id', $c->id)->update(['fk_id_supplier' => $supplierId]);
                $rfqs[] = DB::table('t_src_rfq')->insertGetId(['fk_id_ent' => $ent, 'rfq_code' => Numbering::next('RFQ', $ent), 'rfq_date' => date('Y-m-d'), 'fk_id_cycle' => $cycleId, 'fk_id_supplier' => $supplierId, 'qty' => $qty, 'moq' => $c->moq,
                    'quoted_unit_price' => $c->unit_price, 'final_unit_price' => $c->unit_price, 'fk_id_currency' => self::currencyId($c->currency), 'lead_time_days' => $c->lead_days, 'status' => 'QUOTED', 'created_by' => Context::userId(), 'f_active' => 1, 'created_at' => now()]);
            }
            DB::table('src_research')->where('id', $researchId)->update(['status' => 'GO', 'fk_id_product' => $productId, 'fk_id_cycle' => $cycleId, 'decision_reason' => $opt['reason'] ?? $r->decision_reason, 'decided_by' => Context::userId(), 'decided_at' => now()]);
            Audit::log('src_research', $researchId, 'UPDATE', ['status' => [$r->status, 'GO'], 'cycle' => $cycleId], $opt['reason'] ?? null, $ent);
            TaskEngine::close('RES_STALE', [$researchId], 'GO');
            EventBus::fire('RESEARCH_GO', 'src_research', $researchId, ['product' => $productId, 'cycle' => $cycleId, 'rfqs' => $rfqs], $ent);
            return ['product' => (int) $productId, 'cycle' => (int) $cycleId, 'rfqs' => $rfqs];
        });
    }

    /** RES_STALE: research that has not moved for RESEARCH_STALE_DAYS (not GO / NO_GO / PARKED). */
    public static function staleResearch(int $ent): array
    {
        $days = (int) Settings::get('RESEARCH_STALE_DAYS', $ent, 14);
        $rows = DB::table('src_research as r')->where('r.fk_id_ent', $ent)->whereIn('r.status', ['IDEA', 'RESEARCHING', 'SHORTLIST'])->where(fn ($w) => $w->whereNull('r.f_deleted')->orWhere('r.f_deleted', 0))
            ->selectRaw("r.id, r.title, r.research_code, r.created_by, COALESCE((SELECT MAX(a.created_at) FROM sys_audit_log a WHERE a.table_name='src_research' AND a.record_id=r.id), r.created_at) last_change")
            ->havingRaw('last_change < ?', [now()->subDays($days)])->get();
        return TaskEngine::sync('RES_STALE', $rows->map(fn ($r) => ['key' => [$r->id], 'title' => "Research not moved for $days days – decide or park: {$r->title}", 'opt' => ['module' => 'src_research', 'record_id' => $r->id, 'owner_user_id' => $r->created_by ?: null]])->all(), null, $ent);
    }

    // ---------------------------------------------------------------- RFQ and PO

    /** R-B_SOURCING-66 suppliers for a picker; a supplier rated D carries the warning in its name (shown, never blocked). */
    public const RATED_D = 'Supplier rated D – do not use';
    public static function supplierPicker(int $ent, int $limit = 500)
    {
        return DB::table('t_src_suppliers')->where('fk_id_ent', $ent)->where('f_active', 1)->orderBy('supplier_name')->limit($limit)->get(['id', 'supplier_name', 'rating'])
            ->map(fn ($s) => ['id' => (int) $s->id, 'name' => $s->supplier_name . (strtoupper(substr(trim((string) $s->rating), 0, 1)) === 'D' ? ' ⚠ ' . self::RATED_D : ''), 'rated_d' => strtoupper(substr(trim((string) $s->rating), 0, 1)) === 'D']);
    }

    public static function acceptRfq(int $rfqId): void
    {
        $q = DB::table('t_src_rfq')->where('id', $rfqId)->where('fk_id_ent', Context::ent())->first() ?? throw new \RuntimeException('Quote not found.');
        if ($q->d_valid_until && $q->d_valid_until < date('Y-m-d')) throw new \RuntimeException("This quote was valid until {$q->d_valid_until}. Ask the supplier for a new one.");
        DB::table('t_src_rfq')->where('fk_id_cycle', $q->fk_id_cycle)->where('status', 'ACCEPTED')->update(['status' => 'QUOTED']);
        DB::table('t_src_rfq')->where('id', $rfqId)->update(['status' => 'ACCEPTED', 'updated_by' => Context::userId(), 'updated_at' => now()]);
        Audit::log('t_src_rfq', $rfqId, 'UPDATE', ['status' => [$q->status, 'ACCEPTED']], null, (int) $q->fk_id_ent);
        EventBus::fire('STEP_DONE', 't_src_cycles', (int) $q->fk_id_cycle, ['step' => 'RFQ', 'rfq' => $rfqId], (int) $q->fk_id_ent);
    }

    /**
     * Make a draft PO. $d: cycle, supplier, currency (code), date, lines [{product, qty, unit_price, other_charges?}], deposit_pct?, fk_id_payment_term?.
     * With 'rfq' the supplier, currency and price come from the accepted quote and the cycle's product.
     */
    public static function createPo(array $d): int
    {
        return DB::transaction(function () use ($d) {
            $ent = (int) Context::ent();
            if (! empty($d['supplier'])) DB::table('t_src_suppliers')->where('id', (int) $d['supplier'])->lockForUpdate()->first(['id']);      // audit 24-12: the same order saved twice in one moment – the second sees the first
            if (! empty($d['date']) && ($d['date'] < '2000-01-01' || $d['date'] > date('Y-m-d', strtotime('+1 year')))) throw new \InvalidArgumentException('Check the order date: ' . $d['date'] . '.');
            if (! empty($d['rfq'])) {
                $q = DB::table('t_src_rfq')->where('id', $d['rfq'])->where('fk_id_ent', $ent)->first() ?? throw new \RuntimeException('Quote not found.');
                if ($q->status !== 'ACCEPTED') throw new \RuntimeException('Accept the quote first.');
                if ($q->d_valid_until && substr((string) $q->d_valid_until, 0, 10) < date('Y-m-d') && empty($d['price_confirmed'])) throw new \InvalidArgumentException('Quote expired on ' . date('d-m-Y', strtotime((string) $q->d_valid_until)) . '. Confirm the price with the supplier again, then choose "Price confirmed" to make the PO.');      /* R-B_SOURCING-66 */
                $cp = DB::table('t_src_cycle_products')->where('fk_id_cycle', $q->fk_id_cycle)->where('f_active', 1)->first();
                $d += ['cycle' => $q->fk_id_cycle, 'supplier' => $q->fk_id_supplier, 'currency' => Fx::code($q->fk_id_currency, $ent),
                    'lines' => [['product' => $cp->fk_id_product, 'qty' => $d['qty'] ?? $q->qty, 'unit_price' => $q->final_unit_price ?? $q->quoted_unit_price]]];
            }
            if (empty($d['lines'])) throw new \InvalidArgumentException('A purchase order needs at least one line.');
            $forced = null;      // duplicate guard supplier + order reference (R-B_SOURCING-7): the supplier PI number given on Direct / Full PO goes onto the cycle
            if (! empty($d['cycle']) && ($ref = SrcDuplicate::clean($d['order_ref'] ?? '')) !== '' && SrcDuplicate::clean(DB::table('t_src_cycles')->where('id', $d['cycle'])->value('order_ref')) === '') DB::table('t_src_cycles')->where('id', $d['cycle'])->update(['order_ref' => mb_substr($ref, 0, 100)]);
            if (! empty($d['cycle']) && empty($d['dup_checked'])) $forced = SrcDuplicate::guard(SrcDuplicate::existing($ent, (int) $d['supplier'], DB::table('t_src_cycles')->where('id', $d['cycle'])->value('order_ref'), (int) $d['cycle']), $d['dup_reason'] ?? null);
            if (empty($d['cycle']) && empty($d['dup_checked']) && ! empty($d['order_ref'])) $forced = SrcDuplicate::guard(SrcDuplicate::existing($ent, (int) $d['supplier'], $d['order_ref']), $d['dup_reason'] ?? null);      // Direct PO without a cycle
            if ($forced && ! empty($d['cycle'])) SrcDuplicate::forced((int) $d['cycle'], $forced, (string) $d['dup_reason'], $ent);
            $cur = strtoupper($d['currency'] ?? Fx::base($ent)); $date = $d['date'] ?? date('Y-m-d');
            $po = DB::table('t_src_po')->insertGetId(['fk_id_ent' => $ent, 'po_code' => ($no = Numbering::next('PO', $ent, $date)), 'po_number' => $no, 'po_date' => $date, 'fk_id_cycle' => $d['cycle'] ?? null, 'fk_id_supplier' => $d['supplier'],
                'fk_id_currency' => self::currencyId($cur), 'fk_id_payment_term' => $d['fk_id_payment_term'] ?? null, 'requested_by' => Context::userId(), 'status' => 'DRAFT', 'created_by' => Context::userId(), 'f_active' => 1, 'created_at' => now(),
                'deposit_pct' => $d['deposit_pct'] ?? 30, 'po_total' => 0, 'fk_id_repeat_from_po' => $d['repeat_from'] ?? null]);
            $total = 0.0; $log = []; $ids = [];
            foreach (array_values($d['lines']) as $ln => $l) {      // line types PRODUCT / FEE / COST / SAMPLE (R-B_SOURCING-6)
                $name = trim((string) ($l['name'] ?? $l['line_notes'] ?? ''));
                $type = PoLines::type($l['line_type'] ?? null, $name ?: (string) ($l['sku'] ?? (! empty($l['product']) ? DB::table('t_product_vendors')->where('id', $l['product'])->value('SKU_VENDOR') : '')), $log);
                if ((float) ($l['qty'] ?? 0) < 0 || (float) ($l['unit_price'] ?? -1) < 0) throw new \InvalidArgumentException('Each line needs a price (and no negative quantity).');
                if ($type === 'PRODUCT' && (float) ($l['qty'] ?? 0) <= 0) throw new \InvalidArgumentException('Each product line needs a quantity above zero and a price.');
                $p = null;
                if ($type === 'PRODUCT' && empty($l['product'])) throw new \InvalidArgumentException('Pick the product (or + Add product) for line ' . ($ln + 1) . '.');      /* R-B_SOURCING-62 */
                if ($type === 'PRODUCT' || ! empty($l['product'])) $p = DB::table('t_product_vendors')->where('id', $l['product'] ?? 0)->where('fk_id_ent', $ent)->first() ?? throw new \RuntimeException('A PRODUCT line needs a product of this company.');
                if ($type !== 'PRODUCT' && ! $p && $name === '') throw new \InvalidArgumentException("A $type line needs a name (what the amount is for).");
                $lt = round(PoLines::amount($l['qty'] ?? 0, $l['unit_price']) + (float) ($l['other_charges'] ?? 0), 2);
                $ids[] = DB::table('t_src_po_lines')->insertGetId(['fk_id_ent' => $ent, 'fk_id_cycle' => $d['cycle'] ?? null, 'fk_id_po' => $po, 'sku' => $p->SKU_VENDOR ?? null, 'qty_ordered' => (float) ($l['qty'] ?? 0), 'qty_confirmed' => (float) ($l['qty'] ?? 0), 'unit_price' => $l['unit_price'],
                    'other_charges' => $l['other_charges'] ?? 0, 'line_total' => $lt, 'created_by' => Context::userId(), 'f_active' => 1, 'created_at' => now(), 'line_type' => $type, 'fk_id_product' => $p->id ?? null, 'line_notes' => $name !== '' ? mb_substr($name, 0, 500) : null, 'fk_id_sample' => $l['sample'] ?? null]);
                $total += $lt; if ($p && $type === 'PRODUCT' && ! empty($d['supplier'])) UsualSupplier::bought($ent, $p, (int) $d['supplier']);      // owner 03-12 19:23: the system learns who each product is bought from
            }
            foreach ($ids as $lid) $log = array_merge($log, PoLines::sync((int) $lid));      // FEE / COST freight-cost rows, SAMPLE rows
            if ($n = PoLines::stockNote((int) $po)) $log[] = $n;
            if ($log) Audit::log('t_src_po', $po, 'UPDATE', ['line log' => $log], null, $ent);
            DB::table('t_src_po')->where('id', $po)->update(['po_total' => round($total, 2)]);
            Audit::log('t_src_po', $po, 'INSERT', ['po_number' => $no, 'total' => round($total, 2), 'currency' => $cur] + ($forced ? ['DUPLICATE_FORCED' => $forced->cycle_code, 'supplier PI' => $d['order_ref'] ?? null] : []), $forced ? trim((string) $d['dup_reason']) : null, $ent);
            SearchIndex::put((string) RecordService::formOfTable('t_src_po'), 't_src_po', $po, $ent);
            return (int) $po;
        });
    }

    /** Confirm: the FX rate of the PO date is kept on the PO, the payment schedule is made (deposit % now, balance before shipping). */
    public static function confirmPo(int $poId, ?float $typed = null): array
    {
        return DB::transaction(function () use ($poId, $typed) {
            $po = self::po($poId, true);
            if ($po->status !== 'DRAFT') throw new \RuntimeException("This PO is {$po->status}; only a draft can be confirmed.");
            $ent = (int) $po->fk_id_ent; $cur = Fx::code($po->fk_id_currency, $ent);
            $rate = $typed ?: Fx::rate($cur, $po->po_date, $ent);
            $dep = max(0, min(100, (float) ($po->deposit_pct ?? 30)));
            $depAmt = round($po->po_total * $dep / 100, 2); $balAmt = round($po->po_total - $depAmt, 2);
            $terms = [];
            if (($tpl = self::templateTerms($po)) && ! DB::table('t_src_payment_terms')->where('fk_id_po', $poId)->where('f_active', 1)->exists()) {      /* R-B_SOURCING-27 the PO's payment-term template builds the schedule */
                foreach ($tpl as [$no, $ms, $pct, $amt, $due, $rule]) $terms[] = DB::table('t_src_payment_terms')->insertGetId(['fk_id_ent' => $ent, 'fk_id_cycle' => $po->fk_id_cycle, 'fk_id_po' => $poId, 'term_no' => $no, 'milestone' => $ms, 'pct' => $pct, 'planned_amount' => $amt, 'paid_amount' => 0,
                    'remaining_amount' => $amt, 'completion_pct' => 0, 'status' => 'DUE', 'created_by' => Context::userId(), 'f_active' => 1, 'created_at' => now(), 'due_date' => $due, 'due_rule' => $rule]);
                $depAmt = (float) ($tpl[0][3] ?? 0); $balAmt = round($po->po_total - $depAmt, 2);
            } else {
            /* R-B_SOURCING-3: "paid in full" → one term "Full Payment" 100 %, status Pending (the tick wins over Deposit %); a Direct PO with Deposit % empty, 0 or ≥ 100 and no tick → no terms
               (the Payments step then shows "Add the payment schedule"); deposit due = PO date, balance due = Expected ready (else Required delivery, else PO date + 30). */
            $direct = strtoupper((string) DB::table('t_src_cycles')->where('id', $po->fk_id_cycle)->value('cycle_type')) === 'DIRECT';
            $balDue = $po->expected_production_date ?: ($po->required_ship_date ?: date('Y-m-d', strtotime($po->po_date . ' +30 days')));
            $plan = (int) $po->f_paid_in_full ? [[1, 'Full Payment', 100, round((float) $po->po_total, 2), $po->po_date, 'ON_CONFIRM', 'PENDING']]
                : ($direct && ($dep <= 0 || $dep >= 100) ? [] : [[1, 'Deposit', $dep, $depAmt, $po->po_date, 'ON_CONFIRM', 'DUE'], [2, 'Balance', 100 - $dep, $balAmt, $balDue, 'BEFORE_SHIP', 'DUE']]);
            if ((int) $po->f_paid_in_full) { $depAmt = 0.0; $balAmt = round((float) $po->po_total, 2); }
            foreach (array_filter($plan, fn ($t) => $t[3] > 0) as [$no, $ms, $pct, $amt, $due, $rule, $tst]) {
                $terms[] = DB::table('t_src_payment_terms')->insertGetId(['fk_id_ent' => $ent, 'fk_id_cycle' => $po->fk_id_cycle, 'fk_id_po' => $poId, 'term_no' => $no, 'milestone' => $ms, 'pct' => $pct, 'planned_amount' => $amt, 'paid_amount' => 0,
                    'remaining_amount' => $amt, 'completion_pct' => 0, 'status' => $tst, 'created_by' => Context::userId(), 'f_active' => 1, 'created_at' => now(), 'due_date' => $due, 'due_rule' => $rule]);
            }
            }
            DB::table('t_src_po')->where('id', $poId)->update(['status' => 'CONFIRMED', 'exchange_rate' => $rate, 'deposit_amount' => $depAmt, 'balance_amount' => $balAmt, 'approved_by' => (string) Context::userId(), 'approval_date' => date('Y-m-d')]);
            PoLines::resyncPo($poId);      // FEE / COST / SAMPLE at the order rate (R-B_SOURCING-6)
            Audit::log('t_src_po', $poId, 'UPDATE', ['status' => ['DRAFT', 'CONFIRMED'], 'fx_rate' => $rate], null, $ent);
            EventBus::fire('PO_CONFIRMED', 't_src_po', $poId, ['total' => (float) $po->po_total, 'currency' => $cur, 'terms' => $terms], $ent);
            self::payDueTasks($ent);
            return ['terms' => $terms, 'fx_rate' => $rate];
        });
    }

    /**
     * R-B_SOURCING-27 template lines of the PO's payment term → [term no, milestone, pct, planned, due date, due rule]; planned = round(total × pct / 100, 2), the last term = total − Σ earlier.
     * Due: ON_PO_CONFIRM / DAYS_AFTER_INVOICE / FIXED_DATE = PO date + days; BEFORE_SHIPMENT = required ship date − days; ON_ARRIVAL / ON_BL_DATE = no date until it happens.
     */
    public static function templateTerms(object $po): array
    {
        if (! $po->fk_id_payment_term) return [];
        $lines = DB::table('cat_payment_term_lines')->where('fk_id_payment_term', $po->fk_id_payment_term)->orderBy('term_no')->get();
        if ($lines->isEmpty()) return [];
        $total = round((float) $po->po_total, 2); $out = []; $sum = 0.0; $n = $lines->count();
        foreach ($lines->values() as $i => $l) {
            $amt = $i === $n - 1 ? round($total - $sum, 2) : round($total * (float) $l->pct / 100, 2); $sum += $amt; $days = (int) $l->due_days;
            $due = match ((string) $l->due_rule) { 'BEFORE_SHIPMENT' => $po->required_ship_date ? date('Y-m-d', strtotime($po->required_ship_date . " -$days days")) : null, 'ON_ARRIVAL', 'ON_BL_DATE' => null, default => date('Y-m-d', strtotime($po->po_date . " +$days days")) };
            $out[] = [(int) $l->term_no, (string) $l->milestone, (float) $l->pct, $amt, $due, (string) $l->due_rule];
        }
        return $out;
    }

    /** R-B_SOURCING-27 after PO lines change: terms without payments get planned = total × pct (last = the rest); the gap to the PO total ("schedule ≠ PO total by x") is returned. */
    public static function recomputeTerms(int $poId): float
    {
        $po = DB::table('t_src_po')->where('id', $poId)->first(); if (! $po) return 0.0;
        $terms = DB::table('t_src_payment_terms')->where('fk_id_po', $poId)->where('f_active', 1)->orderBy('term_no')->get(); if ($terms->isEmpty()) return 0.0;
        $total = round((float) $po->po_total, 2); $n = $terms->count(); $sum = 0.0;
        foreach ($terms->values() as $i => $t) {
            if ((float) $t->paid_amount > 0 || (float) $t->pct <= 0 || ! empty($t->waived_at)) { $sum += (float) $t->planned_amount; continue; }      /* a term with payments (or typed by hand without %) keeps its planned amount */
            $amt = $i === $n - 1 ? round($total - $sum, 2) : round($total * (float) $t->pct / 100, 2); $sum += $amt;
            DB::table('t_src_payment_terms')->where('id', $t->id)->update(['planned_amount' => $amt, 'remaining_amount' => $amt]);
        }
        return round($total - (float) DB::table('t_src_payment_terms')->where('fk_id_po', $poId)->where('f_active', 1)->sum('planned_amount'), 2);
    }

    /** SRC_PAY_DUE: a term not Paid with a planned amount; with a due date the task waits until SRC_PAY_REMIND_DAYS before it (R-B_SOURCING-26 – one detector, CycleAlerts). */
    public static function payDueTasks(int $ent): array { return CycleAlerts::sweep($ent, ['SRC_PAY_DUE'])['SRC_PAY_DUE']; }

    public static function payOrAsk(array $d): array
    {
        $ent = (int) Context::ent();
        $t = DB::table('t_src_payment_terms')->where('id', $d['term'])->where('fk_id_ent', $ent)->first() ?? throw new \RuntimeException('Payment term not found.');
        $po = self::po((int) $t->fk_id_po); $cur = Fx::code($po->fk_id_currency, $ent); $base = round((float) $d['amount'] * Fx::rate($cur, $d['date'] ?? date('Y-m-d'), $ent), 2);
        // R-B_SOURCING-31: more than the term still open (PO currency, SRC_MONEY_TOL) → a reason, and the payment waits for the Owner (SRC_OVERPAY), not booked, not matched to the bank
        $tol = (float) Settings::get('SRC_MONEY_TOL', $ent, 0.009);
        if ((float) $d['amount'] > (float) $t->remaining_amount + $tol) {
            if (trim((string) ($d['overpay_reason'] ?? '')) === '') throw new \RuntimeException('WARNING: This payment (' . number_format((float) $d['amount'], 2) . ') exceeds the remaining amount of the selected Payment Term (' . number_format((float) $t->remaining_amount, 2) . '). Give the reason for paying more than the term.');
            DB::table('fin_bank_accounts')->where('id', $d['bank'])->where('company_id', $ent)->where('is_active', 1)->first() ?? throw new \RuntimeException('Choose a bank account of this company.');
            return DB::transaction(function () use ($ent, $t, $po, $d, $cur, $base) {
                $date = $d['date'] ?? date('Y-m-d');
                $pid = (int) DB::table('t_src_payments')->insertGetId(['fk_id_ent' => $ent, 'payment_code' => Numbering::next('PAY', $ent, $date), 'fk_id_cycle' => $po->fk_id_cycle, 'fk_id_po' => $po->id, 'fk_id_supplier' => $po->fk_id_supplier, 'fk_id_term' => $t->id,
                    'payment_type' => $t->milestone, 'payment_method' => $d['method'] ?? 'BANK', 'payment_amount' => round((float) $d['amount'], 2), 'fk_id_currency' => $po->fk_id_currency, 'exchange_rate' => round($base / max(0.01, (float) $d['amount']), 6), 'base_amount' => $base, 'payment_date' => $date,
                    'status' => 'PENDING_APPROVAL', 'txn_ref' => $d['txn_ref'] ?? null, 'created_by' => Context::userId(), 'f_active' => 0 /* not counted as paid anywhere until approved */, 'created_at' => now(), 'paid_via' => 'BANK', 'notes' => mb_substr('Paid more than the term: ' . trim((string) $d['overpay_reason']), 0, 255)]);
                $a = Approvals::request($ent, 'SRC_OVERPAY', 't_src_payments', $pid, $base, ['category' => "Over-payment {$po->po_number} · {$t->milestone}", 'amount' => (float) $d['amount'], 'currency' => $cur, 'remaining' => (float) $t->remaining_amount, 'reason' => trim((string) $d['overpay_reason']), 'pay' => $d + ['_pending' => $pid, '_overpay_ok' => true]],
                    "Approve over-payment {$po->po_number}: " . number_format((float) $d['amount'], 2) . " $cur on a term with " . number_format((float) $t->remaining_amount, 2) . ' open');
                Audit::log('t_src_payments', $pid, 'INSERT', ['overpay' => (float) $d['amount'], 'remaining' => (float) $t->remaining_amount], trim((string) $d['overpay_reason']), $ent);
                return ['status' => 'WAITING', 'approval' => $a, 'id' => $pid, 'overpay' => true];
            });
        }
        if (! Approvals::needed($ent, 'PAYMENT', $base, 2000)) return ['status' => 'PAID', 'id' => self::pay($d)];
        if ((float) $d['amount'] > $t->remaining_amount + 0.009) throw new \RuntimeException('This is more than the ' . number_format($t->remaining_amount, 2) . ' still open on this term.');
        DB::table('fin_bank_accounts')->where('id', $d['bank'])->where('company_id', $ent)->where('is_active', 1)->first() ?? throw new \RuntimeException('Choose a bank account of this company.');
        if (DB::table('sys_approvals')->where('fk_id_ent', $ent)->where('action_code', 'PAYMENT')->where('entity_id', $t->id)->where('status', 'PENDING')->exists()) throw new \RuntimeException('A payment for this term is already waiting for approval.');
        $a = Approvals::request($ent, 'PAYMENT', 't_src_payment_terms', (int) $t->id, $base, ['category' => "Supplier payment {$po->po_number} · {$t->milestone}", 'amount' => (float) $d['amount'], 'currency' => $cur, 'pay' => $d], "Approve supplier payment {$po->po_number}: " . number_format((float) $d['amount'], 2) . " $cur");
        return ['status' => 'WAITING', 'approval' => $a];
    }

    public static function pay(array $d): int
    {
        CycleAlerts::touched();      // sourcing alerts run again after this save (R-B_SOURCING-26)
        return DB::transaction(function () use ($d) {
            $ent = (int) Context::ent();
            $t = DB::table('t_src_payment_terms')->where('id', $d['term'])->where('fk_id_ent', $ent)->lockForUpdate()->first() ?? throw new \RuntimeException('Payment term not found.');
            $po = self::po((int) $t->fk_id_po);
            if (! in_array($po->status, ['CONFIRMED', 'SHIPPED', 'RECEIVED'], true)) throw new \RuntimeException('Confirm the PO before paying.');
            SupplierBanks::assertPayable($ent, (int) $po->fk_id_supplier);      /* SUP_BANK: payments to unapproved bank details are blocked */
            $amt = round((float) $d['amount'], 2); $tol = (float) Settings::get('SRC_MONEY_TOL', $ent, 0.009);
            if ($amt <= 0) throw new \InvalidArgumentException('The amount must be more than zero.');
            if (($d['date'] ?? '') > date('Y-m-d', strtotime('+1 day'))) throw new \InvalidArgumentException('The payment date is in the future. A payment is entered when it is made.');
            if ($amt > $t->remaining_amount + $tol && empty($d['_overpay_ok'])) throw new \RuntimeException('This is more than the ' . number_format($t->remaining_amount, 2) . ' still open on this term.');
            $bank = DB::table('fin_bank_accounts')->where('id', $d['bank'])->where('company_id', $ent)->where('is_active', 1)->first() ?? throw new \RuntimeException('Choose a bank account of this company.');
            $cur = Fx::code($po->fk_id_currency, $ent); $date = $d['date'] ?? date('Y-m-d');
            $note = Fx::rateNote($cur, $date, $amt, isset($d['rate']) && (float) $d['rate'] > 0 ? (float) $d['rate'] : null, $ent); $rate = $note['rate']; $base = $note['base'];      /* R-B_SOURCING-32 the real bank / Wise rate may be typed */
            $row = ['fk_id_ent' => $ent, 'fk_id_cycle' => $po->fk_id_cycle, 'fk_id_po' => $po->id, 'fk_id_supplier' => $po->fk_id_supplier, 'fk_id_term' => $t->id,
                'payment_type' => $t->milestone, 'payment_method' => $d['method'] ?? 'BANK', 'payment_amount' => $amt, 'fk_id_currency' => $po->fk_id_currency, 'exchange_rate' => $rate, 'base_amount' => $base, 'payment_date' => $date,
                'status' => 'PAID', 'txn_ref' => $d['txn_ref'] ?? null, 'f_active' => 1, 'paid_via' => 'BANK'];
            if (! empty($d['_pending'])) { $pid = (int) $d['_pending']; DB::table('t_src_payments')->where('id', $pid)->where('status', 'PENDING_APPROVAL')->update($row + ['approved_by' => Context::userId(), 'approved_at' => now()]); }      // R-31: the approved over-payment is booked now
            else $pid = DB::table('t_src_payments')->insertGetId($row + ['payment_code' => Numbering::next('PAY', $ent, $date), 'created_by' => Context::userId(), 'created_at' => now(), 'notes' => $d['notes'] ?? null]);
            $synced = PaymentTerms::sync((int) $t->id); $rem = round((float) $t->planned_amount - (float) $synced['paid_amount'], 2);      /* R-B_SOURCING-30 */
            Ledger::post($ent, $date, 'PAYMENT', $pid, [
                ['account' => '1300', 'debit' => $base, 'ref_id' => $po->fk_id_supplier, 'amount_cur' => $amt],
                ['account' => '1000', 'credit' => $base, 'ref_id' => $bank->id, 'amount_cur' => -$amt],
            ], ['memo' => "Supplier payment {$po->po_number} · {$t->milestone}", 'currency' => $cur, 'fx_rate' => $rate]);
            if (! DB::table('t_src_payment_terms')->where('fk_id_po', $po->id)->where('f_active', 1)->where('status', '<>', 'PAID')->exists()) DB::table('t_src_po')->where('id', $po->id)->update(['f_paid_in_full' => 1]);
            if ($rem <= $tol) TaskEngine::close('SRC_PAY_DUE', CycleAlerts::key('SRC_PAY_DUE', (int) $t->id), 'Term paid');
            self::applyAdvances($ent, (int) $po->fk_id_supplier, $date);
            Audit::log('t_src_payments', $pid, 'INSERT', ['amount' => $amt, 'currency' => $cur, 'base' => $base], null, $ent);
            EventBus::fire('PAYMENT_POSTED', 't_src_payments', $pid, ['po' => $po->id, 'term' => $t->id, 'base' => $base], $ent);
            return (int) $pid;
        });
    }

    /** Use the advances paid to a supplier against what is owed to him for goods received. */
    public static function applyAdvances(int $ent, int $supplierId, ?string $date = null): float
    {
        $adv = Ledger::balance($ent, '1300', 'PARTY', $supplierId);          // + = we paid ahead
        $owed = -Ledger::balance($ent, '2000', 'PARTY', $supplierId);        // + = we owe for goods
        $use = round(min($adv, $owed), 2);
        if ($use <= 0) return 0.0;
        Ledger::post($ent, $date ?? date('Y-m-d'), 'ADVANCE_APPLIED', $supplierId, [['account' => '2000', 'debit' => $use, 'ref_id' => $supplierId], ['account' => '1300', 'credit' => $use, 'ref_id' => $supplierId]], ['memo' => 'Advance used against goods received']);
        return $use;
    }

    // ---------------------------------------------------------------- shipment and GRN

    /** $d: po, eta, etd?, mode?, lines? [{po_line, qty}] (default: everything still to ship). */
    public static function createShipment(array $d): int
    {
        CycleAlerts::touched();      // sourcing alerts run again after this save (R-B_SOURCING-26)
        return DB::transaction(function () use ($d) {
            $po = self::po((int) $d['po'], true); $ent = (int) $po->fk_id_ent;      // audit 24-12: held – the same order pressed twice ships once
            if (! in_array($po->status, ['CONFIRMED', 'SHIPPED'], true)) throw new \RuntimeException('Confirm the PO before shipping.');
            $lines = $d['lines'] ?? DB::table('t_src_po_lines')->where('fk_id_po', $po->id)->where('f_active', 1)->where(fn ($q) => $q->whereNull('line_type')->orWhereIn('line_type', ['', 'PRODUCT']))->get()->map(fn ($l) => ['po_line' => $l->id, 'qty' => $l->qty_confirmed - self::shippedQty($l->id)])->filter(fn ($l) => $l['qty'] > 0)->values()->all();
            if (! $lines) throw new \RuntimeException('Everything on this PO is already on a shipment.');
            $sid = DB::table('t_src_shipments')->insertGetId(['fk_id_ent' => $ent, 'shipment_code' => Numbering::next('SHP', $ent), 'fk_id_cycle' => $po->fk_id_cycle, 'fk_id_po' => $po->id, 'fk_id_supplier' => $po->fk_id_supplier,
                'planned_qty' => array_sum(array_column($lines, 'qty')), 'shipping_mode' => $d['mode'] ?? null, 'etd' => $d['etd'] ?? null, 'eta' => $d['eta'] ?? null, 'status' => 'IN_TRANSIT', 'created_by' => Context::userId(), 'f_active' => 1, 'created_at' => now(), 'fk_id_forwarder' => $d['forwarder'] ?? null]);
            foreach ($lines as $l) {
                $pl = DB::table('t_src_po_lines')->where('id', $l['po_line'])->where('fk_id_po', $po->id)->first() ?? throw new \RuntimeException('A shipment line must belong to this PO.');
                if (! PoLines::isStock($pl->line_type)) throw new \RuntimeException("Line '" . ($pl->line_notes ?: $pl->sku) . "' is a $pl->line_type line – it never goes to stock, so it is not shipped.");
                if ($l['qty'] > $pl->qty_confirmed - self::shippedQty($pl->id) + 0.0001) throw new \RuntimeException("Line {$pl->sku}: more than is left to ship.");
                DB::table('t_src_shipment_po_link')->insert(['fk_id_shipment' => $sid, 'fk_id_po' => $po->id, 'planned_qty' => $l['qty'], 'actual_qty' => $l['qty'], 'f_active' => 1, 'created_at' => now(), 'fk_id_po_line' => $pl->id, 'fk_id_product' => $pl->fk_id_product]);
            }
            DB::table('t_src_po')->where('id', $po->id)->update(['status' => 'SHIPPED']);
            EventBus::fire('SHIPMENT_SAVED', 't_src_shipments', $sid, ['po' => $po->id, 'eta' => $d['eta'] ?? null], $ent);
            return (int) $sid;
        });
    }

    /** SRC_SHIP_ARRIVING / SRC_SHIP_OVERDUE from ETA and arrival (one detector, CycleAlerts). */
    public static function shipmentTasks(int $ent): array { $r = CycleAlerts::sweep($ent, ['SRC_SHIP_ARRIVING', 'SRC_SHIP_OVERDUE']); return ['arriving' => $r['SRC_SHIP_ARRIVING'], 'overdue' => $r['SRC_SHIP_OVERDUE']]; }

    private static function grnLoc(int $ent, mixed $id): ?int
    {
        if (! $id) return null;
        if (! DB::table('cat_inventory_locations')->where('id', $id)->where('fk_id_ent', $ent)->where('f_active', 1)->exists()) throw new \InvalidArgumentException('A line points at a location that is not an active location of this company.');
        return (int) $id;
    }

    public static function createGrn(array $d): int
    {
        CycleAlerts::touched();      // sourcing alerts run again after this save (R-B_SOURCING-26)
        return DB::transaction(function () use ($d) {
            $s = DB::table('t_src_shipments')->where('id', $d['shipment'])->where('fk_id_ent', Context::ent())->lockForUpdate()->first() ?? throw new \RuntimeException('Shipment not found.');
            $ent = (int) $s->fk_id_ent; $date = $d['date'] ?? date('Y-m-d');
            /* audit 24-12: what an earlier receipt of this shipment already counted is not received again; the rest may come later */
            $had = DB::table('t_src_grn_lines as l')->join('t_src_grn as g', 'g.id', '=', 'l.fk_id_grn')->where('g.fk_id_shipment', $s->id)->where('g.f_active', 1)->whereNotNull('l.fk_id_po_line')->groupBy('l.fk_id_po_line')->selectRaw('l.fk_id_po_line p, SUM(l.received_qty) q')->pluck('q', 'p')->map(fn ($q) => (float) $q)->all();
            $before = $had ? DB::table('t_src_grn')->where('fk_id_shipment', $s->id)->where('f_active', 1)->orderByDesc('id')->first(['grn_number', 'posting_status']) : null;
            $rest = fn ($l) => max(0.0, round((float) $l->actual_qty - ($had[$l->fk_id_po_line] ?? 0), 4));
            $links = DB::table('t_src_shipment_po_link')->where('fk_id_shipment', $s->id)->where('f_active', 1)->get()->keyBy('fk_id_po_line');
            if ($before && ! $links->contains(fn ($l) => $rest($l) > 0) && ! collect($d['lines'] ?? [])->contains(fn ($l) => empty($l['po_line']))) throw new \RuntimeException("This shipment is already received on {$before->grn_number}" . ($before->posting_status === 'POSTED' ? '.' : ' – that receipt is still a draft: check it and post it.'));
            $in = collect($d['lines'] ?? $links->filter(fn ($l) => ! $before || $rest($l) > 0)->map(fn ($l) => ['po_line' => $l->fk_id_po_line, 'received' => $rest($l)])->values());
            $gid = DB::table('t_src_grn')->insertGetId(['fk_id_ent' => $ent, 'grn_code' => ($no = Numbering::next('GRN', $ent, $date)), 'grn_number' => $no, 'fk_id_cycle' => $s->fk_id_cycle, 'fk_id_shipment' => $s->id, 'fk_id_warehouse' => $d['location'],
                'arrival_date' => $date, 'grn_date' => $date, 'received_by' => (string) Context::userId(), 'posting_status' => 'DRAFT', 'status' => 'DRAFT', 'created_by' => Context::userId(), 'f_active' => 1, 'created_at' => now(), 'grn_source' => 'PO']);
            $exp = 0; $rec = 0; $dmg = 0; $mis = 0;
            $wrong = [];
            foreach ($in as $l) {
                if (empty($l['po_line']) && ! empty($l['product'])) {      /* R-H-21 wrong item: a SKU not on the PO → its own line, expected 0, flagged, SRC_QTY_MISMATCH */
                    $p = DB::table('t_product_vendors')->where('id', (int) $l['product'])->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Wrong item: product not found.');
                    $r = (float) ($l['received'] ?? 0); if ($r <= 0) throw new \InvalidArgumentException("Wrong item {$p->SKU_VENDOR}: enter how many arrived.");
                    DB::table('t_src_grn_lines')->insert(['fk_id_grn' => $gid, 'fk_id_po_line' => null, 'fk_id_product' => $p->id, 'sku' => $p->SKU_VENDOR, 'expected_qty' => 0, 'received_qty' => $r, 'accepted_qty' => $r, 'damaged_qty' => 0, 'missing_qty' => 0,
                        'fk_id_location' => self::grnLoc($ent, $l['location'] ?? null) ?? $d['location'], 'notes' => 'Wrong item – not on the PO', 'created_by' => Context::userId(), 'created_at' => now()]);
                    $rec += $r; $wrong[] = "$r × {$p->SKU_VENDOR}"; continue;
                }
                $link = $links[$l['po_line']] ?? throw new \RuntimeException('A GRN line must be on this shipment.');
                $r = (float) $l['received']; $dg = (float) ($l['damaged'] ?? 0); $due = $rest($link); $ms = (float) ($l['missing'] ?? max(0, $due - $r));
                if ($before && $r > $due + 0.0001) throw new \InvalidArgumentException(DB::table('t_product_vendors')->where('id', $link->fk_id_product)->value('SKU_VENDOR') . ': ' . (float) ($had[$l['po_line']] ?? 0) . ' of ' . (float) $link->actual_qty . " are already received on {$before->grn_number}, so only $due can still come.");
                if (floor($r) != $r || floor($dg) != $dg || $r > 1000000) throw new \InvalidArgumentException('Received and damaged are whole units (up to 1,000,000).');
                if ($r > $due + 0.0001) $wrong[] = ($r - $due) . ' × ' . DB::table('t_product_vendors')->where('id', $link->fk_id_product)->value('SKU_VENDOR') . ' more than was shipped';
                if ($r < 0 || $dg < 0 || $dg > $r) throw new \InvalidArgumentException('Received and damaged quantities do not fit.');
                DB::table('t_src_grn_lines')->insert(['fk_id_grn' => $gid, 'fk_id_po_line' => $l['po_line'], 'fk_id_product' => $link->fk_id_product, 'sku' => DB::table('t_product_vendors')->where('id', $link->fk_id_product)->value('SKU_VENDOR'),
                    'expected_qty' => $before ? $due : $link->actual_qty, 'received_qty' => $r, 'accepted_qty' => $r - $dg, 'damaged_qty' => $dg, 'missing_qty' => $ms, 'fk_id_location' => self::grnLoc($ent, $l['location'] ?? null) ?? $d['location'], 'created_by' => Context::userId(), 'created_at' => now()]);
                $exp += $before ? $due : $link->actual_qty; $rec += $r; $dmg += $dg; $mis += $ms;
            }
            if ($wrong) TaskEngine::open('SRC_QTY_MISMATCH', ['GRN' . $gid], "GRN $no: not as ordered – " . implode(', ', $wrong) . ' – check with the supplier', ['ent' => $ent, 'module' => 't_src_grn', 'record_id' => (int) $gid]);
            DB::table('t_src_grn')->where('id', $gid)->update(['expected_units' => $exp, 'units_received' => $rec, 'damaged_units' => $dmg, 'missing_units' => $mis, 'shortage_qty' => $mis, 'damage_pct' => $rec > 0 ? round($dmg / $rec * 100, 2) : 0]);
            return (int) $gid;
        });
    }

    /**
     * Post a GRN (once): each line becomes a lot through the stock service at provisional cost (PO unit price × the PO rate);
     * the goods value is owed to the supplier (2000) and advances already paid are used. Short or damaged → claim task.
     */
    public static function postGrn(int $grnId): array
    {
        CycleAlerts::touched();      // sourcing alerts run again after this save (R-B_SOURCING-26)
        $res = DB::transaction(function () use ($grnId) {
            $g = DB::table('t_src_grn')->where('id', $grnId)->where('fk_id_ent', Context::ent())->lockForUpdate()->first() ?? throw new \RuntimeException('GRN not found.');
            if ($g->posting_status === 'POSTED') throw new \RuntimeException("GRN {$g->grn_number} is already posted. Stock is never received twice.");
            $ent = (int) $g->fk_id_ent;
            $ship = DB::table('t_src_shipments')->where('id', $g->fk_id_shipment)->first();
            if (! in_array('POSTED', OpeningBalances::statuses('GRN_POSTED_STATUSES'), true)) throw new \RuntimeException('"Posted" is not in the list of receipts that make lots (Setup › Lists › GRN_POSTED_STATUSES).');      // R-G_CORE-87
            if (($gate = OpeningBalances::gate($ent, (string) $g->grn_date)) === 'BEFORE') {      // dated before the opening as-of date: its goods are already in the opening balances – posted without a lot
                DB::table('t_src_grn')->where('id', $grnId)->update(['posting_status' => 'POSTED', 'status' => 'POSTED', 'approved_by' => (string) Context::userId(), 'approved_at' => date('Y-m-d')]);
                DB::table('t_src_shipments')->where('id', $ship->id)->update(['actual_arrival' => $g->arrival_date ?: $g->grn_date, 'status' => 'ARRIVED']);
                /* audit 24-12: what was paid ahead for these goods is used up too – the goods are inside the opening balances */
                if ($pre = DB::table('t_src_po')->where('id', (int) $ship->fk_id_po)->where('fk_id_supplier', '>', 0)->first()) {
                    $sup = (int) $pre->fk_id_supplier; $rt = (float) ($pre->exchange_rate ?: Fx::rate(Fx::code($pre->fk_id_currency, $ent), $pre->po_date ?: $g->grn_date, $ent));
                    $goods = (float) DB::table('t_src_grn_lines as l')->leftJoin('t_src_po_lines as p', 'p.id', '=', 'l.fk_id_po_line')->where('l.fk_id_grn', $grnId)->sum(DB::raw('l.received_qty * COALESCE(p.unit_price, 0)')) * $rt;
                    $use = round(min($goods, Ledger::balance($ent, '1300', 'PARTY', $sup)), 2);
                    if ($use > 0) Ledger::post($ent, date('Y-m-d'), 'ADVANCE_APPLIED', $sup, [['account' => '3000', 'debit' => $use], ['account' => '1300', 'credit' => $use, 'ref_id' => $sup]], ['memo' => "Paid ahead for goods that are in the opening balances ({$g->grn_number})", 'allow_no_ref' => true]);
                }
                Audit::log('t_src_grn', $grnId, 'APPROVE', ['posted' => true, 'lots' => 0, 'reason' => 'dated before the opening as-of date ' . OpeningBalances::asOf($ent)], null, $ent);
                return ['lots' => [], 'value' => 0.0, 'before_opening' => true, 'message' => "GRN {$g->grn_number} is dated before the opening date – posted without a lot (its stock is in the opening balances)."];
            }
            if ($gate) throw new \RuntimeException($gate);
            $po = self::po((int) $ship->fk_id_po);
            $rate = (float) ($po->exchange_rate ?: Fx::rate(Fx::code($po->fk_id_currency, $ent), $po->po_date, $ent));
            $lines = []; $owner = DB::table('t_src_cycles')->where('id', $g->fk_id_cycle)->value('fk_id_owner') ?: ((int) Settings::get('DEFAULT_STOCK_OWNER', $ent, '0') ?: null);
            $shares = LotOwners::shares($ent, (int) $po->id, $g->grn_date);      // R-B_SOURCING-61 owners pro rata to the ACTIVE PO-scope agreements, else the cycle owner
            foreach (DB::table('t_src_grn_lines as l')->leftJoin('t_src_po_lines as p', 'p.id', '=', 'l.fk_id_po_line')->where('l.fk_id_grn', $grnId)->get(['l.*', 'p.unit_price']) as $l) {
                if ($l->received_qty <= 0) continue;
                array_push($lines, ...LotOwners::lines(['product' => (int) $l->fk_id_product, 'qty' => (int) $l->received_qty, 'damaged_qty' => (int) $l->damaged_qty, 'location' => WarehouseMode::receiveTo($ent, (int) $l->fk_id_product, (int) $l->fk_id_location), 'unit_cost' => round((float) $l->unit_price * $rate, 4),
                    'received_date' => $g->grn_date, 'owner' => $owner ?: null, 'po_id' => $po->id, 'cycle_id' => $g->fk_id_cycle], $shares));
                DB::table('t_product_vendors')->where('id', $l->fk_id_product)->where('f_active', 0)->where('SKU_VENDOR', 'like', 'DRAFT-%')->update(['f_active' => 1]);   // a draft product that has stock is live
            }
            if (! $lines) throw new \RuntimeException('Nothing was received on this GRN.');
            $res = StockService::receive($ent, $lines, 'GRN', $grnId, ['lot_source' => 'GRN', 'contra' => '2000', 'contra_ref' => $po->fk_id_supplier]);
            if (Settings::get('WH_PUTAWAY_STEP', $ent, 'N') === 'Y') foreach (collect($lines)->groupBy('product') as $pid => $ls) { $good = (int) $ls->sum(fn ($x) => $x['qty'] - $x['damaged_qty']); if ($good > 0) WarehouseMode::openPutaway($ent, $grnId, (int) $pid, $good, (string) $g->grn_number); }
            DB::table('t_src_grn')->where('id', $grnId)->update(['posting_status' => 'POSTED', 'status' => 'POSTED', 'approved_by' => (string) Context::userId(), 'approved_at' => date('Y-m-d')]);
            DB::table('t_src_shipments')->where('id', $ship->id)->update(['actual_arrival' => $g->arrival_date ?: $g->grn_date, 'status' => 'ARRIVED']);
            AllocationPlan::propose($grnId);      /* R-F_SETUP-47: allocations to another location propose a transfer – nothing moves until the user confirms */
            TaskEngine::close('SRC_SHIP_ARRIVING', CycleAlerts::key('SRC_SHIP_ARRIVING', (int) $ship->id), 'Arrived'); TaskEngine::close('SRC_SHIP_OVERDUE', CycleAlerts::key('SRC_SHIP_OVERDUE', (int) $ship->id), 'Arrived');
            $allIn = ! DB::table('t_src_po_lines as p')->where('p.fk_id_po', $po->id)->where('p.f_active', 1)->where(fn ($q) => $q->whereNull('p.line_type')->orWhereIn('p.line_type', ['', 'PRODUCT']))
                ->whereRaw('p.qty_confirmed > (SELECT COALESCE(SUM(l.received_qty + l.missing_qty),0) FROM t_src_grn_lines l JOIN t_src_grn g ON g.id=l.fk_id_grn WHERE l.fk_id_po_line=p.id AND g.posting_status="POSTED")')->exists();
            if ($allIn) DB::table('t_src_po')->where('id', $po->id)->update(['status' => 'RECEIVED']);
            if (($g->missing_units > 0 || $g->damaged_units > 0) && ! (float) $g->claim_units) {      // R-F_SETUP-20: the claim is drafted with the qty filled – missing → supplier claim, damaged → supplier / forwarder claim
                DB::table('t_src_grn')->where('id', $grnId)->update(['claim_units' => (int) $g->missing_units + (int) $g->damaged_units, 'claim_reason' => mb_substr(trim(($g->missing_units > 0 ? (int) $g->missing_units . ' missing – supplier claim. ' : '') . ($g->damaged_units > 0 ? (int) $g->damaged_units . ' damaged – supplier / forwarder claim.' : '')), 0, 255)]);
            }
            if ($g->missing_units > 0 || $g->damaged_units > 0) {
                TaskEngine::open('SRC_GRN_SHORT', CycleAlerts::key('SRC_GRN_SHORT', (int) $grnId), "GRN {$g->grn_number}: " . (int) $g->missing_units . ' short, ' . (int) $g->damaged_units . ' damaged – claim from the supplier', ['ent' => $ent, 'module' => 't_src_grn', 'record_id' => $grnId]);
            }
            foreach (DB::table('fin_lots')->whereIn('id', $res['lots'] ?: [0])->where(fn ($q) => $q->whereNull('unit_cost_gbp')->orWhere('unit_cost_gbp', '<=', 0))->pluck('id') as $lot) TaskEngine::open('SRC_LOT_NO_COST', CycleAlerts::key('SRC_LOT_NO_COST', (int) $lot), 'Enter Landed Unit Cost – the lot has no cost (' . $po->po_number . ')', ['ent' => $ent, 'module' => 'fin_lots', 'record_id' => $lot, 'fix_url' => "#/po/{$po->id}"]);      // R-40: only a lot without cost; a provisional cost is no alert
            $used = self::applyAdvances($ent, (int) $po->fk_id_supplier, $g->grn_date);
            Audit::log('t_src_grn', $grnId, 'APPROVE', ['posted' => true, 'value' => $res['value']], null, $ent);
            return $res + ['advance_used' => $used, 'po_status' => $allIn ? 'RECEIVED' : $po->status];
        });
        // R-F_SETUP-13: the GRN PDF is made when the GRN is posted (screen, WhatsApp or mobile) and kept in the cycle's documents; a PDF problem never undoes the posting
        try { $res['grn_pdf'] = GrnPrint::store((int) Context::ent(), $grnId)['file']; } catch (\Throwable $e) { report($e); $res['grn_pdf'] = null; }
        return $res;
    }

    // ---------------------------------------------------------------- landed cost

    /**
     * Landed cost run for a PO. $d: freight, duty, other (base currency), final (bool).
     * Split (R-B_SOURCING default): freight and other by quantity, duty by value, over the units received of this PO.
     * Each lot gets the new unit cost; units already sold have their cost of sale corrected; the extra cost is accrued (1210) until its bill is paid.
     */
    /**
     * Landed cost of a cycle (R-B_SOURCING-44 / IC-4), started from one of its POs. Products = PRODUCT lines of the cycle's POs (FEE / COST lines only through their
     * freight-cost row, samples never), value in base at each PO's rate. Costs = the freight-cost rows (paid amount when paid), the customs duty (paid amount when paid;
     * import VAT never) and the amounts typed for this run. LandedEngine spreads them; the lots get the unit cost and its formula; the ledger books only the difference
     * to the run before: stock (1200) / cost of sale (5000), stock loss (5500, WRITE_OFF), the supplier for the missing units (2000), the costs on the way (1210).
     */
    public static function landedCost(int $poId, array $d): array
    {
        return DB::transaction(function () use ($poId, $d) {
            $po = self::po($poId, true); $ent = (int) $po->fk_id_ent; $cyc = $po->fk_id_cycle ? DB::table('t_src_cycles')->where('id', $po->fk_id_cycle)->first() : null;
            $pos = DB::table('t_src_po')->where('f_active', 1)->when($cyc, fn ($q) => $q->where('fk_id_cycle', $cyc->id), fn ($q) => $q->where('id', $poId))->get()->keyBy('id'); $poIds = $pos->keys()->all();
            $hist = $cyc && strtoupper((string) $cyc->cycle_type) === 'HISTORICAL'; $final = ! empty($d['final']);
            $lots = DB::table('fin_lots')->whereIn('po_id', $poIds)->where('company_id', $ent)->where('source', 'GRN')->lockForUpdate()->get();
            $hadFinal = $lots->where('landed_status', 'FINAL')->isNotEmpty();      // R-B_SOURCING-60: a run after FINAL is a later version (never refused)
            foreach (['freight', 'duty', 'other'] as $k) if ((float) ($d[$k] ?? 0) < 0) throw new \InvalidArgumentException('Costs cannot be negative.');
            // products of the cycle
            $prod = [];
            foreach (DB::table('t_src_po_lines as l')->leftJoin('t_product_vendors as p', 'p.id', '=', 'l.fk_id_product')->whereIn('l.fk_id_po', $poIds)->where('l.f_active', 1)->where(fn ($q) => $q->whereNull('l.line_type')->orWhere('l.line_type', '')->orWhere('l.line_type', 'PRODUCT'))->whereNotNull('l.fk_id_product')->get(['l.*', 'p.SKU_VENDOR']) as $l) {
                $rate = Fx::used($pos[$l->fk_id_po]->exchange_rate, (int) $pos[$l->fk_id_po]->fk_id_currency, (string) $pos[$l->fk_id_po]->po_date, $ent); $lt = $l->line_total !== null && (float) $l->line_total != 0.0 ? (float) $l->line_total : (float) $l->qty_ordered * (float) $l->unit_price;
                $k = (int) $l->fk_id_product; $prod[$k] ??= ['name' => $l->SKU_VENDOR ?: "#$k", 'value' => 0.0, 'ordered' => 0.0, 'gross' => 0.0, 'cbm' => 0.0, 'accepted' => 0.0, 'damaged' => 0.0, 'missing' => 0.0, 'received' => 0.0, 'has_grn' => false, 'po' => (int) $l->fk_id_po];
                $prod[$k]['value'] += $lt * $rate; $prod[$k]['ordered'] += (float) $l->qty_ordered;
            }
            if (! $prod) throw new \RuntimeException('This PO has no product lines.');
            foreach ($prod as &$p) $p['value'] = round($p['value'], 2); unset($p);
            foreach (DB::table('t_src_cartons as c')->leftJoin('t_src_cycle_products as cp', 'cp.id', '=', 'c.fk_id_cycle_product')->where('c.f_active', 1)->where(fn ($q) => $q->whereIn('c.fk_id_po', $poIds)->when($cyc, fn ($w) => $w->orWhere('c.fk_id_cycle', $cyc->id)))->get(['cp.fk_id_product', 'c.total_gross_weight', 'c.total_cbm']) as $c)
                if (isset($prod[(int) $c->fk_id_product])) { $prod[(int) $c->fk_id_product]['gross'] += (float) $c->total_gross_weight; $prod[(int) $c->fk_id_product]['cbm'] += (float) $c->total_cbm; }
            $grnIds = DB::table('t_src_grn as g')->leftJoin('t_src_shipments as s', 's.id', '=', 'g.fk_id_shipment')->where('g.f_active', 1)->where('g.posting_status', 'POSTED')->where(fn ($q) => $q->whereIn('s.fk_id_po', $poIds)->when($cyc, fn ($w) => $w->orWhere('g.fk_id_cycle', $cyc->id)))->distinct()->pluck('g.id')->all();
            foreach (DB::table('t_src_grn_lines')->whereIn('fk_id_grn', $grnIds ?: [0])->get() as $g) { $k = (int) $g->fk_id_product; if (! isset($prod[$k])) continue;
                $prod[$k]['received'] += (float) $g->received_qty; $prod[$k]['damaged'] += (float) $g->damaged_qty; $prod[$k]['missing'] += (float) $g->missing_qty; $prod[$k]['accepted'] += (float) $g->received_qty - (float) $g->damaged_qty; $prod[$k]['has_grn'] = true; }
            // costs
            $costs = []; $method = fn (string $kind) => match ($kind) { 'FREIGHT' => ! empty($d['freight_method']) ? LandedEngine::method($d['freight_method']) : LandedEngine::defaultMethod('FREIGHT', $ent, $hist), 'DUTY' => ! empty($d['duty_method']) ? LandedEngine::method($d['duty_method']) : LandedEngine::defaultMethod('DUTY', $ent, $hist), default => ! empty($d['other_method']) ? LandedEngine::method($d['other_method']) : 'VALUE' };
            if ($cyc) foreach (DB::table('t_src_freight_costs')->where('fk_id_cycle', $cyc->id)->where('f_active', 1)->get() as $f) {
                $amt = $f->pay_status === 'PAID' && $f->paid_base_amount !== null ? (float) $f->paid_base_amount : (float) $f->base_amount; if ($amt <= 0) continue;      // paid rows use what was paid (R-59)
                $kind = $f->source_po_line_id ? 'OTHER' : LandedEngine::kindOfCostType($f->cost_type); $costs[] = [($f->source_po_line_id ? 'Other ' : '') . ($f->cost_type ?: 'Freight') . ' ' . $f->freight_code, $amt, $hist || $f->source_po_line_id ? 'VALUE' : $method($kind), LandedEngine::bucketOf($f->cost_type ?: 'Freight')];      // R-B_SOURCING-43 bucket      // FEE / COST lines: by value (R-B_SOURCING-6/44)
            }
            if ($cyc) foreach (DB::table('t_src_customs')->where('fk_id_cycle', $cyc->id)->where('f_active', 1)->get() as $c) {
                $amt = $c->pay_status === 'PAID' && $c->paid_base_amount !== null ? (float) $c->paid_base_amount : (float) $c->base_amount; if ($amt > 0) $costs[] = ['Duty ' . $c->customs_code, $amt, $hist ? 'VALUE' : $method('DUTY'), 'customs_duty'];      // duty only – import VAT never
            }
            foreach (['freight' => ['Freight (typed)', 'FREIGHT', 'freight_cost'], 'duty' => ['Duty (typed)', 'DUTY', 'customs_duty'], 'other' => ['Other (typed)', 'OTHER', 'other_cost']] as $k => [$label, $kind, $bk]) if (round((float) ($d[$k] ?? 0), 2) > 0) $costs[] = [$label, round((float) $d[$k], 2), $hist ? 'VALUE' : $method($kind), $bk];
            if ($cyc) foreach (SupplierClaims::landedCredits((int) $cyc->id) as $cr) if (isset($prod[$cr[4]])) $costs[] = $cr;      // R-B_SOURCING-63: a settled claim lowers the cost of its products
            $loss = strtoupper((string) ($d['loss'] ?? '')) ?: (Choices::get('LC_LOSS_UNITS', $ent) ?: 'ABSORB'); if (! in_array($loss, ['ABSORB', 'WRITE_OFF'], true)) $loss = 'ABSORB';
            $calc = LandedEngine::split($prod, $costs, $loss);
            // R-B_SOURCING-46 / 60: FINAL only when every product is received, quantities Balanced (R-39) and every rate exists; a version after FINAL is FINAL by itself when it can be
            $block = LandedVersions::finalBlock($ent, $prod, $cyc ? (int) $cyc->id : null, $poIds);
            if ($hadFinal) $final = $block === null;
            elseif ($final && $block) throw new \RuntimeException($block);
            $applyLots = $final || ! $hadFinal;      // after a FINAL the lots keep the newest FINAL cost until a later version is FINAL too
            $scope = fn ($q) => $cyc ? $q->where('fk_id_cycle', $cyc->id) : $q->where('fk_id_po', $poId);
            $prev = DB::table('t_src_landed_cost')->where('f_active', 1)->whereNull('superseded_by')->where($scope)->orderByDesc('id')->first();
            $ver = (int) (DB::table('t_src_landed_cost')->where('f_active', 1)->where($scope)->max('run_version') ?? 0) + 1;
            // what was booked last: the newest run that was applied to the lots (a version waiting after FINAL was not)
            $prevBooked = DB::table('t_src_landed_cost')->where('f_active', 1)->where($scope)->orderByDesc('id')->get()->first(fn ($x) => (json_decode((string) $x->warnings, true)['applied'] ?? true) !== false);
            $keep = $prev ? DB::table('t_src_landed_lines')->where('fk_id_landed', $prev->id)->where('override_status', 'APPLIED')->get()->keyBy('fk_id_product') : collect();      // R-45: an applied override survives the re-run
            // apply to the lots: the damaged units move to a lot of their own at no cost (their cost is carried, or written off); every unit left takes the new cost
            $dmgLoc = StockService::systemLocation($ent, 'DAMAGED'); $toStock = 0.0; $toCogs = 0.0; $n = 0;
            foreach ($applyLots ? $lots : [] as $l) {
                $r = $calc['products'][(int) $l->fk_id_product] ?? null; if (! $r) continue; $kept = $keep[(int) $l->fk_id_product] ?? null; $new = $kept ? (float) $kept->override_unit_cost : (float) $r['unit'];
                $dmgBal = (int) DB::table('fin_lot_balances')->where('fk_id_lot', $l->id)->where('fk_id_location', $dmgLoc)->where('qty', '>', 0)->sum('qty');
                if ($dmgBal > 0) {
                    $dl = DB::table('fin_lots')->insertGetId(['company_id' => $ent, 'sku' => $l->sku, 'po_id' => $l->po_id, 'source' => 'DAMAGED', 'source_id' => $l->id, 'received_date' => $l->received_date, 'qty' => $dmgBal, 'qty_left' => $dmgBal, 'unit_cost_gbp' => 0, 'created_at' => now(), 'lot_code' => mb_substr(($l->lot_code ?: 'LOT' . $l->id) . '-DMG', 0, 60),
                        'fk_id_product' => $l->fk_id_product, 'fk_id_owner' => $l->fk_id_owner, 'fk_id_cycle' => $l->fk_id_cycle, 'landed_status' => $final ? 'FINAL' : 'PROVISIONAL', 'cost_formula' => $loss === 'WRITE_OFF' ? 'Damaged on arrival: written off' : 'Damaged on arrival: carried by the accepted units', 'cost_source' => 'DAMAGED']); FxLock::lockLots($dl);
                    DB::table('fin_lot_balances')->where('fk_id_lot', $l->id)->where('fk_id_location', $dmgLoc)->update(['fk_id_lot' => $dl]); DB::table('fin_lots')->where('id', $l->id)->update(['qty' => DB::raw("qty - $dmgBal"), 'qty_left' => DB::raw("GREATEST(qty_left - $dmgBal, 0)")]);
                    DB::table('t_stock_movements')->where('fk_id_lot', $l->id)->where('fk_id_location', $dmgLoc)->update(['fk_id_lot' => $dl, 'unit_cost_gbp' => 0]);
                    $toStock -= $dmgBal * (float) $l->unit_cost_gbp;
                }
                $family = DB::table('fin_lots')->where('id', $l->id)->orWhere(fn ($w) => $w->where('source', 'SPLIT')->where('source_id', $l->id))->get();      // the lot and the lots split from it (owners)
                foreach ($family as $f) {
                    $delta = $new - (float) $f->unit_cost_gbp; $inStock = (int) DB::table('fin_lot_balances')->where('fk_id_lot', $f->id)->sum('qty'); $toStock += round($new * $inStock, 2) - round((float) $f->unit_cost_gbp * $inStock, 2);      // value now − value before, each to the penny, so stock = account 1200 exactly
                    [$in, $fwd] = LandedVersions::revalueConsumption($ent, (int) $f->id, $new, "Landed cost v$ver" . ($cyc ? " ({$cyc->cycle_code})" : ''), 'LANDED_COST', $poId); $toCogs += $in + $fwd;      // R-60: locked months get a correction in the next open month
                    DB::table('fin_lots')->where('id', $f->id)->update(['unit_cost_gbp' => $new, 'landed_status' => $final ? 'FINAL' : 'PROVISIONAL', 'cost_formula' => mb_substr($r['formula'] . ($kept ? ' · override ' . number_format($new, 4) . ': ' . $kept->override_reason : ''), 0, 2000), 'cost_source' => $kept ? 'MANUAL' : ($final ? 'FINAL' : 'PROVISIONAL')]);
                    DB::table('t_stock_movements')->where('fk_id_lot', $f->id)->update(['unit_cost_gbp' => $new]);
                    if ($final) TaskEngine::close('SRC_LOT_NO_COST', CycleAlerts::key('SRC_LOT_NO_COST', (int) $f->id), 'Landed cost is final');
                }
                $n++;
            }
            // what this run books, against what the run before booked
            $shares = round(array_sum(array_map(fn ($r) => $r['extra'], $calc['products'])), 2); $lossTot = round(array_sum(array_map(fn ($r) => $r['loss'], $calc['products'])), 2);
            $missBy = []; foreach ($prod as $k => $p) if ($p['has_grn'] && $p['ordered'] > 0) { $mv = round($p['value'] - $p['value'] * $p['received'] / $p['ordered'], 2); $sup = (int) $pos[$p['po']]->fk_id_supplier; $missBy[$sup] = round(($missBy[$sup] ?? 0) + $mv, 2); }
            $missing = round(array_sum($missBy), 2); $prevMissBy = $prevBooked && $prevBooked->warnings && ($j = json_decode((string) $prevBooked->warnings, true)) && isset($j['missing_by']) ? $j['missing_by'] : [];
            $toStock = round($toStock, 2); $toCogs = round($toCogs, 2); $dLoss = round($lossTot - (float) ($prevBooked->loss_total ?? 0), 2); $lines = [];
            if (abs($toStock) >= 0.01) $lines[] = $toStock > 0 ? ['account' => '1200', 'debit' => $toStock] : ['account' => '1200', 'credit' => -$toStock];
            if (abs($toCogs) >= 0.01) $lines[] = $toCogs > 0 ? ['account' => '5000', 'debit' => $toCogs] : ['account' => '5000', 'credit' => -$toCogs];
            if (abs($dLoss) >= 0.01) $lines[] = $dLoss > 0 ? ['account' => '5500', 'debit' => $dLoss, 'memo' => 'Damaged / missing units written off'] : ['account' => '5500', 'credit' => -$dLoss];
            $sup = 0.0; foreach ($missBy + $prevMissBy as $sid => $_) { $dm = round(($missBy[$sid] ?? 0) - (float) ($prevMissBy[$sid] ?? 0), 2); if (abs($dm) >= 0.01) { $lines[] = $dm > 0 ? ['account' => '2000', 'credit' => $dm, 'ref_id' => (int) $sid, 'memo' => 'Missing units: their value in the landed cost'] : ['account' => '2000', 'debit' => -$dm, 'ref_id' => (int) $sid]; $sup += $dm; } }
            $rest = round($toStock + $toCogs + $dLoss - $sup, 2);      // the costs on the way (1210) close the entry – shares of this run less those booked before, and the rounding of the unit costs
            if (abs($rest) >= 0.01) $lines[] = $rest > 0 ? ['account' => '1210', 'credit' => $rest] : ['account' => '1210', 'debit' => -$rest];
            if ($applyLots && count($lines) > 1) Ledger::post($ent, Ledger::openDate($ent), 'LANDED_COST', $poId, $lines, ['memo' => "Landed cost {$po->po_number}" . ($cyc ? " (cycle {$cyc->cycle_code})" : '') . ": costs $shares, loss mode $loss"]);
            $valAll = round(array_sum(array_column($prod, 'value')), 2); $accAll = array_sum(array_map(fn ($r) => $r['units'], $calc['products'])); $totAll = round(array_sum(array_map(fn ($r) => $r['total'], $calc['products'])), 2);
            // R-B_SOURCING-43: the ten buckets per line (from the shares) and for the run
            $bk = []; foreach ($calc['products'] as $k => $r) { $bk[$k] = array_fill_keys(array_keys(LandedEngine::BUCKETS), 0.0); $bk[$k]['product_cost'] = $r['value']; foreach ($r['shares'] as $sh) $bk[$k][$sh['bucket']] = round($bk[$k][$sh['bucket']] + $sh['amount'], 2); }
            $bsum = fn (string $c) => round(array_sum(array_map(fn ($x) => $x[$c], $bk)), 2);
            $lc = DB::table('t_src_landed_cost')->insertGetId(['fk_id_ent' => $ent, 'lc_code' => Numbering::next('LC', $ent), 'fk_id_cycle' => $po->fk_id_cycle, 'fk_id_po' => $poId, 'product_cost' => $valAll, 'packaging_cost' => $bsum('packaging_cost'), 'inspection_cost' => $bsum('inspection_cost'), 'origin_cost' => $bsum('origin_cost'), 'freight_cost' => $bsum('freight_cost'),
                'insurance_cost' => $bsum('insurance_cost'), 'customs_duty' => $bsum('customs_duty'), 'destination_cost' => $bsum('destination_cost'), 'last_mile_cost' => $bsum('last_mile_cost'), 'other_cost' => $bsum('other_cost'), 'freight_method' => $method('FREIGHT'), 'duty_method' => $method('DUTY'), 'total_cost' => $totAll, 'accepted_qty' => $accAll, 'landed_cost_per_unit' => $accAll > 0 ? round($totAll / $accAll, 4) : 0,
                'created_by' => Context::userId(), 'f_active' => 1, 'created_at' => now(), 'run_version' => $ver, 'landed_status' => $final ? 'FINAL' : 'PROVISIONAL', 'loss_mode' => $loss, 'shares_total' => $shares, 'missing_value' => $missing, 'loss_total' => $lossTot,
                'warnings' => json_encode(['warnings' => $calc['warnings'], 'missing_by' => $missBy, 'applied' => $applyLots, 'waiting' => $applyLots ? null : $block,
                    'input' => array_intersect_key($d, array_flip(['freight', 'duty', 'other', 'freight_method', 'duty_method', 'loss']))])]);      // the typed amounts, so an automatic re-run keeps them
            foreach ($calc['products'] as $k => $r) DB::table('t_src_landed_lines')->insert(['fk_id_landed' => $lc, 'fk_id_product' => $k, 'product_value' => $r['value'], 'ordered_qty' => $prod[$k]['ordered'], 'accepted_qty' => $prod[$k]['has_grn'] ? $prod[$k]['accepted'] : $prod[$k]['ordered'], 'damaged_qty' => $prod[$k]['damaged'], 'missing_qty' => $prod[$k]['missing'],
                'extra_cost' => $r['extra'], 'total_cost' => $r['total'], 'unit_cost' => isset($keep[$k]) ? (float) $keep[$k]->override_unit_cost : $r['unit'], 'calc_unit_cost' => $r['unit'], 'loss_amount' => $r['loss'], 'shares_json' => json_encode($r['shares']), 'formula' => $r['formula']]
                + array_diff_key($bk[$k], ['product_cost' => 1]) + (isset($keep[$k]) ? ['override_unit_cost' => $keep[$k]->override_unit_cost, 'override_reason' => $keep[$k]->override_reason, 'override_status' => 'APPLIED', 'override_by' => $keep[$k]->override_by, 'override_at' => $keep[$k]->override_at] : []));
            // R-60: an applied run replaces every older one (kept, readable, SUPERSEDED); a version waiting after FINAL leaves the FINAL one in force
            if ($applyLots) DB::table('t_src_landed_cost')->where('f_active', 1)->where($scope)->whereNull('superseded_by')->where('id', '<>', $lc)->update(['superseded_by' => $lc, 'landed_status' => 'SUPERSEDED']);
            if ($hadFinal) Notify::toRight(LandedVersions::FINAL_RIGHT, 'SYSTEM', "New cost after FINAL: " . ($cyc ? "cycle {$cyc->cycle_code}" : "PO {$po->po_number}") . " landed cost v$ver " . ($final ? 'is FINAL by itself' : 'waits – ' . $block), $cyc ? '#/cycle/' . $cyc->id : '#/buying', (int) Context::userId());
            if (! $applyLots) return ['run' => (int) $lc, 'version' => $ver, 'status' => 'PROVISIONAL', 'applied' => false, 'waiting' => $block, 'to_stock' => 0.0, 'to_cost_of_sale' => 0.0, 'loss' => $lossTot, 'unit_cost' => $accAll > 0 ? round($totAll / $accAll, 4) : 0.0, 'lots' => 0, 'warnings' => $calc['warnings'],
                'products' => array_map(fn ($r) => ['unit' => $r['unit'], 'total' => $r['total'], 'loss' => $r['loss'], 'formula' => $r['formula'], 'shares' => $r['shares'], 'value' => $r['value'], 'units' => $r['units']], $calc['products'])];
            if ($loss === 'WRITE_OFF') foreach ($grnIds as $gid) { $cl = 0.0; foreach (DB::table('t_src_grn_lines')->where('fk_id_grn', $gid)->get() as $g) $cl += ((float) $g->damaged_qty + (float) $g->missing_qty) * (float) ($calc['products'][(int) $g->fk_id_product]['unit'] ?? 0);
                DB::table('t_src_grn')->where('id', $gid)->whereNull('claim_status')->update(['claim_base_amount' => round($cl, 2)]); }      // once the claim section is used, it keeps its own figures (R-56)      // the written-off cost goes onto the supplier claim of the GRN
            foreach (array_unique(array_map('intval', array_keys($missBy + $prevMissBy))) as $sid) if ($sid && round(($missBy[$sid] ?? 0) - (float) ($prevMissBy[$sid] ?? 0), 2) >= 0.01) self::applyAdvances($ent, $sid);      // audit 24-12: missing units raised what is owed – money paid ahead to the same supplier covers it
            foreach (array_keys($calc['products']) as $pid) DB::table('t_product_vendors')->where('id', $pid)->update(['landing_price' => round((float) DB::table('fin_lots')->where('fk_id_product', $pid)->where('source', '<>', 'DAMAGED')->orderByDesc('received_date')->orderByDesc('id')->value('unit_cost_gbp'), 4)]);
            EventBus::fire($final ? 'LANDED_FINAL' : 'LANDED_PROVISIONAL', 't_src_po', $poId, ['run' => $lc, 'to_stock' => $toStock, 'to_cost_of_sale' => $toCogs], $ent);
            return ['run' => (int) $lc, 'version' => $ver, 'status' => $final ? 'FINAL' : 'PROVISIONAL', 'applied' => true, 'to_stock' => $toStock, 'to_cost_of_sale' => $toCogs, 'loss' => $lossTot, 'unit_cost' => $accAll > 0 ? round($totAll / $accAll, 4) : 0.0, 'lots' => $n, 'warnings' => $calc['warnings'],
                'products' => array_map(fn ($r) => ['unit' => $r['unit'], 'total' => $r['total'], 'loss' => $r['loss'], 'formula' => $r['formula'], 'shares' => $r['shares'], 'value' => $r['value'], 'units' => $r['units']], $calc['products'])];
        });
    }

    // ---------------------------------------------------------------- reads

    /** Cycle workspace: header + the step bar (colour from data) + the records of each step. */
    public static function cycle(int $cycleId): array
    {
        $c = DB::table('t_src_cycles')->where('id', $cycleId)->where('fk_id_ent', Context::ent())->first() ?? abort(404, 'Cycle not found.');
        $rfqs = DB::table('t_src_rfq as q')->leftJoin('t_src_suppliers as s', 's.id', '=', 'q.fk_id_supplier')->leftJoin('cat_currency as cu', 'cu.id', '=', 'q.fk_id_currency')->where('q.fk_id_cycle', $cycleId)->where('q.f_active', 1)->orderBy('q.id')
            ->get(['q.id', 'q.rfq_code', 's.supplier_name as supplier', 'q.qty', 'q.moq', 'q.final_unit_price as price', 'cu.currency_code as currency', 'q.lead_time_days as lead_days', 'q.status', 'q.d_valid_until'])->all();
        $pos = DB::table('t_src_po as p')->leftJoin('t_src_suppliers as s', 's.id', '=', 'p.fk_id_supplier')->leftJoin('cat_currency as cu', 'cu.id', '=', 'p.fk_id_currency')->where('p.fk_id_cycle', $cycleId)->where('p.f_active', 1)->orderBy('p.id')
            ->get(['p.id', 'p.po_number', 's.supplier_name as supplier', 'p.po_date', 'p.po_total', 'cu.currency_code as currency', 'p.status', 'p.f_paid_in_full'])->all();
        $poIds = array_column($pos, 'id');
        $terms = DB::table('t_src_payment_terms')->whereIn('fk_id_po', $poIds ?: [0])->where('f_active', 1)->orderBy('fk_id_po')->orderBy('term_no')->get(['id', 'fk_id_po', 'milestone', 'planned_amount', 'paid_amount', 'remaining_amount', 'due_date', 'status'])->all();
        $ships = DB::table('t_src_shipments')->whereIn('fk_id_po', $poIds ?: [0])->where('f_active', 1)->orderBy('id')->get(['id', 'shipment_code', 'fk_id_po', 'planned_qty', 'etd', 'eta', 'actual_departure', 'actual_arrival', 'status'])->map(fn ($x) => (object) ((array) $x + SourcingBoard::chips($x, date('Y-m-d'))))->all();      /* R-B_SOURCING-29 customs / GRN chips */
        $grns = DB::table('t_src_grn')->where('fk_id_cycle', $cycleId)->where('f_active', 1)->orderBy('id')->get(['id', 'grn_number', 'fk_id_shipment', 'grn_date', 'units_received', 'damaged_units', 'missing_units', 'posting_status', 'claim_status'])->all();
        $lcs = DB::table('t_src_landed_cost')->whereIn('fk_id_po', $poIds ?: [0])->where('f_active', 1)->orderBy('id')->get(['id', 'lc_code', 'fk_id_po', 'freight_cost', 'customs_duty', 'other_cost', 'total_cost', 'landed_cost_per_unit', 'landed_status', 'run_version', 'superseded_by'])->all();
        $done = fn ($ok, $started) => $ok ? 'done' : ($started ? 'prog' : 'pend');
        $steps = [
            ['key' => 'rfq', 'name' => 'Quotes', 'state' => $done((bool) array_filter($rfqs, fn ($q) => $q->status === 'ACCEPTED') || $pos, (bool) $rfqs)],
            ['key' => 'po', 'name' => 'Purchase order', 'state' => $done((bool) array_filter($pos, fn ($p) => $p->status !== 'DRAFT'), (bool) $pos)],
            ['key' => 'pay', 'name' => 'Payments', 'state' => $done($terms && ! array_filter($terms, fn ($t) => $t->status !== 'PAID'), (bool) array_filter($terms, fn ($t) => $t->paid_amount > 0))],
            ['key' => 'ship', 'name' => 'Shipment', 'state' => $done($ships && ! array_filter($ships, fn ($s) => ! $s->actual_arrival), (bool) $ships)],
            ['key' => 'grn', 'name' => 'Receiving', 'state' => $done($grns && ! array_filter($grns, fn ($g) => $g->posting_status !== 'POSTED') && ! array_filter($pos, fn ($p) => $p->status !== 'RECEIVED'), (bool) $grns)],
            ['key' => 'lc', 'name' => 'Landed cost', 'state' => $done((bool) array_filter($lcs, fn ($l) => $l->landed_status === 'FINAL' && ! $l->superseded_by), (bool) $lcs)],
        ];
        $research = $c->fk_id_research ? DB::table('src_research')->where('id', $c->fk_id_research)->first(['id', 'research_code', 'title', 'est_margin_pct']) : null;
        foreach ($pos as $p) $p->duty_paid = SourcingExtras::dutyPaidForPo((int) $c->fk_id_ent, (int) $p->id);
        return ['cycle' => ['id' => $c->id, 'code' => $c->cycle_code, 'name' => $c->product_name, 'type' => $c->cycle_type, 'status' => $c->status, 'target_qty' => (float) $c->target_qty, 'date' => $c->sourcing_date],
            'research' => $research, 'products' => DB::table('t_src_cycle_products as cp')->leftJoin('t_product_vendors as p', 'p.id', '=', 'cp.fk_id_product')->where('cp.fk_id_cycle', $cycleId)->get(['cp.fk_id_product as id', 'p.SKU_VENDOR as sku', 'cp.product_name as name', 'cp.target_qty'])->all(),
            'steps' => $steps, 'rfqs' => $rfqs, 'pos' => $pos, 'terms' => $terms, 'shipments' => $ships, 'grns' => $grns, 'landed' => $lcs];
    }

    /** Buying dashboard numbers. */
    public static function dashboard(int $ent): array
    {
        $today = date('Y-m-d');
        $due = DB::table('t_src_payment_terms as t')->join('t_src_po as p', 'p.id', '=', 't.fk_id_po')->where('t.fk_id_ent', $ent)->where('t.f_active', 1)->where('t.status', '<>', 'PAID')->whereIn('p.status', ['CONFIRMED', 'SHIPPED', 'RECEIVED']);
        return [
            'research_open' => DB::table('src_research')->where('fk_id_ent', $ent)->whereIn('status', ['IDEA', 'RESEARCHING', 'SHORTLIST'])->count(),
            'cycles_open' => DB::table('t_src_cycles')->where('fk_id_ent', $ent)->where('f_active', 1)->whereNotIn('status', ['CLOSED', 'Closed', 'CANCELLED', 'Cancelled', 'COMPLETED', 'Completed'])->count(),
            'po_draft' => DB::table('t_src_po')->where('fk_id_ent', $ent)->where('f_active', 1)->where('status', 'DRAFT')->count(),
            'pay_due_count' => (clone $due)->where('t.due_date', '<=', $today)->count(),
            'pay_due_base' => round((clone $due)->where('t.remaining_amount', '>', 0)->get(['t.remaining_amount', 'p.exchange_rate', 'p.fk_id_currency', 'p.po_date'])->sum(fn ($t) => (float) $t->remaining_amount * Fx::used($t->exchange_rate, (int) $t->fk_id_currency, (string) $t->po_date, $ent)), 2),
            'in_transit' => DB::table('t_src_shipments')->where('fk_id_ent', $ent)->where('f_active', 1)->whereNull('actual_arrival')->count(),
            'overdue' => DB::table('t_src_shipments')->where('fk_id_ent', $ent)->where('f_active', 1)->whereNull('actual_arrival')->where('eta', '<', $today)->count(),
            'grn_to_post' => DB::table('t_src_grn')->where('fk_id_ent', $ent)->where('f_active', 1)->where('posting_status', '<>', 'POSTED')->count(),
            'lots_provisional' => DB::table('fin_lots')->where('company_id', $ent)->where('source', 'GRN')->where('landed_status', 'PROVISIONAL')->where('qty_left', '>', 0)->count(),
            'supplier_advances' => Ledger::balance($ent, '1300'), 'supplier_payables' => 0 - Ledger::balance($ent, '2000'),
        ];
    }

    // ---------------------------------------------------------------- helpers

    private static function research(int $id): object
    {
        return DB::table('src_research')->where('id', $id)->where('fk_id_ent', Context::ent())->first() ?? throw new \RuntimeException('Research not found.');
    }

    private static function po(int $id, bool $lock = false): object
    {
        $q = DB::table('t_src_po')->where('id', $id)->where('fk_id_ent', Context::ent());
        return ($lock ? $q->lockForUpdate() : $q)->first() ?? throw new \RuntimeException('Purchase order not found.');
    }

    private static function shippedQty(int $poLineId): float
    {
        return (float) DB::table('t_src_shipment_po_link as k')->join('t_src_shipments as s', 's.id', '=', 'k.fk_id_shipment')->where('k.fk_id_po_line', $poLineId)->where('k.f_active', 1)->where('s.f_active', 1)->sum('k.actual_qty');
    }

    /** Currency id for a code; the currency is added to the list the first time it is used. */
    public static function currencyId(?string $code): ?int
    {
        if (! $code) return null;
        $code = strtoupper($code);
        return (int) (DB::table('cat_currency')->where('currency_code', $code)->value('id') ?? DB::table('cat_currency')->insertGetId(['fk_id_ent' => Context::ent(), 'currency_code' => $code, 'currency_name' => $code, 'f_active' => 1, 'created_at' => now()]));
    }
}
