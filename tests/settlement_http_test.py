"""Exercise real OTP mail, approvals and departure accounting on disposable loopback services."""
import re
import sqlite3
import time
from email import policy
from email.parser import BytesParser
import requests
import local_landlords_test as fixture
from five_landlords_test import field

post = fixture.post
password = 'Synthetic account test 42!'


def run(local, base):
    assert base == 'http://127.0.0.1:18790' and local.LOCAL[2] != '--port=3306'
    web = requests.Session()
    web.trust_env = False
    for _ in range(150):
        try:
            web.get(base, timeout=(1,10)).raise_for_status()
            break
        except (requests.ConnectionError, requests.Timeout):
            time.sleep(.1)
    else:
        raise RuntimeError('Loopback test server unavailable')
    fixture.smtp_signup()
    with fixture.loopback_smtp() as inbox:
        def latest(recipient, subject):
            message = BytesParser(policy=policy.default).parsebytes(inbox[-1])
            assert message['To'].addresses[0].addr_spec == recipient
            assert str(message['Subject']).startswith(subject)
            return message.get_body().get_content()

        def issue(email):
            before = len(inbox)
            response = post(18790, 'workspaces/verify', dict(email=email))
            assert response['delivery']=='email' and len(inbox)==before+1 and email.encode() in inbox[-1]
            otp = re.search(r'code is (\d{6})',latest(email,'Verify your MalikSync email'))[1]
            return dict(challenge=response['challenge'],otp=otp,role='resident')

        def verify(data, status=200):
            return post(18790, 'workspaces/verify', data, status)

        old = issue('renew@example.test')
        new = issue('renew@example.test')
        verify(old,400)
        assert verify(new)['grant']
        verify(new,400)
        expired = issue('expired@example.test')
        with sqlite3.connect(local.PRIVATE/'directory.sqlite') as db:
            db.execute('UPDATE verification SET issued=issued-601 WHERE id=?',(expired['challenge'],))
        verify(expired,400)
        locked = issue('attempts@example.test')
        for _ in range(5):
            verify(dict(locked,otp=f"{(int(locked['otp'])+1)%1000000:06}"),400)
        verify(locked,400)
        print('SMTP resend invalidation, consumption, expiry and attempt cap passed')
        email = 'owner@example.test'
        v = verify(dict(issue(email),role='admin'))
        url = v['url']
        assert url == base+'/t/1'
        owner = post(18791,'workspaces/mobile-signup',dict(role='admin',activation_code=v['activation_code'],
            name='Test Owner',phone='9123456700',dob='1990-01-02',property='Test Court',
            location='Delhi',floors='5',residents='10',password=password),201)
        token = post(18791,'auth/login',dict(role='admin',email=email,password=password))['token']
        login = base+'/sign-in.php'
        logged = web.post(login,data=dict(portal='1',csrf=field(web.get(login).text,'csrf'),
            login='1',role='admin',email=email,password=password))
        assert logged.url == url+'/admin/dashboard.php'
        reset = requests.Session()
        reset.trust_env = False
        recover = login+'?mode=recover'
        reset_form = reset.post(recover,data=dict(csrf=field(reset.get(recover).text,'csrf'),
            recover='1',role='admin',email=email))
        otp = re.search(r'code is (\d{6})',latest(email,'Reset your MalikSync password'))[1]
        with sqlite3.connect(local.PRIVATE/'directory.sqlite') as db:
            challenge = db.execute('SELECT id FROM verification WHERE email=? AND attempts<5',(email,)).fetchone()[0]
        verify(dict(challenge=challenge,otp=otp,role='resident'),400)
        verified = reset.post(login+'?mode=recover-verify',data=dict(csrf=field(reset_form.text,'csrf'),
            recover_verify='1',otp=otp))
        assert 'name="confirm_password"' in verified.text
        print('Recovery OTP accepted only in recovery flow')
        for n in range(5):
            email = f'occupant{n}@example.test'
            grant = verify(issue(email))['grant']
            post(18791,'workspaces/mobile-signup',dict(role='resident',grant=grant,landlord=owner['id'],
                name=f'Resident {n}',phone=str(9876000000+n),room=str(201+n),password=password),201)
            resident = post(18791,'auth/login',dict(role='resident',email=email,password=password))
            uid = int(resident['user']['id'])
            setup = url+f'/admin/resident-billing-setup.php?id={uid}'
            csrf = field(web.get(setup).text,'csrf')
            premature = web.post(url+'/admin/ajax_move_out.php',data=dict(csrf_token=csrf,user_id=uid,
                                  move_out_date='2025-01-31')).json()
            assert not premature['success'] and 'billing setup' in premature['error']
            result = web.post(setup,data=dict(csrf=csrf,rent='10000',maintenance='500',deposit='10000',
                joining='2025-01-01',meter='500',received='10000' if n in (1,4) else '20000',
                method='Cash',receipt=f'TEST-SETUP-{n}'))
            assert 'Billing setup saved successfully' in result.text
            def ledger():
                return web.get(url+'/api/resident/ledger.php',headers={'Authorization':'Bearer '+resident['token']})
            def move(day, key=csrf):
                return web.post(url+'/admin/ajax_move_out.php',data=dict(csrf_token=key,user_id=uid,move_out_date=day))
            def action(form, status=200):
                return post(18791,'admin/tenancies',dict(form,resident=uid),status,token)
            def statement():
                data = web.get(url+'/api/admin/tenancies.php',headers={'Authorization':'Bearer '+token}).json()
                return next(row for row in data['departures'] if int(row['id'])==uid)
            assert move('2025-01-31','invalid').status_code==403
            assert not move('2024-12-31').json()['success']
            assert not move('2025-03-31').json()['success']
            departure = '2025-01-31'
            if n==4:
                post(18791,'admin/mobile_save_bill',dict(user_id=uid,bill_month='2025-01',bill_date=departure,
                    previous_reading=500,current_reading=501,rent_amount='10000',maintenance='500',rate_per_unit='8'),token=token)
                post(18791,'resident/ledger',dict(utr='123456789111',amount='10508.00'),token=resident['token'])
                entry = ledger().json()['claims'][0]['id']
            if n==0:
                post(18791,'admin/mobile_save_bill',dict(user_id=uid,bill_month='2025-01',bill_date='2025-01-31',
                    previous_reading=500,current_reading=501,rent_amount='10000',maintenance='500',rate_per_unit='8'),token=token)
                assert not move(departure).json()['success']
                departure = '2025-02-28'
                renter = requests.Session()
                renter.trust_env = False
                home = renter.post(login,data=dict(portal='1',csrf=field(renter.get(login).text,'csrf'),
                    login='1',role='resident',email=email,password=password))
                assert home.url.endswith('renter/dashboard.php'),home.url
                request = dict(csrf=field(home.text,'csrf'),submit_payment_notif='1',bill_type='total',
                               payment_method='Settlement',amount='100.00')
                renter.post(url+'/renter/process_payment.php',data=request,allow_redirects=False)
                assert not ledger().json()['claims']
                claim = dict(utr='987654321012',amount='2500.01')
                def submit(payload=claim, status=200):
                    return post(18791,'resident/ledger',payload,status,resident['token'])
                def decide(entry, decision, key=csrf):
                    return web.post(url+'/admin/payment-verifications.php',
                        data=dict(csrf=key,id=entry,action=decision,admin_note='Test decision'))
                cash = dict(request,payment_method='Cash')
                for _ in range(2):
                    assert renter.post(url+'/renter/process_payment.php',data=cash,allow_redirects=False).status_code==302
                entries = ledger().json()['claims']
                assert len(entries)==1 and entries[0]['status']=='Pending'
                decide(entries[0]['id'],'reject')
                submit(dict(claim,amount='10508.01'),422)
                ref = submit()['reference']
                assert submit()['reference']==ref
                claims = ledger().json()['claims']
                assert len(claims)==2 and claims[0]['status']=='Pending'
                entry = claims[0]['id']
                assert decide(entry,'approve','bad').status_code==403
                assert ledger().json()['claims'][0]['status']=='Pending'
                decide(entry,'reject')
                assert 'Test decision' in latest(email,'Payment Rejected')
                assert ledger().json()['claims'][0]['status']=='Rejected' and ledger().json()['due']=='10508.00'
                assert submit()['reference']!=ref
                entry = ledger().json()['claims'][0]['id']
                mail_count = len(inbox)
                decide(entry,'approve')
                decide(entry,'approve')
                assert len(inbox)==mail_count+1
                approved = latest(email,'Payment Approved')
                assert '₹2,500.01' in approved and claim['utr'] in approved
                print('Payment rejection and approval messages delivered once, including UTF-8 amount and reference')
                assert ledger().json()['due']=='8007.99',ledger().json()['claims']
                submit(dict(utr='123456789012',amount='1.00'))
                pending = ledger().json()['claims'][0]['id']
                print('Claim limits, idempotency, CSRF, rejection, resubmission and duplicate approval passed')
            if n==2:
                payments = url+'/admin/manage-payments.php'
                nonce = field(web.get(payments).text,'payment_request_id')
                manual = dict(csrf=csrf,payment_request_id=nonce,add_manual_payment='1',
                    user_id=uid,amount='500.01',payment_mode='Cash',bill_type='advance')
                before = len(inbox)
                receipt = web.post(payments,data=manual)
                assert 'posted to resident wallet' in receipt.text
                web.post(payments,data=manual)
                assert len(inbox)==before+1 and '₹500.01' in latest(email,'Payment Receipt')
                nonce = field(web.get(payments).text,'payment_request_id')
                marked = dict(csrf=csrf,payment_request_id=nonce,ajax='1',id=uid,type='advance',paid_amount='100.00')
                for _ in range(2):
                    assert web.post(url+'/admin/mark-paid.php',data=marked).json()['success']
                assert len(inbox)==before+2 and '₹100.00' in latest(email,'Payment Receipt')
                print('Manual and mark-paid receipts delivered once each')
            moved = move(departure).json()
            assert moved['success'], moved
            assert moved['email_sent'] is False and 'No thank-you email' in moved['message']
            if n==0:
                assert renter.get(home.url,allow_redirects=False).status_code in (302,303,401,403)
            assert not move(departure).json()['success']
            assert ledger().status_code==401
            post(18791,'auth/refresh',dict(refresh_token=resident['refresh_token']),401)
            if n==4:
                assert statement()['pending_claim'] and statement()['refund']=='-508.00'
                nonce = field(web.get(url+'/admin/manage-payments.php').text,'payment_request_id')
                blocked = web.post(url+'/admin/tenancies.php',data=dict(csrf=csrf,action='collect',
                    payment_request_id=nonce,confirmed='1',resident=uid,received='508.00'))
                assert 'Resolve pending payments' in blocked.text
                web.post(url+'/admin/payment-verifications.php',data=dict(csrf=csrf,id=entry,action='approve'))
            else:
                assert statement()['needs_bill']
                final = dict(action='final',reading='502' if n==0 else '501',rate='8',charges='0.01',reason='Repair')
                action(dict(final,reason=''),400)
                before = len(inbox)
                action(final)
                action(final,400)
                assert len(inbox) == before+1
                assert 'Remaining on this bill' in latest(email,'New Bill Generated')
            if n==0:
                assert statement()['pending_claim']
                assert 'Review pending payments' in web.get(url+'/admin/tenancies.php').text
                blocked = action(dict(action='settle',confirmed=True,refund='1484',applied='8516',reference='EXIT0'),400)
                assert 'pending' in blocked['message'],blocked
                decide(pending,'reject')
                assert not statement()['pending_claim']
            if n==1:
                assert statement()['refund']=='-508.01',statement()
                page = url+'/admin/tenancies.php'
                nonce = field(web.get(page).text,'payment_request_id')
                pay = dict(action='collect',csrf=csrf,payment_request_id=nonce,resident=uid,received='508.01')
                assert web.post(page,data=pay,allow_redirects=False).status_code!=303
                pay['confirmed']='1'
                assert web.post(page,data=pay,allow_redirects=False).status_code==303
                assert web.post(page,data=pay,allow_redirects=False).status_code!=303
            amount = ['1484.00','0.00','10092.00','9491.99','10000.00'][n]
            applied = ['8516.00','10000.00','0.00','508.01','0.00'][n]
            row = statement()
            assert row['refund']==amount and row['applied']==applied,row
            settlement = dict(action='settle',confirmed=True,refund=amount,applied=applied,reference=f'EXIT{n}' if n!=1 else '')
            action(dict(settlement,confirmed=False),400)
            action(dict(settlement,confirmed='false'),400)
            action(dict(settlement,refund='0.02'),400)
            if n==3:
                conflict = action(dict(settlement,reference='EXIT0'),400)
                assert 'already recorded' in conflict['message'], conflict
                assert statement()['refund']==amount
            if n!=1:
                action(dict(settlement,reference=''),400)
            if n==4:
                closed = web.post(url+'/admin/tenancies.php',data=dict(settlement,confirmed='on',
                    resident=uid,csrf=csrf),allow_redirects=False)
                assert closed.status_code==303
            else:
                action(settlement)
            action(settlement,400)
            assert statement()['refunded']==amount
            assert local.sql(f"SELECT SUM(paid_amount) FROM rentivo.shared_payments WHERE tenant_id=1 AND user_id={uid} AND bill_type='security_deposit'")=='0.00'
            print('Settlement',n,'applied',applied,'refunded',amount,'replay denied')
        stats = web.get(url+'/api/admin/dashboard_stats.php',headers={'Authorization':'Bearer '+token}).json()['data']
        assert stats['residents']==0 and stats['totalDues']==0 and stats['walletBalance']==0,stats
        for key,value in dict(cashReceived=94116.03,depositReceipts=50000,settlementRefunds=31067.99,
                              netCash=63048.04,totalRevenue=63048.04).items():
            assert stats[key]==value, (key,stats[key],value)
        print('Cash, deposit receipts, settlement refunds, net cash and applied amounts passed')


if __name__=='__main__':
    fixture.main(run)
