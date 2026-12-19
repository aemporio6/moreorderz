<?php

namespace App\Services;

use App\Services\Connect\Connections;
use App\Services\Connect\GmailReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 19-12 04:13–05:04 (claude/EMAIL_INTAKE_PLAN.md): the company mailbox, read only. Every email is
 *  1. checked (sender rules, SPF/DKIM/DMARC, look-alike senders), 2. sorted (duplicate · junk · offer worth a look · security · kind),
 *  3. read (amount, currency, order / reference, whose shop), 4. sent where it is needed:
 *     money in / payout → matched to its bank line (else it waits for proof, then a finance task) · account warning / case → a task for the shop's person
 *     with a due date (amber, then red on Today) · bill → a finance task · report file → kept with the shop (and loaded when the format is known)
 *     · offer → "Worth a look" · junk → only counted · a suspicious one → alarm.
 * An email is a signal, never proof: nothing is booked from an email alone. The tool never sends, deletes or changes mail.
 */
class MailIntake
{
    public const KINDS = ['PAYOUT' => 'Payout', 'MONEY_IN' => 'Money in', 'MONEY_OUT' => 'Money out', 'ACCOUNT_WARNING' => 'Account warning', 'CASE' => 'Refund / case / claim',
        'INVOICE' => 'Bill / invoice', 'REPORT_FILE' => 'Report file', 'SECURITY' => 'Security message', 'OFFER' => 'Offer', 'NOTE' => 'Other (known sender)', 'OTHER' => 'Other', 'JUNK' => 'Junk / ads'];
    public const STATUSES = ['NEW' => 'New', 'TASK' => 'Task made', 'WAIT' => 'Waits for proof', 'LINKED' => 'Matched', 'DONE' => 'Done', 'OFFER' => 'Worth a look', 'JUNK' => 'Junk', 'DUP' => 'Duplicate', 'NOTE' => 'Kept'];
    private const WORDS = [
        'SECURITY' => '/verification code|one[- ]time (pass)?code|\botp\b|password|sign[- ]?in (attempt|from)|new sign-in|security alert|2-step|two-factor|confirm your email/i',
        'ACCOUNT_WARNING' => '/suspend|restrict|deactivat|policy|violation|action required|account (health|status|review)|below standard|performance (notice|warning)|verify your (identity|account)|hold on your|funds (are )?on hold|limited your/i',
        'CASE' => '/refund|return request|\bcase\b|claim|dispute|chargeback|a-to-z|not as described|cancell?ation request|item not received/i',
        'INVOICE' => '/invoice|your bill|\breceipt\b|payment due|direct debit|subscription (fee|charge)/i',
        'REPORT' => '/report|settlement|statement|transactions/i',
        'OFFER' => '/offer|discount|% off|promotion|\bdeal\b|coupon|limited time|webinar|free trial|save up to|new feature/i',
        'MONEY_IN' => '/(you\'?ve )?received|sent you|money (is )?in|has arrived|credited|deposit/i',
        'MONEY_OUT' => '/you (sent|paid)|money out|debited|payment (sent|made)/i',
        'PAYOUT' => '/payout|disbursement|paid out|on its way to your bank|transfer(red)? to your bank/i',
    ];

    // ---------------- connection ----------------
    public static function conn(): ?object { return DB::table('api_connections')->where('adapter', 'GOOGLE_MAIL')->whereNotIn('status', ['OFF'])->orderByDesc('fk_id_ent')->first(); }

    public static function state(): array
    {
        $c = self::conn(); $s = $c ? Connections::secrets($c) : []; $cfg = $c ? (json_decode((string) $c->settings_json, true) ?: []) : [];
        $drive = DB::table('api_connections')->where('adapter', 'GOOGLE_DRIVE')->whereNotIn('status', ['OFF'])->first(); $ds = $drive ? Connections::secrets($drive) : [];
        return ['connected' => ! empty($s['refresh_token']), 'mailbox' => $cfg['mailbox'] ?? null, 'last_pull' => $cfg['last_pull'] ?? null, 'last_error' => $c->last_error ?? null,
            'signin_ready' => ! empty($s['oauth_client_id'] ?? $ds['oauth_client_id'] ?? null), 'on' => Choices::get('MAIL_INTAKE', Context::ent() ?: null) !== 'OFF'];
    }

    /** The connection row (made once; the sign-in client is the same as Google Drive's – copied, never typed). */
    private static function ensureConn(): object
    {
        $c = self::conn();
        if (! $c) {
            $id = (int) DB::table('api_connections')->insertGetId(RecordService::fillNotNull('api_connections', ['fk_id_ent' => (int) (Context::ent() ?: 1), 'provider' => 'Google', 'adapter' => 'GOOGLE_MAIL', 'label' => 'Company mailbox (read only)', 'status' => 'NEW', 'settings_json' => '{}']));
            $c = Connections::row($id);
        }
        $s = Connections::secrets($c);
        if (empty($s['oauth_client_id']) && ($d = DB::table('api_connections')->where('adapter', 'GOOGLE_DRIVE')->whereNotIn('status', ['OFF'])->first())) {
            $ds = Connections::secrets($d);
            if (! empty($ds['oauth_client_id'])) Connections::addSecrets($c, ['oauth_client_id' => $ds['oauth_client_id'], 'oauth_client_secret' => $ds['oauth_client_secret'] ?? '']);
        }
        return Connections::row((int) $c->id);
    }

