<?php
if (PHP_SAPI !== 'cli-server' || !isset($directory) || getenv('RMS_ENV') !== 'development') {
    http_response_code(403);
    exit;
}
require_once __DIR__.'/../website/backend/includes/workspace_signup.php';
session_start(['cookie_httponly'=>true,'cookie_samesite'=>'Strict','use_strict_mode'=>true]);
header('Cache-Control: no-store');
$_SESSION['signup_csrf'] ??= bin2hex(random_bytes(32));
$error = '';
if (!$directory && isset($_POST['handoff'])) {
    if (($_SERVER['HTTP_ORIGIN'] ?? '') !== getenv('RMS_WORKSPACE_DIRECTORY_URL') ||
        !hash_equals(getenv('RMS_WORKSPACE_ACTIVATION_HASH'),hash('sha256',$_POST['activation'] ?? ''))) {
        http_response_code(403);
        exit;
    }
    $_SESSION['activation'] = $_POST['activation'];
    header('Location: /register',true,303);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['signup_csrf'],(string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit;
    }
    try {
        if ($directory) {
            require_once __DIR__.'/local_verification.php';
            if (isset($_POST['create'])) {
                $_SESSION['challenge'] = local_challenge($_POST['email']);
                header('Location: /', true,303);
                exit;
            }
            if (isset($_POST['verify'])) {
                $assignment = local_verify($_SESSION['challenge'] ?? '',trim($_POST['otp']));
                unset($_SESSION['challenge']);
            } elseif (isset($_POST['restart'])) {
                unset($_SESSION['challenge']);
                header('Location: /',true,303);
                exit;
            } else {
            $match = workspace_lookup(trim($_POST['landlord'] ?? ''));
            if (!$match) throw new InvalidArgumentException('Check your Landlord ID.');
            header('Location: '.$match['url'].'/',true,303);
            exit;
            }
        } else {
        require_once __DIR__.'/../website/backend/includes/database_connection.php';
        $result = workspace_signup(rms_database_connection(),$_SESSION['activation'] ?? '',
            trim($_POST['username']),$_POST['password'],fn($admin,$hash,$code)=>['id'=>$code]);
        unset($_SESSION['activation']);
        $_SESSION['created_id'] = $result['id'];
        header('Location: /register',true,303);
        exit;
        }
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        error_log($e->getMessage());
        $error = 'Setup failed. Check the local server log.';
    }
}
$created = $_SESSION['created_id'] ?? null;
unset($_SESSION['created_id']);
?>
<!doctype html><html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>MalikSync | Local development</title>
<link rel="stylesheet" href="/assets/css/landing.css">
<style>
body {display:grid;place-items:center;padding:18px;background:linear-gradient(135deg,#191735,#51428a)}
main {width:min(100%,440px)}
input {width:100%;border:0;padding:14px;border-radius:12px;margin:6px 0 14px;font-size:16px}
a {color:white} h2,p {margin-bottom:18px}
</style></head><body><main class="card entry-card">
<h2>MalikSync</h2>
<p>Local development · Test payments only</p>
<?php if ($error): ?><p role="alert"><?= htmlspecialchars($error,ENT_QUOTES,'UTF-8') ?></p><?php endif; ?>
<?php if ($created): ?>
<p>Your Landlord ID is <strong id="code"><?= htmlspecialchars($created) ?></strong></p>
<button class="cta" onclick="navigator.clipboard.writeText(document.getElementById('code').textContent).then(()=>this.textContent='Copied')">Copy Landlord ID</button>
<a href="/admin/login.php">Sign in as landlord</a>
<?php else: ?>
<form method="post" class="entry-form">
<input type="hidden" name="csrf" value="<?= $_SESSION['signup_csrf'] ?>">
<?php if (isset($assignment)): ?>
</form><form method="post" class="entry-form" action="<?= htmlspecialchars($assignment['url']) ?>/register">
<input type="hidden" name="activation" value="<?= htmlspecialchars($assignment['activation_code']) ?>">
<input type="hidden" name="handoff" value="1">
<button class="cta">Continue to your workspace</button>
<?php elseif ($directory && isset($_SESSION['challenge'])): ?>
<label>Verification code<input name="otp" inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code" required></label>
<p>Open the latest message in %LOCALAPPDATA%&#92;MalikSync&#92;development&#92;outbox. Codes expire in 10 minutes.</p>
<button class="cta" name="verify">Verify email</button>
<button class="cta" name="restart" formnovalidate>Start again</button>
<?php elseif ($directory): ?>
<label>Landlord ID<input name="landlord" required placeholder="Enter your six-character ID"></label>
<button class="cta">Open workspace</button>
</form><form method="post" class="entry-form">
<input type="hidden" name="csrf" value="<?= $_SESSION['signup_csrf'] ?>">
<label>Landlord email<input name="email" type="email" required autocomplete="email"></label>
<button class="cta" name="create">Create landlord account</button>
<?php elseif (empty($_SESSION['activation'])): ?>
<a href="<?= htmlspecialchars(getenv('RMS_WORKSPACE_DIRECTORY_URL')) ?>">Verify your email first</a>
<?php else: ?>
<label>Username<input required name="username" autocomplete="username" maxlength="50"></label>
<label>Password<input required type="password" name="password" autocomplete="new-password" minlength="12" placeholder="At least 12 characters"></label>
<button class="cta">Create landlord account</button>
<?php endif; ?>
</form><?php endif; ?></main></body></html>
