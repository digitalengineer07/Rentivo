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


def provision(index, env):
    name = "renter" if index == 1 else f"renter_dev_{index}"
    path = PRIVATE / f"{name}.json"
    if not path.exists():
        if index > 1:
            sql(f"CREATE DATABASE {name} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
            subprocess.run([MYSQL / "mysql.exe", *LOCAL, name], input=schema("renter"), check=True)
        if any(sql(f"SELECT COUNT(*) FROM {name}.{table}") != "0" for table in ("users", "payments", "admin")):
            raise RuntimeError(f"Refusing to claim a populated schema {name}.")
        user = "maliksync_" + secrets.token_hex(6)
        password = secrets.token_hex(24)
        sql(f"CREATE USER '{user}'@'127.0.0.1' IDENTIFIED BY '{password}'")
        write_json(path, dict(user=user, password=password, activation=secrets.token_hex(24),
                              publish=secrets.token_hex(32), signing=secrets.token_hex(32)))
    cfg = json.loads(path.read_text())
    user = cfg["user"]
    if not re.fullmatch(r"maliksync_[a-f0-9]{12}", user):
        raise ValueError("Invalid development user")
    sql(f"""CREATE TABLE IF NOT EXISTS {name}.landlord_profiles (
        admin_id INT PRIMARY KEY, email VARCHAR(254) NOT NULL UNIQUE, full_name VARCHAR(100) NOT NULL,
        phone VARCHAR(16) NOT NULL, birth_date DATE NOT NULL, property_id INT NOT NULL,
        location VARCHAR(180) NOT NULL, floors INT NOT NULL, resident_count INT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4""")
    registry = PRIVATE / "directory.sqlite"
    email = None
    if registry.exists():
        with sqlite3.connect(registry) as directory:
            row = directory.execute("SELECT email FROM provisioning WHERE slot=?", (index,)).fetchone()
            email = row[0] if row else None
    local_identity.install(sql, name, email)
    grant_name = name.replace("_", r"\_")
    for table in ("payments", "accounting_events", "accounting_receipts", "accounting_reversals"):
        for op in ("UPDATE", "DELETE"):
            sql(f"USE {name}; CREATE TRIGGER IF NOT EXISTS protect_{table}_{op.lower()} BEFORE {op} "
                f"ON {table} FOR EACH ROW SIGNAL SQLSTATE '45000' "
                "SET MESSAGE_TEXT='Accounting records are append-only; use a reversal'")
    sql(f"GRANT SELECT,INSERT,UPDATE,DELETE ON `{grant_name}`.* TO '{user}'@'127.0.0.1'")
    if not sql(f"SHOW TABLES FROM {name} LIKE 'tenancy_settlements'"):
        backup = PRIVATE / f"{name}-{time.time_ns()}.sql"
        subprocess.run([MYSQL / "mysqldump.exe", *LOCAL, "--single-transaction", "--result-file="+str(backup), name], check=True)
        subprocess.run([PHP, "migrations/20261203_tenancies.php", "--database="+name, "--backup="+str(backup)],
                       check=True, env=dict(env, RMS_DB_USER="root", RMS_DB_PASSWORD="", RMS_DB_NAME=name))
    return dict(env, RMS_WORKSPACE=f"dev-{index}", RMS_DB_NAME=name, RMS_DB_USER=user,
                RMS_DB_PASSWORD=cfg["password"], RMS_WORKSPACE_PUBLISH_KEY=cfg["publish"],
                RMS_WORKSPACE_ACTIVATION_HASH=digest(cfg["activation"]), RMS_LOCAL_ACTIVATION=cfg["activation"],
                RMS_WORKSPACE_ACTIVATION_EXPIRES_AT=str(int(time.time()) + 86400),
                RMS_WORKSPACE_DIRECTORY_URL=f"http://127.0.0.1:{BASE_PORT}", RMS_APP_URL=f"http://127.0.0.1:{BASE_PORT+index}",
                RMS_PAYMENT_SECRET=cfg["signing"], RMS_UPI_PAYEE=f"development{index}@invalid",
                RMS_LOCAL_PAYEE_FILE=str(PRIVATE / f"payee-{index}.json"), RMS_PROPERTY_NAME=f"Local workspace {index}")


def main(stop=None):
    parser = argparse.ArgumentParser()
    parser.add_argument("--workspaces", type=int, default=2, choices=range(1, 21))
    parser.add_argument("--prepare-only", action="store_true")
    args = parser.parse_args()
    PRIVATE.mkdir(parents=True, exist_ok=True)
    uploads = PRIVATE / "uploads"
    uploads.mkdir(exist_ok=True)
    env = {k:v for k,v in os.environ.items() if not k.startswith("RMS_")}
    env.update(RMS_DB_HOST="127.0.0.1", RMS_DB_PORT=LOCAL[2].split("=")[1], RMS_ENV="development",
               RMS_DIRECTORY_ALLOW_HTTP="1", RMS_UPLOAD_DIR=str(uploads))
    existing = [int(p.stem.split("_")[-1]) for p in PRIVATE.glob("renter_dev_*.json")]
    count = max([args.workspaces, *existing])
    configs = [provision(i, env) for i in range(1, count+1)]
    manifest = PRIVATE / "manifest.json"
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
    def publish():
        write_json(manifest, {c["RMS_WORKSPACE"]: dict(url=c["RMS_APP_URL"],
            activation_hash=c["RMS_WORKSPACE_ACTIVATION_HASH"], publish_hash=digest(c["RMS_WORKSPACE_PUBLISH_KEY"]),
            expires_at=int(c["RMS_WORKSPACE_ACTIVATION_EXPIRES_AT"])) for c in configs})

    publish()
    if args.prepare_only:
        return
    directory = dict(env, RMS_DIRECTORY_SIGNUP_FILE=str(manifest), RMS_DIRECTORY_REGISTRY_FILE=str(registry),
                     RMS_LOCAL_OUTBOX=str(outbox), RMS_APP_URL=f"http://127.0.0.1:{BASE_PORT}")
    servers = []

    def start(i, config):
        session = PRIVATE / f"sessions-{i}"
        session.mkdir(exist_ok=True)
        with socket.socket() as probe:
            probe.bind(("127.0.0.1",BASE_PORT+i))
        server = subprocess.Popen([PHP, "-d", "session.save_path="+str(session), "-d",
            f"session.name=MalikDev{i}", "-d", "extension=gd", "-d", "display_errors=0",
            "-S", f"127.0.0.1:{BASE_PORT+i}", "-t", "website", "tools/local_router.php"], env=config)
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
        for i, config in enumerate([directory, *configs]):
            start(i, config)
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
                config = provision(slot,env)
                start(slot,config)
                configs.append(config)
                publish()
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
