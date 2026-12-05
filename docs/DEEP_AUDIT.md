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

## Round 2 – inside each module

Order: Buy & Receive → Inventory → Products & Selling → Money → Partners → Tasks → Team & Documents → Data & Reports → Setup. Each list: its rows, the record page, the New form (what can be typed, what is asked, an empty save), dropdowns, numbers shown as bare ids.

### Module 1a – Buying (04-12): 17 lists + PO page, cycle page, research page, the three purchase screens

| Checked | Found | Fixed |
|---|---|---|
| 21 lists, 12 record pages, 21 New forms, 11 screens | 13 | 13 |

**Found and fixed**
1. **The "Company" box of 31 forms offered the legal companies, but it is saved as the workspace of the record.** On live the box opened as "[Saved: 1] (re-select from list)"; had a company been chosen there, the record would have left the workspace (nothing was – every stored number is right). The box now offers the workspace(s) the person works in, already chosen; the save refuses a number that is not a workspace. A legal-company box (brand › company) now gets the workspace's main legal company, or stays empty.
2. **"New" on the Cycles, Quick buy, Direct PO and Old purchase lists opened a plain form in which Product and Supplier could not be chosen** – it could never be saved. New now opens the real screen (Quick buy, Direct PO, Old purchase); "New cycle" asks how the purchase starts (new idea · Direct PO · Quick buy · Old purchase). "Record a purchase" on a product opens Quick buy with the product.
3. **"Approved by", "Received by", "Researcher", "Picker", "Counted by"… (40 boxes) showed a bare number** or offered the wrong list: they hold a login, and offered people. They now offer the logins and show the name.
4. **A form's "% complete" was worked out on the wrong table** for 8 forms (product on its investor rows, supplier on its bank rows, cycle / quick buy on cartons, task on its checklist). Now on the form's own table – the nightly run re-scores.
5. **Supplier form: three bank boxes that could never be typed in.** A supplier's bank account is its own record (phone check + approval before the first payment). The boxes are gone; the supplier's page shows **Bank accounts** and has **＋ Bank account**.
6. **Landed-cost and freight codes showed "NaN" on their record** (marked as money). Fixed.
7. **Freight allocation method** (landed cost) and **Emergency relation** (person) were free text though a central list exists – now dropdowns from the list.
8. **A supplier was shown by its code alone in every dropdown** – now "Name · code"; such a text still opens the supplier when pressed.
9. Uploaded by (sourcing documents) – the login's name instead of a number.

10. **Receiving screens** (first half): Held stock and Stock alerts offered "Add allocation", Putaway "Add grn" – each now offers its own things (stock adjustment, count, move) and short names keep their capitals (GRN, PO). The stock ledger's source reads "GRN-0004" and opens it (was "GRN #4"). A dropdown with nothing chosen showed "0" in lists – now "–".

**Looked at, right as it is**: PO page (lines, terms, payments with the rate of their own day locked – "1,500.00 USD · rate 0.7900 = 1,185.00 GBP", shipments, lots, packing, supplier links, documents, messages); cycle page (12 steps, needs action, quantity check, contacts); an empty save says which box is missing and marks it; every form has Quick / Full, Undo, Fill from last, + Add on its dropdowns.

**Noted for later**: step forms (production, QC, shipment, freight, customs) ask for nothing when opened from their bare list – inside a cycle they carry the cycle; the nine step lists could hide "New" outside a cycle.

### Module 1b + 2 – rest of Receiving, Inventory, and every form of the tool (04-12)

| Checked | Found | Fixed |
|---|---|---|
| 18 screens with their tabs, the product story (13 tabs), all 235 forms of Create, the Add button of 170 screens | 8 | 8 |

