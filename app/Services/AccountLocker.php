<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * The Locker of the Accounts register (owner 18-12 18:41): every thing an account has – logins, banks, cards, phones, computers, addresses –
 * as its own line, brought in from the owner's accounts sheet in one go.
 *   - what is safe is shown; a password / answer / full bank text is kept only in the vault (encrypted), shown as •••• ; a card keeps its last 4 digits, never more;
 *   - a secret opens only for the real Owner or a person he named, with the second step, and every opening is logged (never the value);
 *   - on the practice copy NO secret is stored at all (everybody is let in there) – only the mark that the real tool has one;
 *   - the same e-mail, phone, bank or computer on two accounts is found by the system itself (marketplaces link accounts by exactly these).
 */
class AccountLocker
{
    public const KINDS = ['LOGIN' => 'Logins', 'BANK' => 'Banks and payment', 'CARD' => 'Cards', 'PHONE' => 'Phones', 'DEVICE' => 'Computers, VPS, VPN', 'ADDRESS' => 'Addresses', 'NOTE' => 'Other'];
    public const MASK = '••••';
    /** Shared use that links accounts: kind → the words of the risk. */
    private const LINKS = ['LOGIN' => 'Login', 'BANK' => 'Bank', 'CARD' => 'Card', 'PHONE' => 'Phone', 'DEVICE' => 'Computer / VPS', 'ADDRESS' => 'Address'];

    private static function need(?object $u): void
    {
        if (! AccountRegister::on()) throw new \InvalidArgumentException('The Accounts register is not switched on in this tool yet.');
        if (($u->role_code ?? '') !== 'OWNER') throw new \InvalidArgumentException('Only the Owner sees the Accounts register.');
    }

    /** What a heading of the sheet is: [kind, how]. how: PLAIN | SECRET (whole value is a secret) | ANSWER (the secret of the line before) | CARD | NUMBER (bank number: last 4 shown). */
    public static function kindOf(string $h): array
    {
        $h = mb_strtolower(trim($h));
        if ($h === 'jawab' || preg_match('/^(password|pass|pwd|answer)$/', $h)) return ['', 'ANSWER'];
        if (preg_match('/card\s*(number|no)/', $h)) return ['CARD', 'CARD'];
        if (preg_match('/authenticator|backup code|recovery/', $h)) return ['LOGIN', 'SECRET'];
        if (preg_match('/^(ac|a\/c|account)\s*(no|number)\.?$/', $h)) return ['BANK', 'NUMBER'];
        if (preg_match('/login|marketplace id|user\s*name/', $h)) return ['LOGIN', 'PLAIN'];
        if (preg_match('/bank|top\s*up|payment method|bakup|iban|sort code/', $h)) return ['BANK', 'PLAIN'];
        if (preg_match('/mobile|\bmob\b|phone/', $h)) return ['PHONE', 'PLAIN'];
        if (preg_match('/\bpc\b|vps|vpn|computer|device|proxy/', $h) && ! str_contains($h, 'link')) return ['DEVICE', 'PLAIN'];
        if (preg_match('/address|dispatch|item location/', $h)) return ['ADDRESS', 'PLAIN'];
        return ['NOTE', 'PLAIN'];
    }

    /** The last 4 digits of the longest number in a text (an account number) – never digits picked from anywhere else in it. */
    private static function run4(string $v): ?string { preg_match_all('/(?:\d[ \-]?){6,}/', $v, $m); $best = ''; foreach ($m[0] as $x) { $d = preg_replace('/\D/', '', $x); if (strlen($d) > strlen($best)) $best = $d; } return $best === '' ? null : substr($best, -4); }
    private static function last4(string $v): ?string { $d = preg_replace('/\D/', '', $v); return strlen($d) >= 4 ? substr($d, -4) : null; }

