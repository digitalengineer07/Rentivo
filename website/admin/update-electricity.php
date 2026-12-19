<?php
// admin/update-electricity.php
require_once "../db.php";   // include DB first
session_start();
require_once "../audit.php";

if (!isset($_SESSION['admin_id'])) {
    header("Location: login.php");
    exit;
}

/* CSRF */
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$errmsg = "";
$success = "";

$user_id = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
$elec_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['adjust_bill'])) {
    require_once __DIR__ . '/../backend/includes/billing.php';
    try {
        if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
            throw new InvalidArgumentException('Invalid request. Reload and try again.');
        }
        $direction = $_POST['direction'] ?? '';
        $amount = accounting_paise($_POST['adjust_amount'] ?? '');
        if ($amount <= 0 || !in_array($direction, ['debit', 'credit'], true)) {
            throw new InvalidArgumentException('Choose debit or credit and enter a positive amount.');
        }
        accounting_adjust_paid_bill($conn, (int)($_POST['user_id'] ?? 0), 'electricity', $elec_id,
            (string)($_POST['component'] ?? ''), $direction === 'debit' ? $amount : -$amount,
            trim((string)($_POST['reason'] ?? '')), (string)($_POST['adjust_key'] ?? ''));
        header('Location: electricity-list.php', true, 303);
        exit;
    } catch (InvalidArgumentException $error) {
        $errmsg = $error->getMessage();
    } catch (Throwable $error) {
        error_log('Invoice adjustment failed: ' . $error->getMessage());
        $errmsg = 'Unable to save the invoice adjustment.';
    }
}

/* ===================== HANDLE FORM SUBMIT ===================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_elec'])) {

    if (!isset($_POST['csrf']) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
        $errmsg = "Invalid request (CSRF).";
    } else {

        $user_id = (int)($_POST['user_id'] ?? 0);
        $month = trim($_POST['month'] ?? '');

        if ($user_id <= 0 || $month === '') {
            $errmsg = "User and month are required.";
        } else {
            /* ---------- Handle scanned bill upload ---------- */
            $billPath = null;
            if (!empty($_FILES['bill_file']) && $_FILES['bill_file']['error'] !== UPLOAD_ERR_NO_FILE) {
                try { $billPath=SecureDocumentAccess::upload($conn,$user_id,'bills',$_FILES['bill_file'],true,10); }
                catch (Throwable $e) { $errmsg='Unable to store the scanned bill.'; }

            }

            /* ---------- INSERT or UPDATE ---------- */
            if ($errmsg === "") {

                require_once __DIR__ . '/../backend/includes/billing.php';
                try {
                    if ($elec_id <= 0) throw new RuntimeException('Use Bill Generation to create a new monthly invoice.');
                    accounting_update_bill($conn, $elec_id, $user_id, $_POST, $billPath);
                } catch (Throwable $failure) {
                    $errmsg = $failure->getMessage();
                }
                if ($errmsg === '') {
                /* ---------- AUTO GENERATE PDF ---------- */
                require_once __DIR__ . "/generate_pdf.php";
                $pdf = $billPath === null ? generateSlipPdf($conn, $elec_id) : false;

                if ($pdf !== false) {
                    logAction($conn, "admin", $_SESSION['admin_id'], "Generated PDF slip for electricity ID $elec_id");
                }

                header("Location: electricity-list.php");
                exit;
                }
            }
        }
    }
}

/* ===================== FETCH USERS ===================== */
$users_q = mysqli_query($conn, "SELECT id, username, name, room_no FROM users ORDER BY name ASC");

