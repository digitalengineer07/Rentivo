<?php
// index.php - Landing page with Admin / Resident selection
$portal = defined('LOCAL_ACCOUNT_PORTAL');
$signupUrl = (PHP_SAPI === 'cli-server' || defined('RENTIVO_LOCAL_APACHE')) && getenv('RMS_ENV') === 'development'
    ? getenv('RMS_WORKSPACE_DIRECTORY_URL') : '';
if (getenv('RMS_ENV') !== 'production' && !$signupUrl && !$portal && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
    && in_array($_SERVER['SERVER_NAME'] ?? '', ['localhost', '127.0.0.1'], true)
    && is_file(__DIR__.'/../tools/local_landlords.py')) {
    $signupUrl = 'http://127.0.0.1:8790';
}
if (!$portal && $signupUrl && !isset($_GET['legacy'])) {
    $mode = $_GET['mode'] ?? '';
    $query = in_array($mode,['create','resident','login','resident-login'],true) ? '?mode='.rawurlencode($mode) : '';
    header('Location: '.$signupUrl.'/sign-in.php'.$query);
    exit;
}
if (!$portal) {
require_once "db.php";
if (session_status() !== PHP_SESSION_ACTIVE) session_start();

// If logged in, redirect to their dashboard
if (isset($_SESSION['admin_id'])) {
    header("Location: admin/dashboard.php");
    exit;
}
if (isset($_SESSION['user_id'])) {
    header("Location: renter/dashboard.php");
    exit;
}
getCsrfToken();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Account access | MalikSync</title>
<link rel="icon" type="image/png" href="assets/img/favicon.png?v=maliksync">
<?php if (!$portal): ?><link rel="manifest" href="manifest.json"><?php endif; ?>
<meta name="description" content="Manage your property, bills, and payments with MalikSync.">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="assets/css/landing.css?v=10">
<link rel="stylesheet" href="assets/css/scrollbars.css?v=1">
<link rel="stylesheet" href="assets/css/public-pages.css">
</head>
<body class="home-page">
<div class="scene" aria-hidden="true"><img src="assets/img/landing-scene.svg" alt=""></div>
<div class="shade"></div>
<div class="page">
 <header class="top home-header">
  <a class="logo" href="index.php" aria-label="MalikSync home"><img src="assets/img/logo.png?v=maliksync" alt="" width="46" height="46"><span><b>MalikSync</b><small><?= $portal ? 'Owners and Residents, Connected.' : s(SYSTEM_TAGLINE) ?></small></span></a>
  <span class="sp"></span>
  <a class="tl" href="index.php">Home</a>
 </header>

 <main class="access-main">
  <section class="card entry-card" aria-labelledby="ttl">
   <?php if ($portal): ?>
    <?php require __DIR__.'/../tools/local_account_card.php'; ?>
   <?php else: ?>
   <nav class="entry-mode" aria-label="Account access">
    <span class="entry-mode-active" aria-current="page">Sign In</span>
    <a href="<?= $signupUrl ? htmlspecialchars($signupUrl, ENT_QUOTES, 'UTF-8').'/sign-in.php?mode=create' : 'activate-account.php' ?>">Create Account</a>
   </nav>
   <div class="entry-heading">
    <h2 id="ttl">Welcome back</h2>
    <p class="sub" id="sub" aria-live="polite">Sign in with your resident username.</p>
   </div>
   <div class="seg" id="seg" role="group" aria-label="Choose role">
    <i aria-hidden="true"></i>
    <button class="on" id="bR" type="button" aria-pressed="true">
     <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0M17 11a3 3 0 1 0 0-6M22 21a6 6 0 0 0-4-5.6"/></svg>
     Resident
    </button>
    <button id="bA" type="button" aria-pressed="false">
     <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
     Admin
    </button>
   </div>
   <form id="s2" class="entry-form" method="post" action="login.php">
    <label for="u">Username <span class="required-mark" aria-hidden="true">*</span></label>
    <div class="in entry-input">
     <svg class="entry-field-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
     <input id="u" name="username" autocomplete="username" autocapitalize="none" spellcheck="false" placeholder="Enter your username" maxlength="150" required>
    </div>
    <div class="entry-label-row">
     <label for="p">Password <span class="required-mark" aria-hidden="true">*</span></label>
     <a id="recover" href="forgot-password.php">Forgot password?</a>
    </div>
    <div class="in entry-input">
     <svg class="entry-field-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3M12 15v2"/></svg>
     <input id="p" name="password" type="password" autocomplete="current-password" placeholder="Enter password" maxlength="1024" required>
     <button class="eye" id="eye" type="button" aria-controls="p" aria-pressed="false" aria-label="Show password">
      <svg class="entry-eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/></svg>
      <svg class="entry-eye-closed" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 3 18 18M10.6 5.1 12 5c6.5 0 10 7 10 7a19 19 0 0 1-3 3.8M6.5 6.5A19 19 0 0 0 2 12s3.5 7 10 7a10 10 0 0 0 4.4-1.1"/></svg>
     </button>
    </div>
    <input type="hidden" name="csrf" value="<?= s(getCsrfToken()) ?>">
    <button type="submit" class="cta" id="sign">Sign In to MalikSync
     <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
    </button>
   </form>
   <noscript><p class="terms"><a href="admin/login.php">Admin sign-in</a></p></noscript>
   <p class="terms">Review our <a href="terms-and-conditions.php">Terms &amp; Conditions</a> and <a href="privacy-policy.php">Privacy Policy</a>.</p>
   <?php endif; ?>
  </section>
 </main>

 <div class="foot">© <?= date("Y") ?> MalikSync. All rights reserved.</div>
</div>

<?php if (!$portal): ?><script src="assets/js/landing.js?v=4" defer></script><?php endif; ?>
</body>
</html>
