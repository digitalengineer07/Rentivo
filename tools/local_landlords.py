"""Start isolated MalikSync workspaces on local XAMPP. Run from the project root."""
import argparse
if __package__:
    from . import local_identity
else:
    import local_identity
import sqlite3
import socket
import hashlib
import json
import os
from pathlib import Path
import secrets
import re
import subprocess
import time

ROOT = Path(__file__).resolve().parents[1]
PRIVATE = Path(os.environ["LOCALAPPDATA"]) / "MalikSync" / "development"
PHP = "C:/xampp/php/php.exe"
MYSQL = Path("C:/xampp/mysql/bin")
LOCAL = ["--no-defaults", "--host=127.0.0.1", "--port=3306", "-uroot"]
BASE_PORT = 8790


def sql(statement):
    return subprocess.check_output([MYSQL / "mysql.exe", *LOCAL, "-BN"], input=statement.encode()).decode().strip()


def schema(database):
    dump = subprocess.check_output([MYSQL / "mysqldump.exe", *LOCAL, "--no-data", "--skip-triggers",
                                    "--skip-add-drop-table", "--skip-lock-tables", database])
    return re.sub(rb" AUTO_INCREMENT=\d+", b"", dump)


def digest(value):
    return hashlib.sha256(value.encode()).hexdigest()


def write_json(path, value):
    temp = path.with_suffix(".new")
    temp.write_text(json.dumps(value), encoding="utf8")
    temp.replace(path)


def install_tables(index, ddl):
    prefix = f"w{index}_"
    scoped = re.sub(rb"(CREATE TABLE |REFERENCES |CONSTRAINT )`", lambda m: m[0]+prefix.encode(), ddl)
    subprocess.run([MYSQL/"mysql.exe", *LOCAL, "rentivo"],input=scoped,check=True)


def migrate():
    # One-time copy only. Never reuse an existing target or write to the sources.
    if sql("SHOW DATABASES LIKE 'rentivo'") or list(PRIVATE.glob("renter_dev_*.json")):
        raise RuntimeError("Existing target or additional legacy slots require review")
    PRIVATE.mkdir(parents=True,exist_ok=True)
    backup = PRIVATE/"backups"/f"rentivo-{time.time_ns()}"
    backup.mkdir(parents=True)
    identity = bool(sql("SHOW DATABASES LIKE 'maliksync_dev_identity'"))
    for source in ['renter'] + (['maliksync_dev_identity'] if identity else []):
        subprocess.run([MYSQL/"mysqldump.exe", *LOCAL, "--single-transaction", "--hex-blob",
                        "--result-file="+str(backup/(source+'.sql')), source],check=True)
    ddl = schema("renter")
    if identity and sql("SHOW TABLES FROM maliksync_dev_identity") != "contacts":
        raise RuntimeError("Unexpected identity schema")
    for filename in ("directory.sqlite", "routes.sqlite"):
        if (PRIVATE/filename).exists():
            with sqlite3.connect(PRIVATE/filename) as src, sqlite3.connect(backup/filename) as dst:
                src.backup(dst)
    sql("""CREATE DATABASE rentivo CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
        CREATE TABLE rentivo.contacts(owner_key VARCHAR(96) CHARACTER SET ascii PRIMARY KEY,
            email_key BINARY(32) UNIQUE, phone_key BINARY(32) UNIQUE) ENGINE=InnoDB""")
    install_tables(1,ddl)
    pairs = [('renter', t, 'w1_'+t) for t in sql("SHOW TABLES FROM renter").split()]
    if identity:
        pairs.append(('maliksync_dev_identity','contacts','contacts'))
    statements = ["SET FOREIGN_KEY_CHECKS=0; SET sql_mode='NO_AUTO_VALUE_ON_ZERO'; START TRANSACTION;"]
    for db, table, dest in pairs:
        cols = sql(f"""SELECT column_name FROM information_schema.columns WHERE table_schema='{db}'
            AND table_name='{table}' AND is_generated='NEVER' ORDER BY ordinal_position""").split()
        fields = ','.join(f"`{c}`" for c in cols)
        statements.append(f"INSERT INTO rentivo.{dest} ({fields}) SELECT {fields} FROM {db}.{table};")
    sql(" ".join(statements)+" COMMIT;")
    counters = sql("""SELECT table_name,auto_increment FROM information_schema.tables
        WHERE table_schema='renter' AND auto_increment IS NOT NULL""").split()
    for table, value in zip(counters[::2], counters[1::2]):
        sql(f"ALTER TABLE rentivo.w1_{table} AUTO_INCREMENT={int(value)}")
    for db, table, dest in pairs:
        checks = sql(f"CHECKSUM TABLE {db}.{table}, rentivo.{dest} EXTENDED").split()
        if len(checks)!=4 or checks[1]=='NULL' or checks[1]!=checks[3]:
            raise RuntimeError("Checksum mismatch: "+table)
    (PRIVATE/'rentivo-schema.sql').write_bytes(ddl)
    print("Verified",len(pairs),"table checksums. Backup:",backup)


