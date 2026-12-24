<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Audit 24-12 (A14): the tool is never shown inside another website's frame, files are read as what they are, and browsers keep to https. */
class SafeHeaders
{
    public function handle(Request $r, Closure $next)
    {
        $res = $next($r); $h = $res->headers;
        foreach (['X-Frame-Options' => 'SAMEORIGIN', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'strict-origin-when-cross-origin'] + ($r->isSecure() ? ['Strict-Transport-Security' => 'max-age=15552000'] : []) as $k => $v) if (! $h->has($k)) $h->set($k, $v);
        return $res;
    }
}