    public static function start(string $redirect, string $state): string
    {
        $c = self::ensureConn(); $s = Connections::secrets($c);
        if (empty($s['oauth_client_id'])) throw new \InvalidArgumentException('The Google sign-in client is not set up yet (it is the same one as Google Drive).');
        return GmailReader::signInUrl($s['oauth_client_id'], $redirect, $state);
    }

    public static function back(string $code, string $redirect): string
    {
        $c = self::ensureConn(); $ad = Connections::adapter($c); $t = $ad->exchange($code, $redirect);
        Connections::addSecrets($c, $t);
        $who = ''; try { $who = Connections::adapter(Connections::row((int) $c->id))->whoAmI(); } catch (\Throwable $e) {}
        $cfg = json_decode((string) DB::table('api_connections')->where('id', $c->id)->value('settings_json'), true) ?: [];
        DB::table('api_connections')->where('id', $c->id)->update(['status' => 'CONNECTED', 'last_error' => null, 'connected_at' => now(), 'settings_json' => json_encode(['mailbox' => $who, 'signed_in_at' => now()->format('Y-m-d H:i')] + $cfg)]);
        Audit::log('api_connections', (int) $c->id, 'UPDATE', ['mail_signin' => 'signed in, read only (kept in the vault)'], 'Company mailbox connected (read only)', (int) $c->fk_id_ent);
        return $who;
    }

    // ---------------- reading the mailbox ----------------
    public static ?object $adapter = null;      // tests

    /** Read new mail (every 15 minutes). First run: the last 3 days; then from the newest email read, one day of overlap (the provider id keeps it once). */
    public static function pull(int $max = 300): array
    {
        $c = self::conn(); $ent = (int) ($c->fk_id_ent ?? 1) ?: 1;
        if (! self::$adapter && (! $c || empty(Connections::secrets($c)['refresh_token']))) return ['read' => 0, 'new' => 0, 'why' => 'The company mailbox is not connected yet.'];
        if (Choices::get('MAIL_INTAKE', $ent) === 'OFF') return ['read' => 0, 'new' => 0, 'why' => 'Switched off (Settings › Choices › MAIL_INTAKE).'];
        $ad = self::$adapter ?? Connections::adapter($c);
        $last = DB::table('mail_messages')->where('fk_id_ent', $ent)->max('received_at');
        $q = ($last ? 'after:' . (strtotime((string) $last) - 86400) : 'newer_than:3d') . ' -in:chats -in:sent -in:drafts';
        $new = 0; $read = 0; $err = null;
        try {
            foreach ($ad->ids($q, $max) as $id) {      // oldest first (ids() turns the list) – a run that stops half way carries on from there next time
                if (DB::table('mail_messages')->where('fk_id_ent', $ent)->where('provider_id', $id)->exists()) continue;
                $m = $ad->message($id); $read++;
                self::ingest($ent, $m, $ad); $new++;
                if (! self::$adapter) usleep(200000);      // gentle: about 5 emails a second keeps under Google's per-minute limit
            }
        } catch (\Throwable $e) {
            if (preg_match('/quota|rate ?limit|429|too many/i', $e->getMessage())) $busy = true;      // Google's per-minute limit: not a broken connection – the next run (15 minutes) goes on
            else { $err = mb_substr($e->getMessage(), 0, 250); report($e); }
        }
        finally { if ($c && ! self::$adapter) Connections::keepRenewed($c, $ad); }
        if ($c) { $cfg = json_decode((string) DB::table('api_connections')->where('id', $c->id)->value('settings_json'), true) ?: [];
            DB::table('api_connections')->where('id', $c->id)->update(['last_error' => $err, 'settings_json' => json_encode(['last_pull' => now()->format('Y-m-d H:i')] + $cfg)]); }
        if ($new) self::retryProof($ent);
        return ['read' => $read, 'new' => $new, 'why' => $err ?? (isset($busy) ? 'Google asked to slow down – the rest comes in the next run.' : null)];
    }

    // ---------------- one email ----------------
    private static function addr(string $h): array
    {
        $name = null; $a = trim($h);
        if (preg_match('/^\s*"?([^"<]*)"?\s*<([^>]+)>/', $h, $m)) { $name = trim($m[1]) ?: null; $a = trim($m[2]); }
        $a = mb_strtolower($a); return [$a, $name, substr(strrchr($a, '@') ?: '@', 1)];
    }

    private static function domainIs(string $domain, string $rule): bool { $rule = mb_strtolower(trim($rule)); return $rule === '*' || $domain === $rule || str_ends_with($domain, '.' . $rule); }

    /** The rules that fit this sender (most specific first). */
    private static function rulesFor(int $ent, string $addr, string $domain): \Illuminate\Support\Collection
    {
        return DB::table('mail_rules')->where('fk_id_ent', $ent)->where('f_active', 1)->orderBy('sort')->orderBy('id')->get()->filter(fn ($r) => mb_strtolower($r->match_from) === $addr || self::domainIs($domain, $r->match_from))->values();
    }

    /** Money in the text: [amount, currency] of the first clear amount. */
    public static function money(string $t): array
    {
        $cur = ['£' => 'GBP', '€' => 'EUR', '$' => 'USD', 'GBP' => 'GBP', 'EUR' => 'EUR', 'USD' => 'USD', 'PKR' => 'PKR', 'Rs' => 'PKR'];
        if (preg_match('/(£|€|\$|GBP|EUR|USD|PKR|Rs\.?)\s?(-?[0-9]{1,3}(?:,[0-9]{3})*(?:\.[0-9]{1,2})?|-?[0-9]+(?:\.[0-9]{1,2})?)/u', $t, $m))
            return [round((float) str_replace(',', '', $m[2]), 2), $cur[rtrim($m[1], '.')] ?? null];
        if (preg_match('/(-?[0-9]{1,3}(?:,[0-9]{3})*(?:\.[0-9]{2})|-?[0-9]+\.[0-9]{2})\s?(GBP|EUR|USD|PKR)\b/u', $t, $m)) return [round((float) str_replace(',', '', $m[1]), 2), $m[2]];
        return [null, null];
    }

