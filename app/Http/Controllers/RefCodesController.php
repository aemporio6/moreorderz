<?php

namespace App\Http\Controllers;

use App\Services\RefCodes;
use Illuminate\Http\Request;

/** Phase 13.7: the reference-code book (3-letter code + meaning of every list value and reference). Everybody reads it; the register keepers change codes. */
class RefCodesController extends Controller
{
    public function index(Request $r) { return RefCodes::book($r->only(['q', 'list']), $r->user()); }
    public function map() { return RefCodes::map(); }
    public function save(Request $r, string $src, int $id)
    {
        try { return RefCodes::save($r->user(), $src === 'ref' ? 'ref' : 'opt', $id, $r->only(['code', 'meaning'])); }
        catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }
}
