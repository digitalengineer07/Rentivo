"""Local signup integration. Only the empty schema is read from the development server."""
from pathlib import Path
from contextlib import contextmanager
import json
import os
import re
import socket
import subprocess
import sys
import tempfile
import threading
import time
from concurrent.futures import ThreadPoolExecutor
from urllib.request import Request, urlopen
from urllib.error import HTTPError
from urllib.request import build_opener, HTTPCookieProcessor
from urllib.parse import urlencode

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))
from tools import local_landlords as local
local.BASE_PORT = 18790
DIRECTORY = "http://127.0.0.1:18790"


def post(port, endpoint, payload, expected=200, token=None):
    if isinstance(port,int) and port>18790:
        port = '18790/t/'+str(port-18790)
    headers = {'Content-Type':'application/json'}
    if token:
        headers['Authorization'] = 'Bearer '+token
    request = Request(f'http://127.0.0.1:{port}/api/{endpoint}.php',json.dumps(payload).encode(),headers)
    try:
        response = urlopen(request, timeout=65)
    except HTTPError as error:
        response = error
    data = json.load(response)
    assert response.status == expected, (endpoint,response.status,data.get('message'))
    return data


def exercise():
    for _ in range(100):
        try:
            urlopen(DIRECTORY,timeout=1).close()
            break
        except OSError:
            time.sleep(.1)
    codes = set()
    tokens = {}
    for i in (1,2,3):
        start = post(18790,'workspaces/verify',{'email':f'owner{i}@example.test'})
        message = (local.PRIVATE/'outbox'/(start['challenge']+'.txt')).read_text()
        otp = re.search(r'verification: (\d{6})',message)[1]
        post(18790,'workspaces/verify',dict(start,otp='invalid'),400)
        verified = post(18790,'workspaces/verify',dict(start,otp=otp))
        post(18790,'workspaces/verify',dict(start,otp=otp),400)
        assert verified['url']==DIRECTORY+'/t/'+str(i)
        credentials = dict(activation_code=verified['activation_code'],username='example',phone=f'912345678{i}',password='Local test password 42')
        result = post(18790+i,'workspaces/signup',credentials,201)
        post(18790+i,'workspaces/signup',credentials,400)
        codes.add(result['id'])
        tokens[i] = result['token']
        post(18790+i,'admin/tenancies',dict(action='property',name=f'Building {i}',policy='rent'),token=tokens[i])
        listing = Request(verified['url']+'/api/admin/tenancies.php',
                          headers={'Authorization':'Bearer '+tokens[i]})
        with urlopen(listing,timeout=10) as response:
            property_id = json.load(response)['properties'][0]['id']
        post(18790+i,'admin/tenancies',dict(action='unit',property=property_id,room=201),token=tokens[i])
    assert len(codes)==3
    post(18792,'admin/tenancies',dict(action='property',name='Unauthorized',policy='rent'),403,token=tokens[1])
    assert local.sql("SELECT COUNT(*) FROM rentivo.shared_properties WHERE name='Unauthorized'")=='0'
    # Synthetic registry rows on the disposable server only.
    local.sql("""INSERT INTO rentivo.tenants(tenant_id,db_user,context_hash)
        SELECT 10000+seq, CONCAT('scale-',seq), UNHEX(SHA2(CONCAT('fixture-',seq),256))
        FROM rentivo.seq_1_to_2000""")
    assert local.sql('SELECT COUNT(*) FROM rentivo.tenants')=='2003'
    print('2003 tenant registry and cross-tenant write rejection passed')
    def read_portfolio(n):
        i = n % 3 + 1
        request = Request(f'http://127.0.0.1:18790/t/{i}/api/admin/tenancies.php',
                          headers={'Authorization':'Bearer '+tokens[i]})
        with urlopen(request,timeout=20) as response:
            data = json.load(response)
        assert len(data['units'])==1 and data['units'][0]['name']==f'Building {i}'
    start_time = time.monotonic()
    with ThreadPoolExecutor(max_workers=24) as clients:
        list(clients.map(read_portfolio,range(600)))
    print('600 authenticated portfolio reads with 24 clients in', round(time.monotonic()-start_time,2),'seconds')
    print('Three verified signups, automatic provisioning, OTP rejection and replay checks passed.')


