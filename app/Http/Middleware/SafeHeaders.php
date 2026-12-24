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
        /* audit 24-12: a web page or a drawing somebody put in (importer, documents, vault) is shown as a dead picture – what is written inside it never runs with the reader's sign-in */
        if (! $res instanceof \Illuminate\Http\JsonResponse && ! $h->has('Content-Security-Policy') && ($h->has('Content-Disposition') || $r->is('api/*')) && preg_match('~html|svg|xml(;|$)|javascript~i', (string) $h->get('Content-Type')) && ! str_contains((string) $h->get('Content-Type'), 'openxml'))
            $h->set('Content-Security-Policy', "sandbox; default-src 'none'; style-src 'unsafe-inline'; img-src data: 'self'");
        return $res;
    }
}
