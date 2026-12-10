<?php

namespace App\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * THE BIG PLAN 3.4 (owner 04-12-2026): four eyes on money – every action that moves or books money above its limit waits for a second person,
 * and nobody approves his own (Approvals::decide refuses it – on the Approvals page, from Today, through the API, WhatsApp; the device door
 * has no approve route at all).
 * Found 04-12: the engines (supplier payment by milestone, expense, withdrawal, big stock adjustment…) asked, but the same money typed on its
 * own FORM did not – a supplier payment, an expense, a freight or duty cost, an invoice payment, a credit note or a refund saved on its form
 * went around the limit. Now the form's save holds the money values above the limit (hold(), called by RecordService like MasterChanges) and the
 * approver's yes writes them (handler FORM_<action>). Bank lines said by hand, lot costs and voids, and stock adjustments by value ask too.
 * The Owner's own: Settings › Choices FOUR_EYES_OWNER (default: no second person; "above the limit" = a Manager / Partner decides).
 */
class FourEyes
{
    /** table → [action, default limit (base currency), the amount column (base), the money columns, label, extra condition] */
    public const FORMS = [
        't_src_payments' => ['PAYMENT', 2000, 'base_amount', ['payment_amount', 'base_amount', 'exchange_rate', 'fk_id_currency', 'status', 'fk_id_supplier', 'paid_via'], 'Supplier payment'],
        'fin_expenses' => ['EXPENSE', 250, 'amount_gbp', ['amount', 'amount_gbp', 'exchange_rate', 'fk_id_currency', 'category_code'], 'Expense'],
        'fin_withdrawals' => ['WITHDRAWAL', 0, 'amount', ['amount', 'currency', 'status', 'investor_id'], 'Partner withdrawal'],
        't_src_freight_costs' => ['FREIGHT', 1000, 'base_amount', ['amount', 'base_amount', 'exchange_rate', 'fk_id_currency', 'pay_status'], 'Freight cost'],
        't_src_customs' => ['DUTY', 1000, 'base_amount', ['duty_amount', 'base_amount', 'exchange_rate', 'fk_id_currency', 'pay_status'], 'Customs duty'],
        't_invoice_payments' => ['INVOICE_PAYMENT', 2000, 'amount', ['amount'], 'Invoice payment'],
        't_invoices' => ['CREDIT_NOTE', 500, 'total', ['total', 'subtotal', 'invoice_type', 'credit_use'], 'Credit note'],
        't_sale_refund_proposals' => ['REFUND', 100, 'amount', ['amount', 'refund_kind', 'status'], 'Refund'],
    ];

    /** Every money action and how it is guarded – shown on Approvals (the list a person can check). */
    public static function coverage(int $ent): array
    {
        $lim = fn (string $a, float $d) => Approvals::limit($ent, $a, $d);
        $rows = [
            ['Supplier payment (by milestone)', 'waits above the limit', $lim('PAYMENT', 2000), 'PAYMENT'],
            ['Supplier over-payment', 'always waits', 0, 'SRC_OVERPAY'],
            ['Expense (Money › Add expense)', 'waits above the limit', $lim('EXPENSE', 250), 'EXPENSE'],
            ['Partner withdrawal', 'always waits', 0, 'WITHDRAWAL'],
            ['Old purchase entry', 'always waits (Owner / Partner)', 0, 'SRC_HISTORICAL'],
            ['Landed cost changed by hand', 'always waits', 0, 'SRC_LC_OVERRIDE'],
            ['Stock adjustment', 'waits above ' . (int) Settings::get('ADJUST_APPROVAL_QTY', $ent, 50) . ' units or above the value limit', $lim('STOCK_VALUE', 500), 'STOCK_ADJUST'],
            ['Lot cost changed / lot voided', 'waits when the stock value changes by more than the limit', $lim('LOT_COST', 500), 'LOT_COST'],
            ['Bank line said by hand (money out)', 'waits above the limit', $lim('BANK_CATEGORY', 1000), 'BANK_CATEGORY'],
            ['Supplier bank details', 'always wait – Owner, after a phone check', 0, 'SUP_BANK'],
        ];
        foreach (self::FORMS as $t => [$a, $d, , , $label]) $rows[] = ["$label typed on its form", $d > 0 ? 'waits above the limit' : 'always waits', $lim($a, $d), 'FORM_' . $a];
        $rows[] = ['Marketplace statement / payout booking', 'booked from the marketplace file; the month is confirmed and locked by Close month', null, null];
        $rows[] = ['Money in (capital, customer receipts)', 'no second person – money cannot leave this way', null, null];
        return ['rows' => array_map(fn ($r) => ['what' => $r[0], 'rule' => $r[1], 'limit' => $r[2], 'action' => $r[3]], $rows), 'owner' => self::ownerToo($ent) ? 'above the limit, even the Owner\'s own wait for a Manager / Partner' : 'the Owner\'s own need no second person', 'self' => 'nobody approves his own'];
    }

    public static function ownerToo(?int $ent): bool { return Choices::get('FOUR_EYES_OWNER', $ent ?: (Context::ent() ?: null)) === 'ABOVE'; }

