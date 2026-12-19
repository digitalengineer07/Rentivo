"""Exercise real handlers on the clone-only local test server; never production."""
import hashlib, hmac, os, time, subprocess
import base64, http.cookiejar, json, re, secrets, urllib.request, urllib.parse, urllib.error
from pathlib import Path

BASE = 'http://127.0.0.1:' + str(int(os.getenv('RMS_HTTP_TEST_PORT','8091'))) + '/'
fixture_path=Path(os.getenv('RMS_HTTP_FIXTURE_FILE') or Path(__file__).resolve().parents[1]/'.rollout-backups/http-fixture.json')
fixture=json.loads(fixture_path.read_text())
checks = 0
def client():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def request(opener, path, data=None, token=None, as_json=False):
    headers = {}
    if token: headers['Authorization'] = 'Bearer ' + token
    if data is not None:
        if as_json:
            headers['Content-Type'] = 'application/json'
            data = json.dumps(data).encode()
        else: data = urllib.parse.urlencode(data).encode()
    try:
        response = opener.open(urllib.request.Request(BASE + path, data=data, headers=headers), timeout=30)
        return response.status, response.read().decode('utf-8', errors='replace')
    except urllib.error.HTTPError as e: return e.code, e.read().decode('utf-8', errors='replace')
def check(ok, label):
    global checks
    checks += 1
    if not ok: raise AssertionError(label)
def hidden(html, name):
    match = re.search(r'name="'+name+r'"[^>]*value="([^"]*)"', html)
    if not match: raise AssertionError('Missing form field '+name)
    return match.group(1)
def login(opener, path, username):
    _, html = request(opener, path)
    status, html = request(opener, path, {'username':username,'password':fixture['password'],'csrf':hidden(html,'csrf')})
    check(status==200 and 'Invalid admin' not in html and 'Fatal error' not in html, 'Web login '+path)
    return html

import struct, zlib
def fixture_png(width,height):
    def chunk(kind, data):
        return struct.pack('>I',len(data))+kind+data+struct.pack('>I',zlib.crc32(kind+data))
    pixels=(b'\0'+b'\x10\x20\x30'*width)*height
    return (b'\x89PNG\r\n\x1a\n'+chunk(b'IHDR',struct.pack('>IIBBBBB',width,height,8,2,0,0,0))
            +chunk(b'IDAT',zlib.compress(pixels))+chunk(b'IEND',b''))