@contextmanager
def loopback_smtp(on_message=None):
    import socketserver
    messages = []

    class Inbox(socketserver.StreamRequestHandler):
        def handle(self):
            self.wfile.write(b'220 localhost ready\r\n')
            recipients = []
            for line in self.rfile:
                if line.startswith(b'MAIL FROM:'):
                    recipients.clear()
                if line.startswith(b'RCPT TO:'):
                    recipients.append(line.split(b'<',1)[1].split(b'>',1)[0].decode())
                if line.startswith(b'DATA'):
                    self.wfile.write(b'354 send message\r\n')
                    body = []
                    for part in self.rfile:
                        if part == b'.\r\n':
                            break
                        body.append(part)
                    message = b''.join(body)
                    outcome = on_message(tuple(recipients),message) if on_message else None
                    if outcome == 'reject':
                        self.wfile.write(b'451 Temporary fixture failure\r\n')
                        continue
                    messages.append(message)
                    if outcome == 'lose_ack':
                        return
                if line.startswith(b'QUIT'):
                    self.wfile.write(b'221 bye\r\n')
                    return
                self.wfile.write(b'250 OK\r\n')

    with socketserver.TCPServer(('127.0.0.1',0),Inbox) as server:
        config = local.PRIVATE/'smtp.json'
        assert not config.exists() and local.LOCAL[2] != '--port=3306'
        config.write_text(json.dumps(dict(host='127.0.0.1', port=server.server_address[1], **{'from':'sender@example.test'})))
        threading.Thread(target=server.serve_forever,daemon=True).start()
        try:
            yield messages
        finally:
            config.unlink()
            server.shutdown()


def smtp_bill_results():
    """Verify what the bill sender reports when the final SMTP reply is lost."""
    outcomes = iter(('reject', 'lose_ack', 'accept'))
    addresses = []

    def response(recipients, raw):
        addresses.append(recipients)
        return next(outcomes)

    with loopback_smtp(response) as messages:
        probe = """require 'website/config.php';
            require 'website/admin/utils_mailer.php';
            $states = [];
            for ($i=0; $i<3; $i++) {
                $states[] = send_new_bill_notification('owner@example.test','Fixture','May 2025','40.00');
            }
            echo json_encode($states);"""
        env = dict(os.environ, RMS_ENV='development', RMS_LOCAL_SHARED=str(local.PRIVATE))
        output = subprocess.check_output([local.PHP,'-r',probe],cwd=ROOT,env=env,timeout=35)
        assert json.loads(output) == [False, None, True],output
        assert addresses == [('owner@example.test',)] * 3 and len(messages) == 2
        print('SMTP rejection, lost acknowledgement and positive acknowledgement distinguished')


def smtp_signup():
    with loopback_smtp() as messages:
        client = build_opener(HTTPCookieProcessor())
        url = DIRECTORY+'/sign-in.php?mode='
        html = client.open(url+'create').read().decode()
        csrf = re.search('name="csrf" value="([^"]+)"',html)[1]
        for action, params in [('create',dict(create='1',email='smtp@example.test')), ('verify',dict(resend='1'))]:
            result = client.open(url+action,urlencode(dict(csrf=csrf,**params)).encode()).read()
            assert b'code sent to your email' in result, result[-1400:]
        assert len(messages)==2 and all(re.search(rb'code is [0-9]{6}',m) for m in messages)
        print('Loopback SMTP delivery and resend passed.')


