<?php

namespace App\Services;

use App\Services\Connect\ApiError;
use App\Services\Connect\Connections;
use App\Services\Connect\DriveFolders;
use Illuminate\Support\Facades\DB;

/**
 * Owner 06-12 14:25: every Google product joined to the tool, each where it is needed, with ONE Google sign-in (the emporio account):
 *  - Drive    – folders per record, watched report folders, backups (built before);
 *  - Sheets   – any list → "Google Sheet" (Export menu): the list as a Google Sheet in Drive › MoreOrders › Google Sheets;
 *  - Docs     – any record page → "Google Doc": the record as a Google Doc in Drive › MoreOrders › Google Docs;
 *  - Calendar – a task with a due date → "Google Calendar" (the person is invited); with GOOGLE_TASKS_CALENDAR = ON every open task goes by itself;
 *  - Meet     – a person's page → "Meeting": a Calendar event with a Google Meet link, the invitation by e-mail and the link by WhatsApp;
 *  - Gmail    – EMAIL_VIA = GMAIL: the tool's e-mails go from the Google account instead of the mailbox (SMTP).
 * It all rides on the Google Drive connection (GOOGLE_DRIVE) and its sign-in; nothing is typed here.
 */
class Google
{
    public const PRODUCTS = [
        'drive' => ['Google Drive', 'Folders for companies, shops, suppliers, orders and products; report folders read by themselves; the backups.', '#/drive'],
        'sheets' => ['Google Sheets', 'Every list: Export › Google Sheet makes the list a Google Sheet.', '#/list/t_account'],
        'docs' => ['Google Docs', 'Every record page: "Google Doc" makes the record a Google Doc.', null],
        'calendar' => ['Google Calendar', 'Tasks with a due date go into the calendar (the person is invited).', '#/tasks'],
        'meet' => ['Google Meet', 'A person\'s page: "Meeting" makes a Meet call, invites him by e-mail and sends the link on WhatsApp.', null],
        'gmail' => ['Gmail', 'The tool\'s e-mails can go from your Gmail instead of the mailbox (choice "E-mails go from").', '#/settings'],
    ];

    /** tests hand in a fake adapter */
    public static ?object $adapter = null;

    public static function conn(): ?object
    {
        return DB::table('api_connections')->where('adapter', 'GOOGLE_DRIVE')->whereNotIn('status', ['OFF'])->orderByDesc('fk_id_ent')->first();
    }

    /** What is joined: per product on / off, the account, and what the Owner does next. */
    public static function state(): array
    {
        $c = self::conn(); $d = DriveBackup::state(); $cfg = $c ? (json_decode((string) $c->settings_json, true) ?: []) : [];
        $granted = $cfg['granted'] ?? ($d['signed_in'] ? [Connect\GoogleDrive::SIGNIN_SCOPE] : []);
        if (self::$adapter) { $granted = array_values(Connect\GoogleDrive::SCOPES); $d = ['connected' => true, 'signin_ready' => true, 'signed_in' => true] + $d; }
        $has = fn (string $k) => in_array(Connect\GoogleDrive::SCOPES[$k], $granted, true);
        $products = [];
        foreach (self::PRODUCTS as $k => [$name, $what, $url]) {
            $on = $d['signed_in'] && ($k === 'meet' ? $has('calendar') : $has($k));
            $products[] = ['key' => $k, 'name' => $name, 'what' => $what, 'url' => $url, 'on' => $on];
        }
        $step = ! $d['connected'] || ! $d['signin_ready'] ? 'client' : (! $d['signed_in'] || collect($products)->contains('on', false) ? 'signin' : 'done');
        return ['step' => $step, 'account' => $cfg['account'] ?? null, 'signed_in_at' => $cfg['signed_in_at'] ?? null, 'products' => $products,
            'redirect' => rtrim((string) config('app.url'), '/') . '/connect/google-drive/back', 'origin' => rtrim((string) config('app.url'), '/'), 'connection_id' => $c->id ?? null,
            'why' => $step === 'client' ? 'The Google sign-in client is not made yet (once, in Google Cloud, with the emporio account).' : ($step === 'signin' ? 'Press "Connect Google" and allow everything on Google\'s page.' : null)];
    }

    public static function on(string $product): bool
    {
        return (bool) (collect(self::state()['products'])->firstWhere('key', $product)['on'] ?? false);
    }

    private static function ad(string $product): array
    {
        if (! self::on($product)) throw new \InvalidArgumentException(self::PRODUCTS[$product][0] . ' is not joined yet – System › Google › Connect Google.');
        if (self::$adapter) return [self::$adapter, (object) ['id' => 0]];
        $c = self::conn(); return [Connections::adapter($c), $c];
    }

    private static function done(object $c, object $ad): void { if (! self::$adapter && ! empty($c->id)) Connections::keepRenewed($c, $ad); }