def create_bill_with_photo(opener,fields):
    boundary=secrets.token_hex(16)
    body=b''.join((f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n').encode()
                  for key,value in fields.items())
    body+=(f'--{boundary}\r\nContent-Disposition: form-data; name="meter_crop"; filename="fixture.png"\r\n'
           'Content-Type: image/png\r\n\r\n').encode()+fixture_png(600,60)+f'\r\n--{boundary}--\r\n'.encode()
    req=urllib.request.Request(BASE+'admin/save-bill.php',data=body,
                               headers={'Content-Type':'multipart/form-data; boundary='+boundary})
    with opener.open(req) as response:
        return response.status,response.read().decode()

admin = client(); login(admin, 'admin/login.php', fixture['admin'])
for path in ['admin/dashboard.php','admin/manage-payments.php','admin/master-ledger.php','admin/reports.php','admin/monthly-report.php','admin/bill-generator.php','admin/electricity-list.php']:
    status, html=request(admin,path)
    check(status==200 and not re.search(r'(Fatal error|Parse error|Warning(?:</b>)?:|Deprecated(?:</b>)?:)',html), 'Admin page '+path)
for endpoint in ['kpi','revenue_chart','distribution_donut','receivables_aging','resident_performance','electricity_insights','electricity_bar','top_defaulters','anomalies','expense_donut','recent_activity','ai_insights']:
    status, body=request(admin,'admin/api_reports_saas.php?endpoint='+endpoint+'&range=all_time')
    result=json.loads(body)
    check(status==200 and not (isinstance(result,dict) and 'error' in result), 'Report '+endpoint)
for endpoint in ['summary','timeseries','aging','delinquent','revenue_split','usage_bar','months']:
    status, body=request(admin,'admin/api_reports.php?endpoint='+endpoint)
    result=json.loads(body)
    check(status==200 and not (isinstance(result,dict) and 'error' in result), 'Shared report '+endpoint)

_, html=request(admin,'admin/bill-generator.php'); csrf=hidden(html,'csrf') if 'name="csrf"' in html else re.search(r"fd.append\('csrf',\s*'([^']+)'",html).group(1)
bills={}
for mode, resident in fixture['residents'].items():
    payload={'csrf':csrf,'user_id':resident['id'],'bill_month':'2026-01','bill_date':'2026-02-03','previous_reading':'0','current_reading':'100','rate_per_unit':'8','rent_amount':'10000','maintenance':'500','dues':'0','extra_charges':'0'}
    status, body=create_bill_with_photo(admin,payload) if mode=='advance' else request(admin,'admin/save-bill.php',payload)
    result=json.loads(body)
    check(result.get('success') is True and float(result['total_amount'])==11300, 'Create '+mode+' monthly invoice: '+body)
    bills[mode]=result['bill_id']
    status, body=request(admin,'admin/save-bill.php',payload)
    check(json.loads(body).get('success') is False, 'Duplicate monthly invoice rejected')
    renter=client(); login(renter,'login.php',resident['username'])
    for path in ['renter/dashboard.php','renter/my-bills.php','renter/my-payments.php','renter/electricity-record.php']:
        status,html=request(renter,path)
        check(status==200 and not re.search(r'(Fatal error|Parse error|Warning(?:</b>)?:|Deprecated(?:</b>)?:)',html), 'Resident page '+path)

_, html=request(admin,'admin/electricity-list.php')
thumb=re.search(r'<img src="\.\./(view_document\.php\?t=[\w.-]+)" onerror=',html)[1]
with admin.open(BASE+thumb) as response:
    check(struct.unpack('>II',response.read()[16:24])==(300,30),'Meter thumbnail preserves proportions in private storage')
payment={'csrf':hidden(html,'csrf'),'payment_request_id':hidden(html,'payment_request_id'),'type':'electricity','id':bills['arrears'],'paid_amount':'500.01','payment_mode':'Cash','ajax':'1'}
status,body=request(admin,'admin/mark-paid.php',payment)
check(status==200 and json.loads(body).get('success') is True,'AJAX partial payment returns JSON')
for page in ('all-pending-dues.php','manage-reminders.php'):
    status,html=request(admin,'admin/'+page)
    check(status==200 and '10,799.99' in html,'Reminder flow displays exact partial balance on '+page)
status,body=request(admin,'admin/mark-paid.php',payment)
check(status==200 and 'already recorded' in json.loads(body)['message'],'Double submission does not duplicate cash receipt')

# Security coverage uses the two real renter sessions and the bills generated above.
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None

anonymous = urllib.request.build_opener(NoRedirect())
target = fixture['residents']['arrears']
source = fixture['residents']['advance']
status, body = request(anonymous, 'onboarding-guide.php?id=' + str(target['id']))
check(status in (401, 403) and target['username'] not in body, 'Anonymous onboarding does not disclose resident data')
security_jar = http.cookiejar.CookieJar()
web_resident = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(security_jar))
login(web_resident, 'login.php', source['username'])
security_client = urllib.request.build_opener(NoRedirect(), urllib.request.HTTPCookieProcessor(security_jar))
for path in ('admin/save-bill.php', 'admin/payment-verifications.php', 'admin/add-renter.php'):
    status, _ = request(security_client, path, {'csrf':csrf})
    check(status in (302, 303, 401, 403), 'Renter cookie denied on ' + path)
status, _ = request(security_client, 'renter/invoice.php?id=' + str(bills['arrears']))
check(status == 404, 'Other renter invoice denied')
status, _ = request(security_client, 'renter/receipt.php?month=January+2026&bill_id=' + str(bills['arrears']))
check(status == 404, 'Other renter receipt denied')
status, _ = request(security_client, 'renter/profile.php?user_id=' + str(target['id']))
check(status == 404, 'Other renter profile denied')
status, _ = request(security_client, 'onboarding-guide.php?id=' + str(target['id']))
check(status == 404, 'Other renter onboarding denied')
download = 'view_document.php?folder=profiles&file=' + fixture['security']['profile']
check(request(security_client, download)[0] == 403, 'Unsigned document requests are denied')
owner_client = client()
login(owner_client, 'login.php', target['username'])
_, dashboard = request(owner_client,'renter/dashboard.php')
signed = re.search(r'view_document\.php\?t=[A-Za-z0-9_.-]+',dashboard)[0]
expected_image = (Path(__file__).resolve().parents[1]/'website/uploads/profiles'/fixture['security']['profile']).read_bytes()
with owner_client.open(BASE + signed) as response:
    check(response.status == 200 and response.read() == expected_image, 'Owner receives exact migrated file bytes')
    check(response.headers['Content-Disposition'].startswith('inline;') and response.headers['X-Frame-Options']=='DENY'
          and response.headers['X-Content-Type-Options']=='nosniff' and 'private, no-store' in response.headers['Cache-Control'],
          'Private image response headers')