    /** An order / reference number in the text. */
    public static function ref(string $t): ?string
    {
        foreach (['/\b\d{2}-\d{5}-\d{5}\b/', '/\b\d{3}-\d{7}-\d{7}\b/', '/\b(?:order|case|claim|refund|transaction|reference|ref)(?:\s+(?:no\.?|number|id|#))?[:#\s]+([A-Z0-9][A-Z0-9-]{5,40})/i'] as $re)
            if (preg_match($re, $t, $m)) return mb_substr($m[1] ?? $m[0], 0, 80);
        return null;
    }

    /** Whose shop: the mailbox address it was sent to, a learned sender, an order number, or a store name written in the email. */
    private static function shopOf(int $ent, string $to, string $text, ?string $ref, $rules): array
    {
        foreach ($rules as $r) if ($r->fk_id_branch) return [(int) $r->fk_id_branch, null, 'sender learned'];
        if ($ref && ($s = DB::table('t_sales')->where('fk_id_ent', $ent)->where('order_no', $ref)->first(['id', 'fk_id_branch']))) return [(int) $s->fk_id_branch, (int) $s->id, 'order ' . $ref];
        if (Schema::hasTable('mo_acct_register')) {
            foreach (array_filter(array_map('trim', explode(',', mb_strtolower($to)))) as $t) { [$a] = self::addr($t);
                if ($a && ($b = DB::table('mo_acct_register')->where('fk_id_ent', $ent)->whereRaw('LOWER(login_email) = ?', [$a])->whereNotNull('fk_id_branch')->value('fk_id_branch'))) return [(int) $b, null, 'sent to ' . $a]; }
            $hits = [];
            foreach (DB::table('mo_acct_register')->where('fk_id_ent', $ent)->whereNotNull('fk_id_branch')->where('status', '<>', 'MERGED')->get(['fk_id_branch', 'store_name']) as $r) {
                $n = trim((string) $r->store_name); if (mb_strlen($n) >= 5 && mb_stripos($text, $n) !== false) $hits[(int) $r->fk_id_branch] = $n;
            }
            if (count($hits) === 1) return [array_key_first($hits), null, 'store ' . reset($hits)];
        }
        return [null, null, null];
    }