    /** The value a screen may show, and whether the full text must go to the vault. Long runs of digits never stay readable (a phone is the only number kept whole). */
    public static function safe(string $kind, string $v): array
    {
        $v = trim(preg_replace('/[ \t]+/', ' ', $v)); if ($kind === 'PHONE') return [mb_substr($v, 0, 400), false];
        if ($kind === 'BANK' && (mb_strlen($v) > 60 || preg_match('/(?:\d[ \-]?){6,}/', $v) || preg_match('/pass|pin|code|login|user/i', $v))) {      // a bank text with numbers or words of a login: nothing of it is shown
            $first = trim((string) preg_split('/[\r\n,;:]/', $v)[0]); $name = (mb_strlen($first) <= 40 && ! preg_match('/\d{4,}|pass|pin|code|login|user/i', $first)) ? $first . ' ' : '';
            return [$name . self::MASK . ((($l = self::run4($v)) !== null) ? ' ' . $l : ''), true]; }
        if (preg_match('/\b(pass(word)?|passwd|pwd|pin|otp|cvv|cvc|user(name)?|login|code|key|jawab)\b/i', $v) || ($kind === 'DEVICE' && (str_contains($v, "\n") || preg_match('/\d{1,3}(\.\d{1,3}){3}/', $v)))) return [self::MASK, true];      // words of a login, or a server address with what follows: nothing of it is shown
        if ($kind === 'LOGIN' && preg_match('/^(\S+@\S+)\s+\S/u', $v, $m)) return [rtrim($m[1], ',;/|') . ' ' . self::MASK, true];      // an e-mail with something written after it: only the e-mail is shown
        $hid = false; $out = preg_replace_callback('/(?:\d[ \-]?){12,}/', function ($m) use (&$hid) { $hid = true; return self::MASK . ' ' . substr(preg_replace('/\D/', '', $m[0]), -4) . ' '; }, $v);
        if (preg_match('/\b(password|passwd|pwd|pin|cvv|cvc|otp)\b\s*[:=\-]/i', $out)) return [self::MASK, true];
        return [mb_substr(trim($out), 0, 400), $hid];
    }

    /** The value made comparable – the same thing written two ways is still the same thing. */
    private static function matchKey(string $kind, string $shown, ?string $last4, string $plain): ?string
    {
        $k = match ($kind) {
            'PHONE' => ($d = preg_replace('/\D/', '', $plain)) !== '' && strlen($d) >= 7 ? substr($d, -10) : '',
            'CARD' => $last4 ? 'card*' . $last4 : '',
            'BANK' => $last4 ? 'bank*' . $last4 : '',      // a bank's name alone links nothing – half the country banks there; only the same account number does
            'ADDRESS' => preg_match('/\b([A-Z]{1,2}\d[A-Z\d]?)\s*(\d[A-Z]{2})\b/i', $plain, $m) ? strtolower($m[1] . $m[2]) . '|' . (preg_match('/\d+/', $plain, $n) ? $n[0] : '') : mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', $plain)),
            'NOTE' => '',
            default => mb_strtolower(preg_replace('/\s+/', '', $plain)),
        };
        return $k === '' || in_array($k, ['no', 'none', 'na', 'n/a', '-', 'nil', 'yes'], true) || mb_strlen($k) < 3 ? null : mb_substr(hash('sha256', $kind . '|' . $k), 0, 40);      // hashed: the key itself tells nothing
    }

