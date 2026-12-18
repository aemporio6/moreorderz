<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 18-12: the Accounts register (stage 1). One record per marketplace account: shop, store name, old number, company, VA, team lead, the account's e-mail,
 * payout bank (name + last digits), computer, who holds it, state, what is renewed and when. It never holds a password, a card number or a full bank number:
 * there is no field for them and a value that looks like one is refused. Each record says how complete it is; the same computer or the same payout bank on
 * several accounts is shown as a risk (marketplaces link accounts by them). The payout bank of a record is changed by two people: one asks, another decides.
 * Shown on the practice copy first; on the real tool when the setting ACCT_REGISTER_ON is 1.
 */
class AccountRegister
{
    public const STATES = ['ACTIVE' => 'Working', 'RESTRICTED' => 'Restricted', 'SUSPENDED' => 'Suspended', 'CLOSED' => 'Closed'];      // MERGED (joined into another record) is not chosen – it is set by "Same account as"
    public const FIELDS = ['marketplace', 'shop_no', 'store_name', 'old_no', 'company_name', 'va_name', 'lead_name', 'login_email', 'phone_note', 'device', 'held_by', 'status', 'renew_what', 'renew_on', 'notes'];
    /** What a complete record has – the score counts these. */
    public const NEED = ['store_name' => 'Store name', 'company_name' => 'Company', 'va_name' => 'VA', 'lead_name' => 'Team lead', 'login_email' => 'Account e-mail', 'payout_bank' => 'Payout bank', 'payout_last4' => 'Bank last digits', 'device' => 'Computer', 'held_by' => 'Held by', 'renew_on' => 'Renewal date'];

    public static function on(): bool { return Sandbox::site() || (string) Settings::get('ACCT_REGISTER_ON', Context::ent(), '0') === '1'; }

    private static function need(?object $u): void
    {
        if (! self::on()) throw new \InvalidArgumentException('The Accounts register is not switched on in this tool yet.');
        if (($u->role_code ?? '') !== 'OWNER') throw new \InvalidArgumentException('Only the Owner sees the Accounts register.');
    }

    /** A secret has no place here: a long run of digits (card / bank number) or a word that says it is a password is refused, whichever field it is typed in. */
    private static function clean(string $k, mixed $v): ?string
    {
        $v = trim((string) $v); if ($v === '') return null;
        if (preg_match('/(?:\d[ \-]?){12,}/', $v)) throw new \InvalidArgumentException('That looks like a card or bank number. The register keeps only the last digits – never a full number.');
        if (preg_match('/\b(password|passwd|pwd|pin|cvv|cvc|secret|otp)\b\s*[:=]/i', $v)) throw new \InvalidArgumentException('Passwords and codes are never written in the register.');
        return mb_substr($v, 0, ['notes' => 500, 'renew_what' => 200, 'login_email' => 190, 'store_name' => 150, 'company_name' => 150][$k] ?? 120);
    }

    private static function last4(mixed $v): ?string { $v = trim((string) $v); if ($v === '') return null; if (! preg_match('/^\*?\d{2,4}$/', $v)) throw new \InvalidArgumentException('Bank last digits: 2 to 4 digits only (never the full number).'); return ltrim($v, '*'); }

