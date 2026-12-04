<?php

namespace Tests\Feature;

use App\Services\CodeRenumber;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 04-12 17:55 (8.2f): person codes 001, 002 … with the company and bank codes made from them; nothing without the press; Undo. */
class CodeRenumberTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }
    private function p(string $code, string $name): int { return $this->f('t_account', ['fk_id_ent' => 1, 'account_code' => $code, 'first_name' => $name, 'f_active' => 1]); }

    public function test_the_suggestion_rule(): void
    {
        $s = fn ($c) => ($x = CodeRenumber::suggestOne($c)) ? (($x['word'] ? $x['word'] . '-' : '') . ($x['num'] ?? '?') . ($x['tail'] ? '-' . $x['tail'] : '')) : null;
        $this->assertSame('001', $s('101')); $this->assertSame('004-SO', $s('104-SO')); $this->assertSame('ADMIN-001', $s('ADMIN-101')); $this->assertSame('VA-300', $s('VA-300'));
        $this->assertSame('001-EX', $s('1-EX')); $this->assertSame('?', $s('80810')); $this->assertSame('001', $s('001'));
    }

    public function test_preview_apply_with_companies_and_banks_and_undo(): void
    {
        $this->actingAs($this->owner);
        DB::table('t_account')->where('fk_id_ent', 1)->update(['account_code' => null]);
        $a = $this->p('101', 'Ali'); $b = $this->p('104-SO', 'Bilal'); $c = $this->p('104-VA', 'Bilal VA'); $d = $this->p('001', 'One'); $e = $this->p('001', 'Two'); $x = $this->p('80810', 'Filled');
        $co = $this->f('cat_company_house', ['fk_id_ent' => 1, 'company_name' => 'Ali Ltd', 'company_code' => '101-C1', 'fk_director_1' => $a]);
        $bk = $this->f('t_account_banks', ['fk_id_account' => $a, 'bank_code' => '101-HSBC1']);
        $cb = $this->f('t_account_banks', ['fk_id_account' => 0, 'fk_id_company_house' => $co, 'bank_code' => '101-C1-HSBC1']);
        $other = $this->f('t_account_banks', ['fk_id_account' => $d, 'bank_code' => '101-HSBC9']);      // starts with 101- but is not Ali's – never touched

        $p = collect($this->getJson('/api/person-codes')->assertOk()->json('rows'))->keyBy('id');
        $this->assertSame('001', $p[$a]['new']); $this->assertSame('004-SO', $p[$b]['new']); $this->assertSame('004-VA', $p[$c]['new']);
        $this->assertFalse($p[$a]['clash']); $this->assertSame(3, $p[$a]['with'], 'his company, his bank, the company\'s bank');
        $ones = [$p[$d]['new'], $p[$e]['new']]; sort($ones); $this->assertNotSame($ones[0], $ones[1], 'the second 001 gets its own number');
        $this->assertMatchesRegularExpression('/^0\d\d$/', $p[$x]['new'], '80810 → the next free 0NN');
        $this->assertSame('101', DB::table('t_account')->where('id', $a)->value('account_code'), 'nothing changes without the press');

        $this->postJson('/api/person-codes', ['codes' => [$a => '104-SO']])->assertStatus(422)->assertJsonPath('message', 'Used twice after the change: 104-SO – give each person his own code.');
        $codes = $p->filter(fn ($r) => $r['change'])->map(fn ($r) => $r['new'])->all();
        $r = $this->postJson('/api/person-codes', ['codes' => $codes])->assertOk()->json();
        $this->assertSame('001', DB::table('t_account')->where('id', $a)->value('account_code'));
        $this->assertSame('001-C1', DB::table('cat_company_house')->where('id', $co)->value('company_code'));
        $this->assertSame('001-HSBC1', DB::table('t_account_banks')->where('id', $bk)->value('bank_code'));
        $this->assertSame('001-C1-HSBC1', DB::table('t_account_banks')->where('id', $cb)->value('bank_code'));
        $this->assertSame('101-HSBC9', DB::table('t_account_banks')->where('id', $other)->value('bank_code'), 'somebody else\'s bank is never touched');
        $this->assertSame(0, collect(DB::table('t_account')->where('fk_id_ent', 1)->whereNotNull('account_code')->pluck('account_code')->countBy())->filter(fn ($n) => $n > 1)->count(), 'nobody shares a code');

        $this->postJson('/api/person-codes/' . $r['id'] . '/undo')->assertOk();
        $this->assertSame('101', DB::table('t_account')->where('id', $a)->value('account_code'));
        $this->assertSame('101-C1-HSBC1', DB::table('t_account_banks')->where('id', $cb)->value('bank_code'));
        $this->assertSame('001', DB::table('t_account')->where('id', $e)->value('account_code'));

        $this->actingAs($this->makeUser('MANAGER'));
        $this->getJson('/api/person-codes')->assertForbidden();
    }
}
