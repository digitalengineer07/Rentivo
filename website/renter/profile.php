<?php
// renter/profile.php
require_once "../db.php";   // include DB BEFORE session_start
session_start();
require_once "../audit.php";

if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}
$user_id = (int) $_SESSION['user_id'];
if (isset($_GET['user_id']) && (string)$user_id !== $_GET['user_id']) { http_response_code(404); exit; }

header('Cache-Control: private, no-store');
require_once __DIR__.'/../backend/includes/account_profiles.php';
$linkedEmail = null;
if (PHP_SAPI === 'cli-server' && getenv('RMS_LOCAL_PAYEE_FILE')) {
    require_once __DIR__.'/../../tools/local_accounts.php';
    $route = local_routes()->prepare('SELECT email FROM resident_routes WHERE workspace=? AND resident=?');
    $route->execute([getenv('RMS_WORKSPACE'),$user_id]);
    $linkedEmail = $route->fetchColumn() ?: null;
    $route->closeCursor();
}
require_once "fetch_notifications.php";

/* CSRF */
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

$errmsg = ""; $success = "";

/* Handle profile updates (name/phone/room/about + profile pic + aadhaar upload) */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_profile'])) {

    if (!isset($_POST['csrf']) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
        $errmsg = "Invalid form submission (CSRF).";
    } else {
        $name = trim($_POST['name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $whatsapp = trim($_POST['whatsapp'] ?? '');
        $about = trim($_POST['about'] ?? '');

        // Basic validation
        if ($name === '') $errmsg = "Name cannot be empty.";

        // handle cropped profile pic upload
        $profileUploadedPath = null;
        if (empty($errmsg) && !empty($_POST['cropped_image'])) {
            require_once __DIR__ . '/../backend/includes/workspace_images.php';
            try {
                $data = $_POST['cropped_image'];
                if (!is_string($data) || strlen($data) > 6990540 ||
                    !preg_match('~^data:image/(?:jpe?g|png|webp);base64,~i', $data, $header)) {
                    throw new InvalidArgumentException('Invalid cropped image or file exceeds 5 MB.');
                }
                $bytes = base64_decode(substr($data, strlen($header[0])), true);
                if ($bytes === false) throw new InvalidArgumentException('Invalid image encoding.');
                $profileUploadedPath = SecureDocumentAccess::profileBytes($conn,$user_id,$bytes);
            } catch (Throwable $e) {
                $errmsg = $e instanceof InvalidArgumentException ? $e->getMessage() : 'Image processing unavailable.';
            }
        }

        // handle aadhaar upload (image or pdf)
        $aadhaarPath = null;
        if (empty($errmsg) && !empty($_FILES['aadhaar']) && $_FILES['aadhaar']['error'] !== UPLOAD_ERR_NO_FILE) {
            try { $aadhaarPath = SecureDocumentAccess::upload($conn,$user_id,'aadhaar',$_FILES['aadhaar']); }
            catch (Throwable $e) { $errmsg = 'Unable to store Aadhaar document.'; }
        }

        // Update DB
        if (empty($errmsg)) {
            $email = $linkedEmail ?? trim($_POST['email'] ?? '');
            $dob = empty($_POST['dob']) ? null : $_POST['dob'];
            $gender = empty($_POST['gender']) ? null : $_POST['gender'];
            $address = empty($_POST['address']) ? null : $_POST['address'];
            $emg_name = empty($_POST['emergency_contact_name']) ? null : $_POST['emergency_contact_name'];
            $emg_rel = empty($_POST['emergency_contact_relation']) ? null : $_POST['emergency_contact_relation'];
            $emg_phone = empty($_POST['emergency_contact_phone']) ? null : $_POST['emergency_contact_phone'];
            $emg_addr = empty($_POST['emergency_contact_address']) ? null : $_POST['emergency_contact_address'];

            if ($profileUploadedPath && $aadhaarPath) {
                $stmt = mysqli_prepare($conn, "UPDATE users SET name=?, phone=?, email=?, whatsapp=?, about=?, profile_pic=?, aadhaar_file=?, dob=?, gender=?, address=?, emergency_contact_name=?, emergency_contact_relation=?, emergency_contact_phone=?, emergency_contact_address=? WHERE id=?");
                mysqli_stmt_bind_param($stmt, "ssssssssssssssi", $name, $phone, $email, $whatsapp, $about, $profileUploadedPath, $aadhaarPath, $dob, $gender, $address, $emg_name, $emg_rel, $emg_phone, $emg_addr, $user_id);
            } elseif ($profileUploadedPath) {
                $stmt = mysqli_prepare($conn, "UPDATE users SET name=?, phone=?, email=?, whatsapp=?, about=?, profile_pic=?, dob=?, gender=?, address=?, emergency_contact_name=?, emergency_contact_relation=?, emergency_contact_phone=?, emergency_contact_address=? WHERE id=?");
                mysqli_stmt_bind_param($stmt, "sssssssssssssi", $name, $phone, $email, $whatsapp, $about, $profileUploadedPath, $dob, $gender, $address, $emg_name, $emg_rel, $emg_phone, $emg_addr, $user_id);
            } elseif ($aadhaarPath) {
                $stmt = mysqli_prepare($conn, "UPDATE users SET name=?, phone=?, email=?, whatsapp=?, about=?, aadhaar_file=?, dob=?, gender=?, address=?, emergency_contact_name=?, emergency_contact_relation=?, emergency_contact_phone=?, emergency_contact_address=? WHERE id=?");
                mysqli_stmt_bind_param($stmt, "sssssssssssssi", $name, $phone, $email, $whatsapp, $about, $aadhaarPath, $dob, $gender, $address, $emg_name, $emg_rel, $emg_phone, $emg_addr, $user_id);
            } else {
                $stmt = mysqli_prepare($conn, "UPDATE users SET name=?, phone=?, email=?, whatsapp=?, about=?, dob=?, gender=?, address=?, emergency_contact_name=?, emergency_contact_relation=?, emergency_contact_phone=?, emergency_contact_address=? WHERE id=?");
                mysqli_stmt_bind_param($stmt, "ssssssssssssi", $name, $phone, $email, $whatsapp, $about, $dob, $gender, $address, $emg_name, $emg_rel, $emg_phone, $emg_addr, $user_id);
            }

            if (!$stmt) {
            } else {
                if (mysqli_stmt_execute($stmt)) {
                    $success = "Profile updated successfully.";
                    
                    // Update session name if it changed
                    $_SESSION['user_name'] = $name;
                } else {
                    $errmsg = match ($stmt->errno) {
                        30001 => 'This email or phone number is already registered.',
                        30002 => 'Enter a valid ten-digit mobile number.',
                        default => 'Database update failed.'
                    };
                }
                mysqli_stmt_close($stmt);
            }
            
            if ($success) logAction($conn, "renter", $user_id, "Updated profile and files");
        }
    }
}

/* Handle Password Change */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    if (!isset($_POST['csrf']) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
        $errmsg = "Invalid CSRF token.";
    } else {
        $curr_pass = $_POST['current_password'] ?? '';
        $new_pass = $_POST['new_password'] ?? '';
        $conf_pass = $_POST['confirm_password'] ?? '';

        if (empty($curr_pass) || empty($new_pass) || empty($conf_pass)) {
            $errmsg = "All password fields are required.";
        } elseif ($new_pass !== $conf_pass) {
            $errmsg = "New passwords do not match.";
        } elseif (strlen($new_pass) < 6) {
            $errmsg = "New password must be at least 6 characters.";
        } else {
            // Verify current
            $stmt = mysqli_prepare($conn, "SELECT password FROM users WHERE id = ?");
            mysqli_stmt_bind_param($stmt, "i", $user_id);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            $u = mysqli_fetch_assoc($res);
            mysqli_stmt_close($stmt);

            if (!password_verify($curr_pass, $u['password'])) {
                $errmsg = "Current password is incorrect.";
            } else {
                $hashed = password_hash($new_pass, PASSWORD_DEFAULT);
                $stmt = mysqli_prepare($conn, "UPDATE users SET password = ?, must_change_password = 0 WHERE id = ?");
                mysqli_stmt_bind_param($stmt, "si", $hashed, $user_id);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
                
                logAction($conn, "renter", $user_id, "Changed password");
                $success = "Password updated successfully!";
            }
        }
    }
}

