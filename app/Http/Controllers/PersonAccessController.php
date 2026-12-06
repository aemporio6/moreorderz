<?php

namespace App\Http\Controllers;

use App\Services\Perm;
use App\Services\PersonAccessPage;
use Illuminate\Http\Request;

/** Phase 13.1 / 13.2: the people list with filters and each person's own access page (Owner's right "admin.permissions"). */
class PersonAccessController extends Controller
{
    public function people(Request $r) { Perm::need($r->user(), 'admin.permissions'); return PersonAccessPage::people(); }

    public function page(Request $r, int $id)
    {
        Perm::need($r->user(), 'admin.permissions');
        try { return PersonAccessPage::page($id); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 404); }
    }

    public function scope(Request $r, int $id)
    {
        Perm::need($r->user(), 'admin.permissions');
        $d = $r->validate(['kind' => 'required|in:COMPANY,SHOP,BANK', 'ids' => 'present|array', 'ids.*' => 'integer']);
        try { return PersonAccessPage::saveScope($id, $d['kind'], $d['ids'], $r->user()) + ['message' => 'Saved – written in his history.']; }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }
}
