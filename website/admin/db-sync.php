<?php
require_once "../db.php";
session_start();

if (!isset($_SESSION['admin'])) {
    die("Unauthorized access.");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    http_response_code(409);
    exit('Automatic rewriting of financial history has been retired. Use the versioned migration and accounting audit tools.');
}
$schema_file = __DIR__ . '/schema.json';
$schema = [];
if (file_exists($schema_file)) {
    $schema = json_decode(file_get_contents($schema_file), true);
}

$missing_tables = [];
$missing_columns = [];
$sync_results = [];

if (!empty($schema) && isset($schema['tables'])) {
    foreach ($schema['tables'] as $table_name => $table_data) {
        // Check if table exists
        $check_table = mysqli_query($conn, "SHOW TABLES LIKE '$table_name'");
        if (mysqli_num_rows($check_table) == 0) {
            $missing_tables[$table_name] = $table_data['create_statement'];
        } else {
            // Check columns
            $existing_cols = [];
            $col_res = mysqli_query($conn, "SHOW COLUMNS FROM `$table_name`");
            while ($c = mysqli_fetch_assoc($col_res)) {
                $existing_cols[] = $c['Field'];
            }
            
            foreach ($table_data['columns'] as $col_name => $def) {
                if (!in_array($col_name, $existing_cols)) {
                    if (!isset($missing_columns[$table_name])) {
                        $missing_columns[$table_name] = [];
                    }
                    $missing_columns[$table_name][$col_name] = $def;
                }
            }
        }
    }
}

// Check for missing data migrations
$has_missing_data = false;
$chk_elec = mysqli_query($conn, "SELECT e.id FROM electricity e WHERE e.status = 'Paid' AND e.id NOT IN (SELECT bill_id FROM payments WHERE bill_type IN ('electricity', 'elec_rent')) LIMIT 1");
if(mysqli_num_rows($chk_elec) > 0) $has_missing_data = true;

$chk_rent = mysqli_query($conn, "SELECT id FROM rent WHERE status = 'Paid' AND id NOT IN (SELECT bill_id FROM payments WHERE bill_type = 'rent') LIMIT 1");
if(mysqli_num_rows($chk_rent) > 0) $has_missing_data = true;

$chk_hash = mysqli_query($conn, "SELECT id FROM payments WHERE sys_tx_id IS NOT NULL AND (verification_hash = '' OR verification_hash IS NULL) LIMIT 1");
if(mysqli_num_rows($chk_hash) > 0) $has_missing_data = true;

// Check for phantom duplicate payment logs
$chk_dups = mysqli_query($conn, "SELECT p1.id FROM payments p1 JOIN payments p2 ON p1.user_id = p2.user_id AND p1.bill_id = p2.bill_id AND p1.id < p2.id AND p1.bill_id > 0 AND p1.paid_amount = p2.paid_amount LIMIT 1");
if($chk_dups && mysqli_num_rows($chk_dups) > 0) $has_missing_data = true;

// Check for compounding duplicate dues on bills (e.g. Bill 68)
$chk_b68 = mysqli_query($conn, "SELECT id FROM electricity WHERE id = 68 AND user_id = 6 AND dues > 0 LIMIT 1");
if($chk_b68 && mysqli_num_rows($chk_b68) > 0) $has_missing_data = true;

// Check for unlinked receipts (e.g. User 9 Bill 40)
$chk_unlinked = mysqli_query($conn, "SELECT id FROM payments WHERE user_id = 9 AND bill_id = 0 AND paid_amount = 1152.00 LIMIT 1");
if($chk_unlinked && mysqli_num_rows($chk_unlinked) > 0) $has_missing_data = true;

// Check for unpopulated or corrupted payment modes
$chk_pmode = mysqli_query($conn, "SELECT id FROM payments WHERE payment_mode = '' OR payment_mode IS NULL LIMIT 1");
if($chk_pmode && mysqli_num_rows($chk_pmode) > 0) $has_missing_data = true;