def service_account():
    path = PRIVATE / 'backend.json'
    if not path.exists():
        write_json(path, dict(user='rentivo_app_'+secrets.token_hex(6), password=secrets.token_hex(24)))
    service = json.loads(path.read_text())
    user, password = service['user'], service['password']
    if not re.fullmatch('rentivo_app_[a-f0-9]{12}',user) or not re.fullmatch('[a-f0-9]{48}',password):
        raise ValueError('Invalid backend configuration')
    if not sql("SHOW COLUMNS FROM rentivo.tenants LIKE 'context_hash'"):
        backup = PRIVATE/'backups'/f'pre-service-{time.time_ns()}.sql'
        subprocess.run([MYSQL/'mysqldump.exe',*LOCAL,'--single-transaction','--hex-blob',
                        '--routines','--result-file='+str(backup),'rentivo'],check=True)
        print('Backup', backup,flush=True)
        sql("ALTER TABLE rentivo.tenants ADD context_hash BINARY(32) UNIQUE")
    account = f"'{user}'@'127.0.0.1'"
    sql(f"""USE rentivo;
        CREATE USER IF NOT EXISTS {account} IDENTIFIED BY '{password}';
        CREATE OR REPLACE FUNCTION active_tenant() RETURNS INT UNSIGNED READS SQL DATA SQL SECURITY DEFINER
          RETURN (SELECT tenant_id FROM tenants WHERE context_hash=UNHEX(SHA2(@rentivo_context,256))
              AND SUBSTRING_INDEX(USER(),'@',1)='{user}');
        CREATE OR REPLACE SQL SECURITY DEFINER VIEW active_workspace AS SELECT active_tenant() AS tenant_id;
        GRANT SELECT ON rentivo.active_workspace TO {account};""")
    tables = re.findall(r"CREATE TABLE `([a-z0-9_]+)`",(PRIVATE/'rentivo-schema.sql').read_text())
    sql(" ".join(f"GRANT SELECT,INSERT,UPDATE,DELETE ON rentivo.`{table}` TO {account};" for table in tables))
    # Explicit tenant predicates can use composite indexes. The view still
    # enforces the private connection context independently of the predicate.
    reads = ('admin','users','api_sessions','payments','rent','electricity',
             'payment_notifications','properties','property_units','tenancy_settlements')
    sql("USE rentivo; " + " ".join(
        f"CREATE OR REPLACE ALGORITHM=MERGE SQL SECURITY DEFINER VIEW scoped_{table} AS "
        f"SELECT * FROM shared_{table} WHERE tenant_id=active_tenant(); "
        f"GRANT SELECT ON rentivo.scoped_{table} TO {account};" for table in reads))
    return service


def provision(index, registered):
    path = PRIVATE / f"rentivo-{index}.json"
    if not path.exists():
        if index==1 and sql('SELECT COUNT(*) FROM rentivo.shared_admin')!='0':
            raise RuntimeError('Missing original workspace configuration')
        write_json(path,dict(activation=secrets.token_hex(24),publish=secrets.token_hex(32),
                             signing=secrets.token_hex(32)))
    cfg = json.loads(path.read_text())
    if 'context' not in cfg:
        cfg['context'] = secrets.token_hex(32)
        cfg['expires'] = int(time.time())+86400
        write_json(path,cfg)
    key = digest(cfg['context'])
    if index not in registered:
        sql(f"""INSERT IGNORE INTO rentivo.tenants(tenant_id,db_user,context_hash)
                VALUES({index},'dev-{index}',UNHEX('{key}'));
                UPDATE rentivo.tenants SET context_hash=UNHEX('{key}') WHERE tenant_id={index} AND context_hash IS NULL;""")
        registered[index] = sql(f"SELECT LOWER(HEX(context_hash)) FROM rentivo.tenants WHERE tenant_id={index}")
    if registered[index] != key:
        raise RuntimeError('Workspace context mismatch')
    if 'user' in cfg:
        legacy = cfg['user']
        if not re.fullmatch('maliksync_[a-f0-9]{12}',legacy):
            raise RuntimeError('Unexpected former workspace account')
        sql(f"ALTER USER '{legacy}'@'127.0.0.1' ACCOUNT LOCK")
        del cfg['user'], cfg['password']
        write_json(path,cfg)
    return dict(RMS_WORKSPACE=f"dev-{index}", RMS_APP_URL=f"http://127.0.0.1:{BASE_PORT}/t/{index}",
                RMS_WORKSPACE_ACTIVATION_HASH=digest(cfg["activation"]), RMS_LOCAL_ACTIVATION=cfg["activation"],
                RMS_WORKSPACE_ACTIVATION_EXPIRES_AT=str(cfg['expires']), RMS_WORKSPACE_PUBLISH_KEY=cfg["publish"])


