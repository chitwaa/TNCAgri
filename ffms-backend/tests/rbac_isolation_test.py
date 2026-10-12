"""FFMS RBAC + data-isolation test-suite. Run against a DEVELOPMENT database only (creates and removes zz_ fixtures)."""
import subprocess, json, urllib.request, urllib.error, sys

MYSQL = r'C:\xampp\mysql\bin\mysql.exe'
PHP = r'C:\xampp\php\php.exe'
API = 'http://localhost/projects/ffms-backend/api'
JWT_DIR = r'C:\xampp\htdocs\projects\ffms-backend\api'

def sql(q):
    r = subprocess.run([MYSQL, '-uroot', 'ffms', '-N', '-B', '-e', q], capture_output=True, text=True)
    if r.returncode: raise RuntimeError(r.stderr)
    return [l.split('\t') for l in r.stdout.strip().splitlines() if l]

def one(q):
    return sql(q)[0][0]

def token(uid, name, email, role):
    code = 'chdir("%s"); require "jwt.php"; echo JWT::generate(["id"=>%d,"name"=>"%s","email"=>"%s","role"=>"%s","active"=>1], 1800);' % (JWT_DIR.replace('\\', '/'), uid, name, email, role)
    return subprocess.run([PHP, '-r', code], capture_output=True, text=True).stdout.strip()

def call(tok, method, path, body=None):
    req = urllib.request.Request(API + path, method=method, data=json.dumps(body).encode() if body is not None else None,
                                 headers={'Content-Type': 'application/json', **({'Authorization': 'Bearer ' + tok} if tok else {})})
    try:
        with urllib.request.urlopen(req) as r:
            return r.status, json.loads(r.read())
    except urllib.error.HTTPError as e:
        try: return e.code, json.loads(e.read())
        except Exception: return e.code, {}

# ── fixtures ────────────────────────────────────────────────────────────────
PFX = 'zz_rbac_'
def cleanup():
    sql("DELETE FROM finance_transactions WHERE description LIKE 'zz_rbac_%'")
    sql("DELETE FROM notifications WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'zz_rbac_%')")
    sql("DELETE FROM farms WHERE name LIKE 'zz_rbac_%'")       # cascades fields/crops/animals/items/etc.
    # The audit trail is append-only and hash-chained (migration v14): its entries stay, deleting them would be tampering
    sql("DELETE FROM users WHERE email LIKE 'zz_rbac_%'")

cleanup()
roles = {'ownerA': 'farm_owner', 'ownerB': 'farm_owner', 'manager': 'manager', 'agro': 'agronomist',
         'worker': 'worker', 'acct': 'accountant', 'stranger': 'worker'}
U = {}
for k, r in roles.items():
    sql("INSERT INTO users (name,email,password_hash,role,active) VALUES ('%s','zz_rbac_%s@t.local','x','%s',1)" % (k, k, r))
    uid = int(one("SELECT id FROM users WHERE email='zz_rbac_%s@t.local'" % k))
    U[k] = {'id': uid, 'role': r, 'tok': token(uid, k, 'zz_rbac_%s@t.local' % k, r)}
admin_tok = token(1, 'admin', 'admin@ffms.local', 'admin')

