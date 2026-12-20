<?php
// Authenticated landlord profile
require_once "../db.php";
session_start();

header('Cache-Control: private, no-store');
if (!isset($_SESSION['admin'],$_SESSION['admin_id'])) {
    header("Location: login.php");
    exit;
}

$admin_user = htmlspecialchars($_SESSION['admin'], ENT_QUOTES, 'UTF-8');
$admin_id = (int)$_SESSION['admin_id'];

$success_msg = "";
$error_msg = "";

/* Handle Password Change */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_pass'])) {
    if (!verifyCsrfToken($_POST['csrf'] ?? '')) {
        $error_msg = "Security validation failed. Please try again.";
    } else {
        $current_pass = $_POST['current_password'] ?? '';
        $new_pass = $_POST['new_password'] ?? '';
        $conf_pass = $_POST['confirm_password'] ?? '';

        try {
            if ($new_pass !== $conf_pass) throw new InvalidArgumentException('Passwords do not match.');
            auth_change_password($conn, 'admin', $admin_id, $current_pass, $new_pass);
            $_SESSION = [];
            session_destroy();
            header('Location: login.php', true, 303);
            exit;
        } catch (InvalidArgumentException $failure) {
            $error_msg = $failure->getMessage();
        } catch (Throwable $failure) {
            error_log('Admin password change failed: ' . $failure->getMessage());
            $error_msg = 'Unable to change password.';
        }
    }
}

require_once __DIR__.'/../backend/includes/account_profiles.php';
$owner = admin_profile_data($conn,$admin_id);
$active = $conn->query("SELECT COUNT(*) FROM users WHERE status='active'")->fetch_row()[0];
$sections = [
    'Account details'=>[
        'Full name'=>$owner['full_name'] ?? null,
        'Sign-in email'=>$owner['email'] ?? null,
        'Phone number'=>$owner['phone'] ?? null,
        'Date of birth'=>empty($owner['birth_date']) ? null : date('d M Y',strtotime($owner['birth_date'])),
        'Role'=>'Landlord / Administrator'
    ],
    'Property details'=>[
        'Property name'=>$owner['property_name'] ?? HOUSE_NAME,
        'Location'=>$owner['location'] ?? null,
        'Floors'=>$owner['floors'] ?? null,
        'Residents at registration'=>$owner['resident_count'] ?? null,
        'Active residents in workspace'=>$active
    ]
];
if (empty($owner['email'])) $sections['Account details']['Username'] = $_SESSION['admin'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta charset="UTF-8">
    <title>Admin Profile | MalikSync</title>
    <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=maliksync">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/admin-design-system.css">
<link rel="stylesheet" href="../assets/css/scrollbars.css?v=1">
<link rel="stylesheet" href="../assets/css/account-profile.css">
</head>
<body>

<?php include "sidebar.php"; ?>

<main class="main">
    <?php include 'header.php'; ?>

    <div class="owner-profile">
        <section class="owner-banner">
            <div>
                <small>ADMIN PROFILE</small>
                <h1><?= s($owner['full_name'] ?? $_SESSION['admin']) ?></h1>
                <p>Share your landlord code with residents when they register.</p>
            </div>
            <div class="owner-code">
                <span>Landlord code</span>
                <strong id="ownerCode"><?= s($owner['code'] ?? 'Not assigned') ?></strong>
                <?php if (!empty($owner['code'])): ?>
                <button type="button" id="copyCode" aria-live="polite"><i class="bx bx-copy"></i> Copy code</button>
                <?php endif; ?>
            </div>
        </section>
        <div class="owner-details">
            <?php foreach ($sections as $title=>$fields): ?>
            <section class="panel">
                <h2><?= s($title) ?></h2>
                <dl>
                <?php foreach ($fields as $label=>$value): ?>
                    <div><dt><?= s($label) ?></dt><dd><?= s($value ?? 'Not recorded') ?></dd></div>
                <?php endforeach; ?>
                </dl>
            </section>
            <?php endforeach; ?>
        </div>
        <nav class="owner-links" aria-label="Manage property">
            <a href="manage-renters.php">Manage residents &rarr;</a>
            <a href="tenancies.php">Properties &amp; settlements &rarr;</a>
        </nav>
            <div class="panel">
                <div class="panel-header">
                    <h2 style="font-size: 18px; font-weight: 700;">Security Settings</h2>
                    <p style="font-size: 13px; color: var(--text-gray);">Use 12 to 72 characters with at least two character types.</p>
                </div>

                <?php if($success_msg): ?>
                    <div style="background: #F0FDF4; color: #10B981; padding: 12px; border-radius: 12px; font-size: 13px; margin-bottom: 20px; border: 1px solid #DCFCE7;">
                        <i class='bx bx-check-circle'></i> <?php echo $success_msg; ?>
                    </div>
                <?php endif; ?>

                <?php if($error_msg): ?>
                    <div style="background: #FEF2F2; color: #EF4444; padding: 12px; border-radius: 12px; font-size: 13px; margin-bottom: 20px; border: 1px solid #FEE2E2;">
                        <i class='bx bx-error-circle'></i> <?= s($error_msg) ?>
                    </div>
                <?php endif; ?>

                <form method="POST" style="max-width: 500px;">
                  <input type="hidden" name="csrf" value="<?php echo getCsrfToken(); ?>">
                    <div class="form-group">
                        <label>Current Password</label>
                        <div style="position: relative;">
                            <input type="password" name="current_password" placeholder="••••••••" class="pwd-input" required style="padding-right: 40px;">
                            <i class='bx bx-hide pwd-toggle' style="position: absolute; right: 16px; top: 14px; color: var(--text-gray); cursor: pointer; font-size: 20px;"></i>
                        </div>
                    </div>
                    <div class="owner-details">
                        <div class="form-group">
                            <label>New Password</label>
                            <div style="position: relative;">
                                <input type="password" name="new_password" placeholder="12+ characters" class="pwd-input" required style="padding-right: 40px;">
                                <i class='bx bx-hide pwd-toggle' style="position: absolute; right: 16px; top: 14px; color: var(--text-gray); cursor: pointer; font-size: 20px;"></i>
                            </div>
                        </div>
                        <div class="form-group">
                            <label>Confirm Password</label>
                            <div style="position: relative;">
                                <input type="password" name="confirm_password" placeholder="Repeat new" class="pwd-input" required style="padding-right: 40px;">
                                <i class='bx bx-hide pwd-toggle' style="position: absolute; right: 16px; top: 14px; color: var(--text-gray); cursor: pointer; font-size: 20px;"></i>
                            </div>
                        </div>
                    </div>
                    <button type="submit" name="change_pass" class="btn-primary" style="margin-top: 10px; padding: 12px 24px;">
                        <i class='bx bx-lock-alt'></i> Update Password
                    </button>
                </form>
            </div>

    </div>
</main>



<script>
    document.getElementById('copyCode')?.addEventListener('click', async function () {
        const code = document.getElementById('ownerCode');
        try {
            await navigator.clipboard.writeText(code.textContent);
            this.textContent = 'Copied';
        } catch {
            const range = document.createRange();
            range.selectNodeContents(code);
            window.getSelection().removeAllRanges();
            window.getSelection().addRange(range);
            this.textContent = 'Copy selected code';
        }
    });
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
