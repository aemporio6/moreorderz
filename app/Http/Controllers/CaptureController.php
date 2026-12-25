<?php

namespace App\Http\Controllers;

use App\Services\Context;
use App\Services\Finder;
use App\Services\Intake;
use App\Services\Perm;
use App\Services\RecordService;
use App\Services\Registry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * THE BIG PLAN 2.1: the capture screen's server – one door for every way in (the tool's own #/capture, the phone, the Chrome extension
 * through the device door "Authorization: Device …"). What comes in is read and understood by Import anything (Intake: OCR text from the
 * device, kind, supplier, PO, amount, date, references, learned places) and placed with one press: Do it (on the record), Keep it (waits
 * under "To place"), or + Add a new record of the chosen kind and put it there. Every answer carries the link to where it went.
 */
class CaptureController extends Controller
{
    /** The kinds of place a capture can go (dropdown): label → table (the form is found from the table). */
    public const KINDS = [
        'Purchase order' => 't_src_po', 'Order (sale)' => 't_sales', 'Product' => 't_product_vendors', 'Supplier' => 't_src_suppliers', 'Cycle' => 't_src_cycles',
        'Supplier payment' => 't_src_payments', 'Shipment' => 't_src_shipments', 'Expense' => 'fin_expenses', 'Customer case' => 't_sale_order_reminders',
        'Task' => 'tasks', 'Person / company' => 't_account', 'Document' => 'sys_documents',
    ];

    /** Kinds that can be made right here from a name (the others open their form in the tool). */
    public const ADD_HERE = ['t_src_suppliers', 't_product_vendors', 'tasks', 't_account', 't_src_cycles'];

    private function ent(): int { return (int) Context::ent(); }
    private function wrap($res, Request $r) { return $r->attributes->get('device') ? DeviceController::cors($res) : $res; }
    private function run(Request $r, callable $fn)
    {
        try { $res = response()->json($fn()); } catch (\InvalidArgumentException $e) { $res = response()->json(['message' => $e->getMessage()], 422); }
        catch (\Illuminate\Validation\ValidationException $e) { $res = response()->json(['message' => collect($e->errors())->flatten()->first() ?: 'Not saved.', 'errors' => $e->errors()], 422); }
        return $this->wrap($res, $r);
    }
    private function may(Request $r): void
    {
        $u = $r->user(); abort_unless($u && (Perm::has($u, 'buying.SEE') || Perm::has($u, 'money.SEE') || Perm::has($u, 'orders.SEE') || Perm::has($u, 'stock.SEE')), 403, 'You do not have the right to bring things in – ask the Owner.');
    }
    private function source(Request $r): string
    {
        $d = $r->attributes->get('device'); if ($d) return $d->kind === 'CHROME' ? 'CHROME' : 'PHONE';
        return in_array($s = strtoupper((string) $r->input('source', 'CAPTURE')), ['SHARE', 'SCREENSHOT', 'CAPTURE'], true) ? $s : 'CAPTURE';
    }
    private function base(): string { return rtrim((string) config('app.url'), '/'); }

    /** The kinds for the dropdown, only those the person may add to / see. */
    public function kinds(Request $r)
    {
        $this->may($r); $u = $r->user(); $out = [];
        foreach (self::KINDS as $label => $table) { $form = RecordService::formOfTable($table); if (! $form || ! Perm::has($u, "form:$form:VIEW")) continue; $out[] = ['label' => $label, 'form' => $form, 'add' => Perm::has($u, "form:$form:ADD"), 'add_here' => in_array($table, self::ADD_HERE, true)]; }
        return $this->wrap(response()->json(['kinds' => $out]), $r);
    }

