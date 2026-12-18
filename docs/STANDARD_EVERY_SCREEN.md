# MoreOrderz – the standard every screen, form and list must pass (owner 09-12-2026 23:18)

**Why this file:** the owner asked "which way do I say it once and you always do it?". This is that way – a written
Definition of Done, as large software teams use. Nothing is called finished until every line below holds for it.
It is checked by tests where a machine can check it, and by opening the screen live where only eyes can.
Claude reads this file at the start of every session (RESUME_CODE.md points here) and before closing any item.

## 0. The first rule (owner 18-12-2026 18:27) – the owner gives the idea, Claude does the engineering
The owner is not an architect or a developer. What he says is the THEORY and the reference – what he wants and
roughly how. It is never the full design, and "you said so" is never a reason for a weak or wrong build.
For every item, of any kind, before writing code:
1. **Understand the aim** behind his words (what business problem it solves), not only the words.
2. **Design it the way the best large systems do it, then go further** – more automatic, more intelligent, safer:
   the system finds problems itself, suggests the answer, does many at once, explains what it did, can be undone.
3. **If his idea has a gap or a mistake, fix it in the design and tell him in one line** – never build the mistake.
4. **Engineering decisions are Claude's job** (structure, splitting heavy files, speed, safety, tests). Do them
   without waiting to be asked; tell him only the result.
5. **Everything in this file applies to everything** – full dropdowns and full filters on every screen, from the
   centre – not only to the screen he happened to mention.
6. **Tie it into the rest of the system** (buying, stock, sales, money, audit) so nothing is typed twice.
7. Do not make him late: no stopping, no pushing work onto him, no repeating a question he has answered.
Check before closing any item: "Is this only what he said, or is it what the best system would do – and four steps more?"

## A. Everything comes from the centre (back end), never from one page
1. Every list of choices (status, kind, unit, colour, country, reason …) is a central list in the back end
   (sys_field_options / references / a table). A page never writes its own list of options.
2. Every value has its 3-letter system code (RefCodes) and may have a meaning; codes are never typed by a person.
3. Every new thing a person adds ("+ Add" inside a dropdown, a new kind, a new value) is saved in the centre and
   appears everywhere that list is used, at once.
4. Which filters a list shows lives in the filter centre (ScreenFilters / sys_screen_filters), not in page code.

## B. Dropdowns – full, smart, the same everywhere
5. Every box that can be chosen is a dropdown: searchable by any word, any order, or the code; typed words marked.
6. Where more than one can apply, it is a tick-dropdown (chips, × each, Select all / Clear).
7. Every dropdown has "+ Add" (the new value goes to the centre) unless the list is fixed by law / maths (units).
8. Sensible default chosen when the system can know it (company, currency, unit, today, the person himself).

## C. Every list
9. Filter bar on top: each dropdown / status / related thing a person could ask for (e.g. a listing: product,
   shop, marketplace, owner, supplier, brand, category, stock, price, date). Compact: 6 shown, the rest under "More".
