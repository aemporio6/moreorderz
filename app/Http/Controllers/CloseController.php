<?php

namespace App\Http\Controllers;

use App\Services\CloseService as Close;
use App\Services\Context;
use Illuminate\Http\Request;

/** Month close: overview of shops × months, the 17 checks of one shop-month, waivers and the lock. */
class CloseController extends Controller
{
    private const SEE = ['OWNER', 'MANAGER', 'FINANCE', 'ACCOUNTANT'];
    private const RUN = ['OWNER', 'MANAGER', 'FINANCE'];

    private function can(Request $r, string $code): void
    {
        \App\Services\Perm::need($r->user(), $code);
    }

    private function run(callable $fn)
    {
        try { return $fn(); }
        catch (\Illuminate\Database\QueryException $e) { if ($big = \App\Services\ErrorPages::tooBig($e)) return $big; report($e); return response()->json(['message' => 'Something went wrong on our side. Nothing was saved. The details are in the system log.'], 500); }   // never show database text to a user
        catch (\InvalidArgumentException|\RuntimeException $e) { return response()->json(['message' => $e->getMessage(), 'errors' => ['_form' => [$e->getMessage()]]], 422); }
    }

    private function rights(Request $r): array { return ['run' => \App\Services\Perm::has($r->user(), 'close.RUN'), 'owner' => \App\Services\Perm::has($r->user(), 'close.rights_owner')]; }

    public function overview(Request $r)
    {
        $this->can($r, 'close.SEE');
        return Close::overview((int) Context::ent(), 6) + ['rights' => $this->rights($r)];
    }

    public function page(Request $r)
    {
        $this->can($r, 'close.SEE');
        $d = $r->validate(['shop' => 'required|integer', 'month' => 'required|string|size:7']);
        return $this->run(fn () => Close::page((int) Context::ent(), (int) $d['shop'], $d['month']) + ['rights' => $this->rights($r), 'profit_views' => \App\Services\ProfitService::VIEWS]);
    }

    public function check(Request $r)
    {
        $this->can($r, 'close.RUN');
        $d = $r->validate(['shop' => 'required|integer', 'month' => 'required|string|size:7']);
        return $this->run(function () use ($d, $r) { $p = Close::check((int) Context::ent(), (int) $d['shop'], $d['month']); return $p + ['rights' => $this->rights($r), 'message' => $p['red'] ? "{$p['red']} check(s) are red" : 'All checks pass – the month can be locked']; });
    }

    public function waive(Request $r)
    {
        $this->can($r, 'close.waive');
        $d = $r->validate(['shop' => 'required|integer', 'month' => 'required|string|size:7', 'code' => 'required|string|max:40', 'reason' => 'required|string|max:500']);
        return $this->run(function () use ($d) { Close::waive((int) Context::ent(), (int) $d['shop'], $d['month'], $d['code'], $d['reason']); return ['message' => 'Check waived for this month']; });
    }

    public function lock(Request $r)
    {
        $this->can($r, 'close.lock');
        $d = $r->validate(['shop' => 'required|integer', 'month' => 'required|string|size:7', 'note' => 'nullable|string|max:255']);
        return $this->run(function () use ($d) { $x = Close::lock((int) Context::ent(), (int) $d['shop'], $d['month'], (string) ($d['note'] ?? ''));
            foreach (\Illuminate\Support\Facades\DB::table('t_sales')->where('fk_id_branch', (int) $d['shop'])->where('d_order', 'like', $d['month'] . '%')->where('f_locked', 1)->pluck('id') as $sid) \App\Services\FinanceArea::lineProfit((int) $sid);      // MR-0079 the month's line profits become final
            \App\Services\FinanceArea::poSoldOut((int) Context::ent());      /* R-FIN-15 safety net at close */
            return $x + ['message' => 'Month locked' . ($x['ledger_locked_up_to'] ? '. The ledger is locked up to ' . date('M Y', strtotime($x['ledger_locked_up_to'] . '-01')) : '')]; });
    }

    /** R-G_CORE-87 opening balances. */
    public function opening(Request $r)
    {
        \App\Services\Perm::need($r->user(), 'money.SEE'); $ent = (int) \App\Services\Context::ent();
        try { return $r->isMethod('post') ? \App\Services\OpeningBalances::setAsOf($ent, (string) $r->input('as_of'), $r->user()) : \App\Services\OpeningBalances::state($ent); }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function openingRows(Request $r)
    {
        \App\Services\Perm::need($r->user(), 'money.SEE'); $ent = (int) \App\Services\Context::ent();
        try { return $r->isMethod('post') ? \App\Services\OpeningBalances::addRow($ent, $r->all(), $r->user()) : ['rows' => \App\Services\OpeningBalances::rows($ent), 'types' => \App\Services\OpeningBalances::TYPES] + \App\Services\OpeningBalances::state($ent); }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function openingUnlock(Request $r)
    {
        try { return \App\Services\OpeningBalances::unlock((int) \App\Services\Context::ent(), $r->user(), (string) $r->input('reason')); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function openingLock(Request $r)
    {
        try { return \App\Services\OpeningBalances::lock((int) \App\Services\Context::ent(), $r->user()); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }
}
