<?php

namespace App\Http\Controllers;

use App\Services\Context;
use App\Services\Perm;
use App\Services\ReturnAbuse;
use Illuminate\Http\Request;

/** Batch 7e-222 Core screens: buyer / return-abuse list (MR-1544). */
class CoreExtrasController extends Controller
{
    private function ent(): int { return (int) Context::ent(); }

    public function returnAbuse(Request $r)
    {
        Perm::need($r->user(), 'orders.saleRefund');
        $d = ReturnAbuse::scan($this->ent()); $see = Perm::has($r->user(), 'orders.dsSeeContact');
        foreach ($d['rows'] as &$x) { if (! $see) { $x['name'] = mb_substr($x['name'], 0, 1) . '•••'; $x['postcode'] = mb_substr($x['postcode'], 0, 3) . '•••'; } unset($x['key']); } unset($x);
        return $d + ['can_see_contact' => $see];
    }

    public function returnAbuseCheck(Request $r, int $sale) { Perm::need($r->user(), 'orders.SEE'); return ['warning' => ReturnAbuse::warning($this->ent(), $sale)]; }

    public function whatsNew(Request $r) { return \App\Services\Features::page($this->ent(), $r->user()); }      // MR-1542
    public function featureSet(Request $r)
    {
        try { \App\Services\Features::set($this->ent(), (string) $r->input('code'), $r->boolean('on'), $r->user()); return ['message' => 'Saved']; }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    /** MR-1536 marketplace fee check. */
    public function feeCheck(Request $r)
    {
        Perm::need($r->user(), 'money.SEE'); $ym = preg_match('/^\d{4}-\d{2}$/', (string) $r->query('ym')) ? $r->query('ym') : date('Y-m', strtotime('first day of last month'));
        $d = \App\Services\FeeCheck::month($this->ent(), $ym, $r->query('shop') ? (int) $r->query('shop') : null);
        $d['shops'] = \Illuminate\Support\Facades\DB::table('t_branches')->where('fk_id_ent', $this->ent())->whereIn('id', array_unique(array_merge(array_column($d['rows'], 'shop'), $d['no_rate_shops'])) ?: [0])->pluck('shop_no', 'id');
        foreach ($d['rows'] as &$x) unset($x['line_ids']); unset($x);
        return $d;
    }

    public function feeProof(Request $r)
    {
        Perm::need($r->user(), 'money.SEE'); $ym = (string) $r->query('ym'); $shop = (int) $r->query('shop');
        abort_unless(preg_match('/^\d{4}-\d{2}$/', $ym) && $shop, 422, 'Month and shop are needed.');
        return response(\App\Services\FeeCheck::proof($this->ent(), $ym, $shop), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => "attachment; filename=\"fee_overcharges_{$shop}_{$ym}.csv\""]);
    }

