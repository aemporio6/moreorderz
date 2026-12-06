<?php

namespace App\Services\Connect;

/**
 * Google Drive API v3 with a service account, built to Google's published contract (developers.google.com/drive/api):
 *  - token:   POST https://oauth2.googleapis.com/token  grant_type=urn:ietf:params:oauth:grant-type:jwt-bearer, assertion = RS256 JWT signed with the service account key
 *  - folder:  POST https://www.googleapis.com/drive/v3/files?supportsAllDrives=true {name, mimeType: application/vnd.google-apps.folder, parents[]} → id, webViewLink
 *  - list:    GET  https://www.googleapis.com/drive/v3/files?q='<folder>' in parents and trashed=false&fields=files(id,name,mimeType,modifiedTime,size)
 *  - file:    GET  https://www.googleapis.com/drive/v3/files/<id>?alt=media   (Google Sheets are exported as .xlsx through /export)
 * The folders must be shared with the service account's e-mail. Secrets: service_account_json (the whole key file). Settings: root_folder_id.
 * Built to contract and tested with Google-shaped answers; NOT yet run against the owner's Drive.
 *
 * Phase 10.4: the Owner's OWN Google sign-in (OAuth, offline) – a service account has no storage of its own in a personal Drive, so the backups
 * go in with the Owner's sign-in: secrets oauth_client_id / oauth_client_secret (the Google Cloud sign-in client, made once – keys stage) and the
 * refresh_token the sign-in brings back (never typed). With a refresh_token the sign-in is used, else the service account as before.
 *  - sign-in:   https://accounts.google.com/o/oauth2/v2/auth?client_id&redirect_uri&response_type=code&scope&access_type=offline&prompt=consent&state
 *  - code:      POST https://oauth2.googleapis.com/token grant_type=authorization_code → refresh_token
 *  - renew:     POST https://oauth2.googleapis.com/token grant_type=refresh_token
 *  - big files: POST upload/drive/v3/files?uploadType=resumable (metadata) → Location; PUT 8 MB pieces with Content-Range (308 = go on) → md5Checksum
 */
class GoogleDrive extends Adapter
{
    private const SCOPE = 'https://www.googleapis.com/auth/drive';

    private function key(): array
    {
        $this->need('service_account_json');
        $k = json_decode((string) $this->s['service_account_json'], true);
        if (empty($k['client_email']) || empty($k['private_key'])) throw new ApiError('The service account key is not a Google key file (client_email / private_key missing).');
        return $k;
    }

