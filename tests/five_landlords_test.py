"""Disposable Rentivo integration test. Run from repository root with python -B."""
import os
import json
from concurrent.futures import ThreadPoolExecutor
from email import policy
from email.parser import BytesParser
from collections import Counter
from datetime import date
import re
import subprocess
import time
from decimal import Decimal
import requests
import local_landlords_test as fixture


def field(page, key):
    match = re.search(f'name="{key}" value="([^"]+)"', page)
    assert match, (key, re.findall('<title>(.*?)</title>', page))
    return match[1]


def money(paise):
    return f'{Decimal(paise)/100:.2f}'


class BillInbox:
    def __init__(self):
        self.expected = {}
        self.rejected = Counter()
        self.delivered = Counter()
        self.problems = []

    def receive(self, recipients, raw):
        msg = BytesParser(policy=policy.default).parsebytes(raw)
        if not str(msg['Subject']).startswith('New Bill Generated'):
            return
        to = tuple(a.addr_spec for a in msg['To'].addresses)
        key = (to[0], str(msg['Subject'])) if len(to) == 1 else None
        if recipients != to or msg['Cc'] or msg['Bcc'] or key not in self.expected:
            self.problems.append(('recipient', recipients, key))
            return 'reject'
        n, period, display, url, mode = self.expected[key]
        body = msg.get_body().get_content()
        if not (f'Resident {n},' in body and period in body and display in body
                and f"href='{url}/login.php'" in body and 'succorkart' not in body):
            self.problems.append(('wrong bill', key))
            return 'reject'
        # Each resident experiences a real SMTP rejection on their fifth bill.
        if period == 'May 2025' and not self.rejected[key]:
            self.rejected[key] += 1
            return 'reject'
        self.delivered[key] += 1


def retry_test(local, port, inbox):
    env = dict(os.environ, ACCOUNTING_TEST_PORT=port, RMS_RETRY_FIXTURE_DIR=str(local.PRIVATE))
    def worker(action):
        return json.loads(subprocess.check_output(
            [local.PHP,'tools/local_bill_retries.php','--fixture-'+action],env=env,timeout=120))
    assert len(inbox.rejected) == 50 and sum(inbox.delivered.values()) == 200
    assert not inbox.problems, inbox.problems
    assert local.sql("SELECT COUNT(*) FROM rentivo.shared_accounting_events WHERE event_type='bill_email_retry'") == '50'
    # Wait for the actual one-minute backoff without rewriting any queue records.
    deadline = time.monotonic()+75
    while True:
        summary = worker('check')
        assert summary['workspaces'] == 5 and not summary['errors'],summary
        if summary['eligible'] == 50:
            break
        assert time.monotonic() < deadline,summary
        time.sleep(2)
    with ThreadPoolExecutor(max_workers=2) as pool:
        workers = list(pool.map(worker,['run','run']))
    assert not any(w['errors'] for w in workers),workers
    assert worker('run')['eligible'] == 0
    assert not inbox.problems,inbox.problems
    assert inbox.delivered == Counter({k:1 for k in inbox.expected}),inbox.delivered
    assert len(inbox.delivered) == 250
    assert local.sql("""SELECT COUNT(*) FROM (SELECT tenant_id, user_id, reference FROM rentivo.shared_accounting_events
        WHERE event_type='bill_email_sent' GROUP BY tenant_id,user_id,reference HAVING COUNT(*)=1) unique_mail""") == '250'
    print('50 SMTP rejections retried, two simultaneous workers and a repeat scan, 250 unique accepted envelopes')