def start_apache(config, session):
    apache = Path("C:/xampp/apache")
    runtime = PRIVATE / "apache"
    runtime.mkdir(exist_ok=True)
    document_root = runtime / "public"
    document_root.mkdir(exist_ok=True)
    router = (ROOT / "tools/local_router.php").as_posix()
    ini = (Path(PHP).parent / "php.ini").read_bytes()
    (runtime / "php.ini").write_bytes(ini + b"""
zend_extension=php_opcache.dll
opcache.enable=1
opcache.jit=disable
opcache.jit_buffer_size=0
opcache.revalidate_freq=0
extension=gd
display_errors=Off
expose_php=Off
""")
    conf = runtime / "httpd.conf"
    conf.write_text(f"""
ServerRoot "{apache.as_posix()}"
ServerName 127.0.0.1
Listen 127.0.0.1:{BASE_PORT}
PidFile "{runtime.as_posix()}/server.pid"
ErrorLog "{runtime.as_posix()}/errors.log"
ServerTokens Prod
ServerSignature Off
ThreadsPerChild 16
ListenBacklog 4096
KeepAlive Off
Timeout 60
LoadModule authz_core_module modules/mod_authz_core.so
LoadModule authz_host_module modules/mod_authz_host.so
LoadModule alias_module modules/mod_alias.so
LoadFile "C:/xampp/php/php8ts.dll"
LoadFile "C:/xampp/php/libpq.dll"
LoadFile "C:/xampp/php/libsqlite3.dll"
LoadModule php_module "C:/xampp/php/php8apache2_4.dll"
PHPIniDir "{runtime.as_posix()}"
php_admin_value session.save_path "{session.as_posix()}"
php_admin_value session.name MalikDev0
DocumentRoot "{document_root.as_posix()}"
<Directory />
    AllowOverride None
    Require all denied
</Directory>
AliasMatch "^/.*$" "{router}"
<Directory "{(ROOT/'tools').as_posix()}">
    <Files "local_router.php">
        Require ip 127.0.0.1
        SetHandler application/x-httpd-php
    </Files>
</Directory>
""", encoding="utf8")
    command = [apache/"bin/httpd.exe", "-f", conf]
    subprocess.run([*command, "-t"],check=True,env=config)
    return subprocess.Popen(command,env=config)


