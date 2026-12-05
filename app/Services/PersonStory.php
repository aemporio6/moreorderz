<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 06-12 02:56: everything that happened with ONE person on one page, newest first – what the tool sent him (WhatsApp / e-mail / in-app) and
 * what he wrote back, the conversation kept by hand (screenshots, voice, files), his documents (contract, ID, signed papers), his partner agreements,
 * his job / salary terms, his tasks – and the EVIDENCE of each (a screenshot or file pinned on the agreement, the salary line, a task or the person).
 * Nothing is copied: every line is read from where it lives. A boss sees anybody's story; anybody else only his own.
 */
class PersonStory
{
    public const KINDS = ['message' => 'Messages', 'chat' => 'Conversation', 'document' => 'Documents', 'task' => 'Tasks', 'agreement' => 'Agreements', 'job' => 'Job & pay'];

    public static function mayView(object $u, int $accountId): bool
    {
        return MessageLog::boss($u) || (int) ($u->fk_id_account ?? 0) === $accountId;
    }

    public static function get(int $ent, int $accountId, object $u): array
    {
        $p = DB::table('t_account')->where('id', $accountId)->first() ?? throw new \InvalidArgumentException('Person not found.');
        if (! self::mayView($u, $accountId)) throw new \Illuminate\Auth\Access\AuthorizationException('Only the Owner, a Partner or a Manager sees another person\'s story.');
        $money = MessageLog::boss($u) || (int) ($u->fk_id_account ?? 0) === $accountId;
        $users = DB::table('t_users')->where('fk_id_account', $accountId)->pluck('id')->map(fn ($x) => (int) $x)->all();
        $items = []; $add = function (array $x) use (&$items) { $items[] = $x + ['evidence' => [], 'url' => null, 'sub' => null]; };

        // what was said by hand (comm_log) – evidence lines collected per record they prove
        $chat = DB::table('comm_log')->where('fk_id_ent', $ent)->where('party_type', 'PERSON')->where('party_id', $accountId)->orderByDesc('said_at')->limit(300)->get();
        $ev = DB::table('comm_log')->where('fk_id_ent', $ent)->where('f_evidence', 1)->whereNotNull('link_table')->where(fn ($w) => $w->where(fn ($x) => $x->where('party_type', 'PERSON')->where('party_id', $accountId))
            ->orWhere(fn ($x) => $x->where('link_table', 't_account')->where('link_id', $accountId)))->get()->groupBy(fn ($l) => $l->link_table . ':' . $l->link_id);
        $evOf = fn (string $t, int $id) => ($ev[$t . ':' . $id] ?? collect())->map(fn ($l) => ['id' => (int) $l->id, 'note' => $l->evidence_note, 'text' => $l->body ? mb_substr((string) $l->body, 0, 160) : null,
            'file' => $l->file_path ? ['name' => $l->file_name, 'url' => '/api/contacts/file/' . $l->id, 'image' => str_starts_with((string) $l->file_mime, 'image')] : null, 'at' => (string) $l->said_at])->values()->all();
        foreach ($chat as $l) $add(['kind' => 'chat', 'at' => (string) $l->said_at, 'icon' => $l->channel, 'title' => ($l->direction === 'IN' ? 'He said' : 'Said to him') . ' · ' . (Contacts::CHANNELS[$l->channel] ?? $l->channel),
            'text' => $l->body, 'file' => $l->file_path ? ['name' => $l->file_name, 'url' => '/api/contacts/file/' . $l->id, 'image' => str_starts_with((string) $l->file_mime, 'image')] : null, 'is_evidence' => (bool) $l->f_evidence,
            'sub' => $l->f_evidence ? 'Evidence' . ($l->evidence_note ? ': ' . $l->evidence_note : '') : null]);

        // what the tool sent him and what he wrote back
        foreach (DB::table('tm_messages')->where('direction', 'OUT')->where(fn ($w) => $w->where('fk_id_account', $accountId)->when($users, fn ($x) => $x->orWhereIn('user_id', $users)))->orderByDesc('id')->limit(200)
            ->get(['id', 'channel', 'subject', 'text', 'status', 'created_at', 'sent_at', 'read_at', 'error']) as $m)
            $add(['kind' => 'message', 'at' => (string) $m->created_at, 'icon' => $m->channel, 'title' => 'Sent by the tool · ' . (MessageLog::CHANNELS[$m->channel] ?? $m->channel), 'text' => ($m->subject ? $m->subject . ' – ' : '') . MessageLog::clean($m->text, $money),
                'sub' => $m->status === 'FAILED' ? 'Not sent: ' . $m->error : ($m->read_at ? 'Read ' . substr((string) $m->read_at, 0, 16) : ucfirst(strtolower((string) $m->status)))]);
        foreach (DB::table('wa_inbound')->where('fk_id_account', $accountId)->orderByDesc('id')->limit(200)->get(['id', 'body', 'status', 'action', 'received_at']) as $m)
            $add(['kind' => 'message', 'at' => (string) $m->received_at, 'icon' => 'WHATSAPP', 'title' => 'He wrote on WhatsApp', 'text' => MessageLog::clean($m->body, $money), 'sub' => $m->action ? 'Did: ' . $m->action : null]);

        // documents on his record (contract, ID, signed papers…)
        $keys = array_values(array_unique(array_filter(['t_account', RecordService::formOfTable('t_account')])));
        foreach (DB::table('sys_document_links as l')->join('sys_documents as d', 'd.id', '=', 'l.fk_id_document')->leftJoin('cat_doc_types as t', 't.id', '=', 'd.fk_id_doc_type')
            ->whereIn('l.entity', $keys)->where('l.entity_id', $accountId)->where('d.status', 'ACTIVE')->orderByDesc('d.id')->get(['d.id', 'd.title', 'd.drive_url', 'd.d_doc', 'd.created_at', 'd.notes', 't.doc_type_name as type']) as $d)
            $add(['kind' => 'document', 'at' => (string) ($d->d_doc ?: $d->created_at), 'icon' => 'DOC', 'title' => ($d->type ?: 'Document') . ' · ' . $d->title, 'text' => $d->notes, 'url' => $d->drive_url, 'is_evidence' => true]);

        // partner agreements and their evidence
        if (\Illuminate\Support\Facades\Schema::hasTable('fin_investor_agreements')) foreach (DB::table('fin_investor_agreements')->where('investor_id', $accountId)->orderByDesc('effective_from')->get() as $a)
            $add(['kind' => 'agreement', 'at' => (string) ($a->effective_from ?: $a->created_at), 'icon' => 'AGREE', 'title' => 'Partner agreement · ' . ucfirst(strtolower((string) $a->partner_type)) . ' · ' . strtolower((string) $a->status),
                'text' => trim(($money && $a->profit_share_pct !== null ? 'Profit share ' . (float) $a->profit_share_pct . ' %' : '') . ($money && $a->capital_amount ? ' · capital ' . number_format((float) $a->capital_amount, 2) : '') . ' · from ' . $a->effective_from . ($a->effective_to ? ' to ' . $a->effective_to : ''), ' ·'),
                'url' => '#/rec/fin_investor_agreements/' . $a->id, 'evidence' => $evOf('fin_investor_agreements', (int) $a->id), 'about' => ['table' => 'fin_investor_agreements', 'id' => (int) $a->id]]);

        // job / salary terms and their evidence
        foreach (DB::table('t_account_job_history')->where('fk_id_account', $accountId)->orderByDesc('d_job_start_date')->get() as $j)
            $add(['kind' => 'job', 'at' => (string) ($j->d_job_start_date ?: ''), 'icon' => 'JOB', 'title' => 'Job' . ($j->d_end_date ? ' (ended ' . $j->d_end_date . ')' : ((int) $j->f_active ? ' · now' : '')),
                'text' => trim(($money && $j->salary !== null ? 'Salary ' . number_format((float) $j->salary, 2) . ($j->salary_date ? ' · paid on ' . $j->salary_date : '') : '') . ($money && $j->share_percentage ? ' · share ' . (float) $j->share_percentage . ' %' : '') . ($j->d_contract_renewal_date ? ' · renew ' . $j->d_contract_renewal_date : ''), ' ·') ?: null,
                'evidence' => $evOf('t_account_job_history', (int) $j->id), 'about' => ['table' => 't_account_job_history', 'id' => (int) $j->id]]);

        // his tasks (owned by his login, or about him)
        foreach (DB::table('tasks')->where(fn ($w) => $w->when($users, fn ($x) => $x->whereIn('owner_user_id', $users))->orWhere(fn ($x) => $x->where('linked_module', 't_account')->where('linked_record_id', $accountId)))
            ->whereNull('rule_code')->orderByDesc('id')->limit(100)->get(['id', 'title', 'status', 'due_at', 'created_at', 'done_at']) as $t)
            $add(['kind' => 'task', 'at' => (string) $t->created_at, 'icon' => 'TASK', 'title' => TaskFlow::ref((int) $t->id) . ' · ' . $t->title, 'text' => 'Due ' . substr((string) $t->due_at, 0, 10) . ' · ' . strtolower((string) $t->status) . ($t->done_at ? ' ' . substr((string) $t->done_at, 0, 10) : ''),
                'url' => '#/task/' . $t->id, 'evidence' => $evOf('tasks', (int) $t->id), 'about' => ['table' => 'tasks', 'id' => (int) $t->id]]);

        usort($items, fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']));
        $about = [['t_account', $accountId, 'Himself (' . trim($p->first_name . ' ' . $p->sur_name) . ')']];
        foreach ($items as $i) if (! empty($i['about'])) $about[] = [$i['about']['table'], $i['about']['id'], $i['title']];
        return ['person' => ['id' => $accountId, 'name' => trim($p->first_name . ' ' . $p->sur_name), 'code' => $p->account_code ?? null], 'items' => $items, 'kinds' => self::KINDS,
            'counts' => collect($items)->countBy('kind')->all() + ['evidence' => collect($items)->filter(fn ($i) => ($i['is_evidence'] ?? false) || ! empty($i['evidence']))->count()],
            'about' => array_map(fn ($a) => ['table' => $a[0], 'id' => $a[1], 'label' => $a[2]], $about), 'can_add' => MessageLog::boss($u)];
    }
}
