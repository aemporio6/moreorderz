<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Owner 24-12 18:17: "put the right dates of the companies". The public register of Companies House (gov.uk) is looked at by the registration number –
 * on "Check now" and by itself every Monday night – and says what is true: is the company active or dissolved, until when the next accounts and the
 * next confirmation statement must be filed. The dates go to the Accountancy Hub (kept there once) and to the company, the schedule is made again, and what
 * the register shows as filed is closed. Nothing is ever sent to Companies House, and a company is never switched off by itself: that is the owner's switch.
 */
class CompaniesHouse
{
    public const URL = 'https://find-and-update.company-information.service.gov.uk/company/';
    public static int $pause = 700000;      // between two companies (microseconds) – a public site, asked gently

    /** "0123 " / "SC12345" → 8 signs; null when it cannot be a real number. */
    public static function number(?string $n): ?string
    {
        $n = strtoupper(preg_replace('/\s+/', '', (string) $n));
        if (preg_match('/^\d{6,8}$/', $n)) return str_pad($n, 8, '0', STR_PAD_LEFT);
        return preg_match('/^(SC|NI|OC|SO|NC|FC|BR|LP|SL|R0|RC|CE|CS)\d{6}$/', $n) ? $n : null;
    }

    /** What the register's page says. */
    public static function read(string $html): array
    {
        $t = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace('~<(script|style)\b.*?</\1>~is', ' ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $d = fn (string $re) => preg_match($re, $t, $m) && ($x = strtotime($m[1])) ? date('Y-m-d', $x) : null; $day = '(\d{1,2} [A-Z][a-z]+ \d{4})';
        $out = ['name' => preg_match('~<p[^>]*class="[^"]*heading-xlarge[^"]*"[^>]*>(.*?)</p>~is', $html, $m) || preg_match('~<h1[^>]*>(.*?)</h1>~is', $html, $m) ? mb_substr(trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5)), 0, 160) : null,
            'status' => preg_match('~id="company-status"[^>]*>(.*?)</~is', $html, $m) ? mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($m[1]))), 0, 40) : null,
            'accounts_to' => $d("/Next accounts made up to $day/"), 'accounts_due' => $d("/Next accounts made up to \d{1,2} [A-Z][a-z]+ \d{4} due by $day/"),
            'cs_date' => $d("/Next statement date $day/"), 'cs_due' => $d("/Next statement date \d{1,2} [A-Z][a-z]+ \d{4} due by $day/"), 'incorporated' => $d("/Incorporated on $day/")];
        if (! $out['accounts_due']) $out['accounts_due'] = $d("/First accounts made up to \d{1,2} [A-Z][a-z]+ \d{4} due by $day/"); if (! $out['accounts_to']) $out['accounts_to'] = $d("/First accounts made up to $day/");
        if (! $out['cs_date']) $out['cs_date'] = $d("/First statement date $day/"); if (! $out['cs_due']) $out['cs_due'] = $d("/First statement date \d{1,2} [A-Z][a-z]+ \d{4} due by $day/");
        return $out;
    }

    public static function dissolved(?string $status): bool { return (bool) preg_match('/dissolved|closed|removed|converted/i', (string) $status); }

    /** One company. Returns [ok, note, changes]. */
    public static function check(int $ent, int $company, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $co = DB::table('cat_company_house')->where('id', $company)->first(); if (! $co) throw new \InvalidArgumentException('Company not found.');
        $key = ['fk_id_ent' => $ent, 'fk_id_company' => $company]; $was = DB::table('acc_company_settings')->where($key)->first();
        $say = function (string $note, array $x = []) use ($key, $was) { if ($was) DB::table('acc_company_settings')->where($key)->update($x + ['ch_note' => mb_substr($note, 0, 160), 'ch_checked_at' => now()]); else DB::table('acc_company_settings')->insert(RecordService::fillNotNull('acc_company_settings', $key + $x + ['ch_note' => mb_substr($note, 0, 160), 'ch_checked_at' => now(), 'f_tracked' => 1])); };
        $no = self::number($co->registration_no);
        if (! $no) { $say('No real registration number – write it on the company'); return ['ok' => false, 'note' => 'No real registration number', 'changes' => []]; }
        try { $r = Http::timeout(12)->withHeaders(['Accept' => 'text/html'])->get(self::URL . $no); } catch (\Throwable $e) { return ['ok' => false, 'note' => 'Companies House did not answer – tried again next time', 'changes' => []]; }
        if ($r->status() === 404) { $say("Number $no is not on the register – check it"); return ['ok' => false, 'note' => "Number $no is not on the register", 'changes' => []]; }
        $x = $r->successful() ? self::read($r->body()) : []; if (empty($x['status'])) return ['ok' => false, 'note' => 'The page could not be read – nothing was changed', 'changes' => []];
        $late = ($x['accounts_due'] && $x['accounts_due'] < $today) || ($x['cs_due'] && $x['cs_due'] < $today); $gone = self::dissolved($x['status']);
        $same = self::plain((string) $x['name']) === self::plain((string) $co->company_name); $note = $gone ? 'Dissolved at Companies House' : ($late ? 'A filing is late at Companies House' : 'Nothing late'); if (! $same) $note .= ' · on the register: ' . $x['name'];
        $set = ['ch_status' => $x['status'], 'ch_name' => $x['name'], 'ch_overdue' => $late ? 1 : 0, 'ch_accounts_to' => $x['accounts_to'], 'ch_accounts_due' => $x['accounts_due'], 'ch_cs_date' => $x['cs_date'], 'ch_cs_due' => $x['cs_due']];
        if (! $gone) {
            if ($x['cs_date']) $set += ['cs_review_date' => $x['cs_date'], 'cs_date_is' => 'REVIEW'];
            if ($x['accounts_to']) $set += ['year_end_day' => (int) substr($x['accounts_to'], 8, 2), 'year_end_month' => (int) substr($x['accounts_to'], 5, 2)];
        }
        $chg = []; foreach ($set as $k => $v) if ((string) ($was->$k ?? '') !== (string) ($v ?? '')) $chg[$k] = [$was->$k ?? null, $v];
        DB::transaction(function () use ($say, $note, $set, $x, $co, $gone, $company, &$chg) {
            $say($note, $set); if ($gone) return;
            $c = array_filter(['file_return_date' => $x['accounts_due'], 'confirmation_statement_date' => $x['cs_due'], 'incorporate_date' => $co->incorporate_date ? null : $x['incorporated']]);
            foreach ($c as $k => $v) { if (substr((string) $co->$k, 0, 10) === $v) { unset($c[$k]); continue; } $chg[$k] = [$co->$k, $v]; }
            if ($c) DB::table('cat_company_house')->where('id', $company)->update($c);
        });
        if ($chg) Audit::log('acc_company_settings', $company, 'UPDATE', $chg, 'Companies House', $ent);
        if (! $gone && self::on($ent, $company)) AccCompliance::rebuild($ent, $company, $today);
        self::filed($ent, $company, $x, $gone, $today);
        return ['ok' => true, 'note' => $note, 'changes' => $chg, 'status' => $x['status'], 'gone' => $gone, 'late' => $late, 'new' => ($was->ch_status ?? null) !== null && $was->ch_status !== $x['status']];
    }

    private static function plain(string $n): string { return preg_replace('/\b(LIMITED|LTD)\b|[^A-Z0-9]/', '', strtoupper($n)); }

    /** What the register shows as filed (its next one is due later) stops standing as late. The line stays, with who said so. */
    private static function filed(int $ent, int $company, array $x, bool $gone, string $today): void
    {
        foreach (['ACCOUNTS' => $x['accounts_due'], 'CONF_STMT' => $x['cs_due']] as $type => $next) {
            if (! $gone && ! $next) continue;
            DB::table('acc_obligations')->where('fk_id_ent', $ent)->where('entity_type', 'COMPANY')->where('entity_id', $company)->where('type_code', $type)->where('f_auto', 1)->where('f_done', 0)->when(! $gone, fn ($q) => $q->where('due_date', '<', $next))
                ->update(['status' => $gone ? 'NOT_REQUIRED' : 'FILED', 'f_done' => 1, 'notes' => $gone ? 'Dissolved at Companies House' : 'Companies House: the next one is due ' . $next, 'updated_at' => now()]);
        }
    }

    /** Are the reminders of this company on? (Accountancy Hub › Tracked – one switch, used by filings, due dates and tasks.) */
    public static function on(int $ent, int $company): bool { $v = DB::table('acc_company_settings')->where('fk_id_ent', $ent)->where('fk_id_company', $company)->value('f_tracked'); return $v === null || (int) $v === 1; }
    /** The companies whose reminders are off. */
    public static function off(int $ent): array { return DB::table('acc_company_settings')->where('fk_id_ent', $ent)->where('f_tracked', 0)->pluck('fk_id_company')->map(fn ($x) => (int) $x)->all(); }

    /** The switch. Off: no reminder, no due date, no task of this company any more; open ones close with the reason. On again: they come back. Nothing is deleted. */
    public static function reminders(int $ent, array $companies, bool $on, ?object $u): array
    {
        $n = 0;
        foreach (array_unique(array_map('intval', $companies)) as $id) {
            $co = DB::table('cat_company_house')->where('id', $id)->first(['id', 'company_name']); if (! $co || self::on($ent, $id) === $on) continue;
            $key = ['fk_id_ent' => $ent, 'fk_id_company' => $id]; $v = ['f_tracked' => $on ? 1 : 0, 'tracked_at' => now(), 'tracked_by' => $u->id ?? null];
            if (DB::table('acc_company_settings')->where($key)->exists()) DB::table('acc_company_settings')->where($key)->update($v); else DB::table('acc_company_settings')->insert(RecordService::fillNotNull('acc_company_settings', $key + $v));
            Audit::log('acc_company_settings', $id, 'UPDATE', ['reminders' => [$on ? 'off' : 'on', $on ? 'on' : 'off']], $on ? 'Reminders on' : 'Reminders off', $ent); $n++;
            if ($on) AccCompliance::generate($ent, $id);
        }
        if ($n) DueEngine::run($ent, null, ['cat_company_house']);      // open due dates and their tasks close (off) or come back (on) at once
        return ['message' => $n ? "$n compan" . ($n > 1 ? 'ies' : 'y') . ($on ? ': reminders are on again.' : ': reminders are off – no notice, no e-mail, no task. Nothing was deleted.') : 'Nothing to change.', 'n' => $n];
    }

    /** Every active company of the workspace, one after the other. */
    public static function checkAll(int $ent, ?string $today = null): array
    {
        $r = ['checked' => 0, 'not' => 0, 'changed' => 0, 'gone' => [], 'late' => [], 'rows' => []]; $fails = 0;
        foreach (DB::table('cat_company_house')->where(fn ($w) => $w->where('fk_id_ent', $ent)->orWhere('fk_id_ent', 0)->orWhereNull('fk_id_ent'))->where('f_active', 1)->where(fn ($w) => $w->where('f_external', 0)->orWhereNull('f_external'))->orderBy('company_name')->get(['id', 'company_name']) as $co) {
            $x = self::check($ent, (int) $co->id, $today); $r['rows'][] = ['id' => (int) $co->id, 'name' => $co->company_name, 'note' => $x['note']];
            if (! $x['ok']) { $r['not']++; if (str_contains($x['note'], 'did not answer') && ++$fails >= 3) break; continue; }
            $r['checked']++; if ($x['changes']) $r['changed']++; if ($x['gone']) $r['gone'][] = $co->company_name; if ($x['late'] && self::on($ent, (int) $co->id)) $r['late'][] = $co->company_name;
            if ($x['new']) foreach (self::owners($ent) as $o) Notify::push($o, 'DUE', "{$co->company_name} is now “{$x['status']}” at Companies House.", '#/compliance?view=companies');
            if (self::$pause) usleep(self::$pause);
        }
        return $r + ['message' => "{$r['checked']} checked at Companies House, {$r['changed']} put right" . ($r['gone'] ? ', ' . count($r['gone']) . ' dissolved' : '') . ($r['late'] ? ', ' . count($r['late']) . ' with a late filing' : ', nothing late') . ($r['not'] ? " · {$r['not']} could not be checked (see the note)" : '') . '.'];
    }

    private static function owners(int $ent): array { return DB::table('t_users')->where('f_active', 1)->where('role_code', 'OWNER')->where('fk_id_ent', $ent)->pluck('id')->map(fn ($x) => (int) $x)->all(); }

    public const DAYS = [14, 7, 3, 1, 0];
    /** Every night: a filing that is really near (14, 7, 3, 1, 0 days) or late (once a week) – one message with all of them, only companies whose reminders are on. */
    public static function near(int $ent, ?string $today = null): int
    {
        $today ??= date('Y-m-d'); $l = []; $off = self::off($ent);
        foreach (DB::table('acc_company_settings as s')->join('cat_company_house as c', 'c.id', '=', 's.fk_id_company')->where('s.fk_id_ent', $ent)->where('c.f_active', 1)->whereNotNull('s.ch_checked_at')->get(['c.id', 'c.company_name', 's.ch_status', 's.ch_accounts_due', 's.ch_cs_due']) as $c) {
            if (in_array((int) $c->id, $off, true) || self::dissolved($c->ch_status)) continue;
            foreach (['confirmation statement' => $c->ch_cs_due, 'accounts' => $c->ch_accounts_due] as $what => $due) {
                if (! $due) continue; $left = (int) round((strtotime(substr($due, 0, 10)) - strtotime($today)) / 86400);
                if (in_array($left, self::DAYS, true)) $l[] = [$left, "{$c->company_name}: $what by " . date('j M', strtotime($due)) . ($left ? " ($left day" . ($left > 1 ? 's' : '') . ')' : ' (today)')];
                elseif ($left < 0 && $left % 7 === 0) $l[] = [$left, "{$c->company_name}: $what LATE since " . date('j M', strtotime($due))];
            }
        }
        if (! $l) return 0; sort($l); $text = 'To file at Companies House – ' . implode(' · ', array_column($l, 1)); $n = 0;
        foreach (self::owners($ent) as $o) if (! DB::table('tm_notifications')->where('user_id', $o)->where('text', mb_substr($text, 0, 500))->exists()) { Notify::push($o, 'DUE', $text, '#/compliance?view=companies'); $n++; }
        return $n;
    }

    /** The nightly step: on Mondays the register, every night what is near. */
    public static function nightly(int $ent): void { if ((int) date('N') === 1 && DB::table('acc_company_settings')->where('fk_id_ent', $ent)->whereNotNull('ch_checked_at')->exists()) self::checkAll($ent); self::near($ent); }
}
