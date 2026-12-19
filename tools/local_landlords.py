"""Start isolated MalikSync workspaces on local XAMPP. Run from the project root."""
import argparse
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
DIRECTORY = "http://127.0.0.1:8790"


def sql(statement):
    return subprocess.check_output([MYSQL / "mysql.exe", *LOCAL, "-BN"], input=statement.encode()).decode().strip()


def schema(database):
    return subprocess.check_output([MYSQL / "mysqldump.exe", *LOCAL, "--no-data", "--skip-triggers",
                                    "--skip-add-drop-table", "--skip-lock-tables", database])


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
    grant_name = name.replace("_", r"\_")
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
                RMS_WORKSPACE_DIRECTORY_URL=DIRECTORY, RMS_APP_URL=f"http://127.0.0.1:{8790+index}",
                RMS_PAYMENT_SECRET=cfg["signing"], RMS_UPI_PAYEE=f"development{index}@invalid",
                RMS_PROPERTY_NAME=f"Local workspace {index}")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--workspaces", type=int, default=2, choices=range(1, 21))
    parser.add_argument("--prepare-only", action="store_true")
    args = parser.parse_args()
    PRIVATE.mkdir(parents=True, exist_ok=True)
    uploads = PRIVATE / "uploads"
    uploads.mkdir(exist_ok=True)
    env = {k:v for k,v in os.environ.items() if not k.startswith("RMS_")}
    env.update(RMS_DB_HOST="127.0.0.1", RMS_DB_PORT="3306", RMS_ENV="development",
               RMS_DIRECTORY_ALLOW_HTTP="1", RMS_UPLOAD_DIR=str(uploads))
    configs = [provision(i, env) for i in range(1, args.workspaces+1)]
    manifest = PRIVATE / "manifest.json"
    registry = PRIVATE / "directory.sqlite"
    registry.touch()
    write_json(manifest, {c["RMS_WORKSPACE"]: dict(url=c["RMS_APP_URL"],
        activation_hash=c["RMS_WORKSPACE_ACTIVATION_HASH"], publish_hash=digest(c["RMS_WORKSPACE_PUBLISH_KEY"]),
        expires_at=int(c["RMS_WORKSPACE_ACTIVATION_EXPIRES_AT"])) for c in configs})
    if args.prepare_only:
        return
    directory = dict(env, RMS_DIRECTORY_SIGNUP_FILE=str(manifest), RMS_DIRECTORY_REGISTRY_FILE=str(registry),
                     RMS_APP_URL=DIRECTORY)
    servers = []
    try:
        for i, config in enumerate([directory, *configs]):
            session = PRIVATE / f"sessions-{i}"
            session.mkdir(exist_ok=True)
            servers.append(subprocess.Popen([PHP, "-d", "session.save_path="+str(session), "-d",
                f"session.name=MalikDev{i}", "-d", "extension=gd", "-d", "display_errors=0",
                "-S", f"127.0.0.1:{8790+i}", "-t", "website", "tools/local_router.php"], env=config))
        print("Open", DIRECTORY, flush=True)
        while all(p.poll() is None for p in servers):
            time.sleep(1)
    finally:
        for p in servers:
            if p.poll() is None:
                p.terminate()
            p.wait()


if __name__ == "__main__":
    os.chdir(ROOT)
    main()
