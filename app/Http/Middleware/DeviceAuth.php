<?php

namespace App\Http\Middleware;

use App\Services\Context;
use App\Services\Devices;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\DeviceController;

/** THE BIG PLAN 2.0: the device door – "Authorization: Device mod_…" (a linked phone / Chrome extension); no session, the person of that device, his company. */
class DeviceAuth
{
    public function handle(Request $r, Closure $next)
    {
        $h = (string) $r->header('Authorization', ''); $tok = preg_match('/^(?:Device|Bearer)\s+(\S+)$/i', $h, $m) ? $m[1] : null;
        $a = Devices::auth($tok, $r->ip());
        if (! $a) return DeviceController::cors(response()->json(['message' => 'This device is not linked (or was switched off) – press Connect on it once.', 'connect' => true], 401));
        if (\App\Services\LoginApproval::needed($a['user'])) return DeviceController::cors(response()->json(['message' => 'Your access needs the Owner\'s approval – sign in with your password to ask for it.'], 403));      // owner 06-12
        if (\App\Services\ViewOnly::is($a['user']) && ! \App\Services\ViewOnly::allowed($r)) return DeviceController::cors(\App\Services\ViewOnly::refuse());      // Phase 9.2
        Auth::setUser($a['user']); Context::set((int) $a['device']->fk_id_ent, (int) $a['user']->id); \App\Services\CompanyJobs::apply($a['user'], (int) $a['device']->fk_id_ent);
        $r->attributes->set('device', $a['device']);
        $res = DeviceController::cors(($look = \App\Services\ShopLevel::watch($r, $a['user'])) ? \App\Services\ShopLevel::run($look, fn () => $next($r)) : $next($r)); \App\Services\RightUse::write();
        return $res;
    }
}
