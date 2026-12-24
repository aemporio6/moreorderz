<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 9.8 (owner 05-12 04:08): exports and downloads watched.
 * Every file that leaves the tool through a signed-in person writes one line – who, what, how many rows, which columns, what was hidden
 * from him, from which device. Data exports (lists, reports, sales, money, products, tasks, partner, backups) need "Download / export"
 * on his access card – a person without it never gets the file. A big or unusual one (many rows, bank / personal data, at night,
 * a device he never took a file out from) tells the real Owner at once (bell) and stays on his Today until he has looked.
 * Work files (labels, the PDF of a PO / invoice, a carrier or tracking file, the capture apps) are written down, never stopped.
 */
class ExportLog
{
    public const NO = 'Download / export is switched off on your access card – nothing can be taken out. Ask the Owner if you need it.';

    /** path → [kind, what it is, data?]; the first that matches wins. */
    public const KINDS = [
        ['#^api/backups/download$#', 'BACKUP', 'Backup sets', true],
        ['#^api/export/([^/]+)$#', 'LIST', 'List', true],
        ['#^api/export-template/\d+/download$#', 'LIST', 'Saved export of a list', true],
        ['#^api/products/export/#', 'PRODUCTS', 'Products', true],
        ['#^api/reports/[^/]+/(csv|xlsx)$#', 'REPORT', 'Report', true],
        ['#^api/sales/(export(/job/\d+)?|not-matched\.csv|reports/[^/]+/[^/]+)$#', 'SALES', 'Sales', true],
        ['#^api/money/export/#', 'MONEY', 'Money', true],
        ['#^api/tasks/export$#', 'TASKS', 'Tasks', true],
        ['#^api/messages/log\.csv$#', 'MESSAGES', 'Message log (his own, amounts masked)', false],      // R-54: a VA takes his own message log
        ['#^api/listings-qty/export$#', 'LISTINGS', 'Listing quantities', true],
        ['#^api/portal/#', 'PARTNER', "Partner's own account", false],      // a partner always takes out his own account
        ['#^api/devices/(android-app|chrome-extension)$#', 'APP', 'Capture app', false],
        ['#^api/labels/file/\d+$|^api/shops/labels$#', 'LABEL', 'Labels', false],
        ['#^api/(po|grn|invoices|statements|va-statements|print-jobs)/\d+/pdf$#', 'DOCUMENT', 'PDF of a record', false],
        ['#^api/(tracking-due/[^/]+/export|sales/carrier-file|not-listed/file|csv-convert/download|warehouse/csv/[^/]+|cycles/csv/template)$#', 'WORK', 'Work file', false],
        ['#^api/(intake/\d+/file|task-evidence/\d+/file|supplier-inbox/\d+/file|contacts/file/\d+|vault/\d+)$#', 'FILE', 'Stored file', false],
    ];
    private const DATA_MIME = '#text/csv|spreadsheet|ms-excel|text/calendar|application/x-tar|application/zip#';
    private const SENSITIVE = '/(bank|iban|sort.?code|account.?(no|num)|swift|\bbic\b|card|passport|national.?id|\bid.?(no|num|doc)|address|post.?code|phone|mobile|e-?mail|birth|\bdob\b|\bni\b|utr|salary|password)/i';

    /** what the export itself knows (rows, columns) – set by the code that builds the file */
    public static ?array $note = null;
    private static array $may = [];

    public static function note(int $rows, array $columns): void { self::$note = ['rows' => $rows, 'columns' => array_values(array_map('strval', $columns))]; }

    public static function kind(string $path): ?array
    {
        foreach (self::KINDS as [$re, $kind, $what, $data]) if (preg_match($re, $path, $m)) return ['kind' => $kind, 'what' => $what . ($kind === 'LIST' && isset($m[1]) && ! is_numeric($m[1]) ? ': ' . (Registry::exists($m[1]) ? Registry::fields($m[1])[0]['form_title'] : $m[1]) : ''), 'data' => $data, 'key' => $kind === 'LIST' ? ($m[1] ?? null) : null];
        return null;
    }

