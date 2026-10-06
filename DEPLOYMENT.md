# Deploying TNC Agri live (free: Render + db4free.net)

Why this combo: Render's free web service allows outbound HTTPS, so Sprout (Gemini), photo
diagnosis and the weather forecast (Open-Meteo) keep working, unlike most free PHP hosts.
db4free.net is a free MySQL host; it is explicitly a *testing* service (occasional downtime,
200 MB cap), which is fine for a graded demo.

## What is already prepared in the repo
- [Dockerfile](Dockerfile): PHP 8.2 + Apache + `pdo_mysql`, same folder layout as XAMPP so the
  frontend's `/projects/ffms-backend/api` path needs no changes. Raises PHP time and memory limits.
- [render.yaml](render.yaml): Render Blueprint. Sets everything except the five secrets Render asks you for.
- [ffms-backend/database/deploy_all.sql](ffms-backend/database/deploy_all.sql): the complete
  database structure (80 tables) in its final form, generated from the working database.
  It replaces the old `migrate_v*.sql` chain, whose `ADD COLUMN IF NOT EXISTS` is MariaDB-only and fails on MySQL 8.
- [ffms-backend/database/import_sql.php](ffms-backend/database/import_sql.php): command-line loader for the
  SQL files (no phpMyAdmin upload limits). Refuses to touch a database that already has users.
- `ffms-backend/database/deploy/demo_data.sql` (**not in git**, holds accounts and password hashes): your
  farms, crops, livestock, finance and staff. [build_deploy_sql.py](ffms-backend/database/build_deploy_sql.py)
  regenerates both SQL files from the local database (see "Refreshing the demo data").

Behaviour set for hosting: the database session always uses the same SQL mode as local MariaDB (so MySQL 8's
stricter defaults can't reject queries), `DB_TIMEOUT` gives a remote database time to answer, and with
`TRUST_PROXY=true` the visitor's real address (not Render's proxy) is used for the login rate limit and audit log.

## Steps

### 1. Database (db4free.net)
1. Sign up at https://www.db4free.net/signup.php and confirm the email.
2. Note the hostname (`db4free.net`), port (`3306`), database name, username and password.
3. From the project folder, in PowerShell (the password stays on your machine):
   ```powershell
   $env:DB_HOST="db4free.net"; $env:DB_PORT="3306"; $env:DB_NAME="<database>"; $env:DB_USER="<user>"; $env:DB_PASS="<password>"
   C:\xampp\php\php.exe ffms-backend\database\import_sql.php ffms-backend\database\deploy_all.sql ffms-backend\database\deploy\demo_data.sql
   ```
   It prints `Done: 835 statements ... 80 tables`. Your existing local logins then work on the hosted copy.

### 2. Render
1. Sign up at https://render.com with GitHub (no card needed) and allow it to read the private repo
   `chitwalwando/Web-ServerSide`.
2. **New → Blueprint**, pick the repo, branch `main`. Render reads `render.yaml`.
3. It asks for five values: `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` (from step 1) and `GEMINI_API_KEY`
   (use a **new** key, the old one was pasted in chat). `JWT_SECRET` is generated for you.
4. **Apply**. The first build takes a few minutes. The address is `https://tnc-agri.onrender.com`
   (Render adds a suffix if the name is taken).

### 3. Check it
- `https://<your-service>.onrender.com/projects/ffms-frontend/login.php`: sign in.
- Open Sprout and ask for something; open What-if; open Pests and try *Diagnose from photo*.
- If the page shows an error, Render dashboard → the service → **Logs**.

## Things to know
- The free instance **sleeps after ~15 minutes idle** and takes 30-60 s to wake. Open the site a minute before you
  present. A free uptime monitor (e.g. UptimeRobot) pinging `/projects/ffms-frontend/healthz.php` every 5 minutes keeps it awake.
- Render's free disk is **temporary**: uploaded pest photos disappear on every restart or redeploy.
- Emails and SMS (password reset, alerts) are not sent: there is no mail server in the container. The app records the
  failure and carries on.
- db4free can be slow or briefly down; export the data from its phpMyAdmin now and then if it matters.
- Anyone who has the URL can reach the login page. Change the demo passwords (see `database/seed/test_accounts.txt`)
  before sharing the address widely.

## Refreshing the demo data
After changing local data or the schema, rebuild both SQL files from the local database:
```bash
python ffms-backend/database/build_deploy_sql.py
```
then load them into the hosted database as in step 1. The importer refuses a database that already has users;
add `--force` to wipe it and start over.
