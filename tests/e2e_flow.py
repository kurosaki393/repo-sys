import re, sys, urllib.request, urllib.parse, http.cookiejar, json, io, uuid
import os
BASE = os.environ.get('BASE', 'http://127.0.0.1:8080')
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k): return None
class S:
    def __init__(self):
        self.cj = http.cookiejar.CookieJar()
        self.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.cj), NoRedirect)
        self.token = None
    def req(self, method, path, data=None, files=None):
        url = BASE + path
        headers = {}
        body = None
        if files is not None:
            b = uuid.uuid4().hex
            parts = []
            for k, v in (data or {}).items():
                for vv in (v if isinstance(v, list) else [v]):
                    parts.append(f'--{b}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{vv}\r\n'.encode())
            for k, (fn, content, ct) in files.items():
                parts.append(f'--{b}\r\nContent-Disposition: form-data; name="{k}"; filename="{fn}"\r\nContent-Type: {ct}\r\n\r\n'.encode() + content + b'\r\n')
            parts.append(f'--{b}--\r\n'.encode())
            body = b''.join(parts); headers['Content-Type'] = 'multipart/form-data; boundary=' + b
        elif data is not None:
            body = urllib.parse.urlencode(data, doseq=True).encode()
            headers['Content-Type'] = 'application/x-www-form-urlencoded'
        r = urllib.request.Request(url, data=body, method=method, headers=headers)
        try:
            resp = self.op.open(r); code = resp.status; loc = resp.headers.get('Location'); text = resp.read().decode(errors='replace')
        except urllib.error.HTTPError as e:
            code = e.code; loc = e.headers.get('Location'); text = e.read().decode(errors='replace')
        m = re.search(r'name="csrf_name" value="([^"]+)"><input type="hidden" name="csrf_value" value="([^"]+)"', text)
        if m: self.token = {'csrf_name': m.group(1), 'csrf_value': m.group(2)}
        return code, loc, text
    def get(self, p): return self.req('GET', p)
    def post(self, p, data=None, files=None):
        d = dict(self.token or {}); d.update(data or {})
        return self.req('POST', p, d, files)
    def login(self, u, pw='Pass@1234'):
        self.get('/login'); c, loc, t = self.post('/login', {'username': u, 'password': pw}); return c, loc, t

def check(cond, msg):
    print(('OK   ' if cond else 'FAIL ') + msg)
    if not cond: check.fails += 1
check.fails = 0
def flash(t):
    m = re.findall(r'alert alert-(\w+)[^>]*>([^<]*)', t); return m

# 1) wrong password
s = S(); c, loc, t = s.login('tech1', 'wrong')
check(c == 401 and 'غير صحيحة' in t, 'wrong password rejected')
# 2) employee creates draft
tech = S(); c, loc, t = tech.login('tech1'); check(c == 302 and loc.endswith('/'), 'tech1 login')
c, loc, t = tech.get('/'); check(c == 200 and 'تقاريري' in t, 'dashboard renders')
c, loc, t = tech.get('/reports/new?type=maintenance'); check(c == 200 and 'نوع العطل' in t, 'new report form')
u = re.search(r'name="uuid" value="([^"]+)"', t).group(1)
dept = re.search(r'name="beneficiary_department_id".*?<option value="(\d+)"', t, re.S).group(1)
form = {'uuid': u, 'report_type': 'maintenance', 'beneficiary_department_id': dept, 'city_id': '1',
        'description': 'انقطاع الشبكة في مبنى الاتصالات', 'tickets': 'INC-1001، INC-1002',
        'fault_type_id': 'other', 'fault_type_other': 'سويتش محترق', 'visit_result_id': '1',
        'arrived_at': '2026-12-12T09:00', 'finished_at': '2026-12-12T11:30', 'beneficiary_rep_name': 'خالد', 'beneficiary_rep_rank': 'ملازم',
        'p_name[]': ['رقيب فني (تجريبي)', 'فني متعاون', 'جندي'], 'p_category[]': ['military', 'technician', 'military'], 'p_rank[]': ['رقيب', '', '']}
