# MalikSync hPanel staging

Use a new staging domain with a separate document root, an empty database and separate mail credentials. The SQL contains view and routine replacement statements. Import only into an empty schema.

1. Check PHP 8.2+, mysqli, PDO SQLite with SQLite 3.35+, mbstring, OpenSSL, fileinfo, GD, writable private storage, putenv and HTTPS. Confirm permission to create MariaDB functions, views, and triggers and to use separate restricted logins. Stop if the plan cannot enforce these grants.
2. Create a staging schema owner. In empty-schema.sql replace REPLACE_APP_USER with the exact restricted application username (including its hPanel prefix). Import as the schema owner. The app user needs SELECT on active_workspace and scoped_* views and SELECT, INSERT, UPDATE, DELETE on the remaining application views only. Use a separate provisioning login with INSERT on tenants only. Verify both logins lack direct access to shared_* tables. Keep the schema owner credentials offline.
3. Use the staging domain folder as the parent of public_html, website, tools and rentivo-private. Place only the two files from deploy/hpanel/public_html in its web root. Copy website outside the web root, excluding uploads, db_credentials.php, admin/schema.json, logs, backups and any personal files. In the sibling tools folder include hosted_signup.php and local_*.php only. Verify PHP can include these private files. Enable HTTPS and redirect HTTP at the hosting layer.
4. In rentivo-private create empty writable sessions and uploads directories and an empty directory.sqlite file. Restrict the directory to the application user. PHP creates routes.sqlite and registry tables. Set up the following private JSON files with actual staging values. The origin must be lowercase and have no trailing slash. Use an independent random 32-byte hex secret generated with PHP bin2hex(random_bytes(32)).

portal.json
    {"origin":"https://stage.example.com","DB_HOST":"localhost","DB_NAME":"DATABASE","DB_USER":"APP_USER","DB_PASSWORD":"APP_PASSWORD"}

provision.json
    {"user":"INSERT_ONLY_USER","password":"INSERT_ONLY_PASSWORD","secret":"64_RANDOM_HEX_CHARACTERS"}

smtp.json
    {"host":"SMTP_HOST","port":465,"username":"MAILBOX","password":"MAILBOX_PASSWORD","from":"MAILBOX"}

5. Use the mailbox provider's authenticated TLS settings (465 implicit TLS or 587 STARTTLS). Check actual inbox delivery, resend, expired and reused codes, registration with two distinct emails, six-digit codes, UPI destination, login, resident registration, tenant isolation and recovery. Confirm a user in one tenant cannot open the other's records. Check the host returns HTTPS=on and forwards Authorization to PHP.
6. Back up MariaDB including routines, views and triggers together with the private directory. Treat SQLite routing and hosted_keys as mandatory account data. Preserve the provisioning secret across deployments. For rollback disable the staging domain and restore a matching database and private directory snapshot.
