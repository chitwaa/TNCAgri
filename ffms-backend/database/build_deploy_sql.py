"""
Rebuild the SQL files used to host TNC Agri (see DEPLOYMENT.md) from the local XAMPP database:

  deploy_all.sql          structure only, final form (replaces the migrate_v*.sql chain, whose MariaDB-only
                          "ADD COLUMN IF NOT EXISTS" fails on MySQL 8). Safe to commit.
  reference_data.sql      the pest/disease knowledge base: the only data an otherwise EMPTY system needs. Safe to commit.
  demo_seed.sql           demo data for the Render container and for a hosted MySQL (computed columns are left out, which
                          MySQL 8 requires). ANONYMISED: demo-named user accounts, no
                          password hashes (the container sets them at start-up), no audit log. Safe to commit.
  deploy/demo_data.sql    the full data as it is on this machine, for loading into an external database with
                          import_sql.php. Holds real accounts and password hashes: git-ignored, keep it private.

Usage:  python ffms-backend/database/build_deploy_sql.py
Needs the local database to be called `ffms` and XAMPP's MariaDB tools (or set MYSQLBIN).
"""
import os
import re
import subprocess
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
BIN = os.environ.get('MYSQLBIN', r'C:\xampp\mysql\bin')
MYSQLDUMP = os.path.join(BIN, 'mysqldump.exe')
MYSQL = os.path.join(BIN, 'mysql.exe')
SCHEMA = os.environ.get('DB_NAME', 'ffms')
SCRATCH = 'ffms_seedbuild'
OUT_SCHEMA = os.path.join(HERE, 'deploy_all.sql')
OUT_SEED = os.path.join(HERE, 'demo_seed.sql')
OUT_REF = os.path.join(HERE, 'reference_data.sql')
OUT_DIR = os.path.join(HERE, 'deploy')
OUT_DATA = os.path.join(OUT_DIR, 'demo_data.sql')

# Not worth carrying to a hosted copy: chat history, queued messages, tokens, regenerated or file-backed rows.
SKIP_DATA = ['revoked_tokens', 'password_resets', 'message_outbox', 'assistant_actions', 'assistant_briefings',
             'assistant_conversations', 'assistant_memory', 'assistant_messages', 'weather_cache', 'photos',
             'notifications', 'autopilot_runs', 'autopilot_events', 'crop_cycle_analyses']
# The shipped seed also leaves out the audit log (it records real e-mail addresses and IPs from testing).
SEED_SKIP = SKIP_DATA + ['audit_logs']
# Accounts on these domains are demo accounts that belong to the sample data and are kept as they are.
KEEP_DOMAINS = ('@ffms.local', '@ffms.test')


def run(cmd, stdin=None):
    p = subprocess.run(cmd, input=stdin, capture_output=True)
    if p.returncode != 0:
        sys.exit(p.stderr.decode('utf-8', 'replace'))
    return p.stdout.decode('utf-8').replace('\r\n', '\n')


def dump(args):
    return run([MYSQLDUMP, '-uroot', '--default-character-set=utf8mb4', '--skip-comments', '--skip-triggers',
                '--single-transaction'] + args)


def sql(db, text, *flags):
    return run([MYSQL, '-uroot', '--default-character-set=utf8mb4', *flags, db], stdin=text.encode('utf-8'))


def write(path, text):
    with open(path, 'w', encoding='utf-8', newline='\n') as f:
        f.write(text)


def generated_columns():
    """{table: {column}} of computed (GENERATED) columns. MariaDB tolerates a value for them in an INSERT, MySQL 8 refuses it
    (error 3105), so they are left out of the data files: the database works them out itself."""
    out = {}
    q = ("SELECT table_name, column_name FROM information_schema.columns WHERE table_schema='%s' "
         "AND extra LIKE '%%GENERATED%%'" % SCHEMA)
    for line in run([MYSQL, '-uroot', '-N', '-e', q]).strip().split('\n'):
        if line.strip():
            t, c = line.strip().split('\t')
            out.setdefault(t, set()).add(c)
    return out


