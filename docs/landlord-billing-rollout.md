# Billing and landlord rollout

## Bill delivery and retries

The web form, mobile API, meter instructions and final bills write the invoice,
resident alert and queued email event in a single workspace transaction. No new
tables or historical mail backfill are needed. Set `RMS_APP_URL` to the trusted
workspace base URL including its path. Production requires HTTPS. An invalid
base URL leaves the email without a login button.

The first email attempt runs after commit. For automatic retries, schedule the
existing `admin/auto-reminders.php` job per workspace. Use POST with the
`X-RMS-Cron-Key` header matching the server's nonempty `RMS_CRON_KEY`, or CLI
from the admin directory with the same workspace environment and matching
`RMS_CRON_REQUEST_KEY`. This job also processes overdue reminders. Each run
handles up to 20 eligible bill emails per workspace. Confirmed failures become
eligible after 1, 2, 4 and 8 minutes, for at most five attempts including the
initial submission. Every attempt rechecks the invoice, owner, original email
address and current amount due. Retries do not create another in-app alert.

In the workspace's `accounting_events` view, filter by `reference` equal to
`bill-email-<invoice id>` and order by `id`. The queued record includes the
resident ID, invoice reference, app alert ID and a hash of the destination.
The latest event records the status. `bill_email_sent` means SMTP accepted
the message. Check mailbox delivery separately. A missing final SMTP reply
sets `bill_email_review`. A worker interrupted during submission also moves
to review on the first scan after 10 minutes. These events stop automatic
resends because the original message may have been accepted. Check the mail
provider's delivery history before considering a manual resend. Investigate
`bill_email_failed` for exhausted attempts or invalid addresses. A changed
recipient or missing invoice cancels the job with `bill_email_cancelled`.

### Windows localhost

The Windows task `Rentivo Local Bill Retries` runs
`C:\xampp\php\php-win.exe "C:\xampp\htdocs\renter-system\tools\local_bill_retries.php" --run`
every minute while the current user is signed in. It requires local MariaDB
on 127.0.0.1 port 3306 and reads the existing workspace settings under
`%LOCALAPPDATA%\MalikSync\development`. The worker processes eligible bill
emails for all residents using a separate scoped connection per workspace.
The configured sender still has to match the SMTP login. It never sends
overdue reminders or regenerates historical bills. Do not schedule the full
reminder job just to retry bill deliveries.

Run `C:\xampp\php\php.exe tools\local_bill_retries.php --check` from the
project root for a read-only count of eligible jobs in the next batch.
Use Windows Task Scheduler to check the last result or disable this task.
The integration test `python -B tests/five_landlords_test.py` uses a
disposable database and loopback SMTP capture. It rejects one bill per
resident, then runs two competing workers and a final scan. The fixture
commands require a separate database port and a loopback-only mail server.

## Invoice corrections

Use integer paise for charges and totals. Keep the original invoice period and its recorded rent period. Check meter continuity before saving a correction. Keep invoices with receipts out of direct editing. Reconcile legacy carried dues before making changes to affected invoices.

Next, add debit and credit adjustments linked to the original invoice. Record the reason, operator, timestamp, and idempotency key. Apply each adjustment and update the resident balance in one transaction. Verify the result against receipts, wallet credit, and deposits. Handle meter replacements and corrections that span multiple invoices as explicit workflows.

## Landlord workspaces

Keep the shared app in private testing until workspace isolation is enforced. Start with one workspace for the existing installation, then add landlord signup, workspace membership, properties, units, and leases.

1. Backfill existing records into the first workspace on a restored copy. Reconcile invoice and receipt counts, balances, deposits, and wallet credits before promoting the migration.
2. Resolve the active workspace from the authenticated account and validate membership on each request. Scope database relationships and uniqueness constraints by workspace, including property and unit numbers, billing periods, and receipt references.
3. Apply workspace checks to the website and mobile API, file downloads, exports, payment verification, notifications, and background jobs. Derive the payment destination from the verified workspace.
4. Test two landlords with overlapping unit numbers. Verify that each sees their own residents and balances and that cross-workspace reads, edits, downloads, and payment approvals are rejected.
5. Pilot with a small set of landlords after checking backup restoration and comparing tenant balances with the existing installation.

## Dedicated landlord deployments

