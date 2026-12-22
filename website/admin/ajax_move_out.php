<?php
require_once '../db.php';
session_start();
require_once __DIR__ . '/../backend/includes/auth_controls.php';

if (!isset($_SESSION['admin'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Unauthorized access']);
    exit;
}

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Invalid request token.']);
        exit;
    }
    $user_id = isset($_POST['user_id']) ? (int)$_POST['user_id'] : 0;
    $move_out_date = (string)($_POST['move_out_date'] ?? '');

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $move_out_date);
    if ($user_id <= 0 || !$date || $date->format('Y-m-d') !== $move_out_date || $move_out_date > date('Y-m-d')) {
        echo json_encode(['success' => false, 'error' => 'Invalid data provided']);
        exit;
    }

    // Verify user exists and is currently active
    $check_q = $conn->query("SELECT id, name, email, status FROM users WHERE id = $user_id");
    if (mysqli_num_rows($check_q) === 0) {
        echo json_encode(['success' => false, 'error' => 'User not found']);
        exit;
    }
    $user_data = mysqli_fetch_assoc($check_q);
    if ($user_data['status'] !== 'active') {
        echo json_encode(['success' => false, 'error' => 'User is already moved out']);
        exit;
    }

    // Update the user to moved_out status
    try {
        accounting_atomic($conn, function () use ($conn, $move_out_date, $user_id) {
            $resident = accounting_query($conn, "SELECT status,joining_date,rent_billing_mode FROM users WHERE id=$user_id FOR UPDATE")->fetch_assoc();
            if ($resident && !in_array($resident['rent_billing_mode'], ['advance','arrears'], true)) {
                throw new InvalidArgumentException('Complete billing setup before recording move-out.');
            }
            if (!$resident || $resident['status'] !== 'active' || $move_out_date < $resident['joining_date']) {
                throw new InvalidArgumentException('Invalid move-out date or tenancy.');
            }
            $last = accounting_query($conn,"SELECT month,rent_month,rent_amount FROM electricity WHERE user_id=$user_id ORDER BY id DESC LIMIT 1 FOR UPDATE")->fetch_assoc();
            $next = $last ? (new DateTimeImmutable(accounting_month($last['month']).'-01'))->modify('+1 month')->format('Y-m')
                          : substr($resident['joining_date'],0,7);
            $departure = substr($move_out_date,0,7);
            if ($next > '' && $next < $departure) {
                throw new InvalidArgumentException('Bill all months before the departure month first.');
            }
            if ($last && (accounting_month($last['month']) > $departure ||
                ($last['rent_month'] && accounting_month($last['rent_month']) > $departure && accounting_paise($last['rent_amount']) > 0))) {
                throw new InvalidArgumentException('Correct charges after the departure month before move-out.');
            }
            $stmt = $conn->prepare("UPDATE users SET status='inactive', move_out_date=? WHERE id=? AND status='active'");
            if (!$stmt) throw new RuntimeException('Unable to prepare move-out.');
            mysqli_stmt_bind_param($stmt, 'si', $move_out_date, $user_id);
            if (!mysqli_stmt_execute($stmt) || mysqli_stmt_affected_rows($stmt) !== 1) {
                throw new RuntimeException('Unable to move out this resident.');
            }
            auth_revoke_account($conn, 'resident', $user_id);
            auth_audit($conn, 'ACCOUNT_VACATED', 'resident', $user_id);
        });
    } catch (InvalidArgumentException $error) {
        echo json_encode(['success'=>false,'error'=>$error->getMessage()]);
        exit;
    } catch (Throwable $error) {
        error_log('Move-out update failed: ' . $error->getMessage());
        echo json_encode(['success' => false, 'error' => 'Unable to update renter.']);
        exit;
    }
    // A mail failure cannot undo a committed departure or session revocation.
    $sent = false;
    if (!empty($user_data['email'])) {
        try {
            require_once 'utils_mailer.php';
            $sent = (bool)send_move_out_thank_you_email($user_data['email'], $user_data['name']);
        } catch (Throwable $failure) {
            error_log('Move-out email failed: ' . get_class($failure));
        }
    }
    echo json_encode(['success'=>true, 'email_sent'=>$sent, 'message'=>'Move-out recorded. ' .
        ($sent ? 'Thank-you email sent.' : 'No thank-you email was sent.')]);
} else {
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
}
?>