def run(local, base, messages, inbox):
    counts = Counter()
    port = local.LOCAL[2].split('=')[1]
    assert int(port) > 1024 and port not in ('3306','3308') and base == 'http://127.0.0.1:18790'
    for suite in ['accounting_database','enrollment_database']:
        subprocess.run([local.PHP, f'tests/{suite}_test.php'], check=True,
                       env=dict(os.environ, ACCOUNTING_TEST_PORT=port))
    for _ in range(120):
        try:
            fixture.urlopen(base, timeout=1).close()
            break
        except OSError:
            time.sleep(.1)
    password = 'Synthetic account test 42!'
    post = fixture.post

    def verify(email, role):
        start = post(18790,'workspaces/verify',dict(email=email))
        message=messages[-1].decode().replace('verification code is ','verification: ')
        otp = re.search(r'verification: (\d{6})', message)[1]
        return post(18790,'workspaces/verify',dict(challenge=start['challenge'],otp=otp,role=role))

    codes = set()
    expected_notices = {}
    previous = None
    accounts = []
    errors = []
    for i in range(1,6):
        email = f'owner{i}@example.test'
        v = verify(email,'admin')
        url = v['url']
        assert url == base + f'/t/{i}'
        tenant = 18790+i
        owner = post(tenant,'workspaces/mobile-signup',dict(role='admin',activation_code=v['activation_code'],
            name=f'Owner {i}',phone=str(9123456700+i),dob='1990-01-02',property=f'Court {i}',
            location='Delhi',floors='5',residents='10',password=password),201)
        code = owner['id']
        assert code not in codes
        codes.add(code)
        token = post(tenant,'auth/login',dict(role='admin',email=email,password=password))['token']
        web = requests.Session()
        web.trust_env = False
        login = base+'/sign-in.php'
        logged = web.post(login,data=dict(portal='1',csrf=field(web.get(login).text,'csrf'),
            login='1',role='admin',email=email,password=password))
        assert logged.url == url+'/admin/dashboard.php', logged.url
        cash = rents = outstanding = deposits = 0
        for j in range(10):
            n = i*100+j
            email = f'resident{n}@example.test'
            grant = verify(email,'resident')['grant']
            post(tenant,'workspaces/mobile-signup',dict(role='resident',grant=grant,landlord=code,
                 name=f'Resident {n}',phone=str(9876000000+n),room=str(201+j),password=password),201)
            assert post(18790,'workspaces/email-lookup',dict(role='resident',email=email))['url']==url
            resident = post(tenant,'auth/login',dict(role='resident',email=email,password=password))
            uid = int(resident['user']['id'])
            rent = 1000000+n
            setup = url+f'/admin/resident-billing-setup.php?id={uid}'
            opening = 0 if j==0 else 500
            result = web.post(setup,data=dict(csrf=field(web.get(setup).text,'csrf'),rent=money(rent),
                maintenance='500.25',deposit=money(rent),joining='2025-01-01',meter=str(opening),
                received=money(rent*(1+j%2)),method='Cash',receipt=f'TEST-SETUP-{n}'))
            assert 'Billing setup saved successfully' in result.text, (n,re.findall('alert[^>]*>(.*?)<',result.text))
            ledger = url+'/api/resident/ledger.php'
            headers = {'Authorization':'Bearer '+resident['token']}

            def due():
                return web.get(ledger,headers=headers).json()['due']

            assert due()=='0.00', (n,due())
            total = paid = 0
            webIDs = []
            expected_notices[(i,uid)] = []
            reader = requests.Session()
            reader.trust_env=False
            entered=reader.post(login,data=dict(portal='1',csrf=field(reader.get(login).text,'csrf'),login='1',role='resident',email=email,password=password))
            assert entered.url.endswith('/renter/dashboard.php'),entered.url
            csrf = field(web.get(url+'/admin/tenancies.php').text,'csrf')

            for m in range(1,6):
                units = 0 if j==0 and m==1 else 10+j
                extra = 0 if m == 1 else m
                amount = rent+50025+units*800+extra
                total += amount
                payload = dict(user_id=uid,bill_month=f'2025-{m:02}',bill_date=f'2025-{m:02}-28',
                    previous_reading=opening,current_reading=opening+units,
                    rent_amount=money(rent),maintenance='500.25',rate_per_unit='8.00',extra_charges=money(extra) if extra else '',dues='')
                if m==1:
                    post(tenant,'admin/mobile_save_bill',dict(payload,current_reading='501.9'),400,token)
                mode = 'web' if (n+m)%2 else 'mobile'
                open_paise = amount - (12345 if m == 5 and j%5 == 4 else 0)
                display = f'₹{Decimal(open_paise)/100:,.2f}'
                period = date(2025,m,1).strftime('%B %Y')
                key = (email,f'New Bill Generated - {period} - MalikSync')
                inbox.expected[key] = (n,period,display,url,mode)
                messages.clear()
                if mode == 'web':
                    bill = web.post(url+'/admin/save-bill.php',data=dict(payload,csrf=csrf)).json()
                    assert bill['success'], bill
                else:
                    bill = post(tenant,'admin/mobile_save_bill',payload,token=token)
                counts[mode+'_created'] += 1
                assert not inbox.problems,inbox.problems
                assert bill.get('email_status') == ('retry' if m == 5 else 'sent'),bill
                assert len(messages) == int(m != 5), (mode,n,m,bill,len(messages))
                webIDs.append(int(bill['bill_id']))
                expected_notices[(i,uid)].append((period,display))
                opening += units
                assert Decimal(bill['total_amount'])==Decimal(money(amount)), bill
                if m==1:
                    post(tenant,'admin/mobile_save_bill',payload,400,token)
                    assert len(messages) == 1, 'Duplicate bill request resent a notification'
                if m==4:
                    assert due()==money(total), (n,due(),money(total))
                    paid = [0,1,amount+12500,total,total+12345][j%5]
                    if paid:
                        payments = url+'/admin/manage-payments.php'
                        page = web.get(payments).text
                        data = dict(csrf=field(page,'csrf'),payment_request_id=field(page,'payment_request_id'),
                            add_manual_payment='1',user_id=uid,amount=money(paid),payment_mode='Cash')
                        receipt = web.post(payments,data=data)
                        assert 'Receipt posted to open invoices' in receipt.text, (n,re.findall('alert[^>]*>(.*?)<',receipt.text))
                        web.post(payments,data=data)
                expected = money(max(0,total-paid))
                assert due()==expected, (n,m,expected,due())
            cash += rent*(1+j%2)+paid
            deposits += rent
            rents += rent*(j%2)
            outstanding += total-paid
            remaining = paid
            invoices = [b for b in web.get(ledger,headers=headers).json()['bills'] if b['type']=='electricity']
            assert len(invoices)==5
            invoices.sort(key=lambda row: row['period'])
            assert [int(b['id']) for b in invoices]==webIDs
            for bid in webIDs:
                inv=reader.get(url+f'/renter/invoice.php?id={bid}')
                assert inv.status_code==200 and f'Resident {n}' in inv.text
                counts['owner_invoice']+=1
                if previous is not None and previous[0]==i:
                    assert previous[1].get(url+f'/renter/invoice.php?id={bid}').status_code==404
                    counts['other_denied']+=1
            previous=(i,reader)
            feed = reader.get(url+'/api/resident/get_notifications.php?user_id=9999', headers=headers).json()
            alerts = [r['message'] for r in reversed(feed['data']) if r['type']=='bill']
            assert len(alerts) == 5
            for msg,(period,display) in zip(alerts,expected_notices[(i,uid)]):
                assert period in msg and display in msg, (n,msg,display)
                counts['mobile_alert'] += 1
            periods = local.sql(f"""SELECT GROUP_CONCAT(rent_month ORDER BY id)
                FROM rentivo.shared_electricity WHERE tenant_id={i} AND user_id={uid}""")
            assert periods == ','.join(f'2025-{month+j%2:02}' for month in range(1,6)), periods
            for month, invoice in enumerate(invoices,1):
                power = 0 if j==0 and month==1 else (10+j)*800
                charge = rent+50025+power+(month if month > 1 else 0)
                rents += min(rent,max(0,remaining-power))
                if invoice['period']!=f'2025-{month:02}' or invoice['due']!=money(max(0,charge-remaining)):
                    errors.append((n,month,invoice,money(max(0,charge-remaining))))
                remaining = max(0,remaining-charge)
            accounts.append((ledger,headers,expected))
        dashboard = web.get(url+'/api/admin/dashboard_stats.php',headers={'Authorization':'Bearer '+token})
        stats = dashboard.json()['data']
        assert stats['residents']==10
        assert stats['trendCash'] is None
        for key, value in dict(totalDues=outstanding,cashReceived=cash,rentCollected=rents,
                               depositReceipts=deposits,walletBalance=0,totalRevenue=cash-deposits).items():
            if Decimal(str(stats[key]))!=Decimal(money(value)):
                errors.append((i,key,stats[key],money(value)))
        # Change one synthetic resident only, then restore it for the final login checks.
        where = f"WHERE tenant_id={i} AND id={uid}"
        local.sql(f"UPDATE rentivo.shared_users SET status='inactive' {where}")
        inactive = web.get(dashboard.url,headers={'Authorization':'Bearer '+token}).json()['data']
        assert inactive['residents']==9 and inactive['totalDues']==stats['totalDues']
        local.sql(f"UPDATE rentivo.shared_users SET status='active' {where}")
        print(i,'expected cash, rent, dues',money(cash),money(rents),money(outstanding),'errors',errors[:2])
        print('Passed landlord',i,'10 residents, 50 bills',flush=True)
    for ledger, headers, expected in accounts:
        assert requests.get(ledger,headers=headers).json()['due']==expected
        for i in range(1,6):
            other = base+f'/t/{i}/api/resident/ledger.php'
            if other!=ledger:
                assert requests.get(other,headers=headers).status_code in (401,403)
    print('50 final balances and 200 cross-workspace ledger denials passed')
    retry_test(local,port,inbox)
    for key in inbox.delivered:
        counts[inbox.expected[key][-1]+'_email'] += 1
    notices=local.sql("SELECT tenant_id,user_id,COUNT(*) FROM rentivo.shared_app_notifications WHERE type='bill' GROUP BY tenant_id,user_id")
    actual={(int(i),int(u)):int(c) for i,u,c in (line.split() for line in notices.splitlines())}
    assert actual == {key:len(rows) for key,rows in expected_notices.items()}
    assert local.sql("SELECT COUNT(*) FROM rentivo.shared_accounting_events WHERE event_type='bill_email_sent'")=='250'
    print('250 notifications matched all residents and 250 email acceptances logged')
    print('Results',counts)
    assert not errors, (len(errors),errors[:5])


if __name__ == '__main__':
    def check(local,base):
        inbox = BillInbox()
        with fixture.loopback_smtp(inbox.receive) as messages:
            run(local,base,messages,inbox)
    fixture.main(check)