The workspace option is for one PHP deployment per landlord. Give each deployment its own HTTPS hostname, document root and uploads directory, private PHP session storage, and MariaDB database and credentials. Set RMS_WORKSPACE to a unique slug and supply explicit RMS_DB_HOST, RMS_DB_NAME, RMS_DB_USER, and RMS_DB_PASSWORD in the server environment. Grant that database user access to its own database only. Use a separate PHP worker identity or hosting account per workspace so deployments cannot read each other's files or credentials. Configure the workspace's own payment destination and background jobs.

The landlord creates each renter account against that workspace's resident roster and shares the workspace URL and initial credentials privately. The renter signs in to that workspace. A dedicated mobile build can use the workspace HTTPS URL as EXPO_PUBLIC_RMS_URL. A shared build resolves the workspace by Landlord ID through the directory described below.

Before provisioning real landlords, verify two independent deployments with overlapping resident IDs and unit numbers. Check that a session or API token from one deployment is rejected by the other. Check database grants, documents, exports, jobs and payment destinations independently.

## Landlord IDs and resident invites

Apply the enrollment migration after a private backup:
`php migrations/20261130_enrollment.php --database=NAME --backup=PATH`.
The migration adds two tables and leaves existing resident and billing rows intact.

An operator can provision the first administrator of an empty dedicated workspace with `php tools/create_workspace_admin.php USERNAME`. Set the workspace database environment for that invocation and supply the password on standard input using a secret prompt or secret-management tool. The command creates the admin and its landlord ID together. Existing administrators receive a stable ID when opening **Resident Invites**.

1. In **Add Resident**, choose the private-invite option and save the resident's roster details and username.
2. Open **Resident Invites**, choose the resident, and issue an invite. Share the workspace setup page, username, landlord ID, and one-time invite code privately.
3. The resident enters the ID and invite code and chooses their own password, then signs in with the assigned username. The shared app resolves the Landlord ID and submits the invite directly from its native account setup form.
4. An invite expires after 48 hours. To replace a lost or expired invite, issue another from **Resident Invites**. A claimed profile drops out of the invite list.

A published landlord ID routes the shared app to a workspace. Account access requires a password or a one-time invite tied to a specific resident profile within that workspace.

## Shared mobile app and landlord signup

1. Prepare a separate PHP deployment and an empty schema for each landlord. Apply the accounting and enrollment migrations using the deployment's database credentials and a private backup. Set RMS_WORKSPACE, RMS_DB_HOST, RMS_DB_PORT, RMS_DB_NAME, RMS_DB_USER, RMS_DB_PASSWORD, RMS_UPI_ID and a unique RMS_PAYMENT_SECRET at least 32 bytes long. Configure RMS_PROPERTY_NAME, RMS_PROPERTY_ADDRESS, RMS_OWNER_NAME and, if needed, RMS_CRON_KEY. Keep the existing installation outside this provisioning step.
2. Generate a private activation code with `bin2hex(random_bytes(24))` and a separate server-only publication key with `bin2hex(random_bytes(32))`. Set `RMS_WORKSPACE_ACTIVATION_HASH` to the SHA-256 hex digest of the activation code. Set `RMS_WORKSPACE_ACTIVATION_EXPIRES_AT` and the manifest's `expires_at` to the same UTC Unix timestamp in seconds. The workspace also needs `RMS_WORKSPACE_PUBLISH_KEY` and `RMS_WORKSPACE_DIRECTORY_URL`. Share only the activation code with the prospective landlord.
3. On the trusted directory deployment, set `RMS_DIRECTORY_SIGNUP_FILE` to a private JSON manifest keyed by workspace slug. Set `RMS_DIRECTORY_REGISTRY_FILE` to a private writable SQLite file. Create an empty file to initialize a new registry and include it in backups. The directory PHP process needs PDO SQLite and write access to the file and its parent. The workspace PHP process needs cURL. Keep all these files outside the web root. Existing IDs can still be routed using `RMS_DIRECTORY_FILE`.

   ```json
   {
     "landlord-a": {
       "url": "https://landlord-a.example.com",
       "activation_hash": "SHA-256 hex digest of the activation code",
       "expires_at": 1893456000,
       "publish_hash": "SHA-256 hex digest of the publication key"
     }
   }
   ```

