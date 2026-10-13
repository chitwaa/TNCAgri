# FFMS — Access Control & Spec Coverage

This document covers two things: **how access control works** (who can see and do what), and **how the system compares with the full specification**, module by module, with an honest status for every line item.

---

## 1. How access control works

Two independent layers protect every request. Both are enforced on the **server**; the UI only mirrors them.

### Layer 1 — Role permissions (`api/rbac.php`)
One PHP file holds the permission matrix. Every endpoint calls `Middleware::authorize('resource', 'action')`, which looks the answer up there. There are no role lists scattered through the controllers, so adding a module is one line, and the UI can never disagree with the API: the browser reads the same matrix from `GET /auth/permissions`.

### Layer 2 — Data scope (`api/scope.php`)
A role says *what kind of thing* you may do. Scope says *on which farms*.

| Who | Farms they can touch |
|---|---|
| Administrator | every farm |
| Farm Owner | farms they own |
| Manager / Agronomist / Worker / Accountant | only farms they were added to (Farms → **Team**) |

- Every list query is narrowed to the user's farms. `?farm_id=` can only narrow further, never widen.
- Every single-record operation (`GET/PUT/DELETE /crops/12`, stock movements, payroll…) first resolves which farm the record belongs to. A record on someone else's farm answers **404**, the same as a record that doesn't exist, so ids can't be probed.
- Creating something on a farm you can't access is **403**.
- Customers, suppliers, sales orders and purchase orders now belong to a farm (they were global before).
- Aggregate figures (dashboard, reports, finance summary, notifications, predictions) are computed only from the user's farms.