for viewer in (anonymous,security_client,admin):
    status, body = request(viewer,signed)
    check(status == 403 and not body, 'Signed link is restricted to its authenticated viewer')
direct_download = 'uploads/profiles/' + fixture['security']['profile']
for viewer in (owner_client,security_client):
    check(request(viewer,direct_download)[0]==403,'Direct legacy image denied')
grant_body,signature = signed.split('=')[1].split('.')
claims=json.loads(base64.urlsafe_b64decode(grant_body+'=='))
check(0 <= claims['exp']-int(time.time()) <= 60, 'Document grant lifetime at most sixty seconds')
def fixture_grant(**changes):
    def b64(raw): return base64.urlsafe_b64encode(raw).decode().rstrip('=')
    encoded=b64(json.dumps({**claims,**changes}).encode())
    secret=os.getenv('RMS_DOC_SIGNING_SECRET') or os.environ['RMS_PAYMENT_SECRET']
    return 'view_document.php?t='+encoded+'.'+b64(hmac.digest(secret.encode(),encoded.encode(),'sha256'))
for invalid in (fixture_grant(exp=int(time.time())-1),fixture_grant(path='../outside'),
                signed[:-1]+('A' if signed[-1]!='A' else 'B')):
    status, body=request(owner_client,invalid)
    check(status==403 and not body,'Invalid document grant rejected without bytes')
public_root=Path(__file__).resolve().parents[1]/'website'
guard=subprocess.run([os.getenv('PHP_BINARY',r'C:\xampp\php\php.exe' if os.name=='nt' else 'php'),'-r',
    "require 'website/backend/includes/SecureDocumentAccess.php'; try { SecureDocumentAccess::getStorageRoot(); } catch (RuntimeException $e) { exit(0); } exit(1);"],
    cwd=public_root.parent,env={**os.environ,'RMS_UPLOAD_DIR':str(public_root)})
check(guard.returncode==0,'Reject storage inside public website')
_, profile_html = request(web_resident, 'renter/profile.php')
resident_csrf = hidden(profile_html, 'csrf')
for path in ('dashboard.php', 'my-bills.php', 'my-payments.php', 'payment-history.php'):
    form = {'dismiss_rejection':'1', 'dismiss_id':fixture['security']['dismiss_id']}
    check(request(security_client, 'renter/' + path, form)[0] == 403, 'Missing dismissal CSRF denied on ' + path)
    check(request(security_client, 'renter/' + path, {**form, 'csrf':resident_csrf})[0] == 404, 'Other renter dismissal denied on ' + path)
opener=client()
status,body=request(opener,'api/auth/login.php',{'username':fixture['admin'],'password':fixture['password'],'role':'admin'},as_json=True)
token=json.loads(body)['token']; check(status==200 and len(token)==64,'Opaque API token issued')
for path in ['api/admin/dashboard_stats.php','api/admin/get_all_pending.php','api/admin/get_all_electricity.php','api/admin/get_renters_for_billing.php','api/logs/visitor_logs.php']:
    status,body=request(opener,path,token=token); result=json.loads(body)
    check(status==200 and 'error' not in result, 'Authenticated API '+path)
for role in ['admin','resident']:
    forged=base64.b64encode(json.dumps({'id':1,'role':role}).encode()).decode()
    path='api/'+role+'/dashboard_stats.php'
    check(request(opener,path,token=forged)[0]==401,'Forged identity rejected '+role)
    check(request(opener,path)[0]==401,'Anonymous request rejected '+role)
