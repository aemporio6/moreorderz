<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 19-12 02:53 – three things taken over from Audit Desk, built on our own Month close checks:
 *  1. VA scores: per VA (the seller person of the shop), over the last ended months: how many Month-close checks of his shops are green,
 *     and whether the orders file came in by the file day (choice CLOSE_FILE_DAY, default the 3rd of the next month).
 *  2. Reminders: per VA one ready message listing the files still missing for a month – copied or opened in WhatsApp by a person; nothing is sent by the tool.
 *  3. Lock all clean: every ended month of a shop with no red check is locked in one go with one owner note (Owner only; a month with a red check is left as it is).
 * Everything here only reads, except (3), which uses the normal CloseService::lock of each month.
 */
class MonthTeam
{
    private const FILE_CHECKS = ['ORDERS_FILE' => 'the orders file', 'FILES_PRESENT' => 'the money file (transaction report)'];

    private static function check(?object $u, bool $owner = false): void
    {
        $role = (string) ($u->role_code ?? '');
        if (! in_array($role, $owner ? ['OWNER'] : ['OWNER', 'MANAGER', 'FINANCE', 'ACCOUNTANT'], true)) throw new \InvalidArgumentException($owner ? 'Only the Owner locks months.' : 'VA scores are for the Owner, managers and finance.');
    }

    private static function fileDay(int $ent): int { return max(1, min(28, (int) (Choices::get('CLOSE_FILE_DAY', $ent) ?: 3))); }

    /** The checks of one shop-month: the saved ones of its last run (with waivers), else worked out now (read-only). */
    public static function checksOf(int $ent, int $shop, string $month): array
    {
        $run = CloseService::run($ent, $shop, $month);
        if ($run && DB::table('aud_checks')->where('fk_id_run', $run->id)->exists())
            return DB::table('aud_checks')->where('fk_id_run', $run->id)->get(['check_code as code', 'status', 'detail'])->map(fn ($c) => ['code' => $c->code, 'status' => $c->status, 'detail' => $c->detail, 'title' => CloseService::CHECKS[$c->code][0] ?? $c->code])->all();
        return CloseService::evaluate($ent, $shop, $month)['checks'];
    }

    private static function shops(int $ent)
    {
        return Perm::mine(DB::table('t_branches as b'), 'b.id')->leftJoin('t_account as a', 'a.id', '=', 'b.fk_id_seller')->where('b.fk_id_ent', $ent)->where('b.f_active', 1)
            ->orderBy('b.shop_no')->get(['b.id', 'b.shop_no', 'b.shop_name', 'b.fk_id_seller', DB::raw("TRIM(CONCAT_WS(' ', a.first_name, a.sur_name)) as va"), 'a.whatsapp_number']);
    }

    /** 1. VA scores over the last $months ended months. */
    public static function scores(?object $u, int $months = 3): array
    {
        self::check($u); $ent = (int) Context::ent(); $months = max(1, min(12, $months)); $day = self::fileDay($ent); $vas = [];
        foreach (self::shops($ent) as $s) {
            for ($i = 1; $i <= $months; $i++) {
                $m = date('Y-m', strtotime(date('Y-m-01') . " -$i month")); $from = "$m-01"; $to = date('Y-m-t', strtotime($from));
                if (! CloseService::hasActivity($ent, (int) $s->id, $from, $to)) continue;
                $checks = array_filter(self::checksOf($ent, (int) $s->id, $m), fn ($c) => ! in_array($c['status'], ['NA', 'PENDING'], true));
                $green = count(array_filter($checks, fn ($c) => in_array($c['status'], ['GREEN', 'WAIVED'], true))); $all = count($checks);
                $due = date('Y-m-d 23:59:59', strtotime("$to +$day day"));
                $first = DB::table('t_sale_imports')->where('fk_id_ent', $ent)->where('fk_id_branch', $s->id)->where('period_month', (int) substr($m, 5, 2))->where('period_year', (int) substr($m, 0, 4))->min('imported_at');
                $onTime = $first ? ($first <= $due ? 1.0 : 0.0) : 0.0;
                $key = $s->fk_id_seller ? 'V' . $s->fk_id_seller : 'V0';
                $v = &$vas[$key]; $v ??= ['key' => $key, 'va' => $s->fk_id_seller ? ($s->va ?: 'Person #' . $s->fk_id_seller) : 'No VA set on the shop', 'shops' => [], 'months' => 0, 'green' => 0, 'checks' => 0, 'on_time' => 0, 'late' => [], 'reds' => []];
                $v['shops'][$s->id] = trim($s->shop_no . ' ' . $s->shop_name); $v['months']++; $v['green'] += $green; $v['checks'] += $all; $v['on_time'] += $onTime;
                if (! $onTime) $v['late'][] = trim($s->shop_no . ' ' . date('M Y', strtotime($from))) . ($first ? ' (came ' . substr((string) $first, 0, 10) . ')' : ' (not in yet)');
                foreach ($checks as $c) if ($c['status'] === 'RED') $v['reds'][$c['title']] = ($v['reds'][$c['title']] ?? 0) + 1;
                unset($v);
            }
        }
        $rows = array_map(function ($v) {
            $pctChecks = $v['checks'] ? $v['green'] / $v['checks'] : 0; $pctTime = $v['months'] ? $v['on_time'] / $v['months'] : 0; arsort($v['reds']);
            return ['key' => $v['key'], 'va' => $v['va'], 'shops' => array_values($v['shops']), 'months' => $v['months'], 'score' => (int) round(80 * $pctChecks + 20 * $pctTime),
                'checks_green' => $v['green'] . ' of ' . $v['checks'], 'on_time' => (int) $v['on_time'] . ' of ' . $v['months'], 'late' => array_slice($v['late'], 0, 6),
                'work_on' => array_slice(array_map(fn ($t, $n) => "$t ($n)", array_keys($v['reds']), $v['reds']), 0, 3)];
        }, array_values($vas));
        usort($rows, fn ($a, $b) => $a['score'] <=> $b['score']);      // the one to help first on top
        return ['months' => $months, 'file_day' => $day, 'rows' => $rows,
            'note' => "Score out of 100: 80 for the Month-close checks of the VA's shops that are green (or waived), 20 for the orders file in by day $day of the next month (Settings › Choices › CLOSE_FILE_DAY). Checks that do not apply are left out."];
    }