def web_signup():
    import requests
    browser = requests.Session()
    browser.trust_env = False
    start = DIRECTORY+'/sign-in.php'
    def page(url, **fields):
        if fields:
            response = browser.post(url,data=dict(fields,portal='1'),timeout=20)
        else:
            response = browser.get(url,timeout=20)
        response.raise_for_status()
        return response.text
    def csrf(html):
        return re.search('name="csrf" value="([^"]+)"',html)[1]
    home = page(DIRECTORY+'/index.php')
    assert 'href="sign-in.php"' in home and '<form' not in home
    assert 'name="landlord"' not in page(start)
    def verify(email,role):
        verify = page(start, csrf=csrf(page(start)), email=email, create='1',role=role)
        assert 'name="otp"' in verify
        message = next(p.read_text() for p in (local.PRIVATE/'outbox').glob('*.txt') if email in p.read_text())
        return page(start+'?mode=verify', csrf=csrf(verify), verify='1', otp=re.search(r'verification: (\d{6})',message)[1])
    account = verify('web@example.test','admin')
    password = 'Test-only-pass-946!'
    def create_owner(slot,form,phone):
        return page(DIRECTORY+'/t/'+str(slot)+'/register', csrf=csrf(form), name='Local Owner', phone=phone,
        dob='1991-04-08',property='North Court',location='Delhi',floors='5',residents='20',password=password)
    assert 'already registered' in create_owner(4,account,'+91 91234-56781')
    assert local.sql('SELECT COUNT(*) FROM rentivo.shared_admin WHERE tenant_id=4')=='0'
    done = create_owner(4,account,'9876543210')
    code = re.search(r'id="code">([0-9]{6})<',done)[1]
    assert local.sql('SELECT resident_count FROM rentivo.shared_landlord_profiles WHERE tenant_id=4')=='20'
    def login(email,role):
        result = browser.post(start,data=dict(portal='1',csrf=csrf(page(start)),login='1',email=email,
            role=role,password=password),timeout=20)
        assert result.status_code==200 and result.url.endswith('/'+('admin' if role=='admin' else 'renter')+'/dashboard.php'), result.url
        return result.text
    assert 'Local Owner' in login('web@example.test','admin')
    base = DIRECTORY+'/t/'+'4/'
    profile = page(base+'admin/profile.php')
    assert all(v in profile for v in [code,'Local Owner','North Court','web@example.test','1991','Delhi','Copy code'])
    assert 'Welcome back' in page(start)
    assert 'name="landlord"' not in page(start+'?mode=resident')
    local.sql("""USE rentivo; SET sql_mode='';
        INSERT INTO shared_users (tenant_id,username,name,password,room_no,status,email,phone)
        VALUES (4,'sample','Local Resident','pending','402','active','resident@example.test','9876543211');
        INSERT INTO shared_resident_enrollment(tenant_id,resident_id,initial_fingerprint) VALUES(4,LAST_INSERT_ID(),SHA2('pending',256));""")
    def blocked(statement):
        result = subprocess.run([local.MYSQL/'mysql.exe',*local.LOCAL],input=statement.encode(),capture_output=True)
        assert result.returncode and b'30001' in result.stderr, result.stderr
    for contact in ["email=' WEB@example.test '", "phone='09876543210'", "email='Owner1@example.test'", "phone='+91 91234 56782'"]:
        blocked('UPDATE rentivo.shared_users SET '+contact)
    local.sql("UPDATE rentivo.shared_users SET phone='+91 98765 43211'")
    details = verify('resident@example.test','resident')
    assert 'verifyLandlord' in details and 'landlordPreview' in details
    preview = browser.get(DIRECTORY+'/api/workspaces/landlord-preview.php',params={'id':code},timeout=10)
    assert preview.status_code==200 and preview.json()=={'name':'Local Owner','property':'North Court'}
    unknown = '000000'
    assert browser.get(DIRECTORY+'/api/workspaces/landlord-preview.php',params={'id':unknown},timeout=10).status_code==404
    print('Verified resident landlord preview and unknown code checks passed.')
    def join(value):
        return page(start+'?mode=details',csrf=csrf(details),join='1',name='Local Resident',room='402',
            phone='9876543211',password=password,landlord=value)
    rejected = join(local.sql('SELECT code FROM rentivo.shared_landlord_codes WHERE tenant_id=1 LIMIT 1'))
    assert 'already registered' in rejected
    assert 'name="landlord"' in rejected and 'name="join"' in rejected
    assert 'account is connected' in join(code)
    login('resident@example.test','resident')
    resident_page = page(base+'renter/profile.php')
    assert all(v in resident_page for v in [code,'Local Owner','North Court','resident@example.test'])
    assert 'web@example.test' not in resident_page and '1991-04-08' not in resident_page
    assert 'Copy code' not in page(base+'admin/profile.php')
    self_form = verify('independent@example.test','resident')
    assert local.sql("SELECT COUNT(*) FROM rentivo.shared_users WHERE email='independent@example.test'")=='0'
    joined = page(start+'?mode=details',csrf=csrf(self_form),join='1',name='Independent Resident',
        room='405',phone='9876543212',password=password,landlord=code)
    assert 'account is connected' in joined
    assert local.sql("SELECT CONCAT(fixed_rent,'|',security_deposit,'|',IFNULL(rent_billing_mode,'pending')) FROM rentivo.shared_users WHERE email='independent@example.test'")=='0.00|0.00|pending'
    assert local.sql("SELECT COUNT(*) FROM rentivo.shared_payments p JOIN rentivo.shared_users u ON u.id=p.user_id WHERE u.email='independent@example.test'")=='0'
    assert 'Your account is connected' in login('independent@example.test','resident')
    login('web@example.test','admin')
    assert 'Billing setup pending' in page(base+'admin/manage-renters.php')
    resident_id = local.sql("SELECT id FROM rentivo.shared_users WHERE email='independent@example.test'")
    setup_url = base+'admin/resident-billing-setup.php?id='+resident_id
    setup_page = page(setup_url)
    assert 'Independent Resident' in setup_page and 'new resident' in setup_page
    from datetime import date
    setup = dict(csrf=csrf(setup_page),rent='10000.00',maintenance='1000.00',deposit='10000.00',
                 joining=date.today().isoformat(),meter='500',received='20000.00',method='Cash',receipt='LOCAL-SETUP-1')
    invalid = page(setup_url,**dict(setup,received='11000.00'))
    assert 'Enter positive rent' in invalid
    assert page(setup_url,**setup).find('Billing setup saved successfully')>=0
    assert local.sql(f"SELECT CONCAT(fixed_rent,'|',fixed_maintenance,'|',security_deposit,'|',rent_billing_mode,'|',base_reading) FROM rentivo.shared_users WHERE id={resident_id}")=='10000.00|1000.00|10000.00|advance|500'
    assert local.sql(f"SELECT SUM(paid_amount) FROM rentivo.shared_payments WHERE user_id={resident_id} AND bill_type='security_deposit'")=='10000.00'
    assert local.sql(f"SELECT SUM(paid_amount) FROM rentivo.shared_payments WHERE user_id={resident_id} AND bill_type='rent'")=='10000.00'
    assert 'already complete' in page(setup_url,**setup)
    assert 'Independent Resident' not in page(base+'admin/resident-billing-setup.php')
    print('Billing setup notification, advance allocation, validation and duplicate submission checks passed.')
    print('Independent resident registration, login and pending billing checks passed.')
    import sqlite3
    with sqlite3.connect(local.PRIVATE/'directory.sqlite') as registry:
        for email in ('web@example.test','resident@example.test'):
            for i in range(5):
                registry.execute('INSERT INTO verification(id,email,issued,digest) VALUES(?,?,?,?)',
                                 (f'duplicate-test-{email}-{i}', email, int(time.time()), ''))
        registry.commit()
        for email in ('web@example.test','resident@example.test'):
            before = registry.execute('SELECT COUNT(*) FROM verification WHERE email=?',(email,)).fetchone()[0]
            for role, mode in [('admin','create'),('resident','resident')]:
                form = start+'?mode='+mode
                duplicate = page(form, csrf=csrf(page(form)), email=' '+email.upper()+' ', create='1',role=role)
                assert 'already registered' in duplicate and 'Try again in 15 minutes' not in duplicate
                assert 'name="otp"' not in duplicate
            assert registry.execute('SELECT COUNT(*) FROM verification WHERE email=?',(email,)).fetchone()[0]==before
        registry.execute("DELETE FROM verification WHERE id LIKE 'duplicate-test-%'")
    print('Duplicate email checks precede OTP limits for both account types.')
    print('Cross-role email, phone, workspace, update, rollback and retry checks passed.')
    print('Admin and resident profile visibility passed.')
    print('Homepage signup through verification and Landlord ID passed.')
    for i in range(5):
        form = page(start)
        failure = page(start,csrf=csrf(form),login='1',role='admin',email='web@example.test',password='Wrong-password-123')
        assert 'Check your email, password' in failure
    locked = page(start,csrf=csrf(page(start)),login='1',role='admin',email='web@example.test',password=password)
    assert 'Too many sign-in attempts' in locked
    recovery_url = start+'?mode=recover&role=admin'
    recovery = page(recovery_url,csrf=csrf(page(recovery_url)),recover='1',role='admin',email='web@example.test')
    message = next(p.read_text() for p in (local.PRIVATE/'outbox').glob('*.txt') if 'web@example.test' in p.read_text())
    otp = re.search(r'verification: (\d{6})',message)[1]
    reset = page(start+'?mode=recover-verify',csrf=csrf(recovery),recover_verify='1',otp=otp)
    new_password = 'Recovered-password-987!'
    done = page(start+'?mode=recover-password',csrf=csrf(reset),recover_password='1',password=new_password,confirm_password=new_password)
    assert 'Password updated' in done
    password = new_password
    assert 'Local Owner' in login('web@example.test','admin')
    print('Admin lockout feedback, verified email password recovery and restored sign-in passed.')


