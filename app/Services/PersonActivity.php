<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 26-12 16:21: "on every person: what he did in the tool, when, what he touched, with the evidence, in that same place; what he has; what he needs."
 * Nothing is written or copied here – every line is read from where the tool already keeps it:
 *   what he did   sys_audit_log + sys_history (before → after), sys_exports (files taken out), sys_risk_visits (time on high-risk screens), sys_user_sessions (device), sys_risk_evidence (pictures)
 *   what he has   role, shops, open work, devices, access for a while, access outside the tool
 *   what he needs cannot get in, asked for, tried and refused, both sides of a duty, not used, late work, papers missing
 * Only for the Owner's page (AccessDeskController asks for the right and for the real Owner).
 */
class PersonActivity
{
    public const KINDS = ['changed' => 'Changed', 'new' => 'Made new', 'deleted' => 'Deleted', 'decided' => 'Approved or decided', 'out' => 'Took out', 'in' => 'Signed in and out', 'refused' => 'Was refused', 'opened' => 'Opened'];
    private const ACTIONS = ['INSERT' => 'new', 'UPDATE' => 'changed', 'DELETE' => 'deleted', 'RESTORE' => 'changed', 'MERGE' => 'changed', 'UNMERGE' => 'changed', 'APPROVE' => 'decided', 'REJECT' => 'decided', 'LOCK' => 'decided', 'UNLOCK' => 'decided', 'EXPORT' => 'out',
        'LOGIN' => 'in', 'LOGOUT' => 'in', 'LOGIN_FAIL' => 'refused', 'DENIED' => 'refused', 'IP_BLOCKED' => 'refused', 'REVEAL' => 'opened', 'DUPLICATE_FORCED' => 'new', 'ROLLBACK' => 'changed', 'CUTOVER' => 'changed'];
    private const VERB = ['INSERT' => 'New', 'UPDATE' => 'Changed', 'DELETE' => 'Deleted', 'RESTORE' => 'Brought back', 'MERGE' => 'Merged', 'UNMERGE' => 'Took a merge back', 'APPROVE' => 'Approved', 'REJECT' => 'Refused', 'LOCK' => 'Locked', 'UNLOCK' => 'Unlocked', 'EXPORT' => 'Took out',
        'LOGIN' => 'Signed in', 'LOGOUT' => 'Signed out', 'LOGIN_FAIL' => 'Sign-in failed', 'DENIED' => 'Was refused', 'IP_BLOCKED' => 'Was refused: address not allowed', 'REVEAL' => 'Opened a secret of', 'DUPLICATE_FORCED' => 'New although it looked double', 'ROLLBACK' => 'Took back', 'CUTOVER' => 'Changed'];
    /** the tool's own notes, not something a person did */
    private const NOISE = ['sys_risk_evidence', 'sys_risk_visits', 'sys_undo', 'sys_exports'];
    /** what a table without a form of its own is called in the tool */
    private const NAMES = ['t_users' => 'Login', 'sys_settings' => 'Setting', 'mo_user_perms' => 'Rights', 'mo_user_scopes' => 'Shops and accounts seen', 'mo_user_shop_look' => 'Shops only looked at', 'mo_user_company_jobs' => 'Job in another company', 'mo_role_perms' => 'Rights of a job', 'mo_roles' => 'Job', 'mo_access_requests' => 'Request for a right', 'mo_field_rules' => 'Boxes of a form', 'sys_documents' => 'Document',
        'sys_share_links' => 'Share link', 'sys_vault' => 'Secret', 'sys_feedback' => 'Feedback', 'sys_field_options' => 'List of a box', 'sys_devices' => 'Device', 'sys_approvals' => 'Approval', 'sys_ip_allowlist' => 'Allowed address', 'api_connections' => 'Connection', 'drp_imports' => 'Dropship files', 'drp_items' => 'Dropship lines',
        't_sale_imports' => 'Sales files', 't_sale_buy_main' => 'Sale or purchase', 't_audit_main' => 'Marketplace audit files', 'pur_audit_gd' => 'Marketplace audit lines', 'fin_import_batches' => 'Loaded files', 'fin_bank_transactions' => 'Bank lines', 'fin_lots' => 'Stock lots', 'fin_expenses' => 'Expense', 'fin_statements' => 'Statement', 'fin_investor_ledger' => 'Partner money',
        'fin_fx_rates' => 'Exchange rate', 'mo_acct_register' => 'Accounts register', 'mo_acct_items' => 'Accounts register line', 'mo_vat_returns' => 'VAT return', 'mo_sku_aliases' => 'SKU name', 'mo_sku_codes' => 'SKU', 'mo_intake' => 'Captured paper', 'mail_messages' => 'E-mail', 'mail_rules' => 'E-mail rule',
        'pay_runs' => 'Pay month', 'pay_slips' => 'Pay slip', 'pay_estimates' => 'Pay estimate', 'pay_import_rows' => 'Pay file line', 'pc_costs' => 'Partner capital: cost', 'pc_people' => 'Partner capital: person', 'pc_pay_rules' => 'Partner capital: pay rule', 'pc_closings' => 'Partner capital: closed month', 'pc_products' => 'Partner capital: product', 'pc_cash' => 'Partner capital: money', 'pc_ventures' => 'Partner capital',
        'tasks' => 'Task', 'wh_parcels' => 'Parcel', 'wh_pick_tasks' => 'Picking', 'va_statements' => 'VA statement', 'bulk_jobs' => 'Bulk job', 'stock_send_shops' => 'Stock to a marketplace', 'product_assets' => 'Picture of a product', 'src_research' => 'Product research', 'acc_company_settings' => 'Accounts setting of a company', 'acc_person_settings' => 'Accounts setting of a person'];
    private const PAGE = 80; private const READ = 500; private const SAME_MINUTES = 10;