    /** 2. Ready reminders: per VA the files still missing for $month. A person copies or opens it in WhatsApp; the tool sends nothing. */
    public static function chase(?object $u, ?string $month = null): array
    {
        self::check($u); $ent = (int) Context::ent();
        $month = $month && preg_match('/^\d{4}-\d{2}$/', $month) ? $month : date('Y-m', strtotime('first day of last month')); $from = "$month-01"; $to = date('Y-m-t', strtotime($from));
        $due = date('j M', strtotime("$to +" . self::fileDay($ent) . ' day')); $out = [];
        foreach (self::shops($ent) as $s) {
            if (! CloseService::hasActivity($ent, (int) $s->id, $from, $to)) continue;
            $miss = [];
            foreach (self::checksOf($ent, (int) $s->id, $month) as $c) if (isset(self::FILE_CHECKS[$c['code']]) && $c['status'] === 'RED') $miss[] = self::FILE_CHECKS[$c['code']];
            if (! $miss) continue;
            $key = $s->fk_id_seller ? 'V' . $s->fk_id_seller : 'V0';
            $o = &$out[$key]; $o ??= ['key' => $key, 'va' => $s->fk_id_seller ? ($s->va ?: 'Person #' . $s->fk_id_seller) : 'No VA set on the shop', 'phone' => preg_replace('/\D+/', '', (string) $s->whatsapp_number) ?: null, 'lines' => []];
            $o['lines'][] = '• ' . trim($s->shop_no . ' ' . $s->shop_name) . ': ' . implode(' and ', $miss); unset($o);
        }
        $name = date('F Y', strtotime($from));
        foreach ($out as &$o) {
            $first = $o['key'] === 'V0' ? 'team' : strtok($o['va'], ' ');
            $o['text'] = "Assalam o Alaikum $first,\nFor $name these files are still missing:\n" . implode("\n", $o['lines']) . "\nPlease upload them by $due so the month can be closed. Thank you.";
            $o['whatsapp'] = $o['phone'] ? 'https://wa.me/' . $o['phone'] . '?text=' . rawurlencode($o['text']) : null;
        }
        unset($o);
        return ['month' => $month, 'month_name' => $name, 'due' => $due, 'rows' => array_values($out)];
    }

    /** 3. Lock all clean: preview (apply false) or lock (apply true) every ended month of the last 12 with no red check. */
    public static function lockAllClean(?object $u, string $note, bool $apply): array
    {
        self::check($u, true); $ent = (int) Context::ent(); $clean = []; $red = 0;
        foreach (self::shops($ent) as $s) for ($i = 1; $i <= 12; $i++) {
            $m = date('Y-m', strtotime(date('Y-m-01') . " -$i month")); $from = "$m-01"; $to = date('Y-m-t', strtotime($from));
            $run = CloseService::run($ent, (int) $s->id, $m); if ($run && $run->status === 'LOCKED') continue;
            if (! CloseService::hasActivity($ent, (int) $s->id, $from, $to)) continue;
            $checks = CloseService::evaluate($ent, (int) $s->id, $m)['checks'];
            if (array_filter($checks, fn ($c) => $c['status'] === 'RED')) { $red++; continue; }
            $clean[] = ['shop' => (int) $s->id, 'name' => trim($s->shop_no . ' ' . $s->shop_name), 'month' => $m];
        }
        usort($clean, fn ($a, $b) => [$a['month'], $a['name']] <=> [$b['month'], $b['name']]);      // oldest first: an earlier month must be locked before a later one
        if (! $apply) return ['clean' => $clean, 'not_clean' => $red, 'message' => count($clean) . ' clean month(s) can be locked; ' . $red . ' month(s) still have a red check and stay open.'];
        if (trim($note) === '') throw new \InvalidArgumentException('Write the one-line owner note first (it is printed on every statement).');
        $done = []; $left = [];
        foreach ($clean as $c) {
            try { CloseService::lock($ent, $c['shop'], $c['month'], $note); $done[] = $c; }
            catch (\InvalidArgumentException $e) { $left[] = $c + ['why' => mb_substr($e->getMessage(), 0, 200)]; }
        }
        return ['locked' => $done, 'left' => $left, 'not_clean' => $red, 'message' => count($done) . ' month(s) locked.' . ($left ? ' ' . count($left) . ' could not be locked (see why).' : '')];
    }
}
