<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Due engine (R-C-46): every stored renewal / expiry / payment date of sys_due_sources reminds. Nightly: a date within its source's remind days becomes one due item
 * (dedupe source table + row + date column + date), the owner gets a reminder and the event DUE_SOON fires; on the date, if not done, the item's task opens
 * (ACC_DUE_ITEM or the source's own code). The item closes by its done rule: the date was moved forward, the row is no longer active, or a person marks it done
 * (recurring sources – card bill, salary – then move their date on by their months).
 */
class DueEngine
{
    private static function owner(object $src, object $row, int $ent): int
    {
        $rule = (string) $src->owner_rule;
        if (str_starts_with($rule, 'record.')) { $col = substr($rule, 7); $v = $row->$col ?? null;
            if ($v && in_array($col, ['fk_id_account'], true)) { $u = TaskOwner::usable((int) DB::table('t_users')->where('fk_id_account', $v)->where('f_active', 1)->value('id')); if ($u) return $u; }
            elseif ($v && ($u = TaskOwner::usable((int) $v))) return $u; }      // the same owner order as rule tasks: active, not absent, else his cover (R-G_CORE-94)
        if (str_starts_with($rule, 'role:')) { $role = substr($rule, 5); if ($u = TaskEngine::fewestOpen($role, $ent)) return $u; }
        return Owners::pick($ent);      // owner 10-12: any Owner login (fewest open), never only the first
    }

    private static function title(object $src, object $row): string
    {
        $person = isset($row->fk_id_account) ? (string) DB::table('t_account')->where('id', $row->fk_id_account)->selectRaw("TRIM(CONCAT_WS(' ', first_name, sur_name)) n")->value('n') : '';
        $mp = isset($row->fk_id_marketplace) && $row->fk_id_marketplace ? (string) DB::table('cat_marketplaces')->where('id', $row->fk_id_marketplace)->value('marketplace_short') : '';
        $t = preg_replace_callback('/(\b(?:ending|of|for|no\.?)\s+)?\{(\w+)\}/i', function ($m) use ($person, $mp, $row) { $v = match ($m[2]) { 'person' => $person ?: '#' . ($row->fk_id_account ?? ''), 'marketplace' => $mp ?: '—', default => trim((string) ($row->{$m[2]} ?? '')) }; return $v === '' ? '' : $m[1] . $v; }, (string) $src->title_template);
        $t = trim(preg_replace('/\s{2,}/', ' ', $t));      /* audit 10-12: an empty value ("Bank card ending  expires") – the gap goes, and the person says whose it is */
        if ($person && ! str_contains((string) $src->title_template, '{person}') && preg_match('/\{\w+\}/', (string) $src->title_template) && preg_match_all('/\{(\w+)\}/', (string) $src->title_template, $mm) && array_filter($mm[1], fn ($k) => trim((string) ($row->{$k} ?? '')) === '')) $t .= ' · ' . $person;
        return mb_substr($t, 0, 200);
    }

    /** The rows of one source: active by its where rule, scoped to the company. */
    private static function rows(object $src, int $ent, ?string $until = null, ?string $today = null)
    {
        $t = $src->source_table; $c = $src->date_column; if (! Schema::hasTable($t) || ! Schema::hasColumn($t, $c)) return collect();
        $q = DB::table($t)->whereNotNull($c);
        if ($src->where_rule) $q->whereRaw('(' . $src->where_rule . ')');
        if (Schema::hasColumn($t, 'fk_id_ent')) $q->where('fk_id_ent', $ent); elseif (Schema::hasColumn($t, 'company_id')) $q->where('company_id', $ent);
        elseif (Schema::hasColumn($t, 'fk_id_account')) $q->whereIn('fk_id_account', DB::table('t_account')->where('fk_id_ent', $ent)->select('id'));
        if ($until) $q->where($c, '<=', $until);
        $rows = $q->get();
        if ($t === 'cat_company_house' && ($off = CompaniesHouse::off($ent))) $rows = $rows->reject(fn ($r) => in_array((int) $r->id, $off, true))->values();      // owner 24-12: reminders of this company are switched off
        /* owner 10-12 (ease): what is history is not a task – set on the source, in the back end */
        if (($hd = (int) ($src->history_days ?? 0)) > 0) { $old = date('Y-m-d', strtotime(($today ?? date('Y-m-d')) . " -$hd days")); $rows = $rows->filter(fn ($r) => substr((string) $r->{$c}, 0, 10) >= $old)->values(); }
        if (($g = (string) ($src->one_per ?? '')) !== '' && Schema::hasColumn($t, $g)) $rows = $rows->sortByDesc(fn ($r) => (string) $r->{$c})->unique(fn ($r) => (string) ($r->{$g} ?? 'row' . $r->id))->values();      /* only the latest date of each person / group */
        return $rows;
    }

    public static function key(object $src, int $rowId, string $date): string { return $src->source_table . ':' . $rowId . ':' . $src->date_column . ':' . $date; }

    public static function run(int $ent, ?string $today = null, ?array $tables = null): array
    {
        $today ??= date('Y-m-d'); $n = ['new' => 0, 'reminded' => 0, 'tasks' => 0, 'closed' => 0, 'skipped' => 0];
        foreach (DB::table('sys_due_sources')->where('f_active', 1)->when($tables, fn ($q) => $q->whereIn('source_table', $tables))->orderBy('id')->get() as $src) {
            if ($src->source_table === 'acc_obligations') continue;      // the Accountancy Hub raises its own deadlines (ACC_COMPLIANCE_DUE)
            try { $rows = self::rows($src, $ent, null, $today); } catch (\Throwable $e) { report($e); continue; }
            $live = [];
            foreach ($rows as $row) {
                $date = substr((string) $row->{$src->date_column}, 0, 10);
                if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < '1900-01-01') { $n['skipped']++; continue; }      // live 27-11: an old record with an empty / zero date stopped the whole nightly job
                $live[(int) $row->id] = $date;
                if ($date > date('Y-m-d', strtotime("$today +{$src->remind_days} days"))) continue;
                if ($src->source_table === 'cat_company_house' && DB::table('acc_obligations')->where('entity_id', $row->id)->whereIn('entity_type', ['COMPANY', 'company', 'cat_company_house'])->where('due_date', $date)->exists()) { $n['skipped']++; continue; }      // tracked in the Hub: no double task
                $item = DB::table('sys_due_items')->where('fk_id_source', $src->id)->where('record_id', $row->id)->where('due_date', $date)->first();
                if ($item && in_array($item->status, ['DONE', 'IGNORED'], true)) continue;
                if (! $item) {
                    $owner = self::owner($src, $row, $ent); $title = self::title($src, $row);
                    $id = DB::table('sys_due_items')->insertGetId(['fk_id_ent' => $ent, 'fk_id_source' => $src->id, 'record_id' => $row->id, 'due_date' => $date, 'title' => $title, 'status' => 'REMINDED', 'source_key' => self::key($src, (int) $row->id, $date), 'owner_user_id' => $owner, 'reminded_at' => now(), 'updated_at' => now(),
                        'amount' => isset($row->price) ? $row->price : (isset($row->salary) ? $row->salary : null), 'fk_id_currency' => $row->fk_id_currency ?? null]);
                    if ($owner) Notify::push($owner, 'DUE', "$title – due $date", '#/due', null, true, 'DAY');
                    if ($src->source_table === 't_account_mobiles') foreach (DB::table('t_branches')->where('fk_id_mobile', $row->id)->where('f_active', 1)->pluck('id') as $shop) {      // the SIM is on a shop kit: the shop's VA is told too
                        $va = SalesImport::vaAccount((int) $shop, $today); $vu = $va ? (int) DB::table('t_users')->where('fk_id_account', $va)->where('f_active', 1)->value('id') : 0; if ($vu && $vu !== $owner) Notify::push($vu, 'DUE', "$title – due $date", '#/due', null, true, 'DAY'); }
                    if ($src->copy_role) foreach (DB::table('t_users')->where('role_code', $src->copy_role)->where('f_active', 1)->where('fk_id_ent', $ent)->pluck('id') as $u) if ((int) $u !== $owner) Notify::push((int) $u, 'DUE', "$title – due $date", '#/due', null, true, 'DAY');
                    EventBus::fire('DUE_SOON', $src->source_table, (int) $row->id, ['due_item' => $id, 'date' => $date, 'title' => $title], $ent);
                    $item = DB::table('sys_due_items')->where('id', $id)->first(); $n['new']++; $n['reminded']++;
                }
                elseif (str_contains((string) $item->title, '  ')) {      /* audit 10-12: an old title with an empty value ("ending  expires") is written again, on its task too */
                    $t2 = self::title($src, $row); DB::table('sys_due_items')->where('id', $item->id)->update(['title' => $t2]); if ($item->fk_id_task) DB::table('tasks')->where('id', $item->fk_id_task)->where('title', 'like', '%  %')->update(['title' => mb_substr($t2, 0, 255)]); $item->title = $t2;
                }
                if ($date <= $today && ! $item->fk_id_task && ($src->code ?? '') === 'CASE_REPLY') { if ($item->status !== 'OVERDUE') DB::table('sys_due_items')->where('id', $item->id)->update(['status' => 'OVERDUE', 'updated_at' => now()]); continue; }      /* R-A_SALES-90 a case has its own task (SALE_QUERY) – the due item only shows it, no new task code */
                if ($date <= $today && ! $item->fk_id_task) {      // on the date and not done: the task
                    $tid = TaskEngine::open($src->task_code ?: 'ACC_DUE_ITEM', [$item->source_key ?: self::key($src, (int) $row->id, $date)], $item->title . ' – due ' . $date, ['ent' => $ent, 'owner_user_id' => (int) $item->owner_user_id ?: null, 'module' => $src->source_table, 'record_id' => (int) $row->id, 'fix_url' => '#/due']);
                    DB::table('sys_due_items')->where('id', $item->id)->update(['fk_id_task' => $tid, 'status' => 'OVERDUE', 'updated_at' => now()]); $n['tasks']++;
                }
            }
            // done by a payment: a salary booked to the person, a card bill paid to the card provider (± 7 days of the date) – a recurring date then moves on
            if ($src->recur_months) foreach (DB::table('sys_due_items')->where('fk_id_source', $src->id)->where('fk_id_ent', $ent)->whereIn('status', ['UPCOMING', 'REMINDED', 'OVERDUE'])->get() as $it) {
                $row = DB::table($src->source_table)->where('id', $it->record_id)->first(); if (! $row) continue;
                $payee = $src->source_table === 't_account_job_history' ? ($row->fk_id_account ?? null) : ($row->fk_cc_provider_id ?? null); if (! $payee) continue;
                $paid = DB::table('fin_expenses')->where('fk_id_ent', $ent)->where('f_active', 1)->where('fk_id_payee', $payee)->whereBetween('d_expense', [date('Y-m-d', strtotime($it->due_date . ' -7 days')), date('Y-m-d', strtotime($it->due_date . ' +7 days'))])
                    ->when($src->source_table === 't_account_job_history', fn ($q) => $q->whereIn('category_code', ['SALARY', 'SALARIES', 'WAGES']))->orderBy('id')->first(['id', 'd_expense']);
                if (! $paid) continue;
                $next = date('Y-m-d', strtotime($it->due_date . ' +' . (int) $src->recur_months . ' months')); DB::table($src->source_table)->where('id', $it->record_id)->where($src->date_column, $it->due_date)->update([$src->date_column => $next]);
                $live[(int) $it->record_id] = $next; self::close($it, $src, "paid on {$paid->d_expense} (expense #{$paid->id}), next $next", $ent); $n['closed']++;
            }
            // done rule: the date was moved forward, or the row is no longer active / gone
            foreach (DB::table('sys_due_items')->where('fk_id_source', $src->id)->where('fk_id_ent', $ent)->whereIn('status', ['UPCOMING', 'REMINDED', 'OVERDUE'])->get() as $it) {
                $now = $live[(int) $it->record_id] ?? null; if ($now === $it->due_date) continue;
                self::close($it, $src, $now ? ($now > $it->due_date ? 'date moved forward' : 'date changed') : ((int) ($src->history_days ?? 0) > 0 && $it->due_date < date('Y-m-d', strtotime($today . ' -' . (int) $src->history_days . ' days')) ? 'older than ' . (int) $src->history_days . ' days – kept as history' : ((string) ($src->one_per ?? '') !== '' && DB::table($src->source_table)->where('id', $it->record_id)->exists() ? 'a newer line of the same person counts' : ($src->source_table === 'cat_company_house' && in_array((int) $it->record_id, CompaniesHouse::off($ent), true) ? 'reminders switched off for this company' : 'no longer due (inactive or removed)'))), $ent); $n['closed']++;
            }
        }
        return $n;
    }

    private static function close(object $it, object $src, string $how, int $ent): void
    {
        DB::table('sys_due_items')->where('id', $it->id)->update(['status' => 'DONE', 'done_at' => now(), 'done_how' => mb_substr($how, 0, 120), 'updated_at' => now()]);
        if ($it->source_key) TaskEngine::close($src->task_code ?: 'ACC_DUE_ITEM', [$it->source_key], $how);
        EventBus::fire('DUE_ITEM_CLOSED', $src->source_table, (int) $it->record_id, ['due_item' => (int) $it->id, 'rule' => $how], $ent);
    }

    /** Owner 10-12 (ease): what the engine watches is set in the tool, not in the code – days of reminder, on / off, after how many days a date is history. */
    public static function sources(): array
    {
        return ['sources' => DB::table('sys_due_sources')->orderBy('chip')->orderBy('id')->get(['id', 'chip', 'title_template', 'source_table', 'date_column', 'remind_days', 'f_active', 'one_per', 'history_days', 'recur_months'])
            ->map(fn ($x) => ['id' => (int) $x->id, 'chip' => $x->chip ?: $x->source_table, 'what' => preg_replace('/\s*[#–-]?\s*\{[^}]+\}/u', '', (string) $x->title_template), 'remind_days' => (int) $x->remind_days, 'on' => (bool) $x->f_active, 'one_per' => $x->one_per ? 'only the latest date of each ' . (str_contains((string) $x->one_per, 'account') ? 'person' : 'record') : null, 'history_days' => $x->history_days !== null ? (int) $x->history_days : null, 'every' => $x->recur_months ? (int) $x->recur_months : null])->all()];
    }

    public static function saveSource(int $id, array $d, ?object $u): array
    {
        if (($u->role_code ?? null) !== 'OWNER') throw new \InvalidArgumentException('Only the Owner changes what is watched.');
        $src = DB::table('sys_due_sources')->where('id', $id)->first() ?? throw new \InvalidArgumentException('Not found.');
        $new = ['remind_days' => max(0, min(365, (int) ($d['remind_days'] ?? $src->remind_days))), 'f_active' => array_key_exists('on', $d) ? (int) (bool) $d['on'] : (int) $src->f_active,
            'history_days' => array_key_exists('history_days', $d) ? (($d['history_days'] === null || $d['history_days'] === '' || (int) $d['history_days'] <= 0) ? null : min(36500, (int) $d['history_days'])) : $src->history_days];
        DB::table('sys_due_sources')->where('id', $id)->update($new);
        Audit::log('sys_due_sources', $id, 'UPDATE', $new, 'Due dates › what is watched');
        return ['message' => 'Saved – it counts from the next run (every night, or when a record is saved)'];
    }

    /** A person marks a due item done: a recurring source (card bill, salary) moves its date on by its months. */
    public static function done(int $ent, int $itemId, ?object $u): array
    {
        $it = DB::table('sys_due_items')->where('id', $itemId)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Due item not found.');
        $src = DB::table('sys_due_sources')->where('id', $it->fk_id_source)->first(); if (in_array($it->status, ['DONE', 'IGNORED'], true)) return ['message' => 'Already done.'];
        $role = $u->role_code ?? null; if ($role !== 'OWNER' && (int) $it->owner_user_id !== (int) ($u->id ?? 0) && ! ($role === 'FINANCE' && str_contains((string) $src->owner_rule, 'FINANCE'))) throw new \InvalidArgumentException('Only its owner or the Owner marks this done.');
        $next = null;
        if ($src->recur_months) { $next = date('Y-m-d', strtotime($it->due_date . ' +' . (int) $src->recur_months . ' months')); DB::table($src->source_table)->where('id', $it->record_id)->update([$src->date_column => $next]); }
        self::close($it, $src, 'marked done by ' . ($u->display_name ?? 'user') . ($next ? ", next $next" : ''), $ent);
        Audit::log('sys_due_items', $itemId, 'UPDATE', ['done' => true, 'next date' => $next], null, $ent);
        return ['message' => 'Done.' . ($next ? " Next date: $next." : ''), 'next' => $next];
    }

    /** Due soon (PHASE_07): open items with their source chip; Owner sees all, Finance the card / salary / subscription items, others their own. */
    public static function list(int $ent, ?object $u, array $f = []): array
    {
        $q = DB::table('sys_due_items as i')->join('sys_due_sources as s', 's.id', '=', 'i.fk_id_source')->leftJoin('t_users as o', 'o.id', '=', 'i.owner_user_id')->where('i.fk_id_ent', $ent)
            ->whereIn('i.status', ($f['status'] ?? '') === 'done' ? ['DONE', 'IGNORED'] : ['UPCOMING', 'REMINDED', 'OVERDUE']);
        $role = $u->role_code ?? null;
        if ($role === 'FINANCE') $q->where(fn ($w) => $w->where('i.owner_user_id', $u->id)->orWhereIn('s.chip', ['Bank card', 'Card bill', 'Salary', 'Subscription']));
        elseif ($role !== 'OWNER') $q->where('i.owner_user_id', $u->id ?? 0);
        if (! empty($f['chip'])) $q->where('s.chip', $f['chip']);
        return ['rows' => $q->orderBy('i.due_date')->limit(500)->get(['i.id', 'i.title', 'i.due_date', 'i.status', 'i.amount', 's.chip', 's.source_table', 'i.record_id', 'o.display_name as owner', 's.recur_months', 'i.done_how'])->all(),
            'chips' => DB::table('sys_due_sources')->where('f_active', 1)->whereNotNull('chip')->distinct()->orderBy('chip')->pluck('chip')->all(), 'today' => date('Y-m-d')];
    }
}
