<?php

namespace Tests\Feature;

use App\Services\Alarms;
use App\Services\Context;
use App\Services\MailIntake;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 19-12: the company mailbox, read only – sorted, checked, linked and turned into tasks; never booked as money on its own. */
class MailIntakeTest extends TestCase
{
    private int $shop; private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->owner); Context::set(1, $this->owner->id);
        $f = fn (string $t, array $d) => (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d));
        $this->shop = $f('t_branches', ['fk_id_ent' => 1, 'shop_no' => '7M1', 'shop_name' => 'Mailtest store', 'iso_branch' => 'M71', 'f_active' => 1, 'fk_id_marketplace' => 1]);
        $f('mo_acct_register', ['fk_id_ent' => 1, 'fk_id_branch' => $this->shop, 'marketplace' => 'EBAY', 'shop_no' => '7M1', 'store_name' => 'Zentrova Homeware', 'status' => 'ACTIVE']);
    }

    private function mail(string $from, string $subject, string $text = '', array $extra = []): array
    {
        $this->n++;
        return ['id' => 'm' . $this->n . uniqid(), 'thread' => 't' . $this->n, 'date' => $extra['date'] ?? date('Y-m-d H:i:s'), 'labels' => $extra['labels'] ?? ['INBOX'], 'files' => $extra['files'] ?? [], 'text' => $text,
            'headers' => array_merge(['from' => $from, 'to' => 'admin@example-company.test', 'subject' => $subject, 'authentication-results' => 'mx.google.com; dkim=pass; spf=pass; dmarc=pass'], $extra['headers'] ?? [])];
    }

    private function row(int $id): object { return DB::table('mail_messages')->where('id', $id)->first(); }

    public function test_money_warnings_duplicates_junk_offers_security_and_lookalikes_are_sorted(): void
    {
        $bank = (int) DB::table('fin_bank_transactions')->insertGetId(RecordService::fillNotNull('fin_bank_transactions', ['company_id' => 1, 'txn_date' => date('Y-m-d'), 'amount' => 120.50, 'currency' => 'GBP', 'description' => 'WISE IN', 'match_status' => 'UNMATCHED']));
        // money in → its bank line
        $m = $this->row(MailIntake::ingest(1, $this->mail('Wise <noreply@wise.com>', "You've received £120.50", 'Somebody sent you money.')));
        $this->assertSame(['MONEY_IN', 120.5, 'GBP', 'PASS', 'LINKED', $bank], [$m->kind, (float) $m->amount, $m->currency, $m->trust, $m->status, (int) $m->link_id]);
        // an account warning → a task for the shop's person, due tomorrow; the shop found by the store name in the email
        $w = $this->row(MailIntake::ingest(1, $this->mail('eBay <ebay@ebay.co.uk>', 'Action required: your account is restricted', "Hello Zentrova Homeware,\nyour selling limits ...")));
        $this->assertSame(['ACCOUNT_WARNING', 'TASK', $this->shop, 'eBay'], [$w->kind, $w->status, (int) $w->fk_id_branch, $w->platform]);
        $t = DB::table('tasks')->where('id', $w->task_id)->first(); $this->assertSame('MAIL_ACTION', $t->rule_code); $this->assertSame(date('Y-m-d', strtotime('+1 day')), (string) $t->due_at);
        // the same email again → one item, a copy counted
        $d = $this->row(MailIntake::ingest(1, $this->mail('eBay <ebay@ebay.co.uk>', 'Action required: your account is restricted', 'again')));
        $this->assertSame(['DUP', (int) $w->id], [$d->status, (int) $d->dup_of]); $this->assertSame(1, (int) $this->row($w->id)->dup_count); $this->assertSame(1, DB::table('tasks')->where('rule_code', 'MAIL_ACTION')->count());
        // a look-alike sender → suspicious, nothing made, an alarm
        $l = $this->row(MailIntake::ingest(1, $this->mail('eBay Support <help@ebay-account-security.co>', 'Your account will be suspended – verify now', 'click here')));
        $this->assertSame(['FAIL', null], [$l->trust, $l->task_id]); $this->assertStringContainsString('looks like ebay', (string) $l->why);
        Alarms::scan(1); $this->assertSame(1, DB::table('sys_alarms')->where('code', 'SUSPICIOUS_MAIL')->where('status', 'OPEN')->count());
        // a failed sender check on a known domain is suspicious too
        $x = $this->row(MailIntake::ingest(1, $this->mail('PayPal <service@paypal.co.uk>', 'You have received £900.00', '', ['headers' => ['authentication-results' => 'mx; spf=fail; dmarc=fail']])));
        $this->assertSame(['FAIL', 'NEW'], [$x->trust, $x->status], 'not matched to money, not routed');
        // junk, an offer worth a look, a security code (text never kept)
        $j = $this->row(MailIntake::ingest(1, $this->mail('Deals <news@shoppy-deals.test>', 'Big weekend sale', 'buy now', ['headers' => ['list-unsubscribe' => '<mailto:x>']])));
        $o = $this->row(MailIntake::ingest(1, $this->mail('eBay <promotions@ebay.co.uk>', 'Save 20% off your final value fee – promotion', 'offer ends Sunday', ['headers' => ['list-unsubscribe' => '<mailto:y>']])));
        $s = $this->row(MailIntake::ingest(1, $this->mail('Amazon <account@amazon.co.uk>', 'Your verification code is 482913', 'Use 482913 to sign in')));
        $this->assertSame(['JUNK', 'OFFER', 'SECURITY'], [$j->status, $o->status, $s->kind]);
        $this->assertSame([null, 'Security message from Amazon'], [$s->snippet, $s->subject], 'a code is never kept');
        // Today: the warning (answer by tomorrow), money without proof is not there, the offer as "worth a look"
        $lines = collect(\App\Services\Today::for($this->owner, 1)['lines'])->where('kind', 'mail');
        $this->assertTrue($lines->contains(fn ($l) => str_contains($l['title'], 'Account warning'))); $this->assertTrue($lines->contains(fn ($l) => str_contains($l['title'], 'Worth a look: 1 offer')));
    }

    public function test_money_waits_for_its_bank_line_then_a_finance_task_and_learns_whose_shop(): void
    {
        $m = $this->row(MailIntake::ingest(1, $this->mail('eBay <ebay@ebay.co.uk>', 'Your payout of £315.40 is on its way to your bank', 'Payout ID 123', ['date' => date('Y-m-d H:i:s', strtotime('-6 days'))])));
        $this->assertSame(['PAYOUT', 'WAIT'], [$m->kind, $m->status]);
        MailIntake::retryProof(1); $m = $this->row($m->id); $this->assertNotNull($m->task_id); $this->assertSame('MAIL_MONEY', DB::table('tasks')->where('id', $m->task_id)->value('rule_code'));
        DB::table('fin_bank_transactions')->insert(RecordService::fillNotNull('fin_bank_transactions', ['company_id' => 1, 'txn_date' => date('Y-m-d', strtotime('-4 days')), 'amount' => 315.40, 'currency' => 'GBP', 'description' => 'EBAY PAYOUT', 'match_status' => 'UNMATCHED']));
        $this->assertSame(1, MailIntake::retryProof(1)); $this->assertSame('LINKED', $this->row($m->id)->status);
        $this->assertNotSame('TODO', DB::table('tasks')->where('id', $m->task_id)->value('status'), 'the task closed itself when the bank line came');
        // an order number finds the shop; a sender linked by hand is remembered
        $sale = (int) DB::table('t_sales')->insertGetId(RecordService::fillNotNull('t_sales', ['fk_id_ent' => 1, 'fk_id_branch' => $this->shop, 'order_no' => '12-34567-89012', 'sku' => 'X', 'qty' => 1, 'd_order' => date('Y-m-d'), 'sale_source' => 'active', 'status' => 'Pending']));
        $c = $this->row(MailIntake::ingest(1, $this->mail('eBay <ebay@ebay.co.uk>', 'A buyer opened a return request', 'Order 12-34567-89012 – item not as described')));
        $this->assertSame(['CASE', $this->shop, $sale, '12-34567-89012'], [$c->kind, (int) $c->fk_id_branch, (int) $c->fk_id_sale, $c->ref]);
        $u = $this->row(MailIntake::ingest(1, $this->mail('Seller Desk <desk@onbuy.com>', 'Invoice for November', 'Total £24.99')));
        $this->assertSame(['INVOICE', null], [$u->kind, $u->fk_id_branch]);
        $this->postJson("/api/mail/{$u->id}/link", ['shop' => $this->shop, 'remember' => 1])->assertOk();
        $v = $this->row(MailIntake::ingest(1, $this->mail('Seller Desk <desk@onbuy.com>', 'Invoice for December', 'Total £26.00')));
        $this->assertSame($this->shop, (int) $v->fk_id_branch, 'the sender was remembered');
        // done closes its task; junk with "remember" makes the sender junk next time
        $this->postJson("/api/mail/{$v->id}/done", ['done' => 1, 'note' => 'booked as expense'])->assertOk(); $this->assertSame('DONE', $this->row($v->id)->status);
        $n = $this->row(MailIntake::ingest(1, $this->mail('Newsletter <hello@toolnews.test>', 'Our news', 'hello')));
        $this->postJson("/api/mail/{$n->id}/junk", ['junk' => 1, 'remember' => 1])->assertOk();
        $this->assertSame('JUNK', $this->row(MailIntake::ingest(1, $this->mail('Newsletter <hello@toolnews.test>', 'More news', 'hi')))->status);
    }

    public function test_reading_the_mailbox_once_the_screen_and_the_rules(): void
    {
        $box = [$this->mail('Wise <noreply@wise.com>', 'You\'ve received £10.00', ''), $this->mail('eBay <ebay@ebay.co.uk>', 'Your account is on hold – action required', 'Zentrova Homeware')];
        MailIntake::$adapter = new class($box) { public function __construct(public array $box) {} public function ids(string $q, int $max): array { return array_column($this->box, 'id'); } public function message(string $id): array { return collect($this->box)->firstWhere('id', $id); } public function attachment(string $m, string $a): string { return ''; } };
        try {
            $this->assertSame(2, MailIntake::pull()['new']); $this->assertSame(0, MailIntake::pull()['new'], 'an email is read once');
        } finally { MailIntake::$adapter = null; }
        $p = $this->getJson('/api/mail')->assertOk()->json();
        $this->assertSame('important', $p['tab']); $this->assertCount(2, $p['rows']); $this->assertSame(1, $p['counts']['money']);
        $this->assertNotEmpty($p['rules']); $this->assertFalse($p['state']['connected']);
        $this->postJson('/api/mail/rule', ['match_from' => 'mybank.test', 'kind' => 'BANK', 'platform' => 'My bank', 'f_trusted' => 1])->assertOk();
        $this->postJson('/api/mail/rule', ['match_from' => '', 'kind' => 'BANK'])->assertStatus(422);
        $this->postJson('/api/mail/rule', ['match_from' => 'x.test', 'kind' => 'NOPE'])->assertStatus(422);
        $b = $this->row(MailIntake::ingest(1, $this->mail('My Bank <alerts@mybank.test>', 'Money in: £55.00 has arrived', '')));
        $this->assertSame(['MONEY_IN', 'My bank'], [$b->kind, $b->platform], 'a new rule is used at once');
        $va = $this->makeUser('VA'); $this->actingAs($va); Context::set(1, $va->id);
        $this->assertSame([], $this->getJson('/api/mail')->assertOk()->json('rules'), 'only the Owner / a manager sees the rules');
        $this->postJson('/api/mail/rule', ['match_from' => 'a.test', 'kind' => 'BANK'])->assertStatus(422);
    }

    public function test_the_mail_sign_in_comes_back_through_the_drive_return_address(): void
    {
        // Google knows only the Drive return address: a mail sign-in that comes back there goes to the Mail page, a Drive one stays Drive
        $this->withSession(['mail_state' => 'm123'])->get('/connect/google-drive/back?state=m123&error=access_denied')->assertRedirect('/#/mail?mail=refused');
        $this->withSession(['drive_state' => 'd123', 'mail_state' => 'other'])->get('/connect/google-drive/back?state=d123&error=access_denied')->assertRedirect('/#/backups?drive=refused');
    }

    public function test_google_per_minute_limit_is_not_a_broken_connection(): void
    {
        MailIntake::$adapter = new class { public function ids(string $q, int $max): array { return ['q1']; } public function message(string $id): array { throw new \RuntimeException("HTTP 403: Quota exceeded for quota metric 'Total Query Cost'"); } };
        $r = MailIntake::pull();
        MailIntake::$adapter = null;
        $this->assertSame(0, $r['new']); $this->assertStringContainsString('slow down', (string) $r['why']);
    }
}
