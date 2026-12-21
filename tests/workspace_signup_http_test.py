"""Run against local XAMPP. Creates and removes only randomly named test schemas and users."""
import hashlib
from http.cookiejar import CookieJar
from urllib.parse import urlencode
from urllib.request import build_opener, HTTPCookieProcessor, HTTPRedirectHandler
from contextlib import closing
import json
import os
import re
from pathlib import Path
import secrets
import sqlite3
import socket
import subprocess
import tempfile
import time
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen

ROOT = Path(__file__).resolve().parents[1]
PHP = r"C:\xampp\php\php.exe"
MYSQL = r"C:\xampp\mysql\bin\mysql.exe"
SUFFIX = secrets.token_hex(5)
PASSWORD = "Separate workspace test passphrase"
DB_PORT = os.getenv("ACCOUNTING_TEST_PORT", "3306")
LEGACY_ID = "LL-8Q5D3H6M8K"


def mysql(sql):
    return subprocess.run(
        [MYSQL, "--protocol=TCP", "-h", "127.0.0.1", "-P", DB_PORT, "-u", "root", "--connect-timeout=4"],
        input=sql, text=True, check=True, capture_output=True,
    ).stdout


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def web_request(client, url, form=None):
    try:
        with client.open(Request(url, data=urlencode(form).encode() if form is not None else None), timeout=8) as response:
            return response.status, response.read().decode(errors='replace')
    except HTTPError as error:
        return error.code, error.read().decode(errors='replace')


def port():
    with socket.socket() as listener:
        listener.bind(("127.0.0.1", 0))
        return listener.getsockname()[1]


def request(base, path, payload=None, token=None, expected=200):
    headers = {"Content-Type": "application/json"}
    if token:
        headers["Authorization"] = "Bearer " + token
    data = None if payload is None else json.dumps(payload).encode()
    try:
        with urlopen(Request(base + "/api/" + path, data=data, headers=headers), timeout=5) as result:
            status, body = result.status, result.read()
    except HTTPError as error:
        status, body = error.code, error.read()
    if status != expected:
        raise AssertionError(f"{path} returned {status}, expected {expected}: {body.decode(errors='replace')}")
    return json.loads(body)


