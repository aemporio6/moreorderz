# How to resume MoreOrderz – exactly as it runs now (updated 27-11 09:30)

> **FIRST, ALWAYS (since 04-12-2026 05:46):** the owner approved THE BIG PLAN – docs/PLAN_EASY_SMART.md (project copy claude/PLAN_EASY_SMART.md). Open it, continue at the first line without ✅, finish each line completely (tests, full suite, commit, push, deploy, live check, docs, Roman Urdu report), then send_later 1 minute for the next line. Never leave a line partial. Never stop until all lines are ✅ (only Phase 7 waits for the owner's keys).

Nothing important lives only in the work container. Code, tests, migrations, guide pictures and docs are on GitHub **aemporio6/moreorderz** (main), pushed after every batch. The plan is **claude/ROADMAP.md** (= docs/ROADMAP.md).

## Where to start next session
1. Read **claude/ROADMAP.md** – section **"NEXT – owner 27-11 09:26"** at the top of the open work:
   - A. Connectors hub (Google Drive / Sheets / Gmail / Calendar, Microsoft, marketplaces, money, messaging, printers, carriers – one catalogue table, connect with permission / OAuth, owner types keys himself).
   - B. Logos everywhere (each marketplace, bank, carrier, connector shows its own current small logo; keyed by the service's web domain, fetched and cached, initial badge fallback, owner can upload his own).
   - C. Finish the open ROADMAP lines that do not wait for the owner.
   - D. My brands page (BYMO, LAMNOON, WE ART LEAVES; logos in owner Drive folder "MoreOrderz – My brand logos").
   - E. Deep audit of the whole system after A–D, fixing on the spot.
2. Also in ROADMAP: "Remember – WhatsApp way 2" (do together with the owner) and "Waiting for the owner" (CNY/USD rates, 31 FBA ASINs, listings reports, MY TOOL key, eBay shop for 25 Nov labels, 106 bank accounts).

## Last state 03-12 (session resumed; owner: keep working without waiting, audit only when he says)
- Live = df09c1f. 1000 tests green. See ROADMAP section I (owner 03-12) for what was done and the NEXT list. Deploy: cPanel opens from my.hosting.com › Hosting & Servers › Login to Control Panel (no password), then Terminal, `cd ~/moreorderz_app`.

## Earlier state (27-11 13:01 – owner stopped the session, limit ending)
- Live = 64ea38e (brand page designed 13:10). 997 tests green. Working tree clean, everything pushed to GitHub. Session stopped by the owner; next session Wednesday.
- Done today after 09:30: live ECB rates + top-bar strip; logos everywhere (Setup › Logos, 97/102 fetched); My brands + brand record = brand page (big logo, products, numbers); owner's brand logos in his Drive folder 'MoreOrderz – My brand logos' and in the live DB; + Add on every screen; record links (SKU/PO/order/supplier/partner/lot/shop/cycle/task open their record); Connectors gallery (28); ledger lines + audit record links.
- NEXT session, in this order: (1) F currency: deal rate vs today's rate, gain/loss on lots, POs, investments + Money total; (2) 'Add partner' opens Person or company with role Partner chosen; (3) A connectors: Google sign-in (Sheets/Gmail/Calendar – make the Google Cloud OAuth client with the owner), Microsoft, Wise, WorldFirst, Etsy, Shopify; (4) E deep audit (owner paused it 12:56 – do it next session, module by module, fix on the spot; known: Buying has 4 numbers without '?').
- Keep: WhatsApp way 2 reminder (scheduled task, 28-11); owner rule 12:32 – if something he asks already exists, tell him where instead of rebuilding.

## Older state (27-11 09:30)
- Live = commit 7ddeaef+ (user guide part 1+2, Show me tours, ? on figures and every form box, Arrange drag + tile sizes, contacts & chat, tracking links, owner options). 989 tests green.
- Live = 6230e1c: live exchange rates (ECB, mo:fx-live, top-bar strip), guide pictures re-made 168/168 (`node tools/dev/guide-pictures.cjs <dir-with-pw> public/guide`, demo data only). 992 tests green.
- Live = f8694a4+: logos everywhere (Setup › Logos), My brands, + Add on every screen. 994 tests green.
- Live = af5bd13: record links (everything connected), Connectors gallery, brand hero logo, logos wherever names show. 996 tests green.
- Owner 27-11 12:32: when he asks for something that already exists, TELL him (where it is) instead of building it again.
- Next: ROADMAP order (D, B, G, H done; A first part) → A rest (Google sign-in adapters) → F rest (Wise/WorldFirst deal rates, gain/loss line) → C → E deep audit.

## Resume in a new session – paste this to Claude
> Resume the MoreOrderz build. Clone GitHub aemporio6/moreorderz to /home/claude/moreorderz, composer install, MariaDB databases moreorderz + moreorderz_test, php artisan migrate --seed. Read project docs claude/ROADMAP.md (start at "NEXT – owner 27-11 09:26") and claude/RESUME_CODE.md. Each batch: build with tests, one full suite, commit (git add -A) + push, deploy to app.moreorderz.com through the cPanel terminal (git pull, migrate --force, config/route cache, view:clear), verify live, update ROADMAP + project copy, short Roman Urdu report (table + "Abhi baqi hai"), send_later 1 minute.

## Owner's standing rules
- Roman Urdu reports, say "developer"; no questions – give options in the tool; everything connected, from the centre, full dropdowns, automatic first, never stuck; old-tool things must come over better.
- Security: never open/quote config/database.php or any password, key, token, secret; public repo – no real data, no dumps, no .env; owner types every password/key himself; touch nothing else on the hosting (crontab has other sites' lines).
- Only these words change: Vendor→Supplier, Enterprise/Entity→Company, Branch→Shop.


## 03-12 late – where it stands
Live = 4b51d00 + this note. Suite 1000 tests OK. Done today: bank codes + merge/split, rate-moved card, Amazon catalogue load (39 SKUs), image zoom, brand by words (BYMO 34, LAMNOON 16, WE ART LEAVES 21 67), product page 'The listing' card. Next in order: group the other toilet-brush SKUs under one parent; upload screen for the three Seller Central reports; ASIN/SKU in every dropdown; 18 bank accounts without a person. Deep audit ONLY when the owner says.

- 03-12 3rd batch: live = f08a3b0 (+ this note). 1004 tests. Inventory › Group variations (FamilyGroup, `mo:family-group`) and Inventory › Amazon reports (AmazonReports → AmazonCatalog) are live; TB and TBR families grouped on live. Next: ASIN / SKU in every dropdown, 18 bank accounts without a person, parent page shows its family first.

- 03-12 5th batch: live = 786daa6. 1008 tests. Owner 19:23 list: pictures rule (ProductPhoto), bank Attach… (BankAttach, t_account_bank_links), learning centre (Learn, #/learned) are live. Next: more learners, ADAM_GEE creative logo; deep audit ONLY when the owner says.

- 03-12 6th batch: live = 0c04f60 (+ notes). 1009 tests. Owner's 19:23 list done (pictures, bank Attach…, learning centre + dropdown habits, ADAM_GEE draft word mark in resources/brand-drafts). Deep audit waits for the owner's word. Until then: open roadmap lines that need no owner (listing shipping weight / size per marketplace, carton marks, Drive folder per product, Register PARTIAL lines).

- 03-12 8th batch: 1011 tests. Listing file from Products not listed (ListingFile), usual supplier learner (UsualSupplier), bank accounts without a person = Left as it is (never ask the owner to decide them). Deep audit waits for the owner's word.

- 03-12 9th batch: live = 3edff05, 1012 tests. Listing readiness (ListingReady, #/listing-ready, migration 000231). Next: Register PARTIAL lines that need no owner; deep audit waits for the owner's word.

- 03-12 10th batch: 1013 tests. Customer page (Customers, #/customer/{id}, nightly Customers::sync), audit/recheck_03dec.csv. Next register candidates that need no owner: MR-1434 holidays list, MR-1437 lost parcel / label void, MR-1272 cover a shortage from the pool, MR-0131 sale report charts, MR-0050 legal texts on labels.

- 03-12 11th batch: 1014 tests. Customers list (#/customers, migration 000232), BankHolidays (gov.uk, mo:bank-holidays monthly). Next register candidates: MR-1272 cover a shortage from the pool, MR-1437 lost parcel / label void, MR-0050 legal texts on labels.

- 03-12 12th batch: 1015 tests. Brand legal texts → labels (migration 000233, LabelDesigner fields brand / website / responsible / marks / legal; registry CSV +6 rows = 4139). Next: MR-1272 cover a shortage from the pool, MR-1437 lost parcel / label void.

- 03-12 13th batch: 1017 tests. PoolCover (stock/pool/cover), brand page label-text chips. Open register: 56 PARTIAL + 9 FORM ONLY (mostly broad 'everywhere' principles, real-device tests, owner keys).

- 03-12 14th batch: 1017 tests. Listing text editor (listing-ready/{id}/text), packing-slip brand line (PrintService::brandFoot, setting WH_PACKSLIP_BRAND_WEBSITE). Work that needs no owner is nearly used up – next: universal search over settings / screen words; then the deep audit when the owner says.

- 04-12: 1017 tests. Lists: ready views + instant search (pageList, READY, LSEQ); vocabulary + routes 8.3 → #/customers, 5.8 → #/not-listed (migration 000234). NEXT (owner 23:55): person tree – company codes from the person's code, 'Everything under this person' page, filter by person code; THEN the deep audit starts.

- 04-12 16th batch: 1018 tests. Person tree (PersonTree, migration 000235, #/person-tree, company_code, registry 4141). NEXT: THE DEEP AUDIT (owner said 03-12 23:55: after the person tree) – module by module, fix on the spot, end with built / fixed / waiting for owner.

- 04-12 DEEP AUDIT round 1 done (docs/DEEP_AUDIT.md, tools/dev/audit-sweep.cjs; migration 000236). 1019 tests. Next: round 2, module by module, starting Buy & Receive.

- 04-12 DEEP AUDIT round 2 module 1 (Buying + half of Receiving): migration 000237, registry 4138, 1021 tests. Tool: tools/dev/audit-inside.cjs (list → record → New form). Next: rest of Receiving & Warehouse, then Inventory.

- 04-12 DEEP AUDIT round 2 module 2 (rest of Receiving, Inventory, all forms): Registry 'dead' / engine boxes, #/create route, FORM_SCREEN, Add button rule. 1022 tests. Tools: tools/dev/audit-dead-boxes.cjs, audit-tabs.cjs. Live deploy: P=/opt/alt/php83/usr/bin/php. Next: Products & Selling.

- 04-12 DEEP AUDIT round 2 module 3 (Products & Selling): migration 000238, 1023 tests. Next: Money, Month close & audit, Invoicing.

- 04-12 DEEP AUDIT round 2 module 4 (Money, Month close, Invoicing): migration 000239, 1024 tests. Next: Partners & Investors, Tasks, Team & Documents.

- 04-12 DEEP AUDIT round 2 module 5 (Partners, People, Tasks, Documents): PartnerView::products (lots), RecordService::refText. 1025 tests. Next (last): Import Center, Reports, Setup, then the closing list built / fixed / waiting for owner.

- 04-12 DEEP AUDIT CLOSED: 51 found / 51 fixed, 1026 tests, closing list at the end of docs/DEEP_AUDIT.md. Audit tools (tools/dev/audit-*.cjs) never press Save. Next work: the 'Noted for later' lines of DEEP_AUDIT.md, then whatever the owner asks.

- 04-12 after the audit: the six noted lines done (FormRules::STEP_PARENT, CycleAlerts::repair, menu de-dup + portal lines, HELD_KIND). 1028 tests. Nothing open that needs no owner – next: whatever the owner asks; reminders in ROADMAP 'Waiting for the owner'.

- 04-12 BIG PLAN 1.1 Today ✅ (Today service, #/today, landing, rule tasks grouped). 1030 tests. NEXT: 1.2 role scoping everywhere (test per role on every list, search, tile, record, export, dropdown).

- 04-12 BIG PLAN 1.2 ✅ role scoping (Mask::COST_KEYS / COST_RX, page sections masked, InventoryHub no_money, task shop filter). 1031 tests. NEXT: 1.3 simple 7-job menu.

- 04-12 BIG PLAN 1.3 ✅ simple menu (config menu_help.jobs, boot menu_jobs / everything, right menu.everything, sign-in landing fix). 1032 tests. NEXT: 1.4 own dashboard per role.

- 04-12 BIG PLAN 1.4 ✅ role dashboards (RoleCards). 1033 tests. NEXT: 1.5 Control room.
- 04-12 BIG PLAN 1.5: live = d3093fb, 1036 tests. Control room (ControlRoom, #/control, sys_control_runs migration 000241, nightly step, Today source 'control'). Live first run 12 green, 1 amber (5 FBA SKUs not linked). Next: 1.6 Undo. Next migration 000242.
- 04-12 BIG PLAN 1.6 ✅ Undo (Undo service, sys_undo migration 000242, /api/undo, #/undo, form undo_note, Audit::log returns its id). Live = 8e7f3f4, 1039 tests. NEXT: 1.7 Morning summary. Next migration 000243.
- 04-12 BIG PLAN 1.7 ✅ Morning summary (TaskDigest::today / how / sent, Today 'morning', rule tasks grouped). Live = 90abd66, 1040 tests. PHASE 1 DONE. NEXT: Phase 2 – 2.0 one-click, once connection (device link). Next migration 000243.
- 04-12 BIG PLAN 2.0 ✅ device link (Devices service, DeviceController, DeviceAuth middleware 'Authorization: Device mod_…', sys_devices migration 000243, #/connect-device, #/devices, login.blade auto sign-in for PHONE keys, bootstrap/app.php preventRequestForgery except list – Laravel 13 CSRF fix for MY TOOL / WhatsApp / share-in / print agent). Live = abc6ead, 1044 tests. NEXT: 2.1 capture screen. Next migration 000244.
- 04-12 BIG PLAN 2.1 ✅ Capture (#/capture, editImage, CaptureController session + device door, migration 000244 menu). Live = 7ce6e77, 1046 tests. NEXT: 2.2 phone Share = the capture screen. Next migration 000245.
- 04-12 BIG PLAN 2.2 ✅ phone Share → #/capture?share= (capQueue / capPartDone / offerConnect, sw.js mo-shell-v3, Intake::money thousands fix, link kept when unreachable). Live = 4b91453, 1047 tests. NEXT: 2.3 Chrome extension. Next migration 000245.
- 04-12 BIG PLAN 2.3 ✅ Chrome extension (tools/chrome-extension: manifest.template.json, background.js, panel.*, editor.js, tess/ tesseract.js 5.1.1 + core lstm; DeviceController::chromeZip → api/devices/chrome-extension; api/device/undo/{id}). Live = c77acd2, 1048 tests. NEXT: 2.4 agent limits. Next migration 000245.
- 04-12 BIG PLAN 2.4 ✅ limits + Capture log (CaptureLog service, #/captures, capture/{id}/money, mo_intake.device_id migration 000245, Intake::docType code fix). Live = 4725c2f, 1050 tests. NEXT: 2.5 Android app (or say plainly). Next migration 000246.
- 04-12 BIG PLAN 2.5 ✅ Android app (tools/android: AndroidManifest.xml, Go.java, build.sh – apt packages android-sdk-platform-23 aapt dalvik-exchange zipalign apksigner; api/devices/android-app; #/capture?text=). Live = 06f5c0b, 1051 tests. PHASE 2 DONE. NEXT: Phase 3 – 3.1 confidence on every automatic step. Next migration 000246.
- 04-12 BIG PLAN 3.1 ✅ Confidence (sys_auto_steps migration 000246, Confidence service, MoneyService::noteConfidence / linkExisting / MATCH_SCORE, SalesImport::productOf scores, Intake::autoPlace, #/auto-steps, Choices CONF_SURE / CONF_LIKELY). Live = 2dcb97d, 1055 tests. NEXT: 3.2 done-by-itself figure (sys_auto_steps feeds it). Next migration 000247.
- 04-12 BIG PLAN 3.2 ✅ StraightThrough (sys_straight_days migration 000247, Today 'straight', HomeCards tile, Automatic steps area table + trend, TaskDigest line, MoNightly step). Live = 25e175c, 1056 tests. NEXT: 3.3 alarms. Next migration 000248.
- 04-12 BIG PLAN 3.3 ✅ Alarms (sys_alarms migration 000248, Alarms service, #/alarms, api alarms / alarms/scan / alarms/{id}/dismiss, Today source alarms, MoFinanceHourly + MoNightly, Choices ALARM_*). Live = 013db50, 1057 tests. Lesson: never run a test with MO_TEST_FRESH while the full suite runs (it drops the test tables). NEXT: 3.4 four eyes on money. Next migration 000249.
- 04-12 BIG PLAN 3.4 ✅ FourEyes (FORMS hold in RecordService::save after MasterChanges, FORM_* / BANK_CATEGORY / LOT_COST handlers via FourEyes::register in AppServiceProvider, Approvals::needed → FourEyes::needed, Choices FOUR_EYES_OWNER, api four-eyes, card on Approvals). Live = ee15458, 1061 tests. PHASE 3 DONE. NEXT: Phase 4 – 4.1 guided paths for the 7 jobs.

- 04-12 BIG PLAN 4.1 ✅ Paths (sys_paths migration 000249 + menu M_1_6_PATHS #/paths, Paths service steps/show/move/all/mine, api paths, paths/{job}, paths/{job}/next|back|skip|again, #/path/<job> + pathBar() after render, menu_help.jobs 'path' key → "Step by step" first in each job). Live = d8c5f48, 1063 tests; live owner sees all 7 paths (buy 3/4, listings 4/4, the rest 0 left). Note: tinker needs Auth::login for Paths::mine (the menu is per signed-in person). Next: 5.1 Ask in words.
- 04-12 BIG PLAN 5.1 ✅ Ask (Ask service: INTENTS words EN + Roman Urdu, period(), shops(), product(), answers order / profit / sales / cash / stock / today / decide / send / alarms / checks, else Finder; sys_ask_log migration 000250 + menu M_1_7_ASK #/ask; api POST ask, GET ask; askBox on Today). Live = 6d019c5 (+ wording fix), 1066 tests; live: 5 products to order this week, 1 check to look at, cash lowest point shown. NEXT: 5.2 forecasts. Next migration 000251.
- 04-12 BIG PLAN 5.2 ✅ Forecasts (Forecasts service: demand() via Icc::run(save:false) cached 15 min, plannedCash(), cash() 13 weeks + with_orders / short / below_limit, todayLines source 'forecast'; Decisions ORDER_NOW from the forecast + CAPITAL_CALL on Forecasts::cash; Ask cash / order; #/forecasts; menu M_9_0_FORECASTS migration 000251; cash-forecast default 13 weeks). Live = 789eff2, 1068 tests; live: 12 products forecast (5 late, 7 to order in 13 weeks – all on the order board, so they come as its own tasks), bank 0 (no company bank account on live), lowest −30,266.36 now (supplier terms due), with the planned orders −36,376.36. NEXT: 5.3 why on every number. Next migration 000252.
- 04-12 BIG PLAN 5.3 ✅ Why (Why::RULES screen + label → rule + records | below; boot 'why'; front end whyOf / figureHelp with MutationObserver, data-why / data-below; #/auto-steps?result=; sweep tools/dev/audit-figures.cjs → tests/fixtures/figures.json; WhyTest). Live = abc07bf, 1070 tests, 132 rules. PHASE 5 DONE. NEXT: Phase 6 – 6.1 phone first. Next migration 000252.
- 04-12 BIG PLAN 6.1 ✅ phone first (app.css @media ≤700px rules, body.ph-first / has-phbar, phoneFirst() + PHONE_FIRST in app.js, #phBar; sweep tools/dev/audit-phone.cjs → tests/fixtures/phone.json; PhoneFirstTest). Live = 01edf63, 1072 tests (live serves the new app.js / app.css). PHASE 6 DONE. NEXT: Phase 8 – improvements found on the way (Phase 7 waits for keys). Next migration 000252.
- 04-12 BIG PLAN 8.1a ✅ no false cash alarm without a company bank account (Forecasts::cash no_bank, Today / Decisions / Ask / #/forecasts). 1073 tests. Owner 12:53 asked 8.1f person code when a person leaves → hand over (added to the plan). NEXT: 8.1f, then 8.1b–e.
- 04-12 BIG PLAN 8.1f ✅ Handover (Handover service: preview / run / undo / of / successorOfCode; sys_handovers migration 000252; api people/{id}/handover GET+POST, handovers/{id}/undo – rights admin.merges / mergeDo / mergeUndo; PersonTree::tree handover + can_handover; Finder: old code finds the new person; #/person-tree handoverUi). Live = 3341d5a, 1075 tests (sys_handovers on live, routes in place, nothing handed over yet). NEXT: 8.1b Ask learns. Next migration 000253.
- 04-12 BIG PLAN 8.1b ✅ Ask learns (Ask::key / learned / notUnderstood / teach / forget, sys_ask_phrases + sys_ask_log.q_key migration 000253, api ask/teach, ask/phrases/{id}/forget; answers supplier / customer / shop; name-only fallback). Live = 766c6fb, 1077 tests; live: shop health answers (Danselleruk-SUHAIB: nothing to look at), 0 PO lines linked to products on live yet so "best supplier for <SKU>" has no history there. NEXT: 8.1c phone bar on more screens. Next migration 000254.
- 04-12 BIG PLAN 8.1c/d/e ✅ phone (PHONE_FIRST + inventory, product page, sales, customers, forecasts, alarms; same-screen tabs never the main action; .pth-bar fixed at the bottom on a phone (body.has-pthbar); Today #tdMore fold; kpi values wrap; sweep 36 checks → tests/fixtures/phone.json, PhoneFirstTest). 1077 tests. NEXT: look over the whole plan for anything left in Phase 8. Next migration 000254.
- 04-12 Live = 15b8bd1, 1077 tests. THE BIG PLAN: Phases 1–6 and 8 ✅ (8.1a–f). Only Phase 7 (marketplace / bank APIs) waits for the owner's keys. New items go into Phase 8 with their date.
- Owner 04-12 14:57: Phase 7 (APIs / keys) is the LAST stage – finish everything else first, then set the keys together with the owner.
- 04-12 owner 15:41 (extension on the laptop did nothing): Chrome extension 1.0.1 – the zip has no folder inside (Extract All gives the folder Chrome takes), the toolbar icon opens the side panel on every start (setPanelBehavior at start + action.onClicked), clearer steps on My devices. Checked in Chromium from a freshly extracted zip.

- 04-12 owner 17:43 / 17:55 → 8.2a–h in PLAN. Done: 8.2a (busy() quiet while typing, liveQ in pageList), 8.2b (PersonChildren engine, Registry labelColumn cat_ name first + LABELS country/currency/incoterm/marketplace, quick always has the label box, AccountCode auto + 001), 8.2h (lookalike 'Use this one' + shared lists). 1080 tests. NEXT: 8.2f codes screen, 8.2g order + person page, 8.2c People & Accounts, 8.2d capture without opening, 8.2e web research.
- 04-12 8.2f ✅ CodeRenumber (preview / apply / undo, sys_code_renames migration 000254, menu M_PERSON_CODES #/person-codes, api person-codes). Live = d82edab, 1082 tests; live preview (nothing applied – the Owner presses Apply): 110 people, 106 to change, 0 clashes after the suggestion, 110 company / bank codes change with them; codes used twice now: 001 ×3 and others. NEXT: 8.2g order + person page own things. Next migration 000255.
- 04-12 8.2g ✅ Chains::WHOSE (+ t_account forms follow parent __record sent by openForm parentsOf; fin_withdrawal → investor_id, cat_company_house → fk_director_1), Chains::az natural A→Z; RecordService::defaultSort (A→Z tables: cat_*, t_account*, t_branches, t_src_suppliers, crm_customers, t_product_vendors … by CODE_COLS else name) + orderNatural (empty last, prefix, number as number); list answer has sort / dir / sort_default / sort_label; app.js #lSort; Customers::SORTS + #cuSort. OrderEverywhereTest. Live = a499b7f, 1085 tests. NEXT: 8.2c People & Accounts filters + own pages. Next migration 000255.
- 04-12 8.2c ✅ PeopleHub (bar: tabs + accounts kinds, counts via RecordService::list; company(): directors / people / banks / shops / brands / documents; api people-hub, companies/{id}/hub; app.js peopleBar() in pageList, companyCard() on cat_company_house records; narrow(): '=X' exact for any box; migration 000255 menu #/list/parties → #/list/party + app.js alias). Live = c4cfd19, 1087 tests; live: All 110, Persons 98, Contact companies 12, Companies 32, Accounts 810. NEXT: 8.2d capture without opening. Next migration 000256.
- 04-12 8.2d ✅ Android 2.0 (Go.java: dialog activity + WebView of #/capture?mini=1&text=…, JS bridge MoAndroid.close / open, INTERNET only, versionCode 2; built with tools/android/build.sh https://app.moreorderz.com <scratchpad>/android-keys – the same key, kept outside the repo); app.js isMiniCap / miniClose, mini mode in pageCapture + capDone, app.css body.mini-cap. Live = 9674319, 1087 tests. NEXT: 8.2e web research into products. Next migration 000256.
- 04-12 8.2e ✅ WebResearch (page links / read + parse JSON-LD, OG, Amazon, eBay / take picture → Documents::add + ProductVault::put, text → ListingReady::saveText, price → product_web_finds.f_price; migration 000256 product_web_finds; api products/{id}/research, research/read (throttle webread), research/take; app.js webCard on the product page, part 'Web research', listing-ready 'web ↗'; CaptureController: an image attached to a product → vault). Live = de7d700, 1090 tests; live: eBay 403 to the server, Amazon robot page – use the extension there. THE BIG PLAN: every line except Phase 7 ✅ – Phase 7 (APIs / keys) with the owner. Next migration 000257.
- 04-12 owner 20:39 → 8.2i ✅ Android 3.0 (tools/android: Agent service – MO bubble overlay TYPE_APPLICATION_OVERLAY, MediaStore observer → screenshot card; Start setup screen; Boot receiver; Go window: BUBBLE reads the clipboard on focus, SHOT / SEND image → MoAndroid.pendingImage(); target SDK 28, built against platform 23, newer calls by reflection; same key in <scratchpad>/android-keys). app.js mini capture takes the pending picture and reads at once; My devices Android card rewritten. Live = 4970971, 1090 tests.
- 04-12 owner 21:13–21:28 → 8.2j ✅ Android 5.0 (Seen = AccessibilityService on text selection → overlay card, res/xml/mo_access.xml; Agent: every new image asks; Go: BUBBLE → clipboard else latest screenshot, SEND any file → readFile 'name|dataurl'); app.js mini: no file boxes, picture → editor → read, capTextTools (lines / clean / numbers / join / shorter / case / undo); Intake::analyse proposes the sale order by tracking_no / order_no (CaptureOrderTest). Live = 20786f7, 1091 tests.
- 04-12 owner 22:37 / 23:48 → Android 5.1 (version in the download name / button / app screen, download not cached) and 6.0 (Seen sees the Copy menu of any app – getWindows + node scan – and asks at once; Send presses Copy and opens Go which reads the clipboard; pressing Copy asks too; Agent.checkUpdate → public GET /android-version → 'update ready' notification). Live = 0afe8b6, 1091 tests. After installing 6.0 the Accessibility switch must be turned off and on once (new rights).
