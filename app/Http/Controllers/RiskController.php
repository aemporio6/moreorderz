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
}
