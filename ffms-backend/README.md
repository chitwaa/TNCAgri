# FFMS Backend

Full Farm Management System — PHP REST API backend.

## Works With
- **[ffms-frontend](../ffms-frontend)** — HTML/CSS/JS frontend that consumes this API

## Tech Stack
- PHP 8+ with PDO
- MySQL / MariaDB
- Custom JWT authentication
- Role-Based Access Control (RBAC)

## Quick Setup (XAMPP)

1. Start XAMPP Apache + MySQL
2. Create database `ffms` in phpMyAdmin (`utf8mb4_general_ci`)
3. Visit `http://localhost/projects/ffms-frontend/setup.php` to auto-run schema + seed

**Or via CLI:**
```bash
mysql -u root -p ffms < database/mysql_schema.sql
php database/seed_mysql.php
```

## Admin Account
Setup creates `admin@ffms.local` with a **random one-time password** printed at the end of setup. Setup then locks itself (`database/.setup_done`). Public sign-ups are created inactive and need admin approval; `POST /auth/register` is admin-only.

## API Base URL (XAMPP)
```
http://localhost/projects/ffms-backend/api
```

## Project Structure
```
ffms-backend/
  api/
    index.php          ← Route dispatcher (21 modules)
    config.php         ← DB credentials, JWT secret
    db.php             ← PDO connection singleton
    jwt.php            ← JWT encode/decode
    rbac.php           ← THE permission matrix (roles x modules x actions) — single source of truth
    advisor_core/      ← the Advisor: Rules (pure logic), Advisor (data), Lang + lang/*.php (messages), Render
    services/          ← WeatherService (Open-Meteo, cached, offline fallback)
    scope.php          ← farm-level data isolation (who may touch which farm)
    middleware.php     ← Auth + RBAC enforcement (authorize(), audit log)
    controllers/       ← One controller per module (21 files)
  database/
    mysql_schema.sql   ← Full schema (26 tables)
    seed_mysql.php     ← Demo data seeder
    run_setup.php      ← Browser-accessible setup runner
  .htaccess            ← Apache routing (XAMPP)
  router.php           ← PHP built-in server router (alternative)
```

## Access control
Roles are defined once in `api/rbac.php`; every endpoint calls `Middleware::authorize('module', 'action')`. Data isolation is separate (`api/scope.php`): staff only see farms they were added to. See **`FFMS_RBAC_and_Spec_Coverage.md`** for the full matrix and the spec-coverage table. Run `python tests/rbac_isolation_test.py` (dev database only) to verify 92 isolation and permission checks.

## Interface
All signed-in pages share one frame (`ffms-frontend/includes/layout.php`): collapsible sidebar, breadcrumb topbar with Ctrl/⌘-K jump-to search, farm switcher and user menu, and a bottom tab bar on phones. Styling lives in `css/ui.css` (design tokens + components, loaded after `style.css`); frame behaviour in `js/shell.js`. Row actions with three or more buttons collapse into a "•••" menu automatically.

## Farm location, field shapes and the living map
Set a farm's position on a map (Farms → Add/Edit → "Set on map"): search a place, drop a pin, or draw the farm boundary. Draw each **field** too (Fields → Edit → "Draw the field on the map"), with the farm boundary and the other fields shown for reference: the area is measured for you, and a corner outside the farm boundary is flagged. **Farm map** then shows every field coloured by what is happening on it (serious pest, needs water today, growing, planned, empty), with its crop, stage, pests, watering advice, last work and next reminder on a click. Uses Leaflet with free OpenStreetMap/Esri tiles and OSM search, no API key; needs internet (the manual latitude/longitude fields remain as a fallback).