/* ===================== FETCH EXISTING RECORD ===================== */
$elec_row = null;
if ($elec_id > 0) {
    $stmt = mysqli_prepare($conn, "SELECT * FROM electricity WHERE id=?");
    mysqli_stmt_bind_param($stmt, "i", $elec_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $elec_row = mysqli_fetch_assoc($res);
    mysqli_stmt_close($stmt);
}
?>

<!doctype html>
<html lang="en">
<head>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta charset="utf-8">
    <title>Edit Bill | MalikSync</title>
    <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=maliksync">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/admin-design-system.css">
    <style>
        .edit-page {
            width: 100%;
            max-width: 100%;
            margin: 30px 0;
            padding: 0;
            box-sizing: border-box;
        }
        .aesthetic-card {
            background: var(--white);
            border-radius: 20px;
            padding: 24px 32px;
            box-shadow: 0 10px 40px rgba(0, 0, 0, 0.05);
            border: 1px solid var(--border);
            position: relative;
            margin-bottom: 20px;
        }
        .form-group { margin-bottom: 16px; }
        .form-group label {
            display: block;
            margin-bottom: 6px;
            font-weight: 700;
            font-size: 11.5px;
            color: var(--text-gray);
            text-transform: uppercase;
            letter-spacing: 1px;
            white-space: nowrap;
        }
        .form-group input, .form-group select {
            width: 100%;
            padding: 12px 16px;
            border: 1.5px solid var(--border);
            border-radius: 12px;
            background: var(--bg-main);
            color: var(--text-dark);
            outline: none;
            transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
            font-size: 14px;
            font-weight: 600;
            box-sizing: border-box;
        }
        .form-group input:focus, .form-group select:focus {
            border-color: var(--primary-purple);
            background: var(--white);
            box-shadow: 0 0 0 4px rgba(98, 75, 255, 0.12);
        }
        
        /* Hide number spinners for cleaner UI and more space */
        input[type=number]::-webkit-inner-spin-button, 
        input[type=number]::-webkit-outer-spin-button { 
            -webkit-appearance: none; 
            margin: 0; 
        }
        input[type=number] {
            -moz-appearance: textfield;
        }
        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
        }
        .form-grid-3 {
            display: grid;
            grid-template-columns: 1fr 1fr 1fr;
            gap: 16px;
        }
        .welcome { text-align: left; margin-bottom: 20px !important; border-bottom: 2px dashed rgba(0,0,0,0.06); padding-bottom: 16px; }
        .welcome h1 { 
            font-size: 36px; 
            font-weight: 900; 
            letter-spacing: -1.2px; 
            margin-bottom: 2px; 
            background: linear-gradient(135deg, #624BFF 0%, #D946EF 100%);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            display: inline-block;
        }
        .welcome p { color: var(--text-gray); font-size: 14px; font-weight: 500; }
        .section-divider {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 16px;
            background: var(--bg-main);
            border: 1px solid var(--border);
            border-radius: 20px;
            font-size: 11px;
            font-weight: 800;
            color: var(--primary-purple);
            text-transform: uppercase;
            letter-spacing: 1px;
            margin: 10px 0 14px 0;
        }
        .section-divider i {
            font-size: 16px;
        }
        .form-sections-layout {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 24px;
            margin-bottom: 30px;
        }
        .premium-block {
            background: var(--bg-main);
            border: 1px solid rgba(0,0,0,0.04);
            border-radius: 16px;
            padding: 24px;
            display: flex;
            flex-direction: column;
        }
        .premium-block .section-divider {
            margin: 0 0 20px 0;
            background: var(--white);
            box-shadow: 0 2px 8px rgba(0,0,0,0.02);
            border: none;
            align-self: flex-start;
        }
        .premium-block .form-group input, 
        .premium-block .form-group select {
            background: var(--white);
            box-shadow: 0 2px 6px rgba(0,0,0,0.015);
            border-color: rgba(0,0,0,0.06);
        }
        .premium-block .form-group input:focus, 
        .premium-block .form-group select:focus {
            border-color: var(--primary-purple);
            box-shadow: 0 0 0 4px rgba(98, 75, 255, 0.12);
        }
        @media (max-width: 1024px) {
            .form-sections-layout { grid-template-columns: 1fr; }
        }
        @media (max-width: 768px) {
            .form-grid, .form-grid-3 { grid-template-columns: 1fr; }
            .edit-page { padding: 0 16px 30px; margin-top: 15px; }
            .aesthetic-card { padding: 20px; }
            .welcome h1 { font-size: 26px; }
        }
    </style>
<link rel="stylesheet" href="../assets/css/scrollbars.css?v=1">
</head>
<body>

<?php include "sidebar.php"; ?>

<main class="main">
    <?php include 'header.php'; ?>

    <div class="edit-page animate-up">
        <?php if ($errmsg): ?>
            <div style="background: #FEE2E2; color: #EF4444; padding: 15px; border-radius: 12px; margin-bottom: 24px; font-weight: 600; font-size: 14px; display: flex; align-items: center; gap: 8px;">
                <i class='bx bx-error-circle' style="font-size: 20px;"></i> <?php echo htmlspecialchars($errmsg); ?>
            </div>
        <?php endif; ?>

        <div class="aesthetic-card">
            <div class="welcome" style="display: flex; align-items: center; gap: 20px;">
                <a href="electricity-list.php" class="btn-outline" style="padding: 8px; width: 56px; height: 56px; display: flex; align-items: center; justify-content: center; border-radius: 16px; margin-right: -4px; box-shadow: 0 4px 12px rgba(0,0,0,0.03); border: 1px solid var(--border); background: var(--white); text-decoration: none; transition: all 0.2s ease;" onmouseover="this.style.background='#F8FAFC'; this.style.borderColor='#CBD5E1'; this.style.transform='translateY(-1px)';" onmouseout="this.style.background='#ffffff'; this.style.borderColor='#E2E8F0'; this.style.transform='none';"><i class='bx bx-arrow-back' style="font-size: 24px; color: var(--text-gray);"></i></a>
                <div style="background: linear-gradient(135deg, rgba(98,75,255,0.1), rgba(217,70,239,0.1)); padding: 18px; border-radius: 20px; display: flex; align-items: center; justify-content: center; box-shadow: inset 0 0 0 1px rgba(98,75,255,0.2);">
                    <i class='bx bx-edit-alt' style="font-size: 38px; color: var(--primary-purple);"></i>
                </div>
                <div>
                    <h1>Edit Bill</h1>
                    <p style="margin: 0;">Modify readings, rates, or update fixed charges for Bill #<?php echo $elec_id; ?></p>
                </div>
            </div>

            <?php
            $invoiceUser = (int)($elec_row['user_id'] ?? 0);
            $receipts = $invoiceUser ? mysqli_query($conn, "SELECT 1 FROM payments WHERE user_id=$invoiceUser AND bill_id=$elec_id AND bill_type IN ('electricity','elec_rent') LIMIT 1") : false;
            ?>
            <?php if ($receipts && mysqli_num_rows($receipts)): ?>
                <form method="post" class="premium-block">
                    <h2>Adjust invoice</h2>
                    <p>Current total &#8377;<?= htmlspecialchars((string)$elec_row['total_amount']) ?></p>
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                    <input type="hidden" name="user_id" value="<?= $invoiceUser ?>">
                    <input type="hidden" name="adjust_key" value="<?= bin2hex(random_bytes(16)) ?>">
                    <div class="form-group"><label for="direction">Adjustment</label>
                        <select id="direction" name="direction"><option value="debit">Debit</option><option value="credit">Credit</option></select>
                    </div>
                    <div class="form-group"><label for="component">Charge</label>
                        <select id="component" name="component">
                            <option value="amount">Electricity</option><option value="rent_amount">Rent</option>
                            <option value="maintenance">Maintenance</option><option value="extra_charges">Other charges</option>
                        </select>
                    </div>
                    <div class="form-group"><label for="adjust_amount">Amount (&#8377;)</label>
                        <input id="adjust_amount" name="adjust_amount" type="number" min="0.01" step="0.01" required>
                    </div>
                    <div class="form-group"><label for="reason">Reason</label>
                        <input id="reason" name="reason" maxlength="500" required>
                    </div>
                    <button type="submit" name="adjust_bill" class="btn-primary">Post adjustment</button>
                </form>
            <?php else: ?>
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($_SESSION['csrf']); ?>">
                <input type="hidden" name="user_id" value="<?php echo htmlspecialchars($elec_row['user_id'] ?? $user_id); ?>">

                <div class="form-sections-layout">
                    
                    <!-- ROW 1 -->
                    <div class="premium-block">
                        <div class="section-divider"><i class='bx bx-user-circle'></i> Basic Info</div>
                        <div class="form-grid" style="margin-top: auto;">
                            <div class="form-group">
                                <label>Resident</label>
                                <select disabled style="cursor: not-allowed; color: var(--text-gray); font-weight: 600;">
                                    <?php 
                                    mysqli_data_seek($users_q, 0);
                                    while ($u = mysqli_fetch_assoc($users_q)):
                                        $sel = (($elec_row['user_id'] ?? $user_id) == $u['id']) ? "selected" : "";
                                        $label = ($u['name'] ?: $u['username']) . " — Room " . ($u['room_no'] ?: 'N/A');
                                    ?>
                                    <option value="<?php echo $u['id']; ?>" <?php echo $sel; ?>>
                                        <?php echo htmlspecialchars($label); ?>
                                    </option>
                                    <?php endwhile; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label style="display: flex; justify-content: space-between; align-items: center;">
                                    <span>Bill For Month <span style="color:#EF4444">*</span></span>
                                    <span style="background: var(--bg-main); color: #4F46E5; font-size: 11px; padding: 2px 8px; border-radius: 6px; font-weight: 700;">Consumption Period</span>
                                </label>
                                <input name="month" value="<?php echo htmlspecialchars($elec_row['month'] ?? ''); ?>" required placeholder="e.g. February 2026">
                            </div>
                        </div>
                    </div>

                    <div class="premium-block">
                        <div class="section-divider"><i class='bx bx-building-house'></i> Fixed Charges</div>
                        <div class="form-grid" style="margin-top: auto;">
                            <div class="form-group">
                                <label>Rent Amount</label>
                                <div style="position: relative; display: flex; align-items: center;">
                                    <span style="position: absolute; left: 16px; font-size: 15px; color: #94A3B8; font-weight: 600; pointer-events: none;">₹</span>
                                    <input name="rent_amount" type="number" step="0.01" value="<?php echo htmlspecialchars($elec_row['rent_amount'] ?? '0'); ?>" style="padding-left: 40px;">
                                </div>
                            </div>
                            <div class="form-group">
                                <label>Maintenance</label>
                                <div style="position: relative; display: flex; align-items: center;">
                                    <span style="position: absolute; left: 16px; font-size: 15px; color: #94A3B8; font-weight: 600; pointer-events: none;">₹</span>
                                    <input name="maintenance" type="number" step="0.01" value="<?php echo htmlspecialchars($elec_row['maintenance'] ?? '0'); ?>" style="padding-left: 40px;">
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ROW 2 -->
                    <div class="premium-block">
                        <div class="section-divider"><i class='bx bx-tachometer'></i> Readings & Rates</div>
                        <div class="form-grid-3" style="margin-top: auto;">
                            <div class="form-group">
                                <label>Previous Reading</label>
                                <input name="previous_reading" type="number" value="<?php echo htmlspecialchars($elec_row['previous_reading'] ?? ''); ?>">
                            </div>
                            <div class="form-group">
                                <label>Current Reading <span style="color:#EF4444">*</span></label>
                                <input name="current_reading" type="number" value="<?php echo htmlspecialchars($elec_row['current_reading'] ?? ''); ?>" required>
                            </div>
                            <div class="form-group">
                                <label>Rate</label>
                                <div style="position: relative; display: flex; align-items: center;">
                                    <span style="position: absolute; left: 16px; font-size: 15px; color: #94A3B8; font-weight: 600; pointer-events: none;">₹</span>
                                    <input name="rate_per_unit" type="number" step="0.01" value="<?php echo htmlspecialchars($elec_row['rate_per_unit'] ?? '8'); ?>" style="padding-left: 40px;">
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="premium-block">
                        <div class="section-divider"><i class='bx bx-plus-circle'></i> Extra Adjustments</div>
                        <div class="form-grid" style="margin-top: auto;">
                            <div class="form-group">
                                <label>Extra Charges</label>
                                <div style="position: relative; display: flex; align-items: center;">
                                    <span style="position: absolute; left: 16px; font-size: 15px; color: #94A3B8; font-weight: 600; pointer-events: none;">₹</span>
                                    <input name="extra_charges" type="number" step="0.01" value="<?php echo htmlspecialchars($elec_row['extra_charges'] ?? '0'); ?>" style="padding-left: 40px;">
                                </div>
                            </div>
                            <div class="form-group">
                                <label>Extra Detail</label>
                                <input name="extra_charges_desc" type="text" value="<?php echo htmlspecialchars($elec_row['extra_charges_desc'] ?? ''); ?>">
                            </div>
                        </div>
                    </div>

                    <!-- ROW 3 (Spans Full Width) -->
                    <div class="premium-block" style="grid-column: 1 / -1;">
                        <div class="section-divider"><i class='bx bx-file'></i> Backup / External Bill</div>
                        <div class="form-group" style="margin-bottom: 0; margin-top: auto;">
                            <label>Upload Manual PDF Scan (Optional)</label>
                            <input type="file" name="bill_file" accept=".jpg,.png,.jpeg,.pdf" style="padding: 10px; cursor: pointer; background: transparent; border: 1px dashed var(--border);">
                            <?php if (!empty($elec_row['bill_file'])): ?>
                                <div style="margin-top: 15px; display: flex; gap: 10px; flex-wrap: wrap;">
                                    <a href="<?= s(document_link($elec_row['bill_file'],(int)$elec_row['user_id'],'bills')) ?>" target="_blank" class="btn-outline" style="font-size: 12px; padding: 6px 14px;"><i class='bx bx-download'></i> View Current Scan</a>
                                    <a href="slip.php?elec_id=<?php echo (int)$elec_row['id']; ?>" target="_blank" class="btn-primary" style="font-size: 12px; padding: 6px 14px; background: var(--primary-purple);"><i class='bx bx-receipt'></i> View Gen PDF</a>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <button type="submit" name="save_elec" class="btn-primary" style="width: 100%; justify-content: center; padding: 14px; margin-top: 10px; font-size: 15px; background: #10B981;">
                    <i class='bx bx-save'></i> Save Changes & Generate
                </button>
            </form>
            <?php endif; ?>
        </div>
    </div>
</main>
</body>
</html>