    private static function tz(): \DateTimeZone { static $z; return $z ??= new \DateTimeZone((string) Settings::get('OWNER_TIMEZONE', 1, 'Asia/Karachi') ?: 'Asia/Karachi'); }
    private static function local(string $at): \DateTimeImmutable { return (new \DateTimeImmutable($at, new \DateTimeZone((string) config('app.timezone', 'UTC'))))->setTimezone(self::tz()); }
    public static function when(string $at): string { return self::local($at)->format('j M Y, H:i'); }
    /** the first moment of the Owner's day, as it stands in the database */
    private static function dayStart(string $d): string { return (new \DateTimeImmutable($d . ' 00:00:00', self::tz()))->setTimezone(new \DateTimeZone((string) config('app.timezone', 'UTC')))->format('Y-m-d H:i:s'); }

    // ---------- what he did ----------

    /** $f: from, to (Owner's days), kind, q, before (a cursor: "time|id"). */
    public static function did(int $id, array $f = []): array
    {
        $from = ! empty($f['from']) ? self::dayStart((string) $f['from']) : null; $to = ! empty($f['to']) ? self::dayStart(date('Y-m-d', strtotime($f['to'] . ' +1 day'))) : null; $kind = isset(self::KINDS[$f['kind'] ?? '']) ? (string) $f['kind'] : ''; $q = mb_strtolower(trim((string) ($f['q'] ?? '')));
        $before = preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) ($f['before'] ?? '')) ? (string) $f['before'] : null;
        $span = function ($x, string $col) use ($from, $to, $before) { if ($from) $x->where($col, '>=', $from); if ($to) $x->where($col, '<', $to); if ($before) $x->where($col, '<', $before); return $x; };
        $rows = []; $read = 0; $cut = null;      // $cut: where the shortest full source stopped – nothing older than that is shown yet, so no line is missed
        $take = function ($query, string $col, callable $make) use (&$rows, &$read, &$cut) { $g = $query->orderByDesc($col)->orderByDesc('id')->limit(self::READ)->get(); $read += $g->count(); if ($g->count() === self::READ) $cut = max($cut ?? '', (string) $g->last()->$col); foreach ($g as $x) if ($r = $make($x)) $rows[] = $r; };

        $acts = $kind ? array_keys(array_filter(self::ACTIONS, fn ($k) => $k === $kind)) : null;
        if ($acts !== []) $take($span(DB::table('sys_audit_log')->where('user_id', $id)->whereNotIn('table_name', self::NOISE)->when($acts, fn ($x) => $x->whereIn('action', $acts)), 'created_at'), 'created_at', fn ($a) => self::audit($a));
        if (! $kind || $kind === 'changed') $take($span(DB::table('sys_history')->where('user_id', $id), 'changed_at'), 'changed_at', fn ($h) => ['at' => (string) $h->changed_at, 'kind' => 'changed', 'verb' => 'Changed', 'table' => (string) $h->entity, 'rid' => (int) $h->record_id, 'ch' => [[(string) ($h->field_label ?: $h->field_name ?: 'Change'), self::val($h->old_value), self::val($h->new_value)]], 'why' => null, 'ip' => null, 'key' => 'h' . $h->id, 'group' => $h->save_key ?: null]);
        if (! $kind || $kind === 'out') $take($span(DB::table('sys_exports')->where('user_id', $id), 'created_at'), 'created_at', fn ($e) => ['at' => (string) $e->created_at, 'kind' => 'out', 'verb' => 'Took out', 'table' => null, 'rid' => 0, 'what' => (string) $e->what, 'ch' => array_values(array_filter([$e->file_name ? ['File', null, (string) $e->file_name] : null, $e->row_count !== null ? ['Rows', null, number_format((int) $e->row_count)] : null, $e->columns ? ['Columns', null, mb_substr((string) $e->columns, 0, 300)] : null])),
            'why' => $e->unusual ? 'Unusual: ' . $e->unusual : null, 'flag' => (bool) $e->unusual, 'ip' => (string) $e->ip, 'device' => (string) $e->device, 'key' => 'e' . $e->id]);
        if (! $kind || $kind === 'opened') $take($span(DB::table('sys_risk_visits')->where('user_id', $id), 'started_at'), 'started_at', fn ($v) => ['at' => (string) $v->started_at, 'kind' => 'opened', 'verb' => 'Opened', 'table' => null, 'rid' => 0, 'what' => (string) ($v->title ?: $v->route), 'url' => (string) $v->route, 'ch' => [], 'why' => 'Stayed ' . self::stay((int) $v->seconds), 'ip' => (string) $v->ip, 'key' => 'v' . $v->id]);

        if ($cut) $rows = array_values(array_filter($rows, fn ($r) => $r['at'] >= $cut));
        usort($rows, fn ($a, $b) => [$b['at'], $b['key']] <=> [$a['at'], $a['key']]);
        $rows = self::onlyOnce($rows); $lines = self::together($rows);
        foreach ($lines as &$l) $l = self::inWords($l); unset($l);
        if ($q !== '') $lines = array_values(array_filter($lines, fn ($l) => str_contains(mb_strtolower($l['title'] . ' ' . $l['why'] . ' ' . json_encode($l['ch'], JSON_UNESCAPED_UNICODE) . ' ' . implode(' ', array_column($l['more'], 'title'))), $q)));
        $next = null; $all = count($lines);
        if ($all > self::PAGE) { $n = self::PAGE; while ($n < $all && $lines[$n]['raw'] === $lines[$n - 1]['raw']) $n++; if ($n < $all) { $next = $lines[$n - 1]['oldest']; $lines = array_slice($lines, 0, $n); } }      // the same second is never cut in two
        if (! $next && $cut) $next = $cut;
        self::evidence($id, $lines);
        $days = []; foreach ($lines as $l) { $d = self::local($l['raw']); $k = $d->format('Y-m-d'); $days[$k] ??= ['day' => $d->format('l, j F Y'), 'first' => null, 'last' => $d->format('H:i'), 'n' => 0, 'lines' => []]; $days[$k]['first'] = self::local($l['oldest'])->format('H:i'); $days[$k]['n'] += $l['n']; unset($l['oldest']); $days[$k]['lines'][] = $l; }
        return ['days' => array_values($days), 'next' => $next, 'sum' => $before ? null : self::sum($id, $from, $to), 'kinds' => self::KINDS];
    }

    private static function stay(int $s): string { return $s < 60 ? $s . ' seconds' : ($s < 3600 ? intdiv($s, 60) . ' minutes' : intdiv($s, 3600) . ' h ' . intdiv($s % 3600, 60) . ' min'); }

    private static function audit(object $a): ?array
    {
        $kind = self::ACTIONS[$a->action] ?? 'changed'; $c = json_decode((string) $a->changes_json, true) ?: []; $ch = []; $what = null; $flag = in_array($kind, ['deleted', 'refused'], true) || $a->action === 'REVEAL';
        if ($a->action === 'DENIED') { $what = (string) ($c['right'][1] ?? 'a screen'); $c = []; }
        elseif (in_array($a->action, ['LOGIN', 'LOGOUT', 'LOGIN_FAIL', 'IP_BLOCKED'], true)) { $what = ''; $c = array_diff_key($c, array_flip(['ip', 'device'])); }
        foreach ($c as $k => $v) { if (is_int($k)) continue; $ch[] = is_array($v) && array_is_list($v) && count($v) === 2 ? [(string) $k, self::val($v[0]), self::val($v[1])] : [(string) $k, null, self::val($v)]; }
        return ['at' => (string) $a->created_at, 'kind' => $kind, 'verb' => self::VERB[$a->action] ?? ucfirst(strtolower(str_replace('_', ' ', (string) $a->action))), 'table' => $what === null ? (string) $a->table_name : null, 'rid' => (int) $a->record_id, 'what' => $what, 'ch' => $ch, 'why' => $a->reason ? (string) $a->reason : null, 'ip' => (string) $a->ip, 'flag' => $flag, 'key' => 'a' . $a->id, 'act' => (string) $a->action];
    }

    private static function val($v): ?string
    {
        if ($v === null || $v === '') return null; if (is_bool($v)) return $v ? 'yes' : 'no';
        if (is_array($v)) $v = implode(', ', array_map(fn ($x) => is_scalar($x) || $x === null ? (string) $x : (string) json_encode($x, JSON_UNESCAPED_UNICODE), $v)); $v = (string) $v;
        if (str_starts_with($v, '{') && is_array($j = json_decode($v, true))) $v = implode(', ', array_map(fn ($k, $x) => str_replace('_', ' ', (string) $k) . ': ' . (is_scalar($x) || $x === null ? (string) $x : 'more'), array_keys($j), $j));
        if (preg_match('/^-?\d+\.\d{3,}$/', $v)) $v = rtrim(rtrim($v, '0'), '.');
        return mb_strlen($v) > 300 ? mb_substr($v, 0, 300) . '…' : $v;
    }

    /** A file taken out stands in two places (the audit log and the list of files) – shown once, the fuller line. */
    private static function onlyOnce(array $rows): array
    {
        $files = array_filter($rows, fn ($r) => $r['key'][0] === 'e'); if (! $files) return $rows; $t = array_map(fn ($r) => strtotime($r['at']), $files);
        return array_values(array_filter($rows, function ($r) use ($t) { if (($r['act'] ?? '') !== 'EXPORT') return true; foreach ($t as $x) if (abs($x - strtotime($r['at'])) <= 5) return false; return true; }));
    }

    /** The same thing done many times in one go (an import, a bulk change) is one line that opens; the fields of one save are one line. */
    private static function together(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) { $r += ['what' => null, 'url' => null, 'device' => null, 'flag' => false, 'group' => null, 'act' => null]; $i = count($out) - 1; $p = $i >= 0 ? $out[$i] : null;
            if ($p && $r['key'][0] === 'h' && $p['key'][0] === 'h' && $r['rid'] === $p['rid'] && $r['table'] === $p['table'] && ($r['group'] ? $r['group'] === $p['group'] : $r['at'] === $p['at']) && ! $p['items']) { $out[$i]['ch'] = array_merge($r['ch'], $p['ch']); $out[$i]['oldest'] = $r['at']; continue; }
            if ($p && $p['kind'] === $r['kind'] && $p['verb'] === $r['verb'] && $r['kind'] !== 'in' && ($r['table'] ? $p['table'] === $r['table'] : $p['what'] === $r['what'] && ! $p['table']) && strtotime($p['oldest']) - strtotime($r['at']) <= 60 * self::SAME_MINUTES) {
                if (! $out[$i]['items']) $out[$i]['items'][] = array_diff_key($p, ['items' => 1]); $out[$i]['items'][] = $r; $out[$i]['oldest'] = $r['at']; $out[$i]['flag'] = $p['flag'] || $r['flag']; continue; }
            $out[] = $r + ['items' => [], 'oldest' => $r['at']]; }
        return $out;
    }

    /** "Login · Name", "Rights · Name": the words of the tool, never the name of a table. */
    private static function name(string $table, ?int $rid): string
    {
        $full = (string) RecordService::refText($table, $rid); if (! isset(self::NAMES[$table])) return $full; $n = self::NAMES[$table]; if (! $rid) return $n;
        if (in_array($table, ['mo_user_perms', 'mo_user_scopes', 'mo_user_shop_look', 'mo_user_company_jobs'], true)) return $n . ' · ' . ((string) DB::table('t_users')->where('id', $rid)->value('display_name') ?: 'login no. ' . $rid);
        $what = (string) RecordService::refText($table, null); return str_starts_with($full, $what) ? $n . mb_substr($full, mb_strlen($what)) : $full;
    }

    /** The shops by their names, not by their numbers. */
    private static function plain(?string $v, string $key, array $ch): ?string
    {
        if ($v === null) return null;
        if ($key === 'ids' && preg_match('/^\d+(, \d+)*$/', $v) && in_array('SHOP', array_column($ch, 2), true)) { $n = DB::table('t_branches')->whereIn('id', explode(', ', $v))->pluck('shop_name')->all(); if ($n) return mb_substr(implode(', ', $n), 0, 300); }
        return $v;
    }

    private static function inWords(array $r): array
    {
        $n = max(1, count($r['items'])); $one = fn (array $x) => $x['table'] ? self::name($x['table'], $x['rid'] ?: null) : (string) $x['what'];
        $title = $n > 1 ? ($r['table'] ? $r['verb'] . ' ' . $n . ' × ' . self::name($r['table'], null) : $r['verb'] . ' ' . $n . ' × ' . $r['what']) : trim($r['verb'] . ' ' . $one($r)); $form = $r['table'] ? RecordService::formOfTable($r['table']) : null;
        return ['raw' => $r['at'], 'oldest' => $r['oldest'], 'at' => self::local($r['at'])->format('H:i'), 'kind' => $r['kind'], 'title' => $title, 'n' => $n, 'ch' => $n > 1 ? [] : self::fields($form, $r['ch']), 'why' => (string) $r['why'], 'flag' => $r['flag'], 'ip' => (string) $r['ip'], 'device' => $r['device'],
            'url' => $n > 1 ? null : ($r['url'] ?: ($form && $r['rid'] && $r['kind'] !== 'deleted' ? "#/rec/$form/{$r['rid']}" : null)), 'form' => $form, 'rid' => $r['rid'], 'pic' => null,
            'more' => $n > 1 ? array_map(fn ($x) => ['at' => self::local($x['at'])->format('H:i'), 'title' => $one($x), 'ch' => self::fields($form, $x['ch']), 'why' => (string) $x['why'], 'url' => $x['url'] ?: ($form && $x['rid'] && $x['kind'] !== 'deleted' ? "#/rec/$form/{$x['rid']}" : null)], array_slice($r['items'], 0, 60)) : []];
    }

    /** Field names and chosen values in words. */
    private static function fields(?string $form, array $ch): array
    {
        static $lab = []; if (! $ch) return [];
        if ($form && ! isset($lab[$form])) { $lab[$form] = []; foreach (Registry::fields($form) as $f) if ($f['column_name']) $lab[$form][$f['column_name']] ??= (string) $f['label']; }
        $out = [];
        foreach (array_slice($ch, 0, 40) as [$k, $a, $b]) {
            [$a, $b] = [self::plain($a, $k, $ch), self::plain($b, $k, $ch)];
            if (str_starts_with($k, 'f_') || $k === 'view_only') [$a, $b] = array_map(fn ($x) => $x === '1' ? 'yes' : ($x === '0' ? 'no' : $x), [$a, $b]);
            if ($form && isset($lab[$form][$k]) && $lab[$form][$k] !== '') { try { [$a, $b] = array_map(fn ($x) => self::val($x), RecordService::labelChanges($form, [$k => [$a, $b]])[$k] ?? [$a, $b]); } catch (\Throwable $e) {} $k = $lab[$form][$k]; }
            else $k = ucfirst(trim(str_replace('_', ' ', preg_replace('/^(f_|d_|fk_id_|l_|i_|e_)/', '', $k))));
            $out[] = [$k, $a, $b];
        }
        return $out;
    }

    /** Which device it was, and the picture of the screen when the tool kept one. */
    private static function evidence(int $id, array &$lines): void
    {
        if (! $lines) return; $new = $lines[0]['raw']; $old = end($lines)['raw'];
        $ses = DB::table('sys_user_sessions')->where('user_id', $id)->where('started_at', '<=', $new)->where(fn ($w) => $w->whereNull('last_seen_at')->orWhere('last_seen_at', '>=', $old))->orderByDesc('id')->limit(300)->get(['ip', 'device_label', 'started_at', 'last_seen_at', 'ended_at']);
        $pics = DB::table('sys_risk_evidence')->where('user_id', $id)->whereBetween('created_at', [date('Y-m-d H:i:s', strtotime($old) - 120), date('Y-m-d H:i:s', strtotime($new) + 120)])->orderBy('id')->get(['id', 'form_key', 'record_id', 'created_at']);
        foreach ($lines as &$l) {
            if ($l['ip'] === '127.0.0.1') { $l['ip'] = ''; $l['device'] = 'Worked out by the tool itself in this name, not by hand'; }      // a load or a nightly run started on the server
            elseif (! $l['device']) foreach ($ses as $s) if ($s->started_at <= date('Y-m-d H:i:s', strtotime($l['raw']) + 5) && (! $s->last_seen_at || date('Y-m-d H:i:s', strtotime((string) $s->last_seen_at) + 300) >= $l['raw']) && ($l['ip'] === '' || $s->ip === $l['ip'])) { $l['device'] = (string) $s->device_label; if ($l['ip'] === '') $l['ip'] = (string) $s->ip; break; }
            if ($l['form'] && $l['rid']) foreach ($pics as $p) if ($p->form_key === $l['form'] && (int) $p->record_id === $l['rid'] && abs(strtotime((string) $p->created_at) - strtotime($l['raw'])) <= 120) { $l['pic'] = '/api/risk/evidence/' . $p->id; break; }
            unset($l['form'], $l['rid']);
        }
    }

    /** The numbers on top, for the chosen days. */
    private static function sum(int $id, ?string $from, ?string $to): array
    {
        $w = function ($x, string $c = 'created_at') use ($from, $to) { if ($from) $x->where($c, '>=', $from); if ($to) $x->where($c, '<', $to); return $x; };
        $n = array_fill_keys(array_keys(self::KINDS), 0);
        foreach ($w(DB::table('sys_audit_log')->where('user_id', $id)->whereNotIn('table_name', self::NOISE))->where('action', '<>', 'EXPORT')->selectRaw('action, COUNT(*) n')->groupBy('action')->pluck('n', 'action') as $a => $c) $n[self::ACTIONS[$a] ?? 'changed'] += (int) $c;
        $n['changed'] += $w(DB::table('sys_history')->where('user_id', $id), 'changed_at')->count(); $n['out'] = $w(DB::table('sys_exports')->where('user_id', $id))->count(); $n['opened'] += $w(DB::table('sys_risk_visits')->where('user_id', $id), 'started_at')->count();
        $z = self::tz()->getOffset(new \DateTimeImmutable('now')); $days = $w(DB::table('sys_audit_log')->where('user_id', $id))->selectRaw("COUNT(DISTINCT DATE(DATE_ADD(created_at, INTERVAL $z SECOND))) d")->value('d');
        $first = DB::table('sys_audit_log')->where('user_id', $id)->min('created_at');
        return ['n' => $n, 'days' => (int) $days, 'first' => $first ? self::local((string) $first)->format('j M Y') : null];
    }

    // ---------- what he has ----------

    public static function has(int $id): array
    {
        $u = DB::table('t_users')->where('id', $id)->first() ?? throw new \InvalidArgumentException('Person not found.'); $acc = (int) ($u->fk_id_account ?? 0); $today = date('Y-m-d H:i:s');
        $open = DB::table('tasks')->where('owner_user_id', $id)->whereNotIn('status', ['DONE', 'APPROVED', 'CANCELLED', 'IN_LINE']); $o = [];
        $o[] = ['Open tasks', (clone $open)->count(), ($late = (clone $open)->whereNotNull('due_at')->where('due_at', '<', $today)->count()) ? $late . ' late' : null, null];
        $o[] = ['Done, waits for approval', DB::table('tasks')->where('owner_user_id', $id)->where('status', 'DONE')->whereNull('approved_at')->count(), null, null];
        if ($acc) { $o[] = ['Shops owned or sold on', DB::table('t_branches')->where(fn ($w) => $w->where('fk_id_owner', $acc)->orWhere('fk_id_seller', $acc))->where(fn ($w) => $w->whereNull('f_active')->orWhere('f_active', 1))->count(), null, null];
            $o[] = ['Bank accounts on the record', DB::table('t_account_banks')->where('fk_id_account', $acc)->count(), null, null]; $o[] = ['E-mails on the record', DB::table('t_account_emails')->where('fk_id_account', $acc)->count(), null, null]; }
        $dev = DB::table('sys_trusted_devices')->where('user_id', $id)->whereNull('ended_at')->orderByDesc('id')->limit(20)->get();
        $o[] = ['Places outside the tool', DB::table('mo_outside_access')->where('user_id', $id)->whereNull('back_at')->count(), null, 'ex'];
        $ses = DB::table('sys_user_sessions')->where('user_id', $id)->whereNull('ended_at')->orderByDesc('last_seen_at')->limit(10)->get(['device_label', 'ip', 'last_seen_at']);
        return ['counts' => array_map(fn ($x) => ['label' => $x[0], 'n' => $x[1], 'note' => $x[2], 'tab' => $x[3]], $o), 'trusted' => $dev->count(), 'person' => $acc ?: null, 'devices' => $ses->map(fn ($s) => ['name' => (string) $s->device_label, 'ip' => (string) $s->ip, 'last' => $s->last_seen_at ? self::when((string) $s->last_seen_at) : ''])->all()];
    }

    // ---------- what he needs ----------

    /** Each line: how serious (1 must, 2 should, 3 good to have), the words, and the button that settles it. */
    public static function needs(int $id): array
    {
        $u = DB::table('t_users')->where('id', $id)->first() ?? throw new \InvalidArgumentException('Person not found.'); if ($u->role_code === 'OWNER' && ! $u->custom_role) return [];
        $out = []; $add = function (int $w, string $t, string $s = '', array $b = []) use (&$out) { $out[] = ['w' => $w, 'title' => $t, 'sub' => $s, 'btn' => $b]; }; $acc = (int) ($u->fk_id_account ?? 0);
        if (! $u->f_active) return [];
        foreach (LoginHelp::problems() as $p) if ($p['id'] === $id) $add(1, 'Cannot get in: ' . $p['problem'], $p['tries'] ? $p['tries'] . ' tries since' : '', empty($u->password_hash) ? [['Send the invitation again', 'invite', $id, '']] : ($p['go'] ? [[$p['go'][0], 'go', $p['go'][1], '']] : []));
        foreach (DB::table('mo_access_requests')->where('user_id', $id)->where('status', 'OPEN')->get() as $q) $add(1, 'Asks for: ' . Perm::label($q->perm_code), $q->note ? '“' . $q->note . '”' : '', [['Give for 1 day', 'req', $q->id, 'day'], ['Give for good', 'req', $q->id, 'good'], ['No', 'req', $q->id, 'no']]);
        $asked = DB::table('mo_access_requests')->where('user_id', $id)->pluck('perm_code')->map(fn ($c) => Perm::label((string) $c))->all(); $tried = [];
        foreach (DB::table('sys_audit_log')->where('user_id', $id)->where('action', 'DENIED')->where('created_at', '>=', now()->subDays(30))->orderByDesc('id')->limit(300)->get(['changes_json', 'created_at']) as $a) { $r = (string) ((json_decode((string) $a->changes_json, true) ?: [])['right'][1] ?? ''); if ($r === '' || in_array($r, $asked, true)) continue; $tried[$r]['n'] = ($tried[$r]['n'] ?? 0) + 1; $tried[$r]['last'] ??= (string) $a->created_at; }
        $codes = []; foreach (AccessDesk::functions() as $c => $f) $codes[Perm::label($c)] = $c; uasort($tried, fn ($a, $b) => $b['n'] <=> $a['n']);
        foreach (array_slice($tried, 0, 5, true) as $r => $x) if (isset($codes[$r]) && ! Perm::has($u, $codes[$r])) $add(2, 'Tried ' . $x['n'] . ' time' . ($x['n'] === 1 ? '' : 's') . ' and was refused: ' . $r, 'Last on ' . self::when($x['last']) . '. Is it part of the work?', [['Give for 1 day', 'give', $id, $codes[$r]], ['Give for good', 'set', $id, $codes[$r]]]);
        if (Perm::shops($u) === [0]) $add(1, 'Has no shop, so the lists of orders and products are empty', 'This job sees only its own shops', [['Choose the shops', 'tab', 'wh', '']]);
        foreach (Duties::conflicts($u) as $d) $add(2, ucfirst($d['text']), 'One person on both sides', [['Take the approving away', 'cut', $id, $d['key']]]);
        if (AccessDesk::outside($u) && ! $u->access_until) $add(2, 'Is from outside and has no end date', '', [['End in 30 days', 'end', $id, date('Y-m-d', strtotime('+30 days'))]]);
        if (! $acc) $add(2, 'The login is not joined to a person', 'Pay, VA scores and alerts go by the person, not by the login', [['Join it on the Users page', 'go', '#/users', '']]);
        else {
            if (! DB::table('t_account_mobiles')->where('fk_id_account', $acc)->exists()) $add(3, 'No mobile number on the record', 'WhatsApp and calls cannot reach this person', [['Open the record', 'go', '#/rec/t_account/' . $acc, '']]);
            if (! DB::table('sys_document_links')->whereIn('entity', array_values(array_unique(array_filter(['t_account', 'party', RecordService::formOfTable('t_account')]))))->where('entity_id', $acc)->exists()) $add(3, 'No paper on the record', 'For example the contract or an ID', [['Open the record', 'go', '#/rec/t_account/' . $acc, '']]);
        }
        $late = DB::table('tasks')->where('owner_user_id', $id)->whereNotIn('status', ['DONE', 'APPROVED', 'CANCELLED', 'IN_LINE'])->whereNotNull('due_at')->where('due_at', '<', now())->count(); if ($late) $add(2, $late . ' task' . ($late === 1 ? ' is' : 's are') . ' late', '', [['See the tasks', 'go', '#/tasks?scope=all&person=' . $id, '']]);
        $no = []; foreach (DB::table('tasks')->where('owner_user_id', $id)->whereNotIn('status', ['DONE', 'APPROVED', 'CANCELLED', 'IN_LINE'])->whereNotNull('fix_url')->orderBy('id')->limit(200)->get(['id', 'title', 'fix_url', 'owner_user_id']) as $t) if (($c = AccessDesk::task($t, $u)) && ! $c['ok'] && $c['btn']) $no[$c['btn'][0][3]][] = [$t->title, $c];
        foreach (array_slice($no, 0, 4) as $g) $add(2, count($g) . ' open task' . (count($g) === 1 ? '' : 's') . ' cannot be done: ' . $g[0][1]['text'], implode(' · ', array_map(fn ($x) => mb_substr((string) $x[0], 0, 60), array_slice($g, 0, 2))), $g[0][1]['btn']);      // part 3: the task and the right belong together
        $rv = AccessReview::list(); if ($rv['ready']) foreach ($rv['rows'] as $r) if ($r['user_id'] === $id) $add(3, 'May ' . ($r['level'] === 'edit' ? 'change' : 'see') . ' ' . $r['area_name'] . ' but has not used it for 30 days', $r['last'] ? 'Last on ' . $r['last'] : 'Never opened', [['Take it away', 'area', $id, $r['area']]]);
        if (empty($u->totp_secret) && TwoStep::required($u)) $add(3, 'Two-step sign-in is not set up yet', 'It is asked at the next sign-in');
        usort($out, fn ($a, $b) => $a['w'] <=> $b['w']);
        return $out;
    }
}