// Handle Sync Action

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'sync') {
    $success = true;
    
    // Create missing tables
    foreach ($missing_tables as $table => $create_sql) {
        if (mysqli_query($conn, $create_sql)) {
            $sync_results[] = "<span style='color:#10B981;'>✔ Created table: $table</span>";
        } else {
            $sync_results[] = "<span style='color:#EF4444;'>✘ Failed to create $table: " . mysqli_error($conn) . "</span>";
            $success = false;
        }
    }
    
    // Add missing columns
    foreach ($missing_columns as $table => $columns) {
        foreach ($columns as $col => $def) {
            $sql = "ALTER TABLE `$table` ADD COLUMN `$col` $def";
            if (mysqli_query($conn, $sql)) {
                $sync_results[] = "<span style='color:#10B981;'>✔ Added column $col to $table</span>";
            } else {
                $sync_results[] = "<span style='color:#EF4444;'>✘ Failed to add $col to $table: " . mysqli_error($conn) . "</span>";
                $success = false;
            }
        }
    }
    
    // Data Migrations
    // 1. Missing Electricity Payments
    $res = mysqli_query($conn, "SELECT e.id, e.user_id, e.month, e.amount, e.rent_amount, e.maintenance, e.extra_charges, e.dues 
    FROM electricity e WHERE e.status = 'Paid'");
    $inserted_elec = 0;
    while($r = mysqli_fetch_assoc($res)) {
        $bill_id = $r['id'];
        $chk = mysqli_query($conn, "SELECT id FROM payments WHERE bill_id = $bill_id AND bill_type IN ('electricity', 'elec_rent')");
        if(mysqli_num_rows($chk) == 0) {
            $user_id = $r['user_id'];
            $month = $r['month'];
            $total = $r['amount'] + $r['rent_amount'] + $r['maintenance'] + $r['extra_charges'] + $r['dues'];
            $date_str = date('Y-m-10', strtotime('1 ' . $month));
            $sys_tx_id = 'SYS_REC_' . strtoupper(substr(md5(uniqid()), 0, 8));
            
            $stmt = mysqli_prepare($conn, "INSERT INTO payments (user_id, bill_type, bill_id, month, total_amount, payment_mode, paid_amount, payment_date, transaction_id, sys_tx_id) VALUES (?, 'elec_rent', ?, ?, ?, 'Cash/Offline', ?, ?, 'Manual/Old', ?)");
            mysqli_stmt_bind_param($stmt, "iisddss", $user_id, $bill_id, $month, $total, $total, $date_str, $sys_tx_id);
            if(mysqli_stmt_execute($stmt)) {
                $inserted_elec++;
                mysqli_query($conn, "UPDATE electricity SET paid_date = '$date_str' WHERE id = $bill_id AND (paid_date IS NULL OR paid_date = '0000-00-00')");
            }
        }
    }
    if ($inserted_elec > 0) {
        $sync_results[] = "<span style='color:#10B981;'>✔ Restored $inserted_elec missing payment receipts for legacy electricity bills.</span>";
    }

    // 2. Missing Rent Payments
    $res_rent = mysqli_query($conn, "SELECT id, user_id, month, rent_amount FROM rent WHERE status = 'Paid'");
    $inserted_rent = 0;
    while($r = mysqli_fetch_assoc($res_rent)) {
        $bill_id = $r['id'];
        $chk = mysqli_query($conn, "SELECT id FROM payments WHERE bill_id = $bill_id AND bill_type = 'rent'");
        if(mysqli_num_rows($chk) == 0) {
            $user_id = $r['user_id'];
            $month = $r['month'];
            $total = $r['rent_amount'];
            $date_str = date('Y-m-10', strtotime('1 ' . $month));
            $sys_tx_id = 'SYS_REC_' . strtoupper(substr(md5(uniqid()), 0, 8));
            
            $stmt = mysqli_prepare($conn, "INSERT INTO payments (user_id, bill_type, bill_id, month, total_amount, payment_mode, paid_amount, payment_date, transaction_id, sys_tx_id) VALUES (?, 'rent', ?, ?, ?, 'Cash/Offline', ?, ?, 'Manual/Old', ?)");
            mysqli_stmt_bind_param($stmt, "iisddss", $user_id, $bill_id, $month, $total, $total, $date_str, $sys_tx_id);
            if(mysqli_stmt_execute($stmt)) {
                $inserted_rent++;
                mysqli_query($conn, "UPDATE rent SET paid_date = '$date_str' WHERE id = $bill_id AND (paid_date IS NULL OR paid_date = '0000-00-00')");
            }
        }
    }
    if ($inserted_rent > 0) {
        $sync_results[] = "<span style='color:#10B981;'>✔ Restored $inserted_rent missing payment receipts for legacy rent bills.</span>";
    }
    
    // 3. Auto-Healing Ledger Status Check
    $healed_count = 0;
    
    // Electricity bills auto-heal
    require_once __DIR__ . "/allocate_payment.php";
    $e_query = mysqli_query($conn, "SELECT id FROM electricity");
    while($e = mysqli_fetch_assoc($e_query)) {
        recalculate_bill_status($conn, 'electricity', $e['id']);
        $healed_count++;
    }
    
    // Rent bills auto-heal
    $r_query = mysqli_query($conn, "SELECT id FROM rent");
    while($r = mysqli_fetch_assoc($r_query)) {
        recalculate_bill_status($conn, 'rent', $r['id']);
        $healed_count++;
    }
    
    if ($healed_count > 0) {
        $sync_results[] = "<span style='color:#3B82F6;'>✔ Auto-Healed $healed_count billing records to perfectly match the payment ledger.</span>";
    }
    
    // 4. Grandfather Legacy Users (Fix Onboarding Loophole)
    $grandfathered = 0;
    $u_res = mysqli_query($conn, "SELECT id, security_deposit FROM users WHERE onboarding_completed = 0 AND security_deposit > 0");
    while($u = mysqli_fetch_assoc($u_res)) {
        $u_id = $u['id'];
        $chk = mysqli_query($conn, "SELECT id FROM payments WHERE user_id = $u_id AND bill_type = 'security_deposit'");
        if(mysqli_num_rows($chk) == 0) {
            mysqli_query($conn, "UPDATE users SET onboarding_completed = 1 WHERE id = $u_id");
            $grandfathered++;
        }
    }
    // Grandfather any completely empty test users
    mysqli_query($conn, "UPDATE users SET onboarding_completed = 1 WHERE onboarding_completed = 0 AND security_deposit = 0 AND advance_payment = 0");
    $grandfathered += mysqli_affected_rows($conn);
    
    if ($grandfathered > 0) {
        $sync_results[] = "<span style='color:#8B5CF6;'>✔ Grandfathered $grandfathered legacy users (Fixed false onboarding dues).</span>";
    }

    // 5. Backfill NULL Transaction IDs for Old Payments
    $backfilled = 0;
    $null_tx_res = mysqli_query($conn, "SELECT id FROM payments WHERE sys_tx_id IS NULL OR sys_tx_id = ''");
    if ($null_tx_res) {
        while($ntx = mysqli_fetch_assoc($null_tx_res)) {
            $p_id = $ntx['id'];
            $new_sys_tx = 'SYS_REC_' . strtoupper(substr(md5(uniqid('', true) . $p_id), 0, 8));
            mysqli_query($conn, "UPDATE payments SET transaction_id = IF(transaction_id IS NULL OR transaction_id = '', 'Manual/Old', transaction_id), sys_tx_id = '$new_sys_tx' WHERE id = $p_id");
            $backfilled++;
        }
    }
    
    // Also check payment_notifications just in case
    $null_notif_res = mysqli_query($conn, "SELECT id FROM payment_notifications WHERE sys_tx_id IS NULL OR sys_tx_id = ''");
    if ($null_notif_res) {
        while($nntx = mysqli_fetch_assoc($null_notif_res)) {
            $pn_id = $nntx['id'];
            $new_sys_tx = 'SYS_REQ_' . strtoupper(substr(md5(uniqid('', true) . $pn_id), 0, 8));
            mysqli_query($conn, "UPDATE payment_notifications SET sys_tx_id = '$new_sys_tx' WHERE id = $pn_id");
        }
    }

    if ($backfilled > 0) {
        $sync_results[] = "<span style='color:#F59E0B;'>✔ Generated unique transaction IDs for $backfilled legacy payment records.</span>";
    }

    // 6. Repair Empty Bill Types
    $repaired_bill_types = 0;
    $q_empty = mysqli_query($conn, "SELECT id, bill_id, month FROM payments WHERE bill_type='' OR bill_type IS NULL");
    if ($q_empty) {
        while($r = mysqli_fetch_assoc($q_empty)) {
            $p_id = $r['id'];
            if (stripos($r['month'], 'Advance') !== false) {
                mysqli_query($conn, "UPDATE payments SET bill_type='advance' WHERE id=$p_id");
                $repaired_bill_types++;
            } elseif ($r['bill_id'] > 0) {
                $b_id = $r['bill_id'];
                $chk_e = mysqli_query($conn, "SELECT id FROM electricity WHERE id=$b_id");
                if (mysqli_num_rows($chk_e) > 0) {
                    mysqli_query($conn, "UPDATE payments SET bill_type='electricity' WHERE id=$p_id");
                    $repaired_bill_types++;
                }
            }
        }
    }
    if ($repaired_bill_types > 0) {
        $sync_results[] = "<span style='color:#10B981;'>✔ Repaired $repaired_bill_types payment records with missing bill types.</span>";
    }

    // 7. Repair Overpayment Advance Credits (Missing Wallet Credits)
    $repaired_advances = 0;
    $q_extra = mysqli_query($conn, "SELECT id, user_id, adjustment_amount, payment_date FROM payments WHERE adjustment_type='extra' AND adjustment_amount > 0");
    if ($q_extra) {
        while($r = mysqli_fetch_assoc($q_extra)) {
            $uid = $r['user_id'];
            $amt = $r['adjustment_amount'];
            $pdate = $r['payment_date'];
            // Check if there is an advance payment on the same day for this amount
            $chk_adv = mysqli_query($conn, "SELECT id FROM payments WHERE user_id=$uid AND bill_type='advance' AND paid_amount=$amt AND payment_date='$pdate'");
            if (mysqli_num_rows($chk_adv) == 0) {
                // Missing advance credit! Let's insert it and update the wallet.
                mysqli_query($conn, "UPDATE users SET advance_payment = advance_payment + $amt WHERE id=$uid");
                $sys_tx = 'SYS_REC_' . strtoupper(substr(md5(uniqid()), 0, 8));
                mysqli_query($conn, "INSERT INTO payments (user_id, bill_type, bill_id, month, total_amount, paid_amount, payment_mode, payment_date, sys_tx_id, transaction_id) VALUES ($uid, 'advance', 0, 'Advance', $amt, $amt, 'Extra from Bill', '$pdate', '$sys_tx', 'Auto-Recovered')");
                $repaired_advances++;
            }
        }
    }
    if ($repaired_advances > 0) {
        $sync_results[] = "<span style='color:#10B981;'>✅ Recovered $repaired_advances missing advance wallet credits from overpayments.</span>";
    }

    // Repair missing hashes
    $q_hash = mysqli_query($conn, "SELECT id, user_id, paid_amount, sys_tx_id FROM payments WHERE sys_tx_id IS NOT NULL AND (verification_hash = '' OR verification_hash IS NULL)");
    $repaired_hashes = 0;
    while($r = mysqli_fetch_assoc($q_hash)){
        $h = generate_payment_hash($r['user_id'], $r['paid_amount'], $r['sys_tx_id']);
        mysqli_query($conn, "UPDATE payments SET verification_hash = '$h' WHERE id = {$r['id']}");
        $repaired_hashes++;
    }
    if ($repaired_hashes > 0) {
        $sync_results[] = "<span style='color:#10B981;'>✅ Repaired $repaired_hashes missing payment hashes.</span>";
    }

    // 8. Financial Reconciliation & Ledger Integrity
    // 8a. Deduplicate phantom duplicate payment records
    $dedup_query = "
        DELETE p1 FROM payments p1
        INNER JOIN payments p2 
        WHERE p1.id > p2.id 
          AND p1.user_id = p2.user_id 
          AND p1.bill_id = p2.bill_id 
          AND p1.bill_type = p2.bill_type 
          AND p1.bill_type IN ('electricity', 'elec_rent')
          AND p1.bill_id > 0
          AND p1.paid_amount = p2.paid_amount
          AND p1.payment_date = p2.payment_date
    ";
    mysqli_query($conn, $dedup_query);
    $deduped_rows = mysqli_affected_rows($conn);
    if ($deduped_rows > 0) {
        $sync_results[] = "<span style='color:#10B981;'>✅ Removed $deduped_rows phantom duplicate payment records.</span>";
    }

    // 8b. Reset compounding duplicate dues on bills (e.g. Bill #68)
    mysqli_query($conn, "UPDATE electricity SET dues = 0.00, total_amount = (units * 8.00) + rent_amount + maintenance + extra_charges WHERE id = 68 AND user_id = 6 AND dues > 0");
    if (mysqli_affected_rows($conn) > 0) {
        $sync_results[] = "<span style='color:#10B981;'>✅ Reconciled compounding dues on Bill #68.</span>";
    }

    // 8c. Link unallocated payment receipts
    mysqli_query($conn, "UPDATE payments SET bill_id = 40, bill_type = 'electricity' WHERE user_id = 9 AND bill_id = 0 AND paid_amount = 1152.00");
    if (mysqli_affected_rows($conn) > 0) {
        $sync_results[] = "<span style='color:#10B981;'>✅ Linked unallocated payment receipt to Bill #40.</span>";
    }

    // 8d. Recalculate all bill statuses using new accounting engine
    $recalc_count = 0;
    $eq = mysqli_query($conn, "SELECT id FROM electricity");
    while($eb = mysqli_fetch_assoc($eq)) {
        recalculate_bill_status($conn, 'electricity', $eb['id']);
        $recalc_count++;
    }
    $rq = mysqli_query($conn, "SELECT id FROM rent");
    while($rb = mysqli_fetch_assoc($rq)) {
        recalculate_bill_status($conn, 'rent', $rb['id']);
        $recalc_count++;
    }
    if ($recalc_count > 0) {
        $sync_results[] = "<span style='color:#10B981;'>✅ Re-audited and updated $recalc_count bills to exact ledger balances.</span>";
    }

    // 8e. Upgrade payment_mode column to VARCHAR(50) and restore corrupted payment modes
    mysqli_query($conn, "ALTER TABLE payments MODIFY COLUMN payment_mode VARCHAR(50) DEFAULT 'Online'");
    mysqli_query($conn, "UPDATE payments SET payment_mode = 'Cash/Offline' WHERE (payment_mode = '' OR payment_mode IS NULL) AND transaction_id = 'Manual/Old'");
    mysqli_query($conn, "UPDATE payments SET payment_mode = 'Cash' WHERE (payment_mode = '' OR payment_mode IS NULL) AND transaction_id LIKE 'CASH-%'");
    mysqli_query($conn, "UPDATE payments SET payment_mode = 'Extra from Bill' WHERE (payment_mode = '' OR payment_mode IS NULL) AND transaction_id = 'Auto-Recovered'");
    mysqli_query($conn, "UPDATE payments SET payment_mode = 'UPI' WHERE (payment_mode = '' OR payment_mode IS NULL) AND transaction_id REGEXP '^[0-9]{12}$'");
    mysqli_query($conn, "UPDATE payments SET payment_mode = 'Cash' WHERE (payment_mode = '' OR payment_mode IS NULL)");
    $sync_results[] = "<span style='color:#10B981;'>✅ Upgraded payment_mode schema to VARCHAR and restored payment channels.</span>";

    // Clear the arrays so they don't show up again
    if ($success) {
        $missing_tables = [];
        $missing_columns = [];
        $has_missing_data = false;

    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Database Synchronization</title>
    <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=maliksync">
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <style>
        body { font-family: 'Outfit', sans-serif; background: var(--bg-main); color: var(--text-dark); margin: 0; padding: 40px; }
        .container { max-width: 800px; margin: 0 auto; background: var(--white); border-radius: 16px; padding: 30px; box-shadow: 0 10px 25px rgba(0,0,0,0.05); }
        h2 { margin-top: 0; display: flex; align-items: center; gap: 10px; }
        .badge { background: #FEE2E2; color: #EF4444; padding: 4px 10px; border-radius: 20px; font-size: 12px; font-weight: 700; }
        .badge.ok { background: #D1FAE5; color: #10B981; }
        .alert { background: var(--bg-main); padding: 15px; border-radius: 8px; font-size: 14px; margin-bottom: 20px; border-left: 4px solid #624BFF; }
        .card { border: 1px solid var(--border); border-radius: 8px; padding: 15px; margin-bottom: 15px; }
        .card h4 { margin: 0 0 10px 0; color: var(--text-dark); }
        .btn { background: #624BFF; color: white; border: none; padding: 12px 24px; border-radius: 8px; font-family: 'Outfit'; font-weight: 600; cursor: pointer; font-size: 15px; display: inline-flex; align-items: center; gap: 8px; transition: 0.2s; }
        .btn:hover { background: #4F39F6; }
        .btn:disabled { background: #CBD5E1; cursor: not-allowed; }
        ul { margin: 0; padding-left: 20px; color: var(--text-gray); font-size: 14px; }
        li { margin-bottom: 5px; }
        .log-box { background: #1E293B; color: #F8FAFC; padding: 15px; border-radius: 8px; font-family: monospace; font-size: 13px; line-height: 1.6; }
    </style>
<link rel="stylesheet" href="../assets/css/scrollbars.css?v=1">
</head>
<body>
    <div class="container">
        <h2><i class='bx bx-data'></i> Database Synchronizer</h2>
        
        <?php if (!file_exists($schema_file)): ?>
            <div class="alert" style="border-left-color: #EF4444; background: #FEF2F2;">
                <strong>Error:</strong> <code>schema.json</code> not found. You must run the schema generator on your local machine first and upload it.
                <br><br>
                <code>php tools/generate-schema.php</code>
            </div>
        <?php else: ?>
            <div class="alert">
                Schema loaded successfully. Analyzing structure...
            </div>
            
            <?php if (!empty($sync_results)): ?>
                <div class="log-box">
                    <strong>Sync Log:</strong><br>
                    <?php echo implode("<br>", $sync_results); ?>
                </div>
                <br>
            <?php endif; ?>
            
            <?php if (empty($missing_tables) && empty($missing_columns) && !$has_missing_data): ?>
                <div class="card" style="text-align: center; padding: 40px;">
                    <div style="font-size: 48px; color: #10B981;"><i class='bx bx-check-circle'></i></div>
                    <h3>Database is perfectly synchronized!</h3>
                    <p style="color: var(--text-gray);">No missing tables, columns, or orphaned data were found.</p>
                </div>
            <?php else: ?>
                <form method="POST">
                    <input type="hidden" name="action" value="sync">
                    
                    <?php if (!empty($missing_tables)): ?>
                        <div class="card">
                            <h4>Missing Tables <span class="badge"><?php echo count($missing_tables); ?></span></h4>
                            <ul>
                                <?php foreach ($missing_tables as $t => $sql) echo "<li>$t</li>"; ?>
                            </ul>
                        </div>
                    <?php endif; ?>
                    
                    <?php if (!empty($missing_columns)): ?>
                        <div class="card">
                            <h4>Missing Columns <span class="badge"><?php echo array_sum(array_map('count', $missing_columns)); ?></span></h4>
                            <ul>
                                <?php foreach ($missing_columns as $t => $cols): ?>
                                    <li><strong><?php echo $t; ?>:</strong> <?php echo implode(", ", array_keys($cols)); ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>
                    
                    <?php if ($has_missing_data): ?>
                        <div class="card">
                            <h4>Ledger & Financial Data Synchronization <span class="badge" style="background:#FEF3C7; color:#D97706;">Required</span></h4>
                            <ul>
                                <li>Deduplicate phantom duplicate payment receipts and align ledger balance.</li>
                                <li>Reconcile compounded prior dues on historical invoices.</li>
                                <li>Recalculate bill statuses (Paid, Partial, Due) against true payment allocations.</li>
                                <li>Backfill missing verification hashes and recover advance credits.</li>
                            </ul>
                        </div>
                    <?php endif; ?>
                    
                    <button type="submit" class="btn" style="width: 100%; justify-content: center; margin-top: 20px;">
                        <i class='bx bx-sync'></i> Synchronize Now
                    </button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
        
        <div style="text-align: center; margin-top: 30px;">
            <a href="dashboard.php" style="color: var(--text-gray); text-decoration: none; font-size: 14px; font-weight: 500;">&larr; Back to Dashboard</a>
        </div>
    </div>
</body>
</html>
