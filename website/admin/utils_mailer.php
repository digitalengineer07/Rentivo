<?php
// admin/utils_mailer.php
// Callers load their own workspace connection. Sending mail alone needs no database.
require_once __DIR__ . '/../backend/includes/smtp_mailer.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/../libs/PHPMailer/Exception.php';
require_once __DIR__ . '/../libs/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/../libs/PHPMailer/SMTP.php';

/**
 * Use the same private settings as verification mail in shared workspaces.
 */
function get_phpmailer_instance() {
    try {
        $shared = getenv('RMS_LOCAL_SHARED');
        if ($shared || getenv('RMS_LOCAL_ACTIVATION') || defined('RENTIVO_HOSTED')) {
            if (!$shared || !is_file($shared.'/smtp.json')) return null;
            return rms_smtp_mailer($shared.'/smtp.json', 'MalikSync Administration');
        }
        // Preserve standalone sites using the original credential file.
        $mail = new PHPMailer(true);
        $mail->CharSet = 'UTF-8';
        $mail->isSMTP();
        // Load credentials from ignored file to prevent leaks
        require __DIR__ . '/../smtp_credentials.php';

        $mail->Host       = 'smtp.hostinger.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = $SMTP_USER;
        $mail->Password   = $SMTP_PASS;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        $mail->Port       = 465;

        // Set default sender
        $mail->setFrom($SMTP_USER, 'MalikSync Administration');
        return $mail;
    } catch (Throwable $e) {
        error_log('Mailer configuration failed: '.get_class($e));
        return null;
    }
}

// Only a positive reply to the final dot confirms SMTP acceptance. Losing
// that reply is different from a rejection: retrying may deliver twice.
final class BillNotificationSMTP extends SMTP {
    public ?bool $accepted = false;

    protected function sendCommand($command, $commandstring, $expect) {
        if ($command !== 'DATA END') return parent::sendCommand($command, $commandstring, $expect);
        $this->accepted = null;
        $ok = parent::sendCommand($command, $commandstring, $expect);
        if ($ok) {
            $this->accepted = true;
        } elseif (preg_match('/^[45][0-9]{2}[ -]/', $this->getLastReply())) {
            $this->accepted = false;
        }
        return $ok;
    }
}

