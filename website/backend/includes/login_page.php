<?php
if (!isset($isAdminLogin, $error) || !function_exists('getCsrfToken')) {
    http_response_code(404);
    exit;
}
$assetPrefix = $isAdminLogin ? '../' : '';
$roleName = $isAdminLogin ? 'Admin' : 'Resident';
$otherRole = $isAdminLogin ? 'Resident' : 'Admin';
$otherLogin = $isAdminLogin ? '../login.php' : 'admin/login.php';
$recoveryLink = $isAdminLogin ? 'recover-password.php' : 'forgot-password.php';
$submittedUsername = is_string($_POST['username'] ?? null) ? $_POST['username'] : '';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title><?= s($roleName) ?> Login | MalikSync</title>
    <link rel="icon" type="image/png" href="<?= s($assetPrefix) ?>assets/img/favicon.png?v=maliksync">
    <link rel="manifest" href="<?= s($assetPrefix) ?>manifest.json">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap">
    <link rel="stylesheet" href="<?= s($assetPrefix) ?>assets/css/landing.css?v=5">
<link rel="stylesheet" href="<?= s($assetPrefix) ?>assets/css/scrollbars.css?v=1">
</head>
<body>
<div class="scene" aria-hidden="true"><img src="<?= s($assetPrefix) ?>assets/img/landing-scene.svg" alt=""></div>
<div class="shade" aria-hidden="true"></div>
<div class="page auth-page">
    <header class="top">
        <a class="logo" href="<?= s($assetPrefix) ?>index.php" aria-label="MalikSync home">
            <img src="<?= s($assetPrefix) ?>assets/img/logo.png?v=maliksync" alt="" width="46" height="46">
            <span><b>MalikSync</b><small><?= s(SYSTEM_TAGLINE) ?></small></span>
        </a>
        <span class="sp"></span>
        <a class="tl" href="<?= s($assetPrefix) ?>privacy-policy.php">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
            <span>Secure</span>
        </a>
        <a class="help" href="<?= s($assetPrefix) ?>index.php">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 5-7 7h14M5 12l7 7"/></svg>
            Home
        </a>
    </header>
    <main class="main auth-main">
        <section class="auth-hero" aria-label="MalikSync features">
            <span class="badge"><i></i><?= s($roleName) ?> Portal</span>
            <?php if ($isAdminLogin): ?>
                <h2 class="auth-hero-title">Smart Property <span>Management</span></h2>
                <div class="bar" aria-hidden="true"><i></i><i></i></div>
                <p class="lead">Manage residents, generate monthly bills, track collections, and stay on top of your property records.</p>
            <?php else: ?>
                <h2 class="auth-hero-title">Your Home. <span>Simply Connected.</span></h2>
                <div class="bar" aria-hidden="true"><i></i><i></i></div>
                <p class="lead">View bills, track payments, access receipts and stay in touch with your property management team.</p>
            <?php endif; ?>
            <div class="feats">
                <div class="f">
                    <span class="ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6M8 13h8M8 17h5"/></svg></span>
                    <?= $isAdminLogin ? 'Smart Billing' : 'Easy Bill Access' ?>
                </div>
                <div class="f">
                    <span class="ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M6 15h4"/></svg></span>
                    <?= $isAdminLogin ? 'Payment Tracking' : 'Secure Payments' ?>
                </div>
                <div class="f">
                    <span class="ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20V10M10 20V4M16 20v-8M22 20H2"/></svg></span>
                    <?= $isAdminLogin ? 'Reports & Analytics' : 'Real-time Updates' ?>
                </div>
            </div>
        </section>
        <section class="card auth-card" aria-labelledby="login-title">
            <div class="hd">
                <div>
                    <div class="wb">Welcome back</div>
                    <h1 id="login-title" class="auth-title"><?= s($roleName) ?> Login</h1>
                    <p class="sub">Sign in to your MalikSync account</p>
                </div>
                <span class="shield" aria-hidden="true">
                    <?php if ($isAdminLogin): ?>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
                    <?php else: ?>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
                    <?php endif; ?>
                </span>
            </div>
            <?php if ($error !== ''): ?>
                <div class="auth-error" role="alert"><?= s($error) ?></div>
            <?php endif; ?>
            <form method="POST" class="auth-form">
                <input type="hidden" name="csrf" value="<?= s(getCsrfToken()) ?>">
                <label for="username">Username</label>
                <div class="in">
                    <input type="text" id="username" name="username" autocomplete="username" autocapitalize="none" spellcheck="false" placeholder="Enter your username" value="<?= s($submittedUsername) ?>" maxlength="150" required>
                </div>
                <label for="loginPassword">Password</label>
                <div class="in">
                    <input type="password" id="loginPassword" name="password" autocomplete="current-password" placeholder="Enter your password" maxlength="1024" required>
                    <button class="eye" id="togglePassword" type="button" aria-pressed="false" aria-controls="loginPassword">Show</button>
                </div>
                <div class="row auth-options">
                    <?php if (!$isAdminLogin): ?>
                        <a href="activate-account.php">Activate account</a>
                    <?php endif; ?>
                    <a href="<?= s($recoveryLink) ?>">Forgot password?</a>
                </div>
                <button type="submit" name="login" class="cta">Sign In
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                </button>
            </form>
            <div class="or">or</div>
            <a class="alt" href="<?= s($otherLogin) ?>">Switch to <?= s($otherRole) ?> Login</a>
            <p class="terms">By continuing, you agree to our <a href="<?= s($assetPrefix) ?>terms-and-conditions.php">Terms of Use</a> and <a href="<?= s($assetPrefix) ?>privacy-policy.php">Privacy Policy</a>.</p>
        </section>
    </main>
    <section class="trust" aria-label="Why choose us">
  <div class="t"><span class="ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg></span><div><b>Secure &amp; Reliable</b><span>Your data is protected with advanced security</span></div></div>
  <div class="t"><span class="ic" style="background:#e0efff;color:#2563eb"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></span><div><b>24/7 Access</b><span>Access your account anytime, anywhere</span></div></div>
  <div class="t"><span class="ic" style="background:#f3e8ff;color:#9333ea"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/></svg></span><div><b>Instant Notifications</b><span>Get real-time updates on bills and payments</span></div></div>
  <div class="t"><span class="ic" style="background:#ffedd5;color:var(--orange)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 18v-6a9 9 0 0 1 18 0v6"/><path d="M21 19a2 2 0 0 1-2 2h-1v-6h3zM3 19a2 2 0 0 0 2 2h1v-6H3z"/></svg></span><div><b>Dedicated Support</b><span>We’re here to help you whenever you need</span></div></div>
 </section>
    <footer class="foot">© <?= date('Y') ?> MalikSync. All rights reserved.</footer>
</div>
<script src="<?= s($assetPrefix) ?>assets/js/auth-page.js?v=1" defer></script>
<?php if (!$isAdminLogin): ?>
<script>
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('sw.js').catch(() => {});
    }
</script>
<?php endif; ?>
</body>
</html>