    /** May this person take data out? The access card's "Download / export" – off (none of its rights) = never. */
    public static function may(?object $u): bool
    {
        if (! $u) return false;
        if (($u->role_code ?? '') === 'OWNER' && empty($u->custom_role) && ! Perm::viewing()) return true;
        if (ViewOnly::is($u)) return false;
        $id = (int) $u->id;
        if (array_key_exists($id, self::$may)) return self::$may[$id];
        foreach (self::codes() as $c) if (Perm::has($u, $c)) return self::$may[$id] = true;
        return self::$may[$id] = false;
    }

    public static function flush(): void { self::$may = []; }

    /** the rights of the card's tick "Download / export" */
    public static function codes(): array
    {
        return array_values(array_filter(array_keys(Perm::catalogue()), fn ($c) => preg_match(AccessCards::TICKS['export'][1], $c) && ! in_array($c, Perm::OWNER_ONLY, true)));
    }

    public static function isFile(Response $res): bool
    {
        if ($res instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse || $res instanceof \Symfony\Component\HttpFoundation\StreamedResponse) return true;
        if ($res->headers->has('Content-Disposition')) return true;
        $t = (string) $res->headers->get('Content-Type');
        return $t !== '' && ! str_contains($t, 'json') && ! str_contains($t, 'text/html');
    }

    public static function dataMime(Response $res): bool { return (bool) preg_match(self::DATA_MIME, (string) $res->headers->get('Content-Type')) || preg_match('/attachment.*\.(csv|xlsx|xls|tar|zip)/i', (string) $res->headers->get('Content-Disposition')); }

    /** Write the line; tell the real Owner when it is unusual. Never stops the file. */
    public static function record(Request $r, Response $res, array $k): ?int
    {
        $u = $r->user(); if (! $u) return null;
        $ent = (int) (Context::ent() ?: ($u->fk_id_ent ?? 0));
        $name = null; if (preg_match('/filename\*?=(?:UTF-8\'\')?"?([^";]+)"?/i', (string) $res->headers->get('Content-Disposition'), $m)) $name = rawurldecode($m[1]);
        if (! $name && $res instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse) $name = $res->getFile()->getFilename();
        $copy = str_contains((string) $res->headers->get('Content-Type'), 'json');
        $fmt = $copy ? 'COPY' : strtoupper((string) (pathinfo((string) $name, PATHINFO_EXTENSION) ?: ($r->query('format') ?: '')));
        [$rows, $cols, $bytes] = self::measure($res, $copy);
        $hidden = array_values(array_map(fn ($x) => $x['label'], array_filter(Hide::card($u), fn ($x) => ! $x['see'])));
        $device = TrustedDevices::label($r);
        $why = [];
        if ($k['data']) {
            $limit = (int) Choices::get('EXPORT_ALERT_ROWS', $ent ?: null);
            if ($rows !== null && $limit > 0 && $rows >= $limit) $why[] = number_format($rows) . ' rows';
            if ($k['kind'] === 'BACKUP' || $k['kind'] === 'PARTNER' || preg_grep(self::SENSITIVE, $cols ?? []) || ($k['key'] && isset(SensitiveZone::TABLES[(string) Registry::table($k['key'])]))) $why[] = 'bank / personal data';
            $h = (int) date('G'); if ($h >= 22 || $h < 6) $why[] = 'at night (' . date('H:i') . ')';
            if (! DB::table('sys_exports')->where('user_id', $u->id)->where('device', $device)->where('is_data', 1)->exists()) $why[] = "first file from this device ($device)";
        }
        $real = SecretLock::realOwner($u);
        $id = (int) DB::table('sys_exports')->insertGetId(['fk_id_ent' => $ent ?: null, 'user_id' => (int) $u->id, 'kind' => $k['kind'], 'is_data' => $k['data'] ? 1 : 0,
            'what' => mb_substr($k['what'], 0, 190), 'path' => mb_substr($r->path() . ($r->getQueryString() ? '?' . self::query($r) : ''), 0, 190), 'file_name' => $name ? mb_substr($name, 0, 190) : null, 'format' => $fmt ? mb_substr($fmt, 0, 10) : null,
            'row_count' => $rows, 'columns' => $cols ? mb_substr(implode(' | ', $cols), 0, 4000) : null, 'hidden' => $hidden ? mb_substr(implode(', ', $hidden), 0, 255) : null, 'bytes' => $bytes,
            'device' => mb_substr($device, 0, 80), 'ip' => $r->ip(), 'unusual' => $why && ! $real ? mb_substr(implode(' · ', $why), 0, 255) : null, 'seen_at' => $real ? now() : null, 'created_at' => now()]);
        if ($why && ! $real) {
            $who = $u->display_name ?: $u->login_id;
            foreach (DB::table('t_users')->where('role_code', 'OWNER')->whereNull('custom_role')->where('f_active', 1)->pluck('id') as $o)
                Notify::push((int) $o, 'ACCESS', "⬇ $who took out {$k['what']}" . ($rows !== null ? " – $rows rows" : '') . ': ' . implode(' · ', $why) . ' – ' . date('d M H:i'), '#/exports?id=' . $id, null, true, 'DAY');
        }
        return $id;
    }

