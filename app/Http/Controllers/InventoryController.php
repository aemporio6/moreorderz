<?php

namespace App\Http\Controllers;

use App\Services\Context;
use App\Services\InventoryHub;
use App\Services\Perm;
use Illuminate\Http\Request;

/** Owner 26-11 23:14: the Inventory screen and a product's story (reads only). */
class InventoryController extends Controller
{
    public function index(Request $r) { Perm::need($r->user(), 'stock.SEE'); return InventoryHub::page((int) Context::ent(), $r->user(), $r->only(['q', 'shop', 'marketplace', 'mode', 'owner', 'investor', 'state', 'children', 'sort', 'page', 'per', 'brand', 'category', 'supplier', 'kind', 'added', 'price', 'listed'])); }

    private function run(callable $fn) { try { return $fn(); } catch (\InvalidArgumentException|\RuntimeException $e) { return response()->json(['message' => $e->getMessage()], 422); } }

    /** What the action windows of a product offer: its places with stock, every place, its lots, the owners. */
    public function options(Request $r, int $id)
    {
        Perm::need($r->user(), 'stock.SEE'); $ent = (int) Context::ent(); \App\Services\FbaLedger::locations($ent);
        $here = \Illuminate\Support\Facades\DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->join('cat_inventory_locations as c', 'c.id', '=', 'b.fk_id_location')->where('l.fk_id_product', $id)->where('b.qty', '>', 0)
            ->groupBy('c.id', 'c.location_name')->selectRaw('c.id, c.location_name name, SUM(b.qty) qty')->get();
        $all = \Illuminate\Support\Facades\DB::table('cat_inventory_locations')->where('fk_id_ent', $ent)->where('f_active', 1)->whereIn('kind', ['WAREHOUSE', 'SHELF', 'BIN', 'FBA', 'THREE_PL', 'TRANSIT'])->orWhere(fn ($q) => $q->where('fk_id_ent', $ent)->where('f_active', 1)->whereNull('kind'))
            ->orderByRaw("FIELD(kind,'WAREHOUSE','FBA','THREE_PL','SHELF','BIN','TRANSIT')")->orderBy('location_name')->limit(400)->get(['id', 'location_name as name', 'kind']);
        $lots = \Illuminate\Support\Facades\DB::table('fin_lots')->where('fk_id_product', $id)->where('company_id', $ent)->where('qty_left', '>', 0)->orderBy('received_date')->get(['id', 'lot_code', 'qty_left', 'fk_id_owner', 'unit_cost_gbp', 'received_date'])
            ->map(fn ($l) => (array) $l + ['owner' => $l->fk_id_owner ? \App\Services\PartnerService::name((int) $l->fk_id_owner) : 'Company']);
        $owners = \Illuminate\Support\Facades\DB::table('fin_investor_agreements')->where('company_id', $ent)->distinct()->pluck('investor_id')->filter()->map(fn ($o) => ['id' => (int) $o, 'name' => \App\Services\PartnerService::name((int) $o)])->values();
        return ['here' => $here, 'all' => $all, 'lots' => $lots, 'owners' => $owners, 'can' => Perm::has($r->user(), 'stock.CHANGE')];
    }

    public function transfer(Request $r, int $id)
    {
        Perm::need($r->user(), 'stock.CHANGE'); $d = $r->validate(['from' => 'required|integer', 'to' => 'required|integer', 'qty' => 'required|integer|min:1', 'reason' => 'nullable|string|max:200']);
        return $this->run(function () use ($d, $id, $r) {
            $ent = (int) Context::ent(); $rows = \App\Services\StockService::transfer($ent, $id, (int) $d['qty'], (int) $d['from'], (int) $d['to'], $d['reason'] ?? 'Moved from Inventory', ['source_type' => 'INVENTORY']);
            $loc = fn ($l) => (string) (\Illuminate\Support\Facades\DB::table('cat_inventory_locations')->where('id', $l)->value('location_name') ?: '#' . $l);
            $sku = (string) \Illuminate\Support\Facades\DB::table('t_product_vendors')->where('id', $id)->value('SKU_VENDOR');      // THE BIG PLAN 1.6: a move can be moved back (the same lots)
            $undo = \App\Services\Undo::offer('stock_move', "Moved {$d['qty']} × $sku from " . $loc((int) $d['from']) . ' to ' . $loc((int) $d['to']), ['ent' => $ent, 'product' => $id, 'from' => (int) $d['from'], 'to' => (int) $d['to'], 'rows' => $rows], $r->user());
            return ['rows' => $rows, 'message' => 'Moved – the ledger has both lines.', 'undo' => $undo];
        });
    }

