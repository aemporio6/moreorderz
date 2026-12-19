<?php

namespace App\Services\Connect;

/**
 * Owner 19-12: the company mailbox, READ ONLY (Gmail API v1, scope gmail.readonly – the tool can never send, delete or change mail).
 * Built to Google's published contract (developers.google.com/gmail/api):
 *  - sign-in: accounts.google.com/o/oauth2/v2/auth (scope gmail.readonly + email, access_type=offline, prompt=consent) → code → refresh_token
 *  - list:    GET gmail/v1/users/me/messages?q=<query>&maxResults&pageToken → messages[{id, threadId}], nextPageToken
 *  - one:     GET gmail/v1/users/me/messages/<id>?format=full → payload (headers, parts with body.data base64url / body.attachmentId), labelIds, internalDate
 *  - file:    GET gmail/v1/users/me/messages/<id>/attachments/<attId> → data (base64url)
 *  - who:     GET gmail/v1/users/me/profile → emailAddress
 * Secrets: oauth_client_id / oauth_client_secret (the same Google sign-in client as Drive) and the refresh_token the sign-in brings back (never typed).
 */
class GmailReader extends Adapter
{
    public const SCOPES = ['https://www.googleapis.com/auth/gmail.readonly', 'email'];
    private const API = 'https://gmail.googleapis.com/gmail/v1/users/me/';

    public static function signInUrl(string $clientId, string $redirect, string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query(['client_id' => $clientId, 'redirect_uri' => $redirect, 'response_type' => 'code', 'scope' => implode(' ', self::SCOPES),
            'access_type' => 'offline', 'prompt' => 'consent select_account', 'state' => $state]);
    }