c, loc, t = tech.post('/reports', form)
check(c == 422 and 'رتبة العسكري' in t and 'فني متعاون' in t, 'military without rank rejected, input kept')
form['p_rank[]'] = ['رقيب', '', 'جندي أول']
c, loc, t = tech.post('/reports', form); check(c == 302 and '/edit' in loc, 'draft saved')
rid = re.search(r'/reports/(\d+)/edit', loc).group(1)
c2, loc2, t2 = tech.post('/reports', form); check(c2 == 302 and f'/reports/{rid}/' in loc2, 'double submit returns same report (uuid)')
c, loc, t = tech.get(f'/reports/{rid}/edit'); check('حُفظت المسودة' in t and 'INC-1001' in t, 'edit form shows tickets + flash')
version = re.search(r'name="version" value="(\d+)"', t).group(1)
# 3) photo upload (make a real JPEG via PHP GD)
import subprocess
jpg = subprocess.run(['php', '-r', '$i=imagecreatetruecolor(3000,2000);imagefill($i,0,0,imagecolorallocate($i,200,50,50));ob_start();imagejpeg($i);echo ob_get_clean();'], capture_output=True).stdout
c, loc, t = tech.post(f'/reports/{rid}/photos', {'caption': 'السويتش'}, files={'photos[]': ('a.jpg', jpg, 'image/jpeg')})
c, loc, t = tech.get(f'/reports/{rid}/edit'); check('رُفعت الصورة' in t, 'photo uploaded')
pid = re.search(r'/photos/(\d+)"', t).group(1)
c, loc, t = tech.post(f'/reports/{rid}/photos', {}, files={'photos[]': ('x.jpg', b'not an image <?php', 'image/jpeg')})
c, loc, t = tech.get(f'/reports/{rid}/edit'); check('ليس صورة' in t, 'fake image rejected')
version = re.search(r'name="version" value="(\d+)"', t).group(1)
# stale version conflict
f2 = dict(form); f2['version'] = str(int(version) - 1)
c, loc, t = tech.post(f'/reports/{rid}', f2); check(c == 422 and 'تغيّر' in t, 'stale version rejected')
# 4) submit
c, loc, t = tech.get(f'/reports/{rid}/submit'); check('أقرّ أنا' in t, 'confirm page')
c, loc, t = tech.post(f'/reports/{rid}/submit', {}); c, loc, t = tech.get(loc.replace(BASE, '')) if loc else (c, loc, t)
c, loc, t = tech.post(f'/reports/{rid}/submit', {'confirm': '1'}); check(c == 302 and loc.endswith(f'/reports/{rid}'), 'submitted')
c, loc, t = tech.get(f'/reports/{rid}'); check('2026-0001' in t and 'عند مدير الشعبة' in t, 'has number and status')
c, loc, t = tech.post(f'/reports/{rid}', dict(form, version='99')); check(c == 422, 'cannot edit after submit')
# other employee cannot view
eng = S(); eng.login('eng1'); c, loc, t = eng.get(f'/reports/{rid}'); check(c == 403, 'other employee forbidden')
c, loc, t = eng.get('/review'); check(c == 403, 'employee cannot open review')
# 5) dept manager cannot approve before section
dm = S(); dm.login('dept'); c, loc, t = dm.get(f'/reports/{rid}'); check(c == 200 and 'اعتماد نهائي' not in t, 'dept sees report, no approve button yet')
c, loc, t = dm.post(f'/review/{rid}/approve'); c, loc, t = dm.get(f'/reports/{rid}'); check('ليست لديك صلاحية' in t, 'dept approve blocked before section')
# 6) section manager returns to employee, employee fixes and resubmits
sm = S(); sm.login('sec1'); c, loc, t = sm.get('/review'); check('2026-0001' in t, 'section inbox lists report')
c, loc, t = sm.post(f'/review/{rid}/return', {'note': ''}); c, loc, t = sm.get(f'/reports/{rid}'); check('اكتب السبب' in t, 'return requires note')
c, loc, t = sm.post(f'/review/{rid}/return', {'note': 'أضف رقم السويتش التسلسلي'})
c, loc, t = tech.get(f'/reports/{rid}/edit'); check('أضف رقم السويتش' in t, 'employee sees return note')
version = re.search(r'name="version" value="(\d+)"', t).group(1)
c, loc, t = tech.post(f'/reports/{rid}', dict(form, version=version, action_taken='استبدال السويتش SN-778')); check(c == 302, 'employee edits returned report')
c, loc, t = tech.post(f'/reports/{rid}/submit', {'confirm': '1'}); check(c == 302, 'resubmitted')
c, loc, t = tech.get(f'/reports/{rid}'); check('2026-0001' in t, 'number kept after resubmit')
# 7) section approve, batch send manually
c, loc, t = sm.post(f'/review/{rid}/section-approve'); check(c == 302, 'section approved')
c, loc, t = sm.get('/review'); check('ينتظر الإرسال' in t, 'pending batch shown')
unit = re.search(r'/review/batches/send/(\d+)', t).group(1)
c, loc, t = sm.post(f'/review/batches/send/{unit}'); c, loc, t = sm.get('/review'); check('أُرسلت الدفعة' in t, 'batch sent manually')
# 8) dept returns to section
c, loc, t = dm.get('/review'); bid = re.search(r"/review/batches/(\d+)'", t).group(1); check(True, f'dept sees batch {bid}')
c, loc, t = dm.get(f'/review/batches/{bid}'); check('2026-0001' in t and 'اعتماد الكل' in t, 'batch page')
c, loc, t = dm.post(f'/review/{rid}/return-to-section', {'note': 'الصورة غير واضحة'}); check(c == 302 and f'/review/batches/{bid}' in loc, 'returned to section')
c, loc, t = sm.get('/review'); check('الصورة غير واضحة' in t, 'section manager sees dept note')
c, loc, t = tech.get(f'/reports/{rid}'); check('أعادته الإدارة للشعبة' in t, 'employee sees status at section')
# section manager re-approves -> next batch -> dept approve all
c, loc, t = sm.post(f'/review/{rid}/section-approve'); c, loc, t = sm.post(f'/review/batches/send/{unit}')
c, loc, t = dm.get('/review'); bid2 = re.search(r"/review/batches/(\d+)'", t).group(1); check(bid2 != bid, 'second batch')
c, loc, t = dm.post(f'/review/batches/{bid2}/approve-all'); c, loc, t = dm.get(f'/review/batches/{bid2}'); check('اعتُمد 1 تقرير' in t, 'approve all')
c, loc, t = tech.get(f'/reports/{rid}'); check('معتمد نهائياً' in t and 'سليم' in t and 'الاعتماد النهائي' in t, 'approved + integrity ok')
# 9) tamper directly in DB -> verify shows warning (bypass trigger impossible for app user; simulate by editing child row)
# 10) admin reopen
ad = S(); ad.login('admin', 'Admin@1234')
c, loc, t = ad.post(f'/admin/reports/{rid}/reopen', {'note': ''}); c, loc, t = ad.get(f'/reports/{rid}'); check('اكتب السبب' in t, 'reopen needs reason')
c, loc, t = ad.post(f'/admin/reports/{rid}/reopen', {'note': 'خطأ في نوع العطل'}); c, loc, t = ad.get(f'/reports/{rid}'); check('أُعيد فتح' in t and 'مُعاد للتعديل' in t, 'reopened')
c, loc, t = tech.get(f'/reports/{rid}/edit'); check('خطأ في نوع العطل' in t, 'employee can edit reopened')
# 11) inventory + site visit types
c, loc, t = tech.get('/reports/new?type=inventory'); u2 = re.search(r'name="uuid" value="([^"]+)"', t).group(1)
inv = {'uuid': u2, 'report_type': 'inventory', 'beneficiary_department_id': dept, 'city_id': '1', 'description': 'حصر أجهزة',
       'arrived_at': '2026-12-12T08:00', 'finished_at': '2026-12-12T09:00', 'p_name[]': ['مهندس'], 'p_category[]': ['engineer'], 'p_rank[]': [''],
       'i_name[]': ['طابعة', 'حاسب'], 'i_model[]': ['HP', 'Dell'], 'i_serial[]': ['S1', 'S2'], 'i_asset[]': ['', ''], 'i_qty[]': ['2', '5'],
       'i_condition[]': ['working', 'faulty'], 'i_notes[]': ['', ''], 'fault_type_id': '1'}