def mobile_signup():
    for _ in range(100):
        try:
            urlopen(DIRECTORY,timeout=1).close()
            break
        except OSError:
            time.sleep(.1)
    def verify_mobile(email,role):
        start = post(18790,'workspaces/verify',{'email':email})
        message=(local.PRIVATE/'outbox'/(start['challenge']+'.txt')).read_text()
        otp=re.search(r'verification: (\d{6})',message)[1]
        return post(18790,'workspaces/verify',dict(challenge=start['challenge'],otp=otp,role=role))
    password='Mobile-test-password-42!'
    verified=verify_mobile('mobile-owner@example.test','admin')
    port=verified['url'].rsplit(':',1)[1]
    account=post(port,'workspaces/mobile-signup',dict(role='admin',activation_code=verified['activation_code'],
        name='Mobile Owner',phone='9876543220',dob='1990-01-02',property='Mobile Court',
        location='Delhi',floors='4',residents='12',password=password),201)
    code=account['id']
    assert post(18790,'workspaces/email-lookup',dict(role='admin',email='mobile-owner@example.test'))['url']==verified['url']
    owner=post(port,'auth/login',dict(role='admin',email='mobile-owner@example.test',password=password))
    assert owner['token']
    r=verify_mobile('mobile-resident@example.test','resident')
    payload=dict(role='resident',grant=r['grant'],landlord=code,name='Mobile Resident',
                 phone='9876543221',room='303',password=password)
    post(port,'workspaces/mobile-signup',payload,201)
    post(port,'workspaces/mobile-signup',payload,400)
    assert post(18790,'workspaces/email-lookup',dict(role='resident',email='mobile-resident@example.test'))['url']==verified['url']
    resident=post(port,'auth/login',dict(role='resident',email='mobile-resident@example.test',password=password))
    assert resident['token']
    post(port,'resident/update_profile',dict(name='Mobile Resident',email='wrong@example.test',phone='9876543221'),token=resident['token'])
    assert post(port,'auth/login',dict(role='resident',email='mobile-resident@example.test',password=password))['token']
    import requests
    browser = requests.Session()
    browser.trust_env = False
    sign_in = DIRECTORY+'/sign-in.php'
    page = browser.get(sign_in,timeout=10).text
    csrf = re.search('name="csrf" value="([^"]+)"',page)[1]
    logged = browser.post(sign_in,data=dict(portal='1',csrf=csrf,login='1',role='admin',
        email='mobile-owner@example.test',password=password),timeout=30)
    assert logged.url.endswith('/admin/dashboard.php')
    selected = browser.get(verified['url']+'/admin/resident-billing-setup.php?id='+str(resident['user']['id']),timeout=10).text
    csrf = re.search('name="csrf" value="([^"]+)"',selected)
    deleted = browser.post(verified['url']+'/admin/delete-renter.php',
        data=dict(id=resident['user']['id'],csrf=csrf[1]),timeout=10).json()
    assert deleted['success'], deleted
    post(18790,'workspaces/email-lookup',dict(role='resident',email='mobile-resident@example.test'),400)
    assert post(18790,'workspaces/verify',{'email':'mobile-resident@example.test'})['challenge']
    print('Deleted unbilled resident can register again; old login route was removed.')
    print('Mobile email OTP signup, landlord and resident login, grant replay and verified email protection passed.')