    public static function overview(?object $u): array
    {
        self::need($u); $rows = DB::table('mo_acct_register')->where('fk_id_ent', Context::ent())->where('status', '<>', 'MERGED')->orderBy('marketplace')->orderBy('shop_no')->get()->map(fn ($r) => (array) $r)->all();
        $by = fn (string $k) => array_filter(array_count_values(array_filter(array_map(fn ($r) => mb_strtolower(trim((string) ($r[$k] ?? ''))), $rows), fn ($x) => $x !== '')), fn ($n) => $n > 1);
        $dev = $by('device'); $bank = array_filter(array_count_values(array_filter(array_map(fn ($r) => ($r['payout_last4'] ?? '') === '' ? '' : mb_strtolower(trim($r['payout_bank'] . '*' . $r['payout_last4'])), $rows))), fn ($n) => $n > 1);
        $pend = DB::table('mo_acct_register_changes as c')->join('mo_acct_register as r', 'r.id', '=', 'c.fk_id_register')->leftJoin('t_users as a', 'a.id', '=', 'c.asked_by')->where('r.fk_id_ent', Context::ent())->where('c.state', 'PENDING')
            ->get(['c.id', 'c.fk_id_register', 'c.payout_bank', 'c.payout_last4', 'c.old_bank', 'c.old_last4', 'c.reason', 'c.asked_by', 'c.asked_at', 'r.shop_no', 'r.store_name', DB::raw("COALESCE(NULLIF(a.display_name,''), a.login_id) as asked_name")])->map(fn ($c) => (array) $c + ['mine' => (int) $c->asked_by === (int) ($u->id ?? 0)])->all();
        $sh = AccountLocker::shared((int) Context::ent())['by_register']; $cnt = DB::table('mo_acct_items')->where('fk_id_ent', Context::ent())->groupBy('fk_id_register')->selectRaw('fk_id_register r, COUNT(*) n, SUM(has_secret) s')->get()->keyBy('r');
        $pid = array_column($pend, 'fk_id_register'); $today = date('Y-m-d'); $soon = date('Y-m-d', strtotime('+30 days'));
        foreach ($rows as &$r) { $miss = []; foreach (self::NEED as $k => $label) if (trim((string) ($r[$k] ?? '')) === '') $miss[] = $label; $r['missing'] = $miss; $r['score'] = (int) round(100 * (count(self::NEED) - count($miss)) / count(self::NEED));
            $risk = []; if (isset($dev[mb_strtolower(trim((string) $r['device']))])) $risk[] = 'Computer used for ' . $dev[mb_strtolower(trim((string) $r['device']))] . ' accounts';
            $bk = ($r['payout_last4'] ?? '') === '' ? '' : mb_strtolower(trim($r['payout_bank'] . '*' . $r['payout_last4'])); if ($bk !== '' && isset($bank[$bk])) $risk[] = 'Payout bank used for ' . $bank[$bk] . ' accounts';
            if ($r['renew_on'] && $r['renew_on'] < $today) $risk[] = 'Renewal date passed'; elseif ($r['renew_on'] && $r['renew_on'] <= $soon) $risk[] = 'Renewal within 30 days';
            foreach ($sh[$r['id']] ?? [] as $x) $risk[] = $x; $r['lines'] = (int) ($cnt[$r['id']]->n ?? 0); $r['secrets'] = (int) ($cnt[$r['id']]->s ?? 0);
            $r['risks'] = $risk; $r['bank_change_waiting'] = in_array($r['id'], $pid); $r['status_name'] = self::STATES[$r['status']] ?? $r['status']; } unset($r);
        $have = array_filter(array_column($rows, 'fk_id_branch')); $noRec = DB::table('t_branches')->where('fk_id_ent', Context::ent())->where('f_active', 1)->when($have, fn ($q) => $q->whereNotIn('id', $have))->count();
        return ['links' => AccountLocker::links((int) Context::ent()), 'rows' => $rows, 'pending' => $pend, 'states' => self::STATES, 'need' => self::NEED, 'shops_without_record' => $noRec,
            'tiles' => ['Accounts' => count($rows), 'Complete' => count(array_filter($rows, fn ($r) => $r['score'] === 100)), 'With a risk' => count(array_filter($rows, fn ($r) => $r['risks'])), 'Bank changes waiting' => count($pend), 'Shops without a record' => $noRec],
            'average' => $rows ? (int) round(array_sum(array_column($rows, 'score')) / count($rows)) : 0];
    }