def create_schema(index):
    name = f"rms_workspace_test_{SUFFIX}_{index}"
    user = f"rms_wst_{SUFFIX}_{index}"
    password = secrets.token_hex(24)
    mysql(f"""
        CREATE DATABASE {name};
        CREATE USER '{user}'@'127.0.0.1' IDENTIFIED BY '{password}';
        GRANT SELECT, INSERT, UPDATE, DELETE ON {name}.* TO '{user}'@'127.0.0.1';
        USE {name};
        CREATE TABLE admin (id INT PRIMARY KEY AUTO_INCREMENT, username VARCHAR(50), password VARCHAR(255)) ENGINE=InnoDB;
        CREATE TABLE users (id INT PRIMARY KEY, username VARCHAR(50), name VARCHAR(100), email VARCHAR(255),
            password VARCHAR(255), room_no INT, status VARCHAR(10), last_login DATETIME, must_change_password INT DEFAULT 1,
            profile_pic VARCHAR(255), advance_payment DECIMAL(12,2) DEFAULT 0, phone VARCHAR(20), fixed_rent DECIMAL(12,2) DEFAULT 100,
            fixed_maintenance DECIMAL(12,2) DEFAULT 0, rent_billing_mode VARCHAR(10) DEFAULT 'arrears',
            pending_adjustment DECIMAL(12,2) DEFAULT 0, base_reading INT DEFAULT 0, joining_date DATE DEFAULT '2026-01-01') ENGINE=InnoDB;
        CREATE TABLE accounting_events(id INT AUTO_INCREMENT PRIMARY KEY,user_id INT,event_type VARCHAR(50),
            reference VARCHAR(100),detail LONGTEXT) ENGINE=InnoDB;
        CREATE TABLE rent (id INT PRIMARY KEY,user_id INT, month VARCHAR(20),rent_amount DECIMAL(12,2)) ENGINE=InnoDB;
        CREATE TABLE electricity (id INT PRIMARY KEY,user_id INT, month VARCHAR(20),total_amount DECIMAL(12,2),current_reading INT) ENGINE=InnoDB;
        CREATE TABLE payments (id INT PRIMARY KEY,user_id INT,bill_id INT,bill_type VARCHAR(20),
            paid_amount DECIMAL(12,2),adjustment_type VARCHAR(20),adjustment_amount DECIMAL(12,2)) ENGINE=InnoDB;
        CREATE TABLE landlord_codes (admin_id INT PRIMARY KEY, code CHAR(13) UNIQUE) ENGINE=InnoDB;
        CREATE TABLE resident_enrollment (resident_id INT PRIMARY KEY, initial_fingerprint CHAR(64),
            invite_hash CHAR(64) UNIQUE, issued_by INT, expires_at DATETIME, claimed_at DATETIME) ENGINE=InnoDB;
        CREATE TABLE api_sessions (token_hash CHAR(64) PRIMARY KEY, account_id INT,role VARCHAR(20),
            password_fingerprint CHAR(64),expires_at DATETIME,revoked_at DATETIME NULL) ENGINE=InnoDB;
        CREATE TABLE auth_audit_logs (id INT PRIMARY KEY AUTO_INCREMENT,user_id INT NULL,role VARCHAR(20),action VARCHAR(32),ip_address VARCHAR(45),device_info VARCHAR(255));
        CREATE TABLE login_rate_limits (bucket CHAR(64) PRIMARY KEY,failures INT DEFAULT 0,expires_at DATETIME) ENGINE=InnoDB;
        CREATE TABLE auth_refresh_sessions (refresh_hash CHAR(64) PRIMARY KEY,access_hash CHAR(64) UNIQUE,
            account_id INT,role VARCHAR(20),password_fingerprint CHAR(64),family_id CHAR(64),consumed_at DATETIME,expires_at DATETIME) ENGINE=InnoDB;
        CREATE TABLE admin_password_resets (admin_id INT PRIMARY KEY,secret_hash CHAR(64),issued_at DATETIME,expires_at DATETIME) ENGINE=InnoDB;
        CREATE TABLE workspace_activation_receipts (code_hash CHAR(64) PRIMARY KEY) ENGINE=InnoDB;
        CREATE TABLE resident_recovery_codes (resident_id INT PRIMARY KEY, otp_hash VARCHAR(255),
            attempts TINYINT UNSIGNED DEFAULT 0, expires_at DATETIME) ENGINE=InnoDB;
        CREATE TABLE login_logs (user_id INT,user_type VARCHAR(20),ip_address VARCHAR(45),login_time DATETIME);
        CREATE TABLE payment_notifications (id INT PRIMARY KEY,user_id INT,sys_tx_id VARCHAR(100),
            transaction_id VARCHAR(100),amount DECIMAL(12,2),status VARCHAR(20),bill_type VARCHAR(20));
    """)
    return name, user, password


def start_server(index, number, directory, env):
    proc = subprocess.Popen(
        [PHP, "-d", "session.save_path=" + str(directory.parent), "-S", f"127.0.0.1:{number}", "-t", str(ROOT / "website")],
        stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
        env={**os.environ, **env, "RMS_DIRECTORY_FILE": str(directory),
             "RMS_DIRECTORY_ALLOW_HTTP": "1", "RMS_ENV": "development",
             "RMS_WORKSPACE": f"local-test-{index}", "RMS_DB_HOST": "127.0.0.1", "RMS_DB_PORT": DB_PORT},
    )
    return proc


