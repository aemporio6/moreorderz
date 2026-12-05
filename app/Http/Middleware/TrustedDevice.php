<?php

namespace App\Http\Middleware;

use App\Services\TrustedDevices;
use Closure;
use Illuminate\Http\Request;

/** Phase 9.5: a trusted device signs its person in again by itself, and use renews its 30 days. Runs on every web request (after the session). */
class TrustedDevice
{
    public function handle(Request $request, Closure $next)
    {
        try { if (! TrustedDevices::resume($request)) TrustedDevices::renew($request); } catch (\Throwable $e) { report($e); }
        return $next($request);
    }
}