    /** a saved export that goes out by itself (e-mail / Drive) – written down like any other; the person chose its address himself */
    public static function scheduled(object $u, object $t, int $rows): void
    {
        $n = self::$note; self::$note = null;
        DB::table('sys_exports')->insert(['fk_id_ent' => $t->fk_id_ent ?? $u->fk_id_ent ?? null, 'user_id' => (int) $u->id, 'kind' => 'LIST', 'is_data' => 1, 'what' => mb_substr('Saved export (by itself): ' . $t->name, 0, 190),
            'path' => mb_substr('scheduled → ' . $t->send_to, 0, 190), 'format' => mb_substr((string) $t->format, 0, 10), 'row_count' => $rows, 'columns' => $n ? mb_substr(implode(' | ', $n['columns']), 0, 4000) : null,
            'device' => 'Scheduled', 'seen_at' => SecretLock::realOwner($u) ? now() : null, 'created_at' => now()]);
    }

    /** the query without anything that could be a secret */
    private static function query(Request $r): string
    {
        $q = array_diff_key($r->query(), array_flip(['token', 'key', 'password', 'secret', 'code']));
        return http_build_query($q);
    }

    /** rows, columns, bytes – from the note the export left, else from a CSV / JSON body; a streamed file is not read */
    private static function measure(Response $res, bool $copy): array
    {
        $n = self::$note; self::$note = null;
        $bytes = null; $body = null;
        if (! ($res instanceof \Symfony\Component\HttpFoundation\StreamedResponse) && ! ($res instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse)) { $body = (string) $res->getContent(); $bytes = strlen($body); }
        elseif ($res instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse) $bytes = (int) @filesize($res->getFile()->getPathname());
        if ($n) return [$n['rows'], $n['columns'], $bytes];
        if ($body === null) return [null, null, $bytes];
        if ($copy) { $j = json_decode($body, true); return [is_array($j['rows'] ?? null) ? count($j['rows']) : null, is_array($j['head'] ?? null) ? array_map('strval', $j['head']) : null, $bytes]; }
        if (str_contains((string) $res->headers->get('Content-Type'), 'csv') || preg_match('/\.csv"?$/i', (string) $res->headers->get('Content-Disposition'))) {
            $body = preg_replace('/^\xEF\xBB\xBF/', '', $body); $lines = preg_split('/\r\n|\n|\r/', rtrim($body));
            $head = $lines && $lines[0] !== '' ? str_getcsv($lines[0]) : null;
            return [$head ? max(0, count($lines) - 1) : 0, $head, $bytes];
        }
        return [null, null, $bytes];
    }