    /** Sheets of a workbook / a csv as rows of cells. */
    private static function read(string $path, string $name): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (in_array($ext, ['xlsx', 'xls'], true)) { $wb = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($path)->setReadDataOnly(true)->load($path); $out = [];
            foreach ($wb->getAllSheets() as $s) $out[$s->getTitle()] = $s->toArray(null, true, false, false); return $out; }
        $rows = []; $f = fopen($path, 'r'); while (($r = fgetcsv($f)) !== false) $rows[] = $r; fclose($f); return ['Sheet' => $rows];
    }

    /** "101B-Company Limited-119-VA LEAD" – the first cell of a row of the sheet. */
    public static function nameParts(string $s): array
    {
        $p = array_map('trim', preg_split('/\s*-+\s*/', trim($s))); $no = strtoupper(preg_replace('/\s+/', '', (string) array_shift($p))); $out = ['shop_no' => $no];
        if (! preg_match('/^[A-Z]{0,3}\d{2,4}[A-Z]?$/', $no)) return [];
        $i = array_key_first(array_filter($p, fn ($x) => (bool) preg_match('/^\d{2,3}[A-Z]?$/', $x)));
        if ($i !== null) { $out['company_name'] = implode('-', array_slice($p, 0, $i)) ?: null; $out['old_no'] = $p[$i]; $rest = array_slice($p, $i + 1); if ($rest) $out['va_name'] = $rest[0]; if (isset($rest[1])) $out['lead_name'] = $rest[1]; }
        elseif ($p) { $out['va_name'] = $p[0]; if (isset($p[1])) $out['lead_name'] = $p[1]; }
        return array_filter($out, fn ($v) => $v !== null && $v !== '');
    }

    /**
     * The owner's accounts sheet → the register and its Locker. Nothing of a secret is returned, logged or shown – only counts.
     * A row = one account (first cell "shop no-company-old no-people"); a row with only its first cell = the marketplace of the rows under it.
     */
    public static function fromSheet(?object $u, string $path, string $name, bool $apply): array
    {
        self::need($u); $ent = (int) Context::ent(); $practice = Sandbox::site(); $rep = ['sheets' => [], 'accounts' => 0, 'new_accounts' => 0, 'lines' => 0, 'secrets' => 0, 'cards' => 0, 'by_kind' => [], 'skipped_sheets' => [], 'apply' => $apply, 'practice' => $practice];
        $short = DB::table('cat_marketplaces')->where('fk_id_ent', $ent)->pluck('marketplace_short')->mapWithKeys(fn ($m) => [mb_strtolower(trim((string) $m)) => (string) $m])->all();
        $fieldOf = fn (string $h) => match (true) { (bool) preg_match('/^store n/i', $h) => 'store_name', (bool) preg_match('/^ac handler/i', $h) => 'held_by', (bool) preg_match('/^marketplace id/i', $h) => 'login_email', (bool) preg_match('/^current mobile/i', $h) => 'phone_note',
            (bool) preg_match('/^main pc/i', $h) => 'device', (bool) preg_match('/^(comapany|company)$/i', $h) => 'company_name', (bool) preg_match('/^acc? status/i', $h) => 'status', (bool) preg_match('/^payout bank$/i', $h) => 'payout_bank', default => null };
        DB::beginTransaction();
        try {
            foreach (self::read($path, $name) as $title => $rows) {
                $head = array_map(fn ($h) => trim((string) $h), (array) ($rows[0] ?? [])); if (! preg_match('/account|company/i', (string) ($head[0] ?? '')) || count(array_filter($head)) < 4) { $rep['skipped_sheets'][] = (string) $title; continue; }
                $mp = ''; $n = 0;
                foreach (array_slice($rows, 1) as $row) { $first = trim((string) ($row[0] ?? '')); if ($first === '') continue; $cells = array_filter(array_slice($row, 1), fn ($c) => trim((string) $c) !== '');
                    if (count($cells) <= 1 && ! str_contains($first, '-')) { $mp = $short[mb_strtolower($first)] ?? strtoupper($first); continue; }
                    $np = self::nameParts($first); if (! $np) continue; $n++; $rep['accounts']++;
                    $reg = DB::table('mo_acct_register')->where('fk_id_ent', $ent)->where('status', '<>', 'MERGED')->where('shop_no', $np['shop_no'])->when($mp !== '', fn ($q) => $q->where('marketplace', $mp))->first() ?? DB::table('mo_acct_register')->where('fk_id_ent', $ent)->where('status', '<>', 'MERGED')->where('shop_no', $np['shop_no'])->where('marketplace', '')->first()
                        ?? DB::table('mo_acct_register')->where('fk_id_ent', $ent)->where('status', '<>', 'MERGED')->whereRaw("CONCAT(',', COALESCE(aka_nos,''), ',') LIKE ?", ['%,' . $np['shop_no'] . ',%'])->first();      // the account's other number (owner 22:49: both numbers are right)
                    $set = $np; $items = []; $prev = null;
                    foreach ($head as $c => $h) { if ($c === 0 || $h === '') continue; $v = trim((string) ($row[$c] ?? '')); [$kind, $how] = self::kindOf($h);
                        if ($how === 'ANSWER') { if ($v !== '' && $prev !== null) { $items[$prev]['secret'] = trim(($items[$prev]['secret'] ?? '') . "\n" . $v); $items[$prev]['has_secret'] = true; } continue; }
                        if ($v === '' || in_array(mb_strtolower($v), ['-', 'n/a', 'na', 'nil', 'none'], true)) { $prev = null; continue; }
                        $it = ['kind' => $kind, 'label' => mb_substr($h, 0, 80), 'src_key' => mb_substr(mb_strtolower($h), 0, 90) . '#' . $c . ($reg && $reg->shop_no !== $np['shop_no'] ? '@' . $np['shop_no'] : ''), 'has_secret' => false, 'last4' => null, 'secret' => null];
                        if ($how === 'CARD') { $it['last4'] = self::last4($v); $it['value'] = self::MASK . ($it['last4'] ? ' ' . $it['last4'] : ''); $rep['cards']++; }      // the full card number is kept nowhere
                        elseif ($how === 'SECRET') { $it['value'] = self::MASK; $it['has_secret'] = true; $it['secret'] = $v; }
                        elseif ($how === 'NUMBER') { $it['last4'] = self::last4($v); $it['value'] = self::MASK . ($it['last4'] ? ' ' . $it['last4'] : ''); $it['has_secret'] = true; $it['secret'] = $v; if ($it['last4']) $set['payout_last4'] = $it['last4']; }
                        else { [$shown, $hid] = self::safe($kind, $v); $it['value'] = $shown; if ($hid) { $it['has_secret'] = true; $it['secret'] = $v; $it['last4'] = self::run4($v); } }
                        $it['match_key'] = self::matchKey($kind, (string) $it['value'], $it['last4'], $v); $items[$it['src_key']] = $it; $prev = $it['src_key'];
                        if (($f = $fieldOf($h)) && ! $it['has_secret']) $set[$f] = $f === 'status' ? (preg_match('/suspend/i', $v) ? 'SUSPENDED' : (preg_match('/restrict|limit/i', $v) ? 'RESTRICTED' : (preg_match('/clos|sold|hand/i', $v) ? 'CLOSED' : 'ACTIVE'))) : mb_substr((string) $it['value'], 0, 120); }
                    if ($reg && trim((string) $reg->payout_bank) !== '') unset($set['payout_bank'], $set['payout_last4']);      // an existing payout bank changes only by two people
                    unset($set['shop_no']);
                    if ($reg) { $id = (int) $reg->id; DB::table('mo_acct_register')->where('id', $id)->update($set + ['updated_by' => $u->id, 'updated_at' => now()]); }
                    else { $id = (int) DB::table('mo_acct_register')->insertGetId($set + ['fk_id_ent' => $ent, 'marketplace' => $mp, 'shop_no' => $np['shop_no'], 'status' => $set['status'] ?? 'ACTIVE', 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]); $rep['new_accounts']++; }
                    foreach ($items as $it) { $secret = $it['secret']; unset($it['secret']); $rep['lines']++; $rep['by_kind'][$it['kind']] = ($rep['by_kind'][$it['kind']] ?? 0) + 1; if ($it['has_secret']) $rep['secrets']++;
                        DB::table('mo_acct_items')->updateOrInsert(['fk_id_register' => $id, 'src_key' => $it['src_key']], $it + ['fk_id_ent' => $ent, 'source' => 'SHEET', 'updated_by' => $u->id, 'updated_at' => now(), 'created_at' => now()]);
                        if ($secret !== null && ! $practice) { $iid = (int) DB::table('mo_acct_items')->where(['fk_id_register' => $id, 'src_key' => $it['src_key']])->value('id');
                            DB::table('sys_vault')->updateOrInsert(['table_name' => 'mo_acct_items', 'record_id' => $iid, 'column_name' => 'secret'], ['fk_id_ent' => $ent, 'cipher' => Crypt::encryptString($secret), 'last4' => $it['last4'], 'updated_by' => $u->id, 'updated_at' => now()]); } }
                }
                $rep['sheets'][] = ['sheet' => (string) $title, 'accounts' => $n];
            }
            $apply ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) { DB::rollBack(); throw new \InvalidArgumentException('The sheet could not be read: ' . preg_replace('/\(Connection.*$/s', '', $e->getMessage())); }      // never the SQL – it could carry a value
        if ($apply) Audit::log('mo_acct_register', 0, 'INSERT', ['accounts' => $rep['accounts'], 'lines' => $rep['lines'], 'locked' => $rep['secrets']], 'Accounts sheet brought in', $ent);
        $rep['message'] = ($apply ? 'Brought in: ' : 'Would bring in: ') . "{$rep['accounts']} account(s) ({$rep['new_accounts']} new), {$rep['lines']} line(s); {$rep['secrets']} secret(s) " . ($practice ? 'NOT stored – this is the practice copy, they stay only in the real tool' : 'kept encrypted in the Locker') . "; {$rep['cards']} card(s) – last 4 digits only.";
        return $rep;
    }

    /** The lines of one account, by kind; a secret is never in here. */
    public static function items(?object $u, int $registerId): array
    {
        self::need($u); $reg = DB::table('mo_acct_register')->where('id', $registerId)->where('fk_id_ent', Context::ent())->first() ?? throw new \InvalidArgumentException('Account not found.');
        $rows = DB::table('mo_acct_items')->where('fk_id_register', $registerId)->orderBy('id')->get()->all(); $shared = self::shared((int) Context::ent()); $out = [];
        foreach ($rows as $r) $out[$r->kind][] = ['id' => (int) $r->id, 'label' => $r->label, 'value' => $r->value, 'has_secret' => (bool) $r->has_secret, 'last4' => $r->last4, 'source' => $r->source, 'also' => array_values(array_diff($shared['keys'][$r->match_key] ?? [], [$reg->shop_no]))];
        return ['account' => ['id' => (int) $reg->id, 'shop_no' => $reg->shop_no, 'store_name' => $reg->store_name, 'marketplace' => $reg->marketplace], 'kinds' => self::KINDS, 'groups' => $out, 'can_open' => ! Sandbox::site() && SecretLock::may($u), 'practice' => Sandbox::site()];
    }

    /** The same login, bank, card, phone, computer or address on two accounts. ['keys' => match_key → [shop no…], 'by_register' => id → [risk text…]] */
    public static function shared(int $ent): array
    {
        $rows = DB::table('mo_acct_items as i')->join('mo_acct_register as r', 'r.id', '=', 'i.fk_id_register')->where('i.fk_id_ent', $ent)->whereNotNull('i.match_key')->whereIn('i.kind', array_keys(self::LINKS))->get(['i.match_key', 'i.kind', 'i.label', 'i.fk_id_register', 'r.shop_no']);
        $keys = []; $kind = []; foreach ($rows as $r) { $keys[$r->match_key][$r->fk_id_register] = $r->shop_no; $kind[$r->match_key] = $r->kind; }
        $keys = array_filter($keys, fn ($s) => count($s) > 1); $by = [];
        foreach ($keys as $k => $shops) foreach ($shops as $rid => $no) $by[$rid][] = self::LINKS[$kind[$k]] . ' shared with ' . implode(', ', array_slice(array_values(array_diff($shops, [$no])), 0, 6));
        return ['keys' => array_map(fn ($s) => array_values(array_unique($s)), $keys), 'by_register' => array_map(fn ($x) => array_values(array_unique($x)), $by)];
    }

    /** Who shares what: every login / bank / card / phone / computer / address that sits on more than one account – the groups a marketplace would link. Only what a screen may show. */
    public static function links(int $ent): array
    {
        $rows = DB::table('mo_acct_items as i')->join('mo_acct_register as r', 'r.id', '=', 'i.fk_id_register')->where('i.fk_id_ent', $ent)->whereNotNull('i.match_key')->whereIn('i.kind', array_keys(self::LINKS))->orderBy('r.shop_no')->get(['i.match_key', 'i.kind', 'i.label', 'i.value', 'r.id', 'r.shop_no', 'r.store_name', 'r.marketplace']); $g = [];
        foreach ($rows as $r) { $x = &$g[$r->match_key]; $x ??= ['kind' => $r->kind, 'what' => self::LINKS[$r->kind], 'value' => (string) $r->value, 'labels' => [], 'accounts' => []]; $x['labels'][$r->label] = true; $x['accounts'][$r->id] = trim($r->marketplace . ' ' . $r->shop_no); unset($x); }
        $g = array_filter($g, fn ($x) => count($x['accounts']) > 1); uasort($g, fn ($a, $b) => count($b['accounts']) <=> count($a['accounts']));
        return array_values(array_map(fn ($x) => ['kind' => $x['kind'], 'what' => $x['what'], 'value' => $x['value'], 'labels' => implode(', ', array_keys($x['labels'])), 'accounts' => array_values($x['accounts']), 'n' => count($x['accounts'])], $g));
    }

    /** Open one secret: the real Owner or a person he named, after the second step; logged (never the value); never on the practice copy. */
    public static function open(Request $r, ?object $u, int $itemId): array
    {
        self::need($u); $it = DB::table('mo_acct_items')->where('id', $itemId)->where('fk_id_ent', Context::ent())->first() ?? throw new \InvalidArgumentException('Line not found.');
        if (! $it->has_secret) throw new \InvalidArgumentException($it->kind === 'CARD' ? 'Only the last 4 digits of a card are kept – there is nothing more to open.' : 'This line has no secret.');
        if (Sandbox::site()) throw new \InvalidArgumentException('Secrets are not kept on the practice copy – they are only in the real tool.');
        if (! SecretLock::may($u)) { Audit::log('mo_acct_items', $itemId, 'REVEAL', ['result' => 'DENIED'], null, Context::ent()); throw new \Illuminate\Auth\Access\AuthorizationException('You may not open secrets. Every attempt is logged.'); }
        if ($need = SecretLock::step($r, $u)) return ['step' => $need];
        $c = DB::table('sys_vault')->where(['table_name' => 'mo_acct_items', 'record_id' => $itemId, 'column_name' => 'secret'])->value('cipher'); $v = $c ? Crypt::decryptString($c) : null;
        Audit::log('mo_acct_items', $itemId, 'REVEAL', ['field' => $it->label, 'result' => $v === null ? 'EMPTY' : 'SHOWN'], null, Context::ent());
        if ($v !== null) SecretLock::told($u, 'Accounts register ' . DB::table('mo_acct_register')->where('id', $it->fk_id_register)->value('shop_no') . ': ' . $it->label, '#/accounts-register');
        return ['value' => $v, 'label' => $it->label];
    }
}
