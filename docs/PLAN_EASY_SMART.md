# MoreOrderz – the big plan: easy, smart, controlled (owner approved 04-12-2026, 05:46 PKT)

**Owner's words (04-12 05:41 / 05:46):** every person gets his own interface and dashboard – only what is assigned to him; only the Owner sees everything. Everything in this plan is built COMPLETELY – nothing left partial, nothing skipped. One thing finished (tested, live, checked) before the next starts. Work without stopping, on the 1-minute schedule (send_later), until all of it is done. Where something can be made better, do that too (own suggestions included). Keep this plan safe so that after any break (disconnect, limit, new session) the work continues from the right line.

**How to resume after any break:** read this file (docs/PLAN_EASY_SMART.md = project claude/PLAN_EASY_SMART.md), find the first line that is not ✅, continue there. Each line turns ✅ only when it is built, tested, in the full suite, deployed and checked on live. Process per batch: tests → one full suite → commit (git add -A) → push → deploy (cPanel terminal tab; Reconnect if dropped; `cd ~/moreorderz_app && P=/opt/alt/php83/usr/bin/php`) → verify live → update this file + ROADMAP + RESUME_CODE + project copies → short Roman Urdu report (table + "Abhi baqi hai") → send_later 1 minute for the next line.

**Rules that stay:** Rule 0 (better than the source), 1–5 (connected, from the centre, full dropdowns, automatic first, never stuck); security rules (no secrets, no real data in the public repo, the owner types every key himself); a GET never writes; audit tools never press Save.

---

## Phase 1 – Each person his own interface; the work comes to him