    /** MR-1262 the importer recommends where a file goes (reads only; nothing is saved). */
    public function importRecommend(Request $r)
    {
        $r->validate(['file' => 'required|file|max:20480']); $f = $r->file('file');
        try { return \App\Services\Importer::recommend($f->getRealPath(), (string) $f->getClientOriginalName()); }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function sandbox(Request $r) { try { return \App\Services\Sandbox::create($r->user()); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }      // MR-1541

    /** Owner 18-12: real files into the PRACTICE copy (only there) – keep the files, see what each is, load the eBay orders reports month by month. */
    private function pd(callable $f) { try { return $f(); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    public function mail(Request $r) { return $this->pd(fn () => \App\Services\MailIntake::page($r->user(), $r->query())); }      // owner 19-12: the company mailbox, read only
    public function mailDone(Request $r, int $id) { return $this->pd(fn () => \App\Services\MailIntake::done($id, (bool) $r->input('done', true), (string) $r->input('note', ''))); }
    public function mailLink(Request $r, int $id) { return $this->pd(fn () => \App\Services\MailIntake::link($id, $r->input('shop') ? (int) $r->input('shop') : null, (bool) $r->input('remember'))); }
    public function mailJunk(Request $r, int $id) { return $this->pd(fn () => \App\Services\MailIntake::junk($id, (bool) $r->input('junk', true), (bool) $r->input('remember'))); }
    public function mailRule(Request $r, ?int $id = null) { return $this->pd(fn () => \App\Services\MailIntake::saveRule($r->user(), $r->all(), $id)); }
    public function grants(Request $r, int $id) { if (! \App\Services\SecretLock::realOwner($r->user()) && ! \App\Services\Perm::has($r->user(), 'admin.permissions')) return response()->json(['message' => 'Only the Owner.'], 403); return \App\Services\AccessGrants::forPerson($id); }      // owner 19-12 19:38: access for a while
    public function grantGive(Request $r) { return $this->pd(fn () => \App\Services\AccessGrants::give($r->user(), (int) $r->input('user_id'), (string) $r->input('kind'), $r->input('value') !== null ? (string) $r->input('value') : null, $r->input('until') ?: null, $r->input('hours') !== null && $r->input('hours') !== '' ? (float) $r->input('hours') : null, (string) $r->input('reason', ''), $r->input('from') ?: null)); }
    public function grantEnd(Request $r, int $id) { return $this->pd(fn () => \App\Services\AccessGrants::end($r->user(), $id, (string) $r->input('note', ''))); }
    public function mailBody(Request $r, int $id) { return $this->pd(fn () => \App\Services\MailIntake::body($r->user(), $id)); }      // owner 19-12: click → the whole email
    // owner 20-12: partner capital by ventures (claude/PARTNER_CAPITAL_DESIGN.md)
    public function pcPage(Request $r) { return \App\Services\PartnerCapital::page($r->user(), $this->ent(), $r->query()); }
    public function phShow(Request $r) { \App\Services\PartnerCapital::canRead($r->user()); return \App\Services\PartnerHoldings::show($this->ent(), $r->query('date'), \App\Services\PartnerService::partnerOfUser((int) $r->user()->id) ?: null); }
    public function phAdd(Request $r) { return $this->pd(fn () => \App\Services\PartnerHoldings::add($r->user(), $this->ent(), $r->all())); }
    public function phReverse(Request $r, int $id) { return $this->pd(fn () => \App\Services\PartnerHoldings::reverse($r->user(), $this->ent(), $id, (string) $r->input('why', ''))); }
    public function phPull(Request $r, int $id) { return $this->pd(fn () => \App\Services\PartnerHoldings::pull($r->user(), $this->ent(), $id)); }
    public function ppShow(Request $r) { return \App\Services\PartnerPay::show($r->user(), $this->ent()); }
    public function ppCourier(Request $r) { return \App\Services\PartnerCourier::show($r->user(), $this->ent()); }
    public function ppCourierFile(Request $r) { $r->validate(['file' => 'required|file|max:20480']); return $this->pd(fn () => \App\Services\PartnerCourier::file($r->user(), $this->ent(), $r->file('file')->getRealPath())); }
    public function peFile(Request $r) { $x = \App\Services\PartnerExport::file($r->user(), $this->ent()); return response($x['body'], 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => 'attachment; filename="' . $x['name'] . '"']); }
    public function pbShow(Request $r) { return $this->pd(fn () => \App\Services\PartnerBleed::show($r->user(), $this->ent(), $r->query())); }
    public function pbDo(Request $r, string $what)
    {
        $u = $r->user(); $e = $this->ent(); $B = \App\Services\PartnerBleed::class; $rows = $r->has('rows') ? (array) $r->input('rows', []) : [$r->all()];
        return $this->pd(fn () => match ($what) { 'rate' => $B::setRates($u, $e, $rows), 'item', 'loss' => $B::save($u, $e, $what, $rows), 'out-item', 'out-loss' => $B::takeOut($u, $e, substr($what, 4), (array) $r->input('ids', []), (string) $r->input('why', '')), 'pull' => $B::pull($u, $e, (string) $r->input('from', ''), (string) $r->input('to', '')) });
    }
    public function ppPeriods(Request $r) { return \App\Services\PartnerPeriods::show($r->user(), $this->ent()); }
    public function ppDo(Request $r, string $what, ?int $id = null)
    {
        $u = $r->user(); $e = $this->ent(); $d = $r->all(); $P = \App\Services\PartnerPay::class;
        return $this->pd(fn () => match ($what) {
            'person' => $P::savePerson($u, $e, $d, $id), 'rule' => $P::saveRule($u, $e, $d, $id), 'preview' => $P::preview($u, $e, $d), 'cost' => $P::saveCost($u, $e, $d, $id), 'figure' => $P::saveFigure($u, $e, $d), 'figures' => $P::pullFigures($u, $e),
            'out-rule' => $P::takeOut($u, $e, 'rule', (int) $id, (string) $r->input('why', '')), 'adjust' => $P::saveAdjust($u, $e, $d), 'out-adjust' => $P::takeOut($u, $e, 'adjust', (int) $id, (string) $r->input('why', '')), 'cost-state' => $P::costState($u, $e, (array) $r->input('ids', []), (string) $r->input('state', '')), 'out-cost' => $P::takeOut($u, $e, 'cost', (int) $id, (string) $r->input('why', '')), 'book' => $P::book($u, $e, $r->boolean('preview')), 'check' => $P::saveCheck($u, $e, $d),
            'courier-read' => \App\Services\PartnerCourier::pull($u, $e, (string) $r->input('from', date('Y-01-01'))), 'courier-price' => \App\Services\PartnerCourier::setPrice($u, $e, $d), 'courier-line' => \App\Services\PartnerCourier::linePrice($u, $e, (array) $r->input('ids', []), $r->input('price')), 'courier-account' => \App\Services\PartnerCourier::setAccount($u, $e, (array) $r->input('ids', []), (string) $r->input('account', '')),
            'close-preview' => \App\Services\PartnerPeriods::preview($u, $e, (string) $r->input('month', '')), 'close' => \App\Services\PartnerPeriods::close($u, $e, (string) $r->input('month', ''), (string) $r->input('note', '')), 'open' => \App\Services\PartnerPeriods::open($u, $e, (int) $id, (string) $r->input('why', '')) });
    }
    public function pcVenture(Request $r, ?int $id = null) { return $this->pd(fn () => \App\Services\PartnerCapital::saveVenture($r->user(), $this->ent(), $r->all(), $id)); }
    public function pcMember(Request $r, ?int $id = null) { return $this->pd(fn () => \App\Services\PartnerCapital::saveMember($r->user(), $this->ent(), $r->all(), $id)); }
    public function pcEvent(Request $r) { return $this->pd(fn () => \App\Services\PartnerCapital::addEvent($r->user(), $this->ent(), $r->all())); }
    public function pcReverse(Request $r, int $id) { return $this->pd(fn () => \App\Services\PartnerCapital::reverse($r->user(), $this->ent(), $id, (string) $r->input('why', ''))); }
    public function pcPull(Request $r, int $id) { return $this->pd(fn () => \App\Services\PartnerCapital::pullProfit($r->user(), $this->ent(), $id, (string) $r->input('from', '2026-01-01'), (string) $r->input('to', date('Y-m-d')))); }
    public function pcProduct(Request $r, ?int $id = null) { return $this->pd(fn () => \App\Services\PartnerCapital::saveProduct($r->user(), $this->ent(), $r->all(), $id)); }
    public function pcCash(Request $r) { return $this->pd(fn () => \App\Services\PartnerCapital::addCash($r->user(), $this->ent(), $r->all())); }
    public function pcCashReverse(Request $r, int $id) { return $this->pd(fn () => \App\Services\PartnerCapital::reverseCash($r->user(), $this->ent(), $id, (string) $r->input('why', ''))); }
    public function pcCashMark(Request $r, int $id) { return $this->pd(fn () => \App\Services\PartnerCapital::markCash($r->user(), $this->ent(), $id, (string) $r->input('kind', 'TRADE'))); }
    public function pcBank(Request $r, int $id) { return $this->pd(fn () => \App\Services\PartnerCapital::pullBank($r->user(), $this->ent(), $id)); }
    public function pcFund(Request $r, int $id) { return $this->pd(fn () => \App\Services\PartnerCapital::makeFunding($r->user(), $this->ent(), $id)); }
    public function pcOwnerPull(Request $r) { return $this->pd(fn () => \App\Services\PartnerCapital::pullOwnerSales($r->user(), $this->ent())); }
    public function pcOwnerSale(Request $r) { return $this->pd(fn () => \App\Services\PartnerCapital::saveOwnerSale($r->user(), $this->ent(), $r->all())); }
    public function pcTreatment(Request $r, int $id) { return $this->pd(fn () => \App\Services\PartnerCapital::switchTreatment($r->user(), $this->ent(), $id, (string) $r->input('treatment', ''), $r->filled('owner_share_pct') ? (float) $r->input('owner_share_pct') : null)); }
    public function pcParty(Request $r) { return $this->pd(fn () => \App\Services\PartnerCapital::newParty($r->user(), $this->ent(), $r->all())); }
    public function marks(Request $r) { return \App\Services\PageMarks::list($r->user(), $this->ent(), (string) $r->query('route', '#/')); }      // owner 20-12: marks on any screen
    public function markPut(Request $r) { return $this->pd(fn () => \App\Services\PageMarks::put($r->user(), $this->ent(), $r->all())); }
    public function markDone(Request $r, int $id) { return $this->pd(fn () => \App\Services\PageMarks::done($r->user(), $this->ent(), $id)); }
    public function ratesOn(Request $r) { return \App\Services\PageMarks::ratesOn($this->ent(), (string) $r->query('date', date('Y-m-d'))); }
    public function valueUses(Request $r) { $out = []; foreach (array_slice((array) $r->input('items', []), 0, 20) as $it) $out[] = ['field' => $it['field'] ?? null, 'old' => $it['old'] ?? ''] + \App\Services\ValueUse::find($this->ent(), (string) $r->input('table', ''), $r->input('id') ? (int) $r->input('id') : null, (string) ($it['column'] ?? $it['field'] ?? ''), (string) ($it['old'] ?? '')); return ['items' => $out]; }      // owner 20-12 04:18
    public function valueReplace(Request $r) { return $this->pd(fn () => \App\Services\ValueUse::replace($r->user(), $this->ent(), (string) $r->input('old', ''), (string) $r->input('new', ''), (array) $r->input('places', []))); }
    public function pcWhatIfClear(Request $r) { return $this->pd(fn () => \App\Services\PartnerCapital::clearWhatIf($r->user(), $this->ent(), (int) $r->input('scenario', 1))); }
    public function pcSplit(Request $r) { return $this->pd(fn () => $r->boolean('preview') ? \App\Services\PartnerCapital::splitPreview($this->ent(), $r->all()) : \App\Services\PartnerCapital::splitCost($r->user(), $this->ent(), $r->all())); }
    public function pcSnapshot(Request $r) { return $this->pd(fn () => \App\Services\PartnerCapital::saveSnapshot($r->user(), $this->ent(), (array) $r->input('data', []), (string) $r->input('title', 'Partner Audit 2026'), (string) $r->input('source', ''))); }
    public function pushKey() { return ['key' => \App\Services\WebPush::publicKey()]; }      // Rule 0: free phone notifications
    public function pushOn(Request $r) { return $this->pd(fn () => \App\Services\WebPush::subscribe($r->user(), (array) $r->input('subscription', []), (string) $r->userAgent())); }
    public function pushOff(Request $r) { return \App\Services\WebPush::unsubscribe($r->user(), (string) $r->input('endpoint', '')); }
    public function mailHistory(Request $r) { return $this->pd(fn () => \App\Services\MailIntake::askHistory($r->user(), (int) ($r->input('days') ?: 90))); }      // Rule 0: older emails on request
    public function mailTick(Request $r) { return $this->pd(fn () => \App\Services\MailIntake::tick((array) $r->input('ids', []), (bool) $r->input('done', true))); }
    public function mailPull(Request $r) { if (! in_array((string) $r->user()->role_code, ['OWNER', 'MANAGER'], true)) return response()->json(['message' => 'Only the Owner or a manager.'], 422); if (PHP_SAPI !== 'cli') @set_time_limit(300); return \App\Services\MailIntake::pull(); }
    public function vaScores(Request $r) { return $this->pd(fn () => \App\Services\MonthTeam::scores($r->user(), (int) ($r->query('months') ?: 3))); }      // owner 19-12: Audit Desk's VA scores, reminders, lock all clean
    public function vaChase(Request $r) { return $this->pd(fn () => \App\Services\MonthTeam::chase($r->user(), $r->query('month'))); }
    public function lockAllClean(Request $r) { if (PHP_SAPI !== 'cli') @set_time_limit(300); return $this->pd(fn () => \App\Services\MonthTeam::lockAllClean($r->user(), (string) $r->input('note', ''), (bool) $r->input('apply'))); }
    public function skuCentre(Request $r) { return $this->pd(fn () => \App\Services\SkuCentre::overview($r->user(), $r->query())); }
    public function skuCentreProblems(Request $r) { return $this->pd(fn () => \App\Services\SkuCentre::problems($r->user())); }
    public function skuCentreFill(Request $r) { return $this->pd(fn () => \App\Services\SkuCentre::fill($r->user(), $r->all())); }
    public function skuSheetOpening(Request $r) { $r->validate(['file' => 'required|file|max:20480']); $f = $r->file('file'); if (PHP_SAPI !== 'cli') @set_time_limit(300); return $this->pd(fn () => \App\Services\SkuSheet::opening($r->user(), $f->getRealPath(), (string) $f->getClientOriginalName(), (bool) $r->input('apply'))); }      // owner 19-12: a stock sheet's QTY as opening stock
    public function skuCentreSheet(Request $r) { $r->validate(['file' => 'required|file|max:20480']); $f = $r->file('file'); if (PHP_SAPI !== 'cli') @set_time_limit(300); return $this->pd(fn () => \App\Services\SkuSheet::check($r->user(), $f->getRealPath(), (string) $f->getClientOriginalName(), (int) $r->input('shop'), $r->boolean('apply'), $r->boolean('make'), $r->boolean('all'))); }
    public function skuCodes(Request $r) { return $this->pd(fn () => \App\Services\SkuCodes::list($r->user())); }
    public function skuCodesSave(Request $r) { return $this->pd(fn () => \App\Services\SkuCodes::save($r->user(), $r->all())); }
    public function skuSheetDecide(Request $r) { return $this->pd(fn () => \App\Services\SkuSheet::decide($r->user(), $r->all())); }
    public function acctMerge(Request $r, int $id, int $into) { return $this->pd(fn () => \App\Services\AccountRegister::merge($r->user(), $id, $into)); }
    public function skuScan(Request $r) { return $this->pd(fn () => \App\Services\SkuScan::list($r->user(), $r->query())); }
    public function skuScanDecide(Request $r) { return $this->pd(fn () => \App\Services\SkuScan::decide($r->user(), $r->all())); }
    public function skuCentreCheck(Request $r) { return $this->pd(fn () => ['found' => \App\Services\SkuCentre::check($r->user(), $r->all())]); }
    public function skuCentreSuggest(Request $r, int $id, int $shop) { return $this->pd(function () use ($r, $id, $shop) { \App\Services\SkuCentre::check($r->user(), []); return \App\Services\SkuCentre::suggest($id, $shop); }); }
    public function skuCentreAdd(Request $r, int $id) { return $this->pd(fn () => \App\Services\SkuCentre::add($r->user(), $id, $r->all())); }
    public function acctSheet(Request $r) { $r->validate(['file' => 'required|file|max:20480']); $f = $r->file('file'); return $this->pd(fn () => \App\Services\AccountLocker::fromSheet($r->user(), $f->getRealPath(), (string) $f->getClientOriginalName(), $r->boolean('apply'))); }
    public function acctLines(Request $r, int $id) { return $this->pd(fn () => \App\Services\AccountLocker::items($r->user(), $id)); }
    public function acctOpen(Request $r, int $id) { try { $x = \App\Services\AccountLocker::open($r, $r->user(), $id); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } return isset($x['step']) ? response()->json($x['step'], 428) : response()->json($x)->header('Cache-Control', 'no-store'); }
    public function acctRegister(Request $r) { return $this->pd(fn () => \App\Services\AccountRegister::overview($r->user())); }
    public function acctRegisterFromShops(Request $r) { return $this->pd(fn () => \App\Services\AccountRegister::fromShops($r->user())); }
    public function acctRegisterSave(Request $r, int $id) { return $this->pd(fn () => \App\Services\AccountRegister::save($r->user(), $id, $r->all())); }
    public function acctRegisterBank(Request $r, int $id) { return $this->pd(fn () => \App\Services\AccountRegister::askBank($r->user(), $id, $r->all())); }
    public function acctRegisterDecide(Request $r, int $id) { return $this->pd(fn () => \App\Services\AccountRegister::decideBank($r->user(), $id, $r->boolean('ok'))); }
    public function practiceFiles(Request $r) { return $this->pd(fn () => ['files' => \App\Services\PracticeData::files($r->user()), 'report' => \App\Services\PracticeData::report($r->user()), 'shops' => \App\Services\PracticeData::ebayShops(), 'all_shops' => \App\Services\PracticeData::allShops(), 'money' => \App\Services\PracticeData::moneyReport($r->user()), 'supplier' => \App\Services\PracticeData::supplierReport($r->user())]); }
    public function practiceDrop(Request $r) { $r->validate(['file' => 'required|file']); $f = $r->file('file'); return $this->pd(fn () => \App\Services\PracticeData::drop($f->getRealPath(), (string) $f->getClientOriginalName(), $r->user())); }
    public function practiceLoadEbay(Request $r) { if (PHP_SAPI !== 'cli') @set_time_limit(900); return $this->pd(function () use ($r) { $l = \App\Services\PracticeData::loadEbayOrders($r->user(), $r->boolean('apply'), array_map('intval', (array) $r->input('shops', [])), array_map('strval', (array) $r->input('done', [])), $r->boolean('slice') ? 20 : 0); return ['lines' => $l, 'more' => \App\Services\PracticeData::$more]; }); }

    public function practiceBuyNotes(Request $r) { if (PHP_SAPI !== 'cli') @set_time_limit(900); return $this->pd(function () use ($r) { $s = \App\Services\PracticeData::readBuyNotes($r->user(), $r->boolean('apply')); return ['stats' => $s, 'message' => ($s['apply'] ? 'Bought-from filled on ' : 'Would fill bought-from on ') . $s['filled'] . ' of ' . $s['lines'] . ' drop-shipping lines · supplier from the SKU only ' . $s['supplier_only'] . ' · no note ' . $s['no_note'] . ' · note not read ' . $s['not_read'] . ' · supplier code not known ' . $s['unknown_supplier'] . '.']; }); }
    public function practiceLoadMoney(Request $r) { if (PHP_SAPI !== 'cli') @set_time_limit(900); @ini_set('memory_limit', '1024M'); return $this->pd(function () use ($r) { $l = \App\Services\PracticeData::loadMoney($r->user(), $r->boolean('apply'), array_map('intval', (array) $r->input('shops', [])), array_map('strval', (array) $r->input('done', [])), $r->boolean('slice') ? 20 : 0); return ['lines' => $l, 'more' => \App\Services\PracticeData::$more]; }); }
    public function practiceLoadAudit(Request $r) { if (PHP_SAPI !== 'cli') @set_time_limit(900); return $this->pd(fn () => ['lines' => \App\Services\PracticeData::loadEbayAudit($r->user(), $r->boolean('apply'), array_map('intval', (array) $r->input('shops', [])))]); }

    /** MR-1266 / MR-1418 documents of any record. */
    private function docRight(Request $r, string $key, string $act): void { abort_unless(\App\Services\Registry::exists($key), 404, 'Unknown form.'); Perm::need($r->user(), "form:$key:$act"); }
    private function docRun(callable $fn) { try { return $fn(); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    public function docs(Request $r, string $key, int $id) { $this->docRight($r, $key, 'VIEW'); \App\Services\RecordService::mayOpen($key, $id); return \App\Services\Documents::forRecord($this->ent(), $key, $id); }
    public function docAdd(Request $r, string $key, int $id) { $this->docRight($r, $key, 'EDIT'); \App\Services\RecordService::mayOpen($key, $id); return $this->docRun(fn () => \App\Services\Documents::add($this->ent(), $key, $id, $r->all(), $r->user())); }
    private function docItemRight(Request $r, int $doc): void
    {
        $keys = \Illuminate\Support\Facades\DB::table('sys_document_links')->where('fk_id_document', $doc)->pluck('entity')->all(); abort_unless($keys, 404, 'Document not found.');
        foreach ($keys as $k) if (Perm::has($r->user(), "form:$k:EDIT")) return; abort(403, 'You may not change this document.');
    }
    public function docEdit(Request $r, int $doc) { $this->docItemRight($r, $doc); return $this->docRun(fn () => \App\Services\Documents::edit($this->ent(), $doc, $r->all())); }
    public function docVersion(Request $r, int $doc) { $this->docItemRight($r, $doc); return $this->docRun(fn () => \App\Services\Documents::version($this->ent(), $doc, $r->all(), $r->user())); }
    public function docRemove(Request $r, int $doc) { $this->docItemRight($r, $doc); return $this->docRun(fn () => \App\Services\Documents::remove($this->ent(), $doc)); }

    /** MR-1539 where a record came from (file + row, old tool row, GRN / PO, journals). */
    public function lineage(Request $r, string $key, int $id) { abort_unless(\App\Services\Registry::exists($key), 404, 'Unknown form.'); Perm::need($r->user(), "form:$key:VIEW"); \App\Services\RecordService::mayOpen($key, $id); return \App\Services\Lineage::of((string) \App\Services\Registry::table($key), $id, $this->ent()); }

    /** Owner 26-11: MY TOOL purchase history into Old purchases – check (writes nothing), then import (Owner). */
    public function mytool(Request $r)
    {
        abort_unless(($r->user()->role_code ?? '') === 'OWNER', 403, 'Only the Owner loads the MY TOOL data.');
        $r->validate(['file' => 'required|file|max:30720']); $json = (string) file_get_contents($r->file('file')->getRealPath());
        try { return $r->boolean('apply') ? \App\Services\MyToolImport::import($this->ent(), $json, $r->user()) : \App\Services\MyToolImport::check($this->ent(), $json); }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    /** MR-0941 / R-D-18 record inspector (Owner): every stored column of a record as it is in the database – secrets masked by the vault, money hidden without the right. */
    public function inspect(Request $r, string $key, int $id)
    {
        abort_unless(($r->user()->role_code ?? '') === 'OWNER', 403, 'Only the Owner opens the record inspector.');
        $t = \App\Services\Registry::table($key); abort_unless($t, 404, 'Unknown form.');
        $row = \Illuminate\Support\Facades\DB::table($t)->where(\App\Services\Registry::pk($t), $id)->first(); abort_unless($row, 404, 'Record not found.');
        $row = \App\Services\Vault::maskRow($t, (array) $row);
        foreach ($row as $k => $v) if (preg_match('/pass(word)?|secret|token|api_?key|pin\b|cvv/i', $k) && $v !== null && $v !== '') $row[$k] = '••••••';
        return ['table' => $t, 'columns' => array_map(fn ($k, $v) => ['column' => $k, 'value' => is_string($v) && mb_strlen($v) > 500 ? mb_substr($v, 0, 500) . '…' : $v], array_keys($row), array_values($row))];
    }

    /** Owner 26-11 20:14: the guide of the screen – where you are, what to do now, what is wrong with its Fix button. */
    public function guideNow(Request $r)
    {
        return \App\Services\GuideNow::for($r->user(), (int) \App\Services\Context::ent(), (string) $r->query('route', '#/home'), $r->query('key') ?: null, $r->query('id') ? (int) $r->query('id') : null);
    }
}
