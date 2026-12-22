"""Synthetic workload inside local_landlords_test's disposable loopback server."""
import json
import asyncio
import secrets
import time
import sys
from concurrent.futures import ThreadPoolExecutor
from urllib.request import Request, urlopen
from urllib.error import HTTPError
import local_landlords_test


def run(local, base):
    assert local.LOCAL[2] != '--port=3306' and base == 'http://127.0.0.1:18790'
    for _ in range(150):
        try:
            urlopen(base,timeout=1).close()
            break
        except OSError:
            time.sleep(.1)
    else:
        raise RuntimeError('Test portal unavailable')
    tokens = {}
    statements = []
    for tenant in range(101,2101):
        cfg = {key:secrets.token_hex(32) for key in ('signing','publish','context','activation')}
        cfg['expires'] = 0
        local.write_json(local.PRIVATE/f'rentivo-{tenant}.json',cfg)
        statements.append(f"INSERT INTO tenants VALUES({tenant},'fixture-{tenant}',UNHEX('{local.digest(cfg['context'])}'));")
        for actor in range(3):
            role = 'admin' if actor==0 else 'resident'
            token = local.digest(f'dev-{tenant}:rentivo')[:24]+'.'+secrets.token_hex(32)
            tokens[tenant,actor] = token
            statements.append(f"""INSERT INTO shared_api_sessions(tenant_id,token_hash,account_id,role,password_fingerprint,expires_at)
                VALUES({tenant},'{local.digest(token)}',{actor or 1},'{role}',SHA2('fixture',256),NOW()+INTERVAL 1 DAY);""")
    local.sql("USE rentivo; SET sql_mode=''; START TRANSACTION;"+''.join(statements)+"""
        INSERT INTO shared_admin (tenant_id,id,username,password)
            SELECT tenant_id,1,CONCAT('owner',tenant_id),'fixture' FROM tenants WHERE tenant_id>=101;
        INSERT INTO shared_properties(tenant_id,id,name,deposit_policy)
            SELECT tenant_id,1,CONCAT('House ',tenant_id),'rent' FROM tenants WHERE tenant_id>=101;
        INSERT INTO shared_users(tenant_id,id,username,name,password,room_no,status,advance_payment)
            SELECT tenant_id,seq,CONCAT('user',seq),CONCAT('Resident',tenant_id,seq),'fixture',seq,'active',0.01
            FROM tenants CROSS JOIN seq_1_to_2 WHERE tenant_id>=101;
        INSERT INTO shared_rent(tenant_id,id,user_id,month,rent_amount,status)
            SELECT tenant_id,id*10+seq,id,CONCAT(ELT(seq,'January','February','March','April'),' 2026'),
            100+tenant_id+id+0.01,'Due' FROM shared_users CROSS JOIN seq_1_to_4;
        INSERT INTO shared_payments(tenant_id,user_id,bill_type,bill_id,paid_amount)
            SELECT tenant_id,user_id,'rent',id,10.01 FROM shared_rent;
        COMMIT;""")
    print('Seeded 2000 landlords, 4000 residents, 16000 invoices and payments',flush=True)
    async def burst(count):
        gate = asyncio.Event()
        active = peak = 0
        async def read(index):
            nonlocal active, peak
            tenant = 101+(index*7919)%2000
            actor = index%3
            endpoint = 'resident/ledger' if actor else 'admin/tenancies'
            await gate.wait()
            start = time.perf_counter()
            reader,writer = await asyncio.open_connection('127.0.0.1',18790)
            try:
                writer.write((f"GET /t/{tenant}/api/{endpoint}.php HTTP/1.0\r\n"
                              f"Host: 127.0.0.1:18790\r\nAuthorization: Bearer {tokens[tenant,actor]}\r\n"
                              "Connection: close\r\n\r\n").encode())
                await writer.drain()
                active += 1
                peak=max(peak,active)
                raw=await reader.read()
                active -= 1
            finally:
                writer.close()
            headers,body=raw.split(b'\r\n\r\n',1)
            assert headers.split()[1]==b'200', headers[:80]
            validate(json.loads(body),tenant,actor)
            return time.perf_counter()-start
        tasks=[asyncio.create_task(read(i)) for i in range(count)]
        await asyncio.sleep(0)
        gate.set()
        results=await asyncio.wait_for(asyncio.gather(*tasks,return_exceptions=True),120)
        errors=[r for r in results if isinstance(r,Exception)]
        print('peak outstanding',peak,'errors',len(errors),flush=True)
        if errors:
            raise errors[0]
        return sorted(results)

    def validate(data,tenant,actor):
        if actor:
            due = 90+tenant+actor
            assert data['due']==f'{4*due-1}.99', (tenant,actor,data.get('due'))
            assert len(data['bills'])==4 and all(b['due']==f'{due}.00' for b in data['bills'])
        else:
            assert [p['name'] for p in data['properties']]==[f'House {tenant}']
    for actor in (0,1):
        endpoint = 'resident/ledger' if actor else 'admin/tenancies'
        req = Request(f'{base}/t/102/api/{endpoint}.php',headers={'Authorization':'Bearer '+tokens[101,actor]})
        try:
            urlopen(req,timeout=10)
            raise AssertionError('Cross-tenant read')
        except HTTPError as error:
            assert error.code==403
    for count in [30, requests]:
        start=time.perf_counter()
        times=asyncio.run(burst(count))
        elapsed=time.perf_counter()-start
        print(f'{count} reads {elapsed:.2f}s {count/elapsed:.1f} req/s p50 {times[count//2]*1000:.1f}ms p95 {times[int(count*.95)]*1000:.1f}ms',flush=True)

    def submit(index):
        # Reuse the same reference across tenants, twice per tenant.
        tenant = 101 + index % 100
        request = Request(f'{base}/t/{tenant}/api/resident/ledger.php',
                          data=b'{"utr":"123456789101","amount":"10.01"}',
                          headers={'Authorization':'Bearer '+tokens[tenant,1],
                                   'Content-Type':'application/json'})
        with urlopen(request,timeout=30) as response:
            return json.load(response)['reference']

    with ThreadPoolExecutor(max_workers=12) as pool:
        references = list(pool.map(submit,range(200)))
    assert references[:100] == references[100:] and len(set(references)) == 100
    totals = local.sql("""SELECT COUNT(*),COUNT(DISTINCT tenant_id),SUM(amount)
        FROM rentivo.shared_payment_notifications WHERE status='Pending' AND user_id=1""")
    assert totals.split() == ['100','100','1001.00'], totals
    assert local.sql('SELECT COUNT(*) FROM rentivo.shared_payments') == '16000'
    print('200 submissions produced 100 distinct pending claims, zero duplicate postings')


if __name__=='__main__':
    requests = int(sys.argv.pop(1)) if len(sys.argv)>1 else 6000
    local_landlords_test.main(run)
