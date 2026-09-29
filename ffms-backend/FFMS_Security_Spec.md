# FFMS Security Spec — Full System (21 Modules) — for Security Person

> **Superseded in part:** the RBAC matrix below is now implemented in `api/rbac.php` (with per-farm data isolation in `api/scope.php`) and the live matrix is documented in `FFMS_RBAC_and_Spec_Coverage.md`. Where they differ, that document and the code are correct.

Core auth/JWT/hashing/middleware design is **unchanged** from the MVP version — that part doesn't grow with module count, it's built once and reused. What changes is the RBAC matrix (more resources to gate) and the audit log scope. Read the original spec first for the auth mechanics; this doc extends it.

---

## 1. Unchanged from before (still your foundation)

- JWT auth, `password_hash()`/`password_verify()`, secret in `.env`
- The single `requireAuth($allowedRoles)` middleware function backend attaches per route
- Input validation checklist (parameterized queries, no mass assignment, rate-limit login, secrets in `.env`)
- Audit log table structure

Build these once against the `users` table — same as before, unblocked from day 1 regardless of how many modules exist.

---

## 2. RBAC matrix — all 21 modules

Same 6 roles: `admin | farm_owner | manager | agronomist | worker | accountant`

Keep this as **one config array/table in code** — not scattered per-route checks — so adding module 22 later is a one-line addition, not a hunt through the codebase.

| Module | View | Create/Edit | Delete |
|---|---|---|---|
| 1. Users | admin | admin | admin |
| 2. Farms & Fields | all | owner, manager, admin | owner, admin |
| 3. Crops | all | owner, manager, agronomist, admin | owner, admin |
| 4. Irrigation | all | owner, manager, admin | owner, admin |
| 5. Livestock | all | owner, manager, agronomist, admin | owner, admin |
| 6. Inventory | all | owner, manager, admin | owner, admin |
| 6b. Stock Movements | all | owner, manager, worker, admin | owner, admin |
| 7. Equipment | all | owner, manager, admin | owner, admin |
| 8. Labour/Employees | owner, manager, admin | owner, manager, admin | owner, admin |
| 9. Pest & Disease | all | owner, manager, agronomist, admin | owner, admin |
| 10. Weather logs | all | owner, manager, admin | owner, admin |
| 11. Harvest | all | owner, manager, agronomist, admin | owner, admin |
| 12. Market & Sales | owner, manager, accountant, admin | owner, manager, accountant, admin | owner, admin |
| 13. Finance | owner, accountant, admin | owner, accountant, admin | owner, admin |
| 14. Suppliers/Procurement | owner, manager, accountant, admin | owner, manager, admin | owner, admin |
| 15. Storage/Warehouses | all | owner, manager, worker, admin | owner, admin |
| 16-17. Predictions | all | *(system-generated, no manual create)* | — |
| 18. Dashboard | all | *(read-only)* | — |
| 19. Notifications | own notifications only | *(system-generated)* | own only (mark read) |
| 20. Reports | owner, manager, accountant, admin | *(read-only)* | — |
| 21. Security/Roles | admin | admin | admin |

`worker` and `agronomist` deliberately have narrow write access — worker mainly does stock movements and attendance-adjacent actions, agronomist mainly does crop/pest/livestock records. Sanity-check this table with the team; it's the kind of thing a marker will ask "why" about, so be ready to justify a couple of the calls (e.g. why worker can't delete anything: workers shouldn't be able to destroy records, only add to them).

---

## 3. Audit logging — expanded scope

Same log table as before. With 21 modules, log at minimum:
- All auth events (login success/fail, register)
- All delete actions across every module (deletes are the highest-risk, highest-value-to-log action)
- All 403 (RBAC denial) events
- Finance and Sales transactions specifically (money-related actions get logged regardless of success/fail, even on create)

You don't need to log every single create/edit across all 21 modules — that's noise. Deletes + money + auth + denials is the defensible, gradeable scope.

---

## 4. Practical note on covering 21 modules alone

You're one person securing 21 modules' worth of endpoints. The reason this is still feasible: **you're not writing 21 different security implementations** — you write the middleware and validation standard once, then your ongoing job for the rest of the project is a repeatable checklist per new endpoint as backend ships it:

- [ ] Route wrapped in `requireAuth([...roles])` matching the RBAC table above
- [ ] Query uses parameterized statements, not string concatenation
- [ ] Only contract-defined fields are accepted (no mass assignment)
- [ ] Delete/finance/sales actions write to audit log

Run this checklist against each endpoint as it lands rather than doing one giant review at the end — with 21 modules landing over the semester, a final all-at-once review is the thing most likely to make you the bottleneck.

---

## 5. Report chapter — same as before, bigger evidence set

- RBAC matrix above
- Screenshots of blocked 403s across a few different modules (not just auth) — shows breadth, not just one lucky test
- SQLi/XSS test evidence
- Note the deliberate scope calls (worker restrictions, notifications/predictions being system-generated with no separate write endpoints) as intentional design decisions, not gaps