resident=fixture['residents']['arrears']
status,body=request(opener,'api/auth/login.php',{'username':resident['username'],'password':fixture['password'],'role':'resident'},as_json=True)
resident_token=json.loads(body)['token']
thread = 'renter/messages.php'
admin_thread = 'admin/messages.php'
resident_id = target['id']
message = 'Meter note: <January> & February'
admin_form = {'renter_id':resident_id, 'message_body':message}
check(request(admin, admin_thread, admin_form)[0] == 403, 'Admin message requires form token')
check(request(admin, admin_thread, {**admin_form, 'csrf':csrf})[0] == 201, 'Admin cookie sends message')
check(request(security_client, thread + '?renter_id=' + str(resident_id))[0] == 404, 'Other renter cannot read thread')
check(request(security_client, thread, {**admin_form, 'csrf':resident_csrf})[0] == 404, 'Other renter cannot send in thread')
check(request(owner_client, thread, {'message_body':'Unsigned form'})[0] == 403, 'Renter web reply requires form token')
status, body = request(owner_client, thread)
check(status == 200 and [m['message_body'] for m in json.loads(body)['messages']] == [message], 'Owner reads private message as JSON')
_, owner_profile = request(owner_client, 'renter/profile.php')
check(request(owner_client, thread, {'csrf':hidden(owner_profile,'csrf'), 'message_body':'Received'})[0] == 201, 'Renter sends scoped web reply')
check(request(opener, 'api/admin/messages.php', admin_form, resident_token, True)[0] == 401, 'Renter token denied admin messaging')
check(request(security_client, admin_thread, {**admin_form, 'csrf':resident_csrf})[0] == 403, 'Renter cookie denied admin messaging')
check(request(opener, 'api/admin/messages.php', admin_form, token, True)[0] == 201, 'Admin token sends to owned workspace')
api_thread = 'api/resident/messages.php'
check(request(opener, api_thread, {'message_body':'Confirmed'}, resident_token, True)[0] == 201, 'Renter token replies to workspace admin')
for data in (None, {'renter_id':source['id'], 'message_body':'Wrong thread'}):
    path = api_thread if data else api_thread + '?renter_id=' + str(source['id'])
    check(request(opener, path, data, resident_token, True)[0] == 404, 'Renter token cannot select another thread')
status, body = request(opener, 'api/admin/messages.php?renter_id=' + str(resident_id), token=token)
entries = json.loads(body)['messages']
check(status == 200 and [m['message_body'] for m in entries] == [message, 'Received', message, 'Confirmed']
      and [m['sender_role'] for m in entries] == ['admin','renter','admin','renter'],
      'Ordered shared thread contains only authorized writes')
check(json.loads(request(security_client, thread)[1])['messages'] == [], 'Second resident still has an empty thread')
check(request(opener,'api/admin/mobile_save_bill.php',{},resident_token,True)[0]==401,'Resident cannot create bills')
status,body=request(opener,'api/resident/dashboard_stats.php',token=resident_token)
check(status==200 and json.loads(body).get('status')=='success','Resident API balance')
check(json.loads(body)['data']['kpis']['total_due']==10799.99,'Resident API agrees with partial-payment ledger')
mobile_bill = {'user_id':resident['id'],'bill_month':'2026-02','previous_reading':100,'current_reading':200,'rate_per_unit':8,'rent_amount':10000,'maintenance':500,'dues':0}
status,body=request(opener,'api/admin/mobile_save_bill.php',mobile_bill,token,True)
check(status==200 and json.loads(body)['status']=='success','Admin mobile generates bill: '+body)
ledger='api/resident/ledger.php'
status,body=request(opener,ledger,token=resident_token)
check(status==200 and len(json.loads(body)['bills'])==2 and json.loads(body)['due']=='22099.99','Mobile ledger lists owned bills and exact balance')
claim={'amount':'100.01','utr':str(100000000000 + secrets.randbelow(900000000000))}
status,body=request(opener,ledger,claim,resident_token,True)
check(status==200,'Mobile claim accepted: '+body)
ref=json.loads(body)['reference']
status,body=request(opener,ledger,claim,resident_token,True)
check(status==200 and json.loads(body)['reference']==ref,'Mobile claim retry is idempotent')
_,body=request(opener,ledger,token=resident_token)
state=json.loads(body)
entry=next(row for row in state['claims'] if row['sys_tx_id']==ref)
check(entry['status']=='Pending' and state['due']=='22099.99','Unverified claim does not change balance')
def reconcile_csv(lines):
    boundary = secrets.token_hex(16)
    body = (f'--{boundary}\r\nContent-Disposition: form-data; name="bank_statement"; filename="fixture.csv"\r\n'
            f'Content-Type: text/csv\r\n\r\n{lines}\r\n--{boundary}--\r\n').encode()
    req = urllib.request.Request(BASE+'admin/api_reconcile.php',data=body,
        headers={'Content-Type':'multipart/form-data; boundary='+boundary})
    with admin.open(req, timeout=8) as result:
        return json.load(result)