4. Build Expo with `EXPO_PUBLIC_RMS_DIRECTORY_URL` set to the directory's HTTPS base URL. The landlord enters their activation code, username, and password. After inserting the account, signup obtains a unique six-character ID from the directory, stores it in the workspace, and shows it in Expo with **Copy Landlord ID**. After signup, the activation code cannot create another account or issue another signup session. Once the landlord confirms receipt, remove the activation hash from the workspace and manifest. Keep the manifest's workspace URL and the registry entry for renter lookup.
5. Renters enter the Landlord ID on the Resident login form. The app looks up the workspace before submitting the invite or sign-in credentials. After sign-in, the session token stays with the selected workspace. For local tests, the directory may return HTTP workspace URLs only with RMS_DIRECTORY_ALLOW_HTTP=1 in a nonproduction environment. Expo release builds require HTTPS.

The integration test `python tests/workspace_signup_http_test.py` uses two temporary local schemas with separate database users and three loopback PHP servers. It checks lookup, signup and ID publication, records with repeated room and renter IDs, separate payees, cross-workspace token rejection, and a rejected cross-workspace write. Workspace deployment and database creation remain operator-managed. Public signup that provisions its own workspace requires a separate provisioning service.

## Authentication rollout

Run `php migrations/20261130_auth.php --database=NAME --backup=PATH` against each tenant database after the accounting and enrollment migrations. It adds login counters, refresh sessions, admin recovery codes and an append-only authentication audit. Existing password hashes remain valid. Ask users to sign in again once when enabling the workspace-scoped session format.

The directory resolves the Landlord ID to a dedicated deployment. Each deployment opens its database using server-side environment variables and verifies its own opaque tokens against its own session tables. Dedicated deployments share a directory-managed 15-minute login window. The IP bucket spans all workspaces, and the identifier bucket is scoped to the workspace. The counters reserve a slot before password verification, retain failed attempts, and release a successful attempt's slot. A dedicated workspace returns a temporary error if it cannot reach or authenticate to the central directory. The original installation without RMS_WORKSPACE continues to use local database counters. The public directory exposes workspace routing by ID; authentication failures shown in the login form use a generic message.

Configure `RMS_WORKSPACE_ACTIVATION_EXPIRES_AT` alongside the directory manifest expiry. Password recovery for the owning admin uses `RMS_ADMIN_RECOVERY_USERNAME`, a verified `RMS_ADMIN_RECOVERY_EMAIL`, and the existing SMTP configuration. The owning admin can issue a fresh resident reset invite in **Resident Invites**.

Files by area:

- `migrations/20261130_auth.php`, `website/backend/includes/auth_schema.php`, `auth_controls.php`, and `admin_recovery.php` provide the new schema and authentication controls.
- `website/backend/includes/api_auth.php`, `website/backend/api/auth/`, and the signup and claim handlers implement workspace-bound sessions and refresh rotation.
- `website/db.php`, both web login and logout pages, and the admin move-out, invite, and recovery pages enforce web auth and lifecycle changes.
- `rms-mobile/src/api.js` and the two account screens handle access-token refresh, remembered Landlord ID, Switch Landlord, and session creation after setup.

On physical Android and iOS, create a landlord in a test workspace, tap **Copy Landlord ID**, and paste it into a resident account setup form. Redeem the invite once. Restart the app and verify that Resident sign-in remembers the ID. Tap **Switch Landlord** and sign in to a second workspace. Leave an authenticated app open past 20 minutes, load its ledger and confirm refresh succeeds, then sign out and verify protected screens require sign-in. For HTTPS web QA, inspect that the session cookie has Secure, HttpOnly and SameSite=Strict, and verify admin recovery email arrives and the code expires after 15 minutes.

### Central login limits and activation redemption

Re-run the additive auth migration on each dedicated workspace to create `workspace_activation_receipts`. The private SQLite registry creates its central attempt and redemption tables when the directory opens it. Keep `RMS_WORKSPACE_DIRECTORY_URL` and `RMS_WORKSPACE_PUBLISH_KEY` configured after signup. Keep the manifest entry, workspace URL, and publication-key hash so sign-in can use the central limits. Retire any old activation hashes from signups that predate the central redemption table.

