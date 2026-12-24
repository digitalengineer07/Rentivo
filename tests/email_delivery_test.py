"""Run with python -B tests/email_delivery_test.py. Disposable DB, Apache and loopback SMTP."""
import re
import time
from concurrent.futures import ThreadPoolExecutor
import requests
import local_landlords_test as fixture
from five_landlords_test import field


def check(local, base):
    assert base == 'http://127.0.0.1:18790' and int(local.LOCAL[2].split('=')[1]) > 1024
    assert local.LOCAL[2] not in ('--port=3306', '--port=3308')
    for _ in range(120):
        try:
            fixture.urlopen(base,timeout=1).close()
            break
        except OSError:
            time.sleep(.1)
    envelopes = []
    outcome = None

    def capture(recipients,raw):
        if b'New Bill Generated' in raw:
            envelopes.append(recipients)
            return outcome

    password = 'Synthetic account test 42!'
    post = fixture.post

    def verify(email, role):
        start = post(18790,'workspaces/verify',dict(email=email))
        otp = re.search(rb'verification(?: code is |: )(\d{6})', messages[-1])[1].decode()
        return post(18790,'workspaces/verify',dict(challenge=start['challenge'],otp=otp,role=role))

    def login(email,role):
        web = requests.Session()
        web.trust_env = False
        page = base+'/sign-in.php'
        result = web.post(page,data=dict(portal='1',csrf=field(web.get(page).text,'csrf'),
            login='1',role=role,email=email,password=password))
        assert result.url.endswith('/dashboard.php'),result.url
        return web

    accounts = []
    with fixture.loopback_smtp(capture) as messages:
        for i in (1,2):
            owner = f'owner{i}@example.test'
            resident = f'resident{i}@example.test'
            v = verify(owner,'admin')
            url = v['url']
            tenant = 18790+i
            assert url == base+f'/t/{i}'
            code = post(tenant,'workspaces/mobile-signup',dict(role='admin',activation_code=v['activation_code'],
                name=f'Owner {i}',phone=str(9123456700+i),dob='1990-01-02',property=f'Court {i}',
                location='Delhi',floors='5',residents='10',password=password),201)['id']
            token = post(tenant,'auth/login',dict(role='admin',email=owner,password=password))['token']
            web = login(owner,'admin')
            page = url+'/admin/email-delivery.php'
            empty = web.get(page)
            assert empty.status_code==200 and 'No bill emails yet' in empty.text,(empty.status_code,empty.text[-500:])
            grant = verify(resident,'resident')['grant']
            post(tenant,'workspaces/mobile-signup',dict(role='resident',grant=grant,landlord=code,
                name=f'Resident {i}',phone=str(9876000000+i),room='201',password=password),201)
            uid = int(post(tenant,'auth/login',dict(role='resident',email=resident,password=password))['user']['id'])
            setup = url+f'/admin/resident-billing-setup.php?id={uid}'
            result = web.post(setup,data=dict(csrf=field(web.get(setup).text,'csrf'),rent='10000',
                maintenance='500.25',deposit='10000',joining='2025-01-01',meter='500',
                received='10000',method='Cash',receipt=f'TEST-SETUP-{i}'))
            assert 'Billing setup saved successfully' in result.text
            for m,outcome in enumerate([None,'reject','lose_ack','reject'],1):
                post(tenant,'admin/mobile_save_bill',dict(user_id=uid,bill_month=f'2025-{m:02}',
                    bill_date=f'2025-{m:02}-28',previous_reading=499+m,current_reading=500+m,
                    rent_amount='10000',maintenance='500.25',rate_per_unit='8.00',extra_charges='',dues=''),200,token)
            # Model the final failure without waiting through four exponential backoffs.
            local.sql(f"""INSERT INTO rentivo.shared_accounting_events(tenant_id,user_id,actor_id,reference,event_type,detail)
                SELECT tenant_id,user_id,0,reference,'bill_email_failed',JSON_OBJECT('attempt',5,'reason','mail_transport_failed')
                FROM rentivo.shared_accounting_events WHERE tenant_id={i} AND event_type='bill_email_retry' ORDER BY id DESC LIMIT 1""")
            report = web.get(page)
            assert report.status_code==200 and 'no-store' in report.headers['Cache-Control'],report.status_code
            assert resident in report.text and f'resident{3-i}@example.test' not in report.text
            assert report.text.count('<article class="mail-grid mail-row">')==4
            for status in ['sent','failed','review','pending']:
                view = web.get(page,params={'status':status,'q':'201'}).text
                assert view.count('<article class="mail-grid mail-row">')==1 and f'mail-state mail-{status}' in view,status
                assert ('data-failure=' in view)==(status=='failed')
            assert 'No matching emails' in web.get(page,params={'q':'missing'}).text
            failure = int(re.search('data-failure="([0-9]+)"',report.text)[1])
            accounts.append((web,page,dict(failure_id=failure,confirm='retry',csrf=field(report.text,'csrf')),uid))
            assert login(resident,'resident').get(page,allow_redirects=False).status_code in (302,403)
        print('Two workspaces, overlapping flats, four statuses, search, empty state and resident denial passed')
        (a,page,data,uid),(b,other,foreign,_) = accounts
        assert envelopes==[('resident1@example.test',)]*4+[('resident2@example.test',)]*4,envelopes
        envelopes.clear()
        outcome = None
        assert a.get(page,params=data | {'csrf':''}).status_code==200
        assert a.post(page,data=dict(data,csrf='bad')).status_code==403
        assert a.post(page,data=dict(data,confirm='')).status_code==400
        assert 'no longer available' in a.post(page,data=dict(data,failure_id=foreign['failure_id'])).text
        for event in ('sent','review','retry'):
            event_id = local.sql(f"SELECT id FROM rentivo.shared_accounting_events WHERE tenant_id=1 AND event_type='bill_email_{event}' LIMIT 1")
            assert 'no longer available' in a.post(page,data=dict(data,failure_id=event_id)).text
        assert envelopes==[]
        print('GET, invalid CSRF, missing confirmation, foreign and non-failed events could not send')
        outcome = 'reject'
        assert 'Delivery failed again' in a.post(page,data=data).text
        stale = a.post(page,data=data).text
        assert 'no longer available' in stale and len(envelopes)==1 and '6 attempts' in stale
        latest = re.search('data-failure="([0-9]+)"',stale)[1]
        outcome = None
        second = login('owner1@example.test','admin')
        def retry(client):
            csrf = field(client.get(page).text,'csrf')
            return client.post(page,data=dict(data,csrf=csrf,failure_id=latest,email='other@example.test')).text
        with ThreadPoolExecutor(max_workers=2) as pool:
            results = list(pool.map(retry,[a,second]))
        assert envelopes==[('resident1@example.test',)]*2,envelopes
        assert sum('accepted the bill email' in html for html in results)==1
        assert sum('no longer available' in html for html in results)==1
        assert 'data-failure=' not in a.get(page).text and '7 attempts' in a.get(page).text
        assert local.sql(f"""SELECT COUNT(*) FROM rentivo.shared_accounting_events WHERE tenant_id=1
            AND event_type='bill_email_sent' AND actor_id>0 AND JSON_VALUE(detail,'$.manual_retry_of')={latest}""")=='1'
        print('Single manual attempt, stale resubmit, concurrent sessions, exact recipient and admin audit passed')
        local.sql("UPDATE rentivo.shared_users SET email='changed@example.test' WHERE tenant_id=2")
        assert 'data-failure=' not in b.get(other).text
        assert 'No email was sent' in b.post(other,data=foreign).text
        assert 'mail-state mail-cancelled' in b.get(other).text and len(envelopes)==2
        print('Changed-address retry cancelled without sending')


if __name__ == '__main__':
    fixture.main(check)