columns = 'Date,Balance,UTR,Credit\n'
statement = '2026-01-31,99000.99,' + claim['utr'] + ',100.01'
reconciled = reconcile_csv(columns+statement)
check(reconciled['matches_found'] == 1 and reconciled['matches'][0]['notification_id'] == int(entry['id']),
      'Bank match uses reference and exact named credit despite larger balance')
ambiguous = reconcile_csv(columns+statement+'\n'+statement)
check(ambiguous['matches_found'] == 0 and len(ambiguous['manual_review']) == 2, 'Repeated bank reference needs review')
_,html=request(admin,'admin/payment-verifications.php')
request(admin,'admin/payment-verifications.php',{'csrf':hidden(html,'csrf'),'id':entry['id'],'action':'approve'})
_,body=request(opener,ledger,token=resident_token)
state=json.loads(body)
check(state['due']=='21999.98' and state['claims'][0]['status']=='Approved','Web approval posts exact mobile payment: '+body)
# The declared image type and filename cannot make plain text an identity document.
boundary = secrets.token_hex(16)
body = (f'--{boundary}\r\nContent-Disposition: form-data; name="document"; filename="fixture.jpg"\r\n'
        f'Content-Type: image/jpeg\r\n\r\nPlain text fixture\r\n--{boundary}--\r\n').encode()
upload = urllib.request.Request(BASE + 'api/resident/upload_aadhar.php', data=body, headers={
    'Authorization':'Bearer ' + resident_token, 'Content-Type':'multipart/form-data; boundary=' + boundary})
try:
    with opener.open(upload, timeout=8):
        raise AssertionError('Identity upload accepted text as an image')
except urllib.error.HTTPError as error:
    check(error.code == 400 and 'Invalid file format' in error.read().decode(), 'Identity upload checks actual file contents')
_, admin_profile=request(admin,'admin/view-renter.php?id='+str(resident_id))
admin_link=re.search(r'admin/download\.php\?t=[A-Za-z0-9_.-]+',admin_profile)[0]
with admin.open(BASE + admin_link, timeout=8) as download:
    check(download.headers['Content-Type'] == 'image/png' and download.read()==expected_image,
          'Download detects and serves the fixture image')
    check(download.headers['Content-Disposition'].startswith('attachment;')
          and download.headers['X-Content-Type-Options'] == 'nosniff'
          and 'private, no-store' in download.headers['Cache-Control'], 'Download is a private non-sniffable attachment')
pdf=b'%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n'
upload_body=(f'--{boundary}\r\nContent-Disposition: form-data; name="document"; filename="fixture.pdf"\r\n'
             'Content-Type: application/pdf\r\n\r\n').encode()+pdf+f'\r\n--{boundary}--\r\n'.encode()
upload=urllib.request.Request(BASE+'api/resident/upload_aadhar.php',data=upload_body,headers={
    'Authorization':'Bearer '+resident_token,'Content-Type':'multipart/form-data; boundary='+boundary})
for action in (b'/JavaScript', b'/OpenAction', b'/Java#53cript'):
    forbidden=upload_body.replace(pdf,pdf.replace(b'/Catalog',b'/Catalog '+action+b' null'))
    unsafe=urllib.request.Request(upload.full_url,data=forbidden,headers=dict(upload.header_items()))
    try:
        with opener.open(unsafe,timeout=8):
            raise AssertionError('Active PDF was accepted')
    except urllib.error.HTTPError as error:
        check(error.code==400,'Active PDF rejected by upload route')
with opener.open(upload,timeout=8) as response:
    pdf_link=json.load(response)['file_path']
with opener.open(urllib.request.Request(BASE+pdf_link,headers={'Authorization':'Bearer '+resident_token})) as response:
    check(response.read()==pdf and response.headers['Content-Disposition'].startswith('attachment;'),
          'Uploaded PDF is returned as an authenticated attachment')
