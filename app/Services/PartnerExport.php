<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * Owner 23-12 23:45: everything of Partner capital in one Excel file, so another tool can be given exactly the same lines and nothing is missed.
 * Every live line of every part with its own number, every total, and a sheet of checks (lines and £ of each sheet, worked out again by a formula).
 * Reading only. Lines taken out are not in it.
 */
class PartnerExport
{
    /** The sheets: [name, what it is, [headings], [[row]], column number of the £ that is totalled or null]. Money is in £ with two places. */
    public static function sheets(int $ent): array
    {
        $g = fn ($p) => $p === null ? null : round((int) $p / 100, 2); $t = fn (string $n) => DB::table($n)->where('fk_id_ent', $ent)->orderBy('id')->get(); $live = fn (string $n) => $t($n)->whereNull('out_at')->values();
        $rev = function (string $n) use ($t) { $x = $t($n); $gone = $x->pluck('reverses_id')->filter()->all(); return $x->whereNull('reverses_id')->whereNotIn('id', $gone)->values(); };
        $vn = DB::table('pc_ventures')->where('fk_id_ent', $ent)->pluck('name', 'id'); $pp = DB::table('pc_people')->where('fk_id_ent', $ent)->pluck('name', 'id'); $names = []; $who = function ($id) use (&$names) { return $id ? ($names[$id] ??= PartnerService::name((int) $id)) : ''; };
        $acc = fn ($j) => implode(', ', json_decode((string) $j, true) ?: []); $src = fn ($s) => PartnerCapital::SOURCES[$s][0] ?? (string) $s; $st = fn ($s) => PartnerPay::STATES[$s] ?? (string) $s; $d = fn ($x) => $x ? substr((string) $x, 0, 10) : '';
        $lines = PartnerPay::lines($ent); $c = PartnerCapital::compute($ent); $o = [];

        $add = array_values(array_filter($lines, fn ($l) => $l['state'] === 'ADD' && $l['amount']));
        $o[] = ['Taken off here', 'Costs and pay that were taken off the partners\' profit in this tool. A tool that has the profit before them needs exactly these lines.', ['Line', 'Date', 'Month', 'Account', 'Type', 'Person', 'What for', 'Taken from the profit of', 'Amount £'],
            array_map(fn ($l) => [$l['key'], date('Y-m-t', strtotime($l['month'] . '-01')), $l['month'], implode(', ', $l['accounts']), $l['type'], $l['person'], $l['item'], $vn[$l['venture_id']] ?? '', $g($l['amount'])], $add), 9];
        $o[] = ['Pay and expenses', 'Every pay and expense line, month by month, with what it does to the profit.', ['Line', 'Month', 'Account', 'Type', 'Person', 'What for', 'Account\'s figure £', 'Costs off first £', 'Left £', 'Amount £', 'In the profit or not', 'Profit of'],
            array_map(fn ($l) => [$l['key'], $l['month'], implode(', ', $l['accounts']), $l['type'], $l['person'], $l['item'], $g($l['figure'] ?? null), $g($l['costs'] ?? null), $g($l['base']), $g($l['amount']), $st($l['state']), $vn[$l['venture_id']] ?? ''], $lines), 10];
        $o[] = ['Rules', 'Each person\'s % and salary, from month to month.', ['No', 'Person', 'Accounts', '%', '% of what', 'Salary a month £', 'Loss rule', 'From', 'To', 'In the profit or not', 'Profit of', 'Costs that come off first', 'Note'],
            $live('pc_pay_rules')->map(fn ($r) => [(int) $r->id, $pp[$r->person_id] ?? '', $acc($r->accounts_json), (float) $r->pct, PartnerPay::BASES[$r->basis] ?? $r->basis, $g($r->fixed_p), PartnerPay::LOSS[$r->loss_rule] ?? $r->loss_rule, $r->from_month, $r->to_month ?: 'open', $st($r->state), $vn[$r->venture_id] ?? '', $acc($r->first_types_json) ?: 'all', $r->note])->all(), null];
        $o[] = ['More or less', 'A month of a person made more or less, with the reason.', ['No', 'Month', 'Person', 'Account', 'Amount £', 'In the profit or not', 'Why'], $live('pc_pay_adjusts')->map(fn ($a) => [(int) $a->id, $a->month, $pp[$a->person_id] ?? '', $a->account, $g($a->amount_p), $st($a->state), $a->note])->all(), 5];
        $o[] = ['Expenses', 'The expense lines as they were entered (an amount a month, from – to).', ['No', 'What for', 'Type', 'Account', 'Person', 'From', 'To', 'A month £', 'In the profit or not', 'Profit of', 'Source', 'Note', 'Parcels', 'Courier', 'Who paid'],
            $live('pc_costs')->map(fn ($x) => [(int) $x->id, $x->item, $x->type, $x->account, $x->person_id ? ($pp[$x->person_id] ?? '') : '', $x->from_month, $x->to_month ?: 'open', $g($x->amount_p), $st($x->state), $vn[$x->venture_id] ?? '', $src($x->source), $x->note, $x->units ?? null, $x->courier ?? null, $x->paid_by ?? null])->all(), 8];
        $o[] = ['Account figures', 'Sales, gross profit and profit of each account, month by month.', ['Account', 'Month', 'Sales £', 'Gross profit £', 'Profit £', 'Source', 'Note'], $t('pc_account_months')->map(fn ($x) => [$x->account, $x->month, $g($x->sales_p), $g($x->gross_p), $g($x->profit_p), $src($x->source), $x->note])->all(), 5];
        $o[] = ['Money and profit lines', 'Opening money, money in and out and every profit line. The capital is worked out from these.', ['No', 'Date', 'Venture', 'Partner', 'Kind', 'Amount £', '%', 'Source', 'Reference', 'Note'],
            $rev('pc_events')->where('scenario_id', 0)->map(fn ($e) => [(int) $e->id, $d($e->event_date), $vn[$e->venture_id] ?? '', $who($e->party_id), $e->kind, $g($e->amount_p), $e->pct !== null ? (float) $e->pct : null, $src($e->source), $e->ref, $e->note])->values()->all(), 6];
        $cap = $now = []; foreach ($c['rows'] as $v => $ps) foreach ($ps as $p => $ms) foreach ($ms as $m => $r) $cap[] = [$vn[$v] ?? '', $who($p), $m, $g($r['opening']), $g($r['in']), $g($r['out']), $g($r['join']), $r['pct'], $g($r['profit']), $g($r['closing'])];
        foreach ($c['capital'] as $v => $ps) foreach ($ps as $p => $x) $now[] = [$vn[$v] ?? '', $who($p), $g($x)];
        $o[] = ['Capital by month', 'Each partner\'s statement: opening, in, out, moved, his % and part of the profit, closing.', ['Venture', 'Partner', 'Month', 'Opening £', 'In £', 'Out £', 'Moved £', '% of the month', 'His profit £', 'Closing £'], $cap, 9];
        $o[] = ['Capital now', 'Every partner\'s capital in every venture.', ['Venture', 'Partner', 'Capital £'], $now, 3];
        $o[] = ['Ventures', 'The pool and what is inside it.', ['No', 'Name', 'Inside', 'How the profit is shared', 'From', 'Status', 'Note'], $t('pc_ventures')->map(fn ($v) => [(int) $v->id, $v->name, $vn[$v->parent_id] ?? '', $v->method, $d($v->start_date), $v->status, $v->note])->all(), null];
        $o[] = ['Members', 'Who is in which venture, from when to when.', ['Venture', 'Partner', 'Fixed %', 'From', 'To', 'Note'], DB::table('pc_members')->whereIn('venture_id', $vn->keys()->all() ?: [0])->orderBy('id')->get()->map(fn ($x) => [$vn[$x->venture_id] ?? '', $who($x->party_id), $x->fixed_pct !== null ? (float) $x->fixed_pct : null, $d($x->date_from), $d($x->date_to), $x->note])->all(), null];
        $o[] = ['Pool cash', 'The pool\'s cash lines.', ['No', 'Date', 'Venture', 'Kind', 'Amount £', 'Source', 'Reference', 'Note'], $rev('pc_cash')->map(fn ($x) => [(int) $x->id, $d($x->line_date), $vn[$x->venture_id] ?? '', $x->kind, $g($x->amount_p), $src($x->source), $x->ref, $x->note])->all(), 5];
        $o[] = ['Where it is', 'Goods and money by place, on a date.', ['No', 'On', 'Venture', 'Kind', 'Place', 'What', 'Units', 'Amount £', 'Source', 'Note'], $rev('pc_holdings')->map(fn ($x) => [(int) $x->id, $d($x->as_of), $vn[$x->venture_id] ?? '', PartnerHoldings::KINDS[$x->kind] ?? $x->kind, $x->place, $x->item, $x->units !== null ? (float) $x->units : null, $g($x->kind === 'DUE' ? -abs((int) $x->amount_p) : $x->amount_p), $src($x->source), $x->note])->all(), 8];
        $o[] = ['Products by month', 'What each product earned.', ['Account', 'From', 'To', 'Group', 'Product', 'Units', 'Sales £', 'Fees £', 'Goods £', 'Ads £', 'Postage £', 'Returns / lost £', 'Profit £', 'Source', 'Reference', 'Note', 'Report currency', '£1 ='],
            $live('pc_item_months')->map(fn ($x) => [$x->account, $x->from_month, $x->month, $x->grp, $x->product, (int) $x->units, $g($x->sales_p), $g($x->fees_p), $g($x->goods_p), $g($x->ads_p), $g($x->post_p), $g($x->lost_p), $g($x->profit_p), $src($x->source), $x->ref, $x->note, $x->cur ?: 'GBP', $x->per_gbp !== null ? (float) $x->per_gbp : 1])->all(), 13];
        $o[] = ['Bleeding', 'Money lost and the expenses inside the profit, by kind. Minus = came back.', ['Account', 'From', 'To', 'Loss or expense', 'Kind', 'Group', 'Product', 'Units', 'Amount £', 'In the profit or not', 'Source', 'Reference', 'Note', 'Report currency', 'Amount in it', '£1 ='],
            $live('pc_losses')->map(fn ($x) => [$x->account, $x->from_month, $x->month, $x->side === 'LOSS' ? 'Loss' : 'Expense', $x->kind, $x->grp, $x->product, $x->units !== null ? (int) $x->units : null, $g($x->amount_p), PartnerBleed::STATES[$x->state] ?? $x->state, $src($x->source), $x->ref, $x->note, $x->cur ?: 'GBP', $g($x->cur ? $x->foreign_p : $x->amount_p), $x->per_gbp !== null ? (float) $x->per_gbp : 1])->all(), 9];
        $o[] = ['Exchange rates', 'The rate used for each month.', ['Currency', 'Month', '£1 =', 'Where it comes from'], $t('pc_fx_months')->map(fn ($x) => [$x->cur, $x->month, (float) $x->per_gbp, $x->source])->all(), null];
        $o[] = ['Whose products', 'Products of the partnership and of one owner.', ['No', 'Name', 'Words it is found by', 'Owner', 'How it counts', 'Landed cost of one £', 'From', 'To', 'Note'], $t('pc_products')->map(fn ($x) => [(int) $x->id, $x->name, $x->match_words, $x->owner_party_id ? $who($x->owner_party_id) : 'Partnership', $x->treatment, $g($x->landed_each_p ?? null), $d($x->date_from), $d($x->date_to), $x->note])->all(), null];
        $o[] = ['Owner sales', 'Sales of one owner\'s products.', ['Month', 'Product', 'Venture', 'Units', 'Sales £', 'After fees £', 'Owed to the owner £', 'Note'], $t('pc_owner_sales')->map(fn ($x) => [$x->month, DB::table('pc_products')->where('id', $x->product_id)->value('name'), $vn[$x->venture_id] ?? '', (int) $x->units, $g($x->sales_p), $g($x->net_p), $g($x->owed_p), $x->note])->all(), 7];
        $o[] = ['Courier prices', 'The price of a label by courier.', ['Courier', 'Account', 'From', 'Price £', 'Note'], $live('pc_courier_prices')->map(fn ($x) => [$x->courier, $x->account, $x->from_month, $g($x->price_p), $x->note])->all(), null];
        $o[] = ['Courier lines', 'What the courier mails and files say.', ['No', 'Date', 'Courier', 'Kind', 'Reference', 'Parcels', 'Amount £'], $t('pc_courier_mails')->map(fn ($x) => [(int) $x->id, $d($x->mail_at), $x->courier, $x->kind, $x->ref, $x->parcels !== null ? (int) $x->parcels : null, $g($x->amount_p)])->all(), 7];
        $o[] = ['What marketplaces say', 'Money and goods the marketplace itself shows.', ['Account', 'On', 'Money £', 'Goods £', 'Note'], $t('pc_account_checks')->map(fn ($x) => [$x->account, $d($x->as_of), $g($x->money_p), $g($x->goods_p), $x->note])->all(), null];
        $o[] = ['Months closed', 'Closed months.', ['Up to', 'Closed on', 'Opened again on', 'Why', 'Note'], $t('pc_closings')->map(fn ($x) => [$x->to_month, $d($x->created_at), $d($x->opened_at), $x->opened_why, $x->note])->all(), null];
        return $o;
    }

