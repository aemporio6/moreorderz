<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Phase 13.2b (owner 07-12 02:56): the team writes what is missing, wrong or wanted – from the very page, with the link, the record and (if they want)
 * a small picture. Numbered FB-1, FB-2 … Status: NEW → WORKING (developer) → DONE (live, with the update) → CONFIRMED by the writer, or REOPENED.
 */
class Feedback
{
    public const KINDS = ['BUG' => 'Something is wrong / not working', 'DATA' => 'Wrong numbers or data', 'MISSING' => 'Something is missing', 'IDEA' => 'Improvement / suggestion', 'NEED' => 'New need', 'SLOW' => 'Too slow', 'LOOK' => 'Layout / design / font', 'ACCESS' => 'Access / permission', 'QUESTION' => 'Question – how do I…'];
    public const URGENCY = ['NOW' => 'Urgent – blocks my work', 'SOON' => 'Soon – this week', 'LATER' => 'Later – nice to have'];
    /** The dropdowns of the window: key => [label, options]. Saved in details as key => value. */
    public const FIELDS = [
        'part' => ['Which part of the page', ['Filter / dropdown', 'Search', 'Button', 'Form / field', 'List / table', 'Columns / sorting', 'Report / export / PDF', 'Numbers / calculation', 'Upload / import', 'Menu / navigation', 'Words / text / language', 'Notification / WhatsApp / e-mail', 'Phone / mobile view', 'Whole page', 'Other']],
        'problem' => ['What is the problem', ['Not there – needs to be added', 'Shows wrong', 'Does not work / error', 'Hard to use / too many steps', 'Too slow', 'Hard to read (small / unclear)', 'Should be automatic', 'Needs a filter / dropdown', 'Needs more detail', 'Too much – remove it', 'Other']],
        'affects' => ['Who is affected', ['Only me', 'My team', 'Everybody', 'Customers / partners']],
        'often' => ['How often', ['Every time', 'Sometimes', 'Once']],
    ];
    public const STATUS = ['NEW' => '🆕 New', 'WORKING' => '🔧 Being done', 'DONE' => '✅ Done – please check', 'CONFIRMED' => '👍 Confirmed', 'REOPENED' => '↩️ Not right yet'];

    public static function ref(int $id): string { return 'FB-' . $id; }

    private static function isBoss(object $u): bool { return SecretLock::realOwner($u) || Perm::has($u, 'admin.permissions'); }