    private static function folder(object $c, object $ad, string $sec): string { return self::$adapter ? 'root' : DriveFolders::section($c, $ad, $sec); }

    /** A list (head + rows) → a Google Sheet. */
    public static function sheet(string $title, array $head, array $rows): array
    {
        [$ad, $c] = self::ad('sheets');
        try {      // owner 06-12: the Sheet is made from the branded Excel (logo, the foot line and the MoreOrderz reference in the file)
            $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet(); $sh = $book->getActiveSheet(); $sh->setTitle(mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', $title), 0, 31) ?: 'List');
            $sh->fromArray([$head], null, 'A1'); $n = 2;
            foreach ($rows as $r) { $col = 1; foreach ($r as $v) $sh->getCell([$col++, $n])->setValueExplicit(is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : (string) $v, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING); $n++; }
            $sh->getStyle('1:1')->getFont()->setBold(true); $sh->freezePane('A2'); Brand::xlsx($book);
            $tmp = tempnam(sys_get_temp_dir(), 'gsx'); (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($tmp); $bytes = (string) file_get_contents($tmp); @unlink($tmp);
            $f = $ad->upload(self::folder($c, $ad, 'SHEETS'), $title . ' ' . date('Y-m-d H:i'), $bytes, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/vnd.google-apps.spreadsheet');
        } finally { self::done($c, $ad); }
        return ['url' => $f['url'], 'rows' => count($rows)];
    }

    /** A page (title + HTML) → a Google Doc. */
    public static function doc(string $title, string $html): array
    {
        [$ad, $c] = self::ad('docs');
        $logo = rtrim((string) config('app.url'), '/') . '/brand/moreorderz-seal.png';      // owner 06-12: the MoreOrderz logo on top, "Made with MoreOrderz" + the reference at the foot
        $html = '<html><head><meta charset="utf-8"><title>' . e($title) . '</title></head><body><table style="width:100%;border:0"><tr><td style="border:0"><h1>' . e($title) . '</h1></td><td style="border:0;text-align:right"><img src="' . e($logo) . '" width="56" height="56" alt="MoreOrderz"></td></tr></table>'
            . strip_tags($html, '<h2><h3><h4><p><div><br><b><strong><i><em><u><ul><ol><li><table><thead><tbody><tr><th><td><a><span><hr>') . '<hr><p style="color:#8a8f98;font-size:8pt">' . e(Brand::line()) . '</p></body></html>';
        try { $f = $ad->upload(self::folder($c, $ad, 'DOCS'), $title, $html, 'text/html', 'application/vnd.google-apps.document'); } finally { self::done($c, $ad); }
        return ['url' => $f['url']];
    }

    /** The e-mails of a person (t_account) and of his login. */
    public static function emailsOf(int $accountId): array
    {
        $a = DB::table('t_account_emails')->where('fk_id_account', $accountId)->where('f_active', 1)->pluck('email')->all();
        return array_values(array_unique(array_filter(array_map('trim', $a), fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))));
    }

    private static function when(string $start, int $minutes): array
    {
        $tz = (string) (config('app.timezone') ?: 'UTC'); $s = new \DateTimeImmutable($start, new \DateTimeZone($tz));
        return [['dateTime' => $s->format(DATE_RFC3339), 'timeZone' => $tz], ['dateTime' => $s->modify("+$minutes minutes")->format(DATE_RFC3339), 'timeZone' => $tz]];
    }

    /** Google Meet with a person: Calendar event + Meet link; the invitation by e-mail (Google), the link by WhatsApp (the tool), kept in his story. */
    public static function meeting(int $ent, int $accountId, string $title, string $start, int $minutes, string $notes, bool $whatsapp, object $by): array
    {
        $p = DB::table('t_account')->where('id', $accountId)->first() ?? throw new \InvalidArgumentException('Person not found.');
        if (trim($title) === '' || trim($start) === '') throw new \InvalidArgumentException('Give the meeting a title and a time.');
        $minutes = max(10, min(480, $minutes)); [$s, $e] = self::when($start, $minutes); $mails = self::emailsOf($accountId);
        [$ad, $c] = self::ad('meet');
        try { $ev = $ad->calendarEvent(['summary' => mb_substr($title, 0, 200), 'description' => $notes, 'start' => $s, 'end' => $e, 'attendees' => array_map(fn ($m) => ['email' => $m], $mails)], true); }
        finally { self::done($c, $ad); }
        $when = (new \DateTimeImmutable($start))->format('D j M, H:i');
        $text = "Meeting: $title\nWhen: $when ($minutes min)\nJoin with Google Meet: " . $ev['meet'];
        $sent = null;
        if ($whatsapp && $p->whatsapp_number) { $sent = Connect\Messenger::queueText($ent, $accountId, (string) $p->whatsapp_number, $text, 't_account', $accountId); }
        DB::table('comm_log')->insert(RecordService::fillNotNull('comm_log', ['fk_id_ent' => $ent, 'party_type' => 'PERSON', 'party_id' => $accountId, 'channel' => 'MEET', 'direction' => 'OUT', 'body' => $text . ($notes ? "\n$notes" : ''),
            'said_at' => now(), 'user_id' => $by->id ?? null]));
        Audit::log('t_account', $accountId, 'UPDATE', ['google_meet' => [null, $title . ' · ' . $when]], 'Google Meet meeting made', $ent);
        return ['meet' => $ev['meet'], 'calendar' => $ev['url'], 'invited' => $mails, 'whatsapp' => (bool) $sent, 'text' => $text];
    }

    /** A task → the Google Calendar (all-day on its due date, or at its due time); the task owner's e-mail is invited. Kept on the task so it is updated, not doubled. */
    public static function task(int $taskId): array
    {
        $t = DB::table('tasks')->where('id', $taskId)->first() ?? throw new \InvalidArgumentException('Task not found.');
        if (! $t->due_at) throw new \InvalidArgumentException('The task has no due date.');
        [$ad, $c] = self::ad('calendar');
        $acc = $t->owner_user_id ? (int) DB::table('t_users')->where('id', $t->owner_user_id)->value('fk_id_account') : 0; $mail = $acc ? (self::emailsOf($acc)[0] ?? null) : null;
        $day = substr((string) $t->due_at, 0, 10); $timed = substr((string) $t->due_at, 11, 5) !== '00:00' && substr((string) $t->due_at, 11, 5) !== '';
        [$s, $e] = $timed ? self::when((string) $t->due_at, 30) : [['date' => $day], ['date' => (new \DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d')]];
        $ev = ['summary' => TaskFlow::ref($taskId) . ' · ' . $t->title, 'description' => rtrim((string) config('app.url'), '/') . '/#/task/' . $taskId, 'start' => $s, 'end' => $e]
            + ($mail && filter_var($mail, FILTER_VALIDATE_EMAIL) ? ['attendees' => [['email' => $mail]]] : []);
        try { $r = $ad->calendarEvent($ev, false, $t->google_event_id ?: null); } finally { self::done($c, $ad); }
        DB::table('tasks')->where('id', $taskId)->update(['google_event_id' => $r['id']]);
        return ['url' => $r['url'], 'updated' => (bool) $t->google_event_id];
    }

    /** GOOGLE_TASKS_CALENDAR = ON: open tasks with a due date go in by themselves; a finished or cancelled task leaves the calendar. Hourly. */
    public static function syncTasks(int $ent, int $max = 100): array
    {
        $out = ['added' => 0, 'removed' => 0, 'failed' => 0];      // TODO / DOING… are open; DONE waits for approval, so it stays
        if (Choices::get('GOOGLE_TASKS_CALENDAR', $ent) !== 'ON' || ! self::on('calendar')) return $out;
        foreach (DB::table('tasks')->where('fk_id_ent', $ent)->whereNull('google_event_id')->whereNotNull('due_at')->whereIn('status', ['TODO', 'DOING', 'STUCK', 'REWORK'])->whereNull('rule_code')->orderBy('id')->limit($max)->pluck('id') as $id) {
            try { self::task((int) $id); $out['added']++; } catch (\Throwable $e) { $out['failed']++; }
        }
        [$ad, $c] = self::ad('calendar');
        try { foreach (DB::table('tasks')->where('fk_id_ent', $ent)->whereNotNull('google_event_id')->whereIn('status', ['APPROVED', 'CANCELLED', 'CLOSED'])->limit($max)->get(['id', 'google_event_id']) as $t) {
            try { $ad->calendarDelete($t->google_event_id); DB::table('tasks')->where('id', $t->id)->update(['google_event_id' => null]); $out['removed']++; } catch (\Throwable $e) { $out['failed']++; }
        } } finally { self::done($c, $ad); }
        return $out;
    }

    /** EMAIL_VIA = GMAIL and Gmail is joined. */
    public static function mailOn(?int $ent): bool
    {
        return Choices::get('EMAIL_VIA', $ent ?: 1) === 'GMAIL' && self::on('gmail');
    }

    /** One e-mail from the Google account (plain or HTML). */
    public static function mail(string $to, string $subject, string $body): string
    {
        [$ad, $c] = self::ad('gmail');
        $html = str_starts_with(ltrim($body), '<');
        $raw = 'To: ' . $to . "\r\nSubject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\nMIME-Version: 1.0\r\nContent-Type: text/" . ($html ? 'html' : 'plain') . "; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($body));
        try { return $ad->gmailSend($raw); } finally { self::done($c, $ad); }
    }
}
