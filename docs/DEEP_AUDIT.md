# Deep audit – running record

Started 04-12-2026 on the owner's word (03-12 23:55). Module by module, fixed on the spot. Demo data only; nothing on live is changed except deploying fixes.
Tool: `tools/dev/audit-sweep.cjs` (opens every menu screen, records script errors, failed calls, missing heading / help / Add, "NaN / undefined" on screen, thin pages).

## Round 1 – every screen of the menu opened once (232 lines, 19 groups) – 04-12

| Group | Screens | Result |
|---|---|---|
| Home | 9 | clean |
| Research | 2 | clean |
| Buying | 19 | 2 found, 2 fixed |
| Inventory | 7 | clean |
| Receiving & Warehouse | 19 | 2 found, 2 fixed |
| Products & Listings | 15 | clean |
| Selling | 11 | 1 found, 1 fixed |
| Dispatch | 8 | 2 found, 2 fixed |
| Returns & Customers | 3 | clean |
| Money | 15 | clean |
| Month Close & Audit | 9 | clean (Taxation asks for two-step sign-in – meant) |
| Invoicing | 9 | 1 noted |
| Partners & Investors | 10 | clean |
| People & Accounts | 14 | clean |
| Tasks | 11 | clean |
| Documents | 3 | clean |
| Import Center | 6 | clean |
| Reports | 2 | clean |
| Setup | 28 | 3 found, 3 fixed |

No script error on any screen.

### Found and fixed
1. **Nine built screens showed in the menu as "Coming soon"** (and only the Owner saw them at all): Sourcing reports, Warehouse mode, Putaway, Inbound shipments (FBA / 3PL), Stock alerts, Lost parcels & claims, Gen-1 sale ↔ buy, Sourcing settings, Warehouse settings. The menu ignored the line's own address. Fixed – every role with the right sees and opens them.
2. **Dispatch: Pick lists, Pack and Courier handover all opened the same orders page.** Each now opens its own tab of the Work screen.
3. **Label designer menu line opened the Label templates list** (it carried that line's number). Fixed.
4. **"NaN" on lists** where a money box holds words (Landed cost, Bank statement profiles) and in a total of an empty column. Fixed – the words show, an empty total shows "–".
5. **Arrange (⚙) was not kept on screens whose address has a second part** (Stock ledger, Lots, Pool, Counts, Held stock, a product page…): saving and reading the layout failed silently. Fixed.

### Noted, left as it is (with the reason)
- My invoices / My investor account / My sales say "Your login does not have investor portal access" for the Owner – these three are the partner's own screens; the Owner's views are Partners › Each partner. (Could be hidden for a login without a portal – round 2.)
- The same screen under two menu names: Buying dashboard = Cycle workspace, Stock dashboard = Stock on hand, Bank & cash = Reconciliation, Audit dashboard = Month close, Partners dashboard = Statements. Harmless; to merge or split in round 2 with each module.
- Empty lists on demo data are not faults.

## Round 2 – inside each module (next)
Open records, forms, every button and dropdown, numbers that should click through, links between records, the day's exchange rate on money, the owner's rules 0–5. Order: Buy & Receive → Inventory → Products & Selling → Money → Partners → Tasks → Team & Documents → Data & Reports → Setup.
