<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Team pay slips as paper (owner 17-12 19:35): every approved slip gets its own PDF (kept; a new version never overwrites an old file)
 * and goes to the person on WhatsApp / e-mail by itself, the same way as the VA statement.
 */
class PaySlips
{
    public static function fileName(object $s): string
    {
        return 'pay_slip_' . (int) $s->fk_id_account . '_' . substr((string) $s->period_month, 0, 7) . '_' . (int) $s->id . '.pdf';
    }

    /** The PDF of one slip. Returns the stored path (relative to storage/app). */
    public static function pdf(int $slipId): string
    {
        $s = DB::table('pay_slips')->where('id', $slipId)->first() ?? throw new \InvalidArgumentException('Pay slip not found.');
        $p = DB::table('t_account')->where('id', $s->fk_id_account)->first(); $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); $m = fn ($v) => number_format((float) $v, 2);
        $cur = $s->pay_currency ?: Fx::base((int) $s->fk_id_ent); $shops = [];
        $lines = DB::table('pay_slip_lines')->where('fk_id_slip', $slipId)->orderBy('id')->get();
        $rows = '';
        foreach ($lines as $l) {
            $shop = $l->fk_id_branch ? ($shops[$l->fk_id_branch] ??= SalesImport::label(DB::table('t_branches')->where('id', $l->fk_id_branch)->first())) : '';
            $src = $l->src_currency && $l->src_currency !== $cur && $l->src_amount !== null ? $m($l->src_amount) . ' ' . $e($l->src_currency) . ($l->rate ? ' @ ' . rtrim(rtrim(number_format((float) $l->rate, 4), '0'), '.') : '') : '';
            $who = $l->bearer === 'STORE' ? 'on us' : '';
            $rows .= '<tr><td>' . $e($l->label) . ($shop ? '<div class="s">' . $e($shop) . '</div>' : '') . '</td><td class="s">' . $src . ($who ? ' · ' . $who : '') . '</td><td class="n' . ((float) $l->amount < 0 ? ' r' : '') . '">' . $m($l->amount) . '</td></tr>';
        }
        $sum = [['Earnings', $s->earnings], ['Deductions', -abs((float) $s->deductions)], ['Recoveries', -abs((float) $s->recoveries)]];
        if ((float) $s->carry_in) $sum[] = ['Minus from earlier months', -abs((float) $s->carry_in)];
        $tot = implode('', array_map(fn ($r) => '<tr><td>' . $e($r[0]) . '</td><td class="n">' . $m($r[1]) . '</td></tr>', $sum))
            . '<tr class="b"><td>Net pay</td><td class="n">' . $m($s->net_pay) . ' ' . $e($cur) . '</td></tr>'
            . ((float) $s->carry_out ? '<tr><td>Minus carried to next month</td><td class="n r">' . $m($s->carry_out) . '</td></tr>' : '');
        $name = trim(($p->account_code ?? '') . ' - ' . trim(($p->first_name ?? '') . ' ' . ($p->sur_name ?? '')), ' -');
        $status = ['APPROVED' => 'approved', 'PAID' => 'paid', 'HELD' => 'held', 'DISPUTED' => 'disputed', 'WAITING' => 'waits for approval'][$s->status] ?? strtolower((string) $s->status);
        $html = '<html><head><meta charset="utf-8"><style>body{font-family:"DejaVu Sans";font-size:11px}h1{font-size:18px;margin:0 0 4px}table{width:100%;border-collapse:collapse;margin-top:14px}td,th{border-bottom:0.5px solid #b8c4cf;padding:6px 4px;text-align:left}td.n,th.n{text-align:right}tr.b td{font-weight:bold;background:#f1f3f5}.s{color:#555;font-size:10px}.r{color:#b02a37}</style></head><body>'
            . '<h1>Pay slip</h1><div class="s">' . $e($name) . '<br>Month: ' . $e(date('F Y', strtotime((string) $s->period_month))) . ' · pay currency ' . $e($cur) . ' · ' . $e($status) . ' · slip ' . (int) $s->id . '</div>'
            . '<table><tr><th>Line</th><th>Worked from</th><th class="n">' . $e($cur) . '</th></tr>' . $rows . '</table>'
            . '<table>' . $tot . '</table>'
            . ($s->reason ? '<p class="s">Note: ' . $e($s->reason) . '</p>' : '')
            . '<p class="s">Worked out by the tool from the contract, the approved shop statements and the entries of the month. A question about a line: reply to this message or tell Finance.</p></body></html>';
        $dir = storage_path('app/pay_slips/' . $slipId); if (! is_dir($dir)) mkdir($dir, 0775, true);
        $rel = 'pay_slips/' . $slipId . '/' . self::fileName($s); file_put_contents(storage_path('app/' . $rel), PrintService::pdf($html, 210, 297));
        DB::table('pay_slips')->where('id', $slipId)->update(['pdf_file' => $rel]);
        return $rel;
    }

    /** Sends one slip to the person (WhatsApp and / or e-mail as he has them). Returns the ways it went. */
    public static function send(int $slipId): array
    {
        $s = DB::table('pay_slips')->where('id', $slipId)->first() ?? throw new \InvalidArgumentException('Pay slip not found.'); $out = [];
        if (! $s->pdf_file) { self::pdf($slipId); $s = DB::table('pay_slips')->where('id', $slipId)->first(); }
        $vars = ['month' => date('F Y', strtotime((string) $s->period_month)), 'net' => number_format((float) $s->net_pay, 2), 'currency' => (string) ($s->pay_currency ?: Fx::base((int) $s->fk_id_ent)), 'link' => rtrim((string) config('app.url'), '/') . '/#/payroll'];
        if ($ph = Connect\Messenger::whatsappOf((int) $s->fk_id_account)) { Connect\Messenger::queueWa((int) $s->fk_id_ent, (int) $s->fk_id_account, $ph, 'PAY_SLIP', $vars, 'pay_slips', $slipId); $out[] = 'whatsapp'; }
        if ($em = Connect\Messenger::emailOf((int) $s->fk_id_account)) { [$body] = Connect\Messenger::render('PAY_SLIP', $vars); Connect\Messenger::queueEmail((int) $s->fk_id_ent, (int) $s->fk_id_account, $em, 'Your pay slip ' . $vars['month'], $body, storage_path('app/' . $s->pdf_file), 'PAY_SLIP', 'pay_slips', $slipId); $out[] = 'email'; }
        if ($out) DB::table('pay_slips')->where('id', $slipId)->update(['sent_at' => now()]);
        return $out;
    }

    /** After approval: paper + message for every approved slip of the run that has money or a minus. A failure of one never stops the approval. */
    public static function afterApprove(int $runId): array
    {
        $made = 0; $sent = 0;
        foreach (DB::table('pay_slips')->where('fk_id_run', $runId)->where('status', 'APPROVED')->where('source', 'CALC')->pluck('id') as $id) {
            try { self::pdf((int) $id); $made++;
                if (DB::table('pay_slip_lines')->where('fk_id_slip', $id)->where('source_table', 'pay_estimates')->exists()) continue;      // a slip that rests on an estimate is never sent by itself – the person gets real numbers only (Send to the person stays, by hand)
                if (self::send((int) $id)) $sent++; } catch (\Throwable $e) { report($e); }
        }
        return ['pdf' => $made, 'sent' => $sent];
    }
}
