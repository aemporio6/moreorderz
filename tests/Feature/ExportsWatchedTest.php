<?php

namespace Tests\Feature;

use App\Services\Choices;
use App\Services\ExportLog;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 9.8: every export / download written down; a person without "Download / export" never gets the file; the unusual ones tell the real Owner. */
class ExportsWatchedTest extends TestCase
{
    private function bells(): int { return DB::table('tm_messages')->where('user_id', $this->owner->id)->where('rule_code', 'BELL_ACCESS')->count(); }

    private function products(int $n = 3): string
    {
        $f = RecordService::formOfTable('t_product_vendors');
        for ($i = 0; $i < $n; $i++) DB::table('t_product_vendors')->insert(RecordService::fillNotNull('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'EXW-' . uniqid() . $i, 'f_active' => 1]));
        return $f;
    }

    public function test_every_export_writes_one_line_and_a_big_one_tells_the_owner(): void
    {
        $f = $this->products(3); $m = $this->makeUser('MANAGER'); $b = $this->bells();
        $r = $this->actingAs($m)->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0) Chrome/120')->get("/api/export/$f?format=CSV")->assertOk();
        $x = DB::table('sys_exports')->where('user_id', $m->id)->orderByDesc('id')->first();
        $this->assertSame('LIST', $x->kind); $this->assertSame(1, (int) $x->is_data); $this->assertSame('CSV', $x->format);
        $this->assertGreaterThanOrEqual(3, (int) $x->row_count); $this->assertNotEmpty($x->columns); $this->assertSame('Windows · Chrome', $x->device);
        $this->assertStringContainsString('first file from this device', (string) $x->unusual); $this->assertSame($b + 1, $this->bells(), 'the Owner is told at once');
        // the same device again, under the size: nothing unusual for the device
        $this->get("/api/export/$f?format=CSV")->assertOk();
        $y = DB::table('sys_exports')->where('user_id', $m->id)->orderByDesc('id')->first(); $this->assertStringNotContainsString('first file', (string) $y->unusual);
        // size: from the Owner's own choice
        \App\Services\Settings::set('EXPORT_ALERT_ROWS', '2', 1); \App\Services\Settings::flush();      // (the screen offers 500 / 1,000 / 5,000)
        $this->get("/api/export/$f?format=CSV")->assertOk();
        $this->assertStringContainsString(' rows', (string) DB::table('sys_exports')->where('user_id', $m->id)->orderByDesc('id')->value('unusual'));
        // Copy (the rows as JSON) is written down too
        $this->get("/api/export/$f?format=JSON")->assertOk();
        $this->assertSame('COPY', DB::table('sys_exports')->where('user_id', $m->id)->orderByDesc('id')->value('format'));
    }

    public function test_bank_or_personal_data_is_unusual_and_the_owners_own_files_never_ring(): void
    {
        $bank = RecordService::formOfTable('t_account_banks'); $this->assertNotNull($bank);
        $b = $this->bells();
        $this->actingAs($this->owner)->get("/api/export/$bank?format=CSV")->assertOk();
        $o = DB::table('sys_exports')->where('user_id', $this->owner->id)->orderByDesc('id')->first();
        $this->assertNotNull($o, 'the Owner\'s own export is written down'); $this->assertNull($o->unusual); $this->assertSame($b, $this->bells());
        $m = $this->makeUser('MANAGER'); DB::table('sys_exports')->insert(['user_id' => $m->id, 'kind' => 'LIST', 'is_data' => 1, 'what' => 'x', 'path' => 'x', 'device' => 'Device · browser', 'created_at' => now()]);
        $r = $this->actingAs($m)->withSession(['secure_ok_at' => time(), 'secure_seen' => time()])->get("/api/export/$bank?format=CSV");
        if ($r->status() === 200) $this->assertStringContainsString('bank / personal data', (string) DB::table('sys_exports')->where('user_id', $m->id)->orderByDesc('id')->value('unusual'));
        else $this->assertContains($r->status(), [403, 428], 'or he cannot reach bank data at all');
        $k = ExportLog::kind('api/backups/download'); $this->assertSame('BACKUP', $k['kind']); $this->assertTrue($k['data']);
        $this->assertFalse(ExportLog::kind('api/labels/file/5')['data'], 'a label is a work file – written down, never stopped');
        $this->assertFalse(ExportLog::kind('api/po/5/pdf')['data']); $this->assertFalse(ExportLog::kind('api/devices/android-app')['data']);
        $this->assertNull(ExportLog::kind('api/sales/export/check'));
    }

    public function test_download_export_off_on_the_card_means_no_file_and_no_button(): void
    {
        $f = $this->products(2); $m = $this->makeUser('MANAGER');
        $this->assertTrue(ExportLog::may($m));
        $this->actingAs($this->owner)->postJson("/api/access-cards/{$m->id}", ['ticks' => ['export' => false]])->assertOk();
        \App\Services\Perm::flush(); $m->refresh();
        $this->assertFalse(ExportLog::may($m)); $this->assertFalse(\App\Services\Perm::has($m, "form:$f:EXPORT"), 'no list export anywhere');
        $before = DB::table('sys_exports')->count();
        $this->actingAs($m)->get("/api/export/$f?format=CSV")->assertForbidden();
        $this->get('/api/products/export/csv')->assertForbidden()->assertJsonPath('no_export', true);
        $this->get('/api/tasks/export')->assertForbidden();
        $this->assertSame($before, DB::table('sys_exports')->count(), 'nothing left – nothing written');
        $this->assertTrue($this->getJson('/api/boot')->json('user.no_export'), 'the screens hide the buttons');
        $this->assertFalse($this->actingAs($this->owner)->getJson('/api/boot')->json('user.no_export'));
        // given back on the card → works again
        $this->postJson("/api/access-cards/{$m->id}", ['ticks' => ['export' => true]])->assertOk(); \App\Services\Perm::flush();
        $this->actingAs($m->fresh())->get("/api/export/$f?format=CSV")->assertOk();
        $js = (string) file_get_contents(public_path('app/app.js')); $this->assertStringContainsString('NO_EXPORT', $js); $this->assertStringContainsString('async function pageExports', $js);
    }

    public function test_the_owner_sees_the_list_and_his_today_until_he_looked(): void
    {
        $f = $this->products(1); $m = $this->makeUser('MANAGER');
        $this->actingAs($m)->get("/api/export/$f?format=CSV")->assertOk();      // first file from this device → unusual
        $this->actingAs($m)->getJson('/api/exports')->assertForbidden();
        $co = $this->makeUser('OWNER'); DB::table('t_users')->where('id', $co->id)->update(['custom_role' => 'Co-owner']);
        $this->actingAs($co->fresh())->getJson('/api/exports')->assertForbidden();
        \App\Services\Context::set(1, $this->owner->id);
        $l = collect(\App\Services\Today::for($this->owner, 1)['lines'])->first(fn ($x) => str_contains($x['title'], 'unusual download'));
        $this->assertNotNull($l); $this->assertSame('#/exports?unusual=1', $l['url']);
        $d = $this->actingAs($this->owner)->getJson('/api/exports?user=' . $m->id)->assertOk()->json();
        $this->assertGreaterThanOrEqual(1, $d['total']); $this->assertSame($m->id, $d['rows'][0]['user_id']); $this->assertContains('LIST', $d['kinds']);
        $this->assertNull(collect(\App\Services\Today::for($this->owner, 1)['lines'])->first(fn ($x) => str_contains($x['title'], 'unusual download')), 'looked at → off Today');
        $this->assertSame(0, $this->getJson('/api/exports?kind=BACKUP')->json('total'));
    }
}
