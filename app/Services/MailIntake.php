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
    public static function conn(): ?object { return self::$cur ?? DB::table('api_connections')->where('adapter', 'GOOGLE_MAIL')->whereNotIn('status', ['OFF'])->orderBy('id')->first(); }
    /** owner 20-12 05:21: every connected mailbox (the company one, the one the bank writes to …) */
    public static function conns() { return DB::table('api_connections')->where('adapter', 'GOOGLE_MAIL')->whereNotIn('status', ['OFF'])->orderBy('id')->get(); }
    public static ?object $cur = null;      // the mailbox being read now

    public static function state(): array
    {
        $c = self::conn(); $s = $c ? Connections::secrets($c) : []; $cfg = $c ? (json_decode((string) $c->settings_json, true) ?: []) : [];
        $drive = DB::table('api_connections')->where('adapter', 'GOOGLE_DRIVE')->whereNotIn('status', ['OFF'])->first(); $ds = $drive ? Connections::secrets($drive) : [];
        $boxes = self::conns()->map(function ($x) { $xs = Connections::secrets($x); $xc = json_decode((string) $x->settings_json, true) ?: [];
            return ['id' => (int) $x->id, 'mailbox' => $xc['mailbox'] ?? null, 'connected' => ! empty($xs['refresh_token']), 'last_pull' => $xc['last_pull'] ?? null, 'last_error' => $x->last_error,
                'emails' => (int) DB::table('mail_messages')->where('conn_id', $x->id)->count()]; })->values()->all();
        return ['connected' => ! empty($s['refresh_token']), 'mailbox' => $cfg['mailbox'] ?? null, 'last_pull' => $cfg['last_pull'] ?? null, 'last_error' => $c->last_error ?? null, 'mailboxes' => $boxes,
            'signin_ready' => ! empty($s['oauth_client_id'] ?? $ds['oauth_client_id'] ?? null), 'on' => Choices::get('MAIL_INTAKE', Context::ent() ?: null) !== 'OFF'];
    }

    /** The connection row (made once; the sign-in client is the same as Google Drive's – copied, never typed). */
    private static function ensureConn(?int $id = null, bool $another = false): object
    {
        $c = $id ? DB::table('api_connections')->where('id', $id)->where('adapter', 'GOOGLE_MAIL')->first() : ($another ? null : self::conn());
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

    public static ?int $startedConn = null;      // the mailbox the sign-in is for (kept in the session by the controller)
    public static function start(string $redirect, string $state, bool $another = false): string
    {
        $c = self::ensureConn(null, $another); self::$startedConn = (int) $c->id; $s = Connections::secrets($c);
        if (empty($s['oauth_client_id'])) throw new \InvalidArgumentException('The Google sign-in client is not set up yet (it is the same one as Google Drive).');
        return GmailReader::signInUrl($s['oauth_client_id'], $redirect, $state);
    }

    public static function back(string $code, string $redirect, ?int $connId = null): string
    {
        $c = self::ensureConn($connId); $ad = Connections::adapter($c); $t = $ad->exchange($code, $redirect);
        Connections::addSecrets($c, $t);
        $who = ''; try { $who = Connections::adapter(Connections::row((int) $c->id))->whoAmI(); } catch (\Throwable $e) {}
        $cfg = json_decode((string) DB::table('api_connections')->where('id', $c->id)->value('settings_json'), true) ?: [];
        DB::table('api_connections')->where('id', $c->id)->update(['status' => 'CONNECTED', 'last_error' => null, 'connected_at' => now(), 'settings_json' => json_encode(['mailbox' => $who, 'signed_in_at' => now()->format('Y-m-d H:i')] + $cfg)]);
        Audit::log('api_connections', (int) $c->id, 'UPDATE', ['mail_signin' => 'signed in, read only (kept in the vault)'], 'Company mailbox connected (read only)', (int) $c->fk_id_ent);
        return $who;
    }

    // ---------------- reading the mailbox ----------------
    public static ?object $adapter = null;      // tests
    public static ?array $labelNames = null;      // id => name of the mailbox's own folders (read once per run)

    /** The owner's own Gmail folders of one email, by name (system labels like INBOX are left out). */
    public static function labelJson(array $ids): string
    {
        $n = self::$labelNames ?? []; return json_encode(array_values(array_filter(array_map(fn ($i) => $n[$i] ?? null, $ids))), JSON_UNESCAPED_UNICODE);
    }

    /** The Owner asks for older emails: the mailbox is read backwards from the oldest email kept, up to $days, 150 per run, until it is done. */
    public static function askHistory(object $u, int $days = 90): array
    {
        if (! SecretLock::realOwner($u)) throw new \InvalidArgumentException('Only the Owner.');
        $c = self::conn() ?? throw new \InvalidArgumentException('Connect the company mailbox first.');
        $days = max(7, min(365, $days)); $cfg = json_decode((string) $c->settings_json, true) ?: [];
        $cfg['history_until'] = now()->subDays($days)->format('Y-m-d'); $cfg['history_done'] = false;
        DB::table('api_connections')->where('id', $c->id)->update(['settings_json' => json_encode($cfg)]);
        return ['message' => "Older emails back to {$cfg['history_until']} are read a few hundred at a time with every run (every 15 minutes) – the folders fill by themselves."];
    }

    private static function historyStep(int $ent, object $ad, ?object $c): int
    {
        if (! $c) return 0; $cfg = json_decode((string) DB::table('api_connections')->where('id', $c->id)->value('settings_json'), true) ?: [];
        if (empty($cfg['history_until']) || ! empty($cfg['history_done'])) return 0;
        $oldest = (string) DB::table('mail_messages')->where('fk_id_ent', $ent)->when($c, fn ($q) => $q->where('conn_id', $c->id))->min('received_at');
        $before = $oldest ? strtotime($oldest) + 60 : time();
        $ids = $ad->ids('after:' . strtotime($cfg['history_until']) . ' before:' . $before . ' -in:chats -in:sent -in:drafts', 150); $n = 0;
        foreach ($ids as $id) {
            if (DB::table('mail_messages')->where('fk_id_ent', $ent)->where('provider_id', $id)->when($c, fn ($q) => $q->where('conn_id', $c->id))->exists()) continue;
            self::ingest($ent, $ad->message($id), $ad, true); $n++;
            if (! self::$adapter) usleep(200000);
        }
        if (! $n) { $cfg['history_done'] = true; DB::table('api_connections')->where('id', $c->id)->update(['settings_json' => json_encode($cfg)]); }
        return $n;
    }

    /** Whole texts older than MAIL_TEXT_KEEP_DAYS are let go (the start of the email, the sender, amount and links stay). Nightly. */
    public static function trimTexts(int $ent): int
    {
        if (! Schema::hasColumn('mail_messages', 'body_text')) return 0;
        $days = (int) (Choices::get('MAIL_TEXT_KEEP_DAYS', $ent) ?: 365);
        return DB::table('mail_messages')->where('fk_id_ent', $ent)->whereNotNull('body_text')->where('body_text', '<>', '')->where('received_at', '<', now()->subDays($days))->update(['body_text' => '']);
    }

    /** Emails read before folders and whole texts were kept get them, a few each run (gentle pace): the whole, clean text and the mailbox folders. */
    private static function labelBackfill(int $ent, object $ad): void
    {
        foreach (DB::table('mail_messages')->where('fk_id_ent', $ent)->where(fn ($w) => $w->whereNull('labels_json')->orWhere(fn ($b) => $b->whereNull('body_text')->whereNotIn('kind', ['SECURITY', 'JUNK'])))
            ->orderByDesc('received_at')->limit(60)->get(['id', 'provider_id', 'kind']) as $x) {
            try { $m = $ad->message((string) $x->provider_id); }
            catch (\Throwable $e) {      // live 19-12: an email deleted from the mailbox since (404) – keep what was read, go on with the next
                if (! preg_match('/404|not found/i', $e->getMessage())) throw $e;
                DB::table('mail_messages')->where('id', $x->id)->update(['labels_json' => DB::raw("COALESCE(labels_json, '[]')"), 'body_text' => DB::raw("COALESCE(body_text, snippet, '')")]); continue;
            }
            $keep = ! in_array($x->kind, ['SECURITY', 'JUNK'], true); $text = (string) ($m['text'] ?? '');
            DB::table('mail_messages')->where('id', $x->id)->update(['labels_json' => self::labelJson($m['labels'] ?? [])]
                + ($keep ? ['body_text' => mb_substr($text, 0, 60000), 'snippet' => mb_substr(trim(preg_replace('/\s+/', ' ', $text)), 0, 600)] : []));
            if (! self::$adapter) usleep(200000);
        }
    }

    /** Read new mail (every 15 minutes). First run: the last 3 days; then from the newest email read, one day of overlap (the provider id keeps it once). */
    public static function pull(int $max = 300): array
    {
        if (self::$adapter) return self::pullOne($max);      // tests
        $out = ['read' => 0, 'new' => 0, 'why' => null]; $whys = [];
        foreach (self::conns() as $box) {
            if (empty(Connections::secrets($box)['refresh_token'])) continue;
            self::$cur = $box; try { $r = self::pullOne($max); } finally { self::$cur = null; }
            $out['read'] += $r['read']; $out['new'] += $r['new']; if ($r['why']) $whys[] = (json_decode((string) $box->settings_json, true)['mailbox'] ?? 'mailbox') . ': ' . $r['why'];
        }
        if (! self::conns()->first(fn ($b) => ! empty(Connections::secrets($b)['refresh_token']))) return ['read' => 0, 'new' => 0, 'why' => 'The company mailbox is not connected yet.'];
        $out['why'] = $whys ? implode(' · ', $whys) : null; return $out;
    }

    private static function pullOne(int $max = 300): array
    {
        $c = self::conn(); $ent = (int) ($c->fk_id_ent ?? 1) ?: 1;
        if (! self::$adapter && (! $c || empty(Connections::secrets($c)['refresh_token']))) return ['read' => 0, 'new' => 0, 'why' => 'The company mailbox is not connected yet.'];
        if (Choices::get('MAIL_INTAKE', $ent) === 'OFF') return ['read' => 0, 'new' => 0, 'why' => 'Switched off (Settings › Choices › MAIL_INTAKE).'];
        $ad = self::$adapter ?? Connections::adapter($c);
        $last = DB::table('mail_messages')->where('fk_id_ent', $ent)->when(self::$cur, fn ($q) => $q->where('conn_id', self::$cur->id))->max('received_at');
        $q = ($last ? 'after:' . (strtotime((string) $last) - 86400) : 'newer_than:3d') . ' -in:chats -in:sent -in:drafts';
        $new = 0; $read = 0; $err = null;
        try {
            self::$labelNames = method_exists($ad, 'labelNames') ? $ad->labelNames() : [];      // the owner's own Gmail folders, by name
            foreach ($ad->ids($q, $max) as $id) {      // oldest first (ids() turns the list) – a run that stops half way carries on from there next time
                if (DB::table('mail_messages')->where('fk_id_ent', $ent)->where('provider_id', $id)->when(self::$cur, fn ($q) => $q->where('conn_id', self::$cur->id))->exists()) continue;
                $m = $ad->message($id); $read++;
                self::ingest($ent, $m, $ad); $new++;
                if (! self::$adapter) usleep(200000);      // gentle: about 5 emails a second keeps under Google's per-minute limit
            }
            self::labelBackfill($ent, $ad);
            $read += self::historyStep($ent, $ad, $c);      // Rule 0: older emails on request (90 days), a few hundred each run
            self::redoDups($ent);      // copies put aside before the text counted come back once their texts are read
        } catch (\Throwable $e) {
            if (preg_match('/quota|rate ?limit|429|too many|timed out|could not be reached|cURL error (6|7|28|35|52|56)/i', $e->getMessage())) $busy = true;      // Google's per-minute limit: not a broken connection – the next run (15 minutes) goes on
            else { $err = mb_substr($e->getMessage(), 0, 250); report($e); }
        }
        finally { if ($c && ! self::$adapter) Connections::keepRenewed($c, $ad); }
        if ($c) { $cfg = json_decode((string) DB::table('api_connections')->where('id', $c->id)->value('settings_json'), true) ?: [];
            DB::table('api_connections')->where('id', $c->id)->update(['last_error' => $err, 'settings_json' => json_encode(['last_pull' => now()->format('Y-m-d H:i')] + $cfg)]); }
        if ($new) self::retryProof($ent);
        return ['read' => $read, 'new' => $new, 'why' => $err ?? (isset($busy) ? 'Google was slow or busy – the rest comes in the next run.' : null)];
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
        $t = preg_replace('/(?:protected|covered|cover|insured|protection|compensation)[^£€$\n]{0,30}(?:up to|of|:)\s*[£€$]\s?[\d,.]+/iu', ' ', $t) ?? $t;      // the cover of a parcel is not the price (23-12)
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
     * Warning, case or bill – by the words of the subject; in the text only a sentence that really says it. Owner 24-12 (Today was full of "account warnings"): the small print of
     * every shop e-mail says "policy", "refund", "invoice" – that made a new order, an advert and a "Congratulations!" into an account warning.
     */
    public static function byWords(string $subject, string $text): ?string
    {
        $hard = '/suspend|restrict|deactivat|violation|below standard|(funds|payout|payment)s? (are |is )?on hold|hold on your|limited your|performance (notice|warning)/i';
        $body = '/\b(your|the) (\w+ ){0,3}(account|shop|store|listing|payout|funds)s?\b[^.!?\n]{0,60}\b(suspended|restricted|deactivated|limited|on hold|below standard|removed for)|\b(suspended|restricted|deactivated|limited|hold on)\b[^.!?\n]{0,40}\byour (\w+ ){0,3}(account|shop|store|listing|selling|payout|funds)/i';
        $glad = preg_match('/congratulations|\bwelcome\b|well done|has been approved|is now active/i', $subject);
        if (preg_match($hard, $subject) || preg_match('/speed up (the )?ship|late ship|ship(ment|ping)? (is )?overdue/i', $subject) || (! $glad && preg_match(self::WORDS['ACCOUNT_WARNING'], $subject)) || preg_match($body, $text)) return 'ACCOUNT_WARNING';
        if (preg_match(self::WORDS['CASE'], $subject) || preg_match('/\b(opened|requested|initiated|filed|started) (a |an |the )?(\w+ )?(return|refund|case|claim|dispute)|\b(return|refund|case|claim|dispute)( request)? (has been|was|is) (opened|requested|initiated|filed|started)/i', $text)) return 'CASE';
        if (preg_match(self::WORDS['INVOICE'], $subject) || preg_match('/invoice (is )?(attached|number|no\b|#)|attached (is )?(your |the )?invoice|payment due|your bill\b|direct debit/i', $text)) return 'INVOICE';
        return null;
    }

    /**
     * Owner 24-12: the open warnings / cases / bills are looked at once more with the rule above. What is none goes back to a note (an advert to the offers) and its task is taken away.
     * Never touched: a kind set by a rule of the sender, an e-mail somebody finished, a money line. Returns the lines; nothing is written without $apply.
     */
    public static function resort(int $ent, bool $apply): array
    {
        $out = [];
        foreach (DB::table('mail_messages')->where('fk_id_ent', $ent)->whereIn('kind', ['ACCOUNT_WARNING', 'CASE', 'INVOICE'])->whereIn('status', ['TASK', 'NEW'])->orderBy('id')->get() as $r) {
            $text = mb_substr((string) ($r->body_text ?? $r->snippet), 0, 1500); if (trim($text) === '' && trim((string) $r->subject) === '') continue;
            $rules = self::rulesFor($ent, (string) $r->from_addr, (string) $r->from_domain); if ($rules->contains(fn ($x) => $x->kind === $r->kind)) continue;
            $k = self::byWords((string) $r->subject, $text); if ($k === $r->kind) continue; $new = $k ?? (preg_match(self::WORDS['OFFER'], (string) $r->subject) ? 'OFFER' : 'NOTE');
            $out[] = [(int) $r->id, $r->kind, $new, (string) $r->platform ?: (string) $r->from_domain, mb_strimwidth((string) $r->subject, 0, 70, '…')]; if (! $apply) continue;
            if ($k !== null) { DB::table('mail_messages')->where('id', $r->id)->update(['kind' => $new, 'updated_at' => now()]); if ($r->task_id) DB::table('tasks')->where('id', $r->task_id)->whereNotIn('status', ['DONE', 'APPROVED', 'CANCELLED'])->update(['title' => DB::raw('REPLACE(title, ' . DB::getPdo()->quote(self::KINDS[$r->kind]) . ', ' . DB::getPdo()->quote(self::KINDS[$new]) . ')')]); }
            else { DB::table('mail_messages')->where('id', $r->id)->update(['kind' => $new, 'status' => $new === 'OFFER' ? 'OFFER' : 'NOTE', 'due_at' => null, 'why' => 'Looked at again: no warning, case or bill', 'updated_at' => now()]);
                foreach (['MAIL_ACTION', 'MAIL_MONEY'] as $c) TaskEngine::close($c, [(int) $r->id], 'No warning, case or bill – kept as history'); }
            Audit::log('mail_messages', (int) $r->id, 'UPDATE', ['kind' => [$r->kind, $new]], 'Sorted again', $ent);
        }
        return $out;
    }

    /**
     * One email in the shape GmailReader::message gives. Returns the row id. Never booked as money; only sorted, linked and turned into tasks.
     */
    public static function ingest(int $ent, array $m, ?object $ad = null, bool $old = false): int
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
            $kind = self::byWords($subject, mb_substr($text, 0, 1500)) ?? $kind;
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
        $fp = self::fingerprint($domain, $subject, $amount, $ref, $text);
        $dupDays = (int) (Choices::get('MAIL_DUP_DAYS', $ent) ?: 3); $when = $m['date'] ?? now()->toDateTimeString();
        $dup = DB::table('mail_messages')->where('fk_id_ent', $ent)->where('fingerprint', $fp)->whereNull('dup_of')->where('received_at', '>=', date('Y-m-d H:i:s', strtotime($when . " -$dupDays day")))->orderBy('id')->first();
        $status = $dup ? 'DUP' : match ($kind) { 'JUNK' => 'JUNK', 'OFFER' => 'OFFER', 'SECURITY', 'NOTE', 'OTHER', 'REPORT_FILE' => 'NOTE', default => 'NEW' };
        $row = ['fk_id_ent' => $ent, 'conn_id' => self::$cur->id ?? (self::conn()->id ?? null), 'mailbox' => mb_substr($to, 0, 190), 'provider_id' => mb_substr((string) $m['id'], 0, 64), 'thread_id' => mb_substr((string) ($m['thread'] ?? ''), 0, 64) ?: null,
            'from_addr' => mb_substr($from, 0, 190), 'from_name' => $fromName ? mb_substr($fromName, 0, 120) : null, 'from_domain' => mb_substr($domain, 0, 120), 'to_addr' => mb_substr($to, 0, 190),
            'subject' => $kind === 'SECURITY' ? 'Security message from ' . ($platform ?: $domain) : mb_substr($subject, 0, 250),      // a code or a password link is never kept
            'body_text' => $kind === 'SECURITY' || $kind === 'JUNK' ? null : mb_substr($text, 0, 60000),      // the whole email (owner 19-12: click → the full email); never a code / password message
            'received_at' => $when, 'snippet' => $kind === 'SECURITY' || $kind === 'JUNK' ? null : mb_substr(trim(preg_replace('/\s+/', ' ', $text)), 0, 600),
            'kind' => $kind, 'platform' => $platform, 'trust' => $trust, 'status' => $status, 'dup_of' => $dup->id ?? null, 'fk_id_branch' => $shop, 'fk_id_sale' => $sale,
            'amount' => $amount, 'currency' => $cur, 'ref' => $ref, 'confidence' => $conf, 'fingerprint' => $fp, 'labels_json' => self::labelJson($labels),
            'files_json' => ! empty($m['files']) ? json_encode(array_map(fn ($f) => ['name' => $f['name'], 'mime' => $f['mime'] ?? '', 'size' => $f['size'] ?? 0], $m['files'])) : null,
            'why' => mb_substr(implode('; ', array_filter(array_merge($why, [$shopWhy ? 'shop by ' . $shopWhy : null]))), 0, 250) ?: null, 'created_at' => now(), 'updated_at' => now()];
        $id = (int) DB::table('mail_messages')->insertGetId($row);
        if ($dup) { DB::table('mail_messages')->where('id', $dup->id)->increment('dup_count'); return $id; }
        if ($kind === 'REPORT_FILE' && $ad && ! empty($m['files'])) self::keepFiles($ent, $id, $m, $ad, $shop);
        if ($old) { DB::table('mail_messages')->where('id', $id)->where('status', 'NEW')->update(['status' => 'NOTE']); }      // an older email read for history makes no task
        elseif ($trust !== 'FAIL') self::route($ent, $id);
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
        $base = clone $q; $tile = (string) ($f['tile'] ?? '');
        $keys = array_values(array_unique(array_filter([$tile, ($f['level'] ?? '') !== '' ? 'level:' . $f['level'] : '', ($f['what'] ?? '') !== '' ? 'what:' . $f['what'] : '', ($f['va'] ?? '') !== '' ? 'va:' . (int) $f['va'] : ''])));
        if ($keys) $q->whereIn('m.id', self::tileIds($ent, $keys) ?: [0]);
        if (($f['from'] ?? '') !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $f['from'])) $q->where('m.received_at', '>=', $f['from'] . ' 00:00:00');
        if (($f['to'] ?? '') !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $f['to'])) $q->where('m.received_at', '<=', $f['to'] . ' 23:59:59');
        if ($keys || ($f['tick'] ?? '') !== '') {      // a folder: its own emails; the tick filter instead of the tabs
            $tk = (string) ($f['tick'] ?? 'open');
            if (! in_array('what:JUNK', $keys, true)) match ($tk) { 'done' => $q->whereIn('m.status', ['DONE', 'LINKED']), 'all' => $q->whereNotIn('m.status', ['JUNK', 'DUP']), default => $q->whereIn('m.status', self::OPEN) };
        } else match ($tab) {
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
        $rows = $q->orderByDesc('m.received_at')->limit(500)->get(['m.*', 'b.shop_name', 'b.shop_no'])->map(function ($r) {
            $age = (int) floor((time() - strtotime((string) $r->received_at)) / 86400);
            $late = $r->due_at && in_array($r->status, ['TASK', 'WAIT', 'NEW'], true) ? ($r->due_at < date('Y-m-d') ? 'red' : ($r->due_at === date('Y-m-d') ? 'amber' : null)) : null;
            return ['id' => (int) $r->id, 'when' => substr((string) $r->received_at, 0, 16), 'age' => $age, 'late' => $late, 'from' => $r->from_name ?: $r->from_addr, 'from_addr' => $r->from_addr, 'subject' => $r->subject,
                'kind' => $r->kind, 'kind_label' => self::KINDS[$r->kind] ?? $r->kind, 'status' => $r->status, 'status_label' => self::STATUSES[$r->status] ?? $r->status, 'platform' => $r->platform, 'trust' => $r->trust,
                'shop' => $r->fk_id_branch ? trim($r->shop_no . ' ' . $r->shop_name) : null, 'shop_id' => $r->fk_id_branch ? (int) $r->fk_id_branch : null, 'amount' => $r->amount !== null ? (float) $r->amount : null, 'currency' => $r->currency,
                'ticked' => in_array($r->status, ['DONE', 'LINKED'], true), 'level' => self::levelOf($r), 'what' => self::whatOf($r), 'thread' => $r->thread_id, 'ref' => $r->ref, 'snippet' => $r->snippet, 'why' => $r->why, 'task' => $r->task_id ? (int) $r->task_id : null, 'due' => $r->due_at, 'dups' => (int) $r->dup_count, 'confidence' => (int) $r->confidence,
                'files' => json_decode((string) $r->files_json, true) ?: [], 'link' => $r->link_table === 'fin_bank_transactions' ? '#/bank' : ($r->fk_id_sale ? '#/rec/sale_line/' . $r->fk_id_sale : null)];
        })->all();
        $cnt = fn ($fn) => $fn(clone $base)->count();
        return ['tab' => $tab, 'tile' => $tile, 'tile_name' => $tile !== '' ? self::tileName($ent, $tile) : null, 'rows' => $rows, 'state' => self::state(), 'tiles' => $tile === '' ? self::tiles($ent) : [],
            'counts' => ['important' => $cnt(fn ($x) => $x->whereIn('m.status', ['TASK', 'WAIT', 'NEW'])->whereIn('m.kind', ['ACCOUNT_WARNING', 'CASE', 'INVOICE', 'PAYOUT', 'MONEY_IN', 'MONEY_OUT'])),
                'money' => $cnt(fn ($x) => $x->whereIn('m.kind', ['PAYOUT', 'MONEY_IN', 'MONEY_OUT', 'INVOICE'])), 'offers' => $cnt(fn ($x) => $x->where('m.status', 'OFFER')),
                'files' => $cnt(fn ($x) => $x->where('m.kind', 'REPORT_FILE')), 'junk' => $cnt(fn ($x) => $x->whereIn('m.status', ['JUNK', 'DUP'])), 'done' => $cnt(fn ($x) => $x->where('m.status', 'DONE')),
                'suspicious' => $cnt(fn ($x) => $x->where('m.trust', 'FAIL')->whereNotIn('m.status', ['DONE', 'JUNK']))],
            'options' => ['kinds' => self::KINDS, 'statuses' => self::STATUSES, 'levels' => array_map(fn ($l) => $l[0], self::LEVELS), 'folders' => array_map(fn ($l) => $l[0], self::FOLDERS),
                'vas' => (function () use ($ent) { [, $n] = self::vaMap($ent); asort($n); return collect($n)->map(fn ($v, $k) => ['id' => $k, 'name' => $v])->values(); })(), 'shops' => Perm::mine(DB::table('t_branches'), 'id')->where('fk_id_ent', $ent)->where('f_active', 1)->orderBy('shop_no')->get(['id', DB::raw("TRIM(CONCAT_WS(' ', shop_no, shop_name)) as name")]),
                'platforms' => DB::table('mail_rules')->where('fk_id_ent', $ent)->whereNotNull('platform')->distinct()->orderBy('platform')->pluck('platform')],
            'rules' => in_array((string) ($u->role_code ?? ''), ['OWNER', 'MANAGER'], true) ? DB::table('mail_rules')->where('fk_id_ent', $ent)->orderBy('sort')->orderBy('id')->get() : []];
    }

    // ---------------- folders (tiles) – owner 19-12 16:58 ----------------
    /** What each email is about – one folder each; the same email also sits in its company, shop, VA and own-Gmail-folder tiles. */
    public const FOLDERS = ['SECURITY' => ['Security & suspicious', '🛡'], 'WARN' => ['Account health & warnings', '⚠'], 'CASE' => ['Cases, returns & issues', '↩'],
        'PAYOUT' => ['Payouts', '🏦'], 'MONEY' => ['Money in & out', '💷'], 'BILLS' => ['Expenses & bills', '🧾'], 'FILES' => ['Report files', '📄'],
        'OFFER' => ['Worth a look', '✨'], 'OTHER' => ['Other mail', '✉'], 'JUNK' => ['Junk & duplicates', '🗑']];
    private const FAMILY = ['MARKETPLACE' => 'Marketplaces', 'SUPPLIER' => 'Suppliers', 'CARRIER' => 'Couriers', 'BANK' => 'Banks & payments'];
    private const OPEN = ['NEW', 'TASK', 'WAIT', 'NOTE', 'OFFER'];      // not ticked yet (DONE / LINKED = ticked; JUNK / DUP = out of sight)

    /** Owner 19-12 16:59: every email sits in ONE urgency box – red, orange, yellow, green. */
    public const LEVELS = ['RED' => ['Danger – look now', 'Security, suspicious senders, account warnings, anything past its answer date'],
        'ORANGE' => ['Important – today', 'Cases, returns, claims, money that waits for its bank line, answers due today'],
        'YELLOW' => ['Check – this week', 'Payouts, money, bills, report files'], 'GREEN' => ['For information', 'Offers worth a look and other mail']];
    public static function levelOf(object $r): string
    {
        $w = self::whatOf($r); $act = in_array($r->status, ['NEW', 'TASK', 'WAIT'], true); $today = date('Y-m-d');
        if ($w === 'JUNK') return 'GREY';
        if ($w === 'SECURITY' || $w === 'WARN' || ($act && $r->due_at && $r->due_at < $today)) return 'RED';
        if ($w === 'CASE' || ($act && in_array($w, ['PAYOUT', 'MONEY'], true) && $r->status === 'WAIT') || ($act && $r->due_at === $today)) return 'ORANGE';
        if (in_array($w, ['PAYOUT', 'MONEY', 'BILLS', 'FILES'], true)) return 'YELLOW';
        return 'GREEN';
    }

    /** Live 19-12: "You have a new message" from one sender is many different emails – a copy is the same sender, subject AND text. */
    public static function fingerprint(string $domain, string $subject, $amount, ?string $ref, string $text): string
    {
        $norm = fn ($x) => preg_replace('/\s+/', ' ', mb_strtolower(trim($x)));
        return sha1($domain . '|' . $norm(preg_replace('/^(re|fw|fwd):\s*/i', '', $subject)) . '|' . $amount . '|' . $ref . '|' . sha1($norm(mb_substr($text, 0, 600))));
    }

    /** Emails wrongly put aside as copies before the text counted: back in their own folder, routed like a new one. */
    public static function redoDups(int $ent): int
    {
        $n = 0;
        foreach (DB::table('mail_messages')->where('fk_id_ent', $ent)->where('status', 'DUP')->get() as $d) {
            $o = DB::table('mail_messages')->where('id', $d->dup_of)->first();
            if ($o && ($o->body_text === null || $d->body_text === null)) continue;      // decided once both whole clean texts are in (the old start of text could be a style sheet)
            $cut = fn ($x) => mb_substr(preg_replace('/\s+/', ' ', trim((string) $x)), 0, 400);
            if ($o && $cut($o->body_text) !== '' && $cut($o->body_text) === $cut($d->body_text)) { DB::table('mail_messages')->where('id', $d->id)->update(['fingerprint' => $o->fingerprint]); continue; }
            $status = match ($d->kind) { 'JUNK' => 'JUNK', 'OFFER' => 'OFFER', 'SECURITY', 'NOTE', 'OTHER', 'REPORT_FILE' => 'NOTE', default => 'NEW' };
            DB::table('mail_messages')->where('id', $d->id)->update(['status' => $status, 'dup_of' => null, 'fingerprint' => sha1('redo|' . $d->id), 'updated_at' => now()]);
            if ($o) DB::table('mail_messages')->where('id', $o->id)->where('dup_count', '>', 0)->decrement('dup_count');
            if ($status === 'NEW' && $d->trust !== 'FAIL') { try { self::route($ent, (int) $d->id); } catch (\Throwable $e) { report($e); } }
            $n++;
        }
        return $n;
    }

    public static function whatOf(object $r): string
    {
        if (in_array($r->status, ['JUNK', 'DUP'], true)) return 'JUNK';
        if ($r->kind === 'SECURITY' || $r->trust === 'FAIL') return 'SECURITY';
        return ['ACCOUNT_WARNING' => 'WARN', 'CASE' => 'CASE', 'PAYOUT' => 'PAYOUT', 'MONEY_IN' => 'MONEY', 'MONEY_OUT' => 'MONEY', 'INVOICE' => 'BILLS', 'REPORT_FILE' => 'FILES', 'OFFER' => 'OFFER'][$r->kind] ?? ($r->status === 'OFFER' ? 'OFFER' : 'OTHER');
    }

    /** Every tile one email belongs to. */
    private static function keysOf(object $r, array $va): array
    {
        $k = ['what:' . self::whatOf($r)];
        if ($r->status === 'JUNK' || $r->status === 'DUP') return $k;      // junk stays in its own folder only
        $k[] = 'level:' . self::levelOf($r);
        $k[] = $r->platform ? 'co:' . $r->platform : 'dom:' . ($r->from_domain ?: '?');
        if ($r->fk_id_branch) { $k[] = 'shop:' . $r->fk_id_branch; if (! empty($va[(int) $r->fk_id_branch])) $k[] = 'va:' . $va[(int) $r->fk_id_branch]; }
        foreach (json_decode((string) ($r->labels_json ?? ''), true) ?: [] as $l) $k[] = 'label:' . $l;
        return $k;
    }

    /** The shop → VA (person) map of today, and the VA names. */
    private static function vaMap(int $ent): array
    {
        $map = []; $day = date('Y-m-d');
        foreach (DB::table('t_branches')->where('fk_id_ent', $ent)->get(['id', 'fk_id_seller']) as $b) if ($a = SalesImport::vaAccount((int) $b->id, $day) ?: (int) $b->fk_id_seller) $map[(int) $b->id] = $a;
        $names = $map ? DB::table('t_account')->whereIn('id', array_unique($map))->get(['id', 'first_name', 'sur_name'])->mapWithKeys(fn ($p) => [(int) $p->id => trim($p->first_name . ' ' . $p->sur_name)])->all() : [];
        return [$map, $names];
    }

    private static function folderRows(int $ent): \Illuminate\Support\Collection
    {
        $days = (int) (Choices::get('MAIL_FOLDER_DAYS', $ent) ?: 120);
        return Perm::mine(DB::table('mail_messages as m'), 'm.fk_id_branch')->where('m.fk_id_ent', $ent)->where('m.received_at', '>=', now()->subDays($days))
            ->get(['m.id', 'm.kind', 'm.status', 'm.trust', 'm.platform', 'm.from_domain', 'm.fk_id_branch', 'm.labels_json', 'm.due_at', 'm.received_at', 'm.subject', 'm.amount', 'm.currency']);
    }

    /** The tiles: sections (what it is about · companies · shops · VAs · the mailbox's own folders), each tile with its counts and warning signs. */
    public static function tiles(int $ent): array
    {
        [$va, $vaNames] = self::vaMap($ent); $rows = self::folderRows($ent); $today = date('Y-m-d'); $t = [];
        foreach ($rows as $r) foreach (self::keysOf($r, $va) as $k) {
            $x = $t[$k] ??= self::blank($k);
            $open = in_array($r->status, self::OPEN, true); $w = self::whatOf($r);
            if ($open) { $lv = self::levelOf($r); $x['levels'][$lv] = ($x['levels'][$lv] ?? 0) + 1; }
            $x['total']++; if ($open) $x['open']++;
            if (in_array($r->status, ['NEW', 'TASK', 'WAIT'], true)) $x['act']++;
            if ($open && $w === 'SECURITY') $x['risk']++;
            if ($open && in_array($w, ['PAYOUT', 'MONEY'], true)) $x['money']++;
            if ($r->due_at && $r->due_at < $today && in_array($r->status, ['TASK', 'WAIT', 'NEW'], true)) $x['late']++;
            if (substr((string) $r->received_at, 0, 10) === $today) $x['today']++;
            if ($w !== 'JUNK' && (string) $r->received_at > (string) $x['last_when']) { $x['last_when'] = substr((string) $r->received_at, 0, 16); $x['last'] = $r->subject; }
            $t[$k] = $x;
        }
        $fam = DB::table('mail_rules')->where('fk_id_ent', $ent)->whereNull('match_subject')->whereIn('kind', array_keys(self::FAMILY))->whereNotNull('platform')->pluck('kind', 'platform')->all();
        $shops = DB::table('t_branches')->whereIn('id', collect(array_keys($t))->filter(fn ($k) => str_starts_with($k, 'shop:'))->map(fn ($k) => (int) substr($k, 5))->all() ?: [0])->get(['id', 'shop_no', 'shop_name'])->keyBy('id');
        $sec = ['level' => ['By urgency', []], 'what' => ['What it is about', []]];
        foreach (self::LEVELS as $code => [$name, $about]) $sec['level'][1][] = ($t['level:' . $code] ?? self::blank('level:' . $code)) + ['name' => $name, 'about' => $about, 'icon' => '●', 'tone' => $code]; foreach (array_values(self::FAMILY) as $f) $sec[$f] = [$f, []]; $sec['co'] = ['Other companies', []]; $sec['dom'] = ['Other senders', []]; $sec['shop'] = ['Shops', []]; $sec['va'] = ['VAs', []]; $sec['label'] = ['Your mailbox folders', []];
        foreach (self::FOLDERS as $code => [$name, $icon]) $sec['what'][1][] = ($t['what:' . $code] ?? self::blank('what:' . $code)) + ['name' => $name, 'icon' => $icon];
        foreach ($t as $k => $x) {
            [$type, $val] = explode(':', $k, 2);
            if ($type === 'co') { $f = self::FAMILY[$fam[$val] ?? ''] ?? null; $sec[$f ?? 'co'][1][] = $x + ['name' => $val, 'icon' => '']; }
            elseif ($type === 'dom') { if ($x['total'] >= 3 || $x['act']) $sec['dom'][1][] = $x + ['name' => $val, 'icon' => '@']; }      // a sender with one or two emails stays in "Other mail"
            elseif ($type === 'shop') { $b = $shops[(int) $val] ?? null; $sec['shop'][1][] = $x + ['name' => $b ? trim($b->shop_no . ' ' . $b->shop_name) : '#' . $val, 'icon' => '🏪']; }
            elseif ($type === 'va') $sec['va'][1][] = $x + ['name' => $vaNames[(int) $val] ?? 'VA #' . $val, 'icon' => '👤'];
            elseif ($type === 'label') $sec['label'][1][] = $x + ['name' => $val, 'icon' => '📁'];
        }
        $out = [];
        foreach ($sec as $key => [$title, $list]) {
            if (! $list) continue;
            if (! in_array($key, ['what', 'level'], true)) usort($list, fn ($a, $b) => [$b['risk'], $b['act'], $b['open'], $b['total']] <=> [$a['risk'], $a['act'], $a['open'], $a['total']]);
            if ($key === 'dom') $list = array_slice($list, 0, 16);
            foreach ($list as &$x) { $x['tone'] ??= collect(['RED', 'ORANGE', 'YELLOW', 'GREEN'])->first(fn ($l) => ! empty($x['levels'][$l])) ?? 'NONE'; } unset($x);
            $out[] = ['key' => $key, 'title' => $title, 'tiles' => $list];
        }
        return $out;
    }

    public static function tileName(int $ent, string $k): string
    {
        [$type, $v] = array_pad(explode(':', $k, 2), 2, '');
        return match ($type) {
            'level' => self::LEVELS[$v][0] ?? $v, 'what' => self::FOLDERS[$v][0] ?? $v, 'co', 'dom', 'label' => $v,
            'shop' => (string) (DB::table('t_branches')->where('id', (int) $v)->selectRaw("TRIM(CONCAT_WS(' ', shop_no, shop_name)) n")->value('n') ?? '#' . $v),
            'va' => self::vaMap($ent)[1][(int) $v] ?? 'VA #' . $v, default => $k };
    }

    private static function blank(string $k): array { return ['key' => $k, 'total' => 0, 'open' => 0, 'act' => 0, 'risk' => 0, 'money' => 0, 'late' => 0, 'today' => 0, 'last' => null, 'last_when' => null, 'levels' => []]; }

    /** The ids of the emails in all the given tiles at once (a tile + the urgency / VA filters). */
    private static function tileIds(int $ent, array $keys): array
    {
        [$va] = self::vaMap($ent);
        return self::folderRows($ent)->filter(fn ($r) => ! array_diff($keys, self::keysOf($r, $va)))->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    /** The whole email. Emails read before whole texts were kept are fetched once from the mailbox (read only) and kept; a security message is shown to the Owner only and never kept. */
    public static function body(?object $u, int $id): array
    {
        $r = self::mine($id); $text = $r->body_text;
        if ($text === null && $r->kind === 'SECURITY' && ($u->role_code ?? '') !== 'OWNER') return ['text' => null, 'why' => 'Security messages (codes, sign-in links) open for the Owner only.', 'gmail' => self::gmailLink($r)];
        if ($text === null && ($r->kind !== 'JUNK')) {
            try {
                $c = ($r->conn_id ?? null) ? DB::table('api_connections')->where('id', $r->conn_id)->first() : self::conn(); $ad = self::$adapter ?? ($c ? Connections::adapter($c) : null);
                if ($ad) { $m = $ad->message((string) $r->provider_id); $text = (string) ($m['text'] ?? '');
                    if ($r->kind !== 'SECURITY') DB::table('mail_messages')->where('id', $id)->update(['body_text' => mb_substr($text, 0, 60000)]); }
            } catch (\Throwable $e) { return ['text' => $r->snippet, 'why' => 'The mailbox did not answer just now – the start of the email is shown.', 'gmail' => self::gmailLink($r)]; }
        }
        return ['text' => $text, 'why' => null, 'gmail' => self::gmailLink($r)];
    }

    private static function gmailLink(object $r): string
    {
        $box = (string) (json_decode((string) DB::table('api_connections')->where('adapter', 'GOOGLE_MAIL')->value('settings_json'), true)['mailbox'] ?? '');
        return 'https://mail.google.com/mail/' . ($box !== '' ? '?authuser=' . rawurlencode($box) : '') . '#all/' . rawurlencode((string) ($r->thread_id ?: $r->provider_id));
    }

    /** Tick (done) or untick many at once – the tick boxes in a folder. */
    public static function tick(array $ids, bool $done): array
    {
        $n = 0;
        foreach (array_slice(array_unique(array_map('intval', $ids)), 0, 500) as $id) {
            $r = self::mine($id); if (in_array($r->status, ['JUNK', 'DUP'], true)) continue;
            if ($done === in_array($r->status, ['DONE', 'LINKED'], true)) continue;
            if (! $done && $r->status === 'LINKED') continue;      // a matched bank line stays matched
            self::done($id, $done, $done ? 'ticked in the folder' : ''); $n++;
        }
        return ['message' => $n . ' email(s) ' . ($done ? 'ticked' : 'opened again') . '.', 'changed' => $n];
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
            if ($off) $out[] = Today::line('mail', 'next', "Worth a look: $off offer(s) by email this week", 'Marketplace promotions, fee discounts, supplier offers – not tasks.', '#/mail?view=list&tile=what:OFFER', 'Look', null, 15);
            $wait = DB::table('mail_messages')->where('fk_id_ent', $ent)->where('status', 'WAIT')->count();
            if ($wait) $out[] = Today::line('mail', 'check', "$wait money email(s) wait for their bank line", 'The email says money moved; the bank file does not show it yet.', '#/mail?view=list&tile=what:MONEY&tick=all', 'Look', null, 40);
        }
        if ($role === 'OWNER') foreach (self::conns() as $c) {      // Rule 0: a mailbox that stopped reading is said on the front page, not only on the Mail screen (each mailbox)
            $cfg = json_decode((string) $c->settings_json, true) ?: []; $last = $cfg['last_pull'] ?? null; $hasKey = ! empty(Connections::secrets($c)['refresh_token']);
            if ($hasKey && ($c->last_error || ! $last || strtotime($last) < time() - 2 * 3600))
                $out[] = Today::line('mail', 'late', 'The mailbox ' . ($cfg['mailbox'] ?? '') . ' stopped reading', ($c->last_error ? mb_strimwidth((string) $c->last_error, 0, 140, '…') : 'Nothing read for more than 2 hours') . ' – open Mail and press Connect again (a changed Google password or a removed permission does this).', '#/mail', 'Open Mail', null, 95);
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
