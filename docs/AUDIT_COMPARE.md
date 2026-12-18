# Audit Desk vs MoreOrderz – which is better? (19-12-2026, look only)

**What was compared**
- Audit Desk: GitHub repo `audit-desk` (v3.38.x) – the same code runs at audit.moreorderz.com (`/next/`). A browser app: `lib/engine.js` (~900 lines, the audit engine), a React screen set (Today, Import, Fix it, To do, Board, Group report, Trends, Bank match, Close months, Cases, Partners …), OCR, a night job. Its tests include a **golden set**: fake eBay orders / transaction / AliExpress files with every monthly answer known to the penny.
- MoreOrderz: the whole business tool (sales, stock with lots, buying, drop-ship matching, settlements of every marketplace, ledger, team pay, accounts register, SKU centre).

**The test that decides accuracy** – Audit Desk's own golden files were run through OUR pipeline (`tests/Feature/GoldenAuditTest.php`, now part of every suite):

| Figure (Aug, Sep, Oct) | Result |
|---|---|
| Orders, units, sales | equal to the penny, every month |
| Cost of goods (AliExpress buys matched to the orders) | equal to the penny after 3 fixes found by this test (below) |
| Orders without a cost | the same orders, every month |
| Money (fees, ads, subscription, postage, claims) | equal in total; ours books by **payout**, Audit Desk by **sale month** (46.33 waiting for its payout, 15.27 held) – a basis difference, not an error |

**Fixes made in ours because of this test**
1. AliExpress' own export read as xlsx, with its other headings and ISO dates.
2. A supplier order placed from the day before the sale to 3 weeks after it counts as one more matching sign (only next to the postcode / phone).
3. Sales at the end of a month are matched to supplier orders placed in the first days of the next month.

**What each does better**
- Audit Desk: sale-month view of the money; AliExpress refund amounts read from the export's refund column; very guided month close for a VA; runs without our database.
- MoreOrderz: one database for everything (a sale, its buy, its stock lot, its fee, the VA's pay and the partner share are the same record); every marketplace, not only eBay; locks, audit log, permissions; now passes Audit Desk's own accuracy test.

**Recommendation**
Keep MoreOrderz as the one system. Keep Audit Desk's golden test inside our suite (done) so accuracy can never slip. Still to take over from Audit Desk: (a) a sale-month money view next to the payout view; (b) AliExpress refund amounts from the export. Until (a) exists, Audit Desk is a useful independent second check – not a second place to keep data.
