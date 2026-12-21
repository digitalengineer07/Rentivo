"""Run the HTTP suite against a schema-only copy of the loopback rollout test database."""
import json
import os
from pathlib import Path
import re
import secrets
import socket
import subprocess
import sys
import tempfile
import time


def main():
    root = Path(__file__).resolve().parents[1]
    php = os.getenv("PHP_BINARY", r"C:\xampp\php\php.exe" if os.name == "nt" else "php")
    mysql = os.getenv("MYSQL_BINARY", r"C:\xampp\mysql\bin\mysql.exe" if os.name == "nt" else "mysql")
    dump = str(Path(mysql).with_name("mysqldump.exe" if os.name == "nt" else "mysqldump"))
    port = str(int(os.getenv("ACCOUNTING_TEST_PORT", "3306")))
    local = ["--protocol=TCP", "-h127.0.0.1", "-P" + port, "-uroot"]
    database = "rms_rollout_test_" + secrets.token_hex(6)
    with tempfile.TemporaryDirectory() as temp:
        private = Path(temp)
        backup = private / "test-schema.sql"
        fixture = private / "fixture.json"
        upload_dir = private / "uploads"
        upload_dir.mkdir()
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            http_port = sock.getsockname()[1]
        address = f"127.0.0.1:{http_port}"
        env = dict(os.environ, RMS_ENV="development", RMS_DB_HOST="127.0.0.1", RMS_DB_PORT=port,
                   RMS_DB_USER="root", RMS_DB_PASSWORD="", RMS_DB_NAME=database, RMS_ROLLOUT_TEST_DB=database,
                   RMS_UPLOAD_DIR=str(upload_dir), RMS_DOC_SIGNING_SECRET=secrets.token_hex(32),
                   RMS_APP_URL="http://" + address, RMS_HTTP_TEST_PORT=str(http_port), RMS_HTTP_FIXTURE_FILE=str(fixture),
                   RMS_PAYMENT_SECRET=secrets.token_hex(32), RMS_UPI_PAYEE="fixture@upi")
        for key in ("RMS_WORKSPACE", "RMS_DIRECTORY_FILE", "RMS_WORKSPACE_DIRECTORY_URL"):
            env.pop(key, None)

        def run(args, **options):
            return subprocess.run(args, check=True, env=env, cwd=root, **options)

        template = Path(os.environ["LOCALAPPDATA"]) / "MalikSync" / "development" / "rollout-test-schema.sql" if os.name == "nt" else None
        if template is not None and template.is_file():
            backup.write_bytes(template.read_bytes())
        else:
            with backup.open("wb") as output:
                run([dump, *local, "--no-data", "--skip-lock-tables", "renter_rollout_test"], stdout=output)
        run([mysql, *local, "-e", "CREATE DATABASE " + database])
        try:
            with backup.open("rb") as schema:
                run([mysql, *local, database], stdin=schema)
            target = ["--database=" + database, "--backup=" + str(backup)]
            for script in ("20261202_workspace_hardening.php", "20261202_document_access_logs.php"):
                for _ in range(2):
                    run([php, "migrations/" + script, *target])
            run([php, "tests/prepare_rollout_fixture.php"])
            copy = [php, "tools/migrate_uploads_to_private_dir.php", *target, "--web-root=" + str(root / "website")]
            for flags, expected in [(["--check"], "pending 2"), ([], "Copied 1, verified 1"), (["--check"], "pending 0")]:
                report = run([*copy, *flags], capture_output=True, text=True).stdout
                print(report.strip(), flush=True)
                assert expected in report and "errors 0" in report
            with (private / "server.log").open("wb") as log:
                server = subprocess.Popen([php, "-d", "extension=gd", "-d", "session.save_path=" + temp,
                                           "-S", address, "-t", "website", "tests/rollout_router.php"],
                                          env=env, cwd=root, stdout=log, stderr=log)
                try:
                    for _ in range(50):
                        if server.poll() is not None:
                            raise RuntimeError("Test server failed to start")
                        try:
                            with socket.create_connection(("127.0.0.1", http_port), .1):
                                break
                        except OSError:
                            time.sleep(.1)
                    run([sys.executable, "-B", "tests/http_rollout_test.py"])
                except subprocess.CalledProcessError:
                    log.flush()
                    for line in (private / "server.log").read_text(errors="replace").splitlines():
                        if "Document service:" in line or "Fatal error:" in line:
                            print(line, file=sys.stderr)
                    raise
                finally:
                    server.terminate()
                    server.wait()
        finally:
            run([mysql, *local, "-e", "DROP DATABASE " + database])
            if fixture.exists():
                filename = json.loads(fixture.read_text())["security"]["profile"]
                if re.fullmatch(r"rms-test-[0-9a-f]{10}\.png", filename):
                    (root / "website/uploads/profiles" / filename).unlink(missing_ok=True)


if __name__ == "__main__":
    main()
