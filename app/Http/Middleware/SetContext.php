<?php

namespace App\Http\Middleware;

use App\Services\Context;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Every signed-in request works inside one company: the one chosen in the top bar, else the user's own. */
class SetContext
{
    public function handle(Request $request, Closure $next)
    {
        if ($u = Auth::user()) {
            if (! $u->f_active) { Auth::logout(); abort(401, 'This login is switched off.'); }
            if (\App\Services\LoginApproval::needed($u)) { Auth::logout(); if ($request->hasSession()) $request->session()->invalidate(); if (! $request->is('api/*') && ! $request->expectsJson()) return redirect('/login')->withErrors(['login' => 'Your access needs the Owner\'s approval – sign in to ask for it.']); abort(401, 'Your access needs the Owner\'s approval – sign in to ask for it.'); }      // owner 06-12: not approved or stopped = out at once
            if ($request->hasSession() && ! app()->runningUnitTests() && ! \App\Services\Access::touch($request, $u)) { Auth::logout(); $request->session()->invalidate(); if (! $request->is('api/*') && ! $request->expectsJson()) return redirect('/login')->withErrors(['login' => 'This sign-in was ended. Sign in again.']); abort(401, 'This sign-in was ended. Sign in again.'); }      // Phase 9.5: a page opens the sign-in, not a bare 401
            $ent = (int) ($request->session()->get('ent') ?: $u->fk_id_ent);
            Context::set($ent ?: null, $u->id); Context::setAll(false); \App\Services\CompanyJobs::apply($u, $ent ?: null);      // 26-12: another job in this company
            // R-G_CORE-102 "All companies (added up)": reads cover every company; a write first names its company (header X-Company)
            if ($request->hasSession() && $request->session()->get('ent_all') && \App\Services\AllCompanies::may($u)) {
                $pick = (int) $request->header('X-Company');
                $allowed = \App\Services\AllCompanies::companies($u)->pluck('id')->map(fn ($i) => (int) $i)->all();
                if ($pick) { abort_unless(in_array($pick, $allowed, true), response()->json(['message' => 'You cannot work in that company.'], 403)); Context::set($pick, $u->id); }
                else {
                    Context::setAll(true, $allowed);
                    if (! $request->isMethod('GET') && ! $request->isMethod('HEAD') && ! \App\Services\AllCompanies::freeWrite($request))
                        abort(response()->json(['message' => 'You are looking at all companies. Choose the company this belongs to.', 'choose_company' => true,
                            'companies' => \App\Services\AllCompanies::companies($u)->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->name])->values()], 409));
                }
            }
            if ($request->is('api/*') && \App\Services\FinanceRoles::locked($u) && ! \App\Services\FinanceRoles::allowed($request, $u)) abort(response()->json(['message' => 'Partner Account: this page is not available.'], 403));      // R-FIN-2
            if ($request->is('api/*') && \App\Services\ViewOnly::is($u) && ! \App\Services\ViewOnly::allowed($request)) abort(\App\Services\ViewOnly::refuse());      // Phase 9.2 view only – at the door of every request
            \App\Services\SecureStep::seen($request);
            if ($request->is('api/*') && ($c = \App\Services\EasyLogin::confirmNeeded($request, $u))) abort(response()->json($c, 428));      // Phase 9.6b the Owner's quick fingerprint before a can-break action
            if ($request->is('api/*') && \App\Services\SensitiveZone::pathInZone($request) && ($need = \App\Services\SensitiveZone::needed($request, $u))) abort(response()->json($need + ['zone' => true], 428));      // Phase 9.4 the zone's screens      // R-G_CORE-98 activity for the 2FA re-ask
            // shop scope: a person limited to some shops cannot name another shop on any screen
            foreach (['shop', 'shop_id', 'branch', 'branch_id', 'fk_id_branch', 'fk_id_shop'] as $k) {
                $v = $request->input($k) ?? $request->route($k);
                if (is_scalar($v) && ctype_digit((string) $v) && ! \App\Services\Perm::shopAllowed($u, (int) $v)) abort(response()->json(['message' => 'This shop is not one of your shops. Ask the Owner if you need it.'], 403));
            }
            if ($request->is('api/*') && ! \App\Services\CompanyDoor::open($request, $u)) abort(response()->json(['message' => ($request->is('api/task*') ? 'Task' : 'Record') . ' not found.'], 404));      // audit 24-12: a number of another company or shop
            // "View as": the Owner looks at the tool as another role – read-only
            \App\Services\Perm::viewAs(null);
            if ($u->role_code === 'OWNER' && $request->hasSession() && ($va = $request->session()->get('view_as'))) {
                \App\Services\Perm::viewAs($va[0], $va[1]);
                if (! $request->isMethod('GET') && ! $request->is('api/permissions/view-as')) abort(response()->json(['message' => 'You are viewing as ' . $va[1] . ' – nothing can be changed. Press "Back to myself" first.'], 403));
            }
        }
        $look = ($w = Auth::user()) ? \App\Services\ShopLevel::watch($request, $w) : [];
        $res = $look ? \App\Services\ShopLevel::run($look, fn () => $next($request)) : $next($request); \App\Services\RightUse::write();      // 26-12: shops he only looks at; which right was used
        if ($request->is('api/*') && Auth::user() && $request->hasSession() && method_exists($res, 'header')) $res->headers->set('X-Zone', \App\Services\EasyLogin::is(Auth::user()) ? 'none' : (\App\Services\SensitiveZone::open($request) ? 'open' : 'closed'));      // Phase 9.4 the top-bar chip
        if (($u = Auth::user()) && $request->is('api/*') && $res instanceof \Illuminate\Http\JsonResponse && ! \App\Services\Mask::money($u)) { \App\Services\Mask::$screens = $request->isMethod('GET'); $res->setData(\App\Services\Mask::stripMoney($res->getData(true))); \App\Services\Mask::$screens = false; }      // R-FIN-11
        if (($u = Auth::user()) && $request->isMethod('GET') && $request->is('api/*') && ! $request->is('api/boot') && $res instanceof \Illuminate\Http\JsonResponse && \App\Services\Hide::of($u)) $res->setData(\App\Services\Hide::strip($res->getData(true), $u, $request->path()));      // Phase 9.1
        return $res;
    }
}
