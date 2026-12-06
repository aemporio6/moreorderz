<?php

namespace App\Http\Controllers;

use App\Services\RiskMap;
use App\Services\SecretLock;
use Illuminate\Http\Request;

/** Phase 11.1 / 11.2: risk map, visits to high-risk screens. */
class RiskController extends Controller
{
    public function visit(Request $r)
    {
        $v = $r->validate(['route' => 'required|string|max:190', 'title' => 'nullable|string|max:190', 'id' => 'nullable|integer', 'seconds' => 'nullable|integer']);
        if (! empty($v['id'])) { RiskMap::left($r->user(), (int) $v['id'], (int) ($v['seconds'] ?? 0)); return ['ok' => true]; }
        return ['id' => RiskMap::visit($r->user(), $v['route'], (string) ($v['title'] ?? ''), $r->ip()), 'level' => RiskMap::level($v['route'])];
    }

    public function page(Request $r) { if (! SecretLock::realOwner($r->user())) abort(403, 'Only the Owner.'); return RiskMap::page((int) $r->query('days', 7)); }

    public function set(Request $r)
    {
        $v = $r->validate(['key' => 'required|string|max:190', 'level' => 'nullable|string|max:8']);
        try { return RiskMap::setLevel($v['key'], $v['level'] ?? null, $r->user()); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function evidence(Request $r)
    {
        $v = $r->validate(['route' => 'required|string|max:190', 'key' => 'nullable|string|max:80', 'id' => 'nullable|integer', 'image' => 'required|string|max:6000000']);
        try { return ['id' => RiskMap::evidence($r->user(), $v['route'], $v['key'] ?? null, isset($v['id']) ? (int) $v['id'] : null, $v['image'], $r->ip())]; }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function picture(Request $r, int $id)
    {
        if (! SecretLock::realOwner($r->user())) abort(403);
        $f = \Illuminate\Support\Facades\DB::table('sys_risk_evidence')->where('id', $id)->value('file'); if (! $f || ! \Illuminate\Support\Facades\Storage::disk('local')->exists($f)) abort(404);
        return response()->file(\Illuminate\Support\Facades\Storage::disk('local')->path($f), ['Cache-Control' => 'private, max-age=3600']);
    }

    /** Phase 11.4: the Owner's Risk activity page (real Owner only). */
    public function activity(\Illuminate\Http\Request $r)
    {
        if (! \App\Services\SecretLock::realOwner($r->user())) return response()->json(['message' => 'Only the Owner sees the risk activity.'], 403);
        return \App\Services\RiskActivity::page((int) $r->query('days', 7));
    }

    /** Phase 11.10: each screen opened counts as use of its area (for the monthly access review). */
    public function areaUse(\Illuminate\Http\Request $r) { return ['area' => \App\Services\AccessReview::touch($r->user(), (string) $r->input('route', ''))]; }

    /** Phase 11.10: one press – an unused area goes away (Owner only). */
    public function reviewApply(\Illuminate\Http\Request $r)
    {
        if (! \App\Services\SecretLock::realOwner($r->user())) return response()->json(['message' => 'Only the Owner decides the access review.'], 403);
        try { \App\Services\AccessReview::apply((int) $r->input('user_id'), (string) $r->input('area'), $r->user(), (string) $r->input('to', 'hidden')); return ['message' => 'Removed – written in his history.']; }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }
}