    public static function create(object $u, array $d): array
    {
        $text = trim((string) ($d['text'] ?? '')); if (mb_strlen($text) < 3) throw new \InvalidArgumentException('Write what you want to say.');
        $kind = isset(self::KINDS[$d['kind'] ?? '']) ? $d['kind'] : 'BUG'; $urg = isset(self::URGENCY[$d['urgency'] ?? '']) ? $d['urgency'] : 'SOON';
        $pic = null;
        if (! empty($d['picture'])) {
            if (! preg_match('~^data:image/(jpeg|png);base64,([A-Za-z0-9+/=]+)$~', (string) $d['picture'], $m)) throw new \InvalidArgumentException('The picture could not be read.');
            $bytes = base64_decode($m[2], true); if ($bytes === false || strlen($bytes) > 3 * 1024 * 1024 || ! @getimagesizefromstring($bytes)) throw new \InvalidArgumentException('The picture is too big or broken.');
            $pic = 'feedback/' . date('Y/m') . '/' . $u->id . '-' . date('His') . '-' . bin2hex(random_bytes(3)) . '.' . ($m[1] === 'png' ? 'png' : 'jpg');
            Storage::disk('local')->put($pic, $bytes);
        }
        $id = (int) DB::table('sys_feedback')->insertGetId(['fk_id_ent' => (int) (Context::ent() ?: ($u->fk_id_ent ?? 0)), 'user_id' => $u->id, 'kind' => $kind, 'urgency' => $urg, 'text' => mb_substr($text, 0, 5000),
            'route' => mb_substr((string) ($d['route'] ?? ''), 0, 255) ?: null, 'screen' => mb_substr((string) ($d['screen'] ?? ''), 0, 190) ?: null, 'record' => mb_substr((string) ($d['record'] ?? ''), 0, 190) ?: null,
            'screen_size' => mb_substr((string) ($d['size'] ?? ''), 0, 20) ?: null, 'picture' => $pic,
            'details' => json_encode(array_filter(array_intersect_key((array) ($d['details'] ?? []), self::FIELDS + ['area' => 1]), fn ($v) => is_string($v) && $v !== '' && mb_strlen($v) <= 120) ?: null), 'expected' => mb_substr(trim((string) ($d['expected'] ?? '')), 0, 3000) ?: null, 'status' => 'NEW', 'created_at' => now(), 'updated_at' => now()]);
        Audit::log('sys_feedback', $id, 'INSERT', ['kind' => [null, $kind], 'urgency' => [null, $urg]], self::ref($id) . ' written');
        if ($urg === 'NOW') foreach (DB::table('t_users')->where('f_active', 1)->where('role_code', 'OWNER')->whereNull('custom_role')->pluck('id') as $o) if ((int) $o !== (int) $u->id)
            Notify::push((int) $o, 'SYSTEM', self::ref($id) . ' (urgent) from ' . ($u->display_name ?: $u->login_id) . ': ' . mb_substr($text, 0, 120), '#/feedback?id=' . $id);
        return ['id' => $id, 'ref' => self::ref($id), 'message' => self::ref($id) . ' saved – thank you. You will hear when it is done.'];
    }

    public static function list(object $u, array $f = []): array
    {
        $boss = self::isBoss($u); $names = DB::table('t_users')->pluck('display_name', 'id');
        $q = DB::table('sys_feedback')->when(! $boss, fn ($w) => $w->where('user_id', $u->id))
            ->when(! empty($f['status']) && $f['status'] !== 'OPEN', fn ($w) => $w->where('status', $f['status']))->when(($f['status'] ?? '') === 'OPEN', fn ($w) => $w->whereIn('status', ['NEW', 'WORKING', 'REOPENED']))
            ->when(! empty($f['kind']), fn ($w) => $w->where('kind', $f['kind']))->when(! empty($f['user']), fn ($w) => $w->where('user_id', (int) $f['user']))
            ->when(! empty($f['q']), fn ($w) => $w->where(fn ($x) => $x->where('text', 'like', '%' . $f['q'] . '%')->orWhere('screen', 'like', '%' . $f['q'] . '%')->orWhere('id', (int) preg_replace('/\D/', '', (string) $f['q']))));
        $rows = $q->orderByRaw("FIELD(status,'REOPENED','NEW','WORKING','DONE','CONFIRMED')")->orderByRaw("FIELD(urgency,'NOW','SOON','LATER')")->orderBy('id')->limit(500)->get()
            ->map(fn ($r) => ['id' => (int) $r->id, 'ref' => self::ref((int) $r->id), 'who' => (string) ($names[$r->user_id] ?? '#' . $r->user_id), 'user_id' => (int) $r->user_id, 'kind' => $r->kind, 'kind_name' => self::KINDS[$r->kind] ?? $r->kind,
                'urgency' => $r->urgency, 'urgency_name' => self::URGENCY[$r->urgency] ?? $r->urgency, 'text' => $r->text, 'route' => $r->route, 'screen' => $r->screen, 'record' => $r->record, 'size' => $r->screen_size,
                'picture' => $r->picture ? '/api/feedback/' . $r->id . '/picture' : null, 'status' => $r->status, 'status_name' => self::STATUS[$r->status] ?? $r->status, 'dev_note' => $r->dev_note, 'commit' => $r->commit_ref,
                'done_at' => $r->done_at, 'reopen_note' => $r->reopen_note, 'details' => json_decode((string) ($r->details ?? ''), true) ?: [], 'expected' => $r->expected ?? null, 'at' => (string) $r->created_at, 'mine' => (int) $r->user_id === (int) $u->id])->all();
        $people = $boss ? DB::table('sys_feedback')->distinct()->pluck('user_id')->map(fn ($i) => ['id' => (int) $i, 'name' => (string) ($names[$i] ?? '#' . $i)])->values()->all() : [];
        return ['rows' => $rows, 'boss' => $boss, 'fields' => self::FIELDS, 'kinds' => self::KINDS, 'urgency' => self::URGENCY, 'status' => self::STATUS, 'people' => $people,
            'open' => DB::table('sys_feedback')->when(! $boss, fn ($w) => $w->where('user_id', $u->id))->whereIn('status', ['NEW', 'WORKING', 'REOPENED'])->count()];
    }