def main():
    servers, schemas = [], []
    with tempfile.TemporaryDirectory(dir=ROOT / ".rollout-backups") as directory:
        try:
            numbers = (port(), port())
            bases = [f"http://127.0.0.1:{number}" for number in numbers]
            config = Path(directory) / "workspaces.json"
            config.write_text(json.dumps({LEGACY_ID: {"url": bases[1]}}))
            directory_port = port()
            directory_base = f"http://127.0.0.1:{directory_port}"
            codes = [secrets.token_hex(24) for _ in bases]
            publish_keys = [secrets.token_hex(32) for _ in bases]
            slots = Path(directory) / "signup.json"
            slot_config = {
                f"local-test-{index}": {
                    "url": base,
                    "expires_at": int(time.time()) + 3600,
                    "activation_hash": hashlib.sha256(codes[index].encode()).hexdigest(),
                    "publish_hash": hashlib.sha256(publish_keys[index].encode()).hexdigest(),
                } for index, base in enumerate(bases)
            }
            slots.write_text(json.dumps(slot_config))
            registry = Path(directory) / "registry.sqlite"
            registry.touch()
            storage = Path(directory)/'private-uploads'
            storage.mkdir()
            document_key = secrets.token_hex(32)
            servers.append(start_server(2, directory_port, config, {
                "RMS_DIRECTORY_SIGNUP_FILE": str(slots),
                "RMS_DIRECTORY_REGISTRY_FILE": str(registry),
            }))
            for index, number in enumerate(numbers):
                name, user, password = create_schema(index)
                schemas.append((name, user))
                # These freshly created test tables are empty. Exercise the real migration and its repeat path.
                backup = str(Path(directory) / (name + '.sql'))
                subprocess.run([str(Path(MYSQL).with_name('mysqldump.exe')), '--protocol=TCP', '-h', '127.0.0.1',
                                '-P', DB_PORT, '-u', 'root', '--result-file=' + backup, name], check=True)
                for _ in range(2):
                    subprocess.run([PHP, str(ROOT / 'migrations/20261201_workspace_messages.php'),
                                    '--database=' + name, '--backup=' + backup], check=True, capture_output=True,
                                   env={**os.environ, 'RMS_DB_HOST':'127.0.0.1', 'RMS_DB_PORT':DB_PORT,
                                        'RMS_DB_USER':'root', 'RMS_DB_PASSWORD':''})
                subprocess.run([PHP,str(ROOT/'migrations/20261202_document_access_logs.php'),
                                '--database='+name,'--backup='+backup],check=True,capture_output=True,
                               env={**os.environ,'RMS_DB_HOST':'127.0.0.1','RMS_DB_PORT':DB_PORT,
                                    'RMS_DB_USER':'root','RMS_DB_PASSWORD':''})
                servers.append(start_server(index, number, config, {
                    "RMS_UPLOAD_DIR": str(storage), "RMS_DOC_SIGNING_SECRET": document_key,
                    "RMS_WORKSPACE_DIRECTORY_URL": directory_base,
                    "RMS_WORKSPACE_PUBLISH_KEY": publish_keys[index],
                    "RMS_WORKSPACE_ACTIVATION_EXPIRES_AT": str(int(time.time()) + 3600),
                    "RMS_WORKSPACE_ACTIVATION_HASH": hashlib.sha256(codes[index].encode()).hexdigest(),
                    "RMS_DB_NAME": name, "RMS_DB_USER": user, "RMS_DB_PASSWORD": password,
                    "RMS_UPI_ID": f"test-landlord{index}@upi", "RMS_PAYMENT_SECRET": secrets.token_hex(32),
                }))
            for attempt in range(20):
                try:
                    request(directory_base, "workspaces/lookup.php?id=" + LEGACY_ID)
                    break
                except URLError:
                    if attempt == 19:
                        raise
                    time.sleep(0.2)

            request(directory_base, "workspaces/lookup.php?id=7K4M2K", expected=404)
            assert request(directory_base, "workspaces/lookup.php?id=" + LEGACY_ID.lower())["url"] == bases[1]
            request(directory_base, "workspaces/signup-directory.php", {"activation_code": "0" * 48}, expected=400)
            request(directory_base, "workspaces/signup-directory.php",
                    {"workspace": "local-test-0", "publish_key": "0" * 64}, expected=400)
            expired = {**slot_config, "local-test-0": {**slot_config["local-test-0"], "expires_at": 1}}
            slots.write_text(json.dumps(expired))
            request(directory_base, "workspaces/signup-directory.php", {"activation_code": codes[0]}, expected=400)
            slots.write_text(json.dumps(slot_config))
            auth = {"username": "owner", "password": PASSWORD}
            invites = [secrets.token_hex(24) for _ in bases]
            pending_password = secrets.token_hex(32)
            ids = []
            for index in range(2):
                signup = {**auth, "activation_code": codes[index]}
                assert request(directory_base, "workspaces/signup-directory.php",
                               {"activation_code": codes[index]}) == {"url": bases[index]}
                request(bases[1 - index], "workspaces/signup.php", signup, expected=400)
                request(bases[index], "workspaces/signup.php", {**signup, "activation_code": "0" * 48}, expected=400)
                if index == 0:
                    unavailable = {**slot_config, "local-test-0": {**slot_config["local-test-0"], "publish_hash": "0" * 64}}
                    slots.write_text(json.dumps(unavailable))
                    request(bases[index], "workspaces/signup.php", signup, expected=503)
                    request(bases[index], "auth/login.php", {**auth, "role": "admin"}, expected=503)
                    slots.write_text(json.dumps(slot_config))
                    request(bases[index], "auth/login.php", {**auth, "role": "admin"}, expected=401)
                generated = request(bases[index], "workspaces/signup.php", signup, expected=201)["id"]
                assert re.fullmatch(r"(?=.*[A-Z])(?=.*[2-9])[2-9A-HJ-NP-Z]{6}", generated)
                assert generated not in ids
                ids.append(generated)
                assert request(directory_base, "workspaces/lookup.php?id=" + generated.lower())["url"] == bases[index]
                request(directory_base, "workspaces/signup-directory.php", {"activation_code": codes[index]}, expected=400)
                request(directory_base, "workspaces/signup-directory.php", {
                    "workspace": f"local-test-{index}", "publish_key": publish_keys[index],
                    "action": "reserve_activation", "code_hash": hashlib.sha256(codes[index].encode()).hexdigest(),
                }, expected=409)
                request(bases[index], "workspaces/signup.php", signup, expected=400)
                request(bases[index], "workspaces/signup.php", {**signup, "username": "another-owner"}, expected=400)
                name = schemas[index][0]
                # Same renter ID, username, and room number prove records are resolved inside each DB.
                digest = subprocess.check_output(
                    [PHP, "-r", "echo password_hash(trim(fgets(STDIN)), PASSWORD_DEFAULT);"],
                    input=pending_password, text=True,
                ).strip()
                amount = (index + 1) * 100 + 0.01
                invite_hash = hashlib.sha256(invites[index].encode()).hexdigest()
                fingerprint = hashlib.sha256(digest.encode()).hexdigest()
                mysql(f"""USE {name};
                    INSERT INTO users (id,username,name,password,room_no,status)
                    VALUES (1,'resident','Resident {index}','{digest}',101,'active');
                    INSERT INTO resident_enrollment
                    SELECT 1,'{fingerprint}','{invite_hash}',id,DATE_ADD(NOW(),INTERVAL 1 HOUR),NULL FROM admin;
                    INSERT INTO rent VALUES (1,1,'November 2026',{amount:.2f});""")
                file_name='0'*32+'.pdf'
                category=storage/f'local-test-{index}'/'documents'
                category.mkdir(parents=True)
                contents=f'%PDF-1.4\nWorkspace {index}\n%%EOF'.encode()
                (category/file_name).write_bytes(contents)
                mysql(f"USE {name}; UPDATE users SET profile_pic='uploads/documents/{file_name}' WHERE id=1; "
                      f"INSERT INTO private_documents VALUES('local-test-{index}',1,'uploads/documents/{file_name}',"
                      f"'documents/{file_name}','{hashlib.sha256(contents).hexdigest()}')")
            # Both fixtures deliberately share the signing key, viewer IDs and private relative path.
            def read_document(base,path,token):
                try:
                    with urlopen(Request(base+'/'+path,headers={'Authorization':'Bearer '+token}),timeout=5) as response:
                        return response.status,response.read()
                except HTTPError as error:
                    return error.code,error.read()
            for index, base in enumerate(bases):
                request(base, "auth/login.php", {**auth, "username": "resident", "role": "resident"}, expected=401)
                invite = {"id": ids[index], "invite_code": invites[index], "password": PASSWORD}
                request(bases[1-index], "workspaces/claim-resident.php", invite, expected=400)
                request(base, "workspaces/claim-resident.php", {**invite, "id": ids[1-index]}, expected=400)
                assert request(base, "workspaces/claim-resident.php", invite, expected=201)["username"] == "resident"
                request(base, "workspaces/claim-resident.php", invite, expected=400)
                web = build_opener(NoRedirect(), HTTPCookieProcessor(CookieJar()))
                status, html = web_request(web, base + '/login.php')
                assert status == 200
                csrf = re.search(r'name="csrf" value="([a-f0-9]+)"', html)[1]
                status, _ = web_request(web, base + '/login.php', {**auth, 'username':'resident', 'csrf':csrf})
                assert status in (302, 303)
                status, own_guide = web_request(web, base + '/onboarding-guide.php?id=1')
                assert status == 200 and f'Resident {index}' in own_guide
                status, foreign_guide = web_request(web, bases[1-index] + '/onboarding-guide.php?id=1')
                assert status == 403 and f'Resident {1-index}' not in foreign_guide
                admin_web = build_opener(NoRedirect(), HTTPCookieProcessor(CookieJar()))
                status, html = web_request(admin_web, base + '/admin/login.php')
                assert status == 200
                csrf = re.search(r'name="csrf" value="([a-f0-9]+)"', html)[1]
                status, _ = web_request(admin_web, base + '/admin/login.php', {**auth, 'csrf':csrf})
                assert status in (302, 303)
                assert web_request(admin_web, base + '/onboarding-guide.php?id=1')[0] == 200
                status, body = web_request(admin_web, base + '/admin/messages.php?renter_id=1')
                assert status == 200 and json.loads(body)['messages'] == []
                session_csrf = json.loads(body)['csrf']
                assert web_request(admin_web, bases[1-index] + '/admin/save-bill.php', {'csrf':session_csrf})[0] == 403
                # A rejected replay clears the shared fixture session. Sign in again before each independent check.
                for form in (None, {'renter_id':1, 'message_body':'Foreign workspace'}):
                    _, html = web_request(admin_web, base + '/admin/login.php')
                    login_csrf = re.search(r'name="csrf" value="([a-f0-9]+)"', html)[1]
                    assert web_request(admin_web, base + '/admin/login.php', {**auth, 'csrf':login_csrf})[0] in (302, 303)
                    status, body = web_request(admin_web, base + '/admin/messages.php?renter_id=1')
                    assert status == 200
                    form = {**form, 'csrf':json.loads(body)['csrf']} if form else None
                    assert web_request(admin_web, bases[1-index] + '/admin/messages.php?renter_id=1', form)[0] == 403
                admin_token = request(base, "auth/login.php", {**auth, "role": "admin"})["token"]
                roster = request(base, "admin/get_renters_for_billing.php", token=admin_token)["data"]
                assert len(roster) == 1 and roster[0]["name"] == f"Resident {index}"
                request(bases[1 - index], "admin/get_renters_for_billing.php", token=admin_token, expected=403)
                resident_token = request(base, "auth/login.php", {**auth, "username": "resident", "role": "resident"})["token"]
                note = {'renter_id':1, 'message_body':f'Workspace {index} only'}
                request(base, 'admin/messages.php', note, admin_token, expected=201)
                request(bases[1-index], 'admin/messages.php?renter_id=1', token=admin_token, expected=403)
                request(bases[1-index], 'admin/messages.php', note, admin_token, expected=403)
                request(bases[1-index], 'resident/messages.php', token=resident_token, expected=403)
                assert [m['message_body'] for m in request(base, 'resident/messages.php', token=resident_token)['messages']] == [note['message_body']]
                request(base, 'resident/messages.php', {'message_body':'Received'}, resident_token, expected=201)
                assert [m['sender_role'] for m in request(base, 'admin/messages.php?renter_id=1', token=admin_token)['messages']] == ['admin', 'renter']
                profile = request(base, "resident/profile.php", token=resident_token)["data"]
                assert profile["name"] == f"Resident {index}" and int(profile["room_no"]) == 101
                doc=profile['profile_pic']
                assert read_document(base,doc,resident_token)==(200,f'%PDF-1.4\nWorkspace {index}\n%%EOF'.encode())
                assert read_document(bases[1-index],doc,resident_token)==(403,b'')
                if index==0:
                    foreign_token=request(bases[1], "auth/login.php", {**auth,"role":"admin"})['token']
                    assert read_document(bases[1],doc,foreign_token)==(403,b'')
                    first_link=doc
                else:
                    assert read_document(base,first_link,resident_token)==(403,b'')
                assert int(mysql(f"SELECT COUNT(*) FROM {schemas[1-index][0]}.document_access_logs WHERE action='DENIED'").splitlines()[-1])>0
                ledger = request(base, "resident/ledger.php", token=resident_token)
                assert len(ledger["bills"]) == 1 and ledger["due"] == f"{(index + 1) * 100}.01"
                assert ledger["payee"] == f"test-landlord{index}@upi"
                request(bases[1 - index], "resident/profile.php", token=resident_token, expected=403)
                request(bases[1 - index], "resident/ledger.php", token=resident_token, expected=403)
                request(bases[1 - index], "resident/update_profile.php", {"name": "Cross-workspace change"},
                        token=resident_token, expected=403)
                login = request(base, "auth/login.php", {**auth, "username": "resident", "role": "resident"})
                rotated = request(base, "auth/refresh.php", {"refresh_token": login["refresh_token"]})
                assert rotated["token"] != login["token"] and rotated["expires_in"] == 1200
                request(base, "auth/refresh.php", {"refresh_token": login["refresh_token"]}, expected=401)
                request(base, "resident/profile.php", token=rotated["token"], expected=401)
                request(base, "auth/refresh.php", {"refresh_token": rotated["refresh_token"]}, expected=401)
                independent = request(base, "auth/login.php", {**auth, "username":"resident", "role":"resident"})
                access_hash = hashlib.sha256(independent['token'].encode()).hexdigest()
                mysql(f"USE {schemas[index][0]}; UPDATE api_sessions SET expires_at=NOW()-INTERVAL 1 SECOND WHERE token_hash='{access_hash}'")
                request(base, "auth/logout.php", {"refresh_token":independent["refresh_token"]}, independent["token"])
                request(base, "auth/refresh.php", {"refresh_token":independent["refresh_token"]}, expected=401)
                request(bases[1-index], "auth/refresh.php", {"refresh_token": rotated["refresh_token"]}, expected=403)
                request(base, "resident/profile.php", token=login["token"], expected=401)
                mysql(f"USE {schemas[index][0]}; UPDATE users SET status='inactive' WHERE id=1;")
                request(base, "auth/login.php", {**auth, "username": "resident", "role": "resident"}, expected=401)
                request(base, "resident/profile.php", token=rotated["token"], expected=401)
                request(base, "auth/refresh.php", {"refresh_token": rotated["refresh_token"]}, expected=401)
                assert f"{(index + 1) * 100}.01" in mysql(f"USE {schemas[index][0]}; SELECT rent_amount FROM rent WHERE user_id=1;")
                # A pre-issued fixture OTP exercises the web flow without sending email.
                schema = schemas[index][0]
                otp = str(secrets.randbelow(900000) + 100000)
                otp_hash = subprocess.check_output([PHP, '-r', 'echo password_hash(trim(fgets(STDIN)),PASSWORD_BCRYPT);'],
                                                   input=otp, text=True)
                mysql(f"USE {schema}; UPDATE users SET email='fixture@example.invalid',status='active' WHERE id=1; "
                      f"INSERT INTO resident_recovery_codes(resident_id,otp_hash,expires_at) VALUES(1,'{otp_hash}',NOW()+INTERVAL 15 MINUTE)")
                recovery = build_opener(NoRedirect(), HTTPCookieProcessor(CookieJar()))
                url = base + '/forgot-password.php'
                _, html = web_request(recovery, url)
                csrf = re.search(r'name="csrf" value="([a-f0-9]+)"', html)[1]
                web_request(recovery, url, dict(csrf=csrf, send_otp='1', username='resident'))
                _, html = web_request(recovery, url, dict(csrf=csrf, verify_otp='1', otp=otp))
                assert 'Code verified.' in html
                reset = dict(csrf=csrf, reset_password='1', new_password='Fixture password 43', confirm_password='Fixture password 43')
                foreign = schemas[1-index][0]
                before = mysql(f'USE {foreign}; SELECT password FROM users WHERE id=1')
                assert web_request(recovery, bases[1-index] + '/forgot-password.php', reset)[0] == 403
                assert mysql(f'USE {foreign}; SELECT password FROM users WHERE id=1') == before
                assert 'Password updated successfully!' in web_request(recovery, url, reset)[1]
                assert mysql(f'USE {schema}; SELECT COUNT(*) FROM resident_recovery_codes').strip().endswith('0')
                assert 'Password updated successfully!' not in web_request(recovery, url, reset)[1]
                recovery_test = r"""
                require 'website/backend/includes/admin_recovery.php';
                require 'website/backend/includes/api_auth.php';
                $conn = new mysqli('127.0.0.1','root','',getenv('TEST_SCHEMA'),(int)getenv('TEST_PORT'));
                $id = (int)$conn->query('SELECT id FROM admin')->fetch_row()[0];
                $secret = auth_issue_admin_reset($conn,$id);
                $conn->query('UPDATE admin_password_resets SET expires_at=DATE_SUB(NOW(),INTERVAL 1 SECOND),issued_at=DATE_SUB(NOW(),INTERVAL 2 MINUTE)');
                try {
                    auth_complete_admin_reset($conn,$id,$secret,'Replacement test password');
                    throw new RuntimeException('Expired recovery code accepted.');
                } catch (InvalidArgumentException $expected) {}
                $fresh = auth_issue_admin_reset($conn,$id);
                auth_complete_admin_reset($conn,$id,$fresh,'Replacement test password');
                try {
                    auth_complete_admin_reset($conn,$id,$fresh,'Another test password');
                    throw new RuntimeException('Recovery code reused.');
                } catch (InvalidArgumentException $expected) {}
                """
                subprocess.run([PHP, "-r", recovery_test], check=True, cwd=ROOT,
                               env={**os.environ, "TEST_SCHEMA": schemas[index][0], "TEST_PORT": DB_PORT})
                request(base, "admin/get_renters_for_billing.php", token=admin_token, expected=401)
            with closing(sqlite3.connect(registry)) as store:
                assert store.execute('SELECT COUNT(*) FROM activation_codes WHERE redeemed_at IS NOT NULL').fetchone()[0] == 2
                # Simulate the central confirmation being lost after a committed tenant signup.
                store.execute('UPDATE activation_codes SET redeemed_at=NULL WHERE workspace=?', ('local-test-0',))
                store.commit()
            request(bases[0], "workspaces/signup.php", {**auth, "activation_code": codes[0]}, expected=400)
            request(directory_base, "workspaces/signup-directory.php", {"activation_code": codes[0]}, expected=400)
            with closing(sqlite3.connect(registry)) as store:
                assert store.execute('SELECT COUNT(*) FROM activation_codes WHERE redeemed_at IS NOT NULL').fetchone()[0] == 2
                store.execute('DELETE FROM login_attempts')
                store.commit()
            bad = {**auth, "password": "wrong", "role": "admin"}
            good = {**auth, "password": "Replacement test password", "role": "admin"}
            for index in (0, 1, 0, 1):
                request(bases[index], "auth/login.php", bad, expected=401)
            assert request(bases[0], "auth/login.php", good)["status"] == "success"
            request(bases[1], "auth/login.php", bad, expected=401)
            for base in bases:
                assert request(base, "auth/login.php", good, expected=429)["message"] == "Too many sign-in attempts. Try again in 15 minutes."
            with closing(sqlite3.connect(registry)) as store:
                assert store.execute('SELECT COUNT(*) FROM login_attempts').fetchone()[0] == 5
                store.execute('UPDATE login_attempts SET attempted_at = attempted_at - 901')
                store.commit()
            assert request(bases[1], "auth/login.php", good)["status"] == "success"
            for index in range(6):
                response = request(directory_base, "workspaces/signup-directory.php", {
                    "workspace": "local-test-0", "publish_key": publish_keys[0], "action": "admit_login",
                    "ip_key": hashlib.sha256(str(index).encode()).hexdigest(), "account_key": "a" * 64,
                })
                assert (response["ticket"] is not None) == (index < 5)
            other_workspace = request(directory_base, "workspaces/signup-directory.php", {
                "workspace": "local-test-1", "publish_key": publish_keys[1], "action": "admit_login",
                "ip_key": hashlib.sha256(b"other workstation").hexdigest(), "account_key": "a" * 64,
            })
            assert other_workspace["ticket"] is not None
            print("Central cross-workspace lockout, window expiry, account lockout, activation redemption, and workspace isolation passed.")
        finally:
            for proc in servers:
                proc.terminate()
                proc.wait(timeout=5)
            for name, user in schemas:
                mysql(f"DROP DATABASE {name}; DROP USER '{user}'@'127.0.0.1';")


if __name__ == "__main__":
    main()