def mk_farm(owner, tag):
    sql("INSERT INTO farms (owner_id,name) VALUES (%d,'zz_rbac_farm%s')" % (U[owner]['id'], tag))
    fid = int(one("SELECT id FROM farms WHERE name='zz_rbac_farm%s'" % tag))
    sql("INSERT INTO fields (farm_id,name,size_hectares) VALUES (%d,'zz_field%s',10)" % (fid, tag))
    fld = int(one("SELECT MAX(id) FROM fields WHERE farm_id=%d" % fid))
    sql("INSERT INTO crops (field_id,crop_name,status) VALUES (%d,'zz_crop%s','growing')" % (fld, tag))
    crop = int(one("SELECT MAX(id) FROM crops WHERE field_id=%d" % fld))
    sql("INSERT INTO animals (farm_id,tag_number,species) VALUES (%d,'zz_%s','cattle')" % (fid, tag))
    animal = int(one("SELECT MAX(id) FROM animals WHERE farm_id=%d" % fid))
    sql("INSERT INTO inventory_items (farm_id,item_name,category,quantity,unit,reorder_level) VALUES (%d,'zz_item%s','fertilizer',50,'kg',5)" % (fid, tag))
    item = int(one("SELECT MAX(id) FROM inventory_items WHERE farm_id=%d" % fid))
    sql("INSERT INTO finance_transactions (farm_id,type,category,amount,description,date) VALUES (%d,'income','sales',100,'zz_rbac_txn%s',CURDATE())" % (fid, tag))
    txn = int(one("SELECT MAX(id) FROM finance_transactions WHERE farm_id=%d" % fid))
    sql("INSERT INTO employees (farm_id,name,role,wage_rate,wage_type) VALUES (%d,'zz_emp%s','Field',100,'daily')" % (fid, tag))
    emp = int(one("SELECT MAX(id) FROM employees WHERE farm_id=%d" % fid))
    sql("INSERT INTO customers (name,farm_id) VALUES ('zz_cust%s',%d)" % (tag, fid))
    cust = int(one("SELECT MAX(id) FROM customers WHERE farm_id=%d" % fid))
    return dict(farm=fid, field=fld, crop=crop, animal=animal, item=item, txn=txn, emp=emp, cust=cust)

A = mk_farm('ownerA', 'A')
B = mk_farm('ownerB', 'B')
for k in ('manager', 'agro', 'worker', 'acct'):
    sql("INSERT INTO farm_members (farm_id,user_id) VALUES (%d,%d)" % (A['farm'], U[k]['id']))
# worker's own employee record on farm A
sql("UPDATE employees SET user_id=%d WHERE id=%d" % (U['worker']['id'], A['emp']))
sql("INSERT INTO employee_tasks (employee_id,date,description,status) VALUES (%d,CURDATE(),'zz_task','pending')" % A['emp'])
task = int(one("SELECT MAX(id) FROM employee_tasks WHERE employee_id=%d" % A['emp']))

# ── assertions ──────────────────────────────────────────────────────────────
results = []
def check(name, cond, extra=''):
    results.append((name, bool(cond), extra))

def ids(resp, key='id'):
    return [r[key] for r in resp[1].get('data', [])] if isinstance(resp[1].get('data'), list) else []

T = lambda k: U[k]['tok']

# 1. Farm isolation between owners
r = call(T('ownerA'), 'GET', '/farms')
check('ownerA sees own farm only', A['farm'] in ids(r) and B['farm'] not in ids(r), ids(r))
r = call(T('ownerA'), 'GET', '/farms/%d' % B['farm'])
check("ownerA cannot read ownerB's farm (404)", r[0] == 404, r[0])
r = call(T('ownerA'), 'GET', '/crops')
check("ownerA /crops excludes B's crop", B['crop'] not in ids(r) and A['crop'] in ids(r), ids(r))
r = call(T('ownerB'), 'GET', '/crops/%d' % A['crop'])
check("ownerB cannot read A's crop by id (404)", r[0] == 404, r[0])
r = call(T('ownerA'), 'PUT', '/crops/%d' % B['crop'], {'status': 'failed'})
check("ownerA cannot edit B's crop (404)", r[0] == 404, r[0])
r = call(T('ownerA'), 'DELETE', '/crops/%d' % B['crop'])
check("ownerA cannot delete B's crop (404)", r[0] == 404 and one("SELECT COUNT(*) FROM crops WHERE id=%d" % B['crop']) == '1', r[0])
r = call(T('ownerA'), 'POST', '/crops', {'field_id': B['field'], 'crop_name': 'evil'})
check("ownerA cannot plant on B's field (404)", r[0] == 404, r[0])
r = call(T('ownerA'), 'GET', '/finance/transactions')
check("ownerA finance excludes B", B['txn'] not in ids(r) and A['txn'] in ids(r), ids(r))
r = call(T('ownerA'), 'GET', '/finance/transactions/%d' % B['txn'])
check("ownerA cannot read B's transaction (404)", r[0] == 404, r[0])
r = call(T('ownerA'), 'GET', '/customers')
check("ownerA customers excludes B", B['cust'] not in ids(r) and A['cust'] in ids(r), ids(r))
r = call(T('ownerA'), 'GET', '/inventory?farm_id=%d' % B['farm'])
check("?farm_id= cannot pierce scope (inventory)", ids(r) == [], ids(r))
r = call(T('ownerA'), 'POST', '/inventory/%d/stock-movement' % B['item'], {'type': 'stock_out', 'quantity': 1, 'date': '2026-01-01'})
check("ownerA cannot move B's stock (404)", r[0] == 404, r[0])
r = call(T('ownerA'), 'GET', '/dashboard?farm_id=%d' % B['farm'])
check("ownerA dashboard for B's farm denied (403)", r[0] == 403, r[0])