## The living system
- **Autopilot** (`FFMS_Autopilot.md`): checks every farm on a schedule; moves watering out of heavy rain (with Undo), prepares work to confirm (today's watering, purchase orders for stock running out, the spraying day, selling produce that will not keep), and alerts the right roles (storage life, good prices, animal deaths, servicing by hours). Run `php api/cron/autopilot.php` hourly.
- **Records that follow the work**: a spray or treatment takes the product out of stock (its cost kept against the crop); a harvest can go straight into a store (capacity checked) and stay "growing" for further picks; a sale cannot exceed what is left of the harvest and leaves the store when delivered; logging machine hours warns when a service is due.
- **Tamper-evident audit trail**: each entry carries the hash of the one before it; Audit Log → Verify integrity shows whether any entry was changed or removed.
- Upgrade an existing database with `php database/migrate_v14.php` (MariaDB or MySQL 8). Tests: `php tests/living_system_test.php` (44 checks).

## Dropdown lists that grow
Every dropdown with an **Other** choice (15 of them: crop activity, why a crop failed, cost type, stock category, irrigation type, scouting finding and action, market type, livestock product, treatment route, cause of death, payment method, reminder kind, land use, post-harvest handling) is filled from the `dropdown_options` table, not from options written into the page. Choosing **Other** shows a box for a new name; once the record saves, the name is on that list for everyone. A name already on the list is reused instead of added again, whatever its letter case, spacing or punctuation ("Rain gun", "rain-gun", "RAIN GUN"), and typing a built-in name ("Drip") picks the built-in option. A record that fails to save adds nothing.
- Backend: `api/services/OptionLists.php` (the lists, duplicate check, validation) used by every controller that stores one of these values; `GET /options` for the screens.
- Screens: `js/option-lists.js`; a form field declares `list: "irrigation_type"` instead of fixed options.
- **Dropdown Lists** (administrators): correct the spelling of an option someone added, or remove one that no record uses.
- Upgrade a database with `php database/migrate_v15.php` (MariaDB or MySQL 8; turns those ENUM columns into text and seeds the built-in options). Tests: `php tests/dropdown_options_test.php` (29 checks).

## A status decides which details apply
Forms follow the record's logic instead of showing every field. Changing the deciding dropdown updates the form at once, and the API enforces the same rules, so a request that skips the form cannot store a contradiction: a detail that does not apply is refused when sent, and cleared when it is only left over from an earlier status.

| Crop status | Shown and required | Not allowed |
|---|---|---|
| Planned | planned planting date (optional, may be in the future) | harvest date, yield, failure details, harvest records |
| Growing | planting date (not in the future) | harvest date, a typed-in yield (picks recorded under Harvest show as "picked so far"), failure details |
| Harvested | planting date, harvest date, yield (the total of the harvest records when there are any) | failure details |
| Failed | planting date, the date it failed, why (a list that grows with Other) | harvest date, yield, harvest records, a harvest plan |

A harvest cannot be recorded for a Planned or Failed crop, before the crop was planted, or in the future. The same mechanism (`depends` in `ExtraController`, `showIf` in `js/sections.js`) covers: cause of death only for a death and birth details only for a birth; transplant details only for a transplanted nursery batch (number planted out required); buyer only for buyer and contract-farming agreements, supplier only for supplier agreements; what is sown only for land that is not fallow or for livestock; a follow-up date only for an animal that did not die or get culled; a cost type only for spending.
- Upgrade a database with `php database/migrate_v16.php` (after v15). Tests: `php tests/status_rules_test.php` (36 checks, each sent straight to the API).

## Plant pests and animal pests are kept apart
Every pest and disease, in the guide and in the reports, is marked **plant** (crops) or **animal** (livestock) (`host`).
- **Guide**: plant pests (aphids, armyworms, stalk/stem borers, diamondback moth, cutworms, whiteflies, red spider mite) and plant diseases; animal pests and parasites (ticks, fleas, lice, mange mites, internal worms) and animal diseases. Each entry's treatments fit its side.
- **Recording**: the report form starts with *Affects: Plants / Animals*. That choice decides the target (a field, or an animal), the names offered, the treatment types (sprays for crops; management or veterinary products for animals), the stock offered (crop chemicals, or veterinary products) and the advice. A name from the other side ("Ticks" on Plants) is flagged with a button to switch.
- **Enforced by the API**: a plant report names a field and no animal, an animal report names an animal and no field or crop; a guide name from the other side is refused; veterinary stock cannot treat a crop and only veterinary stock can treat an animal. Photo diagnosis compares a field photo only with plant entries and an animal photo only with animal entries.
- **Records and management information**: the report list, the follow-ups, and Trends & Costs can each be shown for plants, animals or both.
- Upgrade a database with `php database/migrate_v17.php`: it marks existing guide entries and reports (an animal means animal), adds the missing entries, and moves stock plainly meant for livestock (a cattle dip) from chemicals to veterinary. Tests: `php tests/pest_hosts_test.php` (26 checks).

## Vaccination history
Each animal's **Profile** (Livestock → Profile) shows its details and its whole vaccination history, oldest dose first: vaccine or treatment, the disease it protects against, date given, dose, next dose, notes, and who recorded and who last corrected each record. Above it: how many doses, and what is due next (with overdue in red).
- The animal list has a Vaccinations column; animals with no record show **None recorded**, and the list can show only those, or only animals with a dose due or overdue. Summary cards count both.
- Managers and agronomists record and correct records; owners and administrators can also delete one entered by mistake. Every change goes to the audit trail with the old values.
- Kept consistent by the API: a record stays with its animal, the same vaccine cannot be recorded twice on the same day (also a unique key in the database), a date cannot be in the future, before the animal was born or after it died or was sold, and the next dose must come after the dose.
- Only the latest dose of each vaccine says when the next one is due, so alerts and the calendar no longer remind about a booster that was already given, nor about animals that were sold or died.
- Upgrade a database with `php database/migrate_v18.php` (adds the new details to `animal_vaccinations` and fills in the target disease of existing records). Tests: `php tests/vaccination_history_test.php` (30 checks).

## Crop history and AI-assisted comparison
Every planting of a crop is a growing cycle with its own records (activities, sprays with target, rate, interval and result, harvests, pests, growth), and earlier cycles stay intact when the crop is planted again. **Crop History** compares the cycles of a crop in charts and side by side, lists each season's spray and fertiliser programme as a reference (never a prescription), and runs an analysis whose every figure is checked against the records; patterns over few seasons are labelled hypotheses and missing data is listed. See **`FFMS_Crop_History.md`**.
- Upgrade a database with `php database/migrate_v19.php`. Tests: `php tests/crop_cycles_test.php` (39 checks, no AI or network needed).

## Farm Advisor
Explainable, rules-based advice (irrigation, weather alerts, spray windows, disease risk, stock run-out, harvest & storage) driven by your records and a free weather forecast (Open-Meteo, no API key). See **`FFMS_Advisor.md`**. Verify it with `php tests/advisor_eval.php` (46 scenarios, no database or network needed).

## API Documentation
See `FFMS_API_Contract.md` — covers all 21 modules with endpoint signatures.  
See `FFMS_Security_Spec.md` — covers JWT, RBAC, and role permissions.

## Supported Modules
Auth · Farms & Fields · Crops · Irrigation · Livestock · Inventory ·
Equipment · Labour · Pests & Disease · Weather · Harvest · Sales ·
Finance · Suppliers · Warehouses · Dashboard · Notifications · Reports ·
Audit Logs · Users · Predictions