def main(workload=None):
    os.chdir(ROOT)
    template = local.PRIVATE/'rentivo-schema.sql'
    schema = template.read_bytes()
    with tempfile.TemporaryDirectory(ignore_cleanup_errors=True) as temp:
        local.PRIVATE = Path(temp)/'settings'
        with socket.socket() as sock:
            sock.bind(('127.0.0.1',0))
            port = str(sock.getsockname()[1])
        local.LOCAL[2]='--port='+port
        subprocess.run([local.MYSQL/'mysql_install_db.exe','--datadir='+temp,'--port='+port],check=True)
        db=subprocess.Popen([local.MYSQL/'mysqld.exe','--no-defaults','--datadir='+temp,
                             '--port='+port,'--bind-address=127.0.0.1','--console'],stderr=subprocess.DEVNULL)
        try:
            for _ in range(80):
                try:
                    socket.create_connection(('127.0.0.1',int(port)),.2).close()
                    break
                except OSError:
                    time.sleep(.15)
            local.sql('CREATE DATABASE renter')
            subprocess.run([local.MYSQL/'mysql.exe',*local.LOCAL,'renter'],input=schema,check=True)
            local.migrate()
            from tools.shared_rentivo import convert
            convert(local)
            stop = threading.Event()
            worker = threading.Thread(target=local.main,args=(stop,))
            worker.start()
            try:
                if workload:
                    workload(local, DIRECTORY)
                    return
                exercise()
                config = json.loads((local.PRIVATE/'backend.json').read_text())
                context = json.loads((local.PRIVATE/'rentivo-1.json').read_text())['context']
                production = dict(os.environ, RMS_ENV='production', RMS_DB_MODE='shared', RMS_WORKSPACE='dev-1',
                    RMS_TENANT_ID='1', RMS_DB_NAME='rentivo', RMS_DB_HOST='127.0.0.1', RMS_DB_PORT=port,
                    RMS_DB_USER=config['user'], RMS_DB_PASSWORD=config['password'], RMS_DB_CONTEXT=context,
                    RMS_UPI_PAYEE='fixture@upi', RMS_PAYMENT_SECRET='x'*32)
                probe = """require 'website/backend/includes/database_connection.php';
                    try { $db=rms_database_connection(); echo $db->query('SELECT COUNT(*) FROM admin')->fetch_row()[0]; }
                    catch (Throwable $e) { exit(3); }"""
                assert subprocess.check_output([local.PHP,'-r',probe],env=production)==b'1'
                assert subprocess.run([local.PHP,'-r',probe],env=dict(production,RMS_TENANT_ID='2')).returncode==3
                print('Production shared connection and mismatched tenant rejection passed')
                for statement in ['SELECT * FROM shared_admin','UPDATE shared_users SET name=name','SELECT * FROM contacts','SELECT * FROM tenants']:
                    check = subprocess.run([local.MYSQL/'mysql.exe',*local.LOCAL[:-1],'-u'+config['user'],'rentivo'],
                        env=dict(os.environ,MYSQL_PWD=config['password']),input=statement.encode(),capture_output=True)
                    assert check.returncode and b'1142' in check.stderr, check.stderr
                query = subprocess.check_output([local.MYSQL/'mysql.exe',*local.LOCAL[:-1],'-u'+config['user'],'-BN','rentivo'],
                    env=dict(os.environ,MYSQL_PWD=config['password']),input=f"SET @rentivo_context='{context}'; SELECT COUNT(*) FROM admin; UPDATE properties SET name='bad' WHERE name='Building 2'; SELECT ROW_COUNT();".encode())
                assert query.split()==[b'1',b'0'], query
                assert local.sql("SELECT COUNT(*) FROM rentivo.shared_properties WHERE tenant_id=2 AND name='Building 2'")=='1'
                print("Cross-landlord reads, writes and registry access denied")
                web_signup()
                mobile_signup()
                smtp_signup()
                smtp_bill_results()
            finally:
                stop.set()
                worker.join()
        finally:
            subprocess.run([local.MYSQL/'mysqladmin.exe',*local.LOCAL,'shutdown'],timeout=15)
            db.wait(timeout=10)


if __name__=='__main__':
    main()