    public function owner(Request $r, int $id)
    {
        Perm::need($r->user(), 'stock.CHANGE'); $d = $r->validate(['lot' => 'required|integer', 'qty' => 'required|integer|min:1', 'to' => 'required|integer|min:0']);
        abort_unless(\Illuminate\Support\Facades\DB::table('fin_lots')->where('id', $d['lot'])->where('fk_id_product', $id)->exists(), 404);
        return $this->run(fn () => ['lot' => \App\Services\StockService::transferOwnership((int) Context::ent(), (int) $d['lot'], (int) $d['qty'], (int) $d['to']), 'message' => 'The owner is changed for those units (a new lot keeps the cost and date).']);
    }

    public function fbaRecon(Request $r) { Perm::need($r->user(), 'stock.SEE'); $s = Perm::shops($r->user()); return \App\Services\FbaLedger::recon((int) Context::ent(), $r->query('shop') ? (int) $r->query('shop') : null, $s); }
    /** R-D-45 the Inventory setup page. */
    public function setup(Request $r) { Perm::need($r->user(), 'stock.SEE'); return \App\Services\InventorySetup::page((int) Context::ent()); }
    public function setupReason(Request $r, string $kind) { return $this->run(fn () => \App\Services\InventorySetup::reason($kind, $r->only(['id', 'name', 'active']), $r->user())); }

    /** R-D-42 the product's purchases (PO lines + lots). */
    public function purchases(Request $r, int $id) { abort_unless(Perm::has($r->user(), 'stock.SEE') || Perm::has($r->user(), 'buying.SEE'), 403); $x = \App\Services\ProductHub::purchases((int) Context::ent(), $id);
        if (! \App\Services\InvoiceReports::canMargin((int) Context::ent(), $r->user())) { foreach ($x['lots'] as &$l) $l['unit_cost'] = null; unset($l); foreach ($x['pos'] as &$p) { $p['unit_price'] = null; $p['total'] = null; } unset($p); $x['summary']['avg_cost'] = null; $x['summary']['last_price'] = null; }
        return $x; }

    /** Owner 27-11 02:31: the product's vault. */
    public function vault(Request $r, int $id) { Perm::need($r->user(), 'stock.SEE'); return $this->run(fn () => \App\Services\ProductVault::page((int) Context::ent(), $id)); }
    public function vaultAsset(Request $r, int $id) { Perm::need($r->user(), 'form:' . (\App\Services\RecordService::formOfTable('t_product_vendors') ?: 't_product_vendor') . ':EDIT'); return $this->run(fn () => \App\Services\ProductVault::change((int) Context::ent(), $id, $r->only(['kind', 'marketplace', 'main', 'remove']), $r->user())); }

    /** Owner 27-11 02:31: packaging worked out – a product (with ?qty=) or a whole PO. */
    public function packaging(Request $r, int $id) { Perm::need($r->user(), 'stock.SEE'); return $this->run(fn () => \App\Services\Packaging::product($id, $r->query('qty') !== null ? (float) $r->query('qty') : null)); }
    public function packagingPo(Request $r, int $id) { abort_unless(Perm::has($r->user(), 'buying.SEE') || Perm::has($r->user(), 'stock.SEE'), 403); return $this->run(fn () => \App\Services\Packaging::po((int) Context::ent(), $id)); }

