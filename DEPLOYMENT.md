# Deploying TNC Agri live (free: Render + db4free.net)

Why this combo: Render's free web service doesn't block outbound HTTPS, so Sprout (Gemini)
and the weather forecast (Open-Meteo) keep working — unlike typical free PHP hosts
(InfinityFree etc.) which block exactly those calls. db4free.net is a free MySQL host
(good enough for a graded demo; it's explicitly a *testing* service — occasional downtime,
200MB cap, not for real production traffic).

Trade-offs to accept:
- Render's free instance **sleeps after ~15 min idle** and takes 30-60s to wake up on the
  next request. Fine for grading/demo use, annoying for a live-all-the-time app.
- Render's free filesystem is **ephemeral** — anything written at runtime (uploaded pest
  photos in `api/uploads/photos`, the auto-generated `.jwt_secret`) is lost on every
  restart/redeploy. We set `JWT_SECRET` as a real env var below to dodge the session-wipe
  part; photo uploads will still not persist across restarts.
- Password-reset emails / SMS alerts won't send (no mail server configured in the
  container) — this only affects the notification feature, not core functionality, and it
  already degrades gracefully (logs the failure, doesn't crash).

## What's already prepared in the repo
- [Dockerfile](Dockerfile) — PHP 8.2 + Apache, `pdo_mysql`, mirrors the local
  `C:\xampp\htdocs\projects\ffms-backend` / `ffms-frontend` layout so the frontend's
  hardcoded API path (`/projects/ffms-backend/api`) needs no code changes.
- [.dockerignore](.dockerignore) / [.gitignore](.gitignore) — keep secrets and local dev
  artefacts out of the image and the repo.
- [database/deploy_all.sql](ffms-backend/database/deploy_all.sql) — the full schema
  (`schema_mysql_utf8.sql`) plus every migration (`v2` through `v12`) concatenated in
  order, ready to paste into phpMyAdmin's SQL tab in one shot.
- [database/deploy_admin_insert.sql](ffms-backend/database/deploy_admin_insert.sql) — creates
  the first admin login (`admin@ffms.local` / a generated one-time password — run this
  *after* `deploy_all.sql`, since the normal setup wizard only allows itself to run from
  localhost).
> **Note (5 Oct 2026):** the backend was merged onto the `ffms-backend1` logic, which does not ship the two
> `deploy_*.sql` files above (they belonged to the previous backend; copies are in the redesign backup zip).
> Before deploying, rebuild the one-shot SQL from `database/schema_mysql_utf8.sql` plus the `database/migrate_v*.sql`
> files in order, and re-create the admin insert.
- `api/config.php` now optionally loads `api/.env.local.php` if present (for hosts with no
  real env vars) — not needed on Render, which has real env vars, but harmless.

## Steps

### 1. Create the database (db4free.net)
1. Sign up at https://www.db4free.net/signup.php (pick MySQL 8.0 if asked). Verify the
   email they send you.
2. Note the **hostname** (`db4free.net`), **port** (`3306`), the **database name** and
   **username/password** you chose.
3. Open phpMyAdmin from their site, select your database, go to **Import** (or **SQL**
   tab), paste in the contents of `ffms-backend/database/deploy_all.sql`, run it.
4. Then paste in `ffms-backend/database/deploy_admin_insert.sql` and run it.

### 2. Push this project to GitHub
Render deploys from a Git repo (it builds the Dockerfile itself — no Docker needed on your
machine). Create a new **private** repo on GitHub, then tell me its URL and I'll init git
here and push (I'll ask you to confirm right before the actual push).

### 3. Create the Render web service
1. Sign up at https://render.com (GitHub sign-in is easiest) — no card required for the
   free tier.
2. **New → Web Service** → connect the GitHub repo you just pushed.
3. Environment: **Docker** (it finds the `Dockerfile` automatically). Instance type: Free.
4. Add these **Environment Variables** in the Render dashboard (Settings → Environment):

   | Key | Value |
   |---|---|
   | `DB_HOST` | your db4free hostname (`db4free.net`) |
   | `DB_PORT` | `3306` |
   | `DB_NAME` | your db4free database name |
   | `DB_USER` | your db4free username |
   | `DB_PASS` | your db4free password |
   | `JWT_SECRET` | a random 32+ char string (generate one, don't reuse anything real) |
   | `GEMINI_API_KEY` | your Gemini key — **rotate it first**, since it was pasted in chat before |
   | `FORCE_HTTPS` | `true` |
   | `TRUST_PROXY` | `true` (Render terminates TLS for you and forwards the real protocol) |
   | `APP_FRONTEND_URL` | `https://<your-service>.onrender.com/projects/ffms-frontend` |
   | `ALLOWED_ORIGINS` | `https://<your-service>.onrender.com` |

5. Deploy. Render gives you a URL like `https://tnc-agri.onrender.com`.

### 4. Verify
- Visit `https://<your-service>.onrender.com/projects/ffms-frontend/login.php`, log in
  with the admin credentials from step 1, **change the password immediately**.
- Open Sprout and ask it something — confirms Gemini calls are actually going through
  (Render doesn't block them, but worth checking once live).
- Check a farm's weather widget loads (confirms Open-Meteo outbound works too).

## Known gaps after this deploy
- Photo uploads and the AI-generated JWT-signing secret (fixed by setting `JWT_SECRET`
  above) don't survive a Render restart/redeploy — fine for a demo, not for real use.
- Email/SMS alerts won't actually send (no MTA in the container) — recorded as failed,
  doesn't break anything else.
- If the free db4free database ever goes down or is deleted (it's a testing service, not
  guaranteed), you lose the data — worth an occasional export via phpMyAdmin if the data
  matters.