function send_new_bill_notification($to_email, $renter_name, $bill_month, $amount_due): ?bool {
    if (empty($to_email)) return false;

    $mail = get_phpmailer_instance();
    if (!$mail) return false;

    $smtp = new BillNotificationSMTP();
    $mail->setSMTPInstance($smtp);
    try {
        $mail->addAddress($to_email, $renter_name);
        $login = rms_app_url('/login.php');
        $button = $login === null ? '' : "<center><a href='".htmlspecialchars($login,ENT_QUOTES,'UTF-8')."' class='btn'>Log In to Dashboard</a></center>";
        $mail->Subject = "New Bill Generated - $bill_month - MalikSync";
        $mail->isHTML(true);

        $message = "
        <html>
        <head>
        <meta name='viewport' content='width=device-width, initial-scale=1.0'>
            <style>
                body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; line-height: 1.6; color: #1e293b; background-color: #f1f5f9; padding: 20px; }
                .container { max-width: 600px; margin: 0 auto; background: var(--white); border-radius: 16px; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1); }
                .header { background: #624BFF; color: white; padding: 40px 20px; text-align: center; }
                .content { padding: 40px; }
                .footer { text-align: center; color: #64748b; font-size: 12px; padding: 30px; background: #f8fafc; }
                .btn { display: inline-block; padding: 14px 28px; background: #624BFF; color: #ffffff !important; text-decoration: none; border-radius: 12px; font-weight: 700; margin-top: 25px; }
                .bill-box { background: #f1f5f9; padding: 20px; border-radius: 12px; margin: 25px 0; border-left: 4px solid #624BFF; }
                .total { font-size: 24px; font-weight: 800; color: #ef4444; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h1 style='margin:0; font-size: 28px;'>MalikSync</h1>
                    <p style='margin-top:10px; opacity: 0.9;'>New Bill Generated</p>
                </div>
                <div class='content'>
                    <h2 style='margin-top:0;'>Hi " . htmlspecialchars($renter_name) . ",</h2>
                    <p>Your rent and electricity bill for <strong>" . htmlspecialchars($bill_month) . "</strong> has been generated.</p>
                    
                    <div class='bill-box'>
                        <p style='margin-bottom:10px;'>Remaining on this bill:</p>
                        <div class='total'>₹" . format_inr($amount_due, 2) . "</div>
                    </div>
                    
                    <p style='margin-top:30px;'>You can view the detailed breakdown and pay your bill from your resident dashboard.</p>
                    
                    $button
                </div>
                <div class='footer'>
                    <p><strong>MalikSync Administration</strong></p>
                    <p>&copy; " . date('Y') . " All rights reserved.</p>
                </div>
            </div>
        </body>
        </html>
        ";

        $mail->Body = $message;
        $mail->AltBody = "Hi $renter_name, your bill for $bill_month has been generated. Remaining on this bill: ₹" . format_inr($amount_due, 2) . ". Please login to your dashboard to view.";

        $mail->send();
    } catch (Throwable $e) {
        error_log('Bill SMTP attempt failed: '.get_class($e));
    }
    return $smtp->accepted;
}

/**
 * Sends a professional HTML email reminder to a renter.
 */
function send_payment_reminder_email($to_email, $renter_name, $overdue_bills, $amount_due, $pdf_file_path = null) {
    if (empty($to_email)) return false;

    $mail = get_phpmailer_instance();
    if (!$mail) return false;

    try {
        $mail->addAddress($to_email, $renter_name);
        $mail->Subject = "Action Required: Payment Reminder for MalikSync";
        $mail->isHTML(true);
        
        $message = "
        <html>
        <head>
        <meta name='viewport' content='width=device-width, initial-scale=1.0'>
            <style>
                body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; line-height: 1.6; color: #1e293b; background-color: #f1f5f9; padding: 20px; }
                .container { max-width: 600px; margin: 0 auto; background: var(--white); border-radius: 16px; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1); }
                .header { background: #624BFF; color: white; padding: 40px 20px; text-align: center; }
                .content { padding: 40px; }
                .footer { text-align: center; color: #64748b; font-size: 12px; padding: 30px; background: #f8fafc; }
                .btn { display: inline-block; padding: 14px 28px; background: #624BFF; color: #ffffff !important; text-decoration: none; border-radius: 12px; font-weight: 700; margin-top: 25px; }
                .bill-list { background: #f1f5f9; padding: 20px; border-radius: 12px; margin: 25px 0; border-left: 4px solid #624BFF; }
                .total { font-size: 24px; font-weight: 800; color: #ef4444; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h1 style='margin:0; font-size: 28px;'>MalikSync</h1>
                    <p style='margin-top:10px; opacity: 0.9;'>Payment Notification System</p>
                </div>
                <div class='content'>
                    <h2 style='margin-top:0;'>Hi " . htmlspecialchars($renter_name) . ",</h2>
                    <p>This is a friendly reminder that you have outstanding payments on your account. To maintain accurate accounting and service continuity, please clear your dues.</p>
                    
                    <div class='bill-list'>
                        <p style='margin-top:0; font-weight:700; color:#624BFF;'>Pending Bills:</p>
                        " . implode("<br>", array_map(function($b) { return "• " . htmlspecialchars($b); }, $overdue_bills)) . "
                    </div>
                    
                    <p style='margin-bottom:10px;'>Total Amount Due:</p>
                    <div class='total'>₹" . format_inr($amount_due, 2) . "</div>
                    
                    <p style='margin-top:30px;'>Please clear these payments by visiting your dashboard. If you have already paid, please ignore this email or upload your receipt for verification.</p>
                    
                    " . (rms_app_url('/login.php') ? "<center><a href='" . s(rms_app_url('/login.php')) . "' class='btn'>Log In to Dashboard</a></center>" : "") . "
                </div>
                <div class='footer'>
                    <p><strong>MalikSync</strong></p>
                    <p>&copy; " . date('Y') . " All rights reserved.</p>
                </div>
            </div>
        </body>
        </html>
        ";

        $mail->Body = $message;
        $mail->AltBody = "Hi $renter_name, this is a reminder to clear your pending dues of ₹" . format_inr($amount_due, 2) . ". Please login to your dashboard.";

        return $mail->send();
    } catch (Exception $e) {
        error_log("Failed to send payment reminder email: {$mail->ErrorInfo}");
        return false;
    }
}

/**
 * Logs a reminder event in the database.
 */
function log_reminder($conn, $user_id, $bill_id, $bill_type, $month, $type = 'Auto', $status = 'Sent') {
    $stmt = $conn->prepare("INSERT INTO payment_reminders (user_id, bill_id, bill_type, month, remind_type, status) VALUES (?, ?, ?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmt, "iissss", $user_id, $bill_id, $bill_type, $month, $type, $status);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

/**
 * Sends a password reset OTP email.
 */
function send_password_reset_otp($to_email, $renter_name, $otp) {
    if (empty($to_email)) return false;

    $subject = "Password Reset Verification Code - MalikSync";
    
    $message = "
    <html>
    <head>
    <meta name='viewport' content='width=device-width, initial-scale=1.0'>
        <style>
            body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; line-height: 1.6; color: #1e293b; background-color: #f1f5f9; padding: 20px; }
            .container { max-width: 600px; margin: 0 auto; background: var(--white); border-radius: 16px; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1); }
            .header { background: #624BFF; color: white; padding: 30px 20px; text-align: center; }
            .content { padding: 40px; text-align: center; }
            .footer { text-align: center; color: #64748b; font-size: 12px; padding: 30px; background: #f8fafc; }
            .otp-box { background: #f8fafc; padding: 20px; border-radius: 12px; margin: 25px 0; border: 2px dashed #cbd5e1; font-size: 32px; font-weight: 800; letter-spacing: 5px; color: #624BFF; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'>
                <h1 style='margin:0; font-size: 24px;'>MalikSync</h1>
            </div>
            <div class='content'>
                <h2 style='margin-top:0;'>Hi " . htmlspecialchars($renter_name) . ",</h2>
                <p>We received a request to reset your password. Use the verification code below to proceed.</p>
                
                <div class='otp-box'>" . htmlspecialchars($otp) . "</div>
                
                <p style='margin-bottom:10px; font-size: 14px; color: #64748b;'>This code expires in 15 minutes. If you didn't request a password reset, you can safely ignore this email.</p>
            </div>
            <div class='footer'>
                <p><strong>MalikSync</strong></p>
                <p>&copy; " . date('Y') . " All rights reserved.</p>
            </div>
        </div>
    </body>
    </html>
    ";

    return rms_send_html($to_email, $subject, $message);
}

/**
 * Sends a receipt notice. Private documents are opened after dashboard sign-in.
 */
function send_payment_receipt_email($to_email, $renter_name, $details, $amount_paid, $pdf_file_path = null) {
    if (empty($to_email)) return false;

    $subject = "Payment Receipt - MalikSync";
    
    // HTML Template
    $message = "
    <html>
    <head>
    <meta name='viewport' content='width=device-width, initial-scale=1.0'>
        <style>
            body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; line-height: 1.6; color: #1e293b; background-color: #f1f5f9; padding: 20px; }
            .container { max-width: 600px; margin: 0 auto; background: var(--white); border-radius: 16px; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1); }
            .header { background: #10B981; color: white; padding: 40px 20px; text-align: center; }
            .content { padding: 40px; }
            .footer { text-align: center; color: #64748b; font-size: 12px; padding: 30px; background: #f8fafc; }
            .btn { display: inline-block; padding: 14px 28px; background: #10B981; color: #ffffff !important; text-decoration: none; border-radius: 12px; font-weight: 700; margin-top: 25px; }
            .bill-list { background: #f1f5f9; padding: 20px; border-radius: 12px; margin: 25px 0; border-left: 4px solid #10B981; }
            .total { font-size: 24px; font-weight: 800; color: #10B981; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'>
                <h1 style='margin:0; font-size: 28px;'>MalikSync</h1>
                <p style='margin-top:10px; opacity: 0.9;'>Payment Receipt</p>
            </div>
            <div class='content'>
                <h2 style='margin-top:0;'>Hi " . htmlspecialchars($renter_name) . ",</h2>
                <p>Thank you! Your payment has been successfully received and verified. Your account balance has been updated.</p>
                
                <div class='bill-list'>
                    <p style='margin-top:0; font-weight:700; color:#10B981;'>Payment Details:</p>
                    " . implode("<br>", array_map(function($b) { return "• " . htmlspecialchars($b); }, $details)) . "
                </div>
                
                <p style='margin-bottom:10px;'>Amount Paid:</p>
                <div class='total'>₹" . format_inr($amount_paid, 2) . "</div>
                
                <p style='margin-top:30px;'>Thank you for your prompt payment!</p>
                
                " . (rms_app_url('/login.php') ? "<center><a href='" . s(rms_app_url('/login.php')) . "' class='btn'>Log In to Dashboard</a></center>" : "") . "
            </div>
            <div class='footer'>
                <p><strong>MalikSync</strong></p>
                <p>&copy; " . date('Y') . " All rights reserved.</p>
            </div>
        </div>
    </body>
    </html>
    ";

    return rms_send_html($to_email, $subject, $message);
}

/**
 * Sends an official announcement email to a renter.
 */
function send_announcement_email($to_email, $renter_name, $announcement_title, $announcement_msg, $priority) {
    if (getenv('RMS_LOCAL_ACTIVATION')) return false;
    if (empty($to_email)) return false;

    $subject = "Official Announcement: " . $announcement_title;
    
    $priorityColor = '#3b82f6'; // Normal (Blue)
    if ($priority == 'High') $priorityColor = '#f59e0b'; // Amber
    if ($priority == 'Urgent') $priorityColor = '#ef4444'; // Red
    
    // HTML Template
    $message = "
    <html>
    <head>
    <meta name='viewport' content='width=device-width, initial-scale=1.0'>
        <style>
            body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; line-height: 1.6; color: #1e293b; background-color: #f1f5f9; padding: 20px; }
            .container { max-width: 600px; margin: 0 auto; background: var(--white); border-radius: 16px; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1); }
            .header { background: {$priorityColor}; color: white; padding: 40px 20px; text-align: center; }
            .badge { background: rgba(255,255,255,0.2); padding: 4px 12px; border-radius: 20px; font-size: 12px; text-transform: uppercase; font-weight: 700; display: inline-block; margin-bottom: 15px; letter-spacing: 1px; }
            .content { padding: 40px; }
            .footer { text-align: center; color: #64748b; font-size: 12px; padding: 30px; background: #f8fafc; }
            .btn { display: inline-block; padding: 14px 28px; background: {$priorityColor}; color: #ffffff !important; text-decoration: none; border-radius: 12px; font-weight: 700; margin-top: 25px; }
            .announcement-box { background: #f8fafc; padding: 25px; border-radius: 12px; margin: 25px 0; border-left: 4px solid {$priorityColor}; color: #334155; font-size: 15px; white-space: pre-wrap; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'>
                <span class='badge'>{$priority} Priority</span>
                <h1 style='margin:0; font-size: 24px; line-height: 1.3;'>{$announcement_title}</h1>
            </div>
            <div class='content'>
                <h2 style='margin-top:0;'>Hi " . htmlspecialchars($renter_name) . ",</h2>
                <p>A new official announcement has been posted by the administration. Please read the message below carefully:</p>
                
                <div class='announcement-box'>" . htmlspecialchars($announcement_msg) . "</div>
                
                <p style='margin-top:30px;'>For more details, you can always visit your resident dashboard.</p>
                
                <center><a href='https://succorkart.in/login.php' class='btn'>Log In to Dashboard</a></center>
            </div>
            <div class='footer'>
                <p><strong>MalikSync</strong></p>
                <p>This is an automated system announcement.</p>
                <p>&copy; " . date('Y') . " All rights reserved.</p>
            </div>
        </div>
    </body>
    </html>
    ";

    $headers  = "MIME-Version: 1.0\r\n";
    $headers .= "Content-type: text/html; charset=iso-8859-1\r\n";
    $headers .= "From: MalikSync <madhavkunj@succorkart.in>\r\n";

    return @mail($to_email, $subject, $message, $headers);
}

/**
 * Sends a welcome email to a new renter.
 */
function send_welcome_email($to_email, $renter_name, $username = '') {
    if (getenv('RMS_LOCAL_ACTIVATION')) return false;
    if (empty($to_email)) return false;

    $mail = get_phpmailer_instance();
    if (!$mail) return false;

    try {
        $mail->addAddress($to_email, $renter_name);
        $mail->Subject = "Welcome to MalikSync - Your Resident Guide & Access";
        $mail->isHTML(true);

        $activate = rms_app_url('/activate-account.php');
        $setupButton = $activate ? "<a href='" . htmlspecialchars($activate, ENT_QUOTES, 'UTF-8') . "' class='btn'>Set up account</a>" : '';
        $message = "
        <html>
        <head>
        <meta name='viewport' content='width=device-width, initial-scale=1.0'>
            <style>
                body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; line-height: 1.6; color: #1e293b; background-color: #f1f5f9; padding: 20px; }
                .container { max-width: 600px; margin: 0 auto; background: var(--white); border-radius: 16px; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1); }
                .header { background: #10B981; color: white; padding: 40px 20px; text-align: center; }
                .content { padding: 40px; }
                .footer { text-align: center; color: #64748b; font-size: 12px; padding: 30px; background: #f8fafc; }
                .btn { display: inline-block; padding: 14px 28px; background: #10B981; color: #ffffff !important; text-decoration: none; border-radius: 12px; font-weight: 700; margin-top: 15px; }
                .btn-outline { display: inline-block; padding: 14px 28px; background: transparent; color: #10B981 !important; text-decoration: none; border-radius: 12px; font-weight: 700; border: 2px solid #10B981; margin-top: 15px; margin-left: 10px; }
                .info-box { background: #f8fafc; padding: 20px; border-radius: 12px; margin: 25px 0; border-left: 4px solid #10B981; }
                .cred-box { background: #F0FDF4; padding: 15px; border-radius: 12px; margin-top: 15px; border: 1px solid #DCFCE7; }
                .cred-item { font-family: monospace; font-size: 16px; font-weight: 800; color: #047857; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h1 style='margin:0; font-size: 28px;'>Welcome to MalikSync!</h1>
                    <p style='margin-top:10px; opacity: 0.9;'>We are thrilled to have you here.</p>
                </div>
                <div class='content'>
                    <h2 style='margin-top:0;'>Hi " . htmlspecialchars($renter_name) . ",</h2>
                    <p>Welcome to MalikSync! We have created an account for you on our resident portal where you can manage your tenancy digitally.</p>
                    
                    <div class='cred-box'>
                        <p style='margin: 0 0 10px 0; font-weight: 700; color: #065F46;'>Your Resident Username:</p>
                        <p style='margin: 0;'>Username: <span class='cred-item'>" . htmlspecialchars($username) . "</span></p>
                    </div>

                    <div class='info-box'>
                        <p style='margin-top:0; font-weight:700; color:#10B981;'>Activate Your Account</p>
                        <p style='font-size: 14px; color: #334155; margin-bottom: 0;'>Ask your landlord for your private one-time invite to set your password.</p>
                    </div>
                    
                    <div style='text-align: center; margin-top: 30px;'>
                        " . $setupButton . "
                    </div>
                </div>
                <div class='footer'>
                    <p><strong>MalikSync Administration</strong></p>
                    <p>&copy; " . date('Y') . " All rights reserved.</p>
                </div>
            </div>
        </body>
        </html>
        ";

        $mail->Body = $message;
        $mail->AltBody = "Hi $renter_name. Your username is $username. Ask your landlord for a private invite to set your password. " . ($activate ?? '');

        return $mail->send();
    } catch (Exception $e) {
        error_log("Failed to send welcome email: {$mail->ErrorInfo}");
        return false;
    }
}

/**
 * Sends a thank you and farewell email to a renter upon moving out.
 */
function send_move_out_thank_you_email($to_email, $renter_name) {
    if (getenv('RMS_LOCAL_ACTIVATION')) return false;
    if (empty($to_email)) return false;

    $mail = get_phpmailer_instance();
    if (!$mail) return false;

    try {
        $mail->addAddress($to_email, $renter_name);
        $mail->Subject = "Thank You for Using MalikSync!";
        $mail->isHTML(true);

        $message = "
        <html>
        <head>
        <meta name='viewport' content='width=device-width, initial-scale=1.0'>
            <style>
                body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; line-height: 1.6; color: #1e293b; background-color: #f1f5f9; padding: 20px; }
                .container { max-width: 600px; margin: 0 auto; background: var(--white); border-radius: 16px; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1); }
                .header { background: #6366F1; color: white; padding: 40px 20px; text-align: center; }
                .content { padding: 40px; }
                .footer { text-align: center; color: #64748b; font-size: 12px; padding: 30px; background: #f8fafc; }
                .info-box { background: #f8fafc; padding: 20px; border-radius: 12px; margin: 25px 0; border-left: 4px solid #6366F1; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h1 style='margin:0; font-size: 28px;'>Farewell from MalikSync!</h1>
                    <p style='margin-top:10px; opacity: 0.9;'>We hope you had a great stay.</p>
                </div>
                <div class='content'>
                    <h2 style='margin-top:0;'>Hi " . htmlspecialchars($renter_name) . ",</h2>
                    <p>We are writing to confirm that your move-out process has been completed successfully in our system.</p>
                    
                    <div class='info-box'>
                        <p style='margin-top:0; color:#334155;'>Thank you for using MalikSync. We truly appreciate you as a resident and hope your time with us was comfortable and pleasant. We wish you the very best in your future endeavors!</p>
                    </div>
                    
                    <p style='margin-top:30px;'>Please note that your access to the resident dashboard has now been archived. If you ever need past payment receipts or have any questions regarding your deposit or account, please feel free to reach out to the management directly.</p>
                    
                    <p>Safe travels and best wishes!</p>
                </div>
                <div class='footer'>
                    <p><strong>MalikSync Administration</strong></p>
                    <p>&copy; " . date('Y') . " All rights reserved.</p>
                </div>
            </div>
        </body>
        </html>
        ";

        $mail->Body = $message;
        $mail->AltBody = "Hi $renter_name, your move-out process has been completed. Thank you for using MalikSync! Safe travels and best wishes.";

        return $mail->send();
    } catch (Exception $e) {
        error_log("Failed to send move out email: {$mail->ErrorInfo}");
        return false;
    }
}

/**
 * Generic email sender function wrapper for system notifications
 */
function rms_send_html($to_email, $subject, $html_body) {
    if (empty($to_email)) return false;
    $mail = get_phpmailer_instance();
    if (!$mail) return false;
    try {
        $mail->addAddress($to_email);
        $mail->Subject = $subject;
        $mail->isHTML(true);
        $mail->Body = $html_body;
        $plain = preg_replace('~<head>.*?</head>~is', '', $html_body);
        $mail->AltBody = trim(html_entity_decode(strip_tags(str_replace('<br>', "\n", $plain)), ENT_QUOTES, 'UTF-8'));
        return $mail->send();
    } catch (Throwable $e) {
        error_log('Notification delivery failed: '.get_class($e));
        return false;
    }
}

function sendEmail($to_email, $subject, $msg) {
    $html_body = "
        <html>
        <head>
        <meta name='viewport' content='width=device-width, initial-scale=1.0'>
            <style>
                body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; line-height: 1.6; color: #1e293b; background-color: #f1f5f9; padding: 20px; }
                .container { max-width: 600px; margin: 0 auto; background: var(--white); border-radius: 16px; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1); }
                .header { background: #624BFF; color: white; padding: 30px 20px; text-align: center; }
                .header h2 { margin: 0; font-size: 22px; font-weight: 800; }
                .content { padding: 40px; font-size: 15px; color: #334155; }
                .footer { text-align: center; color: #64748b; font-size: 12px; padding: 30px; background: #f8fafc; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h2>MalikSync Administration</h2>
                </div>
                <div class='content'>
                    $msg
                </div>
                <div class='footer'>
                    <p><strong>MalikSync Administration</strong></p>
                    <p>&copy; " . date('Y') . " All rights reserved.</p>
                </div>
            </div>
        </body>
        </html>
        ";

    return rms_send_html($to_email, $subject, $html_body);
}

// Dispatch only for a newly committed receipt. Mail errors cannot undo payment.
function payment_receipt_notice($conn, int $user, string $type, $amount, string $reference): string {
    try {
        $resident = accounting_query($conn, "SELECT email FROM users WHERE id=$user")->fetch_assoc();
        if (empty($resident['email'])) return ' No receipt sent because the resident has no email address.';
        $description = match ($type) {
            'security_deposit' => 'Security deposit payment',
            'advance' => 'Wallet payment',
            default => 'Payment',
        };
        $value = accounting_decimal(accounting_paise($amount));
        $message = "$description of ₹$value recorded. Receipt reference: ".htmlspecialchars($reference, ENT_QUOTES, 'UTF-8');
        if (sendEmail($resident['email'], 'Payment Receipt - '.HOUSE_NAME, $message)) return '';
    } catch (Throwable $failure) {
        error_log('Receipt delivery failed: '.get_class($failure));
    }
    return ' The receipt email could not be sent.';
}
