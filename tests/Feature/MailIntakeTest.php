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
        $d = $this->row(MailIntake::ingest(1, $this->mail('eBay <ebay@ebay.co.uk>', 'Action required: your account is restricted', "Hello Zentrova Homeware,\nyour selling limits ...")));
        $this->assertSame(['DUP', (int) $w->id], [$d->status, (int) $d->dup_of]); $this->assertSame(1, (int) $this->row($w->id)->dup_count); $this->assertSame(1, DB::table('tasks')->where('rule_code', 'MAIL_ACTION')->count());
        // good news is no warning (owner 24-12); a hard word still wins
        $g = $this->row(MailIntake::ingest(1, $this->mail('eBay <ebay@ebay.co.uk>', 'Congratulations! Your account status is now Top Seller', 'Well done.')));
        $this->assertNotSame('ACCOUNT_WARNING', $g->kind); $this->assertNull($g->task_id);
        $this->assertSame('ACCOUNT_WARNING', $this->row(MailIntake::ingest(1, $this->mail('eBay <ebay@ebay.co.uk>', 'Congratulations – but your account is still restricted', 'x')))->kind);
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
        $this->assertSame(0, $r['new']); $this->assertStringContainsString('slow or busy', (string) $r['why']);
    }

    public function test_folders_by_urgency_company_shop_and_own_labels_with_tick_boxes_and_the_whole_email(): void
    {
        MailIntake::$labelNames = ['Label_7' => 'Amazon issues'];
        $warn = MailIntake::ingest(1, $this->mail('eBay <ebay@ebay.co.uk>', 'Action required: your account is restricted', "Hello Zentrova Homeware,\nlong text " . str_repeat('x', 900)));
        $case = MailIntake::ingest(1, $this->mail('Amazon <seller@amazon.co.uk>', 'Refund request for order 204-1', 'A buyer asks for a refund', ['labels' => ['INBOX', 'Label_7']]));
        $bill = MailIntake::ingest(1, $this->mail('Shopify <billing@shopify.test>', 'Your invoice for December', 'Amount due £25.00'));
        $info = MailIntake::ingest(1, $this->mail('AliExpress <news@aliexpress.com>', 'Your parcel has shipped', 'tracking'));
        $junk = MailIntake::ingest(1, $this->mail('Deals <news@shoppy-deals.test>', 'Big weekend sale', 'buy now', ['headers' => ['list-unsubscribe' => '<mailto:x>']]));
        MailIntake::$labelNames = null;
        $this->assertSame(['RED', 'ORANGE', 'YELLOW', 'GREEN'], array_map(fn ($i) => MailIntake::levelOf($this->row($i)), [$warn, $case, $bill, $info]), 'each email in one urgency box');
        $this->assertSame('["Amazon issues"]', $this->row($case)->labels_json, 'the mailbox own folder is kept by name');

        $d = $this->getJson('/api/mail')->assertOk()->json();
        $tiles = collect($d['tiles'])->flatMap(fn ($s) => collect($s['tiles'])->map(fn ($t) => $t + ['sec' => $s['key']]))->keyBy('key');
        $this->assertSame([1, 1, 1, 1], [$tiles['level:RED']['open'], $tiles['level:ORANGE']['open'], $tiles['level:YELLOW']['open'], $tiles['level:GREEN']['open']]);
        $this->assertSame(['Marketplaces', 'Suppliers'], [collect($d['tiles'])->firstWhere('key', $tiles['co:eBay']['sec'])['title'], collect($d['tiles'])->firstWhere('key', $tiles['co:AliExpress']['sec'])['title']]);
        $this->assertSame('RED', $tiles['co:eBay']['tone']); $this->assertSame(1, $tiles['shop:' . $this->shop]['open']); $this->assertSame(1, $tiles['label:Amazon issues']['total']);
        $this->assertSame(1, $tiles['what:JUNK']['total']); $this->assertFalse($tiles->has('level:GREY'), 'junk sits only in its own folder');

        // a folder → its emails; tick → gone from "not ticked", in "ticked"
        $f = $this->getJson('/api/mail?tile=co:Amazon')->assertOk()->json();
        $this->assertSame([$case], array_column($f['rows'], 'id')); $this->assertSame('Amazon', $f['tile_name']);
        $this->postJson('/api/mail/tick', ['ids' => [$case, $junk], 'done' => 1])->assertOk()->assertJsonPath('changed', 1);
        $this->assertSame([], $this->getJson('/api/mail?tile=co:Amazon')->json('rows'));
        $this->assertSame([$case], array_column($this->getJson('/api/mail?tile=co:Amazon&tick=done')->json('rows'), 'id'));
        $this->postJson('/api/mail/tick', ['ids' => [$case], 'done' => 0])->assertOk()->assertJsonPath('changed', 1);
        // filters: urgency + dates + VA-less all emails
        $this->assertSame([$warn], array_column($this->getJson('/api/mail?level=RED&tick=all')->json('rows'), 'id'));
        $this->assertSame([], $this->getJson('/api/mail?tick=all&to=2000-01-01')->json('rows'));
        // the whole email; a security message opens for the Owner only and is never kept
        $this->assertSame(1, preg_match('/^Hello Zentrova Homeware.*x{900}$/s', (string) $this->getJson("/api/mail/$warn/body")->assertOk()->json('text')));
        $sec = MailIntake::ingest(1, $this->mail('Amazon <account@amazon.co.uk>', 'Your verification code is 482913', 'Use 482913 to sign in'));
        $va = $this->makeUser('VA'); $this->actingAs($va); Context::set(1, $va->id);
        $this->assertNull($this->getJson("/api/mail/$sec/body")->assertOk()->json('text'));
        $this->assertNull($this->row($sec)->body_text);
    }

    public function test_same_subject_with_another_text_is_not_a_copy_and_old_wrong_copies_come_back(): void
    {
        $a = MailIntake::ingest(1, $this->mail('eBay <members@ebay.co.uk>', 'You have a new message', 'Buyer one asks about size'));
        $b = MailIntake::ingest(1, $this->mail('eBay <members@ebay.co.uk>', 'You have a new message', 'Buyer two asks about colour'));
        $this->assertNotSame('DUP', $this->row($b)->status, 'two buyers, two emails');
        // an old wrong copy (made before the text counted) comes back
        DB::table('mail_messages')->where('id', $b)->update(['status' => 'DUP', 'dup_of' => $a, 'body_text' => null]); DB::table('mail_messages')->where('id', $a)->update(['dup_count' => 1]);
        $this->assertSame(0, MailIntake::redoDups(1), 'waits for its whole text');
        DB::table('mail_messages')->where('id', $b)->update(['body_text' => 'Buyer two asks about colour']);
        $this->assertSame(1, MailIntake::redoDups(1));
        $this->assertSame(['NOTE', null, 0], [$this->row($b)->status, $this->row($b)->dup_of, (int) $this->row($a)->dup_count]);
    }

    public function test_html_emails_read_as_clean_text_without_style_sheets(): void
    {
        $t = \App\Services\Connect\GmailReader::htmlText('<html><head><style>@font-face { font-family: "Amazon Ember"; }</style></head><body><div style="display:none">preheader junk</div><p>Refund&nbsp;initiated</p><table><tr><td>Order</td><td>114-36</td></tr></table><!-- x --><script>var a=1;</script></body></html>');
        $this->assertSame("Refund initiated\nOrder 114-36", $t);
    }

    public function test_an_email_deleted_from_the_mailbox_does_not_stop_the_catch_up(): void
    {
        $gone = MailIntake::ingest(1, $this->mail('eBay <members@ebay.co.uk>', 'Old one', 'first text'));
        $kept = MailIntake::ingest(1, $this->mail('eBay <members@ebay.co.uk>', 'Old two', 'second text'));
        $pg = DB::table('mail_messages')->where('id', $gone)->value('provider_id'); $pk = DB::table('mail_messages')->where('id', $kept)->value('provider_id');
        DB::table('mail_messages')->whereIn('id', [$gone, $kept])->update(['body_text' => null, 'labels_json' => null]);
        MailIntake::$adapter = new class($pg, $pk) { public function __construct(public string $g, public string $k) {}
            public function ids(string $q, int $max): array { return []; }
            public function message(string $id): array { if ($id === $this->g) throw new \RuntimeException('Gmail message failed – HTTP 404: Requested entity was not found.'); return ['labels' => [], 'text' => 'whole second text']; } };
        $r = MailIntake::pull(); MailIntake::$adapter = null;
        $this->assertNull($r['why']);
        $this->assertSame(['first text', 'whole second text'], [$this->row($gone)->body_text, $this->row($kept)->body_text]);
    }

    public function test_older_emails_on_request_make_no_tasks_and_whole_texts_are_let_go_after_the_keep_days(): void
    {
        $now = MailIntake::ingest(1, $this->mail('eBay <ebay@ebay.co.uk>', 'Recent one', 'text'));
        $old = $this->mail('eBay <ebay@ebay.co.uk>', 'Action required: your account is restricted', 'old warning', ['date' => now()->subDays(40)->format('Y-m-d H:i:s')]);
        DB::table('api_connections')->where('adapter', 'GOOGLE_MAIL')->delete();
        $cid = (int) DB::table('api_connections')->insertGetId(RecordService::fillNotNull('api_connections', ['fk_id_ent' => 1, 'provider' => 'Google', 'adapter' => 'GOOGLE_MAIL', 'label' => 'Company mailbox', 'status' => 'CONNECTED', 'settings_json' => '{}']));
        $this->actingAs($this->owner)->postJson('/api/mail/history', ['days' => 90])->assertOk();
        MailIntake::$adapter = new class($old) { public function __construct(public array $o) {} public function ids(string $q, int $max): array { return str_contains($q, 'before:') ? [$this->o['id']] : []; } public function message(string $id): array { return $this->o; } };
        MailIntake::pull(); MailIntake::$adapter = null;
        $r = DB::table('mail_messages')->where('provider_id', $old['id'])->first();
        $this->assertSame(['ACCOUNT_WARNING', 'NOTE', null], [$r->kind, $r->status, $r->task_id], 'an old warning makes no task');
        DB::table('mail_messages')->where('id', $now)->update(['received_at' => now()->subDays(400), 'body_text' => 'whole']);
        $this->assertGreaterThanOrEqual(1, MailIntake::trimTexts(1));
        $this->assertSame('', DB::table('mail_messages')->where('id', $now)->value('body_text'));
    }

    public function test_more_than_one_mailbox_is_listed_and_each_email_knows_its_mailbox(): void
    {
        $this->actingAs($this->owner);
        foreach (['company@example.com', 'bank@example.com'] as $mb) DB::table('api_connections')->insert(\App\Services\RecordService::fillNotNull('api_connections', ['fk_id_ent' => 1, 'provider' => 'Google', 'adapter' => 'GOOGLE_MAIL', 'label' => 'Mailbox', 'status' => 'CONNECTED', 'settings_json' => json_encode(['mailbox' => $mb])]));
        $st = \App\Services\MailIntake::state(); $this->assertSame(['company@example.com', 'bank@example.com'], array_column($st['mailboxes'], 'mailbox'));
        $second = DB::table('api_connections')->where('adapter', 'GOOGLE_MAIL')->orderByDesc('id')->first();
        \App\Services\MailIntake::$cur = $second;
        try { $id = \App\Services\MailIntake::ingest(1, ['id' => 'x-1', 'thread' => 't', 'from' => 'Bank <alerts@bank.example>', 'to' => 'bank@example.com', 'subject' => 'You received £10.00', 'date' => now()->toDateTimeString(), 'text' => 'You received £10.00', 'labels' => []]); }
        finally { \App\Services\MailIntake::$cur = null; }
        $this->assertSame((int) $second->id, (int) DB::table('mail_messages')->where('provider_id', 'x-1')->value('conn_id'));
    }

    /** Owner 24-12: Today was full of "account warnings" that were none – the small print of every shop e-mail says policy, refund and invoice. */
    public function test_only_a_real_warning_is_a_warning_and_the_open_ones_are_sorted_again(): void
    {
        $foot = "\nSee our return policy and refund policy. Your invoice is on your account page.";
        foreach (['You have a new order, ship now' => null, 'Magnesium 15% off, applied automatically' => null, 'Your account has been suspended' => 'ACCOUNT_WARNING', 'Reminder to speed up shipment' => 'ACCOUNT_WARNING', 'Refund initiated for order 205-1' => 'CASE', 'Invoice 77 for you' => 'INVOICE', 'Congratulations! Policy news' => null] as $sub => $k)
            $this->assertSame($k, MailIntake::byWords($sub, 'Hello' . $foot), $sub);
        $this->assertSame('ACCOUNT_WARNING', MailIntake::byWords('Important message', 'We have to tell you that your seller account was restricted today.')); $this->assertSame('CASE', MailIntake::byWords('Message about your order', 'The buyer opened a return for this item.'));
        // an open one of before: made with the old rule → a note, its task is taken away (no score); a real one and a finished one stay
        $row = fn (string $sub, string $st, ?int $task) => DB::table('mail_messages')->insertGetId(['fk_id_ent' => 1, 'provider_id' => uniqid(), 'from_addr' => 'news@shop.test', 'from_domain' => 'shop.test', 'subject' => $sub, 'body_text' => 'Hello' . $foot, 'received_at' => now(), 'kind' => 'ACCOUNT_WARNING', 'status' => $st, 'task_id' => $task, 'created_at' => now(), 'updated_at' => now()]);
        $a = $row('You have a new order, ship now', 'NEW', null); MailIntake::route(1, $a); $t = (int) DB::table('mail_messages')->where('id', $a)->value('task_id'); $b = $row('Your account will be suspended', 'TASK', null); $c = $row('15% off today', 'DONE', null);
        $this->assertCount(1, MailIntake::resort(1, false)); $this->assertSame('ACCOUNT_WARNING', DB::table('mail_messages')->where('id', $a)->value('kind'), 'the list alone writes nothing');
        MailIntake::resort(1, true); $this->assertSame(['NOTE', 'NOTE'], array_values((array) DB::table('mail_messages')->where('id', $a)->first(['kind', 'status']))); $this->assertSame('CANCELLED', DB::table('tasks')->where('id', $t)->value('status'));
        $this->assertSame(['ACCOUNT_WARNING', 'DONE'], [DB::table('mail_messages')->where('id', $b)->value('kind'), DB::table('mail_messages')->where('id', $c)->value('status')]);
    }
}