    /** Something comes in: files (with the text the device read), or words / a number / a chat, or a link. */
    public function take(Request $r)
    {
        $this->may($r);
        return $this->run($r, function () use ($r) {
            $u = $r->user(); $ent = $this->ent(); $src = $r->attributes->get('device') && $r->boolean('list') ? 'PHONE_LIST' : $this->source($r);      // owner 24-12: papers of the phone's list wait for his OK
            $out = []; $err = [];
            foreach (array_values((array) $r->file('files', [])) as $i => $f) {
                try { $out[] = Intake::take($ent, $u, (string) file_get_contents($f->getRealPath()), (string) $f->getClientOriginalName(), $src, null, $r->input("texts.$i"), $r->input("readers.$i")); }
                catch (\InvalidArgumentException $e) { $err[] = $e->getMessage(); }
            }
            if (trim((string) $r->input('text', '')) !== '') { $t = (string) $r->input('text'); $out[] = Intake::take($ent, $u, $t, mb_substr(trim((string) $r->input('title', '')) ?: 'captured ' . date('Y-m-d H.i'), 0, 120) . '.txt', $src, $r->input('page') ? (string) $r->input('page') : null, $t, 'typed'); }
            if (($link = trim((string) $r->input('link', ''))) !== '') {
                $got = 0; try { foreach (Intake::fromLink($ent, $u, $link) as $x) { if (isset($x['error'])) $err[] = $x['error']; else { $out[] = $x; $got++; } } } catch (\InvalidArgumentException $e) { $err[] = $e->getMessage(); } catch (\Illuminate\Http\Client\ConnectionException|\Illuminate\Http\Client\RequestException $e) { $err[] = 'The page could not be reached.'; }
                if (! $got) { $out[] = Intake::take($ent, $u, $link, 'link ' . date('Y-m-d H.i') . '.txt', $src, $link, $link, 'link'); $err = ['The page of the link could not be read – the link itself is kept.']; }      // a link is never lost
            }
            if (! $out) throw new \InvalidArgumentException($err ? implode(' ', $err) : 'Nothing came in – choose a picture or file, or write something.');
            if ($d = $r->attributes->get('device')) DB::table('mo_intake')->whereIn('id', array_column($out, 'id'))->update(['device_id' => $d->id]);      // THE BIG PLAN 2.4: from which device
            return ['items' => $out, 'errors' => $err];
        });
    }

    /** The text was corrected on the screen (a figure, a name): read it again with the new words. */
    public function text(Request $r, int $id)
    {
        $this->may($r); $this->own($r, $id);
        DB::table('mo_intake')->where('id', $id)->update(['text' => mb_substr((string) $r->input('text'), 0, 200000), 'read_by' => 'corrected', 'updated_at' => now()]);
        return $this->wrap(response()->json(Intake::analyse($id)), $r);
    }

    /** Owner 25-12 16:35: sent by mistake – the phone takes back what this person sent, only while it still waits in "To place" (set aside, never destroyed). */
    public function back(Request $r, int $id)
    {
        $this->may($r); $this->own($r, $id);
        return $this->run($r, function () use ($r, $id) {
            $x = DB::table('mo_intake')->where('id', $id)->first(['status', 'user_id']);
            if ((int) $x->user_id !== (int) $r->user()->id) throw new \InvalidArgumentException('Somebody else brought this in – it stays.');
            if ($x->status === 'SKIPPED') return ['message' => 'Set aside.'];
            if ($x->status !== 'NEW') throw new \InvalidArgumentException('It was already placed in MoreOrderz, so it stays there. Take it off in MoreOrderz if it is wrong.');
            return Intake::decide($this->ent(), $id, ['action' => 'skip'], $r->user());
        });
    }

    /** Search the records of one kind (or of every kind) – as the person may see them. */
    /** The documents already on a record (for "replace") – names and dates only. */
    public function docs(Request $r)
    {
        $this->may($r); $e = (string) $r->query('entity', ''); $id = (int) $r->query('entity_id', 0); if ($e === '' || ! $id || ! Registry::exists($e)) return $this->wrap(response()->json(['items' => []]), $r);
        $rows = DB::table('sys_document_links as l')->join('sys_documents as d', 'd.id', '=', 'l.fk_id_document')->where('l.entity', $e)->where('l.entity_id', $id)->where('d.fk_id_ent', $this->ent())->orderByDesc('d.id')->limit(20)->get(['d.id', 'd.title', 'd.created_at']);
        return $this->wrap(response()->json(['items' => $rows->map(fn ($d) => ['id' => (int) $d->id, 'title' => (string) $d->title, 'at' => substr((string) $d->created_at, 0, 10)])->all()]), $r);
    }

