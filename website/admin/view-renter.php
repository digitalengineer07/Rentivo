<?php
// admin/view-renter.php - Redesigned with SaaS UI
require_once "../db.php";
session_start();

if (!isset($_SESSION['admin'])) {
    header("Location: login.php");
    exit;
}

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    echo "Invalid renter id";
    exit;
}

/* Fetch user */
$stmt = mysqli_prepare($conn, "SELECT id, username, name, phone, email, whatsapp, room_no, profile_pic, aadhaar_file, agreement_document, agreement_expiry_date, electricity_document, electricity_upload_date, about, pending_adjustment, advance_payment, security_deposit, advance_updated_at, fixed_rent, fixed_maintenance, rent_maint_updated_at, rent_maint_updated_by, joining_date, emergency_contact_name, emergency_contact_relation, emergency_contact_phone, emergency_contact_address, onboarding_completed FROM users WHERE id = ?");

if (!$stmt) {
    die("<div style='padding:20px; background:#ffebeb; color:#d32f2f; border:1px solid #d32f2f; margin:20px;'><strong>Database Query Failed!</strong><br>Error details: " . mysqli_error($conn) . "</div>");
}

mysqli_stmt_bind_param($stmt, "i", $id);
mysqli_stmt_execute($stmt);
$res = mysqli_stmt_get_result($stmt);
$user = mysqli_fetch_assoc($res);
mysqli_stmt_close($stmt);

if (!$user) {
    echo "Resident not found";
    exit;
}

/* Calculate actual Total Outstanding dynamically */
$stmt_r1 = mysqli_prepare($conn, "SELECT IFNULL(SUM(rent_amount),0) as total FROM rent WHERE user_id = ? AND status = 'Due'");
mysqli_stmt_bind_param($stmt_r1, "i", $id);
mysqli_stmt_execute($stmt_r1);
$pure_rent_due = (float)(mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_r1))['total'] ?? 0);
mysqli_stmt_close($stmt_r1);

$stmt_r2 = mysqli_prepare($conn, "SELECT 
    IFNULL(SUM(GREATEST(0, e.amount - IFNULL(p.total_paid, 0))), 0) as elec_total, 
    IFNULL(SUM(GREATEST(0, (e.rent_amount + e.maintenance + e.extra_charges + e.dues) - GREATEST(0, IFNULL(p.total_paid, 0) - e.amount))), 0) as rent_portion_total 
FROM electricity e 
LEFT JOIN (
    SELECT bill_id, SUM(paid_amount - IF(adjustment_type = 'extra', adjustment_amount, 0)) as total_paid 
    FROM payments 
    WHERE bill_type IN ('electricity', 'elec_rent') 
    GROUP BY bill_id
) p ON p.bill_id = e.id
WHERE e.user_id = ? AND e.status IN ('Due', 'Partial')");
mysqli_stmt_bind_param($stmt_r2, "i", $id);
mysqli_stmt_execute($stmt_r2);
$r2a = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_r2));
$elec_due = (float)($r2a['elec_total'] ?? 0);
$rent_portion_due = (float)($r2a['rent_portion_total'] ?? 0);
mysqli_stmt_close($stmt_r2);

require_once __DIR__ . '/../backend/includes/accounting_store.php';
$sec_target = accounting_paise($user['security_deposit'] ?? 0) / 100;
$sec_paid = accounting_deposit_paid($conn, (int)$user['id']) / 100;
$sec_due = max(0, $sec_target - $sec_paid);
$is_fully_paid = ($sec_paid >= $sec_target && $sec_target > 0);

$total_outstanding = max(0, $pure_rent_due + $rent_portion_due + $elec_due + $sec_due - (float)($user['pending_adjustment'] ?? 0));


