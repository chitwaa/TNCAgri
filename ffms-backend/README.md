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
Roles are defined once in `api/rbac.php`; every endpoint calls `Middleware::authorize('module', 'action')`. Data isolation is separate (`api/scope.php`): staff only see farms they were added to. See **`FFMS_RBAC_and_Spec_Coverage.md`** for the full matrix and the spec-coverage table. Run `python tests/rbac_isolation_test.py` (dev database only) to verify 80+ isolation and permission checks.

## Interface
All signed-in pages share one frame (`ffms-frontend/includes/layout.php`): collapsible sidebar, breadcrumb topbar with Ctrl/⌘-K jump-to search, farm switcher and user menu, and a bottom tab bar on phones. Styling lives in `css/ui.css` (design tokens + components, loaded after `style.css`); frame behaviour in `js/shell.js`. Row actions with three or more buttons collapse into a "•••" menu automatically.

## Farm location
Set a farm's position on a map (Farms → Add/Edit → "Set on map"): search a place, drop a pin, or draw the farm boundary. The centre and area are worked out for you. Uses Leaflet with free OpenStreetMap/Esri tiles and OSM search, no API key; needs internet (the manual latitude/longitude fields remain as a fallback).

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