    /** The real Owner's list: filter by person, kind, from – to, only unusual. Opening it marks the lines as seen. */
    public static function list(array $f): array
    {
        $q = DB::table('sys_exports as x')->leftJoin('t_users as u', 'u.id', '=', 'x.user_id')
            ->when(! empty($f['user']), fn ($q) => $q->where('x.user_id', (int) $f['user']))
            ->when(! empty($f['kind']), fn ($q) => $q->where('x.kind', (string) $f['kind']))
            ->when(! empty($f['from']), fn ($q) => $q->where('x.created_at', '>=', $f['from'] . ' 00:00:00'))
            ->when(! empty($f['to']), fn ($q) => $q->where('x.created_at', '<=', $f['to'] . ' 23:59:59'))
            ->when(! empty($f['unusual']), fn ($q) => $q->whereNotNull('x.unusual'))
            ->when(! empty($f['id']), fn ($q) => $q->where('x.id', (int) $f['id']));
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('x.id')->limit(500)->get(['x.id', 'x.created_at', 'x.user_id', DB::raw('COALESCE(NULLIF(u.display_name, ""), u.login_id) as who'), 'x.kind', 'x.is_data', 'x.what', 'x.file_name', 'x.format', 'x.row_count', 'x.columns', 'x.hidden', 'x.bytes', 'x.device', 'x.ip', 'x.unusual', 'x.seen_at']);
        $ids = $rows->filter(fn ($x) => $x->unusual && ! $x->seen_at)->pluck('id')->all();
        if ($ids) DB::table('sys_exports')->whereIn('id', $ids)->update(['seen_at' => now()]);
        return ['rows' => $rows->values(), 'total' => $total, 'kinds' => array_values(array_unique(array_map(fn ($k) => $k[1], self::KINDS))),
            'people' => DB::table('t_users')->whereIn('id', DB::table('sys_exports')->distinct()->pluck('user_id'))->orderBy('display_name')->get(['id', DB::raw('COALESCE(NULLIF(display_name, ""), login_id) as name')]),
            'today' => ['files' => DB::table('sys_exports')->whereDate('created_at', date('Y-m-d'))->count(), 'unusual' => DB::table('sys_exports')->whereDate('created_at', date('Y-m-d'))->whereNotNull('unusual')->count()],
            'no_export' => DB::table('t_users')->where('f_active', 1)->get()->filter(fn ($x) => ! self::may($x))->map(fn ($x) => $x->display_name ?: $x->login_id)->values(), 'limit' => (int) Choices::get('EXPORT_ALERT_ROWS', (int) Context::ent() ?: null)];
    }

    /** the newest lines, unusual ones not looked at first – read by the security page (does not mark them seen) */
    public static function latest(int $n = 30): array
    {
        return DB::table('sys_exports as x')->leftJoin('t_users as u', 'u.id', '=', 'x.user_id')->orderByRaw('(x.unusual IS NOT NULL AND x.seen_at IS NULL) DESC')->orderByDesc('x.id')->limit($n)
            ->get(['x.id', 'x.created_at', DB::raw('COALESCE(NULLIF(u.display_name, ""), u.login_id) as who'), 'x.kind', 'x.what', 'x.row_count', 'x.device', 'x.unusual', 'x.seen_at'])->all();
    }

    /** Today: unusual files the real Owner has not looked at yet (last 7 days). */
    public static function todayLines(object $u, int $ent): array
    {
        if (! SecretLock::realOwner($u)) return [];
        $q = DB::table('sys_exports')->whereNotNull('unusual')->whereNull('seen_at')->where('created_at', '>=', now()->subDays(7));
        $n = (clone $q)->count(); if (! $n) return [];
        $last = $q->orderByDesc('id')->first(); $who = DB::table('t_users')->where('id', $last->user_id)->value('display_name') ?: 'somebody';
        return [Today::line('exports', 'check', "$n unusual download" . ($n > 1 ? 's' : '') . ' to look at', "Last: $who – {$last->what}: {$last->unusual}", '#/exports?unusual=1', 'Look', null, 70)];
    }
}