# 2. Role permissions within a farm
r = call(T('manager'), 'GET', '/crops')
check("manager sees farm A crops", A['crop'] in ids(r) and B['crop'] not in ids(r), ids(r))
r = call(T('manager'), 'GET', '/finance/transactions')
check("manager denied finance (403)", r[0] == 403, r[0])
r = call(T('manager'), 'DELETE', '/crops/%d' % A['crop'])
check("manager cannot delete crops (403)", r[0] == 403, r[0])
r = call(T('worker'), 'GET', '/employees')
check("worker denied employee roster (403)", r[0] == 403, r[0])
r = call(T('worker'), 'POST', '/crops', {'field_id': A['field'], 'crop_name': 'x'})
check("worker cannot create crops (403)", r[0] == 403, r[0])
r = call(T('worker'), 'POST', '/inventory/%d/stock-movement' % A['item'], {'type': 'stock_out', 'quantity': 1, 'date': '2026-01-01'})
check("worker can log stock movement on own farm", r[0] in (200, 201), r[0])
r = call(T('worker'), 'GET', '/finance/transactions')
check("worker denied finance (403)", r[0] == 403, r[0])
r = call(T('worker'), 'GET', '/reports/financial')
check("worker denied reports (403)", r[0] == 403, r[0])
r = call(T('worker'), 'GET', '/my/work')
check("worker /my/work returns own task only", r[0] == 200 and [t['id'] for t in r[1]['data']['tasks']] == [task], r[1].get('data', {}).get('tasks'))
r = call(T('worker'), 'PUT', '/employee-tasks/%d' % task, {'status': 'done'})
check("worker can complete own task", r[0] == 200, r[0])
sql("INSERT INTO employee_tasks (employee_id,date,description,status) SELECT %d,CURDATE(),'zz_other','pending'" % B['emp'])
otask = int(one("SELECT MAX(id) FROM employee_tasks WHERE employee_id=%d" % B['emp']))
r = call(T('worker'), 'PUT', '/employee-tasks/%d' % otask, {'status': 'done'})
check("worker cannot touch another farm's task (404)", r[0] == 404, r[0])
sql("INSERT INTO employees (farm_id,name,role) VALUES (%d,'zz_emp2','Field')" % A['farm'])
emp2 = int(one("SELECT MAX(id) FROM employees WHERE farm_id=%d" % A['farm']))
r = call(T('worker'), 'POST', '/employees/%d/attendance' % emp2, {'date': '2026-01-01', 'status': 'present'})
check("worker cannot mark a colleague's attendance (403)", r[0] == 403, r[0])
r = call(T('worker'), 'POST', '/employees/%d/attendance' % A['emp'], {'date': '2026-01-01', 'status': 'present'})
check("worker can mark own attendance", r[0] in (200, 201), r[0])