The directory reserves the activation digest before assigning the Landlord ID. The tenant transaction commits the admin and a receipt together. The workspace then confirms redemption centrally. The central directory blocks confirmed codes and the tenant receipt blocks duplicate creation even if confirmation is interrupted. To replay confirmations after an interruption, run `php tools/reconcile_workspace_activation.php` with the affected workspace's private environment. It reads the local receipts and confirms them in the directory without creating or changing any accounts. Back up the directory registry along with its private manifests.

## Security remediation configuration

Apply the additive auth migration after backing up the target database to create `resident_recovery_codes`. Previously issued resident email codes are retired. Set `RMS_APP_URL` to the trusted public workspace base URL for report links and resident welcome email. Set a randomly generated `RMS_CRON_KEY` before enabling automated reminders. HTTP automation sends a POST with the `X-RMS-Cron-Key` header. CLI automation provides the same credential through `RMS_CRON_REQUEST_KEY`.

Keep the directory signup manifest and SQLite registry outside both the Apache document root and the website directory. Give every workspace its own private PHP session directory, isolated filesystem permissions, and uploads folder. The PHP loopback test router emulates the protected upload rewrite for manual and automated development tests.

## Ledger reconciliation and private messages

Back up each target workspace database to a private file and verify the backup. With that workspace's database environment loaded and a migration account, run the following command once per database. The migration can be repeated.

```powershell
php migrations/20261201_workspace_messages.php --database=WORKSPACE_DB --backup=C:/private/backups/WORKSPACE_DB.sql
```

Open **Payments & Ledger** to check reconciliation findings for the listed renters across all months. Monetary findings identify the account or invoice and the signed difference in paise. The audit compares posted payments, reversals, and wallet transfers with invoice components, payment status, receipt allocations, adjustment history, and wallet balances. It verifies receipt signatures using the workspace signing key. A signature failure identifies the posting for review. The displayed balance still reflects the recorded postings. The audit never posts a correction. Older invoices may have only a status and older payments may have no independent receipt or signature. A balanced result establishes agreement among the available records. Retain original receipts when investigating differences.

The messaging endpoints return JSON. Web clients use `admin/messages.php` or `renter/messages.php`. Sign in again after upgrading to establish the workspace-bound messaging session. Mobile clients use `api/admin/messages.php` or `api/resident/messages.php` with their bearer token. GET reads the thread. POST sends `message_body` (up to 8,000 UTF-8 bytes). Admins supply `renter_id` on both methods. The resident identity comes from sign-in. Browser POSTs use form data and the `csrf` value returned by GET. Mobile POSTs use JSON. Render returned message text with `textContent` or the native text component.

Use a stable `RMS_WORKSPACE` on dedicated deployments. The original standalone installation derives its messaging scope from its configured database host, port, and name. Preserve this identity when moving a database or plan an explicit thread migration. Replies go to the last admin who wrote in the thread, then to the admin who issued the resident invite, then to the sole admin if there is exactly one. In a legacy workspace with multiple admins and no invite, an admin starts the thread.

## Workspace hardening migration

Use a maintenance window for each workspace. Pause billing, payment submissions, and logins while applying the migration and switching application releases. Keep a verified backup outside the web root. Run the following with the workspace database environment and its own backup path.

~~~sh
php migrations/20261202_workspace_hardening.php --database=WORKSPACE_DB --backup=/private/workspace.sql --check
php migrations/20261202_workspace_hardening.php --database=WORKSPACE_DB --backup=/private/workspace.sql
~~~

Preflight checks standalone rent and combined electricity invoices separately. January 2026, Jan 2026, and 2026-01 map to the same billing month. Paid invoices retain their period reservation. Invalid periods and duplicate renter/month pairs or active claim references stop preflight before schema changes. Review the reported record IDs against receipts before correcting any conflict. MariaDB commits DDL in stages. The migration can be rerun after a failed step. Roll back using the matching application version and backup.