    public function find(Request $r)
    {
        $this->may($r); $q = trim((string) $r->query('q', '')); $form = (string) $r->query('kind', '');
        if (mb_strlen($q) < 2) {      // owner 05-12 00:03 (better than MY TOOL): with a kind chosen and nothing typed, every record of that kind – newest first – is listed
            if ($form === '' || ! ($t = Registry::table($form))) return $this->wrap(response()->json(['items' => []]), $r);
            try { $pk = Registry::pk($t); $x = DB::table($t . ' as t'); if (Registry::hasColumn($t, 'fk_id_ent')) $x->whereIn('t.fk_id_ent', [0, $this->ent()]); if (Registry::hasColumn($t, 'f_active')) $x->where(fn ($w) => $w->whereNull('t.f_active')->orWhere('t.f_active', 1));
                $lab = Registry::labelExpr($t) ?: ('t.' . (Registry::labelColumn($t) ?: $pk));      /* owner 10-12: the paper's face, not its bare number */
                $rows = $x->orderByDesc('t.' . $pk)->limit(40)->get(['t.' . $pk . ' as id', DB::raw("$lab as lbl")]);
                $kind = (string) (Registry::fields($form)[0]['form_title'] ?? $form);
                return $this->wrap(response()->json(['items' => $rows->map(fn ($w) => ['entity' => $form, 'entity_id' => (int) $w->id, 'title' => (string) ($w->lbl ?: '#' . $w->id), 'sub' => '', 'kind' => $kind])->all(), 'recent' => true]), $r);
            } catch (\Throwable $e) { return $this->wrap(response()->json(['items' => []]), $r); }
        }
        $items = [];
        if ($form !== '' && ($t = Registry::table($form)) && ($le = Registry::labelExpr($t))) {      /* owner 10-12: inside one kind, any part of the face finds it – "247", "9193", the supplier, the goods */
            try { $pk = Registry::pk($t); $x = DB::table($t . ' as t'); if (Registry::hasColumn($t, 'fk_id_ent')) $x->whereIn('t.fk_id_ent', [0, $this->ent()]);
                foreach (array_filter(preg_split('/\s+/', $q)) as $w) $x->whereRaw("REPLACE($le, ',', '') LIKE ?", ['%' . str_replace(',', '', addcslashes($w, '%_\\')) . '%']);
                $kind = (string) (Registry::fields($form)[0]['form_title'] ?? $form);
                foreach ($x->orderByDesc('t.' . $pk)->limit(15)->get(['t.' . $pk . ' as id', DB::raw("$le as lbl")]) as $w) $items[] = ['entity' => $form, 'entity_id' => (int) $w->id, 'title' => (string) $w->lbl, 'sub' => '', 'kind' => $kind];
            } catch (\Throwable $e) { report($e); }
        }
        $f = Finder::find($q, $r->user(), 40, 'records');
        foreach ($f['groups'] ?? [] as $g) foreach ($g['items'] ?? [] as $i) {
            if (! preg_match('~^#/rec/([\w-]+)/(\d+)~', (string) ($i['url'] ?? ''), $m)) continue;
            if ($form !== '' && $m[1] !== $form) continue;
            if (collect($items)->contains(fn ($x) => $x['entity'] === $m[1] && $x['entity_id'] === (int) $m[2])) continue;
            $items[] = ['entity' => $m[1], 'entity_id' => (int) $m[2], 'title' => (string) $i['title'], 'sub' => (string) ($i['sub'] ?? ''), 'kind' => (string) (Registry::fields($m[1])[0]['form_title'] ?? $m[1])];
        }
        return $this->wrap(response()->json(['items' => array_slice($items, 0, 15)]), $r);
    }

    /** Do it (on a record) · Keep it (waits under "To place") – with the link to where it went. */
    public function place(Request $r, int $id)
    {
        $this->may($r); $this->own($r, $id);
        return $this->run($r, function () use ($r, $id) {
            $act = (string) $r->input('action', 'attach');
            if (! in_array($act, ['attach', 'vault', 'keep'], true)) throw new \InvalidArgumentException('A capture only attaches (evidence, document, note) – it never changes a record by itself. Open the tool for anything else.');      // THE BIG PLAN 2.4
            if ($act === 'keep') return ['message' => 'Kept – it waits under "To place" (Import anything) until you put it somewhere.', 'link' => $this->base() . '/#/import', 'kept' => true];
            if ($act === 'attach' && \App\Services\Registry::table((string) $r->input('entity')) === 't_product_vendors' && preg_match('~^image/~', (string) \Illuminate\Support\Facades\DB::table('mo_intake')->where('id', $id)->value('mime'))) $act = 'vault';      // 8.2e a picture put on a product goes into its vault (Product images) – from the phone, the extension, the Capture screen
            $res = Intake::decide($this->ent(), $id, ['action' => $act === 'vault' ? 'vault' : 'attach', 'entity' => (string) $r->input('entity'), 'entity_id' => (int) $r->input('entity_id'), 'kind' => $r->input('kind'), 'category' => $r->input('category')], $r->user());
            $entity = (string) $r->input('entity'); $eid = (int) $r->input('entity_id');
            if (! empty($res['document'])) {      // the name it carries on the record; "replace" takes the place of an older document there (the older one stays in Documents)
                $label = trim((string) $r->input('label', '')); if ($label !== '') DB::table('sys_documents')->where('id', (int) $res['document'])->update(['title' => mb_substr($label, 0, 200)]);
                $old = (int) $r->input('replace', 0); if ($old && $old !== (int) $res['document'] && DB::table('sys_document_links')->where(['fk_id_document' => $old, 'entity' => $entity, 'entity_id' => $eid])->exists()) {
                    DB::table('sys_document_links')->where(['fk_id_document' => $old, 'entity' => $entity, 'entity_id' => $eid])->delete(); DB::table('sys_documents')->where('id', (int) $res['document'])->update(['fk_id_previous' => $old]);
                    \App\Services\Audit::log('sys_documents', (int) $res['document'], 'UPDATE', ['replaced' => [$old, (int) $res['document']], 'on' => "$entity #$eid"], 'Capture – replaced the older document', $this->ent()); $res['message'] = 'Put on the record in place of the older document (that one stays in Documents).'; }
            }
            return $res + ['link' => $this->base() . "/#/rec/$entity/$eid", 'where' => RecordService::refText($entity, $eid)];
        });
    }

