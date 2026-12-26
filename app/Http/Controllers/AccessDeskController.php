<?php

namespace App\Http\Controllers;

use App\Services\AccessDesk;
use App\Services\AccessMoved;
use App\Services\Perm;
use App\Services\PersonActivity;
use App\Services\SecretLock;
use Illuminate\Http\Request;

/** Owner 26-12 16:21: people and access on one page. Everything asks for the key to the rights; what a person did is for the real Owner only. */
class AccessDeskController extends Controller
{
    private function may(Request $r): void { Perm::need($r->user(), 'admin.permissions'); abort_if((bool) Perm::viewing(), 403, 'You are looking as another role. Go back to yourself first.'); }

    private function run(callable $fn)
    {
        try { $x = $fn(); return is_array($x) && isset($x['need']) ? response()->json($x, 428) : $x; }
        catch (AccessMoved $e) { return response()->json(['message' => $e->getMessage(), 'moved' => true], 409); }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        catch (\Illuminate\Auth\Access\AuthorizationException $e) { return response()->json(['message' => $e->getMessage()], 403); }
    }

    public function board(Request $r) { $this->may($r); return AccessDesk::board($r->user()); }
    public function person(Request $r, int $id) { $this->may($r); return $this->run(fn () => AccessDesk::full($id)); }

    private const EACH = ['rights' => 'array|max:400', 'rights.*' => 'boolean', 'scopes' => 'array', 'scopes.*' => 'array|max:2000', 'scopes.*.*' => 'integer', 'until' => 'nullable|date_format:Y-m-d', 'view_only' => 'boolean', 'outside' => 'boolean'];

    public function save(Request $r)
    {
        $this->may($r); $rules = ['changes' => 'required|array|min:1|max:200', 'changes.*.id' => 'required|integer', 'changes.*.stamp' => 'nullable|string|max:20', 'changes.*.role' => 'string|max:40', 'changes.*.approve_limit' => 'nullable|numeric|min:0|max:100000000', 'changes.*.may_reveal' => 'boolean',
            'changes.*.ticks' => 'array', 'changes.*.ticks.*' => 'boolean', 'changes.*.see' => 'array', 'changes.*.see.*' => 'boolean', 'changes.*.approvals' => 'array', 'changes.*.approvals.*' => 'boolean', 'changes.*.options' => 'array', 'changes.*.options.*' => 'string|max:40', 'changes.*.look' => 'array|max:2000', 'changes.*.look.*' => 'integer', 'changes.*.jobs' => 'array|max:200', 'changes.*.jobs.*' => 'nullable|string|max:40', 'risk_confirm' => 'nullable|string|max:80'];
        foreach (self::EACH as $k => $v) $rules['changes.*.' . $k] = $v;
        $r->validate($rules); $keys = array_flip(['id', 'stamp', 'role', 'rights', 'ticks', 'see', 'approvals', 'until', 'approve_limit', 'view_only', 'may_reveal', 'scopes', 'options', 'outside', 'look', 'jobs']);
        $c = array_map(fn ($x) => array_intersect_key((array) $x, $keys), (array) $r->input('changes'));      // names of rights have dots – taken as they came, checked in the service
        return $this->run(fn () => AccessDesk::save($c, $r->user(), $r->input('risk_confirm')));
    }

    public function create(Request $r)
    {
        $this->may($r); $rules = ['name' => 'required|string|max:120', 'login' => 'required|email|max:100', 'role' => 'required|string|max:40', 'company' => 'required|integer|exists:t_enterprise,id', 'like' => 'nullable|integer', 'invite' => 'boolean'] + self::EACH;
        $r->validate($rules, ['login.email' => 'Write a full e-mail, for example name@example.com.']);
        if ($r->boolean('outside') && ! $r->input('until')) return response()->json(['message' => 'A person from outside always has an end date.'], 422);
        $d = array_intersect_key($r->all(), array_flip(['name', 'login', 'role', 'company', 'like', 'invite', 'rights', 'scopes', 'until', 'view_only', 'outside', 'look']));
        return $this->run(fn () => AccessDesk::create($d, $r->user(), $r->ip(), $r->input('risk_confirm')));
    }

    public function act(Request $r) { $this->may($r); $d = $r->validate(['what' => 'required|string|max:10', 'id' => 'required|integer', 'x' => 'nullable|string|max:600', 'risk_confirm' => 'nullable|string|max:80']); return $this->run(fn () => AccessDesk::act($d['what'], (int) $d['id'], (string) ($d['x'] ?? ''), $r->user(), $d['risk_confirm'] ?? null)); }
    public function stop(Request $r) { $this->may($r); $d = $r->validate(['ids' => 'required|array|min:1|max:200', 'ids.*' => 'integer']); return $this->run(fn () => AccessDesk::stop($d['ids'], $r->user())); }
    public function open(Request $r, int $id) { $this->may($r); return $this->run(fn () => AccessDesk::open($id, $r->user())); }
    public function undo(Request $r, int $id) { $this->may($r); return $this->run(fn () => AccessDesk::undo($id, $r->user())); }

    public function did(Request $r, int $id)
    {
        $this->may($r); if (! SecretLock::realOwner($r->user())) return response()->json(['message' => 'Only the Owner sees what a person did.'], 403);
        $d = $r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'kind' => 'nullable|string|max:12', 'q' => 'nullable|string|max:80', 'before' => 'nullable|string|max:19']);
        return $this->run(fn () => PersonActivity::did($id, $d));
    }

    /** Parts 2 and 3: why he may or may not, the sentence that fills the form, who works at a shop, can he do this task */
    public function why(Request $r, int $id) { $this->may($r); $d = $r->validate(['code' => 'required|string|max:120']); return $this->run(fn () => AccessDesk::why($id, $d['code'])); }
    public function words(Request $r) { $this->may($r); $d = $r->validate(['text' => 'required|string|max:400']); return $this->run(fn () => \App\Services\AccessWords::read($d['text'], $r->user())); }
    public function shop(Request $r, int $id) { $this->may($r); return $this->run(fn () => AccessDesk::shop($id)); }
    public function task(Request $r, int $id) { $this->may($r); $t = \Illuminate\Support\Facades\DB::table('tasks')->where('id', $id)->first() ?? abort(404, 'Task not found.'); return ['can' => AccessDesk::task($t)]; }
    public function about(Request $r, int $id) { $this->may($r); return $this->run(fn () => ['has' => PersonActivity::has($id), 'needs' => PersonActivity::needs($id)]); }
    public function outsideAdd(Request $r, int $id) { $this->may($r); $d = $r->validate(['place' => 'required|string|max:120', 'may' => 'nullable|string|max:190', 'since' => 'nullable|date_format:Y-m-d']); return $this->run(fn () => AccessDesk::outsideAdd($id, $d['place'], $d['may'] ?? null, $d['since'] ?? null, $r->user())); }
    public function outsideBack(Request $r, int $id) { $this->may($r); return $this->run(fn () => AccessDesk::outsideBack($id, $r->boolean('back', true), $r->user())); }
}
