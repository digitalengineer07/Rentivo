<?php
// index.php - Landing page with Admin / Resident selection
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
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>MalikSync — Owners and Residents, Connected.</title>
<link rel="icon" type="image/png" href="assets/img/favicon.png?v=maliksync">
<link rel="manifest" href="manifest.json">
<meta name="description" content="Manage your property, bills, and payments with MalikSync.">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="assets/css/landing.css?v=7">
</head>
<body>
<div class="scene" aria-hidden="true"><img src="assets/img/landing-scene.svg" alt=""></div>
<div class="shade"></div>
<div class="page">
 <header class="top">
  <a class="logo" href="index.php" aria-label="MalikSync home"><img src="assets/img/logo.png?v=maliksync" alt="" width="46" height="46"><span><b>MalikSync</b><small><?= s(SYSTEM_TAGLINE) ?></small></span></a>
  <span class="sp"></span>
  <a class="tl" href="privacy-policy.php"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg><span>Secure</span></a>
  <a class="tl" href="activate-account.php"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/></svg><span>Activate account</span></a>
  <a class="help" href="forgot-password.php"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 18v-6a9 9 0 0 1 18 0v6"/><path d="M21 19a2 2 0 0 1-2 2h-1v-6h3zM3 19a2 2 0 0 0 2 2h1v-6H3z"/></svg>Help</a>
 </header>

 <main class="main entry-main">
  <section>
   <span class="badge"><i></i>Welcome to MalikSync</span>
   <h1>Smart Property <span>Management</span></h1>
   <div class="bar"><i></i><i></i></div>
   <p class="lead">A unified digital experience to manage your property, view bills, track payments, and access important records — all in one secure place.</p>
   <div class="feats">
    <div class="f"><span class="ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6M8 13h8M8 17h5"/></svg></span>Easy Bill<br>Management</div>
    <div class="f"><span class="ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M6 15h4"/></svg></span>Secure<br>Payments</div>
    <div class="f"><span class="ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 20V10M10 20V4M16 20v-8M22 20H2"/></svg></span>Real-time<br>Updates</div>
   </div>
  </section>

  <section class="card entry-card" aria-labelledby="ttl">
   <nav class="entry-mode" aria-label="Account access">
    <span class="entry-mode-active" aria-current="page">Sign In</span>
    <a href="activate-account.php" aria-label="Create an invited resident account">Create Account</a>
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
  </section>
 </main>

 <section class="trust" aria-label="Why choose us">
  <div class="t"><span class="ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg></span><div><b>Secure &amp; Reliable</b><span>Your data is protected with advanced security</span></div></div>
  <div class="t"><span class="ic" style="background:#e0efff;color:#2563eb"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></span><div><b>24/7 Access</b><span>Access your account anytime, anywhere</span></div></div>
  <div class="t"><span class="ic" style="background:#f3e8ff;color:#9333ea"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/></svg></span><div><b>Instant Notifications</b><span>Get real-time updates on bills and payments</span></div></div>
  <div class="t"><span class="ic" style="background:#ffedd5;color:var(--orange)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 18v-6a9 9 0 0 1 18 0v6"/><path d="M21 19a2 2 0 0 1-2 2h-1v-6h3zM3 19a2 2 0 0 0 2 2h1v-6H3z"/></svg></span><div><b>Dedicated Support</b><span>We’re here to help you whenever you need</span></div></div>
 </section>
 <div class="foot">© <?= date("Y") ?> MalikSync. All rights reserved.</div>
</div>

<script src="assets/js/landing.js?v=4" defer></script>
</body>
</html>
