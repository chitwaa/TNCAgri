# FFMS sample data: one year of farm operations

**Period:** 20 Sep 2025 to 20 Sep 2026, on the two existing farms (Shantumbu, Lilayi). About **14,300 records** across 29 tables.

## What is real and what is not
| Real | Approximate | Invented |
|---|---|---|
| **Weather**: daily rain, temperature and humidity for each farm's own coordinates, from Open-Meteo's historical archive (732 days) | **Prices** (maize, soya, tomatoes and so on, in ZMW/kg, following seasonal patterns), wages, input and fuel costs | People, company and supplier names; the farm's crop plan |
| **Planting dates**: derived from the real first rains (3-day rain of 25 mm or more) | **Yields**: base yields scaled by the season's real rainfall and dry spells | Test users (below) |
| **Irrigation days, disease timing, worker turnout**: driven by the real weather | | Audit-trail entries (simulated so the Audit page has history) |

The season it reflects: about 620 mm of rain from November to March and a completely dry June to August, a normal shape for the Lusaka area but a somewhat lighter year.

## What the year contains
- **Crops (15):** maize, soya, groundnuts, tomatoes (twice), cabbage, onions (growing, harvest due 27 Sep), rape (three cycles), Napier grass, and one failed bean crop. 55 harvests, each stored and sold.
- **Sales and money:** 193 sales orders (some pending or unpaid), 582 finance entries (sales, payroll, procurement, repairs, insurance, loan interest, rent and so on). Paid orders are booked to Finance exactly as the app does.
- **Stock:** 41 items, about 430 movements. Every purchase order has its delivery. A few items are deliberately low or expired so there are real alerts.
- **Livestock (Lilayi):** 79 animals (cattle, goats, pigs) with births, weights, vaccinations, an East Coast fever outbreak, deaths and sales.
- **Pest and disease:** 22 reports, timed to real wet and dry spells, with treatments, costs and outcomes. Two are open now.
- **Labour:** 31 staff (including a returning casual pool), 7,087 attendance records (fewer people come on very wet days), monthly payroll posted for Oct 2025 to Aug 2026. **September 2026 is left open** so you can test posting it.
- **Irrigation, equipment, warehouses, suppliers, customers:** included, with usage logs and maintenance.

## Test accounts
Two extra roles were created so every role can be tried: an **agronomist** and a **farm owner**. Their emails and passwords are in `database/seed/test_accounts.txt` (random, not guessable). **Delete that file after you have logged in**; the existing users (admin, moza lwando, Mo salah, Post Malone) keep their own passwords. Post Malone is linked to a Lilayi employee record with upcoming tasks, so the worker's "My Work" view has content.

## Flows worth testing
1. **Payroll:** Labour → Payroll & cost → choose 2026-09 → post to Finance (August and earlier are already posted).
2. **Receivables:** Sales → mark the pending orders paid; watch Finance income appear.
3. **Low stock:** Inventory shows the low items; add stock through a purchase order, mark it received, and watch the alert clear.
4. **Onion harvest:** record the harvest on Crops or Harvest, then check storage capacity and the Advisor's harvest and storage advice.
5. **Open pest reports:** open the aphid and tick reports, record treatment and outcome, and see the cost land in Finance.
6. **Advisor:** it now has real records and real weather to reason from (stock run-outs, heat stress, irrigation).
7. **Roles:** log in as each role and confirm what they can and cannot see (a worker gets no money; an accountant cannot edit crops).
8. **Reports and Trends:** the reports, cost-per-hectare and pest cost pages have a full year to summarise.

## Things to know
- The dashboard's "This year" figures use the **calendar year**, so the 2025/26 season's costs (paid in late 2025) fall outside it and 2026 profit looks higher than the season's true margin. Finance (all time) shows about 34%.
- The seeded records are correct as of the run date; nothing updates itself as time passes.
- Nothing you created was changed: your two farms, four users, your Tomato Field and its two tomato crops are untouched.

## Running and removing it
```
php database/seed/seed_year.php --dry      # do everything, then roll back (shows row counts, writes nothing)
php database/seed/seed_year.php            # write the year
php database/seed/seed_year.php --remove   # delete exactly the rows it added (uses seed/manifest.json)
```
Removal was tested: it restores the database to its earlier state (2 farms, 4 users, 2 crops, 1 field). Do not use this on a production database. The script refuses to run twice, needs internet for the weather, and writes nothing if the weather cannot be fetched.

---

# Sample data for the newer modules

`php database/seed/seed_modules.php` adds about **1,550 records** across all 24 tables from migration v7, on top of the one-year data set. `--dry` shows the counts without writing; `--remove` deletes exactly what it added (tracked in `seed/manifest_modules.json`). **Remove this data before removing the one-year data**, because it points at that data's customers, suppliers and sales.

