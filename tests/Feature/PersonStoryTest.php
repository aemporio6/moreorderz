<?php

namespace Tests\Feature;

use App\Services\RecordService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Owner 06-12 02:56: a person's whole story on his page – messages, conversation, documents, agreements, job & pay, tasks – with the evidence of each. */
class PersonStoryTest extends TestCase
{
    public function test_the_story_brings_every_kind_together_and_evidence_is_pinned_on_the_salary_terms(): void
    {
        Storage::fake('local'); $this->actingAs($this->owner);
        $p = (int) DB::table('t_account')->insertGetId(RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => 'Asad', 'sur_name' => 'VA', 'f_active' => 1]));
        $va = $this->makeUser('VA'); DB::table('t_users')->where('id', $va->id)->update(['fk_id_account' => $p]);
        $job = (int) DB::table('t_account_job_history')->insertGetId(RecordService::fillNotNull('t_account_job_history', ['fk_id_account' => $p, 'd_job_start_date' => '2026-12-01', 'salary' => 300, 'f_active' => 1]));
        DB::table('tm_messages')->insert(['fk_id_ent' => 1, 'fk_id_account' => $p, 'channel' => 'WHATSAPP', 'direction' => 'OUT', 'to_address' => '+92300', 'text' => 'Task T-0009 is due', 'status' => 'READ', 'event_key' => 'ps1', 'created_at' => now(), 'read_at' => now(), 'retry_count' => 0]);
        DB::table('wa_inbound')->insert(RecordService::fillNotNull('wa_inbound', ['fk_id_ent' => 1, 'provider_msg_id' => 'in-ps1', 'phone' => '92300', 'fk_id_account' => $p, 'body' => 'DONE', 'status' => 'ACTED', 'action' => 'DONE', 'received_at' => now()]));
        DB::table('tasks')->insert(RecordService::fillNotNull('tasks', ['fk_id_ent' => 1, 'title' => 'List 20 products', 'owner_user_id' => $va->id, 'status' => 'TODO', 'source' => 'MANUAL', 'priority' => 'NORMAL', 'evidence_required' => 0, 'created_at' => now()]));
        // the evidence: the WhatsApp screenshot where the salary was agreed, pinned on the job line
        $this->post("/api/contacts/person/$p", ['channel' => 'WHATSAPP', 'direction' => 'IN', 'text' => 'OK 300 a month', 'link_table' => 't_account_job_history', 'link_id' => $job, 'evidence' => 1, 'evidence_note' => 'Agreed salary 300 from 1 Dec',
            'file' => UploadedFile::fake()->image('salary.png')], ['Accept' => 'application/json'])->assertOk();
        $d = $this->getJson("/api/people/$p/story")->assertOk()->json();
        $kinds = collect($d['items'])->pluck('kind')->unique()->sort()->values()->all();
        $this->assertSame(['chat', 'job', 'message', 'task'], $kinds);
        $j = collect($d['items'])->firstWhere('kind', 'job');
        $this->assertStringContainsString('Salary 300.00', $j['text']);
        $this->assertSame('Agreed salary 300 from 1 Dec', $j['evidence'][0]['note']); $this->assertTrue($j['evidence'][0]['file']['image']);
        $this->assertGreaterThanOrEqual(2, $d['counts']['evidence']);
        $this->assertContains('t_account_job_history', collect($d['about'])->pluck('table')->all(), 'evidence can be added to the salary terms');
        // the VA sees his own story, not somebody else's
        $va = $va->fresh(); $this->actingAs($va)->getJson("/api/people/$p/story")->assertOk();
        $other = (int) DB::table('t_account')->insertGetId(RecordService::fillNotNull('t_account', ['fk_id_ent' => 1, 'first_name' => 'Other', 'f_active' => 1]));
        $this->actingAs($va)->getJson("/api/people/$other/story")->assertForbidden();
        $js = (string) file_get_contents(public_path('app/app.js'));
        $this->assertStringContainsString("async function personStory(route)", $js); $this->assertStringContainsString("try { personStory(S.route); } catch (e) {}", $js);
    }
}