/* Removed insecure residence details updater */

/* Fetch user info */
$stmt = mysqli_prepare($conn, "SELECT * FROM users WHERE id = ?");
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$res = mysqli_stmt_get_result($stmt);
$user = mysqli_fetch_assoc($res);
if (!$user) { http_response_code(404); exit; }
$connection = resident_profile_connection($conn,$user);
mysqli_stmt_close($stmt);

/* Fetch electricity records for this user, recent first */
$elec_q = mysqli_prepare($conn, "SELECT * FROM electricity WHERE user_id = ? ORDER BY id DESC");
mysqli_stmt_bind_param($elec_q, "i", $user_id);
mysqli_stmt_execute($elec_q);
$elec_res = mysqli_stmt_get_result($elec_q);
$elec_rows = [];
while ($r = mysqli_fetch_assoc($elec_res)) $elec_rows[] = $r;
mysqli_stmt_close($elec_q);

$display_name = $user['name'] ?: $user['username'];
$profile_pic = $user['profile_pic'] ?: "assets/img/default-avatar.png";
$aadhaar_file = $user['aadhaar_file'] ?? null;
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>My Profile | MalikSync</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    
    <!-- Immediate Theme Setter to prevent flashes -->
    <script>
        window.HOUSE_NAME = <?php echo json_encode($connection['Property'],JSON_HEX_TAG); ?>;
        (function() {
            if (localStorage.getItem('theme') === 'dark') {
                document.documentElement.classList.add('dark-theme');
            }
        })();
    </script>
    
    <!-- Fonts & Icons -->
    <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=maliksync">
    <link rel="manifest" href="../manifest.json">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/admin-design-system.css?v=<?php echo time(); ?>">
    <script>
      if ('serviceWorker' in navigator) {
        window.addEventListener('load', () => {
          navigator.serviceWorker.register('../sw.js').then(reg => {
            console.log('SW registered');
          }).catch(err => {
            console.log('SW failed', err);
          });
        });
      }
    </script>
    <script>
    function openProfileSection(section) {
        var modal = document.getElementById('editProfileModal');
        if (!modal) return;
        
        var mainForm = document.getElementById('editProfileForm');
        var passwordForm = document.getElementById('changePasswordForm');
        var modalHeaderIcon = document.getElementById('editProfileModalHeaderIcon');
        var modalHeaderTitle = document.getElementById('editProfileModalHeaderTitle');
        
        var basicInfo = document.getElementById('modalBasicInfoSection');
        var emergencyInfo = document.getElementById('modalEmergencyContactSection');
        var divider = document.getElementById('modalSectionDivider');
        
        if (section === 'password') {
            if(mainForm) mainForm.style.display = 'none';
            if(passwordForm) {
                passwordForm.style.display = 'block'; /* Use block instead of flex */
                passwordForm.style.opacity = '1';
                passwordForm.style.visibility = 'visible';
                passwordForm.style.paddingBottom = '50px'; /* Normal padding */
            }
            if(modalHeaderIcon) modalHeaderIcon.innerHTML = "<i class='bx bx-shield' style='color: var(--primary-purple); font-size: 24px;'></i>";
            if(modalHeaderTitle) modalHeaderTitle.innerText = "Change Password";
            
            /* ALLOW CONTAINER TO BREATHE */
            var modalDiv = modal.querySelector('.no-scrollbar');
            if(modalDiv) {
                modalDiv.style.minHeight = 'auto';
            }
        } else {
            var modalDiv = modal.querySelector('.no-scrollbar');
            if(modalDiv) {
                modalDiv.style.minHeight = 'auto';
            }

            if(mainForm) mainForm.style.display = 'block';
            if(passwordForm) passwordForm.style.display = 'none';
            if(modalHeaderIcon) modalHeaderIcon.innerHTML = "<i class='bx bx-edit-alt' style='color: var(--primary-purple); font-size: 24px;'></i>";
            if(modalHeaderTitle) modalHeaderTitle.innerText = "Edit Profile";
            
            if (section === 'basic') {
                if(basicInfo) basicInfo.style.display = 'block';
                if(emergencyInfo) emergencyInfo.style.display = 'none';
                if(divider) divider.style.display = 'none';
            } else if (section === 'emergency') {
                if(basicInfo) basicInfo.style.display = 'none';
                if(emergencyInfo) emergencyInfo.style.display = 'block';
                if(divider) divider.style.display = 'none';
            } else {
                if(basicInfo) basicInfo.style.display = 'block';
                if(emergencyInfo) emergencyInfo.style.display = 'block';
                if(divider) divider.style.display = 'block';
            }
        }
        
        modal.style.setProperty('display', 'flex', 'important');

        
        modal.style.setProperty('display', 'flex', 'important');
    }

    function openMobileChangePassword() {
        var modal = document.getElementById('changePasswordModal');
        if (modal) {
            modal.style.setProperty('display', 'flex', 'important');
            var box = modal.querySelector('.no-scrollbar');
            if (box) {
                box.style.opacity = '1';
                box.style.transform = 'none';
            }
        }
    }
    
    function openMobileResidence() {
        var modal = document.getElementById('residenceDetailsModal');
        if (modal) {
            modal.style.setProperty('display', 'flex', 'important');
        }
    }

    function togglePasswordVisibility(inputId) {
        var input = document.getElementById(inputId);
        if(!input) return;
        var icon = input.nextElementSibling;
        if (input.type === "password") {
            input.type = "text";
            if(icon) {
                icon.classList.remove('bx-hide');
                icon.classList.add('bx-show');
                icon.style.color = 'var(--primary-purple)';
            }
        } else {
            input.type = "password";
            if(icon) {
                icon.classList.remove('bx-show');
                icon.classList.add('bx-hide');
                icon.style.color = '#94A3B8';
            }
        }
    }
    </script>
    <script src="../assets/js/pwa.js" defer></script>
    
    <!-- Cropper JS -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.5.13/cropper.min.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.5.13/cropper.min.js"></script>
    
    <style>
        :root {
            --bg-main: #FAFBFC;
            --sidebar-bg: #FFFFFF;
            --text-dark: #0F172A;
            --text-gray: #64748B;
            --primary-purple: #624BFF;
            --primary-hover: #5039E6;
            --border: #F1F5F9;
            --white: #FFFFFF;
            --card-shadow: 0 4px 24px rgba(0, 0, 0, 0.03);
            
            /* Neons/Accents */
            --accent-red: #FF4B6B;
            --accent-yellow: #F59E0B;
            --accent-purple: #8B5CF6;
            --accent-green: #10B981;
            
            --transition: all 0.3s ease;
        }

        .dark-theme {
            --bg-main: #0B0F19;
            --sidebar-bg: #111827;
            --text-dark: #F8FAFC;
            --text-gray: #94A3B8;
            --border: #1E293B;
            --white: #111827;
            --card-shadow: 0 4px 24px rgba(0, 0, 0, 0.35);
        }
        
        * { box-sizing: border-box; }
        
        body {
            font-family: 'Outfit', sans-serif !important;
            background-color: var(--bg-main);
            margin: 0;
            padding: 0;
            min-height: 100vh;
            color: var(--text-dark);
            overflow-x: hidden;
        }

        .app-container {
            display: flex;
            min-height: 100vh;
        }

        /* Sidebar Styles */
        .sidebar {
            width: 230px;
            background: var(--sidebar-bg);
            border-right: 1px solid var(--border);
            display: flex;
            flex-direction: column;
            padding: 24px 20px;
            position: fixed;
            height: 100vh;
            left: 0;
            top: 0;
            z-index: 100;
        }

        .sidebar-header {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 40px;
        }
        .sidebar-logo {
            width: 40px; height: 40px;
            background: #1E293B; border-radius: 14px;
            display: flex; align-items: center; justify-content: center;
            color: white; font-size: 20px; font-weight: 800;
        }
        .sidebar-brand h2 { font-size: 18px; font-weight: 800; margin: 0; line-height: 1.2; letter-spacing: -0.5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 140px; }
        .sidebar-brand p { font-size: 12px; color: var(--text-gray); margin: 0; font-weight: 500; }

        .nav-menu { display: flex; flex-direction: column; gap: 8px; flex: 1;  overflow-y: auto;}
        .nav-menu::-webkit-scrollbar { width: 4px; }
        .nav-menu::-webkit-scrollbar-thumb { background: rgba(0,0,0,0.1); border-radius: 10px; }

        .nav-item {
            display: flex; align-items: center; gap: 12px;
            padding: 10px 16px; border-radius: 14px;
            color: var(--text-gray); text-decoration: none; font-weight: 600; font-size: 13px;
            transition: all 0.2s ease;
        }
        .nav-item i { font-size: 18px; opacity: 0.8; }
        .nav-item:hover { background: rgba(98, 75, 255, 0.03); color: var(--primary-purple); }
        .nav-item.active { background: var(--primary-purple); color: white; box-shadow: 0 4px 12px rgba(98, 75, 255, 0.25); }
        .nav-item.active i { opacity: 1; }

        .go-mobile-widget {
            background: rgba(98, 75, 255, 0.03); border: 1px solid rgba(98, 75, 255, 0.05);
            border-radius: 16px; padding: 16px; text-align: left;
            margin-top: auto;
        }
        .go-mobile-widget h4 { font-size: 15px; font-weight: 800; margin-bottom: 4px; color: var(--text-dark); }
        .go-mobile-widget p { font-size: 12px; color: var(--text-gray); margin-bottom: 12px; line-height: 1.4; }
        .go-mobile-imgs { display: flex; align-items: center; gap: 12px; margin-bottom: 12px; }
        .go-mobile-imgs .mock-phone { width: 50px; height: 80px; background: #333; border-radius: 8px; border: 2px solid #111; display: flex; align-items: center; justify-content: center; }
        .go-mobile-imgs .mock-qr { width: 60px; height: 60px; background: white; padding: 4px; border-radius: 6px; box-shadow: 0 2px 8px rgba(0,0,0,0.05); }
        .btn-download {
            width: 100%; display: flex; align-items: center; justify-content: center; gap: 2px;
            background: var(--primary-purple); color: white; border: none; padding: 10px;
            border-radius: 10px; font-weight: 600; font-size: 13px; cursor: pointer; text-decoration: none; transition: 0.2s;
        }
        .btn-download:hover { background: var(--primary-hover); transform: translateY(-1px); }

        
        
        .main-content {
            flex: 1;
            margin-left: 230px;
            padding: 32px 40px;
            max-width: calc(100% - 230px);
            box-sizing: border-box;
        }

        
        @media (max-width: 992px) {
            .profile-grid { grid-template-columns: 1fr; }
            .sidebar { width: 80px; padding: 24px 10px; }
            .sidebar-brand p, .sidebar-brand h2, .nav-item span, .go-mobile-widget { display: none; }
            .nav-item { justify-content: center; padding: 10px 16px; }
            .nav-item i { font-size: 24px; }
            .main-content { margin-left: 80px; max-width: calc(100% - 80px); }
        }
        @media (max-width: 768px) {
            .sidebar { display: none; }
            .main-content { margin-left: 0; max-width: 100%; padding: 0; }
            
            .header-renter { flex-direction: column !important; text-align: center; gap: 15px !important; margin-bottom: 24px !important; }
            .profile-grid { grid-template-columns: 1fr !important; }
            .residence-grid { grid-template-columns: 1fr !important; }
            .preferences-grid { grid-template-columns: 1fr !important; }
        }

        
        .header-renter {
            display: flex; justify-content: space-between; align-items: center; margin-bottom: 32px; flex-wrap: wrap; gap: 20px;
        }

        .header-greeting { display: flex; align-items: center; gap: 16px; }
        .header-icon-wrapper { width: 48px; height: 48px; background: linear-gradient(135deg, rgba(98, 75, 255, 0.1), rgba(139, 92, 246, 0.1)); border-radius: 14px; display: flex; align-items: center; justify-content: center; box-shadow: inset 0 2px 4px rgba(255,255,255,0.5); flex-shrink: 0; }
        
        .header-title-area h1 { margin: 0 0 4px 0; font-size: 28px; font-weight: 800; color: var(--text-dark); letter-spacing: -0.5px; }
        .header-title-area p { margin: 0; font-size: 13px; color: var(--text-gray); font-weight: 500; }

        .header-actions { display: flex; align-items: center; gap: 16px; }
        .header-actions .icon-btn {
            width: 44px; height: 44px; border-radius: 50%; border: 1px solid var(--border); background: white;
            display: flex; align-items: center; justify-content: center; color: var(--text-dark); font-size: 20px;
            position: relative; cursor: pointer; text-decoration: none; transition: 0.2s; box-shadow: 0 2px 8px rgba(0,0,0,0.02);
        }
        .header-actions .icon-btn:hover { background: var(--bg-main); transform: translateY(-1px); }
        .header-actions .icon-btn .badge { position: absolute; top: -5px; right: -5px; background: #EF4444; color: white; border-radius: 50%; width: 20px; height: 20px; display: flex; align-items: center; justify-content: center; font-size: 11px; font-weight: 700; border: 2px solid white; }
        
        .user-profile-pill { display: flex; align-items: center; gap: 12px; cursor: pointer; padding-left: 12px; border-left: 1px solid var(--border); white-space: nowrap; }
        .user-avatar { width: 40px; height: 40px; background: var(--primary-purple); color: white; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 16px; box-shadow: 0 4px 10px rgba(98,75,255,0.2); }
        .user-info h4 { font-size: 13px; font-weight: 700; margin: 0; color: var(--text-dark); }
        .user-info p { font-size: 12px; color: var(--text-gray); margin: 0; }

        .btn-outline-support {
            border: 1px solid rgba(98, 75, 255, 0.15); background: white; color: var(--primary-purple);
            padding: 10px 14px; border-radius: 20px; font-weight: 600; font-size: 13px; display: flex; align-items: center; gap: 2px; text-decoration: none; transition: 0.2s; box-shadow: 0 2px 8px rgba(0,0,0,0.02);
            white-space: nowrap;
        }
        .btn-outline-support:hover { background: var(--bg-main); transform: translateY(-1px); }

        .profile-grid { display: grid; grid-template-columns: 1fr 1.2fr; gap: 24px; align-items: start; }
        .grid-col-left { display: flex; flex-direction: column; gap: 24px; }
        .grid-col-right { display: flex; flex-direction: column; gap: 24px; }
        
        .panel { background: var(--white); border-radius: 16px; padding: 24px; box-shadow: var(--card-shadow); border: 1px solid var(--border); transition: var(--transition); }
        .panel-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px; }
        .panel-header h3 { font-size: 16px; font-weight: 700; color: var(--text-dark); margin: 0; display: flex; align-items: center; gap: 2px; }
        .panel-header h3 i { font-size: 20px; color: var(--primary-purple); }

        /* Avatar Card overrides */
        .avatar-card { text-align: center; background: #F8F7FF; border: none; padding: 32px 20px; display: flex; flex-direction: column; justify-content: center; align-items: center; min-height: 270px; }
        .avatar-wrapper { position: relative; display: inline-block; margin-bottom: 20px; }
        .avatar-huge { width: 140px; height: 140px; border-radius: 50%; object-fit: cover; box-shadow: 0 10px 30px rgba(0,0,0,0.08); background: var(--white); }
        .btn-edit-avatar { position: absolute; bottom: 4px; right: 4px; width: 40px; height: 40px; border-radius: 50%; background: var(--white); border: 3px solid #F8F7FF; box-shadow: 0 4px 10px rgba(0,0,0,0.05); color: var(--primary-purple); cursor: pointer; display: flex; align-items: center; justify-content: center; font-size: 20px; transition: var(--transition); }
        .btn-edit-avatar:hover { transform: scale(1.1); }
        
        .info-row { display: flex; justify-content: space-between; align-items: center; padding: 14px 0; border-bottom: 1px solid var(--border); }
        .info-row:last-child { border-bottom: none; padding-bottom: 0; }
        .info-label { display: flex; align-items: center; gap: 10px; color: var(--text-gray); font-size: 13px; font-weight: 500; }
        .info-label i { font-size: 18px; color: var(--text-gray); }
        .info-value { font-size: 13px; font-weight: 600; color: var(--text-dark); text-align: right; max-width: 60%; word-break: break-word; }

        /* Residence Grid */
        .residence-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        .residence-item { display: flex; align-items: flex-start; gap: 12px; }
        .residence-icon { width: 40px; height: 40px; border-radius: 10px; background: rgba(98, 75, 255, 0.08); color: var(--primary-purple); display: flex; align-items: center; justify-content: center; font-size: 20px; flex-shrink: 0; }
        .residence-info h4 { margin: 0 0 4px 0; font-size: 12px; color: var(--text-gray); font-weight: 500; }
        .residence-info p { margin: 0; font-size: 13px; font-weight: 700; color: var(--text-dark); }

        /* Preferences Toggles */
        .preferences-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; }
        .pref-item { display: flex; justify-content: space-between; align-items: center; gap: 16px; padding: 16px; background: var(--bg-main); border-radius: 14px; border: 1px solid var(--border); }
        .pref-info h4 { margin: 0 0 4px 0; font-size: 13px; font-weight: 600; color: var(--text-dark); display: flex; align-items: center; gap: 6px; }
        .pref-info p { margin: 0; font-size: 11px; color: var(--text-gray); }
        
        .toggle-switch { position: relative; width: 40px; height: 22px; }
        .toggle-switch input { opacity: 0; width: 0; height: 0; }
        .toggle-slider { position: absolute; cursor: pointer; top: 0; left: 0; right: 0; bottom: 0; background-color: #CBD5E1; transition: .4s; border-radius: 34px; }
        .toggle-slider:before { position: absolute; content: ""; height: 16px; width: 16px; left: 3px; bottom: 3px; background-color: white; transition: .4s; border-radius: 50%; box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
        input:checked + .toggle-slider { background-color: var(--primary-purple); }
        input:checked + .toggle-slider:before { transform: translateX(18px); }

        /* Security Info Values */
        .value-green { color: #10B981 !important; font-weight: 700; }
        
        /* Document List */
        .doc-item { display: flex; align-items: center; gap: 16px; padding: 16px; background: var(--bg-main); border-radius: 14px; margin-bottom: 12px; border: 1px solid var(--border); }
        .doc-item:last-child { margin-bottom: 0; }
        .doc-icon { width: 40px; height: 40px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 20px; flex-shrink: 0; }
        .doc-icon.green { background: rgba(16, 185, 129, 0.1); color: #10B981; }
        .doc-icon.purple { background: rgba(98, 75, 255, 0.1); color: var(--primary-purple); }
        .doc-icon.red { background: rgba(239, 68, 68, 0.1); color: #EF4444; }
        .doc-icon.yellow { background: rgba(245, 158, 11, 0.1); color: #F59E0B; }
        .doc-info { flex-grow: 1; }
        .doc-info h4 { margin: 0; font-size: 13px; font-weight: 600; color: var(--text-dark); }
        
        .status-pill { padding: 4px 12px; border-radius: 20px; font-size: 11px; font-weight: 700; display: inline-block; }
        .status-verified { background: rgba(16, 185, 129, 0.1); color: #10B981; }
        .status-pending { background: rgba(245, 158, 11, 0.1); color: #F59E0B; }
        
        .doc-actions { display: flex; align-items: center; gap: 2px; color: var(--text-gray); }
        .doc-actions a { color: var(--text-gray); font-size: 18px; transition: var(--transition); text-decoration: none; display: flex; align-items: center; justify-content: center; width: 32px; height: 32px; border-radius: 8px; background: var(--white); border: 1px solid var(--border); }
        .doc-actions a:hover { color: var(--primary-purple); border-color: var(--primary-purple); }
        
        .upload-doc-link { display: inline-flex; align-items: center; gap: 6px; color: var(--primary-purple); font-weight: 600; font-size: 13px; text-decoration: none; margin-top: 16px; }
        .upload-doc-link:hover { text-decoration: underline; }

        /* Cropper Modal Styles */
        #cropperModal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.8); z-index: 9999; align-items: center; justify-content: center; padding: 20px; backdrop-filter: blur(5px); }
        .cropper-content { background: var(--white); padding: 32px; border-radius: 24px; max-width: 500px; width: 100%; box-shadow: 0 20px 50px rgba(0,0,0,0.3); }
        .img-container { width: 100%; max-height: 400px; margin-bottom: 24px; overflow: hidden; border-radius: 16px; }
        
        .hidden-form { display: none; }
    
        .no-scrollbar::-webkit-scrollbar { display: none; }
        .no-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }

    
    /* Standardized Notification Dropdown CSS */
    .notification-wrapper { position: relative; }
    #notifDropdown { 
        position: absolute; 
        top: 110%; 
        right: 0; 
        width: 340px; 
        background: white; 
        border-radius: 16px; 
        box-shadow: 0 10px 40px rgba(0,0,0,0.15); 
        border: 1px solid var(--border); 
        z-index: 99999; 
        overflow: hidden; 
        text-align: left;
    }


        /* Comprehensive Dark Mode Overrides for profile.php */
        .dark-theme .pref-item,
        .dark-theme .doc-item {
            background: rgba(255, 255, 255, 0.03) !important;
            border-color: var(--border) !important;
            transition: all 0.2s ease;
        }
        .dark-theme .pref-item:hover,
        .dark-theme .doc-item:hover {
            background: rgba(255, 255, 255, 0.06) !important;
        }
                .dark-theme .avatar-card {
            background: rgba(98, 75, 255, 0.05) !important;
            border: 1px solid var(--border);
        }
        .dark-theme .btn-edit-avatar {
            background: var(--white) !important;
            border-color: var(--border) !important;
            color: var(--primary-purple) !important;
        }
        .dark-theme .doc-actions a {
            background: rgba(255, 255, 255, 0.05) !important;
            border-color: var(--border) !important;
            color: var(--text-gray) !important;
        }

        /* Fix Inputs in Dark Mode */
        .dark-theme input, 
        .dark-theme select, 
        .dark-theme textarea {
            background: #1E293B !important;
            color: #F8FAFC !important;
            border-color: #334155 !important;
        }
        .dark-theme input:focus, 
        .dark-theme select:focus, 
        .dark-theme textarea:focus {
            border-color: var(--primary-purple) !important;
            background: #0F172A !important;
        }
    </style>
<link rel="stylesheet" href="../assets/css/scrollbars.css?v=1">
</head>
<body class="<?php echo ($is_dark ?? false) ? 'dark-theme' : ''; ?>" style="display: block;">

<div class="app-container">
    <!-- Desktop Sidebar -->
    <?php include_once __DIR__ . '/shared_sidebar.php'; ?>

<main class="main-content">
        <!-- 1. EXCLUSIVE MOBILE VIEW CODE (Isolated in views/mobile/profile_mobile.php) -->
        <div class="mobile-view-wrapper">
            <?php include __DIR__ . '/views/mobile/profile_mobile.php'; ?>
        </div>

        <div class="desktop-view-wrapper">
            <?php include __DIR__ . '/views/desktop/profile_desktop.php'; ?>
        </div>
</main>
</div>

    <!-- Edit Profile Modal -->
    <div id="editProfileModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 9999; align-items: center; justify-content: center; padding: 20px; backdrop-filter: blur(8px);">
        <div class="no-scrollbar animate-up" style="background: var(--white); padding: 40px; border-radius: 28px; max-width: 620px; width: 100%; box-shadow: 0 25px 60px rgba(0,0,0,0.4), inset 0 2px 0 rgba(255,255,255,0.5); max-height: 90vh; box-sizing: border-box; position: relative;">
            
            <!-- Decorative Top Gradient Line -->
            <div style="position: absolute; top: 0; left: 0; right: 0; height: 6px; background: linear-gradient(135deg, var(--primary-purple), #8B5CF6); border-radius: 28px 28px 0 0;"></div>

            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 32px; margin-top: 8px;">
                <h3 style="margin: 0; font-size: 26px; font-weight: 800; display: flex; align-items: center; gap: 10px;">
                    <div id="editProfileModalHeaderIcon" style="width: 40px; height: 40px; border-radius: 14px; background: rgba(98, 75, 255, 0.1); display: flex; align-items: center; justify-content: center;">
                        <i class='bx bx-edit-alt' style="color: var(--primary-purple); font-size: 24px;"></i>
                    </div>
                    <span id="editProfileModalHeaderTitle" style="background: linear-gradient(135deg, var(--primary-purple), #8B5CF6); -webkit-background-clip: text; -webkit-text-fill-color: transparent;">Edit Profile</span>
                </h3>
                <button type="button" onclick="document.getElementById('editProfileModal').style.display='none'" style="width: 36px; height: 36px; border-radius: 10px; background: rgba(0,0,0,0.04); border: none; font-size: 20px; cursor: pointer; color: var(--text-dark); display: flex; align-items: center; justify-content: center; transition: 0.2s;"><i class='bx bx-x'></i></button>
            </div>
            
            <form id="editProfileForm" method="POST" action="">
                <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($_SESSION['csrf'] ?? ''); ?>">
                <input type="hidden" name="save_profile" value="1">
                <input type="hidden" name="room_no" value="<?php echo htmlspecialchars($user['room_no'] ?? ''); ?>">
                <input type="hidden" name="about" value="<?php echo htmlspecialchars($user['about'] ?? ''); ?>">
                
                <div id="modalBasicInfoSection">
                <h4 style="margin: 0 0 16px 0; font-size: 15px; color: var(--primary-purple);"><i class='bx bx-user'></i> Basic Information</h4>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 24px;">
                    <div>
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;">Full Name</label>
                        <input type="text" name="name" value="<?php echo htmlspecialchars($user['name'] ?? ''); ?>" style="width: 100%; padding: 10px 14px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; box-sizing: border-box;" required>
                    </div>
                    <div>
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;">Email Address</label>
                        <input type="email" name="email" <?= $linkedEmail ? 'readonly' : '' ?> value="<?php echo htmlspecialchars($user['email'] ?? ''); ?>" style="width: 100%; padding: 10px 14px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; box-sizing: border-box;">
                    </div>
                    <div>
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;">Phone Number</label>
                        <input type="text" name="phone" value="<?php echo htmlspecialchars($user['phone'] ?? ''); ?>" style="width: 100%; padding: 10px 14px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; box-sizing: border-box;">
                    </div>
                    <div>
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;">Alternate Number</label>
                        <input type="text" name="whatsapp" value="<?php echo htmlspecialchars($user['whatsapp'] ?? ''); ?>" style="width: 100%; padding: 10px 14px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; box-sizing: border-box;">
                    </div>
                    <div>
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;">Date of Birth</label>
                        <input type="date" name="dob" value="<?php echo htmlspecialchars($user['dob'] ?? ''); ?>" style="width: 100%; padding: 10px 14px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; box-sizing: border-box;">
                    </div>
                    <div>
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;">Gender</label>
                        <select name="gender" style="width: 100%; padding: 10px 14px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; box-sizing: border-box;">
                            <option value="">Select Gender</option>
                            <option value="Male" <?php echo ($user['gender'] ?? '') === 'Male' ? 'selected' : ''; ?>>Male</option>
                            <option value="Female" <?php echo ($user['gender'] ?? '') === 'Female' ? 'selected' : ''; ?>>Female</option>
                            <option value="Other" <?php echo ($user['gender'] ?? '') === 'Other' ? 'selected' : ''; ?>>Other</option>
                        </select>
                    </div>
                    <div style="grid-column: span 2;">
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;">Address</label>
                        <input type="text" name="address" value="<?php echo htmlspecialchars($user['address'] ?? ''); ?>" style="width: 100%; padding: 10px 14px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; box-sizing: border-box;">
                    </div>
                </div>

                </div>
                <div id="modalSectionDivider" style="width: 100%; height: 1px; background: var(--border); margin: 24px 0;"></div>

                <div id="modalEmergencyContactSection">
                <h4 style="margin: 0 0 16px 0; font-size: 15px; color: var(--primary-purple);"><i class='bx bx-plus-medical'></i> Emergency Contact</h4>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 24px;">
                    <div>
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;">Contact Name</label>
                        <input type="text" name="emergency_contact_name" value="<?php echo htmlspecialchars($user['emergency_contact_name'] ?? ''); ?>" style="width: 100%; padding: 10px 14px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; box-sizing: border-box;">
                    </div>
                    <div>
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;">Relationship</label>
                        <input type="text" name="emergency_contact_relation" value="<?php echo htmlspecialchars($user['emergency_contact_relation'] ?? ''); ?>" style="width: 100%; padding: 10px 14px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; box-sizing: border-box;">
                    </div>
                    <div>
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;">Phone Number</label>
                        <input type="text" name="emergency_contact_phone" value="<?php echo htmlspecialchars($user['emergency_contact_phone'] ?? ''); ?>" style="width: 100%; padding: 10px 14px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; box-sizing: border-box;">
                    </div>
                    <div style="grid-column: span 2;">
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;">Contact Address</label>
                        <input type="text" name="emergency_contact_address" value="<?php echo htmlspecialchars($user['emergency_contact_address'] ?? ''); ?>" style="width: 100%; padding: 10px 14px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; box-sizing: border-box;">
                    </div>
                </div>
                </div> <!-- CLOSING DIV FOR modalEmergencyContactSection -->

                <div style="display: flex; gap: 12px; justify-content: flex-end;">
                    <button type="button" class="btn-outline" onclick="document.getElementById('editProfileModal').style.display='none'" style="border: none;">Cancel</button>
                    <button type="submit" class="btn-primary" style="width: auto; padding: 12px 32px;">Save Changes</button>
                </div>
            </form>

            <form id="changePasswordForm" onsubmit="submitChangePassword(event)" style="display: none;">
                <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($_SESSION['csrf'] ?? ''); ?>">
                <div id="changePasswordAlert"></div>
                <div style="display: grid; grid-template-columns: 1fr; gap: 20px; margin-bottom: 28px;">
                    <div>
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;">Current Password <span style="color: #EF4444;">*</span></label>
                        <div style="position: relative;">
                            <input type="password" name="current_password" id="current_password" placeholder="Enter your current password" style="width: 100%; padding: 13px 44px 13px 16px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; color: var(--text-dark); outline: none; transition: 0.2s;" required>
                            <i class='bx bx-hide toggle-password' onclick="togglePasswordVisibility('current_password')" style="position: absolute; right: 16px; top: 50%; transform: translateY(-50%); font-size: 20px; color: #94A3B8; cursor: pointer; transition: 0.2s;"></i>
                        </div>
                    </div>
                    <div>
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;">New Password <span style="color: #EF4444;">*</span></label>
                        <div style="position: relative;">
                            <input type="password" name="new_password" id="new_password" placeholder="Min. 6 characters" style="width: 100%; padding: 13px 44px 13px 16px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; color: var(--text-dark); outline: none; transition: 0.2s;" required minlength="6">
                            <i class='bx bx-hide toggle-password' onclick="togglePasswordVisibility('new_password')" style="position: absolute; right: 16px; top: 50%; transform: translateY(-50%); font-size: 20px; color: #94A3B8; cursor: pointer; transition: 0.2s;"></i>
                        </div>
                    </div>
                    <div>
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;">Confirm New Password <span style="color: #EF4444;">*</span></label>
                        <div style="position: relative;">
                            <input type="password" name="confirm_password" id="confirm_password" placeholder="Re-enter new password" style="width: 100%; padding: 13px 44px 13px 16px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; color: var(--text-dark); outline: none; transition: 0.2s;" required minlength="6">
                            <i class='bx bx-hide toggle-password' onclick="togglePasswordVisibility('confirm_password')" style="position: absolute; right: 16px; top: 50%; transform: translateY(-50%); font-size: 20px; color: #94A3B8; cursor: pointer; transition: 0.2s;"></i>
                        </div>
                    </div>
                </div>
                <div style="display: flex; gap: 12px; justify-content: flex-end;">
                    <button type="button" class="btn-outline" onclick="document.getElementById('editProfileModal').style.display='none'" style="padding: 12px 22px; font-weight: 600; border-radius: 14px;">Cancel</button>
                    <button type="submit" class="btn-primary" style="padding: 12px 26px; font-weight: 600; border-radius: 14px; display: flex; align-items: center; gap: 2px;">
                        <i class='bx bx-check-shield'></i> Update Password
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Cropper Modal -->
    <div id="cropperModal">
        <div class="cropper-content animate-up">
            <h3 style="margin-bottom: 15px; font-weight: 700; color: var(--text-dark);">Crop Your Image</h3>
            <div class="img-container">
                <img id="imageToCrop" src="" alt="To Crop">
            </div>
            <div style="display: flex; gap: 12px; justify-content: flex-end;">
                <button type="button" class="btn-outline" onclick="closeCropper()" style="padding: 10px 20px;">Cancel</button>
                <button type="button" class="btn-primary" onclick="applyCrop()" style="padding: 10px 20px; background: var(--primary-purple); color: white; border: none; border-radius: 8px; cursor: pointer; font-weight: 600;">Crop & Set</button>
            </div>
        </div>
    </div>

    <!-- Residence Details Modal (For Mobile) -->
    <div id="residenceDetailsModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 999999 !important; align-items: center; justify-content: center; padding: 20px; backdrop-filter: blur(8px);">
        <div class="no-scrollbar animate-up" style="background: var(--white); padding: 36px 40px; border-radius: 28px; max-width: 480px; width: 100%; box-shadow: 0 25px 60px rgba(0,0,0,0.4), inset 0 2px 0 rgba(255,255,255,0.5); position: relative; max-height: 90vh;">
            <div style="position: absolute; top: 0; left: 0; right: 0; height: 6px; background: linear-gradient(135deg, var(--primary-purple), #8B5CF6); border-radius: 28px 28px 0 0;"></div>
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px; margin-top: 6px; gap: 12px;">
                <h3 style="margin: 0; font-size: 22px; font-weight: 800; display: flex; align-items: center; gap: 12px; flex: 1; line-height: 1.2;">
                    <div style="width: 44px; height: 44px; flex-shrink: 0; border-radius: 14px; background: rgba(98, 75, 255, 0.1); display: flex; align-items: center; justify-content: center;">
                        <i class='bx bx-home' style="color: var(--primary-purple); font-size: 26px;"></i>
                    </div>
                    <span style="background: linear-gradient(135deg, var(--primary-purple), #8B5CF6); -webkit-background-clip: text; -webkit-text-fill-color: transparent;">Residence Details</span>
                </h3>
                <button type="button" onclick="document.getElementById('residenceDetailsModal').style.display='none'" style="width: 36px; height: 36px; border-radius: 10px; background: rgba(0,0,0,0.04); border: none; font-size: 20px; cursor: pointer; color: var(--text-dark); display: flex; align-items: center; justify-content: center; transition: 0.2s;"><i class='bx bx-x'></i></button>
            </div>
            
            <form method="POST" action="">
                <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($_SESSION['csrf'] ?? ''); ?>">
                <input type="hidden" name="save_residence_details" value="1">
                
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                    <div>
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;"><i class='bx bx-door-open' style="font-size: 16px; vertical-align: middle;"></i> Room Number</label>
                        <input type="text" name="room_no" value="<?php echo htmlspecialchars($user['room_no'] ?? ''); ?>" style="width: 100%; padding: 10px 14px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; box-sizing: border-box; cursor: not-allowed; color: var(--text-gray);" readonly>
                    </div>
                    
                    <div>
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;"><i class='bx bx-calendar' style="font-size: 16px; vertical-align: middle;"></i> Join Date</label>
                        <input type="text" name="join_date" value="<?php echo $user['joining_date'] ? date('d M Y', strtotime($user['joining_date'])) : 'Not Set'; ?>" style="width: 100%; padding: 10px 14px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; box-sizing: border-box; cursor: not-allowed; color: var(--text-gray);" readonly>
                    </div>
                    
                    <div>
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;"><i class='bx bx-wallet' style="font-size: 16px; vertical-align: middle;"></i> Base Rent (₹)</label>
                        <input type="text" name="rent_amount" value="<?php echo format_inr($user['fixed_rent'] ?? 0); ?>" style="width: 100%; padding: 10px 14px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; box-sizing: border-box; cursor: not-allowed; color: var(--text-gray);" readonly>
                    </div>

                    <div>
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;"><i class='bx bx-wrench' style="font-size: 16px; vertical-align: middle;"></i> Maintenance (₹)</label>
                        <input type="text" name="maintenance" value="<?php echo format_inr($user['fixed_maintenance'] ?? 0); ?>" style="width: 100%; padding: 10px 14px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; box-sizing: border-box; cursor: not-allowed; color: var(--text-gray);" readonly>
                    </div>
                    <div>
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;"><i class='bx bx-wallet' style="font-size: 16px; vertical-align: middle;"></i> Advance Wallet (₹)</label>
                        <input type="text" name="advance_payment" value="<?php echo format_inr($user['advance_payment'] ?? 0); ?>" style="width: 100%; padding: 10px 14px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; box-sizing: border-box; cursor: not-allowed; color: var(--text-gray);" readonly>
                    </div>
                    <div>
                        <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;"><i class='bx bx-check-shield' style="font-size: 16px; vertical-align: middle;"></i> Security Deposit (₹)</label>
                        <input type="text" name="security_deposit" value="<?php echo format_inr($user['security_deposit'] ?? 0); ?>" style="width: 100%; padding: 10px 14px; border-radius: 14px; border: 1px solid var(--border); background: var(--bg-main); font-size: 13px; box-sizing: border-box; cursor: not-allowed; color: var(--text-gray);" readonly>
                    </div>
                </div>
                
                <div style="display: flex; gap: 12px; justify-content: flex-end; margin-top: 20px;">
                    <button type="button" class="btn-primary" onclick="document.getElementById('residenceDetailsModal').style.display='none'" style="width: auto; padding: 12px 32px;">Close</button>
                </div>
            </form>
        </div>
    </div>

    </script>
    </div>

<script>
(function() {
    function openChangePasswordModal() {
        if (typeof openProfileSection === 'function') {
            openProfileSection('password');
        }
        setTimeout(() => {
            var currPwd = document.getElementById('current_password');
            if (currPwd) {
                currPwd.focus();
            }
        }, 100);
    }

    function closeChangePasswordModal() {
        var modal = document.getElementById('editProfileModal');
        if (modal) {
            modal.style.display = 'none';
        }
        var form = document.getElementById('changePasswordForm');
        if (form) {
            form.reset();
        }
    }

    window.openChangePasswordModal = openChangePasswordModal;
    window.closeChangePasswordModal = closeChangePasswordModal;

    document.addEventListener('DOMContentLoaded', function() {
        var pwdBtn = document.getElementById('btnOpenChangePwdModal');
        if (pwdBtn) {
            pwdBtn.addEventListener('click', function(e) {
                e.preventDefault();
                openChangePasswordModal();
            });
        }
        var modal = document.getElementById('changePasswordModal');
        if (modal) {
            modal.addEventListener('click', function(e) {
                if (e.target === modal) {
                    closeChangePasswordModal();
                }
            });
        }
    });
})();
</script>



<script>


    // Cropper Logic
    let cropper = null;
    const profilePicInput = document.getElementById('profilePicInput');
    const cropperModal = document.getElementById('cropperModal');
    const imageToCrop = document.getElementById('imageToCrop');
    const croppedImageInput = document.getElementById('croppedImageInput');
    const avatarPreview = document.getElementById('profileAvatarImg');

    function handleFileSelect(e) {
        const file = e.target.files[0];
        if (file) {
            const reader = new FileReader();
            reader.onload = function(event) {
                imageToCrop.src = event.target.result;
                cropperModal.style.display = 'flex';
                if (cropper) cropper.destroy();
                cropper = new Cropper(imageToCrop, {
                    aspectRatio: 1,
                    viewMode: 1,
                    dragMode: 'move',
                    autoCropArea: 1,
                    restore: false,
                    guides: false,
                    center: true,
                    highlight: false,
                    cropBoxMovable: true,
                    cropBoxResizable: true,
                    toggleDragModeOnDblclick: false,
                });
            };
            reader.readAsDataURL(file);
        }
    }

    if (profilePicInput) {
        profilePicInput.onchange = handleFileSelect;
    }

    function closeCropper() {
        cropperModal.style.display = 'none';
        if (profilePicInput) profilePicInput.value = '';
        if (cropper) cropper.destroy();
    }

    function applyCrop() {
        if (!cropper) return;
        const canvas = cropper.getCroppedCanvas({
            width: 400,
            height: 400,
            imageSmoothingQuality: 'high'
        });
        
        const base64Image = canvas.toDataURL('image/jpeg', 0.9);
        if (croppedImageInput) croppedImageInput.value = base64Image;
        
        if (avatarPreview) {
            avatarPreview.src = base64Image;
            avatarPreview.style.display = 'block';
        }
        if (document.getElementById('profileAvatarFallback')) {
            document.getElementById('profileAvatarFallback').style.display = 'none';
        }
        
        cropperModal.style.display = 'none';
        if (cropper) cropper.destroy();
        
        // Auto submit form to save picture
        const hiddenForm = document.getElementById('hiddenProfileForm');
        if (hiddenForm) {
            hiddenForm.submit();
        } else {
            console.error('hiddenProfileForm not found!');
        }
    }

    const aadhaarInput = document.querySelector('input[name="aadhaar"]');
    if (aadhaarInput) {
        aadhaarInput.addEventListener('change', function(e) {
            const fileName = e.target.files[0] ? e.target.files[0].name : 'Upload Aadhaar';
            const textElement = this.nextElementSibling.querySelector('div:nth-of-type(1)');
            const subElement = this.nextElementSibling.querySelector('div:nth-of-type(2)');
            const iconElement = this.nextElementSibling.querySelector('i');
            if(e.target.files[0]) {
                textElement.textContent = fileName;
                textElement.style.color = 'var(--primary-purple)';
                subElement.textContent = 'Ready to upload';
                iconElement.className = 'bx bxs-check-circle';
            } else {
                textElement.textContent = 'Upload Aadhaar';
                textElement.style.color = 'var(--text-dark)';
                subElement.textContent = 'Drag & drop or click';
                iconElement.className = 'bx bx-id-card';
            }
        });
    }
    
    // Check for flash success message from sessionStorage
    const flashMsg = sessionStorage.getItem('pwdSuccess');
    if (flashMsg) {
        sessionStorage.removeItem('pwdSuccess');
        const alertHtml = `
            <div id="statusAlert" class="animate-up" style="background: #F0FDF4; color: #10B981; padding: 16px; border-radius: 14px; margin-bottom: 24px; border: 1px solid #DCFCE7; transition: opacity 0.5s ease; display: flex; align-items: center; gap: 2px; font-weight: 600;">
                <i class='bx bx-check-circle' style='font-size: 20px;'></i> \${flashMsg}
            </div>`;
        const mainEl = document.querySelector('main');
        if (mainEl) mainEl.insertAdjacentHTML('afterbegin', alertHtml);
    }

    // Auto-dismiss the status alert
    const statusAlert = document.getElementById('statusAlert');
    if (statusAlert) {
        setTimeout(() => {
            statusAlert.style.opacity = '0';
            setTimeout(() => statusAlert.remove(), 500);
        }, 3000);
    }

    // Close dropdowns when clicking outside
    document.addEventListener('click', function(event) {
        const profileDropdown = document.getElementById('profileDropdown');
        const profileToggle = document.querySelector('.user-profile-pill');
        if (profileDropdown && profileDropdown.style.display === 'block') {
            if (!profileDropdown.contains(event.target) && (!profileToggle || !profileToggle.contains(event.target))) {
                profileDropdown.style.display = 'none';
            }
        }
        
        const notifDropdown = document.getElementById('notifDropdown');
        const notifToggle = document.querySelector('.icon-btn'); // The bell icon
        if (notifDropdown && notifDropdown.style.display === 'block') {
            if (!notifDropdown.contains(event.target) && !event.target.closest('.icon-btn')) {
                notifDropdown.style.display = 'none';
            }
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


    async function submitChangePassword(event) {
        event.preventDefault();
        const form = event.target;
        
        // Find alert box and submit button within the form context
        let alertBox = form.querySelector('#changePasswordAlert');
        if (!alertBox) alertBox = document.getElementById('pwdModalAlert');
        
        let btn = form.querySelector('button[type="submit"]');
        if (!btn) btn = document.getElementById('btnChangePwdSubmit');
        
        const newPwdInput = form.querySelector('input[name="new_password"]') || document.getElementById('new_password');
        const confirmPwdInput = form.querySelector('input[name="confirm_password"]') || document.getElementById('confirm_password');
        
        const newPwd = newPwdInput ? newPwdInput.value : '';
        const confirmPwd = confirmPwdInput ? confirmPwdInput.value : '';
        
        if (newPwd !== confirmPwd) {
            if (alertBox) {
                alertBox.style.display = 'flex';
                alertBox.style.background = '#FEF2F2';
                alertBox.style.color = '#EF4444';
                alertBox.style.border = '1px solid #FEE2E2';
                alertBox.innerHTML = "<i class='bx bx-error-circle' style='font-size: 20px;'></i> New passwords do not match!";
                
                alertBox.style.padding = '12px 16px';
                alertBox.style.borderRadius = '12px';
                alertBox.style.marginBottom = '20px';
                alertBox.style.alignItems = 'center';
                alertBox.style.gap = '8px';
                alertBox.style.fontSize = '14px';
                alertBox.style.fontWeight = '600';
            }
            return;
        }

        const originalBtnHTML = btn ? btn.innerHTML : 'Update Password';
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = "<i class='bx bx-loader-alt bx-spin'></i> Updating...";
        }
        if (alertBox) alertBox.style.display = 'none';

        try {
            const formData = new FormData(form);
            const response = await fetch('change-password.php', {
                method: 'POST',
                body: formData
            });
            const data = await response.json();

            if (data.status === 'success') {
                if (alertBox) {
                    alertBox.style.display = 'flex';
                    alertBox.style.background = '#F0FDF4';
                    alertBox.style.color = '#10B981';
                    alertBox.style.border = '1px solid #DCFCE7';
                    alertBox.innerHTML = "<i class='bx bx-check-circle' style='font-size: 20px;'></i> " + data.message;
                    
                    alertBox.style.padding = '12px 16px';
                    alertBox.style.borderRadius = '12px';
                    alertBox.style.marginBottom = '20px';
                    alertBox.style.alignItems = 'center';
                    alertBox.style.gap = '8px';
                    alertBox.style.fontSize = '14px';
                    alertBox.style.fontWeight = '600';
                }
                form.reset();
                sessionStorage.setItem('pwdSuccess', data.message);
                setTimeout(() => {
                    const mobileModal = document.getElementById('editProfileModal');
                    if (mobileModal) mobileModal.style.display = 'none';
                    if (typeof closeChangePasswordModal === 'function') closeChangePasswordModal();
                    window.location.reload();
                }, 1400);
            } else {
                if (alertBox) {
                    alertBox.style.display = 'flex';
                    alertBox.style.background = '#FEF2F2';
                    alertBox.style.color = '#EF4444';
                    alertBox.style.border = '1px solid #FEE2E2';
                    alertBox.innerHTML = "<i class='bx bx-error-circle' style='font-size: 20px;'></i> " + (data.message || 'Error updating password');
                    
                    alertBox.style.padding = '12px 16px';
                    alertBox.style.borderRadius = '12px';
                    alertBox.style.marginBottom = '20px';
                    alertBox.style.alignItems = 'center';
                    alertBox.style.gap = '8px';
                    alertBox.style.fontSize = '14px';
                    alertBox.style.fontWeight = '600';
                }
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = originalBtnHTML;
                }
            }
        } catch (e) {
            console.error(e);
            if (alertBox) {
                alertBox.style.display = 'flex';
                alertBox.style.background = '#FEF2F2';
                alertBox.style.color = '#EF4444';
                alertBox.style.border = '1px solid #FEE2E2';
                alertBox.innerHTML = "<i class='bx bx-error-circle' style='font-size: 20px;'></i> Network error occurred. Please try again.";
                
                alertBox.style.padding = '12px 16px';
                alertBox.style.borderRadius = '12px';
                alertBox.style.marginBottom = '20px';
                alertBox.style.alignItems = 'center';
                alertBox.style.gap = '8px';
                alertBox.style.fontSize = '14px';
                alertBox.style.fontWeight = '600';
            }
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = originalBtnHTML;
            }
        }
    }
</script>
<script src="../assets/js/renter.js?v=<?php echo time(); ?>"></script>
<script>
// Mobile specific script if needed
</script>



<!-- Mobile Nav Moved to profile_mobile.php -->


</body>
</html>

// End