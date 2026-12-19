<?php
if (!defined('LOCAL_ACCOUNT_PORTAL')) { http_response_code(404); exit; }
$mode = $_GET['mode'] ?? '';
$resident = $mode === 'resident';
$verify = $directory && $mode === 'verify' && isset($_SESSION['challenge']);
$outbox = ($_SESSION['delivery'] ?? '') === 'outbox';
$create = !$directory || $resident || $verify || isset($assignment) || $mode === 'create';
$home = $directory ? '/' : htmlspecialchars(getenv('RMS_WORKSPACE_DIRECTORY_URL'), ENT_QUOTES, 'UTF-8').'/';
?>
<style>
.entry-card .setup a { text-decoration:none }
.entry-card .setup .entry-mode { margin:16px 0 }
.setup .in input { padding:0 16px; font-size:16px; width:100%; min-width:0 }
.setup .cta { margin-top:18px; text-decoration:none }
.setup .terms { overflow-wrap:anywhere }
.setup [role=alert] { background:#ffe4ed;color:#801439;padding:10px;border-radius:12px;margin-bottom:12px }
</style>
<div class="setup">
<nav class="entry-mode" aria-label="Account access">
<a href="<?= $directory ? '/sign-in.php' : '/admin/login.php' ?>" <?= !$create ? 'class="entry-mode-active" aria-current="page"' : '' ?>>Sign In</a>
<a href="<?= $home ?>sign-in.php?mode=create" <?= $create ? 'class="entry-mode-active" aria-current="page"' : '' ?>>Create Account</a>
</nav>
<div class="entry-heading">
<h2 id="ttl"><?= $created ? 'Workspace ready' : (isset($assignment) ? 'Email verified' : ($verify ? 'Verify your email' : ($create ? 'Create account' : 'Welcome back'))) ?></h2>
<p class="sub"><?= $created ? 'Share this Landlord ID with your residents.' :
    (isset($assignment) ? 'Continue to choose your username and password.' :
    ($verify ? ($outbox ? 'Local test mode. Read the six-digit code in the outbox below. No email was sent.' : 'Enter the six-digit code sent to your email within 10 minutes.') :
    (!$directory ? 'Choose your landlord sign-in details.' :
    ($resident ? 'Find your property, then use your private invite.' :
    ($create ? 'Verify your email to set up a property workspace.' : 'Enter your Landlord ID to open your sign-in page.'))))) ?></p>
</div>
<?php if ($error): ?><p role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
<?php if ($created): ?>
<h2 id="code"><?= htmlspecialchars($created) ?></h2>
<button class="cta" onclick="navigator.clipboard.writeText(document.getElementById('code').textContent).then(()=>this.textContent='Copied')">Copy Landlord ID</button>
<p class="terms"><a href="/admin/login.php">Sign in as landlord</a></p>
<?php elseif (isset($assignment)): ?>
<form method="post" action="<?= htmlspecialchars($assignment['url']) ?>/register">
<input type="hidden" name="activation" value="<?= htmlspecialchars($assignment['activation_code']) ?>">
<input type="hidden" name="handoff" value="1">
<button class="cta">Continue to your workspace</button>
</form>
<?php elseif (!$directory && empty($_SESSION['activation'])): ?>
<a class="cta" href="<?= $home ?>sign-in.php?mode=create">Verify your email first</a>
<?php else: ?>
<?php if ($directory && $create && !$verify): ?>
<nav class="entry-mode" aria-label="Account type">
<a href="?mode=create" <?= !$resident ? 'class="entry-mode-active" aria-current="page"' : '' ?>>Landlord</a>
<a href="?mode=resident" <?= $resident ? 'class="entry-mode-active" aria-current="page"' : '' ?>>Resident</a>
</nav>
<?php endif; ?>
<form method="post" class="entry-form">
<input type="hidden" name="csrf" value="<?= $_SESSION['signup_csrf'] ?>">
<?php if ($verify): ?>
<label for="otp">Verification code</label>
<div class="in"><input id="otp" name="otp" placeholder="6-digit code" inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code" required></div>
<button class="cta" name="verify">Verify email</button>
<button class="resend" name="resend" formnovalidate>Resend code</button>
<?php if ($outbox): ?><p class="terms">%LOCALAPPDATA%&#92;MalikSync&#92;development&#92;outbox</p><?php endif; ?>
<?php elseif (!$directory): ?>
<label for="username">Username</label>
<div class="in"><input id="username" required name="username" autocomplete="username" maxlength="50"></div>
<label for="password">Password</label>
<div class="in"><input id="password" required type="password" name="password" autocomplete="new-password" minlength="12" placeholder="At least 12 characters"></div>
<button class="cta">Create landlord account</button>
<?php elseif ($create && !$resident): ?>
<label for="email">Email address</label>
<div class="in"><input id="email" name="email" type="email" required autocomplete="email" placeholder="you@example.com"></div>
<button class="cta" name="create"><?= is_file(dirname(getenv('RMS_LOCAL_OUTBOX')).'/smtp.json') ? 'Send verification code' : 'Get local test code' ?></button>
<?php else: ?>
<label for="landlord">Landlord ID</label>
<div class="in"><input id="landlord" name="landlord" required pattern="[A-Za-z0-9]{6}" maxlength="6" placeholder="6-character ID"></div>
<button class="cta" <?= $resident ? 'name="join"' : '' ?>><?= $resident ? 'Continue to activation' : 'Open workspace' ?></button>
<?php endif; ?>
</form>
<?php endif; ?>
<p class="terms">Local development &middot; Test payments only</p>
</div>
