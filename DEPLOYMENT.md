# Deploying TNC Agri live on Render (free)

The demo runs as **one container**: Apache + PHP and a MariaDB database inside the same Render service, filled
with the anonymised demo seed every time it starts. No outside database account, no database password to manage.
Render allows outbound HTTPS, so Sprout (Gemini), photo diagnosis and the weather forecast (Open-Meteo) work.

## What is in the repo
- [Dockerfile](Dockerfile): `php:8.2-apache-bookworm` + MariaDB 10.11 (the engine the app was built on) + `pdo_mysql`,
  same folder layout as XAMPP so the frontend's `/projects/ffms-backend/api` path needs no changes.
- [docker/entrypoint.sh](docker/entrypoint.sh): on every start it launches MariaDB, creates the app's database account
  (random password only the container knows), loads the seed, sets the demo password, then starts Apache.
- [render.yaml](render.yaml): Render Blueprint. Asks only for `DEMO_PASSWORD` and `GEMINI_API_KEY`.
- [ffms-backend/database/deploy_all.sql](ffms-backend/database/deploy_all.sql): complete database structure (80 tables).
  It replaces the `migrate_v*.sql` chain, whose `ADD COLUMN IF NOT EXISTS` is MariaDB-only and fails on MySQL 8.
- [ffms-backend/database/demo_seed.sql](ffms-backend/database/demo_seed.sql): sample farms, crops, livestock, finance,
  sales and staff. **Anonymised**: the personal accounts became `Demo ...` accounts, there are no password hashes and no
  audit log. [build_deploy_sql.py](ffms-backend/database/build_deploy_sql.py) regenerates both files from the local
  database and refuses to write the seed if personal text survives.
- [healthz.php](ffms-frontend/healthz.php): liveness probe for Render, touches no database.

## Steps
1. Sign up at https://render.com with GitHub (no card needed) and allow it to read the private repo
   `chitwalwando/Web-ServerSide`.
2. **New → Blueprint**, pick the repo, branch `main`. Render reads `render.yaml` and asks for:
   - `DEMO_PASSWORD`: the password every demo account will use (8+ characters with a digit). You choose it.
   - `GEMINI_API_KEY`: a **new** Gemini key (the old one was pasted in chat). Leave it empty and everything works except Sprout and photo diagnosis.
3. **Apply**. The first build takes several minutes (it installs MariaDB). The address looks like
   `https://tnc-agri.onrender.com`; if Render added a suffix, use the one it shows.
4. Open `https://<your-service>.onrender.com/projects/ffms-frontend/login.php`.

Demo accounts (all use `DEMO_PASSWORD`):

| Role | Email |
|---|---|
| Admin | `admin@ffms.local` |
| Farm owner | `chileshe.banda@ffms.test` |
| Agronomist | `bwalya.mulenga@ffms.test` |
| Manager | `manager.14@demo.tnc-agri.test` |
| Accountant | `accountant.15@demo.tnc-agri.test` |
| Worker | `worker.48@demo.tnc-agri.test` |
| Admin (second) | `admin.92@demo.tnc-agri.test` |
| Agronomist (second) | `agronomist.94@demo.tnc-agri.test` |

If you leave `DEMO_PASSWORD` empty or too weak, the container makes up a password and prints it in the service
**Logs** (look for `[ffms] Demo password`). If anything looks wrong, Render dashboard → the service → **Logs**.

## Things to know
- **The data resets whenever the container restarts**: after the free instance sleeps, on every redeploy. Anything
  added during a demo stays while the site is awake, then the next start begins again from the seed. That is also what makes
  the demo reliable: it always opens in the same state.
- The free instance **sleeps after ~15 minutes idle** and takes about a minute to wake (it also reloads the seed).
  Open the site a couple of minutes before you present. A free uptime monitor (e.g. UptimeRobot) pinging
  `/projects/ffms-frontend/healthz.php` every 5 minutes keeps it awake.
- Uploaded pest photos disappear on restart too (the free disk is temporary).
- Emails and SMS (password reset, alerts) are not sent: there is no mail server in the container.
- Behind Render's proxy the app uses `TRUST_PROXY` to see each visitor's real address for the login rate limit.
- Anyone with the URL can reach the login page; the only password is `DEMO_PASSWORD`, so choose one you don't use elsewhere.

## Checking a deployment
- `/projects/ffms-frontend/healthz.php?db=1` says `ok` and whether the database is `ready` (public, reveals nothing else).
- Detail views are **off** until you set `FFMS_DEBUG_TOKEN` (any long random string) in Render's Environment tab. Then
  `healthz.php?db=1&log=1&token=<value>` shows the start-up log, which settings are set or missing (never their values) and the
  processes in the container.
- **Self-test.** [docker/selftest.php](docker/selftest.php) exercises the hosted stack end to end: every read the app makes for
  all six roles, every write the forms make (create, edit, delete), sign-in and sign-out, the sign-up and approval chain,
  Sprout preparing and confirming an action, photo upload, weather, all pages, and a memory check. To run it, commit an empty
  file named `docker/SELFTEST` and push; the container runs it at start-up and then **reloads the demo data**, so nothing it
  creates survives. Read `healthz.php?selftest=1&token=<value>`, then delete the file and push again. Last run on Render:
  735 checks, 0 failures; peak memory 247 MB of 512 MB.

## If you need the data to persist
Point the app at an external MySQL 8 or MariaDB by adding `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`
(and `DB_TIMEOUT=10`) in the Render **Environment** tab. The built-in database then stays off. Load it from your
machine with the importer (the password never leaves your terminal):
```powershell
$env:DB_HOST="<host>"; $env:DB_PORT="3306"; $env:DB_NAME="<database>"; $env:DB_USER="<user>"; $env:DB_PASS="<password>"
C:\xampp\php\php.exe ffms-backend\database\import_sql.php ffms-backend\database\deploy_all.sql ffms-backend\database\demo_seed.sql
```
To bring your real accounts and data instead, load `ffms-backend/database/deploy/demo_data.sql` (git-ignored, holds real
accounts and password hashes) in place of `demo_seed.sql`. The importer refuses a database that already has users;
`--force` wipes it first. **Do not use db4free.net**: the domain now redirects to an unrelated website.

Rebuild the SQL files after changing local data or the schema: `python ffms-backend/database/build_deploy_sql.py`.
