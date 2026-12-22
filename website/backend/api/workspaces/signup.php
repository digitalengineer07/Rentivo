<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../../includes/workspace_signup.php';
require_once __DIR__ . '/../../includes/api_auth.php';
header('Cache-Control: no-store');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        http_response_code(405);
        echo json_encode(['message'=>'Use POST to complete signup.']);
        exit;
    }
    $payload = json_decode(file_get_contents('php://input', false, null, 0, 4097), true);
    foreach (['activation_code', 'username', 'password'] as $field) {
        if (!is_string($payload[$field] ?? null)) throw new InvalidArgumentException('Complete all signup fields.');
    }
    $contact = null;
    if ((PHP_SAPI === 'cli-server' || defined('RENTIVO_LOCAL_APACHE')) && getenv('RMS_LOCAL_PAYEE_FILE') && getenv('RMS_ENV') === 'development') {
        require_once __DIR__.'/../../../../tools/local_accounts.php';
        $phone = local_phone($payload['phone'] ?? '');
        $registry = new PDO('sqlite:'.dirname(getenv('RMS_LOCAL_PAYEE_FILE')).'/directory.sqlite');
        $query = $registry->prepare("SELECT email FROM provisioning WHERE 'dev-'||slot=? AND ready=1 AND activation=?");
        $query->execute([getenv('RMS_WORKSPACE'),trim($payload['activation_code'])]);
        $email = $query->fetchColumn();
        $query->closeCursor();
        if (!$email) throw new InvalidArgumentException('Verify your email first.');
        $contact = [$email,$phone];
    }
    $result = workspace_signup($conn, trim($payload['activation_code']), trim($payload['username']), $payload['password'],
        function (int $adminId, string $passwordHash, string $landlordId) use ($conn) {
            auth_audit($conn, 'LOGIN_SUCCESS', 'admin', $adminId);
            return ['id'=>$landlordId] + api_issue_session($conn, $adminId, 'admin', $passwordHash);
        }, function (int $adminId) use ($conn,$contact) {
            if ($contact) {
                [$email,$phone] = $contact;
                $stmt = $conn->prepare('INSERT INTO mobile_owner_contacts(admin_id,email,phone) VALUES(?,?,?)');
                $stmt->bind_param('iss',$adminId,$email,$phone);
                if (!$stmt->execute()) {
                    if ($stmt->errno === 30001) throw new InvalidArgumentException('This email or phone number is already registered.');
                    throw new RuntimeException('Unable to register account details.');
                }
            }
        });
    http_response_code(201);
    echo json_encode($result);
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    echo json_encode(['message'=>$error->getMessage()]);
} catch (Throwable $error) {
    error_log('Workspace signup failed: ' . $error->getMessage());
    http_response_code(503);
    echo json_encode(['message'=>'Workspace signup is temporarily unavailable.']);
}