r = call(T('acct'), 'GET', '/finance/transactions')
check("accountant sees farm A finance only", A['txn'] in ids(r) and B['txn'] not in ids(r), ids(r))
r = call(T('acct'), 'POST', '/crops', {'field_id': A['field'], 'crop_name': 'x'})
check("accountant cannot create crops (403)", r[0] == 403, r[0])
r = call(T('acct'), 'GET', '/reports/financial')
check("accountant can open financial report", r[0] == 200, r[0])
r = call(T('acct'), 'GET', '/reports/labour')
check("accountant denied labour report (403)", r[0] == 403, r[0])
r = call(T('agro'), 'GET', '/finance/transactions')
check("agronomist denied finance (403)", r[0] == 403, r[0])
r = call(T('agro'), 'GET', '/employees')
check("agronomist denied labour (403)", r[0] == 403, r[0])
r = call(T('agro'), 'POST', '/crops', {'field_id': A['field'], 'crop_name': 'agro-crop'})
check("agronomist can create crops", r[0] == 201, r[0])
r = call(T('agro'), 'GET', '/customers')
check("agronomist denied customers (403)", r[0] == 403, r[0])

r = call(T('stranger'), 'GET', '/farms')
check("unassigned staff sees no farms", ids(r) == [], ids(r))
r = call(T('stranger'), 'GET', '/crops')
check("unassigned staff sees no crops", ids(r) == [], ids(r))
r = call(T('stranger'), 'GET', '/dashboard')
check("unassigned staff dashboard: has_farms false, no finance", r[0] == 200 and r[1]['data']['has_farms'] is False and 'finance' not in r[1]['data'], r[0])

# 3. Dashboards are role-shaped
d = lambda k: call(T(k), 'GET', '/dashboard')[1]['data']
check("worker dashboard has no finance / workforce / sales", all(x not in d('worker') for x in ('finance', 'total_employees', 'market_prices')))
check("accountant dashboard has finance", 'finance' in d('acct'))
check("manager dashboard has workforce but no finance", 'total_employees' in d('manager') and 'finance' not in d('manager'))
check("ownerA dashboard has finance and only A's numbers", 'finance' in d('ownerA') and d('ownerA')['finance']['income'] == 100.0, d('ownerA').get('finance'))
check("worker dashboard shows own tasks", len(d('worker')['my_tasks']) >= 1)
check("non-admin has no global activity feed (agro)", 'recent_activity' not in d('agro'))

# 4. Team management
r = call(T('ownerB'), 'POST', '/farms/%d/members' % A['farm'], {'email': 'zz_rbac_stranger@t.local'})
check("ownerB cannot manage farm A's team (404)", r[0] == 404, r[0])
r = call(T('manager'), 'POST', '/farms/%d/members' % A['farm'], {'email': 'zz_rbac_stranger@t.local'})
check("manager cannot manage team (403)", r[0] == 403, r[0])
r = call(T('ownerA'), 'POST', '/farms/%d/members' % A['farm'], {'email': 'zz_rbac_stranger@t.local'})
check("ownerA can add staff by email", r[0] == 201, r[0])
r = call(T('stranger'), 'GET', '/crops')
check("newly added staff sees farm A immediately", A['crop'] in ids(r), ids(r))
r = call(T('ownerA'), 'DELETE', '/farms/%d/members/%d' % (A['farm'], U['stranger']['id']))
r = call(T('stranger'), 'GET', '/crops')
check("removed staff loses access", ids(r) == [], ids(r))
r = call(T('ownerA'), 'POST', '/farms/%d/members' % A['farm'], {'email': 'zz_rbac_ownerB@t.local'})
check("cannot add an owner account as staff (404)", r[0] == 404, r[0])

# 5. Notifications and reports scoped
sql("UPDATE inventory_items SET quantity=1 WHERE id=%d" % B['item'])
r = call(T('ownerA'), 'GET', '/notifications')
msgs = ' '.join(n['message'] for n in r[1]['data']['notifications'])
check("ownerA notifications don't mention farm B item", 'zz_itemB' not in msgs, msgs[:120])
r = call(T('ownerB'), 'GET', '/notifications')
msgs = ' '.join(n['message'] for n in r[1]['data']['notifications'])
check("ownerB is alerted about their own low stock", 'zz_itemB' in msgs, msgs[:120])
r = call(T('ownerA'), 'GET', '/reports/crop-production')
check("report scoped call succeeds", r[0] == 200, r[0])
r = call(T('ownerA'), 'GET', '/reports/inventory?farm_id=%d' % B['farm'])
check("report for another farm denied (403)", r[0] == 403, r[0])
r = call(T('ownerA'), 'GET', '/inventory/low-stock')
check("low-stock list excludes farm B", all(i['farm_id'] != B['farm'] for i in r[1]['data']), '')