    /**
     * One email in the shape GmailReader::message gives. Returns the row id. Never booked as money; only sorted, linked and turned into tasks.
     */
    public static function ingest(int $ent, array $m, ?object $ad = null): int
    {
        $h = $m['headers'] ?? []; [$from, $fromName, $domain] = self::addr((string) ($h['from'] ?? '')); $to = (string) ($h['to'] ?? ''); $subject = trim((string) ($h['subject'] ?? ''));
        $text = (string) ($m['text'] ?? ''); $head = $subject . "\n" . mb_substr($text, 0, 1500); $labels = $m['labels'] ?? [];
        $rules = self::rulesFor($ent, $from, $domain); $known = $rules->isNotEmpty();
        $platform = $rules->first()->platform ?? null; $trustedSender = $known && (int) $rules->first()->f_trusted === 1;
        // trust: what the receiving server wrote (SPF / DKIM / DMARC) – never what the sender says
        $auth = mb_strtolower((string) ($h['authentication-results'] ?? '')); $trust = 'UNKNOWN';
        if (preg_match('/dmarc=fail|spf=fail|dkim=fail/', $auth)) $trust = 'FAIL'; elseif (preg_match('/dmarc=pass/', $auth) || (str_contains($auth, 'spf=pass') && str_contains($auth, 'dkim=pass'))) $trust = 'PASS';
        $why = [];
        foreach (['ebay', 'amazon', 'paypal', 'wise', 'etsy', 'tiktok', 'hsbc', 'barclays', 'payoneer'] as $brand)      // a look-alike sender: the brand in the domain, but not one of the known domains
            if (! $known && str_contains($domain, $brand)) { $trust = 'FAIL'; $why[] = "looks like $brand but is not one of its addresses ($domain)"; break; }
        // kind
        $kind = null;
        foreach ($rules as $r) if ($r->match_subject && preg_match('/' . str_replace('/', '\/', $r->match_subject) . '/i', $head)) { $kind = $r->kind; $platform = $r->platform ?: $platform; break; }
        if (! $kind && $known) $kind = $rules->first(fn ($r) => ! $r->match_subject)->kind ?? null;      // a rule without words: what the sender's emails are (a final kind, or a group to sort by words)
        if ($kind === 'JUNK') { /* the owner said: this sender is junk */ }
        elseif (preg_match(self::WORDS['SECURITY'], $head)) $kind = 'SECURITY';
        elseif (! $kind || in_array($kind, ['MARKETPLACE', 'SUPPLIER', 'CARRIER', 'BANK'], true)) {
            $base = $kind;
            foreach (['ACCOUNT_WARNING', 'CASE', 'INVOICE'] as $k) if (preg_match(self::WORDS[$k], $head)) { $kind = $k; break; }
            if (in_array($kind, [null, 'MARKETPLACE', 'SUPPLIER', 'CARRIER', 'BANK'], true)) {
                if (! empty($m['files']) && preg_match(self::WORDS['REPORT'], $head) && collect($m['files'])->contains(fn ($f) => preg_match('/\.(csv|xlsx?|txt)$/i', (string) $f['name']))) $kind = 'REPORT_FILE';
                elseif ($base === 'BANK' && preg_match(self::WORDS['MONEY_IN'], $head)) $kind = 'MONEY_IN';
                elseif ($base === 'BANK' && preg_match(self::WORDS['MONEY_OUT'], $head)) $kind = 'MONEY_OUT';
                elseif (in_array($base, ['MARKETPLACE', 'BANK'], true) && preg_match(self::WORDS['PAYOUT'], $head)) $kind = 'PAYOUT';
                elseif (preg_match(self::WORDS['OFFER'], $head)) $kind = 'OFFER';
                else $kind = $known ? 'NOTE' : 'OTHER';
            }
        }
        $promo = ! empty($h['list-unsubscribe']) || array_intersect($labels, ['CATEGORY_PROMOTIONS', 'CATEGORY_SOCIAL', 'SPAM']);
        if ($promo && in_array($kind, ['OTHER', 'NOTE', 'OFFER'], true)) $kind = $known && preg_match(self::WORDS['OFFER'], $head) ? 'OFFER' : 'JUNK';
        if (in_array('SPAM', $labels, true) && ! in_array($kind, ['ACCOUNT_WARNING', 'CASE'], true)) $kind = 'JUNK';
        // what it says
        [$amount, $cur] = in_array($kind, ['PAYOUT', 'MONEY_IN', 'MONEY_OUT', 'INVOICE', 'CASE'], true) ? self::money($head . "\n" . mb_substr($text, 0, 4000)) : [null, null];
        $ref = self::ref($head . "\n" . mb_substr($text, 0, 4000));
        [$shop, $sale, $shopWhy] = self::shopOf($ent, $to, $subject . "\n" . mb_substr($text, 0, 4000), $ref, $rules);
        $conf = 40 + ($trust === 'PASS' ? 25 : 0) + ($trustedSender ? 15 : 0) + ($amount !== null ? 10 : 0) + ($shop ? 10 : 0); if ($trust === 'FAIL') $conf = min($conf, 20);
        // a duplicate: the same sender, subject (numbers kept) and amount within the days of MAIL_DUP_DAYS
        $fp = sha1($domain . '|' . preg_replace('/\s+/', ' ', mb_strtolower(preg_replace('/^(re|fw|fwd):\s*/i', '', $subject))) . '|' . $amount . '|' . $ref);
        $dupDays = (int) (Choices::get('MAIL_DUP_DAYS', $ent) ?: 3); $when = $m['date'] ?? now()->toDateTimeString();
        $dup = DB::table('mail_messages')->where('fk_id_ent', $ent)->where('fingerprint', $fp)->whereNull('dup_of')->where('received_at', '>=', date('Y-m-d H:i:s', strtotime($when . " -$dupDays day")))->orderBy('id')->first();
        $status = $dup ? 'DUP' : match ($kind) { 'JUNK' => 'JUNK', 'OFFER' => 'OFFER', 'SECURITY', 'NOTE', 'OTHER', 'REPORT_FILE' => 'NOTE', default => 'NEW' };
        $row = ['fk_id_ent' => $ent, 'mailbox' => mb_substr($to, 0, 190), 'provider_id' => mb_substr((string) $m['id'], 0, 64), 'thread_id' => mb_substr((string) ($m['thread'] ?? ''), 0, 64) ?: null,
            'from_addr' => mb_substr($from, 0, 190), 'from_name' => $fromName ? mb_substr($fromName, 0, 120) : null, 'from_domain' => mb_substr($domain, 0, 120), 'to_addr' => mb_substr($to, 0, 190),
            'subject' => $kind === 'SECURITY' ? 'Security message from ' . ($platform ?: $domain) : mb_substr($subject, 0, 250),      // a code or a password link is never kept
            'received_at' => $when, 'snippet' => $kind === 'SECURITY' || $kind === 'JUNK' ? null : mb_substr(trim(preg_replace('/\s+/', ' ', $text)), 0, 600),
            'kind' => $kind, 'platform' => $platform, 'trust' => $trust, 'status' => $status, 'dup_of' => $dup->id ?? null, 'fk_id_branch' => $shop, 'fk_id_sale' => $sale,
            'amount' => $amount, 'currency' => $cur, 'ref' => $ref, 'confidence' => $conf, 'fingerprint' => $fp,
            'files_json' => ! empty($m['files']) ? json_encode(array_map(fn ($f) => ['name' => $f['name'], 'mime' => $f['mime'] ?? '', 'size' => $f['size'] ?? 0], $m['files'])) : null,
            'why' => mb_substr(implode('; ', array_filter(array_merge($why, [$shopWhy ? 'shop by ' . $shopWhy : null]))), 0, 250) ?: null, 'created_at' => now(), 'updated_at' => now()];
        $id = (int) DB::table('mail_messages')->insertGetId($row);
        if ($dup) { DB::table('mail_messages')->where('id', $dup->id)->increment('dup_count'); return $id; }
        if ($kind === 'REPORT_FILE' && $ad && ! empty($m['files'])) self::keepFiles($ent, $id, $m, $ad, $shop);
        if ($trust !== 'FAIL') self::route($ent, $id);
        return $id;
    }

