# MoreOrderz – the standard every screen, form and list must pass (owner 09-12-2026 23:18)

**Why this file:** the owner asked "which way do I say it once and you always do it?". This is that way – a written
Definition of Done, as large software teams use. Nothing is called finished until every line below holds for it.
It is checked by tests where a machine can check it, and by opening the screen live where only eyes can.
Claude reads this file at the start of every session (RESUME_CODE.md points here) and before closing any item.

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
