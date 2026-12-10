<?php

namespace App\Services\Connect;

/**
 * WhatsApp Cloud API (Meta), built to Meta's published contract (developers.facebook.com/docs/whatsapp/cloud-api):
 *  - send:    POST https://graph.facebook.com/{version}/{phone_number_id}/messages, Bearer access token
 *             a message that starts a conversation must be an approved template: {type: template, template{name, language{code}, components[{type: body, parameters[{type: text, text}]}]}}
 *  - webhook: GET verify (hub.mode=subscribe, hub.verify_token, hub.challenge); POST signed with X-Hub-Signature-256 = sha256 HMAC of the raw body with the app secret
 * Secrets: phone_number_id, access_token, app_secret, verify_token. Settings: version (v21.0), language (en).
 * Built to contract and tested with Meta-shaped answers; NOT yet run against a real WhatsApp Business number (templates must be approved by Meta first).
 */
class WhatsAppCloud extends Adapter
{
    private function url(string $tail = ''): string
    {
        $this->need('phone_number_id', 'access_token');
        return 'https://graph.facebook.com/' . ($this->cfg['version'] ?? 'v21.0') . '/' . rawurlencode($this->s['phone_number_id']) . $tail;
    }

    public function test(): string
    {
        $j = Api::ok($this->call('GET', $this->url(), ['headers' => ['Authorization' => 'Bearer ' . $this->s['access_token']], 'query' => ['fields' => 'display_phone_number,verified_name']]), 'WhatsApp number');
        return 'WhatsApp answered: ' . ($j['verified_name'] ?? '') . ' ' . ($j['display_phone_number'] ?? '');
    }

    /** Send one template message. Returns the provider's message id. */
    public function send(string $phone, string $template, array $params): string
    {
        $to = preg_replace('/\D/', '', $phone);
        $body = ['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template', 'template' => ['name' => strtolower($template), 'language' => ['code' => $this->cfg['language'] ?? 'en'],
            'components' => $params ? [['type' => 'body', 'parameters' => array_map(fn ($v) => ['type' => 'text', 'text' => mb_substr((string) $v, 0, 1000)], array_values($params))]] : []]];
        $j = Api::ok($this->call('POST', $this->url('/messages'), ['timeout' => 15, 'headers' => ['Authorization' => 'Bearer ' . $this->s['access_token']], 'json' => $body]), 'WhatsApp send');
        return (string) ($j['messages'][0]['id'] ?? throw new ApiError('WhatsApp took the message but gave no id.'));
    }

    /** A free-text reply (only inside the 24-hour window after the person wrote to us). */
    public function sendText(string $phone, string $text): string
    {
        $body = ['messaging_product' => 'whatsapp', 'to' => preg_replace('/\D/', '', $phone), 'type' => 'text', 'text' => ['body' => mb_substr($text, 0, 4000)]];
        $j = Api::ok($this->call('POST', $this->url('/messages'), ['timeout' => 15, 'headers' => ['Authorization' => 'Bearer ' . $this->s['access_token']], 'json' => $body]), 'WhatsApp reply');
        return (string) ($j['messages'][0]['id'] ?? throw new ApiError('WhatsApp took the message but gave no id.'));
    }

    /** Owner 06-12: a message with up to 3 reply buttons ([id, title]) – free form, so only inside the 24-hour window. */
    public function sendButtons(string $phone, string $text, array $buttons): string
    {
        $body = ['messaging_product' => 'whatsapp', 'to' => preg_replace('/\D/', '', $phone), 'type' => 'interactive', 'interactive' => ['type' => 'button', 'body' => ['text' => mb_substr($text, 0, 1020)],
            'action' => ['buttons' => array_map(fn ($b) => ['type' => 'reply', 'reply' => ['id' => mb_substr($b[0], 0, 250), 'title' => mb_substr($b[1], 0, 20)]], array_slice($buttons, 0, 3))]]];
        $j = Api::ok($this->call('POST', $this->url('/messages'), ['timeout' => 15, 'headers' => ['Authorization' => 'Bearer ' . $this->s['access_token']], 'json' => $body]), 'WhatsApp buttons');
        return (string) ($j['messages'][0]['id'] ?? throw new ApiError('WhatsApp took the message but gave no id.'));
    }

