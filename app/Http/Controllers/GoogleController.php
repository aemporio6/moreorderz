<?php

namespace App\Http\Controllers;

use App\Services\Connect\ApiError;
use App\Services\Google;
use App\Services\MessageLog;
use Illuminate\Http\Request;

/** Owner 06-12 14:25: System › Google and the Google buttons (Doc, Meeting, Calendar). Only a boss (Owner, Partner, Manager) uses them – they write into the company's Google account. */
class GoogleController extends Controller
{
    private function boss(Request $r): void
    {
        if (! MessageLog::boss($r->user())) abort(403, 'Only the Owner, a Partner or a Manager uses Google from the tool.');
    }

    private function run(callable $f)
    {
        try { return $f(); }
        catch (\InvalidArgumentException | ApiError $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function state(Request $r) { $this->boss($r); return Google::state() + ['owner' => \App\Services\SecretLock::realOwner($r->user()),
        'choices' => ['GOOGLE_TASKS_CALENDAR' => \App\Services\Choices::get('GOOGLE_TASKS_CALENDAR', 1), 'EMAIL_VIA' => \App\Services\Choices::get('EMAIL_VIA', 1)]]; }

    public function doc(Request $r)
    {
        $this->boss($r); $v = $r->validate(['title' => 'required|string|max:200', 'html' => 'required|string|max:2000000']);
        return $this->run(fn () => Google::doc($v['title'], $v['html']));
    }

    public function meeting(Request $r, int $id)
    {
        $this->boss($r); $v = $r->validate(['title' => 'required|string|max:200', 'start' => 'required|date', 'minutes' => 'nullable|integer|min:10|max:480', 'notes' => 'nullable|string|max:2000', 'whatsapp' => 'nullable|boolean']);
        return $this->run(fn () => Google::meeting((int) $r->user()->fk_id_ent ?: 1, $id, $v['title'], $v['start'], (int) ($v['minutes'] ?? 30), (string) ($v['notes'] ?? ''), (bool) ($v['whatsapp'] ?? true), $r->user()));
    }

    public function task(Request $r, int $id) { $this->boss($r); return $this->run(fn () => Google::task($id)); }
}
