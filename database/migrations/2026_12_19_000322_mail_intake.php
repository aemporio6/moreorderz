<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 19-12 04:13–05:04: the company mailbox read-only (Gmail API). One row per email the tool has read; sender rules the owner can change;
 * two task rules (an email that asks for action; money or a bill without its proof).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mail_messages')) Schema::create('mail_messages', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('fk_id_ent')->default(1);
            $t->string('mailbox', 190)->nullable(); $t->string('provider_id', 64); $t->string('thread_id', 64)->nullable();
            $t->string('from_addr', 190)->nullable(); $t->string('from_name', 120)->nullable(); $t->string('from_domain', 120)->nullable(); $t->string('to_addr', 190)->nullable();
            $t->string('subject', 250)->nullable(); $t->dateTime('received_at')->nullable(); $t->text('snippet')->nullable();
            $t->string('kind', 20)->default('OTHER'); $t->string('platform', 30)->nullable(); $t->string('trust', 10)->default('UNKNOWN');
            $t->string('status', 12)->default('NEW'); $t->unsignedBigInteger('dup_of')->nullable(); $t->unsignedInteger('dup_count')->default(0);
            $t->unsignedBigInteger('fk_id_branch')->nullable(); $t->unsignedBigInteger('fk_id_sale')->nullable();
            $t->decimal('amount', 12, 2)->nullable(); $t->char('currency', 3)->nullable(); $t->string('ref', 80)->nullable(); $t->unsignedTinyInteger('confidence')->default(0);
            $t->string('link_table', 40)->nullable(); $t->unsignedBigInteger('link_id')->nullable(); $t->unsignedBigInteger('task_id')->nullable(); $t->date('due_at')->nullable();
            $t->text('files_json')->nullable(); $t->string('why', 250)->nullable(); $t->string('fingerprint', 64)->nullable();
            $t->dateTime('created_at')->nullable(); $t->dateTime('updated_at')->nullable();
            $t->unique(['fk_id_ent', 'provider_id']); $t->index(['fk_id_ent', 'status', 'kind']); $t->index(['fk_id_ent', 'fingerprint']); $t->index('fk_id_branch');
        });
        if (! Schema::hasTable('mail_rules')) {
            Schema::create('mail_rules', function (Blueprint $t) {
                $t->id(); $t->unsignedBigInteger('fk_id_ent')->default(1); $t->string('match_from', 190); $t->string('match_subject', 250)->nullable();
                $t->string('kind', 20); $t->string('platform', 30)->nullable(); $t->unsignedTinyInteger('f_trusted')->default(1); $t->unsignedTinyInteger('f_active')->default(1);
                $t->integer('sort')->default(100); $t->string('note', 190)->nullable(); $t->unsignedBigInteger('fk_id_branch')->nullable(); $t->dateTime('created_at')->nullable();
            });
            // the starting list – every row can be changed or switched off on the Mail screen (Rules); a domain matches itself and its sub-domains
            $seed = [
                ['wise.com', 'received|sent you|money in|arrived', 'MONEY_IN', 'Wise'], ['wise.com', 'sent|paid|money out', 'MONEY_OUT', 'Wise'],
                ['paypal.co.uk', 'received|sent you', 'MONEY_IN', 'PayPal'], ['paypal.com', 'received|sent you', 'MONEY_IN', 'PayPal'],
                ['payoneer.com', 'received|payment', 'MONEY_IN', 'Payoneer'], ['worldfirst.com', 'received|arrived', 'MONEY_IN', 'WorldFirst'],
                ['ebay.co.uk', 'payout|sent your|on its way|paid out', 'PAYOUT', 'eBay'], ['ebay.com', 'payout|sent your|on its way|paid out', 'PAYOUT', 'eBay'],
                ['amazon.co.uk', 'disbursement|payment|transfer', 'PAYOUT', 'Amazon'], ['amazon.com', 'disbursement|payment|transfer', 'PAYOUT', 'Amazon'],
                ['etsy.com', 'deposit|payment', 'PAYOUT', 'Etsy'], ['tiktok.com', 'settlement|payout|withdraw', 'PAYOUT', 'TikTok'], ['onbuy.com', 'payout|payment', 'PAYOUT', 'OnBuy'],
                ['ebay.co.uk', null, 'MARKETPLACE', 'eBay'], ['ebay.com', null, 'MARKETPLACE', 'eBay'], ['amazon.co.uk', null, 'MARKETPLACE', 'Amazon'], ['amazon.com', null, 'MARKETPLACE', 'Amazon'],
                ['etsy.com', null, 'MARKETPLACE', 'Etsy'], ['tiktok.com', null, 'MARKETPLACE', 'TikTok'], ['onbuy.com', null, 'MARKETPLACE', 'OnBuy'], ['temu.com', null, 'MARKETPLACE', 'Temu'],
                ['aliexpress.com', null, 'SUPPLIER', 'AliExpress'], ['alibaba.com', null, 'SUPPLIER', 'Alibaba'],
                ['royalmail.com', null, 'CARRIER', 'Royal Mail'], ['evri.com', null, 'CARRIER', 'Evri'], ['dpd.co.uk', null, 'CARRIER', 'DPD'],
                ['hsbc.co.uk', null, 'BANK', 'HSBC'], ['barclays.co.uk', null, 'BANK', 'Barclays'], ['lloydsbank.co.uk', null, 'BANK', 'Lloyds'], ['natwest.com', null, 'BANK', 'NatWest'],
                ['monzo.com', null, 'BANK', 'Monzo'], ['starlingbank.com', null, 'BANK', 'Starling'], ['revolut.com', null, 'BANK', 'Revolut'], ['tide.co', null, 'BANK', 'Tide'],
                ['wise.com', null, 'BANK', 'Wise'], ['paypal.com', null, 'BANK', 'PayPal'], ['paypal.co.uk', null, 'BANK', 'PayPal'],
            ];
            foreach ($seed as $i => [$from, $subj, $kind, $pf]) DB::table('mail_rules')->insert(['fk_id_ent' => 1, 'match_from' => $from, 'match_subject' => $subj, 'kind' => $kind, 'platform' => $pf, 'f_trusted' => 1, 'f_active' => 1, 'sort' => $subj ? 10 + $i : 200 + $i, 'created_at' => now()]);
        }
        if (! DB::table('sidebar_modules')->where('module_key', 'M_1_MAIL')->exists())
            DB::table('sidebar_modules')->insert(['id_module' => (int) DB::table('sidebar_modules')->max('id_module') + 1, 'module_key' => 'M_1_MAIL', 'module_name' => 'Mail', 'icon' => 'mail', 'url' => '#/mail', 'parent_id' => 90100,
                'sort_order' => 30, 'e_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(), 'fk_id_module' => 0, 'department' => null, 'f_new_tab' => 0, 'roles' => 'OWNER, MANAGER, FINANCE, ACCOUNTANT, TL, VA', 'screen_no' => null, 'forms' => null]);
        foreach ([['MAIL_ACTION', 'An email asks for action', 'shop.va,role:OWNER', '#/mail'], ['MAIL_MONEY', 'Money or a bill in an email waits for its proof', 'role:FINANCE', '#/mail?tab=money']] as [$code, $name, $to, $link])
            if (! DB::table('sys_rules')->where('rule_code', $code)->exists())
                DB::table('sys_rules')->insert(['rule_code' => $code, 'name' => $name, 'module' => 'Mail', 'level' => 'NORMAL', 'assign_to' => $to, 'due_days' => 2, 'handler' => 'MailIntake::tasks', 'f_active' => 1, 'priority' => 'HIGH', 'category_id' => 1, 'dedupe_key' => $code . ':<email>', 'auto_close' => 'done on the Mail screen', 'fix_link' => $link]);
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_messages'); Schema::dropIfExists('mail_rules');
        DB::table('sys_rules')->whereIn('rule_code', ['MAIL_ACTION', 'MAIL_MONEY'])->delete(); DB::table('sidebar_modules')->where('module_key', 'M_1_MAIL')->delete();
    }
};