    /** R-G_CORE-44 a document (the weekly report PDF): POST /{phone_number_id}/media (multipart) → media id, then a document message. Free form = inside the 24-hour window only. */
    public function sendDocument(string $phone, string $bytes, string $fileName, string $caption = ''): string
    {
        $up = Api::ok($this->call('POST', $this->url('/media'), ['timeout' => 30, 'headers' => ['Authorization' => 'Bearer ' . $this->s['access_token']],
            'multipart' => [['name' => 'messaging_product', 'contents' => 'whatsapp'], ['name' => 'type', 'contents' => 'application/pdf'], ['name' => 'file', 'contents' => $bytes, 'filename' => $fileName, 'headers' => ['Content-Type' => 'application/pdf']]]]), 'WhatsApp media upload');
        $media = (string) ($up['id'] ?? throw new ApiError('WhatsApp took the file but gave no media id.'));
        $body = ['messaging_product' => 'whatsapp', 'to' => preg_replace('/\D/', '', $phone), 'type' => 'document', 'document' => ['id' => $media, 'filename' => $fileName] + ($caption !== '' ? ['caption' => mb_substr($caption, 0, 1000)] : [])];
        $j = Api::ok($this->call('POST', $this->url('/messages'), ['timeout' => 15, 'headers' => ['Authorization' => 'Bearer ' . $this->s['access_token']], 'json' => $body]), 'WhatsApp document');
        return (string) ($j['messages'][0]['id'] ?? throw new ApiError('WhatsApp took the document but gave no id.'));
    }

    /**
     * Owner 10-12 09:27: the picture of the WhatsApp business profile (Meta: resumable upload → a handle → whatsapp_business_profile.profile_picture_handle).
     * Needs the app id in the connection's settings (app_id). JPEG / PNG, square, at least 192 px.
     */
    public function setProfilePhoto(string $bytes, string $mime = 'image/png'): string
    {
        $this->need('phone_number_id', 'access_token'); $app = (string) ($this->cfg['app_id'] ?? '');
        if ($app === '') throw new ApiError('Add the Meta app id to this connection (Settings: app_id) – it is on the app\'s dashboard, not a secret.');
        $v = $this->cfg['version'] ?? 'v21.0'; $auth = ['Authorization' => 'OAuth ' . $this->s['access_token']];
        $ses = Api::ok($this->call('POST', "https://graph.facebook.com/$v/" . rawurlencode($app) . '/uploads?file_length=' . strlen($bytes) . '&file_type=' . rawurlencode($mime), ['timeout' => 20, 'headers' => $auth, 'json' => new \stdClass()]), 'WhatsApp upload');
        $sid = (string) ($ses['id'] ?? throw new ApiError('Meta opened no upload.'));
        $up = Api::ok($this->call('POST', "https://graph.facebook.com/$v/$sid", ['timeout' => 40, 'headers' => $auth + ['file_offset' => '0', 'Content-Type' => $mime], 'raw' => $bytes]), 'WhatsApp upload');
        $h = (string) ($up['h'] ?? throw new ApiError('Meta took the picture but gave no handle.'));
        Api::ok($this->call('POST', $this->url('/whatsapp_business_profile'), ['timeout' => 20, 'headers' => ['Authorization' => 'Bearer ' . $this->s['access_token']], 'json' => ['messaging_product' => 'whatsapp', 'profile_picture_handle' => $h]]), 'WhatsApp profile');
        return 'The WhatsApp profile picture is set.';
    }

    /** Download a media file the person sent: [bytes, mime, size]. GET /{media id} → url, then GET url with the token. */
    public function media(string $mediaId): array
    {
        $this->need('access_token');
        $meta = Api::ok($this->call('GET', 'https://graph.facebook.com/' . ($this->cfg['version'] ?? 'v21.0') . '/' . rawurlencode($mediaId), ['headers' => ['Authorization' => 'Bearer ' . $this->s['access_token']]]), 'WhatsApp media');
        $url = (string) ($meta['url'] ?? throw new ApiError('WhatsApp gave no link for the media.'));
        $res = $this->call('GET', $url, ['headers' => ['Authorization' => 'Bearer ' . $this->s['access_token']]]);
        if (! $res->successful()) throw new ApiError('The media could not be downloaded (' . $res->status() . ').');
        return [$res->body(), (string) ($meta['mime_type'] ?? $res->header('Content-Type')), (int) ($meta['file_size'] ?? strlen($res->body()))];
    }

    public static function signatureOk(string $raw, ?string $header, string $appSecret): bool
    {
        return $header !== null && $appSecret !== '' && hash_equals('sha256=' . hash_hmac('sha256', $raw, $appSecret), $header);
    }
}