    /** Report files: kept with the email (never public); a money file of a known shop is loaded at once through the normal reader (same checks as an upload). */
    private static function keepFiles(int $ent, int $id, array $m, object $ad, ?int $shop): void
    {
        $dir = storage_path('app/mail/' . $id); @mkdir($dir, 0770, true); $kept = []; $loaded = null;
        foreach ($m['files'] as $f) {
            if (! preg_match('/\.(csv|xlsx?|txt|pdf)$/i', (string) $f['name']) || (int) ($f['size'] ?? 0) > 20 * 1024 * 1024) continue;
            $path = $dir . '/' . preg_replace('/[^A-Za-z0-9._ -]/', '_', (string) $f['name']);
            try { file_put_contents($path, $ad->attachment((string) $m['id'], (string) $f['att'])); $kept[] = basename($path); } catch (\Throwable $e) { continue; }
            if ($shop && ! $loaded && preg_match('/\.(csv|xlsx?)$/i', $path)) {
                try { $r = MarketplaceFiles::import($ent, $shop, $path, basename($path), ['source' => 'MAIL']); $loaded = $r['message'] ?? 'loaded'; } catch (\Throwable $e) { $loaded = null; }
            }
        }
        DB::table('mail_messages')->where('id', $id)->update(['status' => $loaded ? 'LINKED' : 'NOTE', 'link_table' => $loaded ? 'mo_settlements' : null, 'why' => mb_substr(trim(($loaded ? 'Loaded into Money: ' . $loaded : ($kept ? count($kept) . ' file(s) kept – load them on the Mail screen' : 'files could not be read'))), 0, 250)]);
    }

    /** Where an email goes. Money: its bank line (else it waits). Warning / case / bill: a task with a due date. */
    public static function route(int $ent, int $id): void
    {
        $r = DB::table('mail_messages')->where('id', $id)->first(); if (! $r || in_array($r->status, ['DUP', 'JUNK', 'DONE'], true)) return;
        if (in_array($r->kind, ['PAYOUT', 'MONEY_IN', 'MONEY_OUT'], true)) { self::matchMoney($ent, $r); return; }
        if (in_array($r->kind, ['ACCOUNT_WARNING', 'CASE', 'INVOICE'], true)) {
            $days = (int) (Choices::get($r->kind === 'ACCOUNT_WARNING' ? 'MAIL_WARNING_DAYS' : 'MAIL_CASE_DAYS', $ent) ?: ($r->kind === 'ACCOUNT_WARNING' ? 1 : 2));
            $who = $r->fk_id_branch ? (DB::table('t_branches')->where('id', $r->fk_id_branch)->value('shop_name') ?: 'shop') : ($r->platform ?: $r->from_domain);
            $title = (self::KINDS[$r->kind] ?? $r->kind) . ' – ' . $who . ': ' . mb_strimwidth((string) $r->subject, 0, 120, '…');
            $task = TaskEngine::open($r->kind === 'INVOICE' ? 'MAIL_MONEY' : 'MAIL_ACTION', [$id], $title, ['ent' => $ent, 'shop' => $r->fk_id_branch, 'module' => 'mail_messages', 'record_id' => $id,
                'amount' => $r->amount, 'fix_url' => '#/mail?open=' . $id, 'description' => 'From ' . $r->from_addr . ' on ' . substr((string) $r->received_at, 0, 16) . ($r->ref ? ' · ref ' . $r->ref : '') . "\n" . mb_substr((string) $r->snippet, 0, 400)]);
            if ($task) DB::table('tasks')->where('id', $task)->update(['due_at' => date('Y-m-d', strtotime(substr((string) $r->received_at, 0, 10) . " +$days day"))]);
            DB::table('mail_messages')->where('id', $id)->update(['status' => 'TASK', 'task_id' => $task, 'due_at' => date('Y-m-d', strtotime(substr((string) $r->received_at, 0, 10) . " +$days day")), 'updated_at' => now()]);
        }
    }

    /** Money in an email meets its bank line: the same amount (±0.01) within 3 days, not matched to another email. */
    private static function matchMoney(int $ent, object $r): void
    {
        if ($r->amount === null) { DB::table('mail_messages')->where('id', $r->id)->update(['status' => 'NEW', 'why' => 'No amount could be read', 'updated_at' => now()]); return; }
        $sign = $r->kind === 'MONEY_OUT' ? -1 : 1; $amt = $sign * abs((float) $r->amount); $d = substr((string) $r->received_at, 0, 10);
        $used = DB::table('mail_messages')->where('fk_id_ent', $ent)->where('link_table', 'fin_bank_transactions')->pluck('link_id');
        $b = DB::table('fin_bank_transactions')->where('company_id', $ent)->whereBetween('amount', [$amt - 0.01, $amt + 0.01])->whereBetween('txn_date', [date('Y-m-d', strtotime("$d -3 day")), date('Y-m-d', strtotime("$d +5 day"))])
            ->when($r->currency, fn ($q) => $q->where(fn ($w) => $w->where('currency', $r->currency)->orWhereNull('currency')))->whereNotIn('id', $used->all() ?: [0])->orderByRaw('ABS(DATEDIFF(txn_date, ?))', [$d])->first(['id', 'txn_date']);
        if ($b) DB::table('mail_messages')->where('id', $r->id)->update(['status' => 'LINKED', 'link_table' => 'fin_bank_transactions', 'link_id' => $b->id, 'why' => 'Bank line of ' . $b->txn_date, 'updated_at' => now()]);
        else DB::table('mail_messages')->where('id', $r->id)->update(['status' => 'WAIT', 'why' => 'No bank line yet with this amount – it is checked again when bank lines come in', 'updated_at' => now()]);
    }

