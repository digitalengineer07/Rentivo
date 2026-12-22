<?php
// Fresh transport per message. Never share recipients or attachments across tenants.
function rms_smtp_mailer(string $path, string $sender = 'MalikSync'): \PHPMailer\PHPMailer\PHPMailer {
    require_once __DIR__.'/../../libs/PHPMailer/Exception.php';
    require_once __DIR__.'/../../libs/PHPMailer/SMTP.php';
    require_once __DIR__.'/../../libs/PHPMailer/PHPMailer.php';
    if (!is_file($path) || !is_readable($path)) throw new RuntimeException('SMTP configuration unavailable.');
    $json = file_get_contents($path);
    if ($json === false) throw new RuntimeException('Unable to read SMTP configuration.');
    $config = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $json), true, 8, JSON_THROW_ON_ERROR);
    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();
    $mail->CharSet = 'UTF-8';
    $mail->Timeout = 8;
    $mail->Host = $config['host'] ?? '';
    $mail->Port = (int)($config['port'] ?? 587);
    if (!filter_var($mail->Host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
        throw new RuntimeException('Invalid SMTP host.');
    }
    if ($mail->Host === '127.0.0.1' && getenv('RMS_ENV') === 'development' && !defined('RENTIVO_HOSTED')) {
        $mail->SMTPAutoTLS = false;
    } else {
        if (!in_array($mail->Port,[465,587],true) || empty($config['username']) || empty($config['password'])) {
            throw new RuntimeException('Missing SMTP credentials.');
        }
        $mail->SMTPAuth = true;
        $mail->SMTPSecure = $mail->Port === 465 ? 'ssl' : 'tls';
        $mail->Username = $config['username'];
        $mail->Password = $config['password'];
    }
    $mail->setFrom($config['from'] ?? $mail->Username, $sender);
    return $mail;
}

function rms_email_code(string $path, string $email, string $code, bool $recovery): void {
    $mail = rms_smtp_mailer($path);
    $mail->addAddress($email);
    $mail->Subject = $recovery ? 'Reset your MalikSync password' : 'Verify your MalikSync email';
    $purpose = $recovery ? 'password reset' : 'verification';
    $mail->Body = "Your MalikSync $purpose code is $code. It expires in 10 minutes.\n\nIf you did not request this code, ignore this email.";
    $mail->send();
}