9b. A filter offers the WHOLE central list (unused values with 0) and its own "+ Add"; a column's own filter is a tick list of its values.
9c. A list of papers shows where each one is (stage) and how much is paid – worked out, never typed.
10. Search over the whole row; No. column; Sort (A→Z, Z→A, newest, oldest + the list's own); tick boxes with
    Copy / CSV; rows per page; page 1 2 3 … Next; "showing x of y".
11. Wide list: floating side scrollbar; page tools (part n/N, ▲ ▼, zoom) on every screen.
11b. HOW (developer): a generic list gets its filters from ScreenFilters (form dropdowns + related + date / amount bands).
    A hand-built screen gives its rows to **RowFilters::apply($rows, $query, $spec, $words)** and draws them with
    **rfBar / rfBind** in app.js – every value with its count, counted under the OTHER filters; several values at once;
    words in any order; the KPI tiles follow the filters. Never write a filter's values in the page.
    Done this way (10-12): Sales, Expenses, Payouts & settlements, Refunds, Tasks, Customers, Suppliers, Listing readiness, Bank lines.
11c. A screen that reads a table itself applies the person limits too: Perm::scopeQuery / bankScope / scopeIds('PARTNER' | 'STOCK_OWNER').

## D. Every form
12. Quick holds what makes the thing work (its name always, ≥ 5 boxes); Full holds everything; tabs show only
    their own boxes.
13. Units beside every amount that has one (weight g/kg/lb/oz, size mm/cm/m/in, currency).
14. The form helps while typing (FormHints): what looks wrong is said on that box, with the fix as one click.
15. Things made from a form go where they belong (a parent with "What varies" → the variation maker).

## E. Everything is findable and makeable
16. Every record is in the top search within the hour (search index: on save + hourly + nightly).
17. Every "make" action (New / Add / Import / Make / Book …) is in + Add by itself (form catalogue + harvest).

## F. Safe – nothing breaks
18. Before building a request that could break the books, the stock, access or automation, Claude says first:
    what it does, the gain, the risk, and the safer way – then builds the safe way.
19. Narrowing never widens access (Focus, filters); permission checks never depend on a view choice.
20. Tests for every rule; one full suite; live check in the browser; docs + project copies updated.

## F2. Models the owner names are never changed
- When the owner points at a screen as an example ("like Account health"), that screen is the MODEL: copy its way to
  other screens; never change the model itself. Account health (#/shop-health) is such a model (dropdowns + filters).
- Anything automatic that adds to screens (filter bars, tools) skips a screen that already has its own.

## G. Look
21. Sober, elegant, the tool's own colours (light green accent); no rainbow; logos small and real.
22. Roman Urdu to the owner; English inside the tool.
22a. Every form box says how it stands (owner 10-12): soft green ✓ right · soft amber ● not complete · soft red ✕ wrong; the count is at the top of the form. Never loud colours.
22b. Waiting is a quiet ring of dots, never the word "Working"; no watermark behind a page.
22c. Wherever MoreOrderz itself speaks (chat window, WhatsApp, the phone agent) it carries the round seal – who said what is clear at a glance.
22d. How a thing looks on a person's own device (size, dullness, hidden, where a bar sits) is HIS setting, inside that thing – never fixed in the code.


## H. Records are known by their face (owner 10-12)
- A paper (shipment, PO, payment, freight, invoice, expense, sale …) is never shown by its bare number. RecordFace builds its face BY ITSELF
  from its own columns and the central field list: code · who · parent paper · goods (+N more) · cartons / pcs · kg · CBM · amount · date · status.
- Registry::labelExpr($table) = the one name of a record everywhere (dropdowns, saved values, titles, the agent). Registry::LABELS wins where hand-made.
- The list of papers shows the face too (first column "What it is"), so an order is known without opening it.
- Dropdown search on a face: every word, any order; 9193 finds 9,193.00. The dropdown shows it in two lines (faceRow).
- The agent recognises papers by their figures (ShipmentMatch: cartons, kg, CBM, container, booking, amount, supplier, date) and says "Looks new" otherwise.

## I. Added values go to Setup (owner 10-12)
- "+ Add" stays. What is added is stored centrally and used everywhere at once.
- AddLock: the person who added a value may change / undo it within ADD_GRACE (Choice: 1 min, 1 h, 1 day – default, 1 week); after that only
  a Setup keeper (Owner, or the "Change a Choice" right) changes or removes it. Every change is in the history.
- Whoever has a login of a role counts as that role in person dropdowns (both Owners appear wherever an Owner is chosen).
- mo:dropdown-audit (read-only) lists thin lists, text boxes that should be choices, and tables shown by a number.

## J. Money in another currency keeps the rate of its own day (owner 10-12)
- A PO, payment, freight cost or batch takes the rate of its own date ONCE and keeps it (locked). A later rate never changes it.
- Missing old days are filled from the ECB history by themselves; a rate typed by hand always wins.
- Every batch shows currency · cost in that currency · rate · date 🔒; a product with several batches shows the blended (weighted) cost.
- The system NEVER writes into old records (a PO, a payment, a sale) to fill a rate or a figure – it reads the figure of that day when it shows it.
- "The Owner" means every Owner login: tasks and approvals reach all Owners (one owns it, the others watch and get the bell).

## K. A paper opens beside its list (owner 10-12, Phase 15)
- A row press opens the paper on a side panel (Prev / Next, ↑ ↓, Esc) – the list stays where it was.
- The panel always has, in this order: what it is · its steps · NEXT with the button that does it · what is still open, each with ONE press that fixes it · details · its tables · its documents · "Does it add up?".
- A button in the panel acts in place (the small form opens over the panel, then the panel reads itself again). A paper named inside a panel opens its own panel with "← Back".
- A finished paper nags about nothing – old gaps of a closed / in-stock paper are history.
- New panels use the one shape of PaperPanel (steps, actions, open, fields, sections, folder, checks) – no new JS per list.

## L. Nothing stands stuck, nothing nags without reason (owner 10-12, Phase 15)
- Every row says "Next: …". A row that cannot move says WHY in plain words and has ONE press that puts it right (e.g. Orders to dispatch › Reserve now).
- What is history is not a task: an old job line, an old payment whose bank statement is not loaded, an old (HISTORICAL) cycle. The old record is never changed – only what is asked of the person.
- What the engines watch is a back-end setting the Owner changes in the tool (Due dates › What is watched), never a number in the code.
- What floats (Guide me, Feedback, page tools) is a small mark at the edge and never covers a row's own buttons. A helper that opens by itself does so only for THIS screen, once, and stays shut after ✕.


## Audit rule (10-12)
- A tab bar must SHOW a different part per tab – never only scroll one long page. Check with tools/dev/audit-press.cjs (flags "SAME content").
- A sweep rule must not flood: mark it in sys_rules.pile_cap – only TASK_PILE_CAP open, the rest in one "N more waiting" line.
- A dropdown made while hidden is made again when its part is shown (autoPick on show).
- A link to the screen already open re-opens it fresh.