    /** Money still waiting: matched again; after MAIL_PROOF_DAYS (5) without its bank line → a finance task. Runs after each pull and every night. */
    public static function retryProof(int $ent): int
    {
        $days = (int) (Choices::get('MAIL_PROOF_DAYS', $ent) ?: 5); $n = 0;
        foreach (DB::table('mail_messages')->where('fk_id_ent', $ent)->where('status', 'WAIT')->get() as $r) {
            self::matchMoney($ent, $r);
            if (DB::table('mail_messages')->where('id', $r->id)->value('status') === 'LINKED') { $n++; if ($r->task_id) TaskEngine::close('MAIL_MONEY', [$r->id], 'Bank line found'); continue; }
            if (strtotime((string) $r->received_at) < strtotime("-$days day") && ! $r->task_id) {
                $t = TaskEngine::open('MAIL_MONEY', [$r->id], (self::KINDS[$r->kind] ?? 'Money') . ' of ' . ($r->currency ?? '') . ' ' . number_format((float) $r->amount, 2) . ' (' . ($r->platform ?: $r->from_domain) . ') – no bank line after ' . $days . ' days',
                    ['ent' => $ent, 'shop' => $r->fk_id_branch, 'module' => 'mail_messages', 'record_id' => $r->id, 'amount' => $r->amount, 'fix_url' => '#/mail?open=' . $r->id]);
                DB::table('mail_messages')->where('id', $r->id)->update(['task_id' => $t]);
            }
        }
        return $n;
    }

    // ---------------- the screen ----------------
    public static function page(?object $u, array $f): array
    {
        $ent = (int) Context::ent(); $tab = (string) ($f['tab'] ?? 'important');
        $q = Perm::mine(DB::table('mail_messages as m'), 'm.fk_id_branch')->leftJoin('t_branches as b', 'b.id', '=', 'm.fk_id_branch')->where('m.fk_id_ent', $ent);
        $base = clone $q;
        match ($tab) {
            'important' => $q->where(fn ($o) => $o->where(fn ($w) => $w->whereIn('m.status', ['TASK', 'WAIT', 'NEW'])->whereIn('m.kind', ['ACCOUNT_WARNING', 'CASE', 'INVOICE', 'PAYOUT', 'MONEY_IN', 'MONEY_OUT']))
                ->orWhere(fn ($w) => $w->where('m.trust', 'FAIL')->whereNotIn('m.status', ['DONE', 'JUNK']))),
            'money' => $q->whereIn('m.kind', ['PAYOUT', 'MONEY_IN', 'MONEY_OUT', 'INVOICE']),
            'offers' => $q->where('m.status', 'OFFER'),
            'files' => $q->where('m.kind', 'REPORT_FILE'),
            'junk' => $q->whereIn('m.status', ['JUNK', 'DUP']),
            'done' => $q->where('m.status', 'DONE'),
            default => $q->whereNotIn('m.status', ['JUNK', 'DUP']),
        };
        foreach (['kind' => 'm.kind', 'status' => 'm.status', 'shop' => 'm.fk_id_branch', 'platform' => 'm.platform', 'trust' => 'm.trust'] as $k => $col) if (($f[$k] ?? '') !== '') $q->where($col, $f[$k]);
        if (($s = trim((string) ($f['q'] ?? ''))) !== '') $q->where(fn ($w) => $w->where('m.subject', 'like', "%$s%")->orWhere('m.from_addr', 'like', "%$s%")->orWhere('m.ref', 'like', "%$s%"));
        $rows = $q->orderByDesc('m.received_at')->limit(300)->get(['m.*', 'b.shop_name', 'b.shop_no'])->map(function ($r) {
            $age = (int) floor((time() - strtotime((string) $r->received_at)) / 86400);
            $late = $r->due_at && in_array($r->status, ['TASK', 'WAIT', 'NEW'], true) ? ($r->due_at < date('Y-m-d') ? 'red' : ($r->due_at === date('Y-m-d') ? 'amber' : null)) : null;
            return ['id' => (int) $r->id, 'when' => substr((string) $r->received_at, 0, 16), 'age' => $age, 'late' => $late, 'from' => $r->from_name ?: $r->from_addr, 'from_addr' => $r->from_addr, 'subject' => $r->subject,
                'kind' => $r->kind, 'kind_label' => self::KINDS[$r->kind] ?? $r->kind, 'status' => $r->status, 'status_label' => self::STATUSES[$r->status] ?? $r->status, 'platform' => $r->platform, 'trust' => $r->trust,
                'shop' => $r->fk_id_branch ? trim($r->shop_no . ' ' . $r->shop_name) : null, 'shop_id' => $r->fk_id_branch ? (int) $r->fk_id_branch : null, 'amount' => $r->amount !== null ? (float) $r->amount : null, 'currency' => $r->currency,
                'ref' => $r->ref, 'snippet' => $r->snippet, 'why' => $r->why, 'task' => $r->task_id ? (int) $r->task_id : null, 'due' => $r->due_at, 'dups' => (int) $r->dup_count, 'confidence' => (int) $r->confidence,
                'files' => json_decode((string) $r->files_json, true) ?: [], 'link' => $r->link_table === 'fin_bank_transactions' ? '#/bank' : ($r->fk_id_sale ? '#/rec/sale_line/' . $r->fk_id_sale : null)];
        })->all();
        $cnt = fn ($fn) => $fn(clone $base)->count();
        return ['tab' => $tab, 'rows' => $rows, 'state' => self::state(),
            'counts' => ['important' => $cnt(fn ($x) => $x->whereIn('m.status', ['TASK', 'WAIT', 'NEW'])->whereIn('m.kind', ['ACCOUNT_WARNING', 'CASE', 'INVOICE', 'PAYOUT', 'MONEY_IN', 'MONEY_OUT'])),
                'money' => $cnt(fn ($x) => $x->whereIn('m.kind', ['PAYOUT', 'MONEY_IN', 'MONEY_OUT', 'INVOICE'])), 'offers' => $cnt(fn ($x) => $x->where('m.status', 'OFFER')),
                'files' => $cnt(fn ($x) => $x->where('m.kind', 'REPORT_FILE')), 'junk' => $cnt(fn ($x) => $x->whereIn('m.status', ['JUNK', 'DUP'])), 'done' => $cnt(fn ($x) => $x->where('m.status', 'DONE')),
                'suspicious' => $cnt(fn ($x) => $x->where('m.trust', 'FAIL')->whereNotIn('m.status', ['DONE', 'JUNK']))],
            'options' => ['kinds' => self::KINDS, 'statuses' => self::STATUSES, 'shops' => Perm::mine(DB::table('t_branches'), 'id')->where('fk_id_ent', $ent)->where('f_active', 1)->orderBy('shop_no')->get(['id', DB::raw("TRIM(CONCAT_WS(' ', shop_no, shop_name)) as name")]),
                'platforms' => DB::table('mail_rules')->where('fk_id_ent', $ent)->whereNotNull('platform')->distinct()->orderBy('platform')->pluck('platform')],
            'rules' => in_array((string) ($u->role_code ?? ''), ['OWNER', 'MANAGER'], true) ? DB::table('mail_rules')->where('fk_id_ent', $ent)->orderBy('sort')->orderBy('id')->get() : []];
    }