def split_top(text, sep=','):
    """Split on `sep` outside quotes and parentheses."""
    parts, buf, depth, q, i = [], [], 0, None, 0
    while i < len(text):
        c = text[i]
        if q:
            buf.append(c)
            if c == '\\' and q != '`':
                i += 1
                buf.append(text[i])
            elif c == q:
                if i + 1 < len(text) and text[i + 1] == q:
                    i += 1
                    buf.append(text[i])
                else:
                    q = None
        elif c in ('\'', '"', '`'):
            q = c
            buf.append(c)
        elif c == '(':
            depth += 1
            buf.append(c)
        elif c == ')':
            depth -= 1
            buf.append(c)
        elif c == sep and depth == 0:
            parts.append(''.join(buf))
            buf = []
        else:
            buf.append(c)
        i += 1
    parts.append(''.join(buf))
    return parts


INSERT_LINE = re.compile(r"^INSERT INTO `([^`]+)` \((.*?)\) VALUES (.*);$", re.S)


def strip_generated(sql, gen):
    """Remove the computed columns from every `INSERT INTO t (cols) VALUES (...),(...);` line (mysqldump writes one per line)."""
    if not gen:
        return sql
    out = []
    for line in sql.split('\n'):
        m = INSERT_LINE.match(line) if line.startswith('INSERT INTO `') else None
        if not m or m.group(1) not in gen:
            out.append(line)
            continue
        table, cols, vals = m.groups()
        names = [c.strip().strip('`') for c in cols.split(',')]
        drop = {i for i, n in enumerate(names) if n in gen[table]}
        if not drop:
            out.append(line)
            continue
        rows = []
        for tup in split_top(vals):
            cells = split_top(tup.strip()[1:-1])
            if len(cells) != len(names):
                sys.exit('Cannot strip generated columns of %s: a row has %d values for %d columns' % (table, len(cells), len(names)))
            rows.append('(' + ','.join(c for i, c in enumerate(cells) if i not in drop) + ')')
        keep = ', '.join('`%s`' % n for i, n in enumerate(names) if i not in drop)
        out.append('INSERT INTO `%s` (%s) VALUES %s;' % (table, keep, ','.join(rows)))
    return '\n'.join(out)


GENERATED = generated_columns()
os.makedirs(OUT_DIR, exist_ok=True)

# ── structure ────────────────────────────────────────────────────────────
s = dump(['--no-data', SCHEMA])
s = re.sub(r' AUTO_INCREMENT=\d+', '', s)               # a fresh install starts counting from 1
s = re.sub(r'\n{3,}', '\n\n', s).strip() + '\n'
header = (
    "-- TNC Agri (FFMS) - complete database structure for a NEW, EMPTY database (MariaDB or MySQL 8).\n"
    "-- Generated from the working local database, so it already contains every migrate_v*.sql change in its final form.\n"
    "-- Each table is dropped first: never run this against a database that holds data you want to keep.\n"
    "-- Load it with:  php ffms-backend/database/import_sql.php ffms-backend/database/deploy_all.sql\n\n"
)
write(OUT_SCHEMA, header + s)

# Reference data the app needs even in an otherwise EMPTY system (the pest and disease knowledge base behind photo diagnosis and
# the advisor). Nothing here belongs to a farm or a person.
ref = dump(['--no-create-info', '--complete-insert', '--net_buffer_length=16384', SCHEMA, 'pest_knowledge_base', 'pest_treatments'])
# The built-in dropdown options (the ones people add by choosing "Other" belong to this machine's data, not here)
ref += '\n' + dump(['--no-create-info', '--complete-insert', '--where=is_builtin=1', SCHEMA, 'dropdown_options'])
ref = strip_generated(re.sub(r'\n{3,}', '\n\n', ref).strip() + '\n', GENERATED)
write(OUT_REF, "-- TNC Agri reference data: the pest and disease knowledge base (plant and animal) with its treatments, and the built-in dropdown options. Load AFTER deploy_all.sql to start an empty system.\n"
               "-- Generated by build_deploy_sql.py.\n\n" + ref)