c, loc, t = tech.post('/reports', inv); rid2 = re.search(r'/reports/(\d+)/edit', loc).group(1)
c, loc, t = tech.post(f'/reports/{rid2}/submit', {'confirm': '1'}); c, loc, t = tech.get(f'/reports/{rid2}')
check('2026-0002' in t and 'Dell' in t, 'inventory submitted with items (fault ignored)')
# 12) admin pages
for p in ['/admin/users', '/admin/users/new', '/admin/lookups/org_units', '/admin/lookups/cities', '/admin/settings', '/admin/tickets/import', '/admin/audit', '/']:
    c, loc, t = ad.get(p); check(c == 200, 'admin page ' + p)
c, loc, t = ad.post('/admin/lookups/fault_types', {'name': 'تكييف الخوادم', 'sort_order': '9', 'is_active': '1'}); check(c == 302, 'lookup added')
c, loc, t = ad.post('/admin/settings', {'batch_frequency': 'monthly', 'batch_weekday': 'thu', 'batch_time': '14:00'}); c, loc, t = ad.get('/admin/settings'); check('حُفظت' in t, 'settings saved')
c, loc, t = ad.post('/admin/tickets/import', {}, files={'file': ('t.csv', '﻿رقم,موضوع\nINC-2001,طابعة\nINC-1001,مكرر\n'.encode(), 'text/csv')})
c, loc, t = ad.get('/admin/tickets/import'); check('أُضيف 1' in t, 'csv import')
c, loc, t = ad.post('/admin/users', {'full_name': 'موظف جديد', 'username': 'new1', 'password': 'Abc12345', 'org_unit_id': unit, 'is_active': '1'})
check(c == 302 and loc.endswith('/admin/users'), 'user created')
n = S(); c, loc, t = n.login('new1', 'Abc12345'); c, loc, t = n.get('/'); check(c == 302 and loc.endswith('/password'), 'new user forced to change password')
c, loc, t = tech.get('/tickets/search?q=INC'); check('INC-1001' in t, 'ticket search json')
c, loc, t = S().req('POST', '/login', {'username': 'tech1', 'password': 'Pass@1234'}); check(c == 400 and 'انتهت صلاحية' in t, 'csrf enforced')
c, loc, t = tech.get(f'/photos/{pid}'); check(c == 200, 'photo served to owner')
c, loc, t = eng.get(f'/photos/{pid}'); check(c != 200, 'photo blocked for others')
print('FAILS:', check.fails)
