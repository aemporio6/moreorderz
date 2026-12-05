<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Export of a list in CSV / Excel / PDF (what the user sees: columns, order, filters), saved export templates, and their schedule. */
class ListExports
{
    public const FORMATS = ['CSV' => ['csv', 'text/csv; charset=UTF-8'], 'XLSX' => ['xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], 'PDF' => ['pdf', 'application/pdf'], 'DOCX' => ['docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']];

    /** A value that a spreadsheet could run as a formula is made safe. */
    private static function safe(mixed $v): mixed { return is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v; }

    /** The file body of an export: [bytes, extension, mime]. */
    public static function build(string $formKey, array $p, string $format = 'CSV', string $title = ''): array
    {
        $format = isset(self::FORMATS[$format]) ? $format : 'CSV';
        [$head, $rows] = RecordService::export($formKey, $p); ExportLog::note(count($rows), $head);      // Phase 9.8
        [$ext, $mime] = self::FORMATS[$format];
        if ($format === 'CSV') {
            $o = fopen('php://temp', 'w+'); fwrite($o, "\xEF\xBB\xBF"); fputcsv($o, $head);
            foreach ($rows as $row) fputcsv($o, array_map([self::class, 'safe'], $row));
            rewind($o); $bytes = stream_get_contents($o); fclose($o);
        } elseif ($format === 'XLSX') {
            $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet(); $sh = $book->getActiveSheet(); $sh->setTitle(mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', $title ?: $formKey), 0, 31));
            $sh->fromArray([$head], null, 'A1'); $n = 2;
            foreach ($rows as $row) { $c = 1; foreach ($row as $v) { $cell = $sh->getCell([$c++, $n]); is_numeric($v) && ! preg_match('/^0\d|^\+/', (string) $v) && strlen((string) $v) < 15 ? $cell->setValueExplicit($v + 0, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC) : $cell->setValueExplicit((string) $v, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING); } $n++; }
            $sh->getStyle('1:1')->getFont()->setBold(true); $sh->freezePane('A2');
            $tmp = tempnam(sys_get_temp_dir(), 'moxl'); \App\Services\Brand::xlsx($book); (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($tmp); $bytes = file_get_contents($tmp); @unlink($tmp);
        } elseif ($format === 'DOCX') {
            $bytes = DocxWriter::table($title ?: $formKey, count($rows) . ' rows · ' . date('j M Y H:i'), [], $head, array_slice($rows, 0, 5000), [], [], 'No rows match these filters.');
        } else {
            $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
            $html = '<html><head><meta charset="utf-8"><style>body{font-family:DejaVu Sans,sans-serif;font-size:8px}h1{font-size:13px;margin:0 0 2px}table{border-collapse:collapse;width:100%}th,td{border:1px solid #bbb;padding:2px 3px;text-align:left;vertical-align:top}th{background:#eee}</style></head><body>'
                . '<h1>' . $e($title ?: $formKey) . '</h1><div>' . count($rows) . ' rows · ' . date('j M Y H:i') . '</div><table><thead><tr>' . implode('', array_map(fn ($h) => '<th>' . $e($h) . '</th>', $head)) . '</tr></thead><tbody>';
            foreach (array_slice($rows, 0, 5000) as $row) $html .= '<tr>' . implode('', array_map(fn ($v) => '<td>' . $e($v) . '</td>', $row)) . '</tr>';
            $bytes = PrintService::pdf($html . '</tbody></table></body></html>', 297, 210);      // the one PDF maker (an error and a Health warning when it is missing – never HTML)
        }
        return [$bytes, $ext, $mime, count($rows)];
    }

    // ---------- templates ----------
    public static function templates(object $u, string $listKey): array
    {
        [, $role] = Perm::rolesOf($u);
        return DB::table('mo_export_templates as t')->leftJoin('t_users as o', 'o.id', '=', 't.user_id')->where('t.list_key', $listKey)->whereIn('t.fk_id_ent', [0, (int) Context::ent()])
            ->where(fn ($w) => $w->where('t.user_id', $u->id)->orWhere('t.shared_role', $role)->orWhere('t.shared_role', '*'))->orderBy('t.name')
            ->get(['t.*', 'o.display_name as owner'])->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'columns' => json_decode($t->columns_json, true) ?: [], 'state' => json_decode((string) $t->state_json, true) ?: [], 'format' => $t->format,
                'shared_role' => $t->shared_role, 'schedule' => $t->schedule, 'send_to' => $t->send_to, 'mine' => (int) $t->user_id === (int) $u->id, 'owner' => $t->owner, 'created' => date('jS, F Y h:i A', strtotime((string) $t->created_at)), 'last_run' => $t->last_run_at])->all();
    }

    public static function save(object $u, string $listKey, array $d): int
    {
        $name = trim((string) ($d['name'] ?? '')); $cols = array_values(array_filter(array_map('strval', (array) ($d['columns'] ?? [])), fn ($c) => preg_match('/^[A-Za-z0-9_]{1,64}$/', $c)));
        if ($name === '') throw new \InvalidArgumentException('Enter a name for your export.');
        if (! $cols) throw new \InvalidArgumentException('Select at least one field for the export.');
        if (! Registry::exists($listKey)) throw new \InvalidArgumentException('List not found.');
        $format = strtoupper((string) ($d['format'] ?? 'CSV')); if (! isset(self::FORMATS[$format])) $format = 'CSV';
        $schedule = (string) ($d['schedule'] ?? 'NONE'); if (! in_array($schedule, ['NONE', 'DAILY', 'WEEKLY'], true)) $schedule = 'NONE'; $to = trim((string) ($d['send_to'] ?? ''));
        if ($schedule !== 'NONE' && ! filter_var($to, FILTER_VALIDATE_EMAIL) && ! Connect\DriveFolders::folderId($to)) throw new \InvalidArgumentException('A scheduled export needs the e-mail address or the Google Drive folder link it goes to.');
        if ($schedule !== 'NONE' && ! filter_var($to, FILTER_VALIDATE_EMAIL)) $to = 'drive:' . Connect\DriveFolders::folderId($to);      // R-G_CORE-68 to a Drive folder
        $role = ($d['shared_role'] ?? '') ?: null;
        if ($role && $role !== '*' && ! isset(Perm::roles()[$role])) throw new \InvalidArgumentException('Role not found.');
        if ($role && ! Perm::has($u, 'admin.saveView_may')) throw new \InvalidArgumentException('Only the Owner or a Manager can share an export with a role.');
        $st = (array) ($d['state'] ?? []);
        $row = ['columns_json' => json_encode($cols), 'state_json' => json_encode(['q' => (string) ($st['q'] ?? ''), 'filter' => (array) ($st['filter'] ?? []), 'where' => $st['where'] ?? null, 'sort' => (string) ($st['sort'] ?? ''), 'dir' => (string) ($st['dir'] ?? 'desc')]),
            'format' => $format, 'shared_role' => $role, 'schedule' => $schedule, 'send_to' => $to ?: null, 'updated_at' => now()];
        $key = ['user_id' => $u->id, 'list_key' => $listKey, 'name' => mb_substr($name, 0, 120)];
        $id = DB::table('mo_export_templates')->where($key)->value('id');
        if ($id) DB::table('mo_export_templates')->where('id', $id)->update($row);
        else $id = DB::table('mo_export_templates')->insertGetId($key + $row + ['fk_id_ent' => (int) Context::ent(), 'created_at' => now()]);
        return (int) $id;
    }

    /** The template a person may use (his own, or shared with his role). */
    public static function find(object $u, int $id): object
    {
        [, $role] = Perm::rolesOf($u);
        $t = DB::table('mo_export_templates')->where('id', $id)->first();
        if (! $t || ((int) $t->user_id !== (int) $u->id && ! in_array($t->shared_role, [$role, '*'], true))) abort(404, 'Export not found.');
        return $t;
    }

    /** [bytes, file name, mime, rows] of a template, with the data scope of whoever runs it. */
    public static function run(object $t): array
    {
        $st = json_decode((string) $t->state_json, true) ?: [];
        [$bytes, $ext, $mime, $n] = self::build($t->list_key, ['cols' => json_decode($t->columns_json, true) ?: [], 'q' => $st['q'] ?? '', 'filter' => $st['filter'] ?? [], 'where' => $st['where'] ?? null, 'sort' => $st['sort'] ?? '', 'dir' => $st['dir'] ?? 'desc'], $t->format, $t->name);
        return [$bytes, preg_replace('/[^\w \-\.]+/u', '_', $t->name) . '_' . date('YmdHis') . '.' . $ext, $mime, $n];
    }

    public static function remove(object $u, int $id): void
    {
        $t = DB::table('mo_export_templates')->where('id', $id)->first();
        if (! $t || (int) $t->user_id !== (int) $u->id) abort(403, 'You can only remove your own exports.');
        DB::table('mo_export_templates')->where('id', $id)->delete();
    }

    /**
     * R-G_CORE-68 migration: the old saved exports (t_export_options: export_name, export_fields, export_controller_name, created_by) become templates of the matching list.
     * The old page name → the list (RightsMigration::formOf); fields by column name or label; the person = the login with that id or that account. Nothing is guessed: a row that does not match is reported.
     */
    public static function importOld(): array
    {
        $moved = 0; $skip = [];
        if (! \Illuminate\Support\Facades\Schema::hasTable('t_export_options')) return ['moved' => 0, 'skipped' => []];
        foreach (DB::table('t_export_options')->orderBy('id')->get() as $o) {
            $list = RightsMigration::formOf((string) $o->export_controller_name);
            if (! $list) { $skip[] = ['id' => (int) $o->id, 'name' => $o->export_name, 'why' => 'No list for the old page "' . $o->export_controller_name . '".']; continue; }
            $u = \App\Models\User::find((int) $o->created_by) ?? \App\Models\User::where('fk_id_account', (int) $o->created_by)->first();
            if (! $u) { $skip[] = ['id' => (int) $o->id, 'name' => $o->export_name, 'why' => 'No login for the person who made it.']; continue; }
            $fields = collect(Registry::fields($list)); $cols = []; $miss = [];
            foreach (preg_split('/\s*[,;|]\s*/', (string) $o->export_fields, -1, PREG_SPLIT_NO_EMPTY) as $want) {
                $f = $fields->first(fn ($f) => strcasecmp((string) $f['column_name'], $want) === 0 || strcasecmp((string) $f['field_name'], $want) === 0 || strcasecmp((string) $f['label'], $want) === 0);
                if ($f) $cols[] = $f['field_name']; else $miss[] = $want;
            }
            if (! $cols) { $skip[] = ['id' => (int) $o->id, 'name' => $o->export_name, 'why' => 'None of its fields is on the list.']; continue; }
            Context::set((int) ($u->fk_id_ent ?: 1), (int) $u->id);
            self::save($u, $list, ['name' => trim((string) $o->export_name) ?: 'Old export ' . $o->id, 'columns' => array_values(array_unique($cols)), 'format' => 'CSV']);
            $moved++; if ($miss) $skip[] = ['id' => (int) $o->id, 'name' => $o->export_name, 'why' => 'Moved without: ' . implode(', ', $miss) . ' (not on the list).'];
        }
        return ['moved' => $moved, 'skipped' => $skip];
    }

    /** Night job: scheduled exports (daily; weekly on Monday) are made as their owner and e-mailed. Returns how many were queued. */
    public static function runScheduled(?string $today = null): int
    {
        $today = $today ?: date('Y-m-d'); $n = 0;
        foreach (DB::table('mo_export_templates')->whereIn('schedule', ['DAILY', 'WEEKLY'])->whereNotNull('send_to')->get() as $t) {
            if ($t->schedule === 'WEEKLY' && (int) date('N', strtotime($today)) !== 1) continue;
            if ($t->last_run_at && substr((string) $t->last_run_at, 0, 10) >= $today) continue;
            $u = \App\Models\User::find($t->user_id); if (! $u || ! $u->f_active) continue;
            try {
                Context::set((int) ($t->fk_id_ent ?: $u->fk_id_ent), (int) $u->id); \Illuminate\Support\Facades\Auth::setUser($u); Perm::flush();
                if (! Perm::has($u, "form:{$t->list_key}:EXPORT")) continue;
                [$bytes, $name, , $rows] = self::run($t);
                $path = 'exports/' . $t->id . '/' . $name; Storage::disk('local')->put($path, $bytes);
                if (str_starts_with((string) $t->send_to, 'drive:')) {      // R-G_CORE-68: into the Drive folder (the Google Drive connection of System › API connections)
                    $c = Connect\DriveFolders::connection() ?? throw new \RuntimeException('No Google Drive connection.'); $ad = Connect\Connections::adapter($c);
                    $ad->upload(substr((string) $t->send_to, 6), $name, $bytes, self::FORMATS[$t->format][1] ?? 'text/csv');
                    DB::table('mo_export_templates')->where('id', $t->id)->update(['last_run_at' => $today . ' ' . date('H:i:s')]);
                    Audit::log(Registry::table($t->list_key), 0, 'EXPORT', ['rows' => $rows, 'template' => $t->name, 'scheduled' => true, 'to' => $t->send_to]); $n++; ExportLog::scheduled($u, $t, (int) $rows); continue;
                }
                Connect\Messenger::queueEmail((int) Context::ent(), null, (string) $t->send_to, 'Export: ' . $t->name . ' (' . date('j M Y', strtotime($today)) . ')', "Your scheduled export \"{$t->name}\" is attached. Rows: $rows.", $path, 'EXPORT_SCHEDULED', 'mo_export_templates', (int) $t->id);
                DB::table('mo_export_templates')->where('id', $t->id)->update(['last_run_at' => $today . ' ' . date('H:i:s')]);
                Audit::log(Registry::table($t->list_key), 0, 'EXPORT', ['rows' => $rows, 'template' => $t->name, 'scheduled' => true, 'to' => $t->send_to]); $n++; ExportLog::scheduled($u, $t, (int) $rows);
            } catch (\Throwable $e) { report($e); }
        }
        return $n;
    }

    // ---------- per-user list preferences (column order, widths, rows per page; density for all lists) ----------
    public static function prefs(object $u, string $page): array
    {
        $rows = DB::table('t_user_column_prefs')->where('fk_id_user', $u->id)->whereIn('page_key', [$page, '*'])->pluck('prefs_json', 'page_key');
        return ['list' => json_decode((string) ($rows[$page] ?? ''), true) ?: [], 'all' => json_decode((string) ($rows['*'] ?? ''), true) ?: []];
    }

    public static function savePrefs(object $u, string $page, array $d): void
    {
        $clean = [];
        if (isset($d['cols'])) $clean['cols'] = array_values(array_filter(array_map('strval', (array) $d['cols']), fn ($c) => preg_match('/^[A-Za-z0-9_]{1,64}$/', $c)));
        if (isset($d['widths'])) foreach ((array) $d['widths'] as $c => $w) if (preg_match('/^[A-Za-z0-9_]{1,64}$/', (string) $c) && (int) $w >= 40 && (int) $w <= 1200) $clean['widths'][$c] = (int) $w;
        if (isset($d['per'])) $clean['per'] = in_array((int) $d['per'], [25, 50, 100, 250], true) ? (int) $d['per'] : 100;
        if (isset($d['hidden'])) $clean['hidden'] = array_values(array_filter(array_map('strval', (array) $d['hidden']), fn ($c) => preg_match('/^[a-z0-9_]{1,40}$/', $c)));
        if (isset($d['density'])) $clean['density'] = $d['density'] === 'compact' ? 'compact' : 'comfortable';
        // a remembered scope (marketplace, shop, dates): only digits and ISO dates are kept
        if (isset($d['scope']) && is_array($d['scope'])) { $sc = []; foreach ($d['scope'] as $k => $v) if (preg_match('/^[a-z_]{1,20}$/', (string) $k) && is_scalar($v) && preg_match('/^(\d{1,10}|\d{4}-\d{2}-\d{2})$/', (string) $v)) $sc[$k] = (string) $v; $clean['scope'] = $sc; }
        // owner 26-11 22:28: the person's default of a dropdown on a screen ("screen:box" => value), up to 400 of them
        if (isset($d['defaults']) && is_array($d['defaults'])) { $df = []; foreach (array_slice($d['defaults'], 0, 400, true) as $k => $v) if (preg_match('/^[A-Za-z0-9_:.-]{1,80}$/', (string) $k) && is_scalar($v) && mb_strlen((string) $v) <= 120) $df[$k] = (string) $v; $clean['defaults'] = $df; }
        // owner 27-11 06:54: the person's own arrangement of a screen ('layout') and of the menu ('menu') – names / ids only, bounded, never code
        $tidy = function ($v, int $depth = 0) use (&$tidy) {
            if (is_scalar($v)) return is_bool($v) ? $v : mb_substr(strip_tags((string) $v), 0, 80);
            if (! is_array($v) || $depth > 3) return null; $o = [];
            foreach (array_slice($v, 0, 400, true) as $k => $x) { if (! is_int($k) && ! preg_match('/^[\pL\pN\s_:#&().,\/+\'?%-]{1,80}$/u', (string) $k)) continue; $t = $tidy($x, $depth + 1); if ($t !== null) $o[is_int($k) ? $k : mb_substr((string) $k, 0, 80)] = $t; }
            return array_is_list($v) ? array_values($o) : $o; };
        if (isset($d['layout']) && is_array($d['layout'])) $clean['layout'] = array_intersect_key((array) $tidy($d['layout']), array_flip(['order', 'hidden', 'folded', 'tiles', 'tilesHidden', 'tileSize', 'tables']));
        if (isset($d['menu']) && is_array($d['menu'])) $clean['menu'] = array_intersect_key((array) $tidy($d['menu']), array_flip(['groups', 'items', 'hidden', 'pinned']));
        if (array_key_exists('layout', $d) && $d['layout'] === []) $clean['layout'] = [];
        $w = ['fk_id_user' => $u->id, 'page_key' => mb_substr($page, 0, 50)];
        $old = json_decode((string) DB::table('t_user_column_prefs')->where($w)->value('prefs_json'), true) ?: [];
        DB::table('t_user_column_prefs')->updateOrInsert($w, ['prefs_json' => json_encode(array_merge($old, $clean)), 'hidden_columns' => '', 'updated_at' => now()]);
    }
}