/* Fetch electricity records */
$stmt = mysqli_prepare($conn, "
    SELECT e.*, 
           (SELECT SUM(paid_amount - IF(adjustment_type = 'extra', adjustment_amount, 0)) FROM payments WHERE bill_type IN ('electricity', 'elec_rent') AND bill_id = e.id) as total_paid,
           (SELECT SUM(adjustment_amount) FROM payments WHERE bill_type IN ('electricity', 'elec_rent') AND bill_id = e.id) as adjustment_amount
    FROM electricity e 
    WHERE e.user_id = ? AND e.amount > 0
    ORDER BY e.id DESC
");
mysqli_stmt_bind_param($stmt, "i", $id);
mysqli_stmt_execute($stmt);
$elec_res = mysqli_stmt_get_result($stmt);
$elecs = []; while ($r = mysqli_fetch_assoc($elec_res)) $elecs[] = $r;
mysqli_stmt_close($stmt);

/* Fetch rent records (from electricity table as rent and maintenance combined) */
$stmt = mysqli_prepare($conn, "
    SELECT id, month, rent_amount, maintenance, status, source, total_paid, elec_amount FROM (
        SELECT r.id, r.month, r.rent_amount, r.maintenance, IFNULL(NULLIF(r.rent_status, ''), r.status) as status, 
               'electricity' as source,
               (SELECT SUM(paid_amount - IF(adjustment_type = 'extra', adjustment_amount, 0)) FROM payments WHERE bill_type IN ('electricity', 'elec_rent') AND bill_id = r.id) as total_paid,
               r.amount as elec_amount
        FROM electricity r 
        WHERE r.user_id = ? AND (r.rent_amount > 0 OR r.maintenance > 0)
        
        UNION ALL
        
        SELECT rt.id, rt.month, rt.rent_amount, 0 as maintenance, rt.status as status,
               'rent' as source,
               (SELECT SUM(paid_amount - IF(adjustment_type = 'extra', adjustment_amount, 0)) FROM payments WHERE bill_type = 'rent' AND bill_id = rt.id) as total_paid,
               0 as elec_amount
        FROM rent rt

        WHERE rt.user_id = ?
    ) as combined_rents
    ORDER BY STR_TO_DATE(CONCAT('1 ', month), '%d %M %Y') DESC, id DESC
");
mysqli_stmt_bind_param($stmt, "ii", $id, $id);
mysqli_stmt_execute($stmt);
$rent_res = mysqli_stmt_get_result($stmt);
$rents = []; while ($r = mysqli_fetch_assoc($rent_res)) $rents[] = $r;
mysqli_stmt_close($stmt);

// (Obsolete advance calculations removed as advance_payment is now a floating wallet)

/* Fetch detailed payment history log */
$stmt = mysqli_prepare($conn, "SELECT p.*, 'Admin' as admin_name FROM payments p WHERE p.user_id = ? ORDER BY p.id DESC");
mysqli_stmt_bind_param($stmt, "i", $id);
mysqli_stmt_execute($stmt);
$payment_res = mysqli_stmt_get_result($stmt);
$payment_history = [];
while ($r = mysqli_fetch_assoc($payment_res)) $payment_history[] = $r;
mysqli_stmt_close($stmt);

/* Fetch pending notifications count */
$stmt = mysqli_prepare($conn, "SELECT COUNT(*) as cnt FROM payment_notifications WHERE user_id = ? AND status = 'Pending'");
mysqli_stmt_bind_param($stmt, "i", $id);
mysqli_stmt_execute($stmt);
$res = mysqli_stmt_get_result($stmt);
$pending_notif_count = mysqli_fetch_assoc($res)['cnt'] ?? 0;
mysqli_stmt_close($stmt);

$admin_user = s($_SESSION['admin'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta charset="UTF-8">
    <title><?php echo htmlspecialchars($user['name']); ?> | Profile</title>
    <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=maliksync">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/admin-design-system.css">
    <style>
        @media (max-width: 1024px) {
            .dashboard-grid-70 {
                display: flex !important;
                flex-direction: column-reverse !important;
                gap: 24px !important;
            }
            .left-col, .right-col {
                width: 100% !important;
            }
        }
        @media (max-width: 768px) {
            /* .main padding and top-bar alignment are now handled globally */
            .welcome {
                text-align: center !important;
                display: flex !important;
                flex-direction: column !important;
                align-items: center !important;
                padding: 0 !important;
                margin-top: 15px !important;
            }
            .welcome .welcome-top {
                flex-direction: column !important;
                gap: 15px !important;
                width: 100% !important;
            }
            .welcome h1 { 
                font-size: 28px !important; 
                line-height: 1.2 !important;
                margin-top: 10px !important;
            }
            .avatar {
                transform: none !important;
                margin: 0 auto !important;
                position: relative !important;
                left: auto !important;
                bottom: auto !important;
            }
            .hero-profile-group {
                flex-direction: column !important;
                align-items: center !important;
                text-align: center !important;
                width: 100% !important;
                gap: 16px !important;
            }
            .hero-header-row {
                flex-direction: column !important;
                align-items: center !important;
            }
            .hero-details-text {
                justify-content: center !important;
            }
            .hero-card-padding {
                padding: 0 20px 20px 20px !important;
            }
            .right-col .panel > div:nth-child(2) {
                padding: 60px 20px 24px 20px !important;
                text-align: center !important;
            }
            .right-col .panel [style*="display: flex; flex-direction: column"] {
                align-items: center !important;
                text-align: center !important;
            }
            .btn-outline, .btn-primary {
                width: 100% !important;
                justify-content: center !important;
            }
            .back-btn-mobile {
                width: 100% !important;
                display: flex !important;
                justify-content: center !important;
            }
        }
    </style>
<link rel="stylesheet" href="../assets/css/scrollbars.css?v=1">
</head>
<body>

<?php include "sidebar.php"; ?>

<main class="main">
    <?php include 'header.php'; ?>

        <?php 
        $initials = '';
        $nameParts = explode(' ', $user['name']);
        if (isset($nameParts[0])) $initials .= strtoupper(substr($nameParts[0], 0, 1));
        if (isset($nameParts[1])) $initials .= strtoupper(substr($nameParts[1], 0, 1));
    ?>

    <!-- 1. Top Header Card -->
    <div class="panel animate-up" style="margin-bottom: 24px; padding: 32px;">
        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: nowrap; gap: 16px;">
            <div style="display: flex; gap: 16px; align-items: center;">
                <div style="display: flex; flex-direction: column; align-items: center; gap: 8px;">
                    <?php if ($user['profile_pic']): ?>
                        <div style="width: 80px; height: 80px; border-radius: 50%; background-image: url('<?= s(document_link($user['profile_pic'],(int)$user['id'],'profiles')) ?>'); background-size: cover; background-position: center; border: 2px solid #F8FAFC;"></div>
                    <?php else: ?>
                        <div style="width: 80px; height: 80px; border-radius: 50%; background: var(--bg-main); color: #624BFF; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 28px; border: 2px solid #FFFFFF; box-shadow: 0 4px 10px rgba(98, 75, 255, 0.1);"><?php echo $initials ?: '?'; ?></div>
                    <?php endif; ?>
                    <?php if (($user['status'] ?? 'active') == 'active'): ?>
                        <span style="color: #10B981; font-weight: 600; font-size: 12px; background: rgba(16, 185, 129, 0.1); padding: 4px 12px; border-radius: 20px;"><i class='bx bxs-circle' style="font-size: 8px;"></i> Active</span>
                    <?php endif; ?>
                </div>
                
                <div>
                    <h2 style="font-weight: 800; font-size: 24px; margin: 0 0 8px 0; color: var(--text-dark); display: flex; align-items: center; gap: 12px;">
                        <?php echo htmlspecialchars($user['name']); ?>
                    </h2>
                    <div style="display: flex; align-items: center; gap: 12px; color: var(--text-gray); font-size: 13px; font-weight: 500;">
                        <span style="display: flex; align-items: center; gap: 4px;"><i class='bx bx-user-circle' style="font-size: 16px;"></i> @<?php echo htmlspecialchars($user['username']); ?></span>
                        <span style="color: var(--border);">|</span> 
                        <span style="display: flex; align-items: center; gap: 4px; color: var(--primary-purple); background: rgba(98, 75, 255, 0.1); padding: 4px 10px; border-radius: 20px; font-weight: 600; font-size: 12px; white-space: nowrap;"><i class='bx bx-door-open' style="font-size: 14px;"></i> Room <?php echo htmlspecialchars($user['room_no'] ?? 'N/A'); ?></span>
                        <span style="display: flex; align-items: center; gap: 4px; color: #10B981; background: rgba(16, 185, 129, 0.1); padding: 4px 10px; border-radius: 20px; font-weight: 600; font-size: 12px; white-space: nowrap;"><i class='bx bx-id-card' style="font-size: 14px;"></i> RNT-<?php $h=md5($user['id'].'r'); $c=[chr(65+hexdec($h[0].$h[1])%26),chr(65+hexdec($h[2].$h[3])%26),hexdec($h[4])%10,hexdec($h[5])%10]; $m=["0213","2031","0123","2301","0231","2013"][hexdec($h[6])%6]; echo $c[$m[0]].$c[$m[1]].$c[$m[2]].$c[$m[3]]; ?></span>
                    </div>
                </div>
            </div>

            <div style="display: flex; gap: 6px; flex-wrap: nowrap; align-items: center; transform: translateY(-26px);">
                <a href="bill-generator.php?user_id=<?php echo $user['id']; ?>" class="btn-primary" style="padding: 8px 12px; border-radius: 8px; white-space: nowrap; font-size: 13.5px; font-weight: 500;"><i class='bx bx-plus'></i> New Bill</a>
                <a href="edit-renter.php?id=<?php echo $user['id']; ?>" class="btn-outline" style="padding: 8px 12px; border-radius: 8px; background: transparent; white-space: nowrap; font-size: 13.5px; font-weight: 500;"><i class='bx bx-edit-alt'></i> Edit Profile</a>
                <button onclick="openAgreementModal()" class="btn-outline" style="padding: 8px 12px; border-radius: 8px; background: transparent; white-space: nowrap; font-size: 13.5px; font-weight: 500;"><i class='bx bx-upload'></i> Agreement</button>
                
                <div style="position: relative; display: inline-block;">
                    <button onclick="document.getElementById('moreDropdown').style.display = document.getElementById('moreDropdown').style.display === 'flex' ? 'none' : 'flex'" class="btn-outline" style="padding: 8px 12px; border-radius: 8px; background: transparent; white-space: nowrap; font-size: 13.5px; font-weight: 500;"><i class='bx bx-dots-horizontal-rounded'></i> More</button>
                    <div id="moreDropdown" style="display: none; position: absolute; right: 0; top: calc(100% + 8px); background: var(--white); border: 1px solid var(--border); border-radius: 12px; box-shadow: 0 10px 25px rgba(0,0,0,0.1); width: 210px; z-index: 100; flex-direction: column; overflow: hidden;">
                        <button onclick="openAadhaarModal(); document.getElementById('moreDropdown').style.display='none';" style="padding: 12px 16px; text-align: left; background: none; border: none; border-bottom: 1px solid var(--border); font-size: 13px; color: var(--text-dark); cursor: pointer; display: flex; align-items: center; gap: 8px;"><i class='bx bx-id-card' style="font-size: 16px; color: #3B82F6;"></i> Aadhaar</button>
                        <button onclick="openElectricityModal(); document.getElementById('moreDropdown').style.display='none';" style="padding: 12px 16px; text-align: left; background: none; border: none; border-bottom: 1px solid var(--border); font-size: 13px; color: var(--text-dark); cursor: pointer; display: flex; align-items: center; gap: 8px;"><i class='bx bx-bolt-circle' style="font-size: 16px; color: #10B981;"></i> Electricity Bill Copy</button>
                        <a href="../onboarding-guide.php?id=<?php echo $user['id']; ?>" target="_blank" style="padding: 12px 16px; text-align: left; background: none; border: none; border-bottom: 1px solid var(--border); font-size: 13px; color: var(--text-dark); cursor: pointer; display: flex; align-items: center; gap: 8px; text-decoration: none;" onclick="document.getElementById('moreDropdown').style.display='none';"><i class='bx bx-book-open' style="font-size: 16px; color: #F59E0B;"></i> Guide</a>
                        <?php if (!$is_fully_paid && $sec_target > 0): ?>
                        <button onclick="openPaymentModal('security_deposit', <?php echo (int)$user['id']; ?>, <?php echo number_format($sec_due, 2, '.', ''); ?>, 'Security Deposit'); document.getElementById('moreDropdown').style.display='none';" style="padding: 12px 16px; text-align: left; background: none; border: none; border-bottom: 1px solid var(--border); font-size: 13px; color: #F59E0B; cursor: pointer; display: flex; align-items: center; gap: 8px;"><i class='bx bx-shield-plus' style="font-size: 16px; color: #F59E0B;"></i> Record Deposit</button>
                        <?php endif; ?>
                        <button id="resetResidentPassword" data-resident-id="<?= (int)$user['id'] ?>" data-resident-name="<?= htmlspecialchars($user['name'], ENT_QUOTES, 'UTF-8') ?>" style="padding: 12px 16px; text-align: left; background: none; border: none; font-size: 13px; color: #EF4444; cursor: pointer; display: flex; align-items: center; gap: 8px;"><i class='bx bx-lock-alt' style="font-size: 16px;"></i> Password</button>
                    </div>
                </div>
            </div>
        </div>

        <div style="display: flex; gap: 32px; align-items: center; border-top: 1px solid var(--border); padding-top: 24px; margin-top: 24px; flex-wrap: wrap;">
            <div style="display: flex; align-items: center; gap: 12px;">
                <div style="width: 36px; height: 36px; border-radius: 50%; background: rgba(98,75,255,0.08); display: flex; align-items: center; justify-content: center; color: var(--primary-purple); font-size: 18px;"><i class='bx bx-phone'></i></div>
                <div>
                    <div style="font-weight: 600; color: var(--text-dark); font-size: 13px;"><?php echo htmlspecialchars($user['phone'] ?: 'No Phone Number'); ?></div>
                </div>
            </div>
            
            <div style="width: 1px; height: 32px; background: var(--border);"></div>
            
            <div style="display: flex; align-items: center; gap: 12px;">
                <div style="width: 36px; height: 36px; border-radius: 50%; background: rgba(98,75,255,0.08); display: flex; align-items: center; justify-content: center; color: var(--primary-purple); font-size: 18px;"><i class='bx bx-envelope'></i></div>
                <div>
                    <div style="font-weight: 600; color: var(--text-dark); font-size: 13px;"><?php echo htmlspecialchars($user['email'] ?: 'No Email Address'); ?></div>
                </div>
            </div>

            <div style="width: 1px; height: 32px; background: var(--border);"></div>

            <div style="display: flex; align-items: center; gap: 12px;">
                <div style="width: 36px; height: 36px; border-radius: 50%; background: rgba(37,211,102,0.08); display: flex; align-items: center; justify-content: center; color: #25D366; font-size: 18px;"><i class='bx bxl-whatsapp'></i></div>
                <div>
                    <div style="font-weight: 600; color: var(--text-dark); font-size: 13px;"><?php echo htmlspecialchars($user['whatsapp'] ?: 'No WhatsApp'); ?></div>
                </div>
            </div>

            <?php if(!empty($user['joining_date'])): ?>
            <div style="width: 1px; height: 32px; background: var(--border);"></div>

            <div style="display: flex; align-items: center; gap: 12px;">
                <div style="width: 36px; height: 36px; border-radius: 50%; background: rgba(59,130,246,0.08); display: flex; align-items: center; justify-content: center; color: #3B82F6; font-size: 18px;"><i class='bx bx-calendar'></i></div>
                <div>
                    <div style="font-weight: 600; color: var(--text-dark); font-size: 13px;"><?php echo date('M d, Y', strtotime($user['joining_date'])); ?></div>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- 2. Middle Section -->
    <div style="display: flex; flex-direction: column; gap: 24px; margin-bottom: 24px;" class="animate-up">
        <!-- Financial Snapshot -->
        <div class="panel">
            <h4 style="font-size: 14px; color: var(--text-dark); margin-bottom: 20px; font-weight: 700; display: flex; align-items: center; gap: 8px;"><div style="width: 32px; height: 32px; background: rgba(98,75,255,0.1); color: var(--primary-purple); border-radius: 8px; display: flex; align-items: center; justify-content: center;"><i class='bx bx-wallet'></i></div> Financial Snapshot</h4>
            
              <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 24px;">
                  
                  <!-- Advance Wallet -->
                  <div style="padding: 24px; border: 1px solid var(--border); border-radius: 20px; background: var(--white); box-shadow: 0 10px 30px rgba(0,0,0,0.03); display: flex; justify-content: space-between; transition: all 0.2s ease;">
                      <div style="display: flex; gap: 16px;">
                          <div style="width: 56px; height: 56px; border-radius: 16px; background: rgba(98,75,255,0.1); display: flex; align-items: center; justify-content: center; color: var(--primary-purple); font-size: 28px; flex-shrink: 0;"><i class='bx bx-credit-card-front'></i></div>
                          <div>
                              <div style="font-weight: 800; color: var(--text-dark); font-size: 17px; margin-bottom: 6px;">Advance Wallet</div>
                              <div style="color: var(--text-gray); font-size: 13px; font-weight: 500;">Available Credit</div>
                          </div>
                      </div>
                      <div style="text-align: right;">
                          <div style="font-weight: 800; font-size: 22px; color: var(--primary-purple);">₹<?php echo format_inr($user['advance_payment'] ?? 0, 2); ?></div>
                      </div>
                  </div>
                    
                    <?php if (isset($_SESSION['success']) || isset($_SESSION['deposit_notice'])): 
                        $msg = $_SESSION['success'] ?? $_SESSION['deposit_notice'];
                        unset($_SESSION['success'], $_SESSION['deposit_notice']);
                    ?>
                        <div style="margin-bottom: 20px; padding: 14px 18px; background: #ECFDF5; color: #065F46; border: 1px solid #A7F3D0; border-radius: 12px; font-size: 14px; font-weight: 600; display: flex; align-items: center; gap: 10px;">
                            <i class='bx bx-check-circle' style="font-size: 20px; color: #10B981;"></i> <?php echo s($msg); ?>
                        </div>
                    <?php endif; ?>
                    <?php if (isset($_SESSION['error'])): 
                        $errMsg = $_SESSION['error'];
                        unset($_SESSION['error']);
                    ?>
                        <div style="margin-bottom: 20px; padding: 14px 18px; background: #FEF2F2; color: #991B1B; border: 1px solid #FECACA; border-radius: 12px; font-size: 14px; font-weight: 600; display: flex; align-items: center; gap: 10px;">
                            <i class='bx bx-error-circle' style="font-size: 20px; color: #EF4444;"></i> <?php echo s($errMsg); ?>
                        </div>
                    <?php endif; ?>
                    <!-- Security Deposit -->
                    <?php
                        $badge_color = $is_fully_paid ? '#10B981' : '#F59E0B';
                        $badge_bg = $is_fully_paid ? 'rgba(16,185,129,0.1)' : 'rgba(245,158,11,0.1)';
                    ?>
                    <div style="background: var(--white); border-radius: 20px; padding: 24px; display: flex; justify-content: space-between; border: 1px solid var(--border); box-shadow: 0 10px 30px rgba(0,0,0,0.03); transition: all 0.2s ease;">
                        <div style="display: flex; align-items: center; gap: 16px;">
                            <div style="width: 56px; height: 56px; border-radius: 16px; background: <?php echo $badge_bg; ?>; display: flex; align-items: center; justify-content: center; color: <?php echo $badge_color; ?>; font-size: 28px; flex-shrink: 0;"><i class='bx bx-lock-alt'></i></div>
                            <div>
                                <div style="font-weight: 800; color: var(--text-dark); font-size: 17px; margin-bottom: 6px;">Security Deposit</div>
                                <div style="color: var(--text-gray); font-size: 13px; font-weight: 500;">Paid: ₹<?php echo format_inr($sec_paid, 2); ?> / Target: ₹<?php echo format_inr($sec_target, 2); ?></div>
                            </div>
                        </div>
                        <div style="text-align: right;">
                            <div style="font-weight: 800; font-size: 22px; color: <?php echo $badge_color; ?>;">₹<?php echo format_inr($sec_paid, 2); ?></div>
                            <?php if ($is_fully_paid): ?>
                                <div style="margin-top: 6px;"><span style="display: inline-flex; align-items: center; gap: 4px; font-size: 12px; font-weight: 700; color: #10B981; background: rgba(16,185,129,0.1); padding: 3px 8px; border-radius: 6px;"><i class='bx bx-check-circle'></i> Fully Paid</span></div>
                            <?php elseif ($sec_target > 0): ?>
                                <div style="font-size: 12px; color: #EF4444; font-weight: 700; margin-top: 4px;">Due: ₹<?php echo format_inr($sec_due, 2); ?></div>
                                <div style="margin-top: 8px;">
                                    <button type="button" onclick="openPaymentModal('security_deposit', <?php echo (int)$user['id']; ?>, <?php echo number_format($sec_due, 2, '.', ''); ?>, 'Security Deposit')" class="btn-primary" style="padding: 6px 14px; font-size: 12px; font-weight: 600; border-radius: 8px; background: #F59E0B; border: none; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 4px 12px rgba(245, 158, 11, 0.2);">
                                        <i class='bx bx-credit-card'></i> Record Deposit
                                    </button>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                  <!-- Fixed Charges -->
                  <div style="padding: 24px; border: 1px solid var(--border); border-radius: 20px; background: var(--white); box-shadow: 0 10px 30px rgba(0,0,0,0.03); display: flex; justify-content: space-between; transition: all 0.2s ease;">
                      <div style="display: flex; gap: 16px;">
                          <div style="width: 56px; height: 56px; border-radius: 16px; background: rgba(59,130,246,0.1); display: flex; align-items: center; justify-content: center; color: #3B82F6; font-size: 28px; flex-shrink: 0;"><i class='bx bx-home'></i></div>
                          <div>
                              <div style="font-weight: 800; color: var(--text-dark); font-size: 17px; margin-bottom: 6px;">Fixed Charges</div>
                              <div style="color: var(--text-gray); font-size: 13px; font-weight: 500; line-height: 1.5;">Rent: ₹<?php echo format_inr($user['fixed_rent'] ?? 0); ?><br>Maint: ₹<?php echo format_inr($user['fixed_maintenance'] ?? 0); ?></div>
                          </div>
                      </div>
                      <div style="text-align: right;">
                          <div style="font-weight: 800; font-size: 22px; color: #3B82F6;">₹<?php echo format_inr(($user['fixed_rent'] ?? 0) + ($user['fixed_maintenance'] ?? 0), 2); ?></div>
                      </div>
                  </div>
  
                  <!-- Total Outstanding -->
                  <div style="padding: 24px; border: 1px solid var(--border); border-radius: 20px; background: var(--white); box-shadow: 0 10px 30px rgba(0,0,0,0.03); display: flex; justify-content: space-between; transition: all 0.2s ease;">
                      <div style="display: flex; gap: 16px;">
                          <div style="width: 56px; height: 56px; border-radius: 16px; background: rgba(239,68,68,0.1); display: flex; align-items: center; justify-content: center; color: #EF4444; font-size: 28px; flex-shrink: 0;"><i class='bx bx-file'></i></div>
                          <div>
                              <div style="font-weight: 800; color: var(--text-dark); font-size: 17px; margin-bottom: 6px;">Total Outstanding</div>
                              <?php if($total_outstanding > 0): ?>
                                  <div style="color: #EF4444; font-size: 13px; font-weight: 600; background: #FEF2F2; padding: 4px 10px; border-radius: 6px; display: inline-block;">Payment Due</div>
                              <?php else: ?>
                                  <div style="color: var(--text-gray); font-size: 13px; font-weight: 500;">All pending dues cleared</div>
                              <?php endif; ?>
                          </div>
                      </div>
                      <div style="text-align: right;">
                          <div style="font-weight: 800; font-size: 22px; color: <?php echo $total_outstanding > 0 ? '#EF4444' : 'var(--text-dark)'; ?>;">₹<?php echo format_inr($total_outstanding, 2); ?></div>
                      </div>
                  </div>
  
                  <!-- Payment History -->
                  <div onclick="window.location.href='payment-history.php?id=<?php echo $user['id']; ?>'" style="padding: 24px; border: 1px solid var(--border); border-radius: 20px; background: var(--white); box-shadow: 0 10px 30px rgba(0,0,0,0.03); display: flex; justify-content: space-between; cursor: pointer; transition: transform 0.15s ease, box-shadow 0.15s ease;" onmouseover="this.style.transform='translateY(-2px)'; this.style.boxShadow='0 15px 35px rgba(0,0,0,0.05)';" onmouseout="this.style.transform='none'; this.style.boxShadow='0 10px 30px rgba(0,0,0,0.03)';" onmousedown="this.style.transform='scale(0.98)'" onmouseup="this.style.transform='translateY(-2px)'">
                      <div style="display: flex; gap: 16px;">
                          <div style="width: 56px; height: 56px; border-radius: 16px; background: rgba(98,75,255,0.1); display: flex; align-items: center; justify-content: center; color: var(--primary-purple); font-size: 28px; flex-shrink: 0;"><i class='bx bx-history'></i></div>
                          <div>
                              <div style="font-weight: 800; color: var(--text-dark); font-size: 17px; margin-bottom: 6px;">Payment History</div>
                              <div style="color: var(--text-gray); font-size: 13px; font-weight: 500;"><?php echo count($payment_history); ?> transactions</div>
                          </div>
                      </div>
                      <div style="text-align: right;">
                          <div style="font-weight: 800; font-size: 22px; color: var(--primary-purple);">
                              <?php 
                              $total_paid = array_sum(array_column($payment_history, 'paid_amount'));
                              echo '₹' . format_inr($total_paid, 2); 
                              ?>
                          </div>
                      </div>
                  </div>
                  </div>
              </div>
        </div>
        
        <?php if(!empty($user['about'])): ?>
        <!-- Admin Notes -->
        <div class="panel">
            <h4 style="font-size: 14px; color: var(--text-dark); margin-bottom: 16px; font-weight: 700; display: flex; align-items: center; gap: 8px;"><div style="width: 32px; height: 32px; background: rgba(98,75,255,0.1); color: var(--primary-purple); border-radius: 8px; display: flex; align-items: center; justify-content: center;"><i class='bx bx-note'></i></div> Admin Notes</h4>
            <p style="font-size: 14px; line-height: 1.6; color: var(--text-dark); margin: 0;"><?php echo nl2br(htmlspecialchars($user['about'])); ?></p>
        </div>
        <?php endif; ?>

        <?php if(!empty($user['emergency_contact_name'])): ?>
        <!-- Emergency Contact -->
        <div class="panel">
            <h4 style="font-size: 14px; color: var(--text-dark); margin-bottom: 20px; font-weight: 700; display: flex; align-items: center; gap: 8px;"><div style="width: 32px; height: 32px; background: rgba(239,68,68,0.1); color: #EF4444; border-radius: 8px; display: flex; align-items: center; justify-content: center;"><i class='bx bx-plus-medical'></i></div> Emergency Contact</h4>
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                <!-- Contact Name Box -->
                <div style="padding: 16px; background: var(--bg-main); border: 1px solid #F1F5F9; border-radius: 16px; transition: all 0.2s ease;">
                    <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 8px;">
                        <i class='bx bx-user' style="color: var(--text-gray); font-size: 16px;"></i>
                        <div style="font-size: 12px; color: var(--text-gray); font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;">Contact Name</div>
                    </div>
                    <div style="font-size: 15px; color: var(--text-dark); font-weight: 600;"><?php echo htmlspecialchars($user['emergency_contact_name']); ?></div>
                </div>
                
                <!-- Relationship Box -->
                <div style="padding: 16px; background: var(--bg-main); border: 1px solid #F1F5F9; border-radius: 16px; transition: all 0.2s ease;">
                    <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 8px;">
                        <i class='bx bx-group' style="color: var(--text-gray); font-size: 16px;"></i>
                        <div style="font-size: 12px; color: var(--text-gray); font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;">Relationship</div>
                    </div>
                    <div style="font-size: 15px; color: var(--text-dark); font-weight: 600;"><?php echo htmlspecialchars($user['emergency_contact_relation'] ?: 'N/A'); ?></div>
                </div>

                <!-- Phone Box -->
                <div style="padding: 16px; background: var(--bg-main); border: 1px solid #F1F5F9; border-radius: 16px; transition: all 0.2s ease;">
                    <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 8px;">
                        <i class='bx bx-phone' style="color: var(--text-gray); font-size: 16px;"></i>
                        <div style="font-size: 12px; color: var(--text-gray); font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;">Phone Number</div>
                    </div>
                    <div style="font-size: 15px; color: var(--text-dark); font-weight: 600;"><?php echo htmlspecialchars($user['emergency_contact_phone'] ?: 'N/A'); ?></div>
                </div>

                <!-- Address Box -->
                <div style="padding: 16px; background: var(--bg-main); border: 1px solid #F1F5F9; border-radius: 16px; transition: all 0.2s ease;">
                    <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 8px;">
                        <i class='bx bx-map' style="color: var(--text-gray); font-size: 16px;"></i>
                        <div style="font-size: 12px; color: var(--text-gray); font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;">Address</div>
                    </div>
                    <div style="font-size: 15px; color: var(--text-dark); font-weight: 600; line-height: 1.4;"><?php echo htmlspecialchars($user['emergency_contact_address'] ?: 'N/A'); ?></div>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- 3. History Section (2 columns) -->
    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 24px; margin-bottom: 24px;" class="animate-up">
        <!-- Utility History -->
        <div class="panel">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
                <h4 style="font-size: 14px; color: var(--text-dark); margin: 0; font-weight: 700;">Utility History</h4>
                <span style="background: rgba(98, 75, 255, 0.1); color: var(--primary-purple); padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 600;"><?php echo count($elecs); ?> Records</span>
            </div>
            
            <div class="table-responsive">
                <table style="width: 100%; border-collapse: collapse;">
                    <thead>
                        <tr>
                            <th style="padding: 12px 8px; text-align: left; font-size: 11px; color: var(--text-gray); text-transform: uppercase;">Month</th>
                            <th style="padding: 12px 8px; text-align: left; font-size: 11px; color: var(--text-gray); text-transform: uppercase;">Units</th>
                            <th style="padding: 12px 8px; text-align: left; font-size: 11px; color: var(--text-gray); text-transform: uppercase;">Amount</th>
                            <th style="padding: 12px 8px; text-align: left; font-size: 11px; color: var(--text-gray); text-transform: uppercase;">Status</th>
                            <th style="padding: 12px 8px; text-align: left; font-size: 11px; color: var(--text-gray); text-transform: uppercase;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($elecs)): ?>
                            <tr><td colspan="5" style="text-align: center; padding: 20px; color: var(--text-gray); font-size: 13px;">No utility records.</td></tr>
                        <?php else: ?>
                            <?php $shown_elecs = array_slice($elecs, 0, 3); foreach ($shown_elecs as $e): ?>
                            <tr style="border-bottom: 1px solid var(--border);">
                                <td style="padding: 12px 8px; font-weight: 600; font-size: 12px; color: var(--text-dark);"><?php echo htmlspecialchars($e['month']); ?></td>
                                <td style="padding: 12px 8px; font-size: 12px; color: var(--text-gray);"><?php echo htmlspecialchars($e['units_consumed'] ?? ($e['current_reading'] - $e['previous_reading'])); ?> Units</td>
                                <td style="padding: 12px 8px; font-weight: 700; font-size: 12px; color: var(--text-dark);">₹<?php echo format_inr($e['amount'], 2); ?></td>
                                <td style="padding: 12px 8px;"><span style="font-size: 10px; font-weight: 600; padding: 4px 8px; border-radius: 4px; <?php echo $e['status'] == 'Paid' ? 'color: #10B981; background: rgba(16,185,129,0.1);' : ($e['status'] == 'Partial' ? 'color: #F59E0B; background: rgba(245,158,11,0.1);' : 'color: #EF4444; background: rgba(239,68,68,0.1);'); ?>"><?php echo $e['status']; ?></span></td>
                                <td style="padding: 12px 8px;">
                                    <?php $remaining = max(0, $e['amount'] - $e['total_paid']); ?>
                                      <?php if ($e['status'] === 'Paid' || $remaining <= 0): ?>
                                          <span style="color: #10B981; font-weight: 700; font-size: 11px;"><i class='bx bx-check-circle'></i> Paid</span>
                                      <?php else: ?>
                                          <span style="color: var(--text-gray); font-size: 11px; font-weight: 600;">Due</span>
                                      <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <div style="margin-top: 16px; padding-top: 16px;">
                <a href="user-history.php?id=<?php echo $id; ?>" style="color: var(--primary-purple); font-size: 12px; font-weight: 600; text-decoration: none; display: flex; align-items: center; gap: 4px;">View All History <i class='bx bx-right-arrow-alt'></i></a>
            </div>
        </div>

        <!-- Rent History -->
        <div class="panel">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
                <h4 style="font-size: 14px; color: var(--text-dark); margin: 0; font-weight: 700;">Rent + Main. History</h4>
                <span style="background: rgba(98, 75, 255, 0.1); color: var(--primary-purple); padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 600;"><?php echo count($rents); ?> Records</span>
            </div>
            
            <div class="table-responsive">
                <table style="width: 100%; border-collapse: collapse;">
                    <thead>
                        <tr>
                            <th style="padding: 12px 8px; text-align: left; font-size: 11px; color: var(--text-gray); text-transform: uppercase;">Month</th>
                            <th style="padding: 12px 8px; text-align: left; font-size: 11px; color: var(--text-gray); text-transform: uppercase;">Details</th>
                            <th style="padding: 12px 8px; text-align: left; font-size: 11px; color: var(--text-gray); text-transform: uppercase;">Total</th>
                            <th style="padding: 12px 8px; text-align: left; font-size: 11px; color: var(--text-gray); text-transform: uppercase;">Status</th>
                            <th style="padding: 12px 8px; text-align: left; font-size: 11px; color: var(--text-gray); text-transform: uppercase;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($rents)): ?>
                            <tr><td colspan="5" style="text-align: center; padding: 20px; color: var(--text-gray); font-size: 13px;">No rent records.</td></tr>
                        <?php else: ?>
                            <?php $shown_rents = array_slice($rents, 0, 3); foreach ($shown_rents as $r): ?>
                            <tr style="border-bottom: 1px solid var(--border);">
                                <td style="padding: 12px 8px; font-weight: 600; font-size: 12px; color: var(--text-dark);"><?php echo htmlspecialchars($r['month']); ?></td>
                                <td style="padding: 12px 8px; font-size: 10px; color: var(--text-gray);">Rent: ₹<?php echo format_inr($r['rent_amount']); ?><br>Maint: ₹<?php echo format_inr($r['maintenance']); ?></td>
                                <td style="padding: 12px 8px; font-weight: 700; font-size: 12px; color: var(--text-dark);">₹<?php echo format_inr($r['rent_amount'] + $r['maintenance'], 2); ?></td>
                                <td style="padding: 12px 8px;"><span style="font-size: 10px; font-weight: 600; padding: 4px 8px; border-radius: 4px; <?php echo $r['status'] == 'Paid' ? 'color: #10B981; background: rgba(16,185,129,0.1);' : ($r['status'] == 'Partial' ? 'color: #F59E0B; background: rgba(245,158,11,0.1);' : 'color: #EF4444; background: rgba(239,68,68,0.1);'); ?>"><?php echo $r['status']; ?></span></td>
                                <td style="padding: 12px 8px;">
                                    <?php 
                                        $rent_paid_so_far = ($r['source'] == 'electricity') ? max(0, $r['total_paid'] - $r['elec_amount']) : $r['total_paid'];
                                        $remaining = max(0, ($r['rent_amount'] + $r['maintenance']) - $rent_paid_so_far); 
                                    ?>
                                      <?php if ($r['status'] === 'Paid' || $remaining <= 0): ?>
                                          <span style="color: #10B981; font-weight: 700; font-size: 11px;"><i class='bx bx-check-circle'></i> Paid</span>
                                      <?php else: ?>
                                          <span style="color: var(--text-gray); font-size: 11px; font-weight: 600;">Due</span>
                                      <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>


    <!-- 4. Documents Section -->
    <div class="panel animate-up" style="margin-bottom: 24px;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
            <h4 style="font-size: 14px; color: var(--text-dark); margin: 0; font-weight: 700; display: flex; align-items: center; gap: 8px;"><div style="width: 32px; height: 32px; background: rgba(98,75,255,0.1); color: var(--primary-purple); border-radius: 8px; display: flex; align-items: center; justify-content: center;"><i class='bx bx-file'></i></div> Documents</h4>
            <button type="button" onclick="document.getElementById('uploadElecModal').style.display='flex'" style="background: linear-gradient(135deg, #10B981, #059669); color: white; border: none; padding: 8px 16px; border-radius: 10px; font-size: 13px; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 6px; box-shadow: 0 4px 12px rgba(16, 185, 129, 0.2); transition: all 0.2s ease;"><i class='bx bx-upload'></i> Upload Electricity Bill Copy</button>
        </div>
        
        <div style="display: flex; gap: 24px; flex-wrap: wrap;">
            <?php if (!empty($user['aadhaar_file'])): ?>
            <div style="flex: 1; min-width: 280px; display: flex; align-items: center; justify-content: space-between; padding: 16px 20px; background: var(--bg-main); border: 1px solid var(--border); border-radius: 12px; transition: all 0.2s ease;">
                <div style="display: flex; align-items: center; gap: 16px;">
                    <div style="width: 48px; height: 48px; background: rgba(59, 130, 246, 0.1); color: #3B82F6; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 24px;">
                        <i class='bx bx-id-card'></i>
                    </div>
                    <div>
                        <div style="font-weight: 600; color: var(--text-dark); font-size: 14px; margin-bottom: 4px;">Aadhaar Card</div>
                        <div style="font-size: 12px; color: var(--text-gray);">Identity Proof</div>
                    </div>
                </div>
                <div style="display: flex; gap: 8px;">
                    <a href="<?= s(document_link($user['aadhaar_file'],(int)$user['id'],'aadhaar','admin/download.php')) ?>" target="_blank" style="width: 36px; height: 36px; border-radius: 8px; background: var(--white); border: 1px solid var(--border); color: var(--text-dark); display: flex; align-items: center; justify-content: center; text-decoration: none; transition: all 0.2s ease;"><i class='bx bx-show'></i></a>
                    <form method="post" action="delete-doc.php" style="margin:0"><input type="hidden" name="type" value="aadhaar"><input type="hidden" name="user_id" value="<?php echo (int)$user['id']; ?>"><input type="hidden" name="csrf" value="<?php echo getCsrfToken(); ?>"><button type="submit" aria-label="Delete document" onclick="return confirm('Delete this Aadhaar document?');" style="width: 36px; height: 36px; border-radius: 8px; background: var(--white); border: 1px solid var(--border); color: #EF4444; display: flex; align-items: center; justify-content: center; text-decoration: none; transition: all 0.2s ease;"><i class="bx bx-trash"></i></button></form>
                </div>
            </div>
            <?php endif; ?>

            <?php if (!empty($user['agreement_document'])): ?>
            <div style="flex: 1; min-width: 280px; display: flex; align-items: center; justify-content: space-between; padding: 16px 20px; background: var(--bg-main); border: 1px solid var(--border); border-radius: 12px; transition: all 0.2s ease;">
                <div style="display: flex; align-items: center; gap: 16px;">
                    <div style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.1); color: #10B981; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 24px;">
                        <i class='bx bx-file-blank'></i>
                    </div>
                    <div>
                        <div style="font-weight: 600; color: var(--text-dark); font-size: 14px; margin-bottom: 4px;">Rental Agreement</div>
                        <div style="font-size: 12px; color: var(--text-gray);">Signed Document</div>
                    </div>
                </div>
                <div style="display: flex; gap: 8px;">
                    <a href="<?= s(document_link($user['agreement_document'],(int)$user['id'],'agreements','admin/download-agreement.php')) ?>" target="_blank" style="width: 36px; height: 36px; border-radius: 8px; background: var(--white); border: 1px solid var(--border); color: var(--text-dark); display: flex; align-items: center; justify-content: center; text-decoration: none; transition: all 0.2s ease;"><i class='bx bx-show'></i></a>
                    <form method="post" action="delete-doc.php" style="margin:0"><input type="hidden" name="type" value="agreement"><input type="hidden" name="user_id" value="<?php echo (int)$user['id']; ?>"><input type="hidden" name="csrf" value="<?php echo getCsrfToken(); ?>"><button type="submit" aria-label="Delete document" onclick="return confirm('Delete this Agreement?');" style="width: 36px; height: 36px; border-radius: 8px; background: var(--white); border: 1px solid var(--border); color: #EF4444; display: flex; align-items: center; justify-content: center; text-decoration: none; transition: all 0.2s ease;"><i class="bx bx-trash"></i></button></form>
                </div>
            </div>
            <?php endif; ?>

            <?php if (!empty($user['electricity_document'])): ?>
            <div style="flex: 1; min-width: 280px; display: flex; align-items: center; justify-content: space-between; padding: 16px 20px; background: var(--bg-main); border: 1px solid var(--border); border-radius: 12px; transition: all 0.2s ease;">
                <div style="display: flex; align-items: center; gap: 16px;">
                    <div style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.1); color: #10B981; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 24px;">
                        <i class='bx bx-bolt-circle'></i>
                    </div>
                    <div>
                        <div style="font-weight: 600; color: var(--text-dark); font-size: 14px; margin-bottom: 4px;">Electricity Bill Copy</div>
                        <div style="font-size: 12px; color: var(--text-gray);">Utility Document</div>
                    </div>
                </div>
                <div style="display: flex; gap: 8px;">
                    <a href="<?= s(document_link($user['electricity_document'],(int)$user['id'],'documents','admin/download.php')) ?>" target="_blank" style="width: 36px; height: 36px; border-radius: 8px; background: var(--white); border: 1px solid var(--border); color: var(--text-dark); display: flex; align-items: center; justify-content: center; text-decoration: none; transition: all 0.2s ease;"><i class='bx bx-show'></i></a>
                    <form method="post" action="delete-doc.php" style="margin:0"><input type="hidden" name="type" value="electricity"><input type="hidden" name="user_id" value="<?php echo (int)$user['id']; ?>"><input type="hidden" name="csrf" value="<?php echo getCsrfToken(); ?>"><button type="submit" aria-label="Delete document" onclick="return confirm('Delete this Electricity document?');" style="width: 36px; height: 36px; border-radius: 8px; background: var(--white); border: 1px solid var(--border); color: #EF4444; display: flex; align-items: center; justify-content: center; text-decoration: none; transition: all 0.2s ease;"><i class="bx bx-trash"></i></button></form>
                </div>
            </div>
            <?php endif; ?>

            <?php if (empty($user['aadhaar_file']) && empty($user['agreement_document']) && empty($user['electricity_document'])): ?>
            <div style="width: 100%; padding: 32px 16px; text-align: center; border: 1px dashed var(--border); border-radius: 12px; color: var(--text-gray); font-size: 13px; background: transparent;">
                <i class='bx bx-folder-open' style="font-size: 32px; margin-bottom: 12px; color: var(--text-gray);"></i><br>
                No documents uploaded yet
            </div>
            <?php endif; ?>
        </div>
    </div>
</main>
    <!-- Upload Electricity Bill Modal -->
    <div id="uploadElecModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 9999; align-items: center; justify-content: center; padding: 20px; backdrop-filter: blur(8px);">
        <div class="panel animate-up" style="max-width: 460px; width: 100%; padding: 36px; background: var(--white); border-radius: 24px; box-shadow: 0 25px 60px rgba(0,0,0,0.3); position: relative;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px;">
                <h3 style="font-size: 20px; font-weight: 800; color: var(--text-dark); margin: 0; display: flex; align-items: center; gap: 12px;">
                    <div style="width: 44px; height: 44px; background: rgba(16, 185, 129, 0.1); color: #10B981; border-radius: 14px; display: flex; align-items: center; justify-content: center; font-size: 24px;"><i class='bx bx-bolt-circle'></i></div>
                    Upload Electricity Bill
                </h3>
                <button type="button" onclick="document.getElementById('uploadElecModal').style.display='none'" style="background: none; border: none; font-size: 24px; color: var(--text-gray); cursor: pointer;"><i class='bx bx-x'></i></button>
            </div>
            <form action="upload-electricity-doc.php" method="POST" enctype="multipart/form-data">
                  <input type="hidden" name="csrf" value="<?php echo getCsrfToken(); ?>">
                <input type="hidden" name="user_id" value="<?php echo (int)$user['id']; ?>">
                <div style="margin-bottom: 24px;">
                    <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-dark); margin-bottom: 8px;">Select Electricity Bill Copy (PDF, PNG, JPG)</label>
                    <input type="file" name="electricity_file" accept=".pdf,.png,.jpg,.jpeg" required style="width: 100%; padding: 14px; border: 1px dashed var(--border); border-radius: 14px; background: var(--bg-main); font-size: 14px; box-sizing: border-box;">
                    <div style="font-size: 12px; color: var(--text-gray); margin-top: 8px; display: flex; align-items: center; gap: 6px;"><i class='bx bx-shield-check' style="color: #10B981; font-size: 16px;"></i> Secure encrypted upload channel (Max 200MB)</div>
                </div>
                <div style="display: flex; justify-content: flex-end; gap: 12px;">
                    <button type="button" onclick="document.getElementById('uploadElecModal').style.display='none'" style="padding: 12px 20px; background: var(--bg-main); color: var(--text-dark); border: none; border-radius: 12px; font-weight: 600; cursor: pointer;">Cancel</button>
                    <button type="submit" style="padding: 12px 24px; background: linear-gradient(135deg, #10B981, #059669); color: white; border: none; border-radius: 12px; font-weight: 700; cursor: pointer; display: flex; align-items: center; gap: 8px; box-shadow: 0 8px 16px rgba(16, 185, 129, 0.25);"><i class='bx bx-upload'></i> Upload Document</button>
                </div>
            </form>
        </div>
    </div>
    <!-- Password Reset Modal -->
    <div id="passwordModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.8); z-index: 9999; align-items: center; justify-content: center; padding: 20px;">
        <div class="panel animate-up" style="max-width: 400px; width: 100%; padding: 32px; background: var(--white);">
            <div style="text-align: center; margin-bottom: 24px;">
                <div style="width: 64px; height: 64px; background: rgba(239, 68, 68, 0.1); border-radius: 16px; display: flex; align-items: center; justify-content: center; margin: 0 auto 16px;">
                    <i class='bx bx-lock-alt' style="font-size: 32px; color: #EF4444;"></i>
                </div>
                <h3 style="font-size: 20px; font-weight: 800; color: var(--text-dark);">Reset Password</h3>
                <p id="resetUsername" style="color: var(--text-gray); font-size: 14px; margin-top: 4px;">Set a new password</p>
            </div>
            
            <input type="hidden" id="resetUserId">
            <div class="form-group" style="margin-bottom: 24px;">
                <label>New Password</label>
                <input type="text" id="newPasswordInput" required style="width: 100%; padding: 10px; border: 1px solid var(--border); border-radius: 8px;">
            </div>
            
            <div style="display: grid; grid-template-columns: 1fr 1.5fr; gap: 12px;">
                <button type="button" onclick="closePasswordModal()" class="btn-outline" style="justify-content: center;">Cancel</button>
                <button type="button" onclick="submitPasswordReset()" class="btn-primary" style="justify-content: center; background: #EF4444; border-color: #EF4444;">Update Password</button>
            </div>
        </div>
    </div>

    <!-- Agreement Upload Modal -->
    <div id="agreementModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.8); z-index: 9999; align-items: center; justify-content: center; padding: 20px;">
        <div class="panel animate-up" style="max-width: 400px; width: 100%; padding: 32px; background: var(--white);">
            <div style="text-align: center; margin-bottom: 24px;">
                <div style="width: 64px; height: 64px; background: rgba(16, 185, 129, 0.1); border-radius: 16px; display: flex; align-items: center; justify-content: center; margin: 0 auto 16px;">
                    <i class='bx bx-file' style="font-size: 32px; color: #10B981;"></i>
                </div>
                <h3 style="font-size: 20px; font-weight: 800; color: var(--text-dark);">Rental Agreement</h3>
                <p style="color: var(--text-gray); font-size: 14px; margin-top: 4px;">Upload new agreement for <?php echo htmlspecialchars($user['name']); ?></p>
            </div>
            
            <form action="upload-agreement.php" method="POST" enctype="multipart/form-data">
                  <input type="hidden" name="csrf" value="<?php echo getCsrfToken(); ?>">
                <input type="hidden" name="user_id" value="<?php echo $id; ?>">
                
                <div class="form-group" style="margin-bottom: 20px;">
                    <label>Select Document (PDF, PNG, JPG)</label>
                    <input type="file" name="agreement_file" accept=".pdf, .png, .jpg, .jpeg" required style="width: 100%; padding: 8px; border: 1px solid var(--border); border-radius: 8px;">
                    <small style="color: var(--text-gray); font-size: 11px;">Max size: 200MB</small>
                </div>

                <div class="form-group" style="margin-bottom: 24px;">
                    <label>Expiry Date (Optional)</label>
                    <input type="date" name="expiry_date" value="<?php echo $user['agreement_expiry_date']; ?>" style="width: 100%;">
                </div>
                
                <div style="display: grid; grid-template-columns: 1fr 1.5fr; gap: 12px;">
                    <button type="button" onclick="closeAgreementModal()" class="btn-outline" style="justify-content: center;">Cancel</button>
                    <button type="submit" class="btn-primary" style="justify-content: center; background: #10B981;">Upload Document</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Aadhaar Upload Modal -->
    <div id="aadhaarModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.8); z-index: 9999; align-items: center; justify-content: center; padding: 20px;">
        <div class="panel animate-up" style="max-width: 400px; width: 100%; padding: 32px; background: var(--white);">
            <div style="text-align: center; margin-bottom: 24px;">
                <div style="width: 64px; height: 64px; background: rgba(59, 130, 246, 0.1); border-radius: 16px; display: flex; align-items: center; justify-content: center; margin: 0 auto 16px;">
                    <i class='bx bx-id-card' style="font-size: 32px; color: #3B82F6;"></i>
                </div>
                <h3 style="font-size: 20px; font-weight: 800; color: var(--text-dark);">Identity Proof</h3>
                <p style="color: var(--text-gray); font-size: 14px; margin-top: 4px;">Upload Aadhaar for <?php echo htmlspecialchars($user['name']); ?></p>
            </div>
            
            <form action="upload-aadhaar.php" method="POST" enctype="multipart/form-data">
                  <input type="hidden" name="csrf" value="<?php echo getCsrfToken(); ?>">
                <input type="hidden" name="user_id" value="<?php echo $id; ?>">
                
                <div class="form-group" style="margin-bottom: 24px;">
                    <label>Select Document (PDF, PNG, JPG)</label>
                    <input type="file" name="aadhaar_file" accept=".pdf, .png, .jpg, .jpeg" required style="width: 100%; padding: 8px; border: 1px solid var(--border); border-radius: 8px;">
                    <small style="color: var(--text-gray); font-size: 11px;">Max size: 200MB</small>
                </div>
                
                <div style="display: grid; grid-template-columns: 1fr 1.5fr; gap: 12px;">
                    <button type="button" onclick="closeAadhaarModal()" class="btn-outline" style="justify-content: center;">Cancel</button>
                    <button type="submit" class="btn-primary" style="justify-content: center; background: #3B82F6; border: none;">Upload Document</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Electricity Bill Copy Upload Modal -->
    <div id="electricityModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.8); z-index: 9999; align-items: center; justify-content: center; padding: 20px;">
        <div class="panel animate-up" style="max-width: 400px; width: 100%; padding: 32px; background: var(--white);">
            <div style="text-align: center; margin-bottom: 24px;">
                <div style="width: 64px; height: 64px; background: rgba(16, 185, 129, 0.1); border-radius: 16px; display: flex; align-items: center; justify-content: center; margin: 0 auto 16px;">
                    <i class='bx bx-bolt-circle' style="font-size: 32px; color: #10B981;"></i>
                </div>
                <h3 style="font-size: 20px; font-weight: 800; color: var(--text-dark);">Electricity Bill Copy</h3>
                <p style="color: var(--text-gray); font-size: 14px; margin-top: 4px;">Upload Electricity Document for <?php echo htmlspecialchars($user['name']); ?></p>
            </div>
            
            <form action="upload-electricity-doc.php" method="POST" enctype="multipart/form-data">
                  <input type="hidden" name="csrf" value="<?php echo getCsrfToken(); ?>">
                <input type="hidden" name="user_id" value="<?php echo $id; ?>">
                
                <div class="form-group" style="margin-bottom: 24px;">
                    <label>Select Document (PDF, PNG, JPG)</label>
                    <input type="file" name="electricity_file" accept=".pdf, .png, .jpg, .jpeg" required style="width: 100%; padding: 8px; border: 1px solid var(--border); border-radius: 8px;">
                    <small style="color: var(--text-gray); font-size: 11px;">Max size: 200MB (Verified Secure Upload)</small>
                </div>
                
                <div style="display: grid; grid-template-columns: 1fr 1.5fr; gap: 12px;">
                    <button type="button" onclick="closeElectricityModal()" class="btn-outline" style="justify-content: center;">Cancel</button>
                    <button type="submit" class="btn-primary" style="justify-content: center; background: #10B981; border: none;">Upload Document</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Payment Mode Modal -->
    <div id="paymentModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(15, 23, 42, 0.6); backdrop-filter: blur(4px); z-index: 9999; align-items: center; justify-content: center; padding: 20px;">
        <div class="panel animate-up" style="max-width: 650px; width: 100%; padding: 32px; background: var(--white); box-shadow: 0 20px 40px rgba(0,0,0,0.1); border-radius: 20px;">
            <div style="display: flex; align-items: center; gap: 16px; margin-bottom: 24px; border-bottom: 1px solid #E2E8F0; padding-bottom: 16px;">
                <div style="width: 48px; height: 48px; background: #ECFDF5; border-radius: 12px; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                    <i class='bx bx-credit-card' style="font-size: 24px; color: #10B981;"></i>
                </div>
                <div>
                    <h3 style="font-size: 18px; font-weight: 800; color: var(--text-dark); margin: 0;">Record Payment</h3>
                    <p id="paymentBillInfo" style="color: var(--text-gray); font-size: 13px; margin: 4px 0 0 0;">Select payment method and amount.</p>
                </div>
            </div>
            
            <form action="mark-paid.php" method="POST" id="formMarkPaid">
            <input type="hidden" name="payment_request_id" value="<?php echo payment_form_nonce(); ?>">
            <input type="hidden" name="return_url" value="view-renter.php?id=<?php echo (int)$user['id']; ?>">
                <?php if ($pending_notif_count > 0): ?>
                <div style="margin-bottom: 20px; padding: 12px; background: #FEF2F2; color: #DC2626; border: 1px solid #FCA5A5; border-radius: 8px; font-size: 13px; font-weight: 600;">
                    ⚠️ This user has <?php echo $pending_notif_count; ?> pending payment notifications! Check the <a href="payment-verifications.php" target="_blank" style="color: #991B1B; text-decoration: underline;">verifications page</a> before adding a manual payment to avoid duplication.
                </div>
                <?php endif; ?>
                
                <input type="hidden" name="csrf" value="<?php echo getCsrfToken(); ?>">
                <input type="hidden" name="id" id="paymentBillId">
                <input type="hidden" name="type" id="paymentBillType">
                <input type="hidden" name="bill_amount" id="paymentBillAmount">
                
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 24px;">
                    <div>
                        <div class="form-group" style="margin-bottom: 20px;">
                            <label style="font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-gray); margin-bottom: 8px; display: block;">Payment Mode</label>
                            <select name="payment_mode" id="paymentMode" required onchange="handlePaymentModeChange()" style="width: 100%; padding: 12px 16px; border: 1px solid var(--border); border-radius: 10px; font-size: 14px; font-weight: 500; color: var(--text-dark); background: var(--bg-main); transition: all 0.2s; outline: none;">
                                <option value="Online">Online</option>
                                <option value="Cash">Cash</option>
                                <option value="UPI">UPI</option>
                                <option value="Bank Transfer">Bank Transfer</option>
                            </select>
                        </div>
                        
                        <div class="form-group" style="margin-bottom: 20px;">
                            <label style="font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-gray); margin-bottom: 8px; display: block;">Amount Paid</label>
                            <div style="position: relative; display: flex; align-items: center;">
                                <span style="position: absolute; left: 16px; font-size: 15px; color: #94A3B8; font-weight: 600; pointer-events: none;">₹</span>
                                <input type="number" step="0.01" name="paid_amount" id="paidAmountInput" placeholder="Enter amount" required style="width: 100%; padding: 12px 16px 12px 40px; border: 1px solid var(--border); border-radius: 10px; font-size: 15px; font-weight: 600; color: var(--text-dark); background: var(--bg-main); transition: all 0.2s; outline: none;">
                            </div>
                            <small style="color: #94A3B8; font-size: 12px; display: block; margin-top: 6px;">Partial payments are allowed.</small>
                        </div>
                    </div>
                    
                    <div>
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 20px;">
                            <div class="form-group">
                                <label style="font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-gray); margin-bottom: 8px; display: block;">Date</label>
                                <input type="date" name="payment_date" id="paymentDateInput" required style="width: 100%; padding: 11px 12px; border: 1px solid var(--border); border-radius: 10px; font-size: 14px; font-weight: 500; color: var(--text-dark); background: var(--bg-main); outline: none;">
                            </div>
                            <div class="form-group">
                                <label style="font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-gray); margin-bottom: 8px; display: block;">Time</label>
                                <input type="time" name="payment_time" id="paymentTimeInput" required style="width: 100%; padding: 11px 12px; border: 1px solid var(--border); border-radius: 10px; font-size: 14px; font-weight: 500; color: var(--text-dark); background: var(--bg-main); outline: none;">
                            </div>
                        </div>

                        <div class="form-group" id="cashReceiverGroup" style="display: none; margin-bottom: 20px;">
                            <label style="font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-gray); margin-bottom: 8px; display: block;">Cash Received By</label>
                            <div style="display: flex; align-items: center; gap: 10px; padding: 11px 16px; border: 1px solid var(--border); border-radius: 10px; background: var(--bg-main);">
                                <i class='bx bx-user' style="color: #6366F1; font-size: 18px;"></i>
                                <span style="font-size: 15px; font-weight: 600; color: var(--text-dark);"><?php echo htmlspecialchars($admin_user); ?></span>
                            </div>
                        </div>
                    </div>
                </div>

                <div style="display: flex; justify-content: flex-end; gap: 16px; margin-top: 12px; padding-top: 24px; border-top: 1px solid #E2E8F0;">
                    <button type="button" onclick="closePaymentModal()" class="btn-outline" style="padding: 12px 28px; border-radius: 10px; font-weight: 600; color: var(--text-gray); border-color: var(--border);">Cancel</button>
                    <button type="submit" class="btn-primary" style="background: #10B981; padding: 12px 28px; border-radius: 10px; font-weight: 600; border: none;">Confirm Payment</button>
                </div>
            </form>
        </div>
    </div>

<script>
    let currentResetId = null;

    document.getElementById('resetResidentPassword')?.addEventListener('click', function () {
        resetPassword(Number(this.dataset.residentId), this.dataset.residentName);
        document.getElementById('moreDropdown').style.display = 'none';
    });

    function resetPassword(id, name) {
        currentResetId = id;
        document.getElementById('resetUserId').value = id;
        document.getElementById('resetUsername').textContent = `Set a new password for ${name}`;
        document.getElementById('newPasswordInput').value = "123456";
        document.getElementById('passwordModal').style.display = 'flex';
    }

    function closePasswordModal() {
        document.getElementById('passwordModal').style.display = 'none';
        currentResetId = null;
    }

    async function submitPasswordReset() {
        const id = document.getElementById('resetUserId').value;
        const newPass = document.getElementById('newPasswordInput').value;
        
        if (!newPass) {
            alert("Password cannot be empty");
            return;
        }

        try {
            const res = await fetch('reset-password.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `id=${id}&new_password=${encodeURIComponent(newPass)}&csrf=<?php echo getCsrfToken(); ?>`
            });
            const data = await res.json();
            if (data.success) {
                alert("Password updated successfully!");
                closePasswordModal();
            } else {
                alert(data.message);
            }
        } catch (e) {
            alert("Network error occurred.");
        }
    }

    function handlePaymentModeChange() {
        const mode = document.getElementById('paymentMode').value;
        const receiverGroup = document.getElementById('cashReceiverGroup');
        if(receiverGroup) {
            receiverGroup.style.display = (mode === 'Cash') ? 'block' : 'none';
        }
    }

    function openPaymentModal(type, id, amount, month) {
        document.getElementById('paymentBillId').value = id;
        document.getElementById('paymentBillType').value = type;
        document.getElementById('paymentBillAmount').value = amount;
        document.getElementById('paidAmountInput').value = amount;
        const formattedAmt = Number(amount).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        if (type === 'security_deposit') {
            document.getElementById('paymentBillInfo').textContent = `Security Deposit (Remaining Due: ₹${formattedAmt})`;
        } else {
            document.getElementById('paymentBillInfo').textContent = `${type.charAt(0).toUpperCase() + type.slice(1)} Bill for ${month} (₹${formattedAmt})`;
        }
        
        // Init date/time
        const now = new Date();
        document.getElementById('paymentDateInput').value = now.toISOString().split('T')[0];
        document.getElementById('paymentTimeInput').value = now.toTimeString().slice(0, 5);
        
        document.getElementById('paymentModal').style.display = 'flex';
        handlePaymentModeChange();
    }

    function closePaymentModal() {
        document.getElementById('paymentModal').style.display = 'none';
    }
    
    function openAgreementModal() {
        document.getElementById('agreementModal').style.display = 'flex';
    }

    function closeAgreementModal() {
        document.getElementById('agreementModal').style.display = 'none';
    }

    function openAadhaarModal() {
        document.getElementById('aadhaarModal').style.display = 'flex';
    }

    function closeAadhaarModal() {
        document.getElementById('aadhaarModal').style.display = 'none';
    }

    function openElectricityModal() {
        document.getElementById('electricityModal').style.display = 'flex';
    }

    function closeElectricityModal() {
        document.getElementById('electricityModal').style.display = 'none';
    }

    // Prevent double submit
    const formMarkPaid = document.getElementById('formMarkPaid');
    if (formMarkPaid) {
        formMarkPaid.addEventListener('submit', function() {
            const btn = this.querySelector('button[type="submit"]');
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = 'Processing...';
            }
        });
    }
</script>

</body>
</html>