    /** + Add: a new record of the chosen kind, named here, and the capture put on it – when the kind needs more than a name, the tool's form opens instead. */
    public function add(Request $r, int $id)
    {
        $this->may($r); $this->own($r, $id);
        return $this->run($r, function () use ($r, $id) {
            $form = (string) $r->input('kind'); $name = trim((string) $r->input('name'));
            $table = Registry::table($form); if (! $table || ! in_array($table, self::KINDS, true)) throw new \InvalidArgumentException('Choose what to add.');
            if (! Perm::has($r->user(), "form:$form:ADD")) throw new \InvalidArgumentException('You cannot add this kind of record – ask the Owner.');
            if ($name === '') throw new \InvalidArgumentException('Write its name first.');
            if (! in_array($table, self::ADD_HERE, true)) return ['open' => $this->base() . "/#/rec/$form/new", 'needs_form' => true, 'message' => 'A new ' . strtolower((string) (Registry::fields($form)[0]['form_title'] ?? 'record')) . ' is made with its full form in the tool – the capture waits under "To place".'];
            $text = collect(Registry::fields($form))->filter(fn ($f) => $f['type'] === 'text' && ! $f['readonly'] && $f['column_name'] && ! str_starts_with((string) $f['default_rule'], 'numbering:'));
            $field = $text->first(fn ($f) => preg_match('/name|title/i', $f['column_name'] . ' ' . $f['label'])) ?? $text->first(fn ($f) => $f['required']);
            if (! $field) return ['open' => $this->base() . "/#/rec/$form/new", 'message' => 'This kind needs its full form – open it in the tool.'];
            try { $s = RecordService::save($form, [$field['field_name'] => $name], null, ['no_undo' => true]); }
            catch (\Illuminate\Validation\ValidationException $e) { return ['open' => $this->base() . '/#/import', 'message' => 'A new ' . strtolower((string) (Registry::fields($form)[0]['form_title'] ?? 'record')) . ' needs more than a name (' . implode(', ', array_keys($e->errors())) . ') – it waits under "To place"; make it there with its form.', 'needs_form' => true]; }
            $res = Intake::decide($this->ent(), $id, ['action' => 'attach', 'entity' => $form, 'entity_id' => (int) $s['id']], $r->user());
            return $res + ['made' => (int) $s['id'], 'link' => $this->base() . "/#/rec/$form/{$s['id']}", 'where' => RecordService::refText($form, (int) $s['id']), 'message' => 'Made ' . RecordService::refText($form, (int) $s['id']) . ' and put it there.'];
        });
    }

    /** THE BIG PLAN 2.4: the Capture log and the answer on a captured amount. */
    public function log(Request $r) { return \App\Services\CaptureLog::list($r->user(), $this->ent(), $r->only(['person', 'from', 'day', 'status'])); }
    public function money(Request $r, int $id) { return $this->run($r, fn () => \App\Services\CaptureLog::money($r->user(), $this->ent(), $id, (string) $r->input('state'))); }

    private function own(Request $r, int $id): void
    {
        abort_unless(DB::table('mo_intake')->where('id', $id)->where('fk_id_ent', $this->ent())->exists(), 404);
    }
}
