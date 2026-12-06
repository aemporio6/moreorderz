<?php

namespace App\Http\Controllers;

use App\Services\MessageLog;
use App\Services\WaChat;
use Illuminate\Http\Request;

/** Owner 06-12 20:38: the WhatsApp chat window – only a boss (Owner, Partner, Manager, not view-only) reads and writes it. */
class WaChatController extends Controller
{
    private function boss(Request $r): void { if (! MessageLog::boss($r->user()) || (int) ($r->user()->view_only ?? 0)) abort(403, 'Only the Owner, a Partner or a Manager uses the WhatsApp chat.'); }

    public function thread(Request $r, int $id) { $this->boss($r); try { return WaChat::thread($id); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 404); } }

    public function send(Request $r, int $id)
    {
        $this->boss($r); $v = $r->validate(['text' => 'required|string|max:4000']);
        try { return WaChat::send((int) ($r->user()->fk_id_ent ?: 1), $id, $v['text'], $r->user()); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function fresh(Request $r) { $this->boss($r); return WaChat::fresh((int) $r->query('after', 0)); }

    public function knock(Request $r, int $id) { $this->boss($r); try { return WaChat::knock((int) ($r->user()->fk_id_ent ?: 1), $id, $r->user()); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); } }

    public function summary(Request $r) { $this->boss($r); return WaChat::summary((int) $r->query('hours', 24)); }
}
