<?php
// renter/process_payment.php
session_start();
require_once "../db.php";

if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

$user_id = (int) $_SESSION['user_id'];
$return_url = $_POST['return_url'] ?? 'dashboard.php';
if (!in_array($return_url, ['dashboard.php', 'my-bills.php', 'my-payments.php', 'electricity-record.php', 'payment-history.php'], true)) $return_url = 'dashboard.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_payment_notif'])) {
    if (!verifyCsrfToken($_POST['csrf'] ?? '')) {
        $_SESSION['payment_error'] = "Invalid CSRF token.";
        header("Location: " . $return_url);
        exit;
    } else {
        $b_type = $_POST['bill_type'] ?? 'general';
        $b_id = !empty($_POST['bill_id']) ? (int)$_POST['bill_id'] : 0;
        require_once __DIR__ . '/../backend/includes/accounting_store.php';
        $payment_method = $_POST['payment_method'] ?? 'UPI';
        $tr_id = trim((string)($_POST['transaction_id'] ?? ''));
        if (!in_array($payment_method, ['UPI','Cash','Bank Transfer'], true)) {
            $_SESSION['payment_error'] = 'Choose a valid payment method.';
            header('Location: '.$return_url);
            exit;
        }
        if ($payment_method === 'UPI' && !preg_match('/^\d{12}$/D', $tr_id)) {
            $_SESSION['payment_error'] = 'Invalid UTR. Please enter exactly 12 digits.';
            header('Location: '.$return_url);
            exit;
        }
        try {
            // Serialize web claims with mobile claims, payment posting and move-out.
            accounting_query($conn,'START TRANSACTION');
            if (!accounting_query($conn,"SELECT id FROM users WHERE id=$user_id AND status='active' FOR UPDATE")->num_rows) {
                throw new InvalidArgumentException('Resident account is unavailable.');
            }
            $paise = accounting_paise($_POST['amount'] ?? '0');
            if ($paise <= 0 || !in_array($b_type, ['rent','electricity','elec_rent','total','monthly','general','advance','onboarding'], true)) {
                throw new InvalidArgumentException('Invalid amount or payment type.');
            }
            if (in_array($b_type, ['rent','electricity','elec_rent'], true)) {
                $table = $b_type === 'rent' ? 'rent' : 'electricity';
                $field = $table === 'rent' ? 'rent_amount' : 'total_amount';
                $bill = mysqli_fetch_assoc(accounting_query($conn, "SELECT $field FROM $table WHERE id=$b_id AND user_id=$user_id"));
                if (!$bill) throw new InvalidArgumentException('Bill not found for this account.');
                $balance = accounting_paise($bill[$field]) - accounting_bill_paid($conn, $user_id, $table, $b_id);
            } elseif ($b_type === 'onboarding') {
                $profile = mysqli_fetch_assoc(accounting_query($conn, "SELECT security_deposit,fixed_rent,rent_billing_mode FROM users WHERE id=$user_id"));
                $balance = max(0, accounting_paise($profile['security_deposit']) - accounting_deposit_paid($conn, $user_id));
                if (!$profile['rent_billing_mode']) $balance += accounting_paise($profile['fixed_rent']);
            } else {
                if ($b_id > 0) throw new InvalidArgumentException('Invalid bill reference.');
                $month = $b_type === 'monthly' ? accounting_month($_POST['bill_month'] ?? '') : null;
                $balance = accounting_balances($conn, $user_id, $month)['net_paise'];
            }
            if ($paise > $balance) throw new InvalidArgumentException('Amount exceeds the outstanding balance.');
            $amt = accounting_decimal($paise);
        } catch (Throwable $failure) {
            mysqli_rollback($conn);
            $_SESSION['payment_error'] = 'Invalid payment amount or bill.';
            header('Location: ' . $return_url);
            exit;
        }

        if (!empty($_POST['bill_month']) && $_POST['bill_month'] !== 'undefined') {
            $p_month = date('F Y', strtotime($_POST['bill_month'].'-01'));
        } else {
            if ($b_type === 'total') {
                $p_month = 'Total Balance';
            } elseif ($b_type === 'onboarding') {
                $p_month = 'Onboarding & Advance';
            } else {
                $p_month = 'Miscellaneous';
            }
        }
        $sys_tx_id = 'TXN-' . date('md') . '-' . strtoupper(bin2hex(random_bytes(4)));
        try {
            if (empty($tr_id)) {
                $prefix = ($payment_method === 'Cash') ? 'CASH-' : 'BANK-';
                $tr_id = $prefix . date('Ymd') . '-' . strtoupper(substr(md5($sys_tx_id), 0, 6));
            }
            $is_duplicate = false;
            if ($payment_method === 'UPI' && !empty($tr_id)) {
                $check_stmt = $conn->prepare("
                    SELECT id FROM payment_notifications WHERE transaction_id = ? AND status IN ('Pending','Approved')
                    UNION 
                    SELECT id FROM payments WHERE transaction_id = ?
                ");
                mysqli_stmt_bind_param($check_stmt, "ss", $tr_id, $tr_id);
                mysqli_stmt_execute($check_stmt);
                $check_res = mysqli_stmt_get_result($check_stmt);
                if (mysqli_num_rows($check_res) > 0) {
                    $is_duplicate = true;
                }
            } else if ($payment_method === 'Cash' || $payment_method === 'Bank Transfer') {
                // Check for duplicate cash/bank applications within the last 5 minutes to prevent spam
                $check_stmt = $conn->prepare("SELECT id FROM payment_notifications WHERE user_id = ? AND amount = ? AND payment_method = ? AND status IN ('Pending','Approved') AND created_at >= NOW() - INTERVAL 5 MINUTE");
                mysqli_stmt_bind_param($check_stmt, "iss", $user_id, $amt, $payment_method);
                mysqli_stmt_execute($check_stmt);
                $check_res = mysqli_stmt_get_result($check_stmt);
                if (mysqli_num_rows($check_res) > 0) {
                    $is_duplicate = true;
                }
            }
            
            // Advanced Validation: Check if a request already exists to prevent duplicate submissions
            $is_duplicate_request = false;
            $duplicate_msg = "";

            if (!$is_duplicate) {
                if ($b_id > 0) {
                    // Specific bill check
                    $chk_stmt = $conn->prepare("SELECT status FROM payment_notifications WHERE user_id = ? AND bill_id = ? AND status = 'Pending'");
                    mysqli_stmt_bind_param($chk_stmt, "ii", $user_id, $b_id);
                    mysqli_stmt_execute($chk_stmt);
                    $res = mysqli_stmt_get_result($chk_stmt);
                    if ($row = mysqli_fetch_assoc($res)) {
                        $is_duplicate_request = true;
                        $duplicate_msg = "You already have a Pending payment request for this bill.";
                    }
                } else if ($b_type === 'total') {
                    // Clear all dues check
                    $chk_stmt = $conn->prepare("SELECT status FROM payment_notifications WHERE user_id = ? AND bill_type = 'total' AND status = 'Pending'");
                    mysqli_stmt_bind_param($chk_stmt, "i", $user_id);
                    mysqli_stmt_execute($chk_stmt);
                    $res = mysqli_stmt_get_result($chk_stmt);
                    if (mysqli_num_rows($res) > 0) {
                        $is_duplicate_request = true;
                        $duplicate_msg = "You already have a Pending request to clear all dues.";
                    }
                } else if ($b_type === 'onboarding') {
                    // Onboarding payment check
                    $chk_stmt = $conn->prepare("SELECT status FROM payment_notifications WHERE user_id = ? AND bill_type = 'onboarding' AND status = 'Pending'");
                    mysqli_stmt_bind_param($chk_stmt, "i", $user_id);
                    mysqli_stmt_execute($chk_stmt);
                    $res = mysqli_stmt_get_result($chk_stmt);
                    if (mysqli_num_rows($res) > 0) {
                        $is_duplicate_request = true;
                        $duplicate_msg = "You already have a Pending request for Onboarding Dues.";
                    }
                } else {
                    // General / Advance payment check
                    $chk_stmt = $conn->prepare("SELECT status FROM payment_notifications WHERE user_id = ? AND bill_type = 'general' AND amount = ? AND status = 'Pending' AND DATE(created_at) = CURDATE()");
                    mysqli_stmt_bind_param($chk_stmt, "is", $user_id, $amt);
                    mysqli_stmt_execute($chk_stmt);
                    $res = mysqli_stmt_get_result($chk_stmt);
                    if (mysqli_num_rows($res) > 0) {
                        $is_duplicate_request = true;
                        $duplicate_msg = "You already have a Pending advance payment for this exact amount today.";
                    }
                }
            }

            if ($is_duplicate) {
                $_SESSION['payment_error'] = "This UTR number has already been submitted. Please check your transaction ID.";
            } else if ($is_duplicate_request) {
                $_SESSION['payment_error'] = $duplicate_msg;
            } else {
                $stmt = $conn->prepare("INSERT INTO payment_notifications (user_id, bill_type, bill_id, amount, transaction_id, month, payment_method, sys_tx_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                mysqli_stmt_bind_param($stmt, "isisssss", $user_id, $b_type, $b_id, $amt, $tr_id, $p_month, $payment_method, $sys_tx_id);
                if (mysqli_stmt_execute($stmt)) {
                    $_SESSION['payment_success'] = "Payment approval request submitted successfully!";
                } else {
                    $_SESSION['payment_error'] = mysqli_stmt_errno($stmt) === 1062 ? 'This payment reference is already in use.' : 'Unable to submit payment request.';
                }
                mysqli_stmt_close($stmt);
            }
            accounting_query($conn, 'COMMIT');
        } catch (Throwable $failure) {
            mysqli_rollback($conn);
            unset($_SESSION['payment_success']);
            $_SESSION['payment_error'] = $failure->getCode() === 1062
                ? 'This payment reference is already in use.' : 'Unable to submit payment request.';
        }
        header("Location: " . $return_url);
        exit;
    }
}

// Fallback if accessed without POST
header("Location: dashboard.php");
exit;
?>