    private static function mine(int $id): object
    {
        $r = DB::table('mail_messages')->where('id', $id)->where('fk_id_ent', (int) Context::ent())->first() ?? throw new \InvalidArgumentException('Email not found.');
        if ($r->fk_id_branch && ! in_array((int) $r->fk_id_branch, Perm::shops(\Illuminate\Support\Facades\Auth::user()) ?? [(int) $r->fk_id_branch], true)) throw new \InvalidArgumentException('This email belongs to a shop you do not see.');
        return $r;
    }

    /** Done (with a note), or back to open. Closes / reopens its task. */
    public static function done(int $id, bool $done, string $note = ''): array
    {
        $r = self::mine($id);
        DB::table('mail_messages')->where('id', $id)->update(['status' => $done ? 'DONE' : ($r->task_id ? 'TASK' : 'NEW'), 'why' => mb_substr(trim(($done ? 'Done' : 'Opened again') . ($note !== '' ? ': ' . $note : '')), 0, 250), 'updated_at' => now()]);
        if ($r->task_id && $done) foreach (['MAIL_ACTION', 'MAIL_MONEY'] as $c) TaskEngine::close($c, [$id], $note !== '' ? $note : 'Done on the Mail screen');
        Audit::log('mail_messages', $id, 'UPDATE', ['status' => [$r->status, $done ? 'DONE' : 'OPEN']], $note, (int) $r->fk_id_ent);
        return ['message' => $done ? 'Marked done.' : 'Opened again.'];
    }

    /** Whose shop it is; "remember" teaches the sender → the next emails of that sender find the shop by themselves. */
    public static function link(int $id, ?int $shop, bool $remember): array
    {
        $r = self::mine($id);
        if ($shop && ! DB::table('t_branches')->where('id', $shop)->where('fk_id_ent', $r->fk_id_ent)->exists()) throw new \InvalidArgumentException('Shop not found.');
        DB::table('mail_messages')->where('id', $id)->update(['fk_id_branch' => $shop, 'updated_at' => now()]);
        if ($remember && $shop && $r->from_addr) {
            $ex = DB::table('mail_rules')->where('fk_id_ent', $r->fk_id_ent)->where('match_from', $r->from_addr)->first();
            if ($ex) DB::table('mail_rules')->where('id', $ex->id)->update(['fk_id_branch' => $shop]);
            else DB::table('mail_rules')->insert(['fk_id_ent' => $r->fk_id_ent, 'match_from' => $r->from_addr, 'kind' => 'NOTE', 'platform' => $r->platform, 'f_trusted' => $r->trust === 'PASS' ? 1 : 0, 'f_active' => 1, 'sort' => 5, 'fk_id_branch' => $shop, 'note' => 'learned from email #' . $id, 'created_at' => now()]);
        }
        if ($r->task_id && $shop) DB::table('tasks')->where('id', $r->task_id)->update(['last_update_at' => now()]);
        return ['message' => $shop ? 'Linked to the shop' . ($remember ? ' – this sender is remembered.' : '.') : 'Shop removed.'];
    }

    /** Junk or not junk; "remember" makes it a rule for the sender. */
    public static function junk(int $id, bool $junk, bool $remember): array
    {
        $r = self::mine($id);
        DB::table('mail_messages')->where('id', $id)->update(['status' => $junk ? 'JUNK' : 'NEW', 'kind' => $junk ? 'JUNK' : ($r->kind === 'JUNK' ? 'NOTE' : $r->kind), 'updated_at' => now()]);
        if ($remember && $r->from_addr) DB::table('mail_rules')->updateOrInsert(['fk_id_ent' => $r->fk_id_ent, 'match_from' => $r->from_addr, 'match_subject' => null], ['kind' => $junk ? 'JUNK' : 'NOTE', 'platform' => $r->platform, 'f_trusted' => 0, 'f_active' => 1, 'sort' => 5, 'note' => 'learned from email #' . $id, 'created_at' => now()]);
        if (! $junk) self::route((int) $r->fk_id_ent, $id);
        return ['message' => $junk ? 'Moved to junk' . ($remember ? ' – this sender stays junk.' : '.') : 'Back in the list.'];
    }