    public static function jwt(array $key, int $now): string
    {
        $b = fn ($x) => rtrim(strtr(base64_encode($x), '+/', '-_'), '=');
        $head = $b(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])); $claim = $b(json_encode(['iss' => $key['client_email'], 'scope' => self::SCOPE, 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600]));
        if (! openssl_sign("$head.$claim", $sig, $key['private_key'], OPENSSL_ALGO_SHA256)) throw new ApiError('The service account key could not sign (private_key is damaged).');
        return "$head.$claim." . $b($sig);
    }

    private function token(): string
    {
        if (! empty($this->s['access_token']) && (int) ($this->s['access_expires'] ?? 0) > time() + 60) return $this->s['access_token'];
        if (! empty($this->s['refresh_token'])) {      // Phase 10.4 the Owner's own sign-in
            $this->need('oauth_client_id', 'oauth_client_secret');
            $j = Api::ok($this->call('POST', 'https://oauth2.googleapis.com/token', ['form' => ['grant_type' => 'refresh_token', 'refresh_token' => $this->s['refresh_token'], 'client_id' => $this->s['oauth_client_id'], 'client_secret' => $this->s['oauth_client_secret']]]), 'Google sign-in');
            $this->s['access_token'] = $j['access_token'] ?? throw new ApiError('Google sign-in gave no access token – sign in again (Backups › Connect Google Drive).', true);
            $this->s['access_expires'] = time() + (int) ($j['expires_in'] ?? 3600);
            $this->renewed = ['access_token' => $this->s['access_token'], 'access_expires' => $this->s['access_expires']];
            return $this->s['access_token'];
        }
        $j = Api::ok($this->call('POST', 'https://oauth2.googleapis.com/token', ['form' => ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => self::jwt($this->key(), time())]]), 'Google sign-in');
        $this->s['access_token'] = $j['access_token'] ?? throw new ApiError('Google sign-in gave no access token.');
        $this->s['access_expires'] = time() + (int) ($j['expires_in'] ?? 3600);
        $this->renewed = ['access_token' => $this->s['access_token'], 'access_expires' => $this->s['access_expires']];
        return $this->s['access_token'];
    }

    private function h(): array { return ['Authorization' => 'Bearer ' . $this->token()]; }

    public function test(): string
    {
        $root = $this->cfg['root_folder_id'] ?? '';
        if ($root === '') { Api::ok($this->call('GET', 'https://www.googleapis.com/drive/v3/about', ['headers' => $this->h(), 'query' => ['fields' => 'user']]), 'Google Drive'); return 'Google Drive accepted the key. Set the main folder id to make folders in it.'; }
        $j = Api::ok($this->call('GET', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($root), ['headers' => $this->h(), 'query' => ['fields' => 'id,name', 'supportsAllDrives' => 'true']]), 'Google Drive main folder');
        return 'Google Drive answered: main folder "' . ($j['name'] ?? '') . '".';
    }

    /** @return array{id: string, url: string} */
    public function folder(string $name, ?string $parent = null): array
    {
        $parent = $parent ?: (($this->cfg['root_folder_id'] ?? '') ?: null);
        if ($parent === null) throw new ApiError('No folder to put it in: the tool never makes folders loose in the Drive\'s root (only its own main folder).');
        $j = Api::ok($this->call('POST', 'https://www.googleapis.com/drive/v3/files', ['headers' => $this->h(), 'query' => ['supportsAllDrives' => 'true', 'fields' => 'id,webViewLink'],
            'json' => ['name' => mb_substr($name, 0, 200), 'mimeType' => 'application/vnd.google-apps.folder'] + ($parent ? ['parents' => [$parent]] : [])]), 'Google Drive folder');
        return ['id' => (string) $j['id'], 'url' => (string) ($j['webViewLink'] ?? 'https://drive.google.com/drive/folders/' . $j['id'])];
    }

    /** R-G_CORE-68 a scheduled export into a Drive folder: multipart upload (metadata + bytes). Returns [id, url]. */
    public function upload(string $folderId, string $name, string $bytes, string $mime = 'text/csv', ?string $as = null): array
    {
        $b = 'mo' . bin2hex(random_bytes(8));      // $as = a Google type (Sheet / Doc): Drive converts the file into it
        $body = "--$b\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n" . json_encode(['name' => mb_substr($name, 0, 200), 'parents' => [$folderId]] + ($as ? ['mimeType' => $as] : [])) . "\r\n--$b\r\nContent-Type: $mime\r\n\r\n" . $bytes . "\r\n--$b--";
        $j = Api::ok($this->call('POST', 'https://www.googleapis.com/upload/drive/v3/files', ['headers' => $this->h() + ['Content-Type' => "multipart/related; boundary=$b"], 'timeout' => 120,
            'query' => ['uploadType' => 'multipart', 'supportsAllDrives' => 'true', 'fields' => 'id,webViewLink'], 'raw' => $body]), 'Google Drive upload');
        return ['id' => (string) $j['id'], 'url' => (string) ($j['webViewLink'] ?? 'https://drive.google.com/file/d/' . $j['id'])];
    }

    public const SIGNIN_SCOPE = 'https://www.googleapis.com/auth/drive';
    /** Owner 06-12: ONE Google sign-in (the emporio account) for every Google product the tool uses – product => the permission Google asks for. */
    public const SCOPES = ['drive' => 'https://www.googleapis.com/auth/drive', 'sheets' => 'https://www.googleapis.com/auth/spreadsheets', 'docs' => 'https://www.googleapis.com/auth/documents',
        'calendar' => 'https://www.googleapis.com/auth/calendar.events', 'gmail' => 'https://www.googleapis.com/auth/gmail.send', 'email' => 'email'];

    /** The Google sign-in page for the Owner (he signs in there himself). */
    public static function signInUrl(string $clientId, string $redirect, string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query(['client_id' => $clientId, 'redirect_uri' => $redirect, 'response_type' => 'code', 'scope' => implode(' ', self::SCOPES),
            'access_type' => 'offline', 'prompt' => 'consent', 'include_granted_scopes' => 'true', 'state' => $state]);
    }

    /** The code Google sent back → the refresh token (kept in the vault by the caller, never shown). */
    public function exchange(string $code, string $redirect): array
    {
        $this->need('oauth_client_id', 'oauth_client_secret');
        $j = Api::ok($this->call('POST', 'https://oauth2.googleapis.com/token', ['form' => ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect, 'client_id' => $this->s['oauth_client_id'], 'client_secret' => $this->s['oauth_client_secret']]]), 'Google sign-in');
        if (empty($j['refresh_token'])) throw new ApiError('Google gave no lasting sign-in – press Connect Google Drive again and allow it.');
        return ['refresh_token' => $j['refresh_token'], 'access_token' => $j['access_token'] ?? null, 'access_expires' => time() + (int) ($j['expires_in'] ?? 3600), 'scope' => (string) ($j['scope'] ?? self::SIGNIN_SCOPE)];
    }

    /** Phase 10.4: a big file in pieces (resumable upload) – never the whole file in memory. Returns [id, md5, size]. */
    public function uploadFile(string $folderId, string $name, string $path, string $mime = 'application/octet-stream', int $piece = 8 * 1024 * 1024): array
    {
        $size = filesize($path); $piece = max(256 * 1024, intdiv($piece, 256 * 1024) * 256 * 1024);
        $r = $this->call('POST', 'https://www.googleapis.com/upload/drive/v3/files', ['headers' => $this->h() + ['X-Upload-Content-Type' => $mime, 'X-Upload-Content-Length' => (string) $size, 'Content-Type' => 'application/json; charset=UTF-8'],
            'query' => ['uploadType' => 'resumable', 'supportsAllDrives' => 'true', 'fields' => 'id,md5Checksum,size'], 'raw' => json_encode(['name' => mb_substr($name, 0, 200), 'parents' => [$folderId]])]);
        if ($r->failed() || ! ($session = $r->header('Location'))) throw new ApiError('Google Drive would not start the upload of ' . $name . ' – ' . Api::errorText($r));
        $fh = fopen($path, 'rb'); $at = 0; $last = null;
        try {
            do { $chunk = (string) fread($fh, $piece); $end = $at + strlen($chunk) - 1;
                $range = $size === 0 ? 'bytes */0' : "bytes $at-$end/$size";
                $last = $this->call('PUT', $session, ['headers' => ['Content-Range' => $range, 'Content-Type' => $mime], 'raw' => $chunk, 'timeout' => 300]);
                if (! in_array($last->status(), [200, 201, 308], true)) throw new ApiError('Google Drive stopped the upload of ' . $name . ' at ' . $at . ' bytes – ' . Api::errorText($last));
                $at = $end + 1;
            } while ($last->status() === 308 && $at < $size);
        } finally { fclose($fh); }
        $j = $last->json() ?: [];
        if (empty($j['id'])) throw new ApiError('Google Drive did not confirm ' . $name . '.');
        return ['id' => (string) $j['id'], 'md5' => (string) ($j['md5Checksum'] ?? ''), 'size' => (int) ($j['size'] ?? $size)];
    }

    public function delete(string $id): void
    {
        $r = $this->call('DELETE', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($id), ['headers' => $this->h(), 'query' => ['supportsAllDrives' => 'true']]);
        if ($r->failed() && $r->status() !== 404) throw new ApiError('Google Drive would not remove a folder – ' . Api::errorText($r));
    }

    /** Files directly in a folder (newest first). */
    public function files(string $folderId): array
    {
        $j = Api::ok($this->call('GET', 'https://www.googleapis.com/drive/v3/files', ['headers' => $this->h(), 'query' => ['q' => "'" . str_replace("'", '', $folderId) . "' in parents and trashed=false",
            'fields' => 'files(id,name,mimeType,modifiedTime,size)', 'orderBy' => 'modifiedTime desc', 'pageSize' => 100, 'supportsAllDrives' => 'true', 'includeItemsFromAllDrives' => 'true']]), 'Google Drive folder list');
        return $j['files'] ?? [];
    }

    /** Download a file to a local temp path; a Google Sheet is exported as .xlsx. Returns [path, name]. */
    public function download(array $file): array
    {
        $sheet = ($file['mimeType'] ?? '') === 'application/vnd.google-apps.spreadsheet';
        $r = $this->call('GET', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($file['id']) . ($sheet ? '/export' : ''), ['headers' => $this->h(), 'timeout' => 120,
            'query' => $sheet ? ['mimeType' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'] : ['alt' => 'media', 'supportsAllDrives' => 'true']]);
        if ($r->failed()) throw new ApiError('Google Drive download of ' . ($file['name'] ?? '') . ' failed – ' . Api::errorText($r));
        $name = (string) $file['name'] . ($sheet ? '.xlsx' : ''); $path = tempnam(sys_get_temp_dir(), 'mo-drv-') . '.' . (pathinfo($name, PATHINFO_EXTENSION) ?: 'csv');
        file_put_contents($path, $r->body());
        return [$path, $name];
    }

    /** Who is signed in (the e-mail of the Google account). */
    public function whoAmI(): string
    {
        $j = Api::ok($this->call('GET', 'https://www.googleapis.com/drive/v3/about', ['headers' => $this->h(), 'query' => ['fields' => 'user(emailAddress)']]), 'Google');
        return (string) ($j['user']['emailAddress'] ?? '');
    }

    /** Google Calendar (www.googleapis.com/calendar/v3): an event on the signed-in account's own calendar; $meet = a Google Meet link is made with it; invitations go to the attendees. */
    public function calendarEvent(array $ev, bool $meet = false, ?string $id = null): array
    {
        if ($meet) $ev['conferenceData'] = ['createRequest' => ['requestId' => 'mo' . bin2hex(random_bytes(8)), 'conferenceSolutionKey' => ['type' => 'hangoutsMeet']]];
        $url = 'https://www.googleapis.com/calendar/v3/calendars/primary/events' . ($id ? '/' . rawurlencode($id) : '');
        $j = Api::ok($this->call($id ? 'PATCH' : 'POST', $url, ['headers' => $this->h(), 'query' => ['conferenceDataVersion' => $meet ? 1 : 0, 'sendUpdates' => 'all'], 'json' => $ev]), 'Google Calendar');
        $video = collect($j['conferenceData']['entryPoints'] ?? [])->firstWhere('entryPointType', 'video');
        return ['id' => (string) ($j['id'] ?? ''), 'url' => (string) ($j['htmlLink'] ?? ''), 'meet' => (string) ($j['hangoutLink'] ?? ($video['uri'] ?? ''))];
    }

    public function calendarDelete(string $id): void
    {
        $r = $this->call('DELETE', 'https://www.googleapis.com/calendar/v3/calendars/primary/events/' . rawurlencode($id), ['headers' => $this->h(), 'query' => ['sendUpdates' => 'all']]);
        if ($r->failed() && ! in_array($r->status(), [404, 410], true)) throw new ApiError('Google Calendar would not remove the event – ' . Api::errorText($r));
    }

    /** Gmail (gmail.googleapis.com): send one e-mail from the signed-in account. $raw = the whole MIME message. */
    public function gmailSend(string $raw): string
    {
        $j = Api::ok($this->call('POST', 'https://gmail.googleapis.com/gmail/v1/users/me/messages/send', ['headers' => $this->h(), 'json' => ['raw' => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=')]]), 'Gmail');
        return (string) ($j['id'] ?? '');
    }
}