    /** Does a person's own money action of this amount need a second person? (the one rule for every money action) */
    public static function needed(int $ent, string $action, float $amountBase, float $defaultLimit, ?object $u = null): bool
    {
        $role = (string) (($u ?? Auth::user())->role_code ?? Context::role() ?? '');
        if ($role === 'OWNER' && ! self::ownerToo($ent)) return false;
        if (ApprovalSkips::may($u ?? Auth::user(), $action)) return false;      // owner 10-12 07:56: access card › Approvals (e.g. lot cost)
        return $amountBase > Approvals::limit($ent, $action, $defaultLimit) + 0.0001;
    }

    /** RecordService hook: the money values of a money form above the limit wait for a second person. Same contract as MasterChanges::hold. */
    public static function hold(string $table, string $formKey, ?int $id, array &$data, array $old, array $opt = []): ?array
    {
        if (! empty($opt['approved']) || ! isset(self::FORMS[$table]) || ! Auth::user()) return null;
        [$action, $default, $col, $cols, $label] = self::FORMS[$table];
        if ($table === 't_invoices' && ($data['invoice_type'] ?? $old['invoice_type'] ?? '') !== 'CREDIT_NOTE') return null;
        $ent = (int) (Context::ent() ?? 0);
        $amount = abs((float) ($data[$col] ?? $old[$col] ?? 0));
        if ($amount == 0.0 && $col !== 'amount') $amount = abs((float) ($data['amount'] ?? $data['payment_amount'] ?? $data['duty_amount'] ?? 0) * (float) ($data['exchange_rate'] ?? 1));
        $changed = ! $id || collect($cols)->contains(fn ($c) => array_key_exists($c, $data) && (string) ($old[$c] ?? '') !== (string) ($data[$c] ?? ''));
        if (! $changed || ! self::needed($ent, $action, $amount, (float) $default)) return null;
        $held = []; if ($id) foreach ($cols as $c) if (array_key_exists($c, $data) && (string) ($old[$c] ?? '') !== (string) ($data[$c] ?? '')) $held[$c] = [$old[$c] ?? null, $data[$c]];
        $title = "Approve $label " . number_format($amount, 2) . ($id ? " (change of #$id)" : ' (new)');
        $aid = Approvals::request($ent, 'FORM_' . $action, $table, (int) ($id ?? 0), round($amount, 2), ['form' => $formKey, 'id' => $id, 'changes' => $id ? $held : [], 'row' => $id ? null : $data, 'category' => $label], $title);
        if ($id) foreach (array_keys($held) as $c) unset($data[$c]); else $data = [];
        return ['approval' => $aid, 'all' => ! $id, 'note' => ($id ? 'The new amount waits' : 'Saved as a request') . ' – ' . number_format($amount, 2) . ' is above the limit of ' . number_format(Approvals::limit($ent, $action, (float) $default), 2) . '; it is written when a second person approves it (Approvals).'];
    }

    /** The approver said yes: write what waited (the form's own rules run again; it is not held twice). */
    public static function apply(object $a, bool $ok): void
    {
        if (! $ok) return;
        $c = json_decode((string) $a->change_json, true) ?: []; $form = (string) ($c['form'] ?? '');
        if (! empty($c['row'])) { $res = RecordService::save($form, self::byField($form, $c['row']), null, ['approved' => true, 'no_undo' => true]); DB::table('sys_approvals')->where('id', $a->id)->update(['entity_id' => (int) $res['id']]); return; }
        if (! empty($c['changes']) && ! empty($c['id'])) RecordService::save($form, self::byField($form, array_map(fn ($v) => $v[1], $c['changes'])), (int) $c['id'], ['approved' => true, 'no_undo' => true]);
    }

    /** Stored columns → the form's field names (what RecordService::save reads). */
    private static function byField(string $form, array $cols): array
    {
        $out = []; $map = collect(Registry::fields($form))->filter(fn ($f) => $f['column_name'])->pluck('field_name', 'column_name');
        foreach ($cols as $col => $v) $out[$map[$col] ?? $col] = $v;
        return $out;
    }

    public static function register(): void
    {
        foreach (self::FORMS as [$action]) Approvals::handler('FORM_' . $action, fn (object $a, bool $ok) => self::apply($a, $ok));
        Approvals::handler('BANK_CATEGORY', function (object $a, bool $ok) { if ($ok) { $c = json_decode((string) $a->change_json, true) ?: []; MoneyService::categorise((int) $a->fk_id_ent, (int) $a->entity_id, (array) $c['d']); } });
        Approvals::handler('LOT_COST', function (object $a, bool $ok) { if (! $ok) return; $c = json_decode((string) $a->change_json, true) ?: [];
            ($c['void'] ?? false) ? StockService::voidLot((int) $a->fk_id_ent, (int) $a->entity_id, (string) $c['reason']) : StockService::setLotCost((int) $a->fk_id_ent, (int) $a->entity_id, (float) $c['cost'], (string) $c['reason']); });
    }
}