# 6. Auth / user management safety
r = call(T('ownerA'), 'GET', '/users')
check("owner cannot list users (403)", r[0] == 403, r[0])
r = call(T('ownerA'), 'POST', '/auth/register', {'name': 'x', 'email': 'zz_rbac_evil@t.local', 'password': 'abcdefg1', 'role': 'admin'})
check("owner cannot mint admin via /auth/register (403)", r[0] == 403, r[0])
r = call(T('ownerA'), 'GET', '/auth/permissions')
p = r[1]['data']
check("permissions endpoint: owner can manage finance, cannot manage users", p['permissions']['finance_transactions']['create'] and not p['permissions']['users']['list'], '')
r = call(T('worker'), 'GET', '/auth/permissions')
p = r[1]['data']
check("permissions endpoint: worker view flags", (not p['permissions']['finance_transactions']['view']) and p['permissions']['inventory']['stock_movement'] and not p['permissions']['crops']['create'], '')
r = call(admin_tok, 'GET', '/farms')
check("admin sees all farms", A['farm'] in ids(r) and B['farm'] in ids(r), ids(r))
r = call(None, 'GET', '/crops')
check("anonymous denied (401)", r[0] == 401, r[0])
r = call(admin_tok, 'PUT', '/users/1', {'active': 0})
check("admin cannot deactivate self (400)", r[0] == 400, r[0])

# 7. Labour tasks / payroll / backup / per-report roles
r = call(T('worker'), 'GET', '/employee-tasks')
check("worker denied task roster (403)", r[0] == 403, r[0])
r = call(T('worker'), 'GET', '/labour/payroll')
check("worker denied payroll (403)", r[0] == 403, r[0])
r = call(T('manager'), 'GET', '/employee-tasks')
check("manager sees farm A tasks only", r[0] == 200 and all(t['farm_id'] == A['farm'] for t in r[1]['data']) and len(r[1]['data']) >= 1, r[0])
r = call(T('manager'), 'GET', '/labour/payroll?month=2026-09')
check("manager payroll excludes farm B staff", r[0] == 200 and all(x['farm_id'] == A['farm'] for x in r[1]['data']['rows']) and r[1]['data']['rows'], r[0])
r = call(T('ownerA'), 'GET', '/labour/payroll?farm_id=%d' % B['farm'])
check("owner payroll for another farm denied (403)", r[0] == 403, r[0])
r = call(T('ownerA'), 'POST', '/labour/payroll/post', {'month': '2026-09', 'farm_id': B['farm']})
check("owner cannot post payroll to another farm (403)", r[0] == 403, r[0])
r = call(T('manager'), 'POST', '/labour/payroll/post', {'month': '2026-09', 'farm_id': A['farm']})
check("manager cannot post payroll (403)", r[0] == 403, r[0])
r = call(T('acct'), 'GET', '/labour/payroll?month=2026-09')
check("accountant can view payroll", r[0] == 200, r[0])
for k in ('worker', 'manager', 'ownerA', 'acct', 'agro'):
    r = call(T(k), 'GET', '/admin/backup')
    check("%s cannot download backup (403)" % k, r[0] == 403, r[0])
def raw(tok, path):
    req = urllib.request.Request(API + path, headers={'Authorization': 'Bearer ' + tok})
    with urllib.request.urlopen(req) as resp:
        return resp.status, resp.read()[:60]
st, head = raw(admin_tok, '/admin/backup')
check("admin can download backup", st == 200 and head.startswith(b'-- FFMS'), head)
allowed = {'manager': {'crop-production', 'livestock', 'inventory', 'labour', 'equipment', 'sales', 'irrigation', 'pest-disease'},
           'agro': {'crop-production', 'livestock', 'irrigation', 'pest-disease'},
           'acct': {'financial', 'inventory', 'sales', 'profitability'},
           'worker': set()}