    /** Owner 24-12 18:17: the stock goes to the marketplaces by itself. */
    public function stockSend(Request $r) { return $this->run(fn () => \App\Services\StockSend::overview((int) Context::ent(), $r->user())); }
    public function stockSendShop(Request $r, int $shop) { return $this->run(fn () => \App\Services\StockSend::one((int) Context::ent(), $shop, $r->user())); }
    public function stockSendStop(Request $r) { return $this->run(fn () => \App\Services\StockSend::stop($r->boolean('on'), (int) Context::ent(), $r->user())); }
    public function stockSendAct(Request $r, int $shop) { return $this->run(fn () => \App\Services\StockSend::act((int) Context::ent(), $shop, strtoupper((string) $r->input('do')), $r->only(['stage', 'listings']), $r->user())); }

    /** Inventory (d) rest: each shop's quantity against what we can sell. */
    public function shopCheck(Request $r) { Perm::need($r->user(), 'stock.SEE'); return \App\Services\ShopStockCheck::rows((int) Context::ent(), $r->user(), $r->query('shop') ? (int) $r->query('shop') : null, strtoupper((string) $r->query('state', ''))); }
    public function fbaLink(Request $r) { $d = $r->validate(['shop' => 'required|integer', 'sku' => 'required|string|max:100', 'product' => 'required|integer']); return $this->run(fn () => \App\Services\FbaLedger::link((int) Context::ent(), $r->user(), (int) $d['shop'], $d['sku'], (int) $d['product'])); }
    public function families(Request $r) { Perm::need($r->user(), 'stock.SEE'); return ['families' => \App\Services\FamilyGroup::suggest((int) Context::ent()), 'can' => Perm::has($r->user(), 'stock.variations')]; }      // owner 03-12
    public function familyGroup(Request $r) { $d = $r->validate(['code' => 'required|string|max:100']); return $this->run(fn () => \App\Services\FamilyGroup::group((int) Context::ent(), $d['code'], $r->user())); }
    public function familyUngroup(Request $r) { $d = $r->validate(['parent' => 'required|integer', 'ids' => 'required|array', 'ids.*' => 'integer']); return $this->run(fn () => \App\Services\FamilyGroup::ungroup((int) Context::ent(), (int) $d['parent'], $d['ids'], $r->user())); }
    // owner 03-12: the Seller Central reports dropped on one screen
    public function amzReports(Request $r) { Perm::need($r->user(), 'orders.ENTER'); return \App\Services\AmazonReports::page((int) Context::ent(), $r->user()); }
    public function amzReportsRead(Request $r)
    {
        Perm::need($r->user(), 'orders.ENTER'); $r->validate(['files' => 'required|array|max:6', 'files.*' => 'file|max:30720']);
        return $this->run(fn () => \App\Services\AmazonReports::hold((int) Context::ent(), array_map(fn ($f) => [$f->getRealPath(), $f->getClientOriginalName()], $r->file('files'))));
    }
    public function amzReportsLoad(Request $r)
    {
        Perm::need($r->user(), 'orders.ENTER'); $d = $r->validate(['token' => 'required|string|size:24', 'shop' => 'required|integer', 'brands' => 'nullable|array', 'save' => 'nullable|boolean']);
        abort_unless(in_array((int) $d['shop'], array_column(\App\Services\AmazonReports::page((int) Context::ent(), $r->user())['shops'], 'id'), true), 422, 'Choose one of the Amazon shops.');
        return $this->run(fn () => \App\Services\AmazonReports::load((int) Context::ent(), (int) $d['shop'], $d['token'], (array) ($d['brands'] ?? []), empty($d['save'])));
    }
    public function fbaBook(Request $r) { return $this->run(fn () => \App\Services\FbaLedger::book((int) Context::ent(), $r->user(), (array) $r->input('lines', []), $r->input('from', 'adjust'))); }

    public function story(Request $r, int $id)
    {
        Perm::need($r->user(), 'stock.SEE');
        try { return InventoryHub::story((int) Context::ent(), $r->user(), $id); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 403); }
    }
}