print('reference data: %d INSERT statements -> %s' % (len(re.findall(r'^INSERT INTO ', ref, re.M)), OUT_REF))
print('structure: %d tables -> %s' % (len(re.findall(r'^CREATE TABLE ', s, re.M)), OUT_SCHEMA))

# ── full data (private) ─────────────────────────────────────────────────
ignore = lambda tables: ['--ignore-table=%s.%s' % (SCHEMA, t) for t in tables]
full = dump(['--no-create-info', '--complete-insert', '--net_buffer_length=16384'] + ignore(SKIP_DATA) + [SCHEMA])
full = re.sub(r'\n{3,}', '\n\n', full).strip() + '\n'
full = strip_generated(full, GENERATED)
write(OUT_DATA, "-- TNC Agri demo data as on the developer machine. Contains real accounts and password hashes:\n"
                "-- keep this file private, never commit it. Load AFTER deploy_all.sql with import_sql.php.\n\n" + full)
print('data (private): %d INSERT statements -> %s' % (len(re.findall(r'^INSERT INTO ', full, re.M)), OUT_DATA))

# ── anonymised seed (committed) ──────────────────────────────────────────
sql('mysql', 'DROP DATABASE IF EXISTS %s; CREATE DATABASE %s CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;' % (SCRATCH, SCRATCH))
try:
    sql(SCRATCH, open(OUT_SCHEMA, encoding='utf-8').read())
    sql(SCRATCH, full)

    # Leftovers of deleted test farms (rows whose farm no longer exists) must not ship in the demo: as admin they would show up
    # as junk customers and suppliers. This only touches the scratch copy, never the developer's own database.
    farm_tables = [r for r in run([MYSQL, '-uroot', '-N', '-e',
                                   "SELECT table_name FROM information_schema.columns WHERE table_schema='%s' AND column_name='farm_id' "
                                   "AND table_name <> 'farms'" % SCRATCH]).strip().split('\n') if r]
    removed = {}
    for t in farm_tables:
        t = t.strip()
        cond = "farm_id IS NOT NULL AND farm_id NOT IN (SELECT id FROM farms)"
        n = int(run([MYSQL, '-uroot', '-N', '-e', "SELECT COUNT(*) FROM %s.`%s` WHERE %s" % (SCRATCH, t, cond.replace('FROM farms', 'FROM %s.farms' % SCRATCH))]).strip() or 0)
        if n:
            removed[t] = n
            sql(SCRATCH, "SET FOREIGN_KEY_CHECKS=0; DELETE FROM `%s` WHERE %s;" % (t, cond))
    print('demo seed: removed %d leftover rows of deleted farms %s' % (sum(removed.values()), removed or ''))

    rows = run([MYSQL, '-uroot', '-N', '--default-character-set=utf8mb4', '-e',
                "SELECT id, name, email, IFNULL(phone,''), role FROM %s.users" % SCRATCH]).strip().split('\n')
    personal, stmts = [], []
    for line in rows:
        uid, name, email, phone, role = line.split('\t')
        if email.lower().endswith(KEEP_DOMAINS):
            continue
        new_name = 'Demo ' + role.replace('_', ' ').title()
        new_email = '%s.%s@demo.tnc-agri.test' % (role, uid)
        personal.append((name, new_name)); personal.append((email, new_email))
        if phone: personal.append((phone, '0970 000 000'))
        stmts.append("UPDATE users SET name=%s, email=%s, phone=NULL WHERE id=%s;" % (repr(new_name), repr(new_email), uid))
    # No real password hash ever leaves this machine; the container sets the demo password when it starts.
    stmts.append("UPDATE users SET password_hash='!';")
    stmts.append("DELETE FROM audit_logs;")
    # The same names/e-mails also appear inside other tables' text (employees, alert texts...): rewrite them everywhere.
    cols = run([MYSQL, '-uroot', '-N', '-e',
                "SELECT table_name, column_name FROM information_schema.columns WHERE table_schema='%s' "
                "AND data_type IN ('char','varchar','tinytext','text','mediumtext','longtext') "
                "AND table_name NOT IN ('users','audit_logs')" % SCRATCH]).strip().split('\n')
    for line in cols:
        t, c = line.split('\t')
        for old, new in personal:
            stmts.append("UPDATE `%s` SET `%s`=REPLACE(`%s`,%s,%s) WHERE `%s` LIKE %s;" %
                         (t, c, c, repr(old), repr(new), c, repr('%' + old + '%')))
    sql(SCRATCH, '\n'.join(stmts))

    # Nothing shipped may point at a row that no longer exists (foreign keys were off while the data loaded). Remove such
    # dangling rows from the scratch copy, repeating because deleting a parent can leave its own children dangling.
    fks = [l.split('\t') for l in run([MYSQL, '-uroot', '-N', '-e',
           "SELECT table_name, column_name, referenced_table_name, referenced_column_name FROM information_schema.key_column_usage "
           "WHERE table_schema='%s' AND referenced_table_name IS NOT NULL" % SCRATCH]).strip().split('\n') if l.strip()]
    purged = {}
    for _ in range(6):
        changed = False
        for ct, cc, pt, pc in fks:
            if ct in SEED_SKIP:
                continue
            where = "c.`%s` IS NOT NULL AND p.`%s` IS NULL" % (cc, pc)
            frm = "%s.`%s` c LEFT JOIN %s.`%s` p ON c.`%s` = p.`%s`" % (SCRATCH, ct, SCRATCH, pt, cc, pc)
            n = int(run([MYSQL, '-uroot', '-N', '-e', "SELECT COUNT(*) FROM %s WHERE %s" % (frm, where)]).strip() or 0)
            if n:
                sql(SCRATCH, "SET FOREIGN_KEY_CHECKS=0; DELETE c FROM %s WHERE %s;" % (frm.replace(SCRATCH + '.', ''), where))
                purged['%s.%s' % (ct, cc)] = purged.get('%s.%s' % (ct, cc), 0) + n
                changed = True
        if not changed:
            break
    print('demo seed: removed rows pointing at deleted records: %s' % (purged or 'none'))

    seed = run([MYSQLDUMP, '-uroot', '--default-character-set=utf8mb4', '--skip-comments', '--skip-triggers',
                '--single-transaction', '--no-create-info', '--complete-insert', '--net_buffer_length=16384']
               + ['--ignore-table=%s.%s' % (SCRATCH, t) for t in SEED_SKIP] + [SCRATCH])