def main(stop=None):
    parser = argparse.ArgumentParser()
    parser.add_argument("--workspaces", type=int, default=1, choices=range(1, 10001), metavar="COUNT")
    parser.add_argument("--prepare-only", action="store_true")
    parser.add_argument("--migrate-rentivo", action="store_true")
    args = parser.parse_args()
    if args.migrate_rentivo:
        migrate()
    PRIVATE.mkdir(parents=True, exist_ok=True)
    uploads = PRIVATE / "uploads"
    uploads.mkdir(exist_ok=True)
    env = {k:v for k,v in os.environ.items() if not k.startswith("RMS_")}
    env.update(RMS_DB_HOST="127.0.0.1", RMS_DB_PORT=LOCAL[2].split("=")[1], RMS_ENV="development",
               RMS_DIRECTORY_ALLOW_HTTP="1", RMS_UPLOAD_DIR=str(uploads))
    service = service_account()
    env.update(RMS_DB_USER=service['user'], RMS_DB_PASSWORD=service['password'], RMS_DB_NAME='rentivo',
               RMS_LOCAL_SHARED=str(PRIVATE), RMS_INDEXED_READS="1")
    existing = [int(p.stem.split("-")[-1]) for p in PRIVATE.glob("rentivo-*.json")]
    count = max([args.workspaces, *existing])
    rows = sql("SELECT tenant_id,LOWER(HEX(context_hash)) FROM rentivo.tenants WHERE context_hash IS NOT NULL")
    registered = {int(row.split()[0]):row.split()[1] for row in rows.splitlines() if row.strip()}
    configs = [provision(i, registered) for i in range(1, count+1)]
    registry = PRIVATE / "directory.sqlite"
    registry.touch()
    outbox = PRIVATE / "outbox"
    outbox.mkdir(exist_ok=True)
    db = sqlite3.connect(registry, timeout=5)
    db.executescript("""
        CREATE TABLE IF NOT EXISTS verification(id TEXT PRIMARY KEY,email TEXT,issued INTEGER,digest TEXT,attempts INTEGER DEFAULT 0);
        CREATE TABLE IF NOT EXISTS provisioning(email TEXT PRIMARY KEY,challenge TEXT UNIQUE,verified INTEGER,
            slot INTEGER UNIQUE,activation TEXT,ready INTEGER DEFAULT 0);
        CREATE TABLE IF NOT EXISTS landlord_directory(workspace TEXT PRIMARY KEY,id TEXT NOT NULL UNIQUE);
    """)
    db.executescript("""
        CREATE INDEX IF NOT EXISTS pending_signup ON provisioning(ready,verified);
        CREATE TABLE IF NOT EXISTS workspace_routes(
            workspace TEXT PRIMARY KEY, url TEXT NOT NULL,
            activation_hash TEXT UNIQUE NOT NULL, publish_hash TEXT NOT NULL, expires_at INTEGER NOT NULL
        );
    """)

    def publish(entries):
        with db:
            db.executemany("""INSERT OR REPLACE INTO workspace_routes VALUES(?,?,?,?,?)""", [
                (c["RMS_WORKSPACE"],c["RMS_APP_URL"],c["RMS_WORKSPACE_ACTIVATION_HASH"],
                 digest(c["RMS_WORKSPACE_PUBLISH_KEY"]),int(c["RMS_WORKSPACE_ACTIVATION_EXPIRES_AT"]))
                for c in entries])

    with db:
        db.execute("DELETE FROM workspace_routes")
        publish(configs)
    if args.prepare_only:
        return
    directory = dict(env, RMS_LOCAL_INDEXED_DIRECTORY="1", RMS_DIRECTORY_REGISTRY_FILE=str(registry),
                     RMS_LOCAL_OUTBOX=str(outbox), RMS_APP_URL=f"http://127.0.0.1:{BASE_PORT}")
    servers = []

    def start(i, config):
        session = PRIVATE / f"sessions-{i}"
        session.mkdir(exist_ok=True)
        with socket.socket() as probe:
            probe.bind(("127.0.0.1",BASE_PORT+i))
        server = start_apache(config, session)
        servers.append(server)
        for _ in range(60):
            if server.poll() is not None:
                raise RuntimeError("Development port already in use")
            try:
                with socket.create_connection(("127.0.0.1",BASE_PORT+i),.1):
                    return
            except OSError:
                time.sleep(.05)
        raise RuntimeError("Development server did not start")

    try:
        start(0, directory)
        print("Open", directory["RMS_APP_URL"], flush=True)
        while all(p.poll() is None for p in servers) and not (stop and stop.is_set()):
            job = db.execute("SELECT email,slot,challenge FROM provisioning WHERE ready=0 ORDER BY verified LIMIT 1").fetchone()
            if not job:
                time.sleep(.25)
                continue
            email, slot, challenge = job
            taken = {row[0] for row in db.execute("SELECT workspace FROM landlord_directory")}
            if slot and f"dev-{slot}" in taken:
                with db:
                    db.execute("UPDATE provisioning SET ready=2,activation=NULL WHERE email=?", (email,))
                continue
            if slot is not None and slot <= len(configs) and int(configs[slot-1]["RMS_WORKSPACE_ACTIVATION_EXPIRES_AT"]) <= time.time()+900:
                slot = None
            if slot is None:
                reserved = {r[0] for r in db.execute("SELECT slot FROM provisioning")}
                slot = next(i for i in range(1,len(configs)+2) if i not in reserved and f"dev-{i}" not in taken and
                            (i>len(configs) or int(configs[i-1]["RMS_WORKSPACE_ACTIVATION_EXPIRES_AT"])>time.time()+900))
            if slot > len(configs):
                config = provision(slot,registered)
                configs.append(config)
                publish([config])
            with db:
                db.execute("UPDATE provisioning SET slot=?,activation=?,ready=1 WHERE challenge=?",
                           (slot,configs[slot-1]["RMS_LOCAL_ACTIVATION"],challenge))
    finally:
        for p in servers:
            if p.poll() is None:
                p.terminate()
            p.wait()


if __name__ == "__main__":
    os.chdir(ROOT)
    main()