    public function exchange(string $code, string $redirect): array
    {
        $this->need('oauth_client_id', 'oauth_client_secret');
        $j = Api::ok($this->call('POST', 'https://oauth2.googleapis.com/token', ['form' => ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect, 'client_id' => $this->s['oauth_client_id'], 'client_secret' => $this->s['oauth_client_secret']]]), 'Google sign-in');
        if (empty($j['refresh_token'])) throw new ApiError('Google gave no lasting sign-in – press Connect email again and allow it.');
        return ['refresh_token' => $j['refresh_token'], 'access_token' => $j['access_token'] ?? null, 'access_expires' => time() + (int) ($j['expires_in'] ?? 3600)];
    }

    private function token(): string
    {
        if (! empty($this->s['access_token']) && (int) ($this->s['access_expires'] ?? 0) > time() + 60) return $this->s['access_token'];
        $this->need('oauth_client_id', 'oauth_client_secret', 'refresh_token');
        $j = Api::ok($this->call('POST', 'https://oauth2.googleapis.com/token', ['form' => ['grant_type' => 'refresh_token', 'refresh_token' => $this->s['refresh_token'], 'client_id' => $this->s['oauth_client_id'], 'client_secret' => $this->s['oauth_client_secret']]]), 'Google sign-in');
        $this->s['access_token'] = $j['access_token'] ?? throw new ApiError('Google sign-in gave no access token – press Connect email again.', true);
        $this->s['access_expires'] = time() + (int) ($j['expires_in'] ?? 3600);
        $this->renewed = ['access_token' => $this->s['access_token'], 'access_expires' => $this->s['access_expires']];
        return $this->s['access_token'];
    }

    private function get(string $path, array $query = [], string $what = 'Gmail'): array
    {
        return Api::ok($this->call('GET', self::API . $path, ['headers' => ['Authorization' => 'Bearer ' . $this->token()], 'query' => $query, 'timeout' => 60]), $what);
    }

    public function test(): string { return 'Reading ' . $this->whoAmI(); }
    public function whoAmI(): string { return (string) ($this->get('profile')['emailAddress'] ?? ''); }

    /** Message ids for a Gmail search (e.g. "newer_than:2d -in:chats"), oldest first. */
    public function ids(string $q, int $max = 200): array
    {
        $out = []; $page = null;
        do {
            $j = $this->get('messages', array_filter(['q' => $q, 'maxResults' => min(100, $max), 'pageToken' => $page]), 'Gmail list');
            foreach ($j['messages'] ?? [] as $m) $out[] = (string) $m['id'];
            $page = $j['nextPageToken'] ?? null;
        } while ($page && count($out) < $max);
        return array_reverse(array_slice($out, 0, $max));
    }

    /** One message in the shape MailIntake::ingest reads: id, thread, headers (lower-case name => value), labels, date, text, files [name, mime, size, attId]. */
    /** The mailbox's own folders (Gmail labels the owner made): id => name. Owner 19-12: "I made folders with tags in the mailbox". */
    public function labelNames(): array
    {
        $j = $this->get('labels', [], 'Gmail labels'); $o = [];
        foreach ($j['labels'] ?? [] as $l) if (($l['type'] ?? '') === 'user') $o[(string) $l['id']] = (string) $l['name'];
        return $o;
    }

    /** Only the label ids of one message (cheap – for emails read before folders were kept). */
    public function labelsOf(string $id): array { return $this->get('messages/' . rawurlencode($id), ['format' => 'minimal'], 'Gmail message')['labelIds'] ?? []; }

    public function message(string $id): array
    {
        $j = $this->get('messages/' . rawurlencode($id), ['format' => 'full'], 'Gmail message');
        $h = []; foreach ($j['payload']['headers'] ?? [] as $x) { $k = strtolower((string) $x['name']); $h[$k] = isset($h[$k]) ? $h[$k] . "\n" . $x['value'] : (string) $x['value']; }
        $text = ''; $html = ''; $files = [];
        $walk = function (array $p) use (&$walk, &$text, &$html, &$files) {
            $mime = (string) ($p['mimeType'] ?? ''); $data = $p['body']['data'] ?? null;
            if (! empty($p['filename']) && ! empty($p['body']['attachmentId'])) $files[] = ['name' => (string) $p['filename'], 'mime' => $mime, 'size' => (int) ($p['body']['size'] ?? 0), 'att' => (string) $p['body']['attachmentId']];
            elseif ($data !== null && $mime === 'text/plain') $text .= self::b64((string) $data);
            elseif ($data !== null && $mime === 'text/html') $html .= self::b64((string) $data);
            foreach ($p['parts'] ?? [] as $c) $walk($c);
        };
        $walk($j['payload'] ?? []);
        if (trim($text) === '' && $html !== '') $text = self::htmlText($html);
        return ['id' => (string) $j['id'], 'thread' => (string) ($j['threadId'] ?? ''), 'headers' => $h, 'labels' => $j['labelIds'] ?? [], 'date' => isset($j['internalDate']) ? date('Y-m-d H:i:s', intdiv((int) $j['internalDate'], 1000)) : null,
            'text' => mb_substr($text, 0, 20000), 'files' => $files];
    }

    /** Readable text of an HTML email: no style sheets, scripts, hidden pre-headers or code; links kept as words; tidy lines (live 19-12: CSS showed as the email). */
    public static function htmlText(string $html): string
    {
        $h = preg_replace(['#<(style|script|head|title|xml|noscript)\b[^>]*>.*?</\1>#is', '#<!--.*?-->#s', '#<[^>]+display\s*:\s*none[^>]*>.*?</(div|span|td|p)>#is'], ' ', $html) ?? $html;
        $h = preg_replace(['#<(br|/p|/div|/tr|/h[1-6]|/li|/table)[^>]*>#i', '#<li[^>]*>#i', '#</t[dh]>#i'], ["\n", "\n• ", '  '], $h) ?? $h;
        $t = html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = str_replace(["\u{00A0}", "\u{200C}", "\u{200B}", "\u{034F}", "\u{FEFF}", "\r"], [' ', '', '', '', '', ''], $t);
        $t = preg_replace(['/[ \t]+/', '/ *\n */', '/\n{3,}/'], [' ', "\n", "\n\n"], $t) ?? $t;
        return trim($t);
    }

    public function attachment(string $msgId, string $attId): string
    {
        return self::b64((string) ($this->get('messages/' . rawurlencode($msgId) . '/attachments/' . rawurlencode($attId), [], 'Gmail attachment')['data'] ?? ''));
    }

    private static function b64(string $d): string { return (string) base64_decode(strtr($d, '-_', '+/')); }
}