finally:
    sql('mysql', 'DROP DATABASE IF EXISTS %s;' % SCRATCH)

seed = re.sub(r'\n{3,}', '\n\n', seed).strip() + '\n'
seed = strip_generated(seed, GENERATED)
# Fail loudly if anything personal survived (any case), rather than commit it.
low = seed.lower()
leaks = sorted({old for old, _ in personal if old.lower() in low}
               | {w for old, _ in personal if '@' not in old for w in re.split(r'\s+', old)
                  if len(w) >= 5 and re.search(r'\b' + re.escape(w.lower()) + r'\b', low)})
if leaks:
    sys.exit('Refusing to write the seed: personal text is still present: %s' % ', '.join(leaks))
write(OUT_SEED, "-- TNC Agri demo seed: sample farms, crops, livestock, finance, sales and staff with ANONYMISED user accounts.\n"
                "-- Password hashes are placeholders; the container sets the demo password at start-up (docker/entrypoint.sh).\n"
                "-- Generated by build_deploy_sql.py. Load AFTER deploy_all.sql.\n\n" + seed)
print('seed (public): %d INSERT statements, %d accounts anonymised -> %s' %
      (len(re.findall(r'^INSERT INTO ', seed, re.M)), len(stmts and [p for p in personal if '@' in p[0]]), OUT_SEED))
