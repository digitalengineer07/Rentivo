"""Local signup integration. Only the empty schema is read from the development server."""
from pathlib import Path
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

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))
from tools import local_landlords as local
local.BASE_PORT = 18790
DIRECTORY = "http://127.0.0.1:18790"


def post(port, endpoint, payload, expected=200, token=None):
    headers = {'Content-Type':'application/json'}
    if token:
        headers['Authorization'] = 'Bearer '+token
    request = Request(f'http://127.0.0.1:{port}/api/{endpoint}.php',json.dumps(payload).encode(),headers)
    try:
        response = urlopen(request, timeout=20)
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
        assert verified['url']==DIRECTORY[:-1]+str(i)
        credentials = dict(activation_code=verified['activation_code'],username='example',password='Local test password 42')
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
    def read_portfolio(n):
        i = n % 3 + 1
        request = Request(f'http://127.0.0.1:{18790+i}/api/admin/tenancies.php',
                          headers={'Authorization':'Bearer '+tokens[i]})
        with urlopen(request,timeout=20) as response:
            data = json.load(response)
        assert len(data['units'])==1 and data['units'][0]['name']==f'Building {i}'
    start_time = time.monotonic()
    with ThreadPoolExecutor(max_workers=24) as clients:
        list(clients.map(read_portfolio,range(600)))
    print('600 authenticated portfolio reads with 24 clients in', round(time.monotonic()-start_time,2),'seconds')
    print('Three verified signups, automatic provisioning, OTP rejection and replay checks passed.')


def main():
    os.chdir(ROOT)
    schema = local.schema('renter')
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
            stop = threading.Event()
            worker = threading.Thread(target=local.main,args=(stop,))
            worker.start()
            try:
                exercise()
            finally:
                stop.set()
                worker.join()
        finally:
            subprocess.run([local.MYSQL/'mysqladmin.exe',*local.LOCAL,'shutdown'],timeout=15)
            db.wait(timeout=10)


if __name__=='__main__':
    main()