every = ['crop-production', 'livestock', 'financial', 'inventory', 'labour', 'equipment', 'sales', 'irrigation', 'pest-disease', 'profitability']
for k, ok in allowed.items():
    got = {t: call(T(k), 'GET', '/reports/' + t)[0] for t in every}
    wrong = [t for t in every if (got[t] == 200) != (t in ok)]
    check("%s report access matches matrix" % k, not wrong, wrong)
r = call(T('ownerA'), 'GET', '/reports/profitability')
check("profitability report scoped to owner's farm", r[0] == 200 and all(c['crop_name'] != 'zz_cropB' for c in r[1]['data']['data']['crops']), r[0])
r = call(T('ownerA'), 'GET', '/finance/summary')
check("finance summary has unit economics for owner", r[0] == 200 and 'cost_per_hectare' in r[1]['data'] and r[1]['data']['hectares'] == 10.0, r[1].get('data', {}).get('hectares'))
r = call(admin_tok, 'GET', '/audit-logs?action=RBAC_DENIED')
check("audit log records RBAC denials with details", r[0] == 200 and any('denied' in (x.get('details') or '').lower() for x in r[1]['data']), r[0])

# 8. Advisor & weather: scoped and role-aware like everything else
r = call(T('ownerA'), 'GET', '/advisor')
check("advisor: owner gets advice for own farm only", r[0] == 200 and [f['id'] for f in r[1]['data']['farms']] == [A['farm']], r[0])
check("advisor: every recommendation belongs to the owner's farm", all(x['farm_id'] == A['farm'] for x in r[1]['data']['recommendations']), '')
r = call(T('ownerA'), 'GET', '/advisor?farm_id=%d' % B['farm'])
check("advisor: another farm's advice denied (403)", r[0] == 403, r[0])
r = call(T('worker'), 'GET', '/advisor')
cats = {x['category'] for x in r[1]['data']['recommendations']} if r[0] == 200 else {'?'}
check("advisor: worker never receives stock/harvest/disease advice", r[0] == 200 and not (cats & {'stock', 'harvest', 'disease'}), cats)
r = call(T('stranger'), 'GET', '/advisor')
check("advisor: unassigned staff get no advice", r[0] == 200 and r[1]['data']['recommendations'] == [] and r[1]['data']['farms'] == [], r[0])
r = call(None, 'GET', '/advisor')
check("advisor: anonymous denied (401)", r[0] == 401, r[0])
r = call(T('ownerA'), 'POST', '/advisor/feedback', {'rec_id': 'x:1', 'rule': 'x', 'helpful': 1, 'farm_id': A['farm']})
check("advisor: feedback on own farm accepted", r[0] == 201, r[0])
r = call(T('ownerA'), 'POST', '/advisor/feedback', {'rec_id': 'x:1', 'rule': 'x', 'helpful': 1, 'farm_id': B['farm']})
check("advisor: feedback naming another farm denied (403)", r[0] == 403, r[0])
r = call(T('worker'), 'GET', '/weather/outlook')
check("weather outlook: worker sees own farm, no coordinates handled gracefully", r[0] == 200 and r[1]['data']['farm']['id'] == A['farm'] and r[1]['data']['available'] is False, r[0])
r = call(T('ownerA'), 'GET', '/weather/outlook?farm_id=%d' % B['farm'])
check("weather outlook: another farm denied (403)", r[0] == 403, r[0])
sql("DELETE FROM advisor_feedback WHERE rec_id = 'x:1'")

# ── report ─────────────────────────────────────────────────────────────────
bad = [x for x in results if not x[1]]
for n, ok, extra in results:
    print(('PASS ' if ok else 'FAIL ') + n + ('' if ok else '   -> ' + str(extra)))
print('\n%d/%d passed' % (len(results) - len(bad), len(results)))
cleanup()
sys.exit(1 if bad else 0)
