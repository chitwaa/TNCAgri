"""
Rebuild the two SQL files used to put TNC Agri on a hosted MySQL (see DEPLOYMENT.md), from the local XAMPP database:

  deploy_all.sql          structure only, final form (replaces the migrate_v*.sql chain, which uses MariaDB-only
                          "ADD COLUMN IF NOT EXISTS" and fails on MySQL 8). Safe to commit.
  deploy/demo_data.sql    the data. Holds accounts and password hashes: git-ignored, keep it private.

Usage:  python ffms-backend/database/build_deploy_sql.py
Needs the local database to be called `ffms` and mysqldump (XAMPP's by default, or set MYSQLDUMP).
"""
import os
import re
import subprocess
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
MYSQLDUMP = os.environ.get('MYSQLDUMP', r'C:\xampp\mysql\bin\mysqldump.exe')
SCHEMA = os.environ.get('DB_NAME', 'ffms')
OUT_SCHEMA = os.path.join(HERE, 'deploy_all.sql')
OUT_DIR = os.path.join(HERE, 'deploy')
OUT_DATA = os.path.join(OUT_DIR, 'demo_data.sql')

# Not worth carrying to the hosted copy: chat history, queued messages, tokens, regenerated or file-backed rows.
SKIP_DATA = ['revoked_tokens', 'password_resets', 'message_outbox', 'assistant_actions', 'assistant_briefings',
             'assistant_conversations', 'assistant_memory', 'assistant_messages', 'weather_cache', 'photos',
             'notifications']


def dump(args):
    p = subprocess.run([MYSQLDUMP, '-uroot', '--default-character-set=utf8mb4', '--skip-comments', '--skip-triggers',
                        '--single-transaction'] + args, capture_output=True)
    if p.returncode != 0:
        sys.exit(p.stderr.decode('utf-8', 'replace'))
    return p.stdout.decode('utf-8').replace('\r\n', '\n')


os.makedirs(OUT_DIR, exist_ok=True)

# Structure
s = dump(['--no-data', SCHEMA])
s = re.sub(r' AUTO_INCREMENT=\d+', '', s)               # a fresh install starts counting from 1
s = re.sub(r'\n{3,}', '\n\n', s).strip() + '\n'
header = (
    "-- TNC Agri (FFMS) - complete database structure for a NEW, EMPTY database (db4free.net, any MySQL 8 / MariaDB).\n"
    "-- Generated from the working local database, so it already contains every migrate_v*.sql change in its final form.\n"
    "-- Each table is dropped first: never run this against a database that holds data you want to keep.\n"
    "-- Load it with:  php ffms-backend/database/import_sql.php ffms-backend/database/deploy_all.sql\n\n"
)
with open(OUT_SCHEMA, 'w', encoding='utf-8', newline='\n') as f:
    f.write(header + s)
print('structure: %d tables -> %s' % (len(re.findall(r'^CREATE TABLE ', s, re.M)), OUT_SCHEMA))

# Data
d = dump(['--no-create-info', '--complete-insert', '--net_buffer_length=16384']
         + ['--ignore-table=%s.%s' % (SCHEMA, t) for t in SKIP_DATA] + [SCHEMA])
d = re.sub(r'\n{3,}', '\n\n', d).strip() + '\n'
dhead = ("-- TNC Agri demo data (farms, crops, livestock, finance, sales, staff...). Contains user accounts and password hashes:\n"
         "-- keep this file private, never commit it. Load AFTER deploy_all.sql with import_sql.php.\n\n")
with open(OUT_DATA, 'w', encoding='utf-8', newline='\n') as f:
    f.write(dhead + d)
print('data: %d INSERT statements -> %s' % (len(re.findall(r'^INSERT INTO ', d, re.M)), OUT_DATA))