- ✅ **1.1 "Today" – one door for everybody (#/today).** (04-12: built, live – Today service with sources tasks / approvals within the person's own limit / decisions for deciding roles / files to place, Today::source() for later parts; first line of every menu; everybody lands on it, the logo opens it; inline Approve. Live: the Owner had ~5,000 open tasks made by rules – Today shows them as one line per kind ("3,309 × Listing suppressed", "Open all" → All tasks filtered by that rule): 29 lines instead of 300+.) One list per person of what needs him today, most important first, one button each: his late / due tasks, tasks waiting for his approval, money approvals within his limit, decisions with their money (Owner / Manager), files waiting to be placed, Control-room reds (when 1.5 is built). A line leaves when it is done. Opens after login. Each role sees only his own.
- ✅ **1.2 Role scoping everywhere – nothing leaks.** (04-12: a role sweep logged in as VA, team lead, warehouse, finance, accountant and manager, opened every menu line and the first record of every list, and read every answer of the server. Found and fixed: a VA / team lead saw the products' expected unit cost in the product list and on the record page; the task filters listed every shop; warehouse saw the value and cost of the stock on Inventory. Now: no cost / profit / stock value ever reaches a person without the money right – lists, record pages, every screen (selling prices stay); VA filters list only his shops. After the fixes the sweep found 0 leaks for every role. Tool: tools/dev/audit-roles.cjs – looks only, never saves.) A VA sees only his assigned shops (listings, orders, cases, his tasks) – no cost, profit, other shops, partners; Warehouse no money; Finance no listings work; Partner only his share. Checked per role on every list, search, number tile, record page, export and dropdown with a test per role (VA, WAREHOUSE, FINANCE, ACCOUNTANT, MANAGER, PARTNER).
- ✅ **1.3 Simple menu – 7 jobs.** (04-12: Today · Buy · Receive · Listings · Send orders · Returns · Money · Close month, each with the screens of that job the person may use; the rest of his own screens under "More"; "Everything" (the full menu) for the Owner and for whoever is given the right menu.everything (access card) – one press switches back; the phone menu follows the same order. Found on the way and fixed: since 1.1 the first page after sign-in could stay empty (the jump to Today happened before the app listened) – now opened directly.) Buy · Receive · Listings · Send orders · Returns · Money · Close month (only the jobs of the person's role, with his screens inside); the full menu under "Everything" for the Owner (and for whoever the Owner gives it to).
- ✅ **1.4 Own dashboard per role.** (04-12: VA / team lead – orders of my shops to send (late in red), open customer cases, listings not live, returns – only his shops; warehouse – orders to send by step (to pick, to pack, ready for the courier, short), units to put away, counts open, held units; finance / accountant – statements to book, payouts not on the bank, months to lock; sourcing – purchase orders open; a team lead's "Needs action" counts only the tasks he may see. Never the Owner's money tiles. What a person gets follows his access card – his shops, his areas (Edit / View only / Hidden).) Each role's Home = his own tiles and his 5–7 jobs; never the Owner's numbers. Assigned through the access card (shops, categories, jobs) – the menu, Home and data follow by themselves.
- ✅ **1.5 Control room (#/control).** (04-12: built, live – 13 read-only checks (stock product = lots = ledger, no negative stock, stock value = account 1200, debit = credit, bank file = books, marketplace money files booked, payouts vs confirmed sales, every sale has its product, every lot its final cost, POs received in full, FBA SKUs linked, FX rate of every day, no failed automatic step) – every night (nightly job) and on "Check now"; each run kept 120 days with a trend bar; opening the page never runs or writes; a red / amber goes to the Today of the roles that fix it (Fix button), never to a VA for the books. Live first run: 12 green, 1 to look at – 5 SKUs of Amazon's report of 03-12 not linked to a product (FBA check). Found on the way: the FBA check needed the same collation fix as Today.) Every night (and on demand) the machine checks itself – green / red: stock ledger = shelf counts; bank file = books; marketplace payouts = confirmed sales; debit = credit; every order has its product; every lot has its cost; every PO line received or open; every FBA SKU linked; FX rate of every day present. A red goes to the Owner's (or the right person's) Today with a Fix button. Read-only checks; history kept.
- [ ] **1.6 Undo.** Every action that can be reversed safely gets "Undo" right after it (moves, attachments, status changes, imports already have batch undo); the ones that cannot say so before.
- [ ] **1.7 Morning summary.** Each person gets his Today in the morning (in-app, e-mail; WhatsApp when way 2 is connected).

## Phase 2 – Capture agent (from anywhere into the tool, without opening it)

**Owner 04-12 05:52 (must):** connecting the agent / extension / app is ONE click, ONCE – never again (no "do this here, then that there"); it stays connected (renewed by itself, until the owner switches it off in the tool). And EVERYTHING is done right there where he is – choose the place, + Add a missing record, attach, confirm – without ever having to open the tool. "Keep it" is only for when he chooses to place it later.

- [ ] **2.0 One-click, once connection.** A device link made by one press (phone: on the first Share; Chrome: the extension's "Connect" opens the tool where he is already signed in → one press "Allow this device") – a long-lived device key that renews itself, stored only on that device, listed in the tool (Setup › My devices) where it can be switched off. No key is ever typed or pasted.

- [ ] **2.1 Capture screen (shared by every way in) – the whole job done there, the tool never needs to be opened.** A thing comes in (text, number, chat, picture, screenshot, file, link): edit it there – crop, mark, arrow, circle, blur, resize a picture; correct text / figures. The agent reads it (OCR English + Chinese), knows what it is (invoice, payment proof, supplier chat, tracking number, amount) and proposes WHERE with its reason ("PO-1042 – supplier name and amount match"); dropdown of every kind (order, PO, cycle, product, supplier, payment, customer case, document, task…) with search and + Add. Two buttons: **Do it** (attach now – evidence / document / note) and **Keep it** ("To place" – placed later in the tool). Confirmation with a link. Learns where each kind goes.
- [ ] **2.2 Phone: Share to MoreOrderz made the full agent** (the share target exists) – the capture screen above on the phone.
- [ ] **2.3 Chrome extension (laptop).** Right-click on any page: selected text, a picture, the whole page, or cut a part of the screen → the capture screen in a side panel. Connect once with one press from the logged-in tool (no key in chat). Delivered as a file the owner adds to Chrome.
- [ ] **2.4 Agent limits.** It only attaches (evidence, document, note) – never changes a record by itself; anything that moves money or stock becomes a proposal the owner confirms with one press; every capture is logged (who, when, from where, where it went).
- [ ] **2.5 Android app (second step).** Text selection menu "MoreOrderz" and "send this screenshot?" after a screenshot. Built here if possible; if this workspace cannot build it, said plainly – the Share way does the job meanwhile.

## Phase 3 – Confidence and alarms ("straight-through" work)

- [ ] **3.1 Confidence on every automatic step** (bank line match, sale SKU match, payout match, kind of an imported file, capture target): sure → done by itself; fairly sure → suggested, one press; not sure → asked. Every answer teaches it (What the system has learned).
- [ ] **3.2 "Done by itself" figure.** Each day: X % of the work went through without a hand; the rest is in Today.
- [ ] **3.3 Alarms.** Negative margin on a sale, negative stock, a big price change, a payout that does not match, a duplicate order / payment, a supplier bank change – each an alarm in Today with its fix.
- [ ] **3.4 Four eyes on money** (exists: approvals above a limit) – checked on every money action; a person never approves his own.

## Phase 4 – Guided paths for the 7 jobs

- [ ] **4.1 Step-by-step path per job** (Buy, Receive, Listings, Send orders, Returns, Money, Close month): one decision per screen, "Next", the system says what is left; ends with what was done and its links.

## Phase 5 – Intelligence layer

- [ ] **5.1 Ask in words (assistant inside the tool).** "What should I order this week?", "Why did eKatcher's profit fall?" – answers with the tool's own figures and the button to act; reads only, never changes anything without a press. Built from the tool's own data and rules; a language model can be connected later with a key the owner adds himself.
- [ ] **5.2 Forecasts.** Cash for 13 weeks and demand per product (what, when, how much to order) on Today and the decisions.
- [ ] **5.3 "Why" on every number** (exists in many places: click-through to records, file and row) – completed where missing.

## Phase 6 – Phone first

- [ ] **6.1** Today, capture, pick / pack / receive and approvals made for the phone first (big buttons, one hand).

## Phase 7 – Data comes by itself (waits for the owner's keys)

- [ ] **7.1** Marketplace APIs (eBay, Amazon SP-API, TikTok, OnBuy, Temu – adapters written), bank / Wise / WorldFirst / PayPal connections – joined the day the owner adds the keys / signs in. Until then one drop box (Import anything).

## Phase 8 – Improvements found on the way

- [ ] **8.1** Anything noticed while building that would make the work easier or safer – listed here with its date and done the same way.
