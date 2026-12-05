<?php

namespace App\Http\Middleware;

use App\Services\ExportLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 9.8: at the door of every signed-in request – a data export without "Download / export" on the access card is refused
 * (before it is made when the address says so, after it is made when the answer turns out to be a data file); every file that
 * leaves is written down (ExportLog). Never stops a file because the writing failed.
 */
class ExportWatch
{
    public function handle(Request $r, Closure $next): Response
    {
        $path = ltrim($r->path(), '/');
        $k = ExportLog::kind($path);
        if ($k && $k['data'] && ! ExportLog::may($r->user())) return response()->json(['message' => ExportLog::NO, 'no_export' => true], 403);
        ExportLog::$note = null;
        $res = $next($r);
        if ($res->getStatusCode() >= 300 || ! $r->user()) return $res;
        $copy = $k && $k['kind'] === 'LIST' && strtoupper((string) $r->query('format')) === 'JSON';
        if (! $copy && ! ExportLog::isFile($res)) return $res;
        if (! $k) {
            if (! str_starts_with($path, 'api/')) return $res;
            $data = ExportLog::dataMime($res);
            if (! $data && ! $res->headers->has('Content-Disposition') && ! ($res instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse) && ! ($res instanceof \Symfony\Component\HttpFoundation\StreamedResponse)) return $res;      // a picture shown on a screen is not a download
            if ($data && ! ExportLog::may($r->user())) return response()->json(['message' => ExportLog::NO, 'no_export' => true], 403);      // any other data file (a CSV of a check, a calendar…)
            $k = ['kind' => $data ? 'OTHER' : 'FILE', 'what' => $data ? 'Data file' : 'File', 'data' => $data, 'key' => null];
        }
        try { ExportLog::record($r, $res, $k); } catch (\Throwable $e) { report($e); }
        return $res;
    }
}