check(request(anonymous,pdf_link)[0]==403, 'Mobile PDF requires bearer or owner session')
# Replace the PDF with a synthetic PNG. The server must decode and write a clean image.
png=fixture_png(1,1)
marker=b'fixture-trailing-metadata'
upload.data=upload_body.replace(b'fixture.pdf',b'fixture.png').replace(b'application/pdf',b'image/png').replace(pdf,png+marker)
with opener.open(upload,timeout=8) as response:
    image_link=json.load(response)['file_path']
with opener.open(urllib.request.Request(BASE+image_link,headers={'Authorization':'Bearer '+resident_token})) as response:
    clean=response.read()
    check(response.headers['Content-Type']=='image/png' and clean.startswith(b'\x89PNG') and marker not in clean,
          'Identity images are decoded and re-encoded')
revoked_status,_=request(opener,pdf_link,token=resident_token)
check(revoked_status==403,f'Replaced identity document grant is revoked (HTTP {revoked_status})')
with owner_client.open(BASE+image_link+'&download=1') as response:
    check(response.headers['Content-Disposition'].startswith('attachment;') and response.read()==clean,
          'Explicit image download uses an attachment')
request(admin,'admin/delete-doc.php',{'user_id':resident_id,'type':'aadhaar','csrf':csrf})
check(request(owner_client,image_link)[0]==403,'Removing the owner reference revokes an issued grant')
request(opener,'api/auth/logout.php',{},resident_token,True)
check(request(opener,'api/resident/dashboard_stats.php',token=resident_token)[0]==401,'Logged-out token revoked')
# Hold a real payment transaction open until InnoDB reports the delete handler waiting behind it.
from concurrent.futures import ThreadPoolExecutor
from html import unescape
import os, subprocess, time

payer = fixture['payment_resident']
_, raw = request(admin, 'admin/save-bill.php', dict(payload, csrf=csrf, user_id=payer['id'],
                current_reading='0', rent_amount='100.00', maintenance='0.00'))
result = json.loads(raw)
check(result.get('success') is True and result['total_amount'] in (100, '100.00'), 'Create isolated 100 rupee invoice: ' + raw)
invoice_id = int(result['bill_id'])
php = os.getenv('PHP_BINARY', r'C:\xampp\php\php.exe' if os.name == 'nt' else 'php')
mysql = os.getenv('MYSQL_BINARY', r'C:\xampp\mysql\bin\mysql.exe' if os.name == 'nt' else 'mysql')
port = os.getenv('RMS_DB_PORT', '3306')
worker_code = '''
require 'website/db.php';
require 'website/admin/allocate_payment.php';
$db = $conn->query('SELECT DATABASE()')->fetch_row()[0];
if (!preg_match('/^(?:renter_rollout_test|rms_rollout_test_[a-f0-9]{12})$/D',$db)) exit(2);
$conn->begin_transaction();
$reference = 'accept-' . bin2hex(random_bytes(10));
accounting_specific_payment($conn,(int)$argv[1],'electricity',(int)$argv[2],'60.00','Cash',$reference,$reference);
echo $conn->thread_id, PHP_EOL;
fflush(STDOUT);
if (trim((string)fgets(STDIN)) !== 'commit') exit(3);
$conn->commit();
'''
test_db = os.getenv('RMS_ROLLOUT_TEST_DB','renter_rollout_test')
assert re.fullmatch(r'renter_rollout_test|rms_rollout_test_[a-f0-9]{12}', test_db)
worker_env = dict(os.environ, RMS_ENV='development', RMS_DB_NAME=test_db,
                  RMS_DB_HOST='127.0.0.1', RMS_DB_PORT=port, RMS_DB_USER='root', RMS_DB_PASSWORD='')
with subprocess.Popen([php, '-r', worker_code, str(payer['id']), str(invoice_id)],
                      stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True, env=worker_env,
                      cwd=Path(__file__).resolve().parents[1]) as worker, ThreadPoolExecutor(1) as pool:
    try:
        thread_id = int(worker.stdout.readline())
        deletion = pool.submit(request, admin, 'admin/delete-bill.php', dict(csrf=csrf, type='electricity', id=invoice_id))
        deadline = time.monotonic() + 12
        while time.monotonic() < deadline:
            waiting = subprocess.check_output([mysql, '--protocol=TCP', '-h127.0.0.1', '-P'+port, '-uroot', '-BN',
                '-e', 'SELECT COUNT(*) FROM information_schema.innodb_lock_waits w JOIN information_schema.innodb_trx t '
                'ON w.blocking_trx_id=t.trx_id WHERE t.trx_mysql_thread_id='+str(thread_id)], text=True)
            if int(waiting) > 0:
                break
            time.sleep(0.1)
        else:
            raise AssertionError('Delete handler did not wait for the fixture payment lock')
        worker.stdin.write('commit\n')
        worker.stdin.flush()
        check(worker.wait(timeout=8) == 0, 'Concurrent receipt committed')
        status, body = deletion.result(timeout=8)
        check(status == 409 and 'payment history' in body, 'Concurrent payment blocks deletion')
    finally:
        if worker.poll() is None:
            worker.kill()
            worker.wait()