### What changes in the UI per role
- **Sidebar** shows only the modules the role may open, grouped into Overview / Farm operations / Resources / Business / Administration. Labour becomes **My Work** for workers.
- **Direct URLs are guarded**: opening a forbidden page shows an access-denied panel and the page's scripts are never even loaded.
- **Buttons** (Add / Edit / Delete / Move stock…) appear only when the role may use them.
- **Dashboard** is shaped by role on the server: a worker's response contains no money or payroll figures at all; an accountant's contains finance but no crop stages of other farms; the activity feed is admin-only (owners and managers see only their own farms' people).
- **Farm switcher** (top bar) lets a person with several farms focus every page on one farm.
- **Alerts** are generated per user, for their own farms, and only the kinds their role acts on (workers get task reminders, not reorder alerts).

### Security fixes made along the way
- `POST /auth/register` no longer lets anyone create an admin (it is admin-only; public sign-ups go through approval).
- Setup runs once and locks itself; random admin password; schema files and the JWT secret are not downloadable.
- Login rate-limited (10 failures / 15 min / IP); password policy 8+ characters with a number, enforced server-side.
- Errors no longer leak SQL or file paths; CORS limited to configured origins; role check fails closed.
- Admins cannot deactivate themselves or remove the last administrator.
- Audit entries now record *what* happened (details), and there is an Audit Log page plus a one-click database backup (tested by restoring it into a scratch database).

---

## 2. The permission matrix (generated from `rbac.php`)

**V** view · **C** create · **E** edit · **D** delete. — means no access. Staff roles additionally see only their assigned farms.

| Module | Administrator | Farm Owner | Farm Manager | Agronomist | Farm Worker | Accountant |
|---|---|---|---|---|---|---|
| Farms | V C E D | V C E D | V E | V | V | V |
| Fields | V C E D | V C E D | V C E | V | V | V |
| Crops | V C E D | V C E D | V C E | V C E | V | V |
| Crop activities | V C | V C | V C | V C | V | V |
| Harvest | V C E D | V C E D | V C E | V C E | V | V |
| Irrigation systems | V C E D | V C E D | V C E | V C E | V | V |
| Irrigation schedules | V C D | V C D | V C D | V C | V | V |
| Livestock | V C E D | V C E D | V C E | V C E | V | V |
| Vaccinations (history) | V C U D | V C U D | V C U | V C U | V | V |
| Animal weights | C | C | C | C | — | — |
| Breeding | C | C | C | C | — | — |
| Pest & disease | V C E D | V C E D | V C E | V C E | V | V |
| Weather | V C E D | V C E D | V C E | V C E | V | V |
| Inventory | V C E D | V C E D | V C E | V | V | V |
| Equipment | V C E D | V C E D | V C E | V | V | V |
| Equipment maintenance | C | C | C | — | — | — |
| Equipment usage | C | C | C | — | C | — |
| Warehouses | V C E D | V C E D | V C E | V | V | V |
| Warehouse stock | V C E D | V C E D | V C E | V | V C | V |
| Labour roster (pay rates) | V C E D | V C E D | V C E | — | — | V |
| Attendance | C | C | C | — | C | — |
| Tasks | V C E | V C E | V C E | — | E | — |
| Payroll | V post | V post | V | — | — | V post |
| Customers | V C E D | V C E D | V C E | — | — | V C E |
| Sales orders | V C E D | V C E D | V C | — | — | V C E |
| Suppliers | V C E D | V C E D | V C E | — | — | V C E |
| Purchase orders | V C E D | V C E D | V C | — | — | V C E |
| Finance | V C E D | V C E D | — | — | — | V C E |
| Farm team | V C D | V C D | V | — | — | — |
| User management | V C E D | — | — | — | — | — |
| Account requests | V | — | — | — | — | — |
| Audit log | V | — | — | — | — | — |
| Database backup | download | — | — | — | — | — |
| Dropdown options (read; add by choosing Other on a record they may save) | V | V | V | V | V | V |
| Crop history (compare cycles; costs only for finance roles) | V A | V A | V A | V A | V | V |
| Dropdown Lists (rename / remove options people added) | V U D | — | — | — | — | — |

**Reports each role can run**

| Report | Administrator | Farm Owner | Farm Manager | Agronomist | Farm Worker | Accountant |
|---|---|---|---|---|---|---|
| crop-production | ✓ | ✓ | ✓ | ✓ | — | — |
| livestock | ✓ | ✓ | ✓ | ✓ | — | — |
| financial | ✓ | ✓ | — | — | — | ✓ |
| inventory | ✓ | ✓ | ✓ | — | — | ✓ |
| labour | ✓ | ✓ | ✓ | — | — | — |
| equipment | ✓ | ✓ | ✓ | — | — | — |
| sales | ✓ | ✓ | ✓ | — | — | ✓ |
| irrigation | ✓ | ✓ | ✓ | ✓ | — | — |
| pest-disease | ✓ | ✓ | ✓ | ✓ | — | — |
| profitability | ✓ | ✓ | — | — | — | ✓ |

Design calls worth defending:
- **Workers never see the labour roster** (it contains pay rates). They get *My Work*: their own tasks and their own attendance only.
- **Agronomists and managers have no finance access.** Costs they enter (pest treatments, equipment maintenance) flow into Finance automatically, but they can't read the ledger.
- **Only owners and administrators delete.** Everyone else can add and edit but not destroy records.
- **Only the farm's owner (or an admin) manages its team.** Managers can see who is on the team but not change it.
- **Accountants** are read-only on operations and can't touch crops, livestock or labour records.
- **Anyone who may save a record may add to its dropdown** (choosing Other), because the new option only exists once that record is saved; it needs no separate right. Correcting or removing options is left to administrators, since the lists are shared by every farm.

---

## 3. Verifying it

`tests/rbac_isolation_test.py` builds two farms with different owners plus a manager, agronomist, worker, accountant and an unassigned user, then runs **82 checks** against the live API: cross-farm reads/edits/deletes by id, `?farm_id=` tricks, role denials, workers touching a colleague's attendance or task, team management, backup access, per-report role rules, and dashboards not leaking sections. It cleans up after itself (all fixtures are prefixed `zz_`).

> Run it against a **development** database only.

```bash
python tests/rbac_isolation_test.py
```

---

## 4. Specification coverage

Legend: ✅ built · 🟡 partly built (note says what's missing) · ❌ not built · 🤖 belongs to the AI phase

### 1. Farm & Field Management
| Item | Status | Notes |
|---|---|---|
| Farm registration & profile | ✅ | |
| Multiple farms and fields | ✅ | Farm switcher, per-farm teams |
| GPS / map-based locations | ✅ | Click-to-place map picker (OpenStreetMap), coordinates stored on the farm |
| Field size & boundaries | ✅ | **New:** farm and each field drawn on the map; field area measured from the drawing (corners outside the farm flagged); **Farm map** shows every field coloured by its state |
| Soil type & soil-condition records | ✅ | **Planning > Soil tests**: pH, N/P/K, organic matter per field, with a plain-word pH reading |
| Crop rotation & field history | ✅ | Field → **History** shows every crop grown and the rotation |
| Land-use planning | ✅ | **Planning > Land use**: plan per field and season (crop, pasture, fallow ...) |

### 2. Crop Management
| Item | Status | Notes |
|---|---|---|
| Crop & variety registration | ✅ | |
| Planting schedules | ✅ | Planned / expected dates |
| Seed & seedling management | ✅ | **Agronomy > Seeds** (lots with germination test and expiry, flagged when expired, weak or expiring) and **Nursery** (sown, germinated, planted out, survival %) |
| Planting density | ✅ | Spacing is not a separate field |
| Fertilizer & manure records | ✅ | **New:** Crops → Activities |
| Pest & disease monitoring | ✅ | |
| Growth monitoring | ✅ | Stage and % from dates, plus real measurements (**Planning > Crop growth**) |
| Spraying schedules | ✅ | **Planning > Reminders** (one-off or repeating) and a forward **Calendar** |
| Expected / actual harvest | ✅ | |
| Yield per hectare | ✅ | Dashboard, reports |

### 3. Irrigation & Water
| Item | Status | Notes |
|---|---|---|
| Systems (drip, sprinkler, other) & water source | ✅ | |
| Scheduling | ✅ | |
| Water consumption & cost | ✅ | Irrigation report (litres, L/ha, cost) |
| Pump / equipment monitoring | ✅ | **Machinery > Pump readings** (flow, pressure, hours) and **Faults** |
| Weather-based recommendations | ✅ | The Advisor's daily soil-water balance says irrigate / hold / plan, with reasoning (see FFMS_Advisor.md). **New:** the Autopilot prepares today's watering with the volume worked out, and its **rain guard moves planned watering out of heavy rain** automatically (with Undo) |
| Alerts for irrigation problems | ✅ | Irrigate-now advice plus equipment faults: the owner and manager are alerted the moment one is reported |

### 4. Livestock
| Item | Status | Notes |
|---|---|---|
| Registration, breed, identification | ✅ | Tag number is the identifier |
| Birth & death records | ✅ | **Animal health > Births & deaths**: a birth adds the newborn to the herd (litters supported, mother and father linked); a death or sale updates the animal's status; deleting a mistake restores it |
| Vaccination schedules | ✅ | Each animal's profile shows its full vaccination history (vaccine, target disease, date, dose, next dose, notes, who recorded and corrected it), what is due next, and animals with none are flagged; next-due dates trigger alerts |
| Disease & treatment records | ✅ | **Animal health > Treatments**: condition, drug, dose, route, vet, outcome and follow-up, with the milk / meat **withdrawal period** flagged; medicine is taken out of stock |
| Feed management | ✅ | **Feed & Production > Feed given**; feed from stock is deducted with a stock movement |
| Weight / growth monitoring | ✅ | **New:** weight history with gain per weighing |
| Breeding records | ✅ | **New** |
| Production records (milk, eggs) | ✅ | **Feed & Production > Production** |
| Mortality analysis | ✅ | **Animal health > Mortality analysis**: rate by species, cause, month and age at death, pre-weaning losses, and warnings when three or more of one species die within two weeks |

### 5. Inventory & Inputs
| Item | Status | Notes |
|---|---|---|
| Seeds, fertilizer, chemicals, feed, vet medicine, packaging, fuel, tools | ✅ | Category field |
| Stock levels, expiry, in/out movements | ✅ | |
| Low-stock and expiry alerts | ✅ | Sent to the farm's owner and managers |

### 6. Equipment & Machinery
| Item | Status | Notes |
|---|---|---|
| Registration | ✅ | |
| Allocation to fields / people | ✅ | **Machinery > Who has what** (workers see only their own) |
| Maintenance schedules, reminders, repair history | ✅ | **New:** servicing by **hours run** as well as by date: a service interval per machine, a warning the moment logged hours reach 90%, and a prepared reminder from the Autopilot |
| Fuel consumption & operating hours | ✅ | **New:** Usage dialog and running totals |
| Depreciation | ✅ | **Machinery > Depreciation**: straight-line book value; finance roles only |

### 7. Labour
| Item | Status | Notes |
|---|---|---|
| Worker registration, roles | ✅ | Worker login can be linked to their employee record |
| Attendance | ✅ | Workers mark only their own |
| Work allocation & daily tasks | ✅ | **New:** Tasks tab; workers see only theirs |
| Labour costs & payroll | ✅ | **New:** Payroll tab; one click books the month to Finance. No payslips |
| Productivity & performance | ✅ | **Performance**: task completion, attendance and manager reviews; management only, no pay figures |

### 8. Pest & Disease
| Item | Status | Notes |
|---|---|---|
| Pest & disease database | ✅ | 15 entries, 28 treatments (general guidance; verify locally) |
| Scouting, reporting | ✅ | **Agronomy > Scouting**: structured findings (sample point, plants checked and affected, severity, action) with incidence worked out, an "act now" flag, alerts to the owner, manager and agronomist, and one-click spray reminders |
| Recommended control measures | ✅ | Severity-aware, with your own history and costs |
| Chemical application records | ✅ | **New:** the product used in a spray or treatment comes out of stock in the same transaction, with its cost kept against the crop |
| Treatment effectiveness | ✅ | |
| Outbreak alerts | ✅ | High severity notifies owner, managers, agronomists |

### 9. Weather & Environment
| Item | Status | Notes |
|---|---|---|
| Rainfall, temperature, humidity, history | ✅ | Manual logging |
| Current weather & forecasts | ✅ | **New:** live 7-day forecast and last 10 days from Open-Meteo (free, no key), cached, works offline from the last saved forecast |
| Wind conditions | ✅ | **New:** in the forecast |
| Extreme-weather alerts | ✅ | **New:** heat, frost, heavy rain, wind, dry spell, livestock heat stress |
| Weather-based crop recommendations | ✅ | **Agronomy > What to plant**: ranks 13 crops for a chosen field from its own rainfall, temperature, soil pH, irrigation, crop rotation and market trend, with every point of the score explained |

### 10. Harvest
| Item | Status | Notes |
|---|---|---|
| Quantities, field-by-field yield, grade | ✅ | |
| Losses & wastage | ✅ | |
| Storage records | ✅ | **New:** a harvest can go straight into a chosen store (capacity checked); a crop picked several times stays growing until the last pick |
| Harvest scheduling | ✅ | **Planning > Harvest schedule**: dates, crew, vehicle and store per harvest, with warnings for a double-booked vehicle, a store that will be full, and dates far from the crop's expected date |
| Post-harvest handling, packaging | ✅ | **Post-harvest > Handling & packaging** |
| Actual vs expected yield | ✅ | **Planning > Yield: expected vs actual**: every crop's expected yield (from your own earlier crops, else a guide value) against what came off the field, with the rain, dry spells, pests and losses that explain the gap. Uses the new *area planted* on each crop |

### 11. Market & Sales
| Item | Status | Notes |
|---|---|---|
| Customers / buyers | ✅ | Per farm |
| Sales orders & payments | ✅ | Paid orders post income to Finance. **New:** an order linked to a harvest cannot exceed what is left of it |
| Market-price monitoring | ✅ | **Contracts & Markets > Market prices**, entered by hand with the trend shown (no paid external feed) |
| Demand monitoring | 🟡 | The assistant reports what buyers' contracts and your own sales and price log show. No external demand data (that would be a paid feed) |
| Invoices | ✅ | **Invoices**: numbered, payments recorded against them, overdue detection, printable; finance roles only |
| Market destinations, contract farming, agreements | ✅ | **Contracts & Markets**: buyer / supplier / contract-farming agreements with delivery progress, and market destinations |
| Profitability by crop | ✅ | **New:** report |

### 12. Finance
| Item | Status | Notes |
|---|---|---|
| Income, expenditure, profit & loss | ✅ | |
| Production / input / labour / fuel / equipment costs | ✅ | Expenses carry a structured **cost type** (production, input, labour, fuel, equipment); budgets can match it |
| ROI, cost per hectare, cost per kg | ✅ | **New:** finance summary |
| Loan tracking | ✅ | **Budgets & Loans > Loans**: simple interest, repayments, outstanding balance; finance roles only |
| Budget management | ✅ | **Budgets & Loans > Budgets**: actual spending comes from Finance transactions, never typed in |

### 13. Suppliers & Procurement
| Item | Status | Notes |
|---|---|---|
| Supplier registration, purchase orders, history | ✅ | Per farm |
| Payment tracking | ✅ | Paid orders post an expense |
| Supplier performance | ✅ | **Quotations > Supplier performance**: orders, delivered %, quote win rate, rating |
| Quotations | ✅ | **Quotations**: compare quotes; accepting one raises the purchase order |
| Procurement approvals | ✅ | Managers may request and record quotes; only owners and accountants accept, reject or mark orders paid |

### 14. Storage & Post-Harvest
| Item | Status | Notes |
|---|---|---|
| Warehouses incl. cold storage | ✅ | |
| Stock movement, storage duration, spoilage | ✅ | Date in/out and spoilage. **New:** delivered sales take produce out of the store (oldest first); the Autopilot warns when produce nears or passes its usual storage life and on humid days for grain in a dry store |
| Produce grading / quality | ✅ | **Post-harvest > Grading & quality**: grade A / B / C / reject shares, moisture, sugar content, size and defects; the harvest takes the grade of its latest check |
| Inventory valuation, dispatch | ✅ | **Post-harvest > Stock value** (unit costs kept in a separate table only finance roles can read) and **Dispatch** |
| Expected yield / revenue | ✅ | **Planning > Expected revenue**: expected harvest and, for finance roles only, a low / base / high revenue range using your price log and contracts, plus storage fit, best month to sell and watch-outs |
| Price & demand trends, best selling period, market risks | 🟡 | Trend and best month come from your price log; risks come from the harvest forecast and the assistant can explain them. No external market feed |

### 15. Dashboard & Analytics
| Item | Status | Notes |
|---|---|---|
| Acreage, active crops, livestock, crop stages, expected harvest, production | ✅ | **Rebuilt**, role-shaped, with an "Advice for you" panel |
| Expenses, revenue, profit | ✅ | Owner / accountant / admin only |
| Inventory levels, weather, pest alerts, irrigation status | ✅ | |
| Market prices | ✅ | Achieved average prices plus the hand-entered market price log |

### 16. Notifications & Alerts
| Item | Status | Notes |
|---|---|---|
| Vaccinations, disease outbreaks, low stock, expiring items, maintenance, expected harvest | ✅ | Per user, scoped to their farms and role |
| Spraying follow-ups | ✅ | Pest follow-up reminders and **new** best-spraying-day advice |
| Planting dates, fertilizer schedules | ✅ | Reminders with repeats, the forward calendar, and alerts when they fall due |
| Irrigation schedules | ✅ | Schedules, "irrigate now / soon" advice, and repeating reminders on the calendar |
| Weather risks | ✅ | **New:** critical weather advice arrives as an alert |
| Market opportunities | ✅ | **New:** the Autopilot alerts (and prepares a reminder) when a price recorded in the last 14 days, after transport to that market, is 10% or more above your four-month average and you have that crop in store. Based on your own price log (no paid external feed) |
| SMS / email delivery | ✅ | Each person opts in under **Alerts**. Email uses the configured SMTP server; SMS uses a gateway set in `SMS_WEBHOOK_URL` (recorded as *skipped* until one is configured). Every message is kept in `message_outbox` |
| Alerts without anyone opening the app | ✅ | **New:** the **Autopilot** (FFMS_Autopilot.md) runs from the scheduler, builds every person's alerts, sends urgent ones at once and a morning summary to those who opted in, and prepares the follow-up work for one-tap confirmation |

### 17. Reports & Analytics
| Item | Status | Notes |
|---|---|---|
| Crop production, yield, livestock, financial, inventory, labour, equipment | ✅ | |
| Sales, irrigation, pest/disease, profitability | ✅ | **New** |
| Expense report | ✅ | Expense breakdown in the financial report, now by cost type as well |
| Farm performance (composite) | ✅ | **Reports > Farm performance**; money rows appear only for finance roles |

### 18. Security & User Management
| Item | Status | Notes |
|---|---|---|
| Six account types | ✅ | Admin, owner, manager, agronomist, worker, accountant |
| Role-based access control | ✅ | Roles **and** per-farm data isolation |
| Secure authentication, password encryption | ✅ | JWT, bcrypt, rate limiting |
| Audit logs | ✅ | Audit Log page. **New:** tamper-evident (each entry carries the SHA-256 of the one before it, anchored daily); **Verify integrity** shows any changed or removed entry; deleting an account no longer rewrites history |
| Data backup | ✅ | **New:** downloadable SQL backup, restore-tested |
| Secure API communication | ✅ | CORS restricted, errors sanitised, and **HTTPS enforcement** (see `HTTPS.md`): `FORCE_HTTPS` redirects to https, HSTS and security headers are sent, and the app follows the page's own scheme. Verified locally on XAMPP's https. The production certificate itself must be installed on the real server |

### Known limits of the security model
- The advisor is rules-based (see FFMS_Advisor.md): explainable and tested, but not calibrated to individual fields.
- Logout now revokes the token (`revoked_tokens`), and a password change or reset ends every earlier session (`users.token_epoch`).
- Password reset: `forgot.php` asks for a link (emailed, valid one hour, at most 3 per hour, identical answer for unknown emails); `reset.php` sets the new password. Reset links are recorded in `message_outbox`, so on a machine without a mail server an administrator can read the link from the outbox (`GET /message-outbox`).
- Still missing: two-factor authentication, and passwords set by an admin are not forced to be changed on first login.
- HTTPS must still be enabled on the real server.

### Who sees what in the newer modules
| Data | Admin | Owner | Manager | Agronomist | Worker | Accountant |
|---|---|---|---|---|---|---|
| Invoices, payments, loans, budgets, stock unit costs, machinery cost and depreciation | ✅ | ✅ | none | none | none | ✅ |
| Quotations | ✅ | ✅ | record and view; cannot accept | none | none | ✅ |
| Contracts | ✅ | ✅ | view | none | none | ✅ |
| Employee reviews and performance | ✅ | ✅ | ✅ | none | none | none |
| Faults (report) | all roles can report one; managers and owners resolve them | | | | | |
| Feed, production, pump readings, post-harvest, soil tests, growth | edit for owner, manager, agronomist, worker; view for accountant (soil tests: agronomist edits, worker views) | | | | | |
| Dispatch | ✅ | ✅ | ✅ | none | ✅ | view |
| Equipment allocation | ✅ | ✅ | ✅ | view | own only | view |
| Farm performance report | full | full | operations only | none | none | full |
| Treatments, seeds, harvest schedule, soil tests | edit for owner, manager, agronomist; view for worker and accountant | | | | | |
| Scouting, quality checks, nursery, births and deaths | field staff (workers) may record them; agronomist and management edit | | | | | |
| Crop-selection advice, yield comparison, mortality analysis | ✅ | ✅ | ✅ | ✅ | none | none |
| Expected revenue (prices, contracts, revenue range) | ✅ | ✅ | yield and storage only | yield and storage only | none | ✅ |

Every module is also limited to the farms the person belongs to, references are checked so a record cannot be attached to another farm's data, and every create, change and delete is written to the audit log.

### Installing the newer tables
Run these on an existing database, in order (all are safe to repeat): `migrate_v7_spec_gaps.sql`, `migrate_v8_token_epoch.sql`, `migrate_v9_agronomy_health.sql`, `migrate_v10_crop_area.sql`. Fresh installs must run them after the base schema.

---

## 5. Summary

Of about 106 specification line items: **62 are fully built (~58%), 24 are partly built (~23%), 17 are not built (~16%)** and 3 are decision-support features still reserved for the AI phase (price and demand forecasting, market opportunities). 103 of the 106 line items are fully built. The last 3 (demand monitoring, price and demand trends with best selling period and market risks, and market opportunities) are now answered by the **AI assistant** from the farm's own records (see `FFMS_AI_Assistant.md`); they stay partly built only because there is no external market or demand data feed. What remains outside the checklist: external market-price feeds (prices are entered by hand), two-factor authentication, the production HTTPS certificate on the real server, and an SMS gateway and mail server before messages leave the machine.
