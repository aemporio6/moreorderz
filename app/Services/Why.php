<?php

namespace App\Services;

/**
 * THE BIG PLAN 5.3 (owner 04-12-2026): "why" on every number. Every number tile of every screen says HOW it is worked out (the rule) and
 * opens the RECORDS behind it (a screen / list), or – when its records are the list right below it on the same screen – says so.
 * One table here, matched by screen + tile label; the front end puts it on every tile (the "?" shows the rule; a tile without its own link
 * opens the records). The sweep tools/dev/audit-figures.cjs lists every tile of every screen (tests/fixtures/figures.json) and
 * WhyTest checks that each one has its why. Reads only.
 */
class Why
{
    public const BELOW = 'below';

    /** [screen (route prefix, '*' = any), label pattern (regex, case-insensitive), the rule, the records (route | BELOW)] – first match wins */
    public const RULES = [
        // ---------- recheck 05-12: Security (9.9), Exports and downloads (9.8), Person codes (8.2f) ----------
        ['#/security', '^logins', 'Logins that are switched on (a switched-off login cannot sign in).', self::BELOW],
        ['#/security', '^no two-step', 'Switched-on logins without the phone-app code yet – each is asked to set it up at his next sign-in.', '#/security?show=nots'],
        ['#/security', '^no fingerprint', 'Switched-on logins without a fingerprint / face on any device (My account › Fingerprint / face).', '#/security?show=nofp'],
        ['#/security', '^may open secrets', 'Logins you named on their access card ("May open secrets"), besides the Owner – each opens with his own second step and you are told.', '#/security?show=secrets'],
        ['#/security', '^cannot take data out', 'Logins whose access card has "Download / export" off – no Export button and no file.', '#/security?show=noexp'],
        ['#/security', '^devices signed in', 'Trusted devices that stay signed in (30 days, 400 for the Owner and a Partner, renewed by use).', self::BELOW],
        ['#/security', '^unusual downloads', 'Unusual exports and downloads you have not opened yet (many rows, bank / personal data, at night, a new device).', '#/exports?unusual=1'],
        ['#/exports', '^files today', 'Every file that left the tool today through a signed-in person – exports, downloads, PDFs, labels, Copy.', self::BELOW],
        ['#/exports', '^unusual today', 'Today\'s files that told you at once: many rows (your choice EXPORT_ALERT_ROWS), bank / personal data, at night, the first file from a device.', '#/exports?unusual=1'],
        ['#/exports', '^cannot take anything out', 'Logins whose access card has "Download / export" off.', '#/security?show=noexp'],
        ['#/messages', '^sent today', 'E-mails and WhatsApp messages that left the tool today (sent time) – press to see them in the log below.', self::BELOW],
        ['#/messages', '^delivered today', 'WhatsApp messages Meta says reached the phone today (two grey ticks). E-mail has no delivery receipt.', self::BELOW],
        ['#/messages', '^read today', 'WhatsApp messages opened today (two blue ticks) – only when the person has read receipts on.', self::BELOW],
        ['#/messages', '^received today', 'WhatsApp messages the team wrote to the MoreOrderz number today. Each one opens his free 24 hours.', self::BELOW],
        ['#/messages', '^in the line', 'Messages waiting to go: quiet hours, no connection yet, or a retry after an error.', self::BELOW],
        ['#/messages', '^waiting free', 'WhatsApp messages held because the person has not written in 24 hours and paid messages are off (choice WA_PAID_MESSAGES). They go free as soon as he writes; after 7 days they are given up.', self::BELOW],
        ['#/messages', '^not sent', 'Messages that could not go in the last 7 days – press a line to see why and to try again.', self::BELOW],
        ['#/messages', '^paid whatsapp', 'WhatsApp messages Meta charged for this month (Meta tells the tool with each message). With "Only free messages" this stays 0.', '#/choices'],
        ['#/person-codes', '^people', 'Every person with a code.', self::BELOW],
        ['#/person-codes', '^codes to change', 'People whose code is not yet in the 001, 002 … form – the new code is shown on their line.', self::BELOW],
        ['#/person-codes', '^used twice', 'Codes that two or more people have now – each gets the next free number.', self::BELOW],
        // ---------- Forecasts (5.2) ----------
        ['#/forecasts', '^in the banks now', 'The booked balance of every company bank account, in the base currency.', '#/bank'],
        ['#/forecasts', '^lowest in 13 weeks', 'Bank now + money due in − money due out, week by week; the lowest week of the next 13 (supplier terms, freight, duty, approved withdrawals, payouts of booked statements).', '#/forecast'],
        ['#/forecasts', '^with the planned orders', 'The same weeks, also paying the orders the demand forecast says to place (deposit on the order day, balance after production, freight + duty on arrival).', '#/forecasts?tab=demand'],
        ['#/forecasts', '^money runs out', 'The first of the 13 weeks whose balance goes below 0 – first as due, else with the planned orders.', '#/forecast'],
        ['#/forecasts', '^order now', 'Products whose order-by date has passed: stock + coming will run out before a new order can arrive (whole cycle + safety days).', '#/icc'],
        ['#/forecasts', '^order this week', 'Products whose order-by date is in the next 7 days.', '#/icc'],
        ['#/forecasts', '^to order in 13 weeks', 'Products whose order-by date falls in the next 13 weeks.', '#/icc'],
        ['#/forecasts', '^products forecast', 'Products sold in the last 90 days or on the order board, worked out by the order board\'s rules without saving.', self::BELOW],
        ['#/forecast', '^in the banks now', 'The booked balance of every company bank account, in the base currency.', '#/bank'],
        ['#/forecast', '^at the end', 'Bank now + every amount due in − every amount due out, up to the last week shown.', self::BELOW],
        ['#/forecast', '^sales not settled', 'Ledger account 1100: sales booked but not paid out by the marketplace yet – no date, so not in the weeks.', '#/settlements'],
        ['#/forecast', '^held back', 'Ledger account 1120: money the marketplaces keep back (reserves) – no date, so not in the weeks.', '#/settlements'],
        // ---------- Control room, automatic steps, alarms, today ----------
        ['#/control', '^failed', 'Checks of the last run that found something wrong (red) – each line below says what and opens it.', self::BELOW],
        ['#/control', '^to look at', 'Checks of the last run that found something to look at (amber).', self::BELOW],
        ['#/control', '^green', 'Checks of the last run with nothing found.', self::BELOW],
        ['#/control', '^last \d+ checks', 'Red and amber of the last runs, oldest left – the trend.', self::BELOW],
        ['#/auto-steps', '^done by itself', 'Automatic steps of today that were sure enough (at least the "sure" level) and were done without a hand.', '#/auto-steps?result=AUTO'],
        ['#/auto-steps', '^suggested', 'Fairly-sure steps waiting for one press (Accept / Not this).', '#/auto-steps?result=SUGGESTED'],
        ['#/auto-steps', '^asked', 'Steps the tool was not sure about – a person decides.', '#/auto-steps?result=ASKED'],
        ['#/auto-steps', '^answered today', 'Suggestions and questions a person answered today (accepted, refused or done by hand).', '#/auto-steps?result=ACCEPTED'],
        // ---------- Inventory / stock ----------
        ['#/inventory', '^units in stock', 'Units on hand in every own place (stock ledger: lots × places), FBA not counted here.', '#/stock'],
        ['#/inventory', '^value at cost', 'Units on hand × the landed cost of their own lot.', '#/stock/lots'],
        ['#/inventory', '^amazon fba', 'Units in the Amazon FBA places of the ledger (one per Amazon shop).', '#/fba-check'],
        ['#/inventory', '^on the way', 'Units shipped by suppliers or sent between places, not received yet.', '#/src-transit'],
        ['#/inventory', '^out of stock', 'Products with sales or listings and 0 units available.', '#/stock-alerts'],
        ['#/inventory', '^to order', 'Products the order board (ICC) says to order now or this week.', '#/icc'],
        ['#/inventory', '^aged', 'Units in lots received more than 180 days ago.', '#/stock/lots'],
        ['#/inventory', '^listings', 'Listings of these products in all shops.', '#/list/listing'],
        ['#/stock', '^units in stock', 'Units on hand in every place of the stock ledger.', self::BELOW],
        ['#/stock', '^value at cost', 'Units on hand × the landed cost of their own lot.', '#/stock/lots'],
        ['#/stock', '^low stock', 'Products below their reorder point.', '#/stock-alerts'],
        ['#/fba-check', '^amazon says', 'Units in Amazon\'s last inventory report (sellable).', self::BELOW],
        ['#/fba-check', '^ledger has', 'Units the stock ledger has in the FBA places for the same SKUs.', self::BELOW],
        ['#/fba-check', '^lines to check', 'SKUs where Amazon and the ledger differ.', self::BELOW],
        ['#/fba-check', '^skus not known', 'SKUs / ASINs in Amazon\'s report not linked to a product yet – link each once.', self::BELOW],
        ['#/fba-check', '^matching', 'SKUs where Amazon and the ledger agree.', self::BELOW],
        ['#/amazon-reports', '.', 'The report dropped on this screen and how many lines it has.', self::BELOW],
        ['#/orders', '^to pick', 'Order lines reserved on stock, not on a pick list yet.', '#/work'],
        ['#/orders', '^short', 'Order lines with not enough stock to reserve.', '#/stock/pool'],
        ['#/orders', '^on pick lists', 'Order lines on a pick list, not picked yet.', '#/work'],
        ['#/orders', '^picked', 'Order lines picked, waiting to be packed.', '#/work'],
        ['#/orders', '^ready for courier', 'Parcels packed and labelled, not handed over yet.', '#/work'],
        // ---------- Buying ----------
        ['#/buying', '^payments due', 'Payment terms of confirmed POs still open, with their amount in the base currency at the PO rate.', '#/supplier-schedule'],
        ['#/buying', '^on the way', 'Sourcing shipments not arrived; "overdue" = past their expected arrival.', '#/src-transit'],
        ['#/buying', '^grn to post', 'Goods received notes not posted to stock yet.', '#/list/t_src_grn'],
        ['#/buying', '^lots with provisional cost', 'Stock lots whose landed cost is not final yet (freight / duty still to come).', '#/stock/lots'],
        ['#/buying', '^paid ahead', 'Ledger account 1300: paid to suppliers for goods not received yet.', '#/ledger'],
        ['#/buying', '^owed to suppliers', 'Ledger account 2000: goods received, not paid yet.', '#/ledger'],
        ['#/buying', '^(rfq|samples|purchase orders|payment schedule|production|qc|destination|shipments|freight|customs|landing|inventory receiving)', 'Open cycles standing at this stage – press it to show only them in the list below.', self::BELOW],
        ['#/buying', '^(research open|cycles open|pos to confirm|open po value|paid so far|scheduled terms|due in 7 days)', 'Counted from the open buying records – press it to open them.', null],
        // ---------- Selling / money ----------
        ['#/sales', '^records', 'Sale lines that match the filters above.', self::BELOW],
        ['#/sales', '^total sale', 'Sum of the sale amounts of these lines (base currency).', self::BELOW],
        ['#/sales', '^total buy', 'Sum of the cost of the goods of these lines (the lots they used).', self::BELOW],
        ['#/sales', '^profit before fee', 'Total sale − total buy.', self::BELOW],
        ['#/sales', '^marketplace fee', 'Fees of these lines from the marketplace money files (or the shop\'s fee rate until the file is in).', '#/settlements'],
        ['#/sales', '^va share', 'The VA\'s share of these lines by his agreement.', '#/va-statements'],
        ['#/sales', '^net profit', 'Profit before fee − marketplace fee − VA share.', '#/profit'],
        ['#/sales', '^total loss', 'Lines that lost money (refunds, fees above the margin).', self::BELOW],
        ['#/settlements', '^loaded, not booked', 'Marketplace money files loaded but not booked to the ledger yet.', self::BELOW],
        ['#/settlements', '^booked, payout not on bank', 'Booked statements whose payout is not matched to a bank line yet.', '#/bank'],
        ['#/settlements', '^paid to bank', 'Statements whose payout is matched to a bank line.', self::BELOW],
        ['#/settlements', '^refund proposals', 'Refunds found in the money files, waiting for a decision.', '#/refunds'],
        ['#/bank', '.', 'The booked balance of this bank account: its opening balance + every bank line booked.', self::BELOW],
        ['#/expenses', '^booked in', 'Expenses booked in this month (base currency).', self::BELOW],
        ['#/expenses', '^waiting for approval', 'Expenses above the limit waiting for a second person.', '#/approvals'],
        ['#/loans', '^borrowed', 'Loans taken, minus what was paid back.', self::BELOW],
        ['#/loans', '^lent', 'Loans given, minus what came back.', self::BELOW],
        ['#/ledger', '^trial balance', 'Debit − credit of every journal line: 0.00 means the books balance.', self::BELOW],
        ['#/ledger', '^income', 'Income accounts (4xxx) of the dates shown.', self::BELOW],
        ['#/ledger', '^costs', 'Cost and expense accounts (5xxx–6xxx) of the dates shown.', self::BELOW],
        ['#/ledger', '^profit', 'Income − costs of the dates shown, from the journal.', self::BELOW],
        ['#/profit', '^sales', 'Confirmed sale lines of the dates and shop chosen – every figure in the table opens its sale lines, file and row.', self::BELOW],
        ['#/profit', '^after cost of goods', 'Sales − the landed cost of the lots the sales used.', self::BELOW],
        ['#/profit', '^profit by the books', 'Profit from the journal for the same dates – the difference is shown when they do not agree.', '#/ledger'],
        ['#/profit', '^profit', 'Sales − cost of goods − marketplace fees, ads and refunds − expenses.', self::BELOW],
        ['#/subscriptions', '^active', 'Subscriptions switched on.', self::BELOW],
        ['#/subscriptions', '^cost per month', 'Each active subscription\'s price brought to a month (a year ÷ 12).', self::BELOW],
        ['#/subscriptions', '^overdue', 'Subscriptions whose renewal date has passed and is not paid.', self::BELOW],
        ['#/subscriptions', '^due in 7 days', 'Subscriptions renewing in the next 7 days.', self::BELOW],
        // ---------- Setup / other ----------
        ['#/health', '^failed events', 'Events whose handler failed (the error log has the reason) – retried by the jobs.', self::BELOW],
        ['#/health', '^events done', 'Events handled by their listeners.', self::BELOW],
        ['#/health', '^open tasks', 'Tasks not done yet, of every person.', '#/tasks'],
        ['#/health', '^records in search', 'Records the universal search can find (put in every night).', self::BELOW],
        ['#/health', '^active users', 'Logins switched on.', '#/users'],
        ['#/old-tool-check', '.', 'Counted from the old-tool check table – each line below.', self::BELOW],
        ['#/accounts', '^secrets in the vault', 'Passwords and keys kept sealed in the vault (only counted – never shown).', '#/shop-health'],
        ['#/messages', '^e-mail', 'E-mails sent or received through the tool.', self::BELOW],
        ['#/messages', '^waiting', 'Messages waiting to be sent (queue).', self::BELOW],
        ['#/mytool-link', '.', 'The state of the link with MY TOOL.', self::BELOW],
        ['#/learned', '.', 'What the tool learned from people\'s choices – each line below with times used.', self::BELOW],
        // ---------- tiles that open their own list (the rule only) ----------
        ['#/accounts', '^people', 'Persons and companies in People & Accounts (not switched off).', null],
        ['#/accounts', '^staff in work', 'People with an employment that has not ended.', null],
        ['#/accounts', '^companies', 'Legal companies in People & Accounts.', null],
        ['#/accounts', '^shops', 'Seller accounts (shops) of this company.', null],
        ['#/accounts', '^bank accounts', 'Bank accounts of people and companies, with their codes.', null],
        ['#/accounts', '^credit cards', 'Credit cards kept in People & Accounts.', null],
        ['#/accounts', '^subscriptions', 'Subscriptions that are switched on.', null],
        ['#/messages', '^whatsapp', 'WhatsApp messages sent or received through the tool.', null],
        ['#/shop-stock-check', '^shows more', 'Listings whose shop quantity (from the shop\'s active listings report) is above what we can send – orders we cannot fill.', null],
        ['#/shop-stock-check', '^shows less', 'Listings whose shop quantity is below what we can send – lost sales.', null],
        ['#/shop-stock-check', '^not reported', 'Listings without a quantity in the shop\'s last listings report.', null],
        ['#/shop-stock-check', '^matches', 'Listings whose shop quantity equals what we can send.', null],
        ['#/stock-send', '^would go to 0', 'Listings the marketplace still shows, but we have none left to send.', null],
        ['#/stock-send', '^fewer', 'Listings that show more than we can send.', null],
        ['#/stock-send', '^more', 'Listings that show less than we can send, or whose quantity on the marketplace is not known yet.', null],
        ['#/stock-send', '^right', 'Listings that already show what we can send.', null],
        ['#/stock-send', '^never touched', 'Listings without a product, whose product never had stock in the tool, or that a supplier sends. The tool leaves them alone.', null],
        ['#/tasks', '^open', 'Tasks not done, cancelled or approved.', null],
        ['#/tasks', '^late', 'Open tasks past their due date.', null],
        ['#/tasks', '^stuck', 'Open tasks without a change for longer than their category allows.', null],
        ['#/tasks', '^due today', 'Open tasks due today.', null],
        ['#/tasks', '^waiting (approval|on me)', 'Tasks done by their person, waiting for the approver.', null],
        ['#/tasks', '^no due date', 'Open tasks without a due date.', null],
        ['#/tasks', '^closed this week', 'Tasks done since Monday.', null],
        ['#/tasks', 'score', 'The average task score of the last 30 days (on time, quality, approved first time).', null],
        ['#/listing-ready', '^ready to list', 'Own-brand products that have a picture, EAN, price, parcel weight and size, and a description.', null],
        ['#/listing-ready', '^no ', 'Own-brand products missing this – fill it right in the line.', null],
        ['#/customers', '^customers', 'Buyers made one customer by name + postcode on the same marketplace (every night).', null],
        ['#/customers', '^bought more than once', 'Customers with more than one order.', null],
        ['#/customers', '^flagged', 'Customers flagged by a person (note kept).', null],
        ['#/customers', '^with a refund', 'Customers with at least one refunded order.', null],
        ['#/money', '^cash in bank', 'The booked balance of every company bank account (base currency).', null],
        ['#/money', '^sales not settled', 'Ledger account 1100: sales booked, not paid out by the marketplace yet.', null],
        ['#/money', '^payouts on the way', 'Payouts of booked statements not on the bank yet.', null],
        ['#/money', '^stock at cost', 'Ledger account 1200: stock at its landed cost.', null],
        ['#/money', '^paid to suppliers in advance', 'Ledger account 1300: paid to suppliers for goods not received yet.', null],
        ['#/money', '^expenses this month', 'Expenses booked this month (base currency).', null],
        // ---------- Home / role dashboards (every one opens its records) ----------
        ['#/home', '^done by itself', 'Bank lines, sale lines, files and tasks of today that went through without a hand, out of all of them.', null],
        ['#/home', '^sales this month', 'Confirmed and pending sale lines of this month (base currency).', null],
        ['#/home', '^(my tasks|needs action|waiting for approval|who is away|what to do next)', 'Counted from the task, approval and decision records you may see.', null],
        ['#/home', '^(system health|data health|ledger)', 'The last checks of the tool itself (jobs, data, books).', null],
        ['#/home', '^(supplier payments due|shipments on the way|purchase orders open)', 'From the buying records: open terms, shipments, POs.', null],
        ['#/home', '^(stock value|low stock|stock cover|units to put away|stock counts open|held units)', 'From the stock ledger and the order board.', null],
        ['#/home', '^(orders|open customer cases|listings not live|returns)', 'From the orders, cases, listings and returns of your shops.', null],
        ['#/home', '^(statements to book|payouts not on the bank|months to lock)', 'From the marketplace money files, bank lines and Close month.', null],
        ['#/home', '.', 'The screens of this part you may open – press to open the part.', null],
        ['*', '.', 'Worked out live from the records of this company – nothing is typed by hand.', null],
    ];

    /** The why of one tile: [rule, records (route | BELOW | null = the tile's own link)] */
    public static function find(string $route, string $label): array
    {
        $route = '#/' . ltrim(preg_replace('/^#\/?/', '', $route), '/'); $l = mb_strtolower(trim($label));
        foreach (self::RULES as [$scr, $re, $rule, $url]) {
            if ($scr !== '*' && ! ($route === $scr || str_starts_with($route, $scr . '?') || str_starts_with($route, $scr . '/'))) continue;
            if (preg_match('/' . $re . '/iu', $l)) return ['rule' => $rule, 'records' => $url, 'specific' => $scr !== '*'];
        }
        return ['rule' => self::RULES[count(self::RULES) - 1][2], 'records' => null, 'specific' => false];
    }

    /** For the front end (in boot): the table itself. */
    public static function table(): array { return array_map(fn ($r) => ['s' => $r[0], 're' => $r[1], 'rule' => $r[2], 'url' => $r[3]], self::RULES); }
}