resident = client()
login(resident, 'login.php', payer['username'])
invoice_path = 'renter/invoice.php?id=' + str(invoice_id)
status, invoice = request(resident, invoice_path)
check(status == 200 and 'data-upi="' in invoice, 'Partially paid invoice survives deletion')
link = unescape(re.search(r'data-upi="([^"]+)"', invoice)[1])
qr = unescape(re.search(r'data-payment-qr="([^"]+)"', invoice)[1])
def query(uri):
    return urllib.parse.parse_qs(urllib.parse.urlsplit(uri).query)
check(query(link)['am'] == ['40.00'] and qr == link and 'api.qrserver.com' not in invoice, 'QR and mobile link both request exactly 40.00')
_, html = request(admin, 'admin/electricity-list.php')
status, body = request(admin, 'admin/mark-paid.php', dict(payment, id=invoice_id, paid_amount='40.00',
                       csrf=hidden(html,'csrf'), payment_request_id=hidden(html,'payment_request_id')))
check(status == 200 and json.loads(body).get('success') is True, 'Settle remaining 40.00')
status, invoice = request(resident, invoice_path)
check(status == 200 and 'Total Billed' in invoice and all(part not in invoice for part in
      ('data-upi="', 'data-payment-qr="', 'id="payment-qr-section"', 'upi://pay', '> Pay Now', 'api.qrserver.com')),
      'Settled invoice has no payment controls or payment URLs')
import csv, io
status, output = request(admin, 'admin/export_payments.php?user_id=' + str(payer['id']))
cells = list(csv.DictReader(io.StringIO(output)))
check(status == 200 and cells and all(row['Renter Name'] == "'=fixture" for row in cells), 'Export neutralizes resident formula cells')
check(request(resident, 'admin/download-agreement.php?id=' + str(resident_id))[0] == 403, 'Foreign agreement returns 403')
check(request(admin,'admin/manage-reminders.php',{'action':'disable_all'})[0] == 403,'Reminder POST requires CSRF')
# A report grant authorizes a single month and the selected report, even for a signed-in viewer.
status, body = request(admin, 'admin/api_reports.php?endpoint=share',
                       {'csrf':csrf,'report_type':'summary','billing_period':'2026-01'})
check(status == 200 and json.loads(body).get('success'), 'Create monthly summary share')
share_url = urllib.parse.urlsplit(json.loads(body)['link'])
share_token = urllib.parse.parse_qs(share_url.query)['token'][0]
shared = 'admin/api_reports.php?token=' + share_token
check(request(anonymous,shared+'&endpoint=summary&month=2026-01')[0] == 200, 'Read approved report and period')
for suffix in ('&endpoint=summary&month=2026-02','&endpoint=aging&month=2026-01','&endpoint=months'):
    check(request(anonymous,shared+suffix)[0] == 403, 'Shared report blocks range or endpoint expansion')
request(admin,'admin/api_reports.php?endpoint=revoke_share', {'csrf':csrf,'share_token':share_token})
check(request(anonymous,shared+'&endpoint=summary&month=2026-01')[0] == 403, 'Revoked share is no longer readable')
check(request(admin,'admin/upload-dev-photo.php',{})[0] == 403, 'Developer asset upload requires CSRF')
check(request(anonymous,'admin/schema.json')[0] == 403, 'Public schema download is denied')
# Test DB constraints independently of the form's own duplicate checks.
def fixture_sql(statement, succeeds=True):
    run = subprocess.run([mysql,'--protocol=TCP','-h127.0.0.1','-P'+port,'-uroot',test_db,'-BN',
                          '-e',statement], capture_output=True,text=True)
    if succeeds and run.returncode:
        raise AssertionError(run.stderr)
    return run
