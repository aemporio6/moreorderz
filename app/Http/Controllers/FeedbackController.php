<?php

namespace App\Http\Controllers;

use App\Services\Feedback;
use Illuminate\Http\Request;

/** Phase 13.2b: the team's feedback – everybody may write and see his own; the Owner sees all and moves them on. */
class FeedbackController extends Controller
{
    private function run(callable $f) { try { return $f(); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }
    public function store(Request $r) { $r->validate(['text' => 'required|string|max:5000', 'picture' => 'nullable|string|max:4500000']); return $this->run(fn () => Feedback::create($r->user(), $r->only(['kind', 'urgency', 'text', 'expected', 'details', 'route', 'screen', 'record', 'size', 'picture']))); }
    public function meta() { return ['kinds' => Feedback::KINDS, 'urgency' => Feedback::URGENCY, 'fields' => Feedback::FIELDS]; }
    public function index(Request $r) { return Feedback::list($r->user(), $r->only(['status', 'kind', 'user', 'q'])); }
    public function move(Request $r, int $id) { return $this->run(fn () => Feedback::move($r->user(), $id, (string) $r->input('to'), $r->input('note'), $r->input('commit'))); }
    public function picture(Request $r, int $id) { try { return response()->file(Feedback::picture($r->user(), $id)); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 404); } }
}
