<?php
if (!defined('LOCAL_ACCOUNT_PORTAL')) { http_response_code(404); exit; }
$mode = $_GET['mode'] ?? '';
$details = in_array($mode,['details','unmatched','duplicate-contact','join-unavailable'],true) && ($_SESSION['join_expiry'] ?? 0)>time();
$recovery = in_array($mode,['recover','recover-verify','recover-password'],true);
$resident = in_array($mode,['resident','joined','resident-login'],true) || $details || ($_GET['role'] ?? '')==='resident' || ($recovery && ($_SESSION['recovery_role'] ?? '')==='resident');
if ($mode === 'failed') $error = 'Check your email, password and account type.';
if ($mode === 'locked') $error = 'Too many sign-in attempts. Please wait up to 15 minutes or reset your password.';
if ($mode === 'reset-failed') $error = 'Password reset could not be completed. Request a new code.';
if ($mode === 'unmatched') $error = 'Check your full name, flat number, password and landlord code, then try again.';
if ($mode === 'duplicate-contact') $error = 'This email or phone number is already registered. Sign in or contact your landlord if you have an existing resident profile.';
if ($mode === 'join-unavailable') $error = 'Resident registration is temporarily unavailable. Please try again.';
if ($mode === 'joined') unset($_SESSION['join_email'],$_SESSION['join_expiry']);
$verify = $directory && $mode === 'verify' && isset($_SESSION['challenge']);
$outbox = ($_SESSION['delivery'] ?? '') === 'outbox';
$create = !$directory || $mode === 'resident' || $verify || $details || $mode === 'create';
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
<a href="<?= $home.'sign-in.php' ?>" <?= !$create ? 'class="entry-mode-active" aria-current="page"' : '' ?>>Sign In</a>
<a href="<?= $home ?>sign-in.php?mode=create" <?= $create ? 'class="entry-mode-active" aria-current="page"' : '' ?>>Create Account</a>
</nav>
<div class="entry-heading">
<h2 id="ttl"><?= $recovery ? 'Reset your password' : ($created ? 'Workspace ready' : ($verify ? 'Verify your email' : ($details ? 'Connect your flat' : (!$directory ? 'Your property' : ($create ? 'Create account' : 'Welcome back'))))) ?></h2>
<p class="sub"><?php
if ($created) echo 'Share this landlord code with your residents.';
elseif ($recovery) echo 'Use your registered email to securely reset your password.';
elseif ($mode === 'reset-complete') echo 'Password updated. Sign in with your new password.';
elseif ($verify) echo $outbox ? 'Read the six-digit code in your local outbox. No email was sent.' : 'Enter the six-digit code sent to your email within 10 minutes.';
elseif ($details) echo 'Enter your details and your landlord code to create your resident account.';
elseif (!$directory) echo 'Complete your landlord profile and set your password.';
elseif ($mode === 'joined') echo 'Your account is connected. Sign in with your verified email. Your landlord can set up your billing details.';
elseif ($create) echo 'Verify your email to get started.';
else echo 'Sign in with your email and password.';
?></p>
</div>
<?php if ($error): ?><p role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
<?php if ($created): ?>
<h2 id="code"><?= htmlspecialchars($created) ?></h2>
<button class="cta" onclick="navigator.clipboard.writeText(document.getElementById('code').textContent).then(()=>this.textContent='Copied')">Copy Landlord ID</button>
<p class="terms"><a href="<?= $home ?>sign-in.php">Sign in as landlord</a></p>
<?php elseif (!$directory && empty($_SESSION['activation'])): ?>
<a class="cta" href="<?= $home ?>sign-in.php?mode=create">Verify your email first</a>
<?php else: ?>
<?php if ($directory && !$details && !$verify && !$recovery): ?>
<nav class="entry-mode" aria-label="Account type">
<a href="?mode=<?= $create ? 'create' : 'login' ?>" <?= !$resident ? 'class="entry-mode-active" aria-current="page"' : '' ?>>Landlord</a>
<a href="?mode=<?= $create ? 'resident' : 'resident-login' ?>" <?= $resident ? 'class="entry-mode-active" aria-current="page"' : '' ?>>Resident</a>
</nav>
<?php endif; ?>
<form method="post" class="entry-form">
<input type="hidden" name="portal" value="1">
<input type="hidden" name="role" value="<?= $resident ? 'resident' : 'admin' ?>">
<input type="hidden" name="csrf" value="<?= $_SESSION['signup_csrf'] ?>">
<?php if ($recovery): ?>
<?php if ($mode==='recover-verify' && isset($_SESSION['recovery_challenge'])): ?>
<label>Verification code<input name="otp" inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code" required></label>
<button class="cta" name="recover_verify">Verify email</button>
<p class="terms"><?= ($_SESSION['recovery_delivery'] ?? '')==='outbox' ? 'Read the local test outbox.' : 'Check your email for the six-digit code.' ?></p>
<?php elseif ($mode==='recover-password' && ($_SESSION['recovery_verified_until'] ?? 0)>time()): ?>
<label>New password<input name="password" type="password" autocomplete="new-password" minlength="12" maxlength="72" required></label>
<label>Confirm password<input name="confirm_password" type="password" autocomplete="new-password" minlength="12" maxlength="72" required></label>
<button class="cta" name="recover_password">Reset password</button>
<?php else: ?>
<label>Registered email<input name="email" type="email" autocomplete="email" required></label>
<button class="cta" name="recover">Send recovery code</button>
<?php endif; ?>
<p class="terms"><a href="?mode=<?= $resident ? 'resident-login' : 'login' ?>">Back to sign in</a></p>
<?php elseif ($verify): ?>
<label for="otp">Verification code</label>
<div class="in"><input id="otp" name="otp" placeholder="6-digit code" inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code" required></div>
<button class="cta" name="verify">Verify email</button>
<button class="resend" name="resend" formnovalidate>Resend code</button>
<?php if ($outbox): ?><p class="terms">%LOCALAPPDATA%&#92;MalikSync&#92;development&#92;outbox</p><?php endif; ?>
<?php elseif (!$directory || $details): ?>
<div class="profile-fields">
<label>Verified email<input readonly value="<?= htmlspecialchars($details ? $_SESSION['join_email'] : $_SESSION['owner_email'],ENT_QUOTES,'UTF-8') ?>"></label>
<label>Full name<input name="name" autocomplete="name" maxlength="100" required></label>
<label>Phone number<input name="phone" type="tel" autocomplete="tel" placeholder="10-digit mobile number" required></label>
<?php if (!$details): ?>
<label>Date of birth<input type="date" name="dob" min="1900-01-01" max="<?= date('Y-m-d',strtotime('yesterday')) ?>" required></label>
<label>Property or flat name<input name="property" maxlength="100" required></label>
<?php if (defined('RENTIVO_HOSTED')): ?><label>UPI ID for rent payments<input name="payee" required maxlength="100"></label><?php endif; ?>
<label>Location<input name="location" maxlength="180" required></label>
<label>Number of floors<input type="number" min="1" max="999" name="floors" required></label>
<label>Total residents<input type="number" min="0" max="1000000" name="residents" required></label>
<?php else: ?>
<label>Flat number<input name="room" inputmode="numeric" pattern="[0-9]{1,9}" required></label>
<?php endif; ?>
<label>Password<input type="password" name="password" autocomplete="new-password" minlength="12" maxlength="72" placeholder="12+ characters, letters and numbers" required></label>
<?php if ($details): ?>
<label>Landlord code<input id="landlordCode" name="landlord" maxlength="13" placeholder="6-digit code" required autocomplete="off"></label>
<div>
<button type="button" class="resend" id="verifyLandlord">Verify landlord code</button>
<p id="landlordPreview" class="terms" role="status" aria-live="polite"></p>
</div>
<script>
(() => {
    const field = document.getElementById('landlordCode');
    const button = document.getElementById('verifyLandlord');
    const status = document.getElementById('landlordPreview');
    let sequence = 0;
    async function lookup() {
        const code = field.value.trim().toUpperCase();
        const request = ++sequence;
        status.textContent = 'Checking landlord code...';
        try {
            const response = await fetch('/api/workspaces/landlord-preview.php?id=' + encodeURIComponent(code), {cache:'no-store'});
            const info = await response.json();
            if (request !== sequence) return;
            status.textContent = response.ok
                ? 'Landlord found: ' + info.name + ' | Property: ' + info.property
                : info.message;
        } catch {
            if (request === sequence) status.textContent = 'Could not check the landlord code. Please try again.';
        }
    }
    field.addEventListener('input', () => {
        ++sequence;
        status.textContent = '';
        if (/^[0-9]{6}$/.test(field.value.trim()) || /^[A-Za-z0-9]{6}$/.test(field.value.trim())) lookup();
    });
    button.addEventListener('click', lookup);
})();
</script>
<?php endif; ?>
</div>
<button class="cta" <?= $details ? 'name="join"' : '' ?>><?= $details ? 'Create resident account' : 'Create landlord account' ?></button>
<?php else: ?>
<label for="email">Email address</label>
<div class="in"><input id="email" name="email" type="email" required autocomplete="username" placeholder="you@example.com"></div>
<?php if ($create): ?>
<button class="cta" name="create"><?= defined('RENTIVO_HOSTED') || is_file(dirname(getenv('RMS_LOCAL_OUTBOX')).'/smtp.json') ? 'Send verification code' : 'Get local test code' ?></button>
<?php else: ?>
<label for="password">Password</label>
<div class="in"><input id="password" name="password" type="password" autocomplete="current-password" required placeholder="Enter your password"></div>
<button class="cta" name="login">Sign In</button>
<p class="terms"><a href="?mode=recover&amp;role=<?= $resident ? 'resident' : 'admin' ?>">Forgot password?</a></p>
<?php endif; ?>
<?php endif; ?>
</form>
<?php endif; ?>
<?php if (!defined('RENTIVO_HOSTED')): ?><p class="terms">Local development &middot; Test payments only</p><?php endif; ?>
</div>
