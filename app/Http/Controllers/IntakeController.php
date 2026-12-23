<?php

namespace App\Http\Controllers;

use App\Services\Context;
use App\Services\Intake;
use App\Services\Perm;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Owner 26-11 22:28: the one importer – take anything in, list it, do what was chosen, serve the kept file. */
class IntakeController extends Controller
{
    private function ent(): int { return (int) Context::ent(); }
    private function run(callable $fn) { try { return $fn(); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    private function may(Request $r): void { $u = $r->user(); abort_unless(Perm::has($u, 'buying.SEE') || Perm::has($u, 'money.SEE') || Perm::has($u, 'orders.SEE') || Perm::has($u, 'stock.SEE'), 403, 'You do not have the right to import – ask the Owner.'); }

    public function index(Request $r) { $this->may($r); return Intake::list($this->ent(), strtoupper((string) $r->query('status', 'NEW')), $r->filled('ctx_entity') ? ['entity' => (string) $r->query('ctx_entity'), 'id' => (int) $r->query('ctx_id')] : null); }

    /** files[] (with texts[i] = what the browser read, readers[i]), or text (a pasted table / words), or link. */
    public function take(Request $r)
    {
        $this->may($r); $u = $r->user(); $ent = $this->ent(); $out = []; $err = [];
        $ctx = $r->filled('ctx_entity') ? ['entity' => (string) $r->input('ctx_entity'), 'id' => (int) $r->input('ctx_id')] : null;      // filed from a record
        foreach (array_values((array) $r->file('files', [])) as $i => $f) {
            try { $out[] = Intake::take($ent, $u, (string) file_get_contents($f->getRealPath()), (string) $f->getClientOriginalName(), (string) ($r->input("sources.$i") ?: 'UPLOAD'), null, $r->input("texts.$i"), $r->input("readers.$i"), $ctx); }
            catch (\InvalidArgumentException $e) { $err[] = $e->getMessage(); }
        }
        if (trim((string) $r->input('text', '')) !== '') { $t = (string) $r->input('text'); try { $out[] = Intake::take($ent, $u, $t, 'pasted ' . date('Y-m-d H.i') . (preg_match('/\t/', $t) ? '.tsv' : '.txt'), $r->input('source') === 'SHARE' ? 'SHARE' : 'PASTE', null, $t, 'pasted', $ctx); } catch (\InvalidArgumentException $e) { $err[] = $e->getMessage(); } }
        if (trim((string) $r->input('link', '')) !== '') { try { foreach (Intake::fromLink($ent, $u, (string) $r->input('link')) as $x) { if (isset($x['error'])) $err[] = $x['error']; else $out[] = $x; } } catch (\InvalidArgumentException $e) { $err[] = $e->getMessage(); } catch (\Illuminate\Http\Client\ConnectionException|\Illuminate\Http\Client\RequestException $e) { $err[] = 'The page of the link could not be reached – check the link, or save the file and drop it here.'; } }
        if (! $out && $err) return response()->json(['message' => implode(' ', $err)], 422);
        return ['items' => $out, 'errors' => $err];
    }

    public function decide(Request $r, int $id) { $this->may($r); return $this->run(fn () => Intake::decide($this->ent(), $id, $r->only(['action', 'entity', 'entity_id', 'category', 'screen', 'kind', 'marketplace']), $r->user())); }

    public function again(Request $r, int $id) { $this->may($r); abort_unless(DB::table('mo_intake')->where('id', $id)->where('fk_id_ent', $this->ent())->exists(), 404);
        if ($r->filled('text')) DB::table('mo_intake')->where('id', $id)->update(['text' => mb_substr((string) $r->input('text'), 0, 200000), 'read_by' => mb_substr((string) $r->input('reader', 'browser'), 0, 40)]);
        return Intake::analyse($id); }

    /** owner 11-12 12:50: the document desk – the paper and its form on one screen. */
    public function desk(Request $r, int $id) { $this->may($r); return \App\Services\DocDesk::open($this->ent(), $id); }
    public function grid(Request $r, int $id) { $this->may($r); return \App\Services\DocDesk::grid($this->ent(), $id); }
    /** owner 24-12: a table file is looked at before its own importer gets it – nothing is kept. */
    public function look(Request $r) { $f = $r->file('file'); abort_unless($f && $f->isValid(), 422, 'Choose the file.'); return \App\Services\FileLook::of($f->getRealPath(), (string) $f->getClientOriginalName(), (string) $r->input('place')); }
    /** owner 24-12: one Save for the whole paper – first look, then all of it together (one Undo). */
    public function all(Request $r, int $id) { $this->may($r); return $this->run(fn () => array_filter(\App\Services\PaperSave::plan($this->ent(), $id, $r->user(), $r->only(['other', 'rate'])), fn ($k) => $k[0] !== '_', ARRAY_FILTER_USE_KEY)); }
    public function allSave(Request $r, int $id) { $this->may($r); try { return $this->run(fn () => \App\Services\PaperSave::save($this->ent(), $id, $r->only(['sign', 'other', 'order', 'ship', 'cartons', 'company', 'rate', 'stages', 'orderx', 'shipx']), $r->user())); } catch (\RuntimeException $e) { if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface || $e instanceof \Illuminate\Http\Exceptions\HttpResponseException || $e instanceof \PDOException) throw $e; return response()->json(['message' => $e->getMessage()], 422); } }
    public function deskSave(Request $r, int $id) { $this->may($r); return $this->run(fn () => \App\Services\DocDesk::save($this->ent(), $id, $r->only(['fields', 'lines', 'kind', 'supplier', 'picks', 'extra', 'win', 'draft']), $r->user())); }
    public function file(Request $r, int $id)
    {
        $this->may($r); $x = DB::table('mo_intake')->where('id', $id)->where('fk_id_ent', $this->ent())->first(); abort_unless($x && $x->path && Storage::disk('local')->exists($x->path), 404);
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) $x->name);
        return response(Storage::disk('local')->get($x->path), 200, ['Content-Type' => $x->mime ?: 'application/octet-stream', 'Content-Disposition' => ($r->query('download') ? 'attachment' : 'inline') . '; filename="' . $safe . '"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "sandbox; default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'"]);
    }
}
