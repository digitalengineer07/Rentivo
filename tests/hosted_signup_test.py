"""Exercise hosted provisioning on the disposable MariaDB server only."""
import json
import re
from pathlib import Path
import os
import secrets
import subprocess
import time
import local_landlords_test


def hosted(local, base):
    for _ in range(120):
        if (local.PRIVATE/'rentivo-1.json').exists():
            break
        time.sleep(.1)
    private = local.PRIVATE/'hosted'
    private.mkdir()
    registry = private/'directory.sqlite'
    registry.touch()
    app = json.loads((local.PRIVATE/'backend.json').read_text())
    if os.getenv('RENTIVO_EXPORT_EMPTY_SCHEMA')=='1':
        tables = [name for name in local.sql('SHOW TABLES FROM rentivo').split() if not name.startswith('w1_')]
        dump = subprocess.check_output([local.MYSQL/'mysqldump.exe',*local.LOCAL,'--no-data','--routines',
            '--skip-add-drop-table','--skip-lock-tables','rentivo',*tables]).decode().replace('\r\n','\n')
        dump = re.sub(r"DEFINER=`[^`]+`@`[^`]+`", "DEFINER=CURRENT_USER",dump)
        dump = dump.replace(app['user'],'REPLACE_APP_USER')
        dump = dump.replace('`rentivo`.','').replace('rentivo.contacts','contacts')
        assert 'w1_' not in dump and 'REPLACE_APP_USER' in dump
        Path('deploy/hpanel/empty-schema.sql').write_text(dump,encoding='utf8')
    schema = Path('deploy/hpanel/empty-schema.sql').read_text(encoding='utf8')
    local.sql('CREATE DATABASE hosted_test CHARACTER SET utf8mb4')
    subprocess.run([local.MYSQL/'mysql.exe',*local.LOCAL,'hosted_test'],
        input=schema.replace('REPLACE_APP_USER',app['user']).encode(),check=True)
    views = local.sql("SELECT table_name FROM information_schema.views WHERE table_schema='hosted_test'").split()
    local.sql(' '.join(f"GRANT SELECT,INSERT,UPDATE,DELETE ON hosted_test.`{view}` TO '{app['user']}'@'127.0.0.1';" for view in views))
    password = secrets.token_hex(24)
    local.sql(f"""CREATE USER 'setup'@'127.0.0.1' IDENTIFIED BY '{password}';
        GRANT INSERT ON hosted_test.tenants TO 'setup'@'127.0.0.1'""")
    local.write_json(private/'provision.json',dict(secret=secrets.token_hex(32),user='setup',password=password))
    env = dict(os.environ,RMS_ENV='production',RMS_APP_URL='https://portal.example.test',
        RMS_LOCAL_SHARED=str(private),RMS_LOCAL_OUTBOX=str(private/'disabled'),
        RMS_DIRECTORY_REGISTRY_FILE=str(registry),RMS_DB_HOST='127.0.0.1',
        RMS_DB_MODE='shared',RMS_DB_NAME='hosted_test',RMS_DB_PORT=local.LOCAL[2].split('=')[1],
        RMS_DB_USER=app['user'],RMS_DB_PASSWORD=app['password'])
    subprocess.run([local.PHP,'-d','zend.assertions=1','-d','assert.exception=1','tests/hosted_signup.php'],env=env,check=True)
    assert local.sql("SELECT COUNT(*) FROM hosted_test.shared_admin WHERE tenant_id IN (2,3)")=='2'


if __name__=='__main__':
    local_landlords_test.main(hosted)