- Existing refresh tokens start individual families with their existing expiry. Rotation preserves that expiry. Reuse revokes every access and refresh token in that family. Mobile logout submits the refresh token.
- Pending and approved claims reserve their trimmed, case-normalized transaction reference. Rejection releases it. An already posted payment still reserves its bank reference in the ledger.
- Regular billing closes on move-out. An authenticated billing request can set **final_bill=1** for the recorded departure month, on or after departure. The usual one-invoice-per-month, reading and charge checks still apply. Advance tenants owe no next-month rent on a final bill. The final posting records an audit event.
- Replace legacy unscoped report links after rollout. Send an authenticated, CSRF-protected form POST to **admin/api_reports.php?endpoint=share** with **report_type** and **billing_period** (YYYY-MM). Use **monthly_dashboard** for the combined report or one section such as **summary**. Revoke a link with an authenticated form POST to **?endpoint=revoke_share** using **share_token** and **csrf**. Links expire in 24 hours.
- Enable PHP GD with PNG, JPEG and WebP support. The developer portrait uses **website/uploads/profiles/**. Store renter images in the private directory described below. Deploy the local QR scripts under **website/assets/js/** with the PHP files.
- For a private schema export, set **RMS_DB_NAME** and run **php tools/generate-schema.php**, redirecting standard output to a private file. The existing admin sync tool reads **website/admin/schema.json**. Verify Apache denies HTTP access to that filename.

## Private document rollout

1. Pause uploads and document edits for the workspace. Back up its MariaDB database and the entire legacy uploads tree to a private location. Keep the deployment's workspace slug stable. For a standalone installation, keep the database host, port and database name stable as well.
2. Create a private directory outside the actual HTTP document root and outside the application directory. For example, use /home/account/domains/example.com/rms_uploads alongside public_html, or C:\xampp\rms_uploads outside htdocs. Grant the workspace PHP worker and migration account access. Use private filesystem permissions or Windows ACLs. Enable PHP fileinfo and GD with JPEG, PNG and WebP support.
3. Set **RMS_UPLOAD_DIR** to that directory in both the web worker and CLI environment. Set **RMS_DOC_SIGNING_SECRET** to a dedicated random secret of at least 32 characters per workspace. Generate one with **php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"** and store it in the deployment secret configuration. The fallback is the configured **RMS_PAYMENT_SECRET** environment variable. Set **RMS_APP_URL** to the workspace's HTTPS URL for reminder and receipt emails.
4. From the release directory, select the workspace's own database credentials and run the following commands. Replace PUBLIC_ROOT with Apache's actual DocumentRoot, including the parent htdocs directory for a nested XAMPP deployment. The schema migration creates the access log and the mapping from each renter's current database reference to an opaque private filename.

~~~sh
php migrations/20261202_document_access_logs.php --database=WORKSPACE_DB --backup=/private/workspace.sql
php tools/migrate_uploads_to_private_dir.php --database=WORKSPACE_DB --backup=/private/workspace.sql --web-root=PUBLIC_ROOT --check
php tools/migrate_uploads_to_private_dir.php --database=WORKSPACE_DB --backup=/private/workspace.sql --web-root=PUBLIC_ROOT
php tools/migrate_uploads_to_private_dir.php --database=WORKSPACE_DB --backup=/private/workspace.sql --web-root=PUBLIC_ROOT --check
~~~

5. Resolve every missing file, unsupported type or checksum mismatch reported against a renter and source column. The last check must show zero pending and zero errors. Copies have opaque names, and verification compares SHA-256 against the original when available. Inspect unreferenced legacy files separately because the copier needs a database owner. Keep the originals through acceptance and take a backup of the new private tree and the mapping table together.
6. Enable the release and Apache upload-denial rules together. Configure equivalent access denial on any other static server or CDN and purge old public upload URLs from caches. On staging, check a direct legacy URL returns 403, confirm a renter can view their own profile photo, and download a PDF both as its owner and as an admin. Refresh a browser page for a new 60-second link. The mobile app requests a fresh grant when opening a document. Verify its native viewer on iOS and Android before production rollout.
7. Inspect **document_access_logs** for UPLOAD, VIEW, DOWNLOAD and DENIED. PDF delivery and forced image downloads count as DOWNLOAD. Anonymous or invalid credentials use actor ID zero with the schema's renter role placeholder. An unverified path uses the [unsigned] marker. Audit outages prevent file delivery. Rotating the document secret invalidates outstanding links. Protect these logs with the same access and retention controls as other renter records.

For rollback, keep the private-file tree, its mappings, and writes since cutover. Pause writes before changing releases. Reverting only the PHP release would strand new private uploads. Restore and verify a matched backup in isolation before switching traffic.

## Private document verification

Run **python -B tests/run_document_rollout.py** from the repository root on the local XAMPP test host. The runner reads the schema of **renter_rollout_test**, creates a randomly named database, and starts PHP on a loopback port. Its documents, signing secrets, accounts and transactions are synthetic. Run **python -B tests/workspace_signup_http_test.py** for the separate two-workspace checks.

| Local check | Result |
|---|---|
| PHP syntax | 232 files passed |
| Git whitespace | Passed |
| Accounting unit | 18 checks passed |
| Accounting unit and database combined | 120 checks passed, including the 18 unit checks |
| Enrollment | Passed in two isolated workspace simulations |
| Rollout, accounting and document HTTP regressions | 150 checks passed |
| Workspace signup, isolation and cross-workspace document access | Passed on two independent workspace databases |
| Dashboard UPI and offline QR decoding | Both fixture landlords passed each suite |
| Expo production bundles | Android 1,088 modules and iOS 1,092 modules, one bundle per platform |

The copy drill migrated one image referenced by two database fields. The repeat check verified both references, with zero pending copies and zero errors. Both tenant fixtures used the same document signing key and relative filename to exercise workspace binding. The HTTP suite also exercised positive reads with cookies and bearer tokens, audit entries, modified and expired links, traversal rejection, PDF attachments, image re-encoding, private thumbnails and revocation after replacement or deletion.

Deployment-specific checks remain for Hostinger's Apache overrides, filesystem permissions and any CDN rules. The bundle exports do not exercise the native document picker or viewer on a physical phone.

### Files changed for private documents

```text
docs/landlord-billing-rollout.md
migrations/20261202_document_access_logs.php
rms-mobile/package-lock.json
rms-mobile/package.json
rms-mobile/src/api.js
rms-mobile/src/openPrivateDocument.js
rms-mobile/src/screens/ElectricityRecordsScreen.js
rms-mobile/src/screens/ResidentProfileScreen.js
rms-mobile/src/screens/ResidentsScreen.js
tests/http_rollout_test.py
tests/prepare_rollout_fixture.php
tests/rollout_router.php
tests/run_document_rollout.py
tests/workspace_signup_http_test.py
tools/migrate_uploads_to_private_dir.php
website/.htaccess
website/admin/delete-doc.php
website/admin/delete-renter.php
website/admin/download-agreement.php
website/admin/download.php
website/admin/edit-renter.php
website/admin/electricity-list.php
website/admin/generate_pdf.php
website/admin/manage-queries.php
website/admin/manage-renters.php
website/admin/save-bill.php
website/admin/slip.php
website/admin/update-electricity.php
website/admin/upload-aadhaar.php
website/admin/upload-agreement.php
website/admin/upload-electricity-doc.php
website/admin/utils_mailer.php
website/admin/view-renter.php
website/backend/api/admin/dashboard_stats.php
website/backend/api/admin/get_all_electricity.php
website/backend/api/admin/get_residents_directory.php
website/backend/api/resident/dashboard_stats.php
website/backend/api/resident/profile.php
website/backend/api/resident/upload_aadhar.php
website/backend/includes/SecureDocumentAccess.php
website/backend/includes/workspace_images.php
website/db.php
website/renter/documents.php
website/renter/profile.php
website/renter/queries.php
website/renter/upload-profile-pic.php
website/renter/views/desktop/about-dev_desktop.php
website/renter/views/desktop/dashboard_desktop.php
website/renter/views/desktop/documents_desktop.php
website/renter/views/desktop/electricity-record_desktop.php
website/renter/views/desktop/my-bills_desktop.php
website/renter/views/desktop/my-payments_desktop.php
website/renter/views/desktop/notices_desktop.php
website/renter/views/desktop/payment-approvals_desktop.php
website/renter/views/desktop/payment-history_desktop.php
website/renter/views/desktop/profile_desktop.php
website/renter/views/desktop/queries_desktop.php
website/renter/views/mobile/about-dev_mobile.php
website/renter/views/mobile/dashboard_mobile.php
website/renter/views/mobile/documents_mobile.php
website/renter/views/mobile/electricity-record_mobile.php
website/renter/views/mobile/my-bills_mobile.php
website/renter/views/mobile/my-payments_mobile.php
website/renter/views/mobile/notices_mobile.php
website/renter/views/mobile/payment-history_mobile.php
website/renter/views/mobile/profile_mobile.php
website/renter/views/mobile/queries_mobile.php
website/sw.js
website/uploads/.htaccess
website/view_document.php
```