for role,actor,action in [('admin',None,'DOWNLOAD'),('renter',target['id'],'VIEW'),('renter',target['id'],'UPLOAD'),
                          ('renter',target['id'],'DOWNLOAD'),('renter',0,'DENIED'),('renter',source['id'],'DENIED')]:
    actor_filter='' if actor is None else f' AND actor_id={actor}'
    result=fixture_sql(f"SELECT COUNT(*) FROM document_access_logs WHERE actor_role='{role}' AND action='{action}'"
        f" AND renter_id={target['id']} AND ip_address='127.0.0.1'{actor_filter}")
    check(int(result.stdout.strip())>0, 'Audit records authorized and denied document operations')
traversal=fixture_sql(f"SELECT COUNT(*) FROM document_access_logs WHERE action='DENIED' AND actor_id={target['id']} "
                      f"AND renter_id={target['id']} AND document_path='../outside'")
check(int(traversal.stdout.strip())==1, 'Denied traversal is audited against its authenticated actor and owner')
rent_insert = f"INSERT INTO rent(user_id,month,rent_amount,status,due_date) VALUES({payer['id']},'March 2026',100,'Due','2026-03-31')"
fixture_sql(rent_insert)
duplicate = fixture_sql(rent_insert.replace('March 2026','2026-03'), False)
check(duplicate.returncode != 0 and '1062' in duplicate.stderr,'DB enforces canonical rent month across spellings')
ref = str(100000000000 + secrets.randbelow(900000000000))
insert = ("INSERT INTO payment_notifications(user_id,transaction_id,amount,bill_type,sys_tx_id,status) "
          f"VALUES({payer['id']},'{ref}',0.01,'total','fixture-{ref}','Pending')")
fixture_sql(insert)
duplicate = fixture_sql(insert.replace(",'Pending'", ",'Approved'"),False)
check(duplicate.returncode != 0 and '1062' in duplicate.stderr,'DB enforces one active claim reference')
fixture_sql(f"UPDATE payment_notifications SET status='Rejected' WHERE transaction_id='{ref}'")
fixture_sql(insert.replace('fixture-', 'retry-'))
check(fixture_sql(f"SELECT COUNT(*) FROM payment_notifications WHERE transaction_id='{ref}'").stdout.strip() == '2',
      'Rejected claim remains in history and its reference can be resubmitted')
for action in ('remind','toggle'):
    check(request(admin,'admin/all-pending-dues.php?action='+action+'&id='+str(invoice_id))[0]==405,
          'Legacy reminder GET is rejected')
check(request(admin,'admin/manage-recharges.php?delete=1')[0]==405,'Recharge GET cannot delete')
check(request(admin,'admin/manage-recharges.php',{'delete':1})[0]==403,'Recharge delete POST requires CSRF')
for prefix in '=+-@':
    name=prefix+'formula-fixture'
    fixture_sql(f"UPDATE users SET name='{name}' WHERE id={payer['id']}")
    status,csv_body=request(admin,'admin/export-rent-history.php?month=March+2026')
    rows=list(csv.DictReader(io.StringIO(csv_body)))
    check(status==200 and any(row['Resident Name']=="'"+name for row in rows),'Rent CSV neutralizes '+prefix)
fixture_sql('RENAME TABLE electricity TO fixture_unavailable_electricity')
try:
    status,body=request(admin,'admin/mark-paid.php',dict(payment,csrf=csrf,id=invoice_id))
    check(status==400 and json.loads(body)['message']=='Unable to record payment. No changes were saved.',
          'Payment database failure returns a safe message')
finally:
    fixture_sql('RENAME TABLE fixture_unavailable_electricity TO electricity')
standalone_code = """
require 'website/db.php';
session_start();
$id = (int)$argv[1];
$row = accounting_query($conn, "SELECT password FROM admin WHERE id=$id")->fetch_row();
$_SESSION = ['admin'=>true, 'admin_id'=>$id, 'auth_fingerprint'=>auth_web_fingerprint($row[0]),
             'workspace_slug'=>'another-standalone'];
auth_web_guard($conn);
exit(isset($_SESSION['admin']) ? 1 : 0);
"""
fixture_admin=fixture_sql('SELECT MIN(id) FROM admin').stdout.strip()
check(subprocess.run([php,'-r',standalone_code,fixture_admin],env=worker_env).returncode==0,
      'Standalone guard rejects a foreign slug with a matching account fingerprint')
print(f'{checks} HTTP checks passed')