    public static function book(object $u, int $ent): Spreadsheet
    {
        PartnerCapital::canEdit($u); $S = self::sheets($ent); $c = PartnerCapital::compute($ent); $x = new Spreadsheet(); $x->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $put = function ($sh, int $row, array $vals) { foreach (array_values($vals) as $i => $v) if ($v !== null && $v !== '') $sh->setCellValueExplicit([$i + 1, $row], $v, is_int($v) || is_float($v) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING); };
        $bold = fn ($sh, string $r) => $sh->getStyle($r)->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '1F5C57']]]);
        $k = $x->getActiveSheet()->setTitle('Checks'); $put($k, 1, ['Sheet', 'What it is', 'Lines', 'Total £ from the tool', 'Total £ added up here', 'Difference £']); $bold($k, 'A1:F1'); $r = 2;
        foreach ($S as [$name, $what, $head, $rows, $sum]) {
            $sh = $x->createSheet()->setTitle($name); $put($sh, 1, $head); $n = count($rows) + 1; foreach ($rows as $i => $row) $put($sh, $i + 2, $row);
            $last = Coordinate::stringFromColumnIndex(count($head)); $bold($sh, "A1:{$last}1"); $sh->freezePane('A2'); if ($rows) $sh->setAutoFilter("A1:$last$n");
            foreach ($head as $i => $h) { $col = Coordinate::stringFromColumnIndex($i + 1); $w = mb_strlen($h); foreach (array_slice($rows, 0, 200) as $row) $w = max($w, mb_strlen((string) ($row[$i] ?? ''))); $sh->getColumnDimension($col)->setWidth(min(60, $w + 3)); if (str_contains($h, '£')) $sh->getStyle("{$col}2:$col" . max(2, $n))->getNumberFormat()->setFormatCode('#,##0.00;[Red]-#,##0.00'); }
            $put($k, $r, [$name, $what, count($rows), $sum ? round(array_sum(array_column($rows, $sum - 1)), 2) : null]);
            if ($sum) { $col = Coordinate::stringFromColumnIndex($sum); $k->setCellValue("E$r", "=ROUND(SUM('$name'!{$col}2:$col" . max(2, $n) . '),2)'); $k->setCellValue("F$r", "=ROUND(D$r-E$r,2)"); } $r++;
        }
        $r++; $put($k, $r, ['Partners\' capital', 'Opening + money in − money out + profit', null, round($c['total'] / 100, 2)]); $k->setCellValue("E$r", "=ROUND(SUM('Capital now'!C2:C" . (max(1, count(array_merge(...array_values(array_map('array_values', $c['capital'])) ?: [[]]))) + 1) . '),2)'); $k->setCellValue("F$r", "=ROUND(D$r-E$r,2)"); $r++;
        foreach ($c['proofs'] as $p) { $put($k, $r, ['The tool\'s own check', $p['check'], null, round($p['a'] / 100, 2), round($p['b'] / 100, 2)]); $k->setCellValue("F$r", "=ROUND(D$r-E$r,2)"); $r++; }
        $r++; $put($k, $r, ['Made on ' . date('d-m-Y H:i') . '. A total in another tool must be the same as here, to the penny.']);
        foreach (['A' => 28, 'B' => 80, 'C' => 9, 'D' => 22, 'E' => 22, 'F' => 14] as $col => $w) $k->getColumnDimension($col)->setWidth($w); $k->getStyle("D2:F$r")->getNumberFormat()->setFormatCode('#,##0.00;[Red]-#,##0.00'); $k->freezePane('A2'); $x->setActiveSheetIndex(0);
        return $x;
    }

    public static function file(object $u, int $ent): array
    {
        $x = self::book($u, $ent); Brand::xlsx($x, $ent); $t = tempnam(sys_get_temp_dir(), 'pe'); (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($x))->save($t); $b = file_get_contents($t); @unlink($t); $x->disconnectWorksheets();
        Audit::log('pc_ventures', 0, 'EXPORT', ['partner_capital' => 'everything in Excel']); return ['name' => 'Partner_capital_everything_' . date('Y-m-d_Hi') . '.xlsx', 'body' => $b];
    }
}
