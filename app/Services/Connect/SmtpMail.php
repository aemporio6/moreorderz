<?php

namespace App\Services\Connect;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Owner 05-12 14:53 ("the invitation never reached him"): the tool's e-mail goes out through the Owner's own mail account (SMTP) –
 * set up on System › API connections › E-mail, the password typed by the Owner himself and kept only in the vault.
 * Before this the only way was the server's .env file, so on live every e-mail waited ("No e-mail server is set up").
 * Gmail: smtp.gmail.com, 587, TLS, the Gmail address, an app password (Google account › Security › App passwords).
 */
class SmtpMail extends Adapter
{
    /** The connection that sends (not switched off) – of this company or of all companies. */
    public static function connection(?int $ent = null): ?object
    {
        $q = fn () => DB::table('api_connections')->where('adapter', 'SMTP')->where('status', '<>', 'OFF')->orderByRaw("status = 'CONNECTED' DESC")->orderByDesc('id');
        if (! $ent) return $q()->first();
        return $q()->whereIn('fk_id_ent', [0, $ent])->first()
            ?: $q()->where('status', 'CONNECTED')->first();      /* audit 10-12: the Owner's one mailbox sends for every company of his – filing reminders of the other companies failed every night ("no sender") */
    }

    /** Point the mailer at the Owner's mail account for this request. False when there is none (or it is not filled in). */
    public static function apply(?int $ent = null): bool
    {
        $c = self::connection($ent);
        return $c ? self::configure($c) : false;
    }

    private static function configure(object $c): bool
    {
        $s = Connections::secrets($c); $cfg = (json_decode((string) $c->settings_json, true) ?: []) + Connections::ADAPTERS['SMTP'][4];
        if (trim((string) ($s['password'] ?? '')) === '' || trim((string) ($cfg['host'] ?? '')) === '' || trim((string) ($cfg['username'] ?? '')) === '') return false;
        $enc = strtolower((string) ($cfg['encryption'] ?? 'tls'));
        config(['mail.default' => 'smtp',
            'mail.mailers.smtp' => ['transport' => 'smtp', 'host' => trim((string) $cfg['host']), 'port' => (int) ($cfg['port'] ?: 587), 'encryption' => in_array($enc, ['tls', 'ssl'], true) ? $enc : null,
                'scheme' => $enc === 'ssl' ? 'smtps' : null, 'username' => trim((string) $cfg['username']), 'password' => (string) $s['password'], 'timeout' => 20],
            'mail.from' => ['address' => trim((string) (($cfg['from_address'] ?? '') ?: $cfg['username'])), 'name' => trim((string) (($cfg['from_name'] ?? '') ?: 'MoreOrderz'))]]);
        Mail::purge('smtp');
        return true;
    }

    /** Proves it: one short e-mail to the sender's own address. */
    public function test(): string
    {
        $this->need('password', 'host', 'username');
        if (! self::configure($this->conn)) throw new ApiError('Fill in the server, the user name and the password.');
        $to = (string) config('mail.from.address');
        Mail::raw('This is the MoreOrderz test e-mail – the tool can send e-mail now (invitations, password links, digests, statements).', fn ($m) => $m->to($to)->subject('MoreOrderz – e-mail works'));
        return "Test e-mail sent to $to – look in that inbox (and in Spam the first time).";
    }
}