**Found and fixed**
1. **"#/create/<form>" opened nothing** – three menu lines (Quick buy, Old purchase entry, Direct PO), "Make many bins" and "+ New PO" on a product pointed there. It now opens the form (or the form's real screen).
2. **Person or company form: Roles could not be chosen and a role given by "Add partner" was never saved**; Companies, E-mail, Mobile, ID boxes stood there dead with red stars. Roles are now chosen and saved; "New person or company" asks first who is being added (managed account / outside contact) like everywhere else.
3. **Dead boxes on forms, the general rule:** a box that belongs to another record and that nothing fills is no longer shown empty on a new record, and a box that cannot be typed is never marked as required (product "Opening stock *", invoice settings "Effective from *"…). All 235 forms opened one by one: none has a required box that cannot be typed any more.
4. **Stock transfer, Stock adjustment, Capital call in Create** opened a plain form that could not do the job (a transfer had no "To"). They now open the real ones (Move stock, Adjust stock, Capital calls).
5. **"Make many bins"** opens the bin maker (was a dead link).
6. **The + Add button named the wrong thing on about 45 screens** (Stock on hand → "Add allocation", My partner account → "Add SKU home", Plan & progress → "Add allocation", Month close → "Add profit route", Inventory setup → "Add ICC inputs"…). It names a thing only when that thing is the screen's own (its forms, or every word of the form's name is in the screen's name: Stock counts → "Add stock count"); otherwise it is plain "Add ▾" with the nearest things inside.
7. Shop quantity check → Add listing; Inventory setup → Add location; Accounts / Everything under a person → Add person or company; Task templates → Add task template; Who is away → Add absence.
8. Work screen tabs, counts, SKU homes, warehouse mode, pool, FBA check, shop quantity check, group variations, Amazon reports, the product story's 13 tabs: no script error, no junk text.

**Noted for later**: Held stock shows the kind in small letters beside the place ("Damaged damaged"); warehouse mode shows the switch codes (WH_ZONES_ON) under their names – fine for the Owner.

### Module 3 – Products & Selling (04-12): Products & Listings, Selling, Dispatch, Returns & Customers

| Checked | Found | Fixed |
|---|---|---|
| 37 screens, 16 lists with their record pages and New forms | 9 | 9 |

**Found and fixed**
1. **A product's record page was headed "#3"** – now "SKU · name", the same words as in the dropdowns.
2. **Every sale line said "Finish this record: Nature of the loss, Reason are still empty"** – the refund's details were asked for on every sale. Only a refunded line needs them now.
3. **A saved choice whose record is gone or switched off showed as a bare number** (shop › Default carrier "3"). A value that is only no longer offered shows its name; one whose record is gone says "No longer in the list (no. 3)".
4. **A dropdown with nothing chosen showed "0" on record pages** (product › Type) – now "–".
5. Five more boxes that hold a login offered the people list: case owner, refund decided by, refunded by (two forms), VA statement approved by.
6. **Sales lines asked to choose a marketplace even when there is only one** – it now opens by itself (the last scope used was already remembered).
7. New product: "Opening Stock *" was a figure worked out from the ledger shown as a required box – now "Stock now (from the ledger)", not asked for.
8. Customers: the "With a refund" tile had no number – it has one now.
9. Customers, Lost parcels, Repeated returns, Print queue, Month confirm…: nothing is added there by hand – the button is plain "Add ▾" (was "Add customer", "Add parcel", "Add return").

**Looked at, right as it is**: orders to dispatch (reserve → pick → pack → handover, packed parcels, overdue marks), sales lines with their filters and reports, fulfilment orders, hubs, refunds, returns, drop shipping orders, account health, calculator, print queue, tracking upload, my brands, listing readiness, not listed, inventory sharing, data quality, allocation plan – no script error, no junk text.

**Noted for later**: a shop's record is headed by its code ("D1") – "D1 · Demo Shop" would read better (the dropdowns already show both).

### Module 4 – Money, Month close & audit, Invoicing (04-12)

| Checked | Found | Fixed |
|---|---|---|
| 33 screens, 8 lists with their record pages and New forms | 5 | 5 |

**Found and fixed**
1. **The "Company" box of the 12 finance forms (bank account, loan, budget, withdrawal, capital call, opening balance, agreement…) offered the legal companies with nothing chosen**, though it is kept as the workspace of the record – a bank account added that way would have left the workspace. Now the workspace, already chosen; the save refuses a number that is not a workspace.
2. **Exchange rates and alert rules: pressing a line opened an empty screen** (these lines are kept by day / by code and have no page of their own). The line no longer opens a dead page.
3. **A rate typed by hand for a day could never be corrected** ("a record with the same code already exists"). Typing the rate of the same day and currency again now corrects it, says "changed from … to …", and is written in the audit log. Records already made keep the rate of their own day.
4. **A shop's record is headed "D1 · Demo Shop"** (was the code alone); every shop dropdown reads the same, and such a text still opens the shop when pressed.
5. Company bank account list: the company showed as a bare number – now its name.

**Looked at, right as it is**: Money (cash, not settled, payouts on the way, stock at cost, supplier payments in their own currency), Ledger (trial balance balanced 3,739.68 = 3,739.68, every journal with its source), Bank & cash, Payouts & settlements (each file "adds up"), Profit views (the note explains why the books differ), Cash forecast (USD dues at the day's rate), Month close, Invoices, Outstanding, Waterfall, Tax & filings, expenses, approvals, capital calls, loans, budgets, fee check, purchase audit, VA statements – no script error, no junk text.

**Noted for later**: journal notes say "Cost of sale #2" (the sale's own number would read better); Month close shows the setting names in capitals beside the statuses.

### Module 5 – Partners & Investors, People & Accounts, Tasks, Documents (04-12)

| Checked | Found | Fixed |
|---|---|---|
| 31 screens with their tabs, 11 lists with their record pages and New forms | 5 | 5 |

**Found and fixed**
1. **Each partner showed 0 products and 0 units for a partner who owns stock lots** – the Pool screen said the same partner owns 600 units. The page counted only the old product ↔ investor links. It now also counts the lots he owns (his share of a product = his units left ÷ all units left); "His stock in Inventory" filters the same way.
2. **Tasks named their record as "t_branches #1", "t_sales #2", "print_jobs #26"** – now in words: "Shop / seller account · D1 · Demo Shop", "Sale line · WEB-m-89949", "Print queue · PJ-…".
3. **Accounts › Secrets opened** showed "t_account_banks #2 · memorable_word" – now "Person › Bank accounts · •••• 3344 · Memorable Word".
4. **A person's or company's record was headed "#6"** – now its name.
5. **An investor agreement was headed "1"** – now "Demo Partner · POOL · 40 %".

**Looked at, right as it is**: Partners & investors, waterfall, investor map, accounts, contacts & chat, everything under a person, workspaces & bank links, subscriptions, merges, deadlines, task board / dashboard / all / my / weekly / templates / calendar, messages, documents, drive folders, from suppliers – no script error, no junk text.

### Module 6 – Import Center, Reports, Setup, Home, Research (04-12)

| Checked | Found | Fixed |
|---|---|---|
| 47 screens with their tabs, 15 lists with their record pages and New forms | 6 | 6 |

**Found and fixed**
1. **A form that asks for nothing saved an empty line.** 78 forms have no required box; pressing Save on an empty one made a country without a name, an opening balance of nothing, a device without a name. An empty new form now says "Nothing is filled in yet – fill at least one box, then save."
2. **"New" on Invoice calculations made an empty settled period** – it now opens the month-settling screen.
3. **Audit log and System health named records as "t_src_cycles #4", "print_jobs #27"** – now in words ("Sourcing cycle · SC-…", "Sale line · PO-000-0001"); the audit line still opens its record.
4. **Lists: a saved choice that is no longer offered showed as a bare number** (Central list values › List "70") – now its name; a central list is known by its heading.
5. **What the system has learned: "nothing chosen" (0) was learned as a habit**, and the page showed the raw box and form names ("fk_id_marketplace · invoice_calculation") – 0 is no longer learned; the page shows the box's label and the form's title.
6. Import anything, import history, watched folders, connections, MY TOOL link, decisions, reports, first-time setup, logos, carriers, printers, label designer, registry, permissions, sessions, settings, sourcing / warehouse settings, what's new, Home for each role, research: no script error, no junk text.

**About the audit itself (said plainly):** the first version of the audit tool pressed Save on empty forms. On the developer's DEMO copy this made five empty lines (a country, an opening balance, a company-settings line, a device, an invoice period), three learned habits and some access-card switches of a demo user. All were found and removed, the tool now never presses Save and clicks only real tabs. **Live was never touched by the tool** – on live only read-only checks and the deploys ran. It is how fault 1 above was found.

**Noted for later**: opening the Buying page un-skips a cycle step that has got a record (written to the audit log) – a repair done while reading; could move to the moment the record is saved.

---

## Closing list (rounds 1 and 2, 04-12)

| Part | Checked | Found | Fixed |
|---|---|---|---|
| Round 1 – every menu line | 232 menu lines | 5 | 5 |
| Buying + first half of Receiving | 21 lists, 12 record pages, 21 forms, 11 screens | 13 | 13 |
| Rest of Receiving, Inventory, every form | 18 screens, 235 forms, the Add button of 170 screens | 8 | 8 |
| Products & Selling | 37 screens, 16 lists | 9 | 9 |
| Money, Month close, Invoicing | 33 screens, 8 lists | 5 | 5 |
| Partners, People, Tasks, Documents | 31 screens, 11 lists | 5 | 5 |
| Import, Reports, Setup, Home, Research | 47 screens, 15 lists | 6 | 6 |
| **Total** | | **51** | **51** |

Tests: 1019 → 1026, all green. Migrations 000236 – 000239. Registry 4141 → 4138 boxes.

### The faults that mattered most
1. **Wrong list behind a box (four kinds of numbers mixed up).** "Company" of 43 forms offered legal companies though it is saved as the workspace; about 50 "… by" boxes offered people though they hold a login. Nothing was damaged on live (every stored number was right), but a record saved with a choice from the wrong list would have left the workspace.
2. **Forms that could not do their job.** New cycle / quick buy / direct PO / old purchase / stock transfer / adjustment / capital call / invoice calculation opened a plain form with dead boxes; "#/create/…" links opened nothing; a person's roles were never saved; an empty form saved an empty line.
3. **Numbers instead of names.** Record pages headed "#3", "1"; lists, tasks, the audit log and health showing "table #id"; a gone choice as a bare number.
4. **Wrong sums.** "% complete" worked out on the wrong table for 8 forms; Each partner missing the lots a partner owns.
5. **A day's exchange rate could not be corrected.**

### Noted for later (small, nothing is wrong with the figures)
- Step forms (production, QC, shipment, freight, customs) opened from their bare list carry no cycle – inside a cycle they do.
- Held stock: the kind in small letters beside the place ("Damaged damaged").
- Journal notes say "Cost of sale #2" – the sale's own number would read better.
- Month close and Warehouse mode show setting names in capitals beside their values.
- Five pairs of menu names open the same screen (Buying dashboard = Cycle workspace, Stock dashboard = Stock on hand, Bank & cash = Reconciliation, Audit dashboard = Month close, Partners dashboard = Statements).
- My invoices / My investor account / My sales tell the Owner he has no investor portal – they are the partner's own screens.
- "Add partner" with the Partner role already chosen could not be checked on demo data (no Partner role there) – one look on live.
- Reading the Buying page repairs skipped steps (see module 6).

### Waiting for the owner (unchanged by the audit)
- Connections that need his sign-in or keys: Google (Sheets, Gmail, Calendar, Drive folder per product), Microsoft, Wise, WorldFirst, PayPal, Etsy, Shopify, WeChat, marketplace API keys.
- WhatsApp way 2 (the tool's own number).
- MY TOOL link key (he pastes it himself).
- Real printer and carrier label tests.
- The Seller Central Category Listings Report dropped once more (pictures of 7 listings, parcel sizes).
- Server move, if bought.

### Live facts seen during the audit
- Money has no company bank account yet (Money › Add company bank account).
- No stock lot belongs to a partner yet (all "Company"), no legal company is marked as the main one.






## After the audit – the "noted for later" list (04-12, done)

| Noted | Done |
|---|---|
| Step forms opened from their bare list carried no cycle | A production / QC / allocation / shipment needs its purchase order, a freight booking / customs entry its shipment, a sample its cycle – the cycle is then filled by itself from the PO or shipment; with none of them the form says what to choose. |
| Held stock: the kind in small letters ("Damaged damaged") | The kind in words, and only where the place's own name does not already say it ("Dispatch area · packed, waiting for the courier"). |
| Journal notes "Cost of sale #2" | New journals carry the sale's own order number. Journals already made keep their text (journals are never edited). |
| My invoices / My investor account / My sales shown to the Owner | These three lines show only to a login that has a partner portal. |
| Five pairs of menu names for one screen | One line per screen; the other name is kept in the line's help ("Also called: Reconciliation") so the search still knows it. |
| Reading the Buying page repaired skipped steps (a write while reading) | A GET never writes: while a screen is read the step simply shows as un-skipped; the change is stored when the step's record is saved. |

Still to look at on live once: "Add partner" opens with the Partner role chosen. Month close / Warehouse mode keep the setting names in capitals beside the values (useful to the Owner).

## Recheck 05-12 (owner 05-12 04:14: "recheck everything since yesterday's audit and fix mistakes")

Batch 1 – every menu screen opened in a real browser as the Owner (119 screens), a Manager (54) and a VA (11) with tools/dev/audit-sweep.cjs (looks only); every answer of the server read.

| # | Found | Fixed at the source |
|---|---|---|
| 1 | The bank account list showed **Company** as a bare number ("1") – the company box of a person's bank account is his own company link, and that list was labelled by its first column (the person's number). The same shape in 10 more lists (ID documents, sale periods, PO lines, profit splits, tax periods, capital calls, statements, finance periods, listings, packaging). | One label rule per table (Registry::LABELS) – the company name and its number, the shop and dates, the PO and SKU …; lists use the same label as the dropdown; a value whose row is gone reads "No longer in the list", never a number. |
| 2 | A VA had the menu lines "This week" (weekly report) and the task dashboard – both answer 403 for him. | Shown only to a Partner / Manager / Owner (the same rule as the door). |
| 3 | Every list a VA opened asked for the People & Accounts bar and got 403 each time. | A refused bar is asked once (cached), never on every list. |
| 4 | The task dashboard had no way to add a task. | "+ New task" on the dashboard. |
| 5 | FBA check: "Units were sent from …" became a long plain dropdown with many warehouses. | The searchable dropdown once it has more than 7 choices. |
| – | "NaN" on Plan & progress | Not a fault: the words of the roadmap itself ("NaN where a money box holds words"). |

Proof: Recheck0512Test; full suite 1156 green (ser245).

Batch 2 – inside the screens built 04-12 → 05-12, with demo data, as Owner, Manager, VA and Warehouse: every button of Today opened, Control room, Undo, Capture + log, Automatic steps, Alarms, Approvals, Paths (all 7 jobs), Ask (13 kinds of question, English and Roman Urdu), Forecasts, Backups, Security, Exports, devices, person tree, learned; phone sweep (iPhone + S25 Ultra) and every number tile (203 screens, 340 tiles).

| # | Found | Fixed at the source |
|---|---|---|
| 6 | A page whose answer was refused (403) or not found drew nothing and **left the previous screen standing** under the new address (a VA typing #/alarms saw the Capture log). | One rule for every page: it says "Not on your access card" / "Not found" with the reason and "Open Today". |
| 7 | Security and Exports, opened by somebody else, said "Backups are the Owner's own screen". | "This is the Owner's own screen." |
| 8 | Alarms refused with "Automatic steps are for …". | Words name both screens. |
| 9 | Ask: "health of D1" – a shop by its code was not understood. | A shop is found by its code too. |
| 10 | 13 number tiles of the new screens (Security, Exports, Person codes) opened nothing and had only the general "why". | Each has its own rule and opens its records (Security tiles filter the list). Fixture: 213 tiles. |
| – | Phone sweep: 0 faults. Today, Paths, Ask, Forecasts, Control room, Undo, Capture: no script error, no junk, counts match. | – |

Proof: Recheck0512Test (3 tests), WhyTest with the new tiles; full suite 1157 green (ser246).

Batch 3 – live health, read only (cPanel terminal): error log, failed jobs, slow screens (storage/logs/slow-*.log), the Control room's last run, the phone agent's report.

| # | Found | Fixed / what it is |
|---|---|---|
| 11 | **Guide me on Inventory took 13–19 s on live** (5,485 queries: two stock sums for every one of 3,310 listings in the shop quantity check). | The sellable and reserved units of all products in two grouped queries (StockService::preloadAvailable) – the same answer, a handful of queries. |
| 12 | The People & Accounts bar took 2.8 s on live (counts every list each time). | Kept until the next save (2 minutes at most); Refresh reads it again. |
| – | Error log since 04-12: **0 errors**. Control room last run (02:32): 0 red, 0 to look at. | – |
| – | Failed job: Tax & filings reminders ×6 – "No e-mail sender in the settings – nothing was sent". | Not a fault: no e-mail sender is set up yet (keys stage with the Owner); the job says so plainly and opens a system task. |
| – | Phone agent (v8.1, 81 steps on the Owner's phone, last 05-12 07:07): 1 step not done – "Start now not pressed" (Android's screen-capture question was closed). | Not a fault: the person chose; the card asks again next time. |

## Recheck 05-12 – closing

| Batch | Checked | Found | Fixed |
|---|---|---|---|
| 1 – every menu screen as Owner, Manager, VA | 184 screen opens | 5 | 5 |
| 2 – inside the new screens, 4 roles, phone, every number tile | ~120 screens / steps, 340 tiles, 13 questions | 5 | 5 |
| 3 – live health (errors, jobs, slow screens, Control room, phone agent) | 2 days of live logs | 2 | 2 |
| **Total** | | **12** | **12** |

Tests 1154 → 1158, all green (ser247). Nothing on live was changed except deploying the fixes.
Waiting for the Owner (unchanged): e-mail sender, Google sign-in client, marketplace / bank keys (Phase 7); his backup key; his two-step.