| Module | What is in it |
|---|---|
| **Invoices and payments** | 122 invoices built from the real sales orders since March 2026, 141 payments (some split in two, four part-paid). About 13 are overdue, plus one draft and one void |
| **Loans** | 5 loans: a tractor loan with 11 instalments paid, an input loan ending within weeks (raises the loan alert), a paid-off one, a bridging loan and one in default |
| **Budgets** | 8 budgets whose *actual* comes from real Finance entries: some on track, some close to the limit, one over budget, and two income targets. Existing expenses were given a **cost type** so budgets can match them (this is undone by `--remove`) |
| **Quotations** | 11 quotes: competing quotes for the same fertiliser, drip tape and dairy meal, one accepted, one rejected, two still only requested |
| **Stock value** | A unit cost for all 41 stock items, taken from the latest real purchase price |
| **Contracts, markets, prices** | 7 contracts (buyer, supplier, contract-farming; active, draft, completed, one ending within 10 days), 8 market destinations, 112 price observations following each crop's seasonal shape |
| **Dispatch** | 43 loads from delivered orders and contract deliveries, plus three that are on the road or waiting today |
| **Machinery** | Purchase cost and life for all 12 machines (depreciation), 12 allocations, 11 faults (5 open, one high-severity on the river pump), and 63 pump readings in which the river pump's flow falls over the last six weeks |
| **Feed and production** | 142 feed logs and 184 production records (milk per cow, plus meat and goat milk) at Lilayi |
| **Performance** | 35 reviews for permanent staff (casual labourers are not reviewed) |
| **Planning** | 14 land-use plans (2025/26 done, 2026/27 planned), 14 soil tests, 17 crop measurements (the onions are tracked weekly), 14 reminders (overdue, due soon, repeating and done) |
| **Post-harvest** | 96 handling and packaging records for the last 48 harvests |
| **Message outbox** | 5 sample messages marked as failed or skipped, the way a machine with no mail server or SMS gateway would record them |

Feed logs here are recorded **without** deducting stock (the stock movements for feed already exist in the one-year data). Feeding entered through the app deducts stock automatically.

`password_resets` and `revoked_tokens` are deliberately empty: they only fill when someone resets a password or logs out.

## Good things to try, by role
- **Accountant** (Mo salah): Invoices (record a payment on an overdue one, print one, void one), Budgets and Loans, Quotations (accept a quote and see the purchase order appear), Post-harvest > Stock value.
- **Farm owner** (`chileshe.banda@ffms.test`): everything above plus Contracts, Machinery > Depreciation, Reports > Farm performance.
- **Manager** (moza lwando): Quotations (can record, cannot accept), Performance, Machinery (resolve the open faults). Note there is no Invoices, Budgets or Depreciation for this role.
- **Agronomist** (`bwalya.mulenga@ffms.test`): Planning (soil tests, reminders, crop growth). No money pages at all.
- **Worker** (Post Malone): report a fault, log feed and production, tick off a reminder. He sees no costs and only his own machine allocations.
- **Alerts**: opening Alerts as an owner or accountant now shows overdue invoices, the loan ending, the budget over its limit, the high-severity fault and due reminders.

## Added with the agronomy, animal-health and planning modules
`seed_modules.php` now also fills the seven tables from migration v9 and sets a planted area on the seeded crops. Total is about **1,700 records** across 31 tables.

| Module | What is in it |
|---|---|
| **Seeds and nursery** | 9 seed lots (one expired, one with weak germination, two expiring soon) and 6 nursery batches, including a failed batch and one being hardened off |
| **Births, deaths, sales** | 20 births, 12 deaths and 9 sales at Lilayi. The deaths include a February fever cluster of four cattle, calves lost soon after birth, and predator, injury and poisoning losses, so the mortality analysis has a real pattern. *Ten animals are marked dead by this script; `--remove` restores them to alive* |
| **Treatments** | 14 treatments with withdrawal periods; three are ongoing and several are still inside their withdrawal window |
| **Scouting** | 33 findings from weekly walks: thrips building up in the onions, aphids in the new tomatoes, armyworm in the Napier grass |
| **Harvest schedule** | 5 plans for the onions, tomatoes, cabbage and rape, arranged so the first two use the same vehicle on overlapping dates and send more to the cold room than it can hold (so the warnings show) |
| **Quality checks** | 30 checks on recent harvests with crop-appropriate measurements; the harvests take the resulting grade (*restored by `--remove`*) |
| **Crop areas** | 12 crops get an area planted, chosen so yields land near normal, which makes the expected-versus-actual comparison meaningful (*reset by `--remove`*). Your own two tomato crops on the Tomato Field are left alone, so they show the "no area recorded" warning |

Log in as the **agronomist** to try scouting, What to plant, seeds and soil tests; as a **worker** to record a birth or death and add a quality check; as the **owner** for Expected revenue.
