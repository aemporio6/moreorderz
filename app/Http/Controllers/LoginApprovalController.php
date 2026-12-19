<?php

namespace App\Http\Controllers;

use App\Services\LoginApproval;
use App\Services\SecretLock;
use Illuminate\Http\Request;

/** Owner 06-12: Setup › Login approvals – open requests, every login's state, Approve / Refuse / Stop. Only the real Owner. */
class LoginApprovalController extends Controller
{
    private function owner(Request $r): void { if (! SecretLock::realOwner($r->user())) abort(403, 'Only the Owner approves sign-ins.'); }

    public function page(Request $r) { $this->owner($r); LoginApproval::sweep(); return LoginApproval::page((int) ($r->user()->fk_id_ent ?: 1)); }

    public function decide(Request $r, int $id, string $what)
    {
        $this->owner($r);
        try {
            if ($what === 'approve' && ($uid = (int) \Illuminate\Support\Facades\DB::table('sys_login_requests')->where('id', $id)->value('user_id'))) \App\Services\SelfSignup::settle($uid, $r->input('role') ?: null, (bool) $r->input('view_only', false), $r->user(), $r->input('person') ?: null);      // a self-made login: the role the Owner gives
            return LoginApproval::decide($id, $what === 'approve', $r->user(), 'APP');
        } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function stop(Request $r, int $id)
    {
        $this->owner($r);
        try { return LoginApproval::stop($id, $r->user(), 'APP'); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }
}