    /** The developer / Owner moves it on; the writer confirms or reopens his own. */
    public static function move(object $u, int $id, string $to, ?string $note, ?string $commit): array
    {
        $r = DB::table('sys_feedback')->where('id', $id)->first() ?? throw new \InvalidArgumentException('Not found.');
        $mine = (int) $r->user_id === (int) $u->id; $boss = self::isBoss($u);
        if (in_array($to, ['WORKING', 'DONE'], true) && ! $boss) throw new \InvalidArgumentException('Only the Owner / developer marks this.');
        if (in_array($to, ['CONFIRMED', 'REOPENED'], true) && ! $mine && ! $boss) throw new \InvalidArgumentException('Only the one who wrote it confirms it.');
        if (! isset(self::STATUS[$to]) || $to === 'NEW') throw new \InvalidArgumentException('Unknown step.');
        if ($to === 'REOPENED' && trim((string) $note) === '') throw new \InvalidArgumentException('Say what is still not right.');
        $upd = ['status' => $to, 'updated_at' => now()];
        if ($to === 'DONE') $upd += ['dev_note' => $note ? mb_substr($note, 0, 2000) : $r->dev_note, 'commit_ref' => $commit ? mb_substr($commit, 0, 40) : $r->commit_ref, 'done_by' => $u->id, 'done_at' => now()];
        if ($to === 'WORKING' && $note) $upd['dev_note'] = mb_substr($note, 0, 2000);
        if ($to === 'CONFIRMED') $upd['confirmed_at'] = now();
        if ($to === 'REOPENED') $upd['reopen_note'] = mb_substr((string) $note, 0, 2000);
        DB::table('sys_feedback')->where('id', $id)->update($upd);
        Audit::log('sys_feedback', $id, 'UPDATE', ['status' => [$r->status, $to]], self::ref($id) . ' → ' . self::STATUS[$to] . ($note ? ': ' . mb_substr($note, 0, 120) : ''));
        if ($to === 'DONE' && ! $mine) Notify::push((int) $r->user_id, 'SYSTEM', self::ref($id) . ' is done – please open it and check: ' . mb_substr((string) $r->text, 0, 80), $r->route ?: '#/feedback?id=' . $id);
        if ($to === 'REOPENED') foreach (DB::table('t_users')->where('f_active', 1)->where('role_code', 'OWNER')->whereNull('custom_role')->pluck('id') as $o) if ((int) $o !== (int) $u->id) Notify::push((int) $o, 'SYSTEM', self::ref($id) . ' is not right yet: ' . mb_substr((string) $note, 0, 100), '#/feedback?id=' . $id);
        return ['message' => self::ref($id) . ': ' . self::STATUS[$to]];
    }

    public static function picture(object $u, int $id): string
    {
        $r = DB::table('sys_feedback')->where('id', $id)->first() ?? throw new \InvalidArgumentException('Not found.');
        if ((int) $r->user_id !== (int) $u->id && ! self::isBoss($u)) throw new \InvalidArgumentException('Not found.');
        if (! $r->picture || ! Storage::disk('local')->exists($r->picture)) throw new \InvalidArgumentException('No picture.');
        return Storage::disk('local')->path($r->picture);
    }
}
