<?php
require_once "db.php";
require_once "admin/utils_mailer.php";
session_start();

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$success = "";
$error = "";

$workspace = TenantConnectionManager::workspaceSlug();
if (isset($_SESSION['reset_step']) && ($_SESSION['reset_workspace'] ?? null) !== $workspace) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        http_response_code(403);
        exit('Start password recovery in this workspace.');
    }
    unset($_SESSION['reset_step'], $_SESSION['reset_user_id'], $_SESSION['reset_request_id'], $_SESSION['reset_grant']);
}
$step = $_SESSION['reset_step'] ?? 1;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf'] ?? null)) {
        http_response_code(403);
        exit('Reload the page and try again.');
    }
    // An invited resident must claim their account before using password recovery.
    $enrollment = mysqli_query($conn, "SELECT 1 FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='resident_enrollment'");
    if (!$enrollment) {
        http_response_code(503);
        exit('Password recovery is temporarily unavailable.');
    }
    $claimedAccount = mysqli_num_rows($enrollment)
        ? ' AND NOT EXISTS (SELECT 1 FROM resident_enrollment e WHERE e.resident_id=users.id AND e.claimed_at IS NULL)'
        : '';
    if ($step == 1 && isset($_POST['send_otp'])) {
        unset($_SESSION['reset_user_id'], $_SESSION['reset_request_id'], $_SESSION['reset_grant']);
        $_SESSION['reset_workspace'] = $workspace;
        $username = trim($_POST['username'] ?? '');

        if ($username === '') {
            $error = "Please enter your username.";
        } else {
            $stmt = mysqli_prepare($conn, "SELECT id, name, email FROM users WHERE username = ?" . $claimedAccount);
            mysqli_stmt_bind_param($stmt, "s", $username);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);

            if ($result && mysqli_num_rows($result) === 1) {
                $user = mysqli_fetch_assoc($result);
                $email = $user['email'];

                if (!empty($email)) {
                    $id = (int)$user['id'];
                    try {
                        $otp = (string)random_int(100000, 999999);
                        $hash = password_hash($otp, PASSWORD_BCRYPT);
                        $issue = mysqli_prepare($conn, "INSERT INTO resident_recovery_codes (resident_id,otp_hash,expires_at)
                            VALUES (?,?,DATE_ADD(NOW(),INTERVAL 15 MINUTE))
                            ON DUPLICATE KEY UPDATE otp_hash=IF(expires_at<=NOW(),VALUES(otp_hash),otp_hash),
                            attempts=IF(expires_at<=NOW(),0,attempts),expires_at=IF(expires_at<=NOW(),VALUES(expires_at),expires_at)");
                        if (!$issue) throw new RuntimeException('Recovery migration required.');
                        mysqli_stmt_bind_param($issue, 'is', $id, $hash);
                        if (!mysqli_stmt_execute($issue)) throw new RuntimeException('Unable to issue recovery code.');
                        if (mysqli_stmt_affected_rows($issue) > 0) send_password_reset_otp($email, $user['name'] ?: $username, $otp);
                        $issued = accounting_query($conn, "SELECT otp_hash FROM resident_recovery_codes WHERE resident_id=$id")->fetch_row();
                        $_SESSION['reset_request_id'] = hash('sha256', $issued[0]);
                        $_SESSION['reset_user_id'] = $id;
                    } catch (Throwable $failure) {
                        error_log('Recovery issue failed: ' . $failure->getMessage());
                    }
                }
            }
            $_SESSION['reset_step'] = $step = 2;
            $success = 'If recovery is available for this account, a code will arrive by email.';
        }
    } elseif ($step == 2 && isset($_POST['verify_otp'])) {
        $entered = is_string($_POST['otp'] ?? null) ? trim($_POST['otp']) : '';
        $id = (int)($_SESSION['reset_user_id'] ?? 0);
        try {
            $grant = accounting_atomic($conn, function () use ($conn, $id, $entered, $workspace) {
                $row = mysqli_fetch_assoc(accounting_query($conn, "SELECT otp_hash,attempts,UNIX_TIMESTAMP(expires_at) AS expiry
                    FROM resident_recovery_codes WHERE resident_id=$id AND expires_at>NOW() FOR UPDATE"));
                if (!$row || (int)$row['attempts'] >= 5 ||
                    hash('sha256', $row['otp_hash']) !== ($_SESSION['reset_request_id'] ?? null)) return null;
                if (!preg_match('/^[0-9]{6}$/D', $entered) || !password_verify($entered, $row['otp_hash'])) {
                    accounting_query($conn, "UPDATE resident_recovery_codes SET attempts=attempts+1 WHERE resident_id=$id");
                    return null;
                }
                $grant = ['workspace_slug'=>$workspace, 'resident_id'=>$id, 'request_id'=>$_SESSION['reset_request_id'],
                    'expires_at'=>(int)$row['expiry'], 'token'=>bin2hex(random_bytes(32))];
                $verifier = auth_recovery_verifier($grant);
                $stmt = $conn->prepare('UPDATE resident_recovery_codes SET otp_hash=?, attempts=5 WHERE resident_id=?');
                $stmt->bind_param('si', $verifier, $id);
                if (!$stmt->execute() || $stmt->affected_rows !== 1) throw new RuntimeException('Unable to issue recovery grant.');
                return $grant;
            });
            if ($grant !== null) {
                $_SESSION['reset_step'] = $step = 3;
                $_SESSION['reset_grant'] = $grant;
                $success = 'Code verified. Enter your new password.';
            } else {
                $error = 'Invalid or expired verification code.';
            }
        } catch (Throwable $failure) {
            error_log('Recovery verification failed: ' . $failure->getMessage());
            $error = 'Invalid or expired verification code.';
        }
    } elseif ($step == 3 && isset($_POST['reset_password'])) {
        $new_password = $_POST['new_password'] ?? '';
        $confirm_password = $_POST['confirm_password'] ?? '';
        $user_id = (int)($_SESSION['reset_user_id'] ?? 0);
        $grant = $_SESSION['reset_grant'] ?? null;
        if (!$user_id || !is_array($grant) || $grant['expires_at'] <= time()) {
            unset($_SESSION['reset_step'], $_SESSION['reset_user_id'], $_SESSION['reset_grant'], $_SESSION['reset_request_id']);
            header('Location: forgot-password.php', true, 303);
            exit;
        }

        if ($new_password === '' || $confirm_password === '') {
            $error = "Please fill in all fields.";
        } elseif ($new_password !== $confirm_password) {
            $error = "Passwords do not match.";
        } elseif (strlen($new_password) < 6) {
            $error = "Password must be at least 6 characters long.";
        } else {
            try {
                $hashed_new = auth_new_password($new_password);
                accounting_atomic($conn, function () use ($conn, $claimedAccount, $user_id, $hashed_new, $grant) {
                    auth_consume_recovery_grant($conn, $grant, $user_id);
                    $update_stmt = mysqli_prepare($conn, "UPDATE users SET password=?,must_change_password=0 WHERE id=? AND status='active'" . $claimedAccount);
                    if (!$update_stmt) throw new RuntimeException('Unable to prepare password recovery.');
                    mysqli_stmt_bind_param($update_stmt, 'si', $hashed_new, $user_id);
                    if (!mysqli_stmt_execute($update_stmt) || mysqli_stmt_affected_rows($update_stmt) !== 1) {
                        throw new InvalidArgumentException('Password recovery is unavailable for this account.');
                    }
                    auth_revoke_account($conn, 'resident', (int)$user_id);
                    auth_audit($conn, 'PASSWORD_RESET', 'resident', (int)$user_id);
                });
                $success = "Password updated successfully! You can now log in.";
                unset($_SESSION['reset_step']);
                unset($_SESSION['reset_email']);
                unset($_SESSION['reset_user_id'], $_SESSION['reset_request_id'], $_SESSION['reset_grant']);
                $step = 4; // Complete state
            } catch (InvalidArgumentException $failure) {
                $error = $failure->getMessage();
            } catch (Throwable $failure) {
                error_log('Resident password recovery failed: ' . $failure->getMessage());
                $error = "Failed to update password. System error.";
            }
        }
    } elseif (isset($_POST['cancel'])) {
         unset($_SESSION['reset_step']);
         unset($_SESSION['reset_email']);
         unset($_SESSION['reset_user_id'], $_SESSION['reset_request_id'], $_SESSION['reset_grant']);
         header("Location: login.php");
         exit;
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Reset Password | MalikSync</title>
  <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
  <link rel="icon" type="image/png" href="assets/img/favicon.png?v=maliksync">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/css/main.css">
  <style>
      .otp-inputs { display: flex; gap: 10px; justify-content: center; margin-bottom: 20px; }
      .otp-inputs input { width: 45px; height: 55px; text-align: center; font-size: 24px; font-weight: 700; border-radius: 12px; border: 1.5px solid #e2e8f0; background: rgba(255,255,255,0.8); }
      .otp-inputs input:focus { border-color: #6366f1; outline: none; background: white; }
  </style>
<link rel="stylesheet" href="assets/css/scrollbars.css?v=1">
</head>
<body class="bg-mesh-glass centered-layout">

<!-- Background Shapes -->
<div class="bg-shape shape-1"></div>
<div class="bg-shape shape-2"></div>

<div style="width: 100%; max-width: 440px;">
    <!-- Main Glass Card -->
    <div class="glass-panel animate-fade-in" style="margin-top: 40px; margin-bottom: 40px;">
        <div style="text-align: center; margin-bottom: 32px;">
            <img src="assets/img/logo.png?v=maliksync" alt="Logo" style="width: 64px; height: 64px; border-radius: 16px; margin-bottom: 16px; box-shadow: 0 8px 16px rgba(0,0,0,0.1);">
            <h1 style="font-size: 26px; font-weight: 700; color: var(--text-main); margin-bottom: 8px;">Reset Password</h1>
            <?php if ($step == 1): ?><p style="color: var(--text-muted); font-size: 15px;">Enter your username to receive an OTP</p><?php endif; ?>
            <?php if ($step == 2): ?><p style="color: var(--text-muted); font-size: 15px;">Check your email for the verification code.</p><?php endif; ?>
            <?php if ($step == 3): ?><p style="color: var(--text-muted); font-size: 15px;">Create a new secure password.</p><?php endif; ?>
        </div>

        <?php if ($error !== ""): ?>
            <div style="background: rgba(239, 68, 68, 0.1); border: 1px solid rgba(239, 68, 68, 0.2); color: #dc2626; padding: 12px; border-radius: 8px; font-size: 14px; margin-bottom: 24px; font-weight: 500;">
                <?php echo htmlspecialchars($error); ?>
            </div>
        <?php endif; ?>

        <?php if ($success !== ""): ?>
            <div style="background: rgba(16, 185, 129, 0.1); border: 1px solid rgba(16, 185, 129, 0.2); color: #10B981; padding: 12px; border-radius: 8px; font-size: 14px; margin-bottom: 24px; font-weight: 500;">
                <?php echo htmlspecialchars($success); ?>
            </div>
        <?php endif; ?>

        <?php if ($step == 4): ?>
            <!-- Success fully complete -->
            <a href="login.php" class="btn btn-primary hover-lift" style="width: 100%; display: flex; justify-content: center; text-decoration: none; padding: 14px;">Back to Login</a>
        <?php else: ?>
            <form method="POST" autocomplete="off" id="resetForm">
                <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($_SESSION['csrf']); ?>">
                
                <?php if ($step == 1): ?>
                    <div class="form-group hover-lift" style="margin-bottom: 28px;">
                        <label class="form-label" style="margin-left: 2px;">Username</label>
                        <input name="username" class="glass-input" placeholder="john.doe" value="<?php echo htmlspecialchars($_POST['username'] ?? ''); ?>" required autofocus>
                    </div>
                    <button type="submit" name="send_otp" class="btn btn-primary hover-lift" style="width: 100%; padding: 14px;">Send Verification OTP</button>
                    
                <?php elseif ($step == 2): ?>
                    <div style="text-align: center; margin-bottom: 24px;">
                        <p style="font-size: 14px; color: var(--text-main); font-weight: 500;">Check the email address associated with your account.</p>
                    </div>
                    
                    <input type="hidden" name="otp" id="hiddenOtp" required>
                    <div class="otp-inputs">
                        <input type="text" maxlength="1" class="otp-box" autofocus>
                        <input type="text" maxlength="1" class="otp-box">
                        <input type="text" maxlength="1" class="otp-box">
                        <input type="text" maxlength="1" class="otp-box">
                        <input type="text" maxlength="1" class="otp-box">
                        <input type="text" maxlength="1" class="otp-box">
                    </div>
                    
                    <button type="submit" name="verify_otp" class="btn btn-primary hover-lift" style="width: 100%; padding: 14px; margin-top: 10px;">Verify Code</button>
                    <button type="submit" name="cancel" class="btn btn-outline hover-lift" formnovalidate style="width: 100%; justify-content: center; padding: 14px; margin-top: 12px; font-size: 14px; background: transparent;">Cancel Reset</button>
                    
                <?php elseif ($step == 3): ?>
                    <div class="form-group hover-lift">
                        <label class="form-label" style="margin-left: 2px;">New Password</label>
                        <div style="position: relative;">
                            <input type="password" name="new_password" class="glass-input pwd-input" placeholder="Min 6 chars" required minlength="6" autofocus style="padding-right: 40px;">
                            <i class='bx bx-hide pwd-toggle' style="position: absolute; right: 12px; top: 50%; transform: translateY(-50%); cursor: pointer; color: var(--text-muted); font-size: 20px;"></i>
                        </div>
                    </div>

                    <div class="form-group hover-lift" style="margin-bottom: 28px;">
                        <label class="form-label" style="margin-left: 2px;">Confirm Password</label>
                        <div style="position: relative;">
                            <input type="password" name="confirm_password" class="glass-input pwd-input" placeholder="Re-type new password" required style="padding-right: 40px;">
                            <i class='bx bx-hide pwd-toggle' style="position: absolute; right: 12px; top: 50%; transform: translateY(-50%); cursor: pointer; color: var(--text-muted); font-size: 20px;"></i>
                        </div>
                    </div>

                    <button type="submit" name="reset_password" class="btn btn-primary hover-lift" style="width: 100%; padding: 14px;">Save New Password</button>
                <?php endif; ?>
            </form>
        <?php endif; ?>

        <?php if($step == 1): ?>
        <div style="text-align:center; margin-top:24px; font-size:14px;">
            <a href="login.php" style="color:var(--text-muted); font-weight:600; text-decoration: none; transition: 0.2s;">← Back to Resident Login</a>
        </div>
        <?php endif; ?>
    </div>
    
    <div style="text-align: center; margin-top: 24px; font-size: 13px; color: var(--text-muted); opacity: 0.8; margin-bottom: 20px;">
        © <?php echo date("Y"); ?> MalikSync
    </div>
</div>

<script>
    // OTP Box Logic
    const otpBoxes = document.querySelectorAll('.otp-box');
    const hiddenOtp = document.getElementById('hiddenOtp');
    const form = document.getElementById('resetForm');

    if (otpBoxes.length > 0) {
        otpBoxes[0].focus();

        otpBoxes.forEach((box, index) => {
            box.addEventListener('input', (e) => {
                if (e.target.value.length === 1) {
                    if (index < otpBoxes.length - 1) {
                        otpBoxes[index + 1].focus();
                    }
                }
                updateHiddenOtp();
            });

            box.addEventListener('keydown', (e) => {
                if (e.key === 'Backspace' && !e.target.value) {
                    if (index > 0) {
                        otpBoxes[index - 1].focus();
                    }
                }
            });
            
            box.addEventListener('paste', (e) => {
                e.preventDefault();
                const pasteData = e.clipboardData.getData('text').slice(0, 6).replace(/[^0-9]/g, '');
                if (pasteData) {
                    for (let i = 0; i < pasteData.length; i++) {
                         if(otpBoxes[i]) {
                             otpBoxes[i].value = pasteData[i];
                         }
                    }
                    if(pasteData.length < 6) otpBoxes[pasteData.length].focus();
                    else otpBoxes[5].focus();
                    updateHiddenOtp();
                }
            });
        });

        function updateHiddenOtp() {
            let otpVal = '';
            otpBoxes.forEach(b => otpVal += b.value);
            hiddenOtp.value = otpVal;
        }
        
        form.addEventListener('submit', (e) => {
            if(document.activeElement.name !== 'cancel' && !hiddenOtp.value) {
                updateHiddenOtp();
            }
        });
    }

    // Password Toggle
    document.querySelectorAll('.pwd-toggle').forEach(icon => {
        icon.addEventListener('click', function() {
            const input = this.previousElementSibling;
            if(input) {
                const type = input.getAttribute('type') === 'password' ? 'text' : 'password';
                input.setAttribute('type', type);
                this.classList.toggle('bx-show');
                this.classList.toggle('bx-hide');
            }
        });
    });
</script>

</body>
</html>
