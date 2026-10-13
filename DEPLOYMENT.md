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
- **With the built-in database the data resets whenever the container restarts**: after the free instance sleeps, on every
  redeploy. Anything added stays while the site is awake, then the next start begins again from the seed. That makes a demo
  reliable, but nothing is kept. To keep data, use a real database: see *Make the data permanent* below.
- The free instance **sleeps after ~15 minutes idle** and takes about a minute to wake (it also reloads the seed).
  Open the site a couple of minutes before you present. A free uptime monitor (e.g. UptimeRobot) pinging
  `/projects/ffms-frontend/healthz.php` every 5 minutes keeps it awake.
- Uploaded pest photos disappear on restart too (the free disk is temporary).
- Emails and SMS (password reset, alerts) are not sent: there is no mail server in the container.
- Behind Render's proxy the app uses `TRUST_PROXY` to see each visitor's real address for the login rate limit.
- Anyone with the URL can reach the login page; the only password is `DEMO_PASSWORD`, so choose one you don't use elsewhere.

- **The Autopilot** catches up whenever someone opens a page after a quiet spell. To have it run on time (rain guard,
  morning summary), set `AUTOPILOT_TOKEN` to a long random value and have a free scheduler (cron-job.org) call
  `https://<your-app>/projects/ffms-backend/api/autopilot/cron?token=<the token>` every hour.
- **Clock**: the app works in Zambia time (`APP_TIMEZONE`, default `Africa/Lusaka`) and sets the database session to the same.
- **Upgrading an existing hosted database** (Aiven): run `php ffms-backend/database/migrate_v14.php`, then
  `migrate_v15.php` to `migrate_v19.php`, in order, with the same `DB_*` settings. Each checks the schema first, works on MySQL 8
  and is safe to run again; v14 seals the existing audit entries into the hash chain, v15 adds the dropdown lists that
  grow when people choose "Other", v16 adds what a failed crop records (the date it failed and why), v17 separates plant pests from animal pests, v18 completes the vaccination history, v19 adds crop growing cycles and their history.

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

## Make the data permanent: a real database (Aiven, free)
Everything above resets because the built-in database lives on the container's temporary disk. To keep what people
enter, point the app at an external MySQL. [Aiven's free MySQL](https://aiven.io/free-mysql-database) needs no card and
gives 1 GB. When `DB_HOST` is set the built-in database stays off and nothing is reloaded at start-up.

The whole path (TLS to Aiven, the loader, an empty system with the first administrator, the app's queries on MySQL 8) was
rehearsed against a local MySQL 8.0.39 that required encrypted connections, as Aiven does.

**1. Create the database.** aiven.io, sign up, *Create service*, **MySQL**, plan **Free**. Pick the region **closest to
Render's Frankfurt** (AWS Europe, Frankfurt `eu-central-1` if it is offered): every page makes dozens of queries, so the
distance between the app and the database matters. When the service says *Running*, open its overview and note
**Host**, **Port**, **User** (`avnadmin`), **Password** and **Database** (`defaultdb`), and download the **CA certificate**
(`ca.pem`).

**2. Load it from your PC** (the password stays in your terminal). PowerShell, from the project folder:
```powershell
cd C:\xampp\htdocs\projects
$env:DB_HOST="<host>"; $env:DB_PORT="<port>"; $env:DB_NAME="defaultdb"; $env:DB_USER="avnadmin"; $env:DB_PASS="<password>"
$env:DB_SSL_CA="C:\path\to\ca.pem"
$env:ADMIN_PASSWORD="<the password you want for your own login: 8+ characters with a digit>"
C:\xampp\php\php.exe ffms-backend\database\import_sql.php ffms-backend\database\deploy_all.sql ffms-backend\database\reference_data.sql --admin-email=you@example.com "--admin-name=Your Name"
```
It prints `Connected ... encrypted (TLS_...)`, loads the 80 tables and the pest knowledge base in a few seconds and creates
your administrator. This is an **empty system**: no farms, crops or sales; you add your own, or add people from *Users*.
- Want the anonymised sample farm instead? Add `ffms-backend\database\demo_seed.sql` after `deploy_all.sql` and `--set-password`
  with `$env:DEMO_PASSWORD="..."` set (every demo account then uses it).
- The importer refuses a database that already has users. `--force` wipes it and starts again, which is also how you
  reset the data. `--slow` sends one statement at a time if you need an error to name the exact statement.

**3. Point Render at it.** Service, *Environment*, add (then Save; Render redeploys):

| Variable | Value |
|---|---|
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` | the five values from Aiven |
| `DB_SSL_CA_PEM` | the **full text** of `ca.pem` (open it in Notepad, copy everything, paste) |
| `DB_TIMEOUT` | `10` |

`DEMO_PASSWORD` is not used any more. If you do not set `JWT_SECRET`, the container derives a stable one from `DB_PASS`, so
people stay signed in across restarts.

**4. Check.** `healthz.php?db=1` says `database: ready`; sign in with the administrator from step 2; add something, wait for
the instance to sleep and wake (or redeploy), and it is still there.

Good to know:
- Aiven's free service may **power off after a long period without use**. Before a demo, open the Aiven console and check
  it says *Running* (switch it on if not). While it is off the app answers `database: not ready yet`.
- Connection problems: a wrong or missing certificate gives `Cannot connect to MySQL using SSL`. `DB_SSL_VERIFY=0`
  encrypts without checking the certificate matches the host name (a last resort); `DB_SSL=1` alone encrypts without any
  certificate. Without any `DB_SSL*` setting the connection is plain, which Aiven refuses.
- Passwords you saved in the old container database are gone: it was rebuilt from the seed each time.
- **Do not use db4free.net**: the domain now redirects to an unrelated website.

Rebuild the SQL files after changing local data or the schema: `python ffms-backend/database/build_deploy_sql.py`
(it also leaves out computed columns, which MySQL 8 refuses to accept values for).
