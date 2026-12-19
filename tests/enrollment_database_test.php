<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../website/backend/includes/enrollment.php';
require_once __DIR__ . '/../website/backend/includes/api_auth.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$port = (int)(getenv('ACCOUNTING_TEST_PORT') ?: 3308);
$a = new mysqli('127.0.0.1', 'root', '', 'accounting_test', $port);
$b = new mysqli('127.0.0.1', 'root', '', 'accounting_test', $port);
function verify_enrollment(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function rejects_enrollment(callable $action): void {
    try {
        $action();
    } catch (InvalidArgumentException $expected) {
        return;
    }
    throw new RuntimeException('Enrollment should have been rejected.');
}
$unclaimed = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
foreach ([$a, $b] as $db) {
    // Both simulations deliberately use the same local identifiers.
    $db->query('CREATE TEMPORARY TABLE admin (id INT PRIMARY KEY) ENGINE=InnoDB');
    $db->query("CREATE TEMPORARY TABLE users (id INT PRIMARY KEY, username VARCHAR(50), password VARCHAR(255), status VARCHAR(10) DEFAULT 'active', must_change_password INT DEFAULT 1) ENGINE=InnoDB");
    $db->query('CREATE TEMPORARY TABLE landlord_codes (admin_id INT PRIMARY KEY, code CHAR(13) UNIQUE) ENGINE=InnoDB');
    $db->query('CREATE TEMPORARY TABLE resident_enrollment (resident_id INT PRIMARY KEY, initial_fingerprint CHAR(64), invite_hash CHAR(64) UNIQUE, issued_by INT, expires_at DATETIME, claimed_at DATETIME) ENGINE=InnoDB');
    $db->query('CREATE TEMPORARY TABLE api_sessions (token_hash CHAR(64) PRIMARY KEY, account_id INT, role VARCHAR(20), password_fingerprint CHAR(64), expires_at DATETIME, revoked_at DATETIME NULL) ENGINE=InnoDB');
    $db->query('INSERT INTO admin VALUES (1),(2)');
    $db->query("INSERT INTO users (id,username,password) VALUES (1,'resident','$unclaimed'),(2,'existing','$unclaimed')");
    enrollment_prepare_resident($db, 1, $unclaimed);
}
$original = enrollment_issue($a, 1, 1);
verify_enrollment(strlen($original['code']) === 6 && preg_match('/[A-Z]/', $original['code']) && preg_match('/[2-9]/', $original['code']), 'New landlord IDs use six letters and digits.');
verify_enrollment($original['code'] === enrollment_landlord_code($a, 1), 'Landlord ID should remain stable.');
verify_enrollment($original['code'] !== enrollment_landlord_code($a, 2), 'Different admins should have distinct codes.');
$replacement = enrollment_issue($a, 1, 1);
$other = enrollment_issue($b, 1, 1);
$password = 'A private test passphrase';
rejects_enrollment(fn() => enrollment_issue($a, 1, 2));
rejects_enrollment(fn() => enrollment_claim($a, $original['code'], $original['token'], $password));
rejects_enrollment(fn() => enrollment_claim($a, enrollment_landlord_code($a, 2), $replacement['token'], $password));
rejects_enrollment(fn() => enrollment_claim($b, $replacement['code'], $replacement['token'], $password));
$b->query('UPDATE resident_enrollment SET expires_at=DATE_SUB(NOW(),INTERVAL 1 SECOND)');
rejects_enrollment(fn() => enrollment_claim($b, $other['code'], $other['token'], $password));
enrollment_claim($a, strtolower($replacement['code']), $replacement['token'], $password);
rejects_enrollment(fn() => enrollment_claim($a, $replacement['code'], $replacement['token'], $password));
rejects_enrollment(fn() => enrollment_issue($a, 1, 1));
$account = $a->query('SELECT password,must_change_password FROM users WHERE id=1')->fetch_assoc();
verify_enrollment(password_verify($password, $account['password']) && (int)$account['must_change_password'] === 0, 'Claim should set the final password.');
verify_enrollment($b->query('SELECT password FROM users WHERE id=1')->fetch_row()[0] === $unclaimed, 'A claim must leave the other workspace unchanged.');
verify_enrollment($a->query('SELECT password FROM users WHERE id=2')->fetch_row()[0] === $unclaimed, 'A claim must leave existing accounts unchanged.');
$session = api_issue_token($a, 1, 'resident', $account['password']);
verify_enrollment(api_validate_token($a, $session, 'resident')['id'] === 1, 'The activated account should accept a local API session.');
verify_enrollment(api_validate_token($b, $session, 'resident') === null, 'The other workspace must reject the API session.');
echo "Enrollment checks passed in two isolated workspace simulations.\n";