    /** A new record, or a change. The payout bank of an existing record is not changed here – it is asked for (askBank) and decided by another person. */
    public static function save(?object $u, int $id, array $in): array
    {
        self::need($u); $d = []; foreach (self::FIELDS as $k) if (array_key_exists($k, $in)) $d[$k] = self::clean($k, $in[$k]);
        if (isset($d['status']) && ! isset(self::STATES[$d['status']])) throw new \InvalidArgumentException('Choose the state from the list.');
        if (array_key_exists('renew_on', $d) && $d['renew_on'] !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $d['renew_on'])) throw new \InvalidArgumentException('Renewal date: pick a date.');
        if (isset($d['login_email']) && ! filter_var($d['login_email'], FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('Account e-mail: that is not an e-mail address.');
        foreach (['marketplace', 'shop_no', 'store_name'] as $k) if (array_key_exists($k, $d) && $d[$k] === null) $d[$k] = '';
        if (! $id) { if (($d['shop_no'] ?? '') === '' || ($d['marketplace'] ?? '') === '') throw new \InvalidArgumentException('Marketplace and shop number are needed.');
            if (DB::table('mo_acct_register')->where('fk_id_ent', Context::ent())->where('marketplace', $d['marketplace'])->where('shop_no', $d['shop_no'])->exists()) throw new \InvalidArgumentException('This account is already in the register.');
            $d += ['payout_bank' => self::clean('payout_bank', $in['payout_bank'] ?? ''), 'payout_last4' => self::last4($in['payout_last4'] ?? '')];
            $shop = DB::table('t_branches as b')->join('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->where('b.fk_id_ent', Context::ent())->where('b.shop_no', $d['shop_no'])->whereRaw('UPPER(m.marketplace_short) = ?', [mb_strtoupper($d['marketplace'])])->value('b.id');
            $id = (int) DB::table('mo_acct_register')->insertGetId($d + ['status' => 'ACTIVE', 'fk_id_ent' => Context::ent(), 'fk_id_branch' => $shop ?: null, 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
            Audit::log('mo_acct_register', $id, 'INSERT', ['account' => $d['marketplace'] . ' ' . $d['shop_no']], null, Context::ent()); return ['id' => $id, 'message' => 'Account added to the register.']; }
        $old = DB::table('mo_acct_register')->where('id', $id)->where('fk_id_ent', Context::ent())->first() ?? throw new \InvalidArgumentException('Record not found.');
        $ch = []; foreach ($d as $k => $v) if ((string) ($old->$k ?? '') !== (string) ($v ?? '')) $ch[$k] = [$old->$k, $v];
        if ($ch) { DB::table('mo_acct_register')->where('id', $id)->update($d + ['updated_by' => $u->id, 'updated_at' => now()]); Audit::log('mo_acct_register', $id, 'UPDATE', $ch, null, Context::ent()); }
        return ['id' => $id, 'message' => $ch ? 'Saved.' : 'Nothing changed.'];
    }

    /** Four eyes on the payout bank: this only asks. An empty bank (first time) is filled at once – there is nothing to protect yet. */
    public static function askBank(?object $u, int $id, array $in): array
    {
        self::need($u); $r = DB::table('mo_acct_register')->where('id', $id)->where('fk_id_ent', Context::ent())->first() ?? throw new \InvalidArgumentException('Record not found.');
        $bank = self::clean('payout_bank', $in['payout_bank'] ?? '') ?? throw new \InvalidArgumentException('Write the bank name.'); $l4 = self::last4($in['payout_last4'] ?? '') ?? throw new \InvalidArgumentException('Write the last digits of the bank account.');
        if ((string) $r->payout_bank === $bank && (string) $r->payout_last4 === $l4) throw new \InvalidArgumentException('That is the bank already written.');
        if (trim((string) $r->payout_bank) === '' && trim((string) $r->payout_last4) === '') { DB::table('mo_acct_register')->where('id', $id)->update(['payout_bank' => $bank, 'payout_last4' => $l4, 'updated_by' => $u->id, 'updated_at' => now()]);
            Audit::log('mo_acct_register', $id, 'UPDATE', ['payout_bank' => [null, $bank . ' *' . $l4]], 'First payout bank', Context::ent()); return ['message' => 'Payout bank written.']; }
        if (DB::table('mo_acct_register_changes')->where('fk_id_register', $id)->where('state', 'PENDING')->exists()) throw new \InvalidArgumentException('A bank change of this account is already waiting for a decision.');
        $reason = self::clean('notes', $in['reason'] ?? '') ?? throw new \InvalidArgumentException('Say why the payout bank changes.');
        $c = (int) DB::table('mo_acct_register_changes')->insertGetId(['fk_id_register' => $id, 'payout_bank' => $bank, 'payout_last4' => $l4, 'old_bank' => $r->payout_bank, 'old_last4' => $r->payout_last4, 'reason' => mb_substr($reason, 0, 300), 'state' => 'PENDING', 'asked_by' => $u->id, 'asked_at' => now()]);
        Audit::log('mo_acct_register', $id, 'UPDATE', ['payout_bank_asked' => [$r->payout_bank . ' *' . $r->payout_last4, $bank . ' *' . $l4]], $reason, Context::ent());
        return ['change' => $c, 'message' => 'Asked. Another person must approve the new payout bank – until then the old one stays.'];
    }

    public static function decideBank(?object $u, int $changeId, bool $ok): array
    {
        self::need($u); $c = DB::table('mo_acct_register_changes as c')->join('mo_acct_register as r', 'r.id', '=', 'c.fk_id_register')->where('c.id', $changeId)->where('r.fk_id_ent', Context::ent())->where('c.state', 'PENDING')->first(['c.*']) ?? throw new \InvalidArgumentException('This change is not waiting any more.');
        if ((int) $c->asked_by === (int) $u->id) throw new \InvalidArgumentException('The person who asked cannot decide. Another person must approve a new payout bank.');
        DB::transaction(function () use ($c, $u, $ok) {
            DB::table('mo_acct_register_changes')->where('id', $c->id)->update(['state' => $ok ? 'APPROVED' : 'REFUSED', 'decided_by' => $u->id, 'decided_at' => now()]);
            if ($ok) DB::table('mo_acct_register')->where('id', $c->fk_id_register)->update(['payout_bank' => $c->payout_bank, 'payout_last4' => $c->payout_last4, 'updated_by' => $u->id, 'updated_at' => now()]);
            Audit::log('mo_acct_register', (int) $c->fk_id_register, 'UPDATE', ['payout_bank_' . ($ok ? 'approved' : 'refused') => [$c->old_bank . ' *' . $c->old_last4, $c->payout_bank . ' *' . $c->payout_last4]], null, Context::ent());
        });
        return ['message' => $ok ? 'Approved – the new payout bank is written.' : 'Refused – the old payout bank stays.'];
    }

    /** "Vozu-119-Islam-WAQAS" – the owner's own way of naming a shop: store, old number, VA, team lead. */
    public static function parts(string $name): array
    {
        return preg_match('/^\s*([^\-]+)-(\d{2,3}[A-Z]?)-([^\-]+)-([^\-(]+?)\s*(?:\(.*)?$/u', $name, $m) ? ['store_name' => trim($m[1]), 'old_no' => $m[2], 'va_name' => trim($m[3]), 'lead_name' => trim($m[4])] : ['store_name' => trim($name)];
    }

    /** One record for every active shop that has none; what the shop's name says (store, old number, VA, lead) is filled in. Nothing existing is changed. */
    public static function fromShops(?object $u): array
    {
        self::need($u); $have = DB::table('mo_acct_register')->where('fk_id_ent', Context::ent())->whereNotNull('fk_id_branch')->pluck('fk_id_branch')->all(); $n = 0;
        foreach (DB::table('t_branches as b')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->where('b.fk_id_ent', Context::ent())->where('b.f_active', 1)->when($have, fn ($q) => $q->whereNotIn('b.id', $have))->get(['b.id', 'b.shop_no', 'b.shop_name', 'm.marketplace_short']) as $b) {
            if (DB::table('mo_acct_register')->where('fk_id_ent', Context::ent())->where('marketplace', (string) $b->marketplace_short)->where('shop_no', (string) $b->shop_no)->exists()) continue;
            DB::table('mo_acct_register')->insert(self::parts((string) $b->shop_name) + ['fk_id_ent' => Context::ent(), 'fk_id_branch' => $b->id, 'marketplace' => (string) $b->marketplace_short, 'shop_no' => (string) $b->shop_no, 'status' => 'ACTIVE', 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]); $n++; }
        return ['added' => $n, 'message' => $n ? "$n account(s) added from the shops. Fill in what is missing." : 'Every shop already has its record.'];
    }

    /** Owner 18-12 22:49: one account, two numbers (both right). The record $from is the same account as $into: its lines and its number move there (kept as "also known as"); nothing is lost, and it can be split again. */
    public static function merge(?object $u, int $from, int $into): array
    {
        self::need($u); $ent = Context::ent(); if ($from === $into) throw new \InvalidArgumentException('Choose another record.');
        $a = DB::table('mo_acct_register')->where('id', $from)->where('fk_id_ent', $ent)->where('status', '<>', 'MERGED')->first() ?? throw new \InvalidArgumentException('Record not found.');
        $b = DB::table('mo_acct_register')->where('id', $into)->where('fk_id_ent', $ent)->where('status', '<>', 'MERGED')->first() ?? throw new \InvalidArgumentException('Record not found.');
        DB::transaction(function () use ($a, $b, $u) {
            $have = DB::table('mo_acct_items')->where('fk_id_register', $b->id)->pluck('src_key')->flip();
            foreach (DB::table('mo_acct_items')->where('fk_id_register', $a->id)->get() as $it) DB::table('mo_acct_items')->where('id', $it->id)->update(['fk_id_register' => $b->id, 'src_key' => str_contains($it->src_key, '@') ? $it->src_key : mb_substr($it->src_key . '@' . $a->shop_no, 0, 100)]);      // lines of the other number keep their own keys, so a later sheet updates them and never the record's own
            $aka = implode(',', array_values(array_unique(array_filter(array_merge(explode(',', (string) $b->aka_nos), [$a->shop_no], explode(',', (string) $a->aka_nos)), fn ($x) => trim($x) !== '' && trim($x) !== $b->shop_no))));
            $fill = []; foreach (self::FIELDS as $f) if (! in_array($f, ['marketplace', 'shop_no', 'status'], true) && trim((string) ($b->$f ?? '')) === '' && trim((string) ($a->$f ?? '')) !== '') $fill[$f] = $a->$f;
            DB::table('mo_acct_register')->where('id', $b->id)->update($fill + ['aka_nos' => mb_substr($aka, 0, 60), 'updated_by' => $u->id, 'updated_at' => now()]);
            DB::table('mo_acct_register')->where('id', $a->id)->update(['status' => 'MERGED', 'notes' => mb_substr(trim('Same account as ' . $b->marketplace . ' ' . $b->shop_no . '. ' . (string) $a->notes), 0, 500), 'updated_by' => $u->id, 'updated_at' => now()]);
            Audit::log('mo_acct_register', $a->id, 'UPDATE', ['merged_into' => [null, $b->id]], 'Same account – two numbers', Context::ent());
        });
        return ['message' => "{$a->marketplace} {$a->shop_no} is now one record with {$b->marketplace} {$b->shop_no} (number {$a->shop_no} kept as its other number)."];
    }
}