    /** A sender rule (Owner / Manager): add, change or switch off. */
    public static function saveRule(?object $u, array $d, ?int $id = null): array
    {
        if (! in_array((string) ($u->role_code ?? ''), ['OWNER', 'MANAGER'], true)) throw new \InvalidArgumentException('Only the Owner or a manager changes the mail rules.');
        $from = mb_strtolower(trim((string) ($d['match_from'] ?? ''))); $kind = (string) ($d['kind'] ?? '');
        if ($from === '' || mb_strlen($from) > 190) throw new \InvalidArgumentException('Give the sender (a domain like ebay.co.uk, or an address).');
        if (! isset(self::KINDS[$kind]) && ! in_array($kind, ['MARKETPLACE', 'SUPPLIER', 'CARRIER', 'BANK'], true)) throw new \InvalidArgumentException('Choose what these emails are.');
        if (($s = trim((string) ($d['match_subject'] ?? ''))) !== '' && @preg_match('/' . str_replace('/', '\/', $s) . '/i', '') === false) throw new \InvalidArgumentException('The words are not readable – separate them with | (for example: payout|paid out).');
        $row = ['match_from' => $from, 'match_subject' => $s !== '' ? mb_substr($s, 0, 250) : null, 'kind' => $kind, 'platform' => ($p = trim((string) ($d['platform'] ?? ''))) !== '' ? mb_substr($p, 0, 30) : null,
            'f_trusted' => (int) ! empty($d['f_trusted']), 'f_active' => array_key_exists('f_active', $d) ? (int) ! empty($d['f_active']) : 1, 'sort' => (int) ($d['sort'] ?? 50)];
        if ($id) DB::table('mail_rules')->where('id', $id)->where('fk_id_ent', (int) Context::ent())->update($row); else $id = (int) DB::table('mail_rules')->insertGetId($row + ['fk_id_ent' => (int) Context::ent(), 'created_at' => now()]);
        Audit::log('mail_rules', $id, 'UPDATE', $row, 'Mail rule', (int) Context::ent());
        return ['message' => 'Rule saved – it is used for the next emails.', 'id' => $id];
    }

    // ---------------- Today and alarms ----------------
    public static function todayLines(object $u, int $ent): array
    {
        if (! Schema::hasTable('mail_messages')) return [];
        $out = []; $role = (string) ($u->role_code ?? ''); $shops = Perm::shops($u);
        $q = DB::table('mail_messages')->where('fk_id_ent', $ent)->whereIn('status', ['TASK', 'WAIT', 'NEW'])->whereIn('kind', ['ACCOUNT_WARNING', 'CASE', 'INVOICE'])
            ->when($shops !== null, fn ($w) => $w->whereIn('fk_id_branch', $shops ?: [0]))->orderBy('due_at')->limit(6)->get();
        foreach ($q as $r) {
            $late = $r->due_at && $r->due_at < date('Y-m-d');
            $out[] = Today::line('mail', 'check', ($late ? 'Late – ' : '') . (self::KINDS[$r->kind] ?? 'Email') . ': ' . mb_strimwidth((string) $r->subject, 0, 110, '…'),
                'From ' . ($r->platform ?: $r->from_domain) . ' · ' . (int) floor((time() - strtotime((string) $r->received_at)) / 86400) . ' day(s) old' . ($r->due_at ? ' · answer by ' . $r->due_at : ''), '#/mail?open=' . $r->id, 'Open', $r->due_at, $late ? 90 : 70);
        }
        if (in_array($role, ['OWNER', 'MANAGER', 'FINANCE'], true)) {
            $off = DB::table('mail_messages')->where('fk_id_ent', $ent)->where('status', 'OFFER')->where('received_at', '>=', now()->subDays(7))->count();
            if ($off) $out[] = Today::line('mail', 'next', "Worth a look: $off offer(s) by email this week", 'Marketplace promotions, fee discounts, supplier offers – not tasks.', '#/mail?tab=offers', 'Look', null, 15);
            $wait = DB::table('mail_messages')->where('fk_id_ent', $ent)->where('status', 'WAIT')->count();
            if ($wait) $out[] = Today::line('mail', 'check', "$wait money email(s) wait for their bank line", 'The email says money moved; the bank file does not show it yet.', '#/mail?tab=money', 'Look', null, 40);
        }
        return $out;
    }

    /** Alarm finder (Alarms code SUSPICIOUS_MAIL): a failed sender check or a look-alike sender, not yet done. */
    public static function suspicious(int $ent): array
    {
        if (! Schema::hasTable('mail_messages')) return [];
        return DB::table('mail_messages')->where('fk_id_ent', $ent)->where('trust', 'FAIL')->whereNotIn('status', ['DONE', 'JUNK'])->where('received_at', '>=', now()->subDays(30))->limit(200)->get()
            ->map(fn ($r) => ['key' => 'mail:' . $r->id, 'amount' => $r->amount !== null ? (float) $r->amount : null, 'title' => 'Suspicious email from ' . $r->from_addr . ': ' . mb_strimwidth((string) $r->subject, 0, 90, '…'),
                'detail' => ($r->why ?: 'The sender check (SPF / DKIM / DMARC) failed') . ' – do not click its links or pay from it; check on the real website.', 'link' => '#/mail?open=' . $r->id])->all();
    }
}
