<?php
// Dedicated test server only. Temporary tables disappear when this connection closes.
if (PHP_SAPI !== 'cli') exit;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = mysqli_connect('127.0.0.1', 'root', '', null, (int)(getenv('ACCOUNTING_TEST_PORT') ?: 3306));
mysqli_query($conn, 'CREATE DATABASE IF NOT EXISTS accounting_test');
mysqli_select_db($conn, 'accounting_test');
putenv('RMS_PAYMENT_SECRET=accounting-test-only-signing-key');
require_once __DIR__ . '/../website/admin/allocate_payment.php';
require_once __DIR__ . '/../website/backend/includes/billing.php';
require_once __DIR__ . '/../website/backend/includes/AccountingReconciler.php';
require_once __DIR__ . '/accounting_test.php';
accounting_query($conn, "CREATE TEMPORARY TABLE users (id INT PRIMARY KEY,email VARCHAR(255),name VARCHAR(100), status VARCHAR(10) DEFAULT 'active',move_out_date DATE NULL, advance_payment DECIMAL(12,2) DEFAULT 0, security_deposit DECIMAL(12,2) DEFAULT 10000, fixed_rent DECIMAL(12,2) DEFAULT 10000, fixed_maintenance DECIMAL(12,2) DEFAULT 500, joining_date DATE DEFAULT '2026-01-01', rent_billing_mode VARCHAR(20) NULL, onboarding_completed INT DEFAULT 0, base_reading INT DEFAULT 0, billing_mode_source VARCHAR(100) NULL) ENGINE=InnoDB");
accounting_query($conn, "CREATE TEMPORARY TABLE rent (id INT PRIMARY KEY AUTO_INCREMENT,user_id INT,month VARCHAR(20),rent_amount DECIMAL(12,2),status VARCHAR(20),due_date DATE,paid_date DATE) ENGINE=InnoDB");
accounting_query($conn, "CREATE TEMPORARY TABLE electricity (id INT PRIMARY KEY AUTO_INCREMENT,user_id INT,month VARCHAR(20),amount DECIMAL(12,2) DEFAULT 0,rent_amount DECIMAL(12,2) DEFAULT 0,maintenance DECIMAL(12,2) DEFAULT 0,dues DECIMAL(12,2) DEFAULT 0,extra_charges DECIMAL(12,2) DEFAULT 0,total_amount DECIMAL(12,2),status VARCHAR(20),elec_status VARCHAR(20),rent_status VARCHAR(20),paid_date DATE,current_reading INT,previous_reading INT,rent_month VARCHAR(20),payment_date DATE,created_at DATETIME,rate_per_unit DECIMAL(12,2),units INT,units_consumed INT,extra_charges_desc VARCHAR(255),due_date DATE,meter_screenshot VARCHAR(255),meter_screenshot_orig VARCHAR(255),meter_screenshot_thumb VARCHAR(255),bill_invoice_id VARCHAR(50)) ENGINE=InnoDB");
accounting_query($conn, "CREATE TEMPORARY TABLE payments (id INT PRIMARY KEY AUTO_INCREMENT,user_id INT,bill_type VARCHAR(50),bill_id INT,month VARCHAR(50),total_amount DECIMAL(12,2),payment_mode VARCHAR(50),paid_amount DECIMAL(12,2),payment_date DATE,payment_time TIME,transaction_id VARCHAR(100),sys_tx_id VARCHAR(100),verification_hash VARCHAR(64),adjustment_type VARCHAR(30),adjustment_amount DECIMAL(12,2) DEFAULT 0) ENGINE=InnoDB");
accounting_query($conn, "CREATE TEMPORARY TABLE accounting_events(id INT AUTO_INCREMENT PRIMARY KEY,event_type VARCHAR(50),user_id INT,actor_id INT,reference VARCHAR(100),detail LONGTEXT) ENGINE=InnoDB");
accounting_query($conn, "CREATE TEMPORARY TABLE accounting_receipts(reference VARCHAR(100) PRIMARY KEY,user_id INT,received DECIMAL(12,2),payment_mode VARCHAR(50),external_reference VARCHAR(100) UNIQUE) ENGINE=InnoDB");
accounting_query($conn, "CREATE TEMPORARY TABLE accounting_reversals(original_reference VARCHAR(100) PRIMARY KEY,reversal_reference VARCHAR(100),reason VARCHAR(500)) ENGINE=InnoDB");
accounting_query($conn,"CREATE TEMPORARY TABLE payment_notifications(id INT PRIMARY KEY,user_id INT,status VARCHAR(30))");
accounting_query($conn,"CREATE TEMPORARY TABLE app_notifications(id INT AUTO_INCREMENT PRIMARY KEY,user_id INT,title VARCHAR(100),message TEXT,type VARCHAR(50))");
billing_close_period($conn,'2025-12');
try {
    billing_require_open_period($conn,'2025-12');
    throw new LogicException('Closed period accepted');
} catch (InvalidArgumentException $e) {
    check('This period has been closed.',$e->getMessage(),'Period locked');
}
accounting_query($conn, 'INSERT INTO users(id) VALUES(1),(2),(3),(4)');
accounting_query($conn,"INSERT INTO users(id,joining_date,billing_mode_source) VALUES(999,NULL,'self registration')");
try {
    allocate_bulk_payment($conn,999,'1.00','Cash','pending-setup','pending-setup');
    throw new LogicException('Payment was accepted before billing setup');
} catch (InvalidArgumentException $e) {
    check('Complete resident billing setup before recording payments.',$e->getMessage(),'Pending setup payment guard');
}
check(0,(int)accounting_query($conn,"SELECT COUNT(*) FROM payments WHERE user_id=999")->fetch_row()[0],'Pending setup has no payment records');
// The other fixtures have future joining dates for this completed month.
accounting_query($conn,"UPDATE users SET joining_date='2026-02-01' WHERE id IN (1,2,3,4)");
try {
    billing_close_period($conn,'2026-01');
    throw new LogicException('Closing was accepted with pending billing setup');
} catch (InvalidArgumentException $e) {
    check('Complete billing setup for resident 999 before closing the period.',$e->getMessage(),'Pending setup period close guard');
}
accounting_query($conn,"DELETE FROM users WHERE id=999");
accounting_query($conn,"UPDATE users SET joining_date='2026-01-01' WHERE id IN (1,2,3,4)");
accounting_onboarding($conn, 1, '20000', 'Cash', 'join1', 'join1');
check('advance', mysqli_fetch_row(accounting_query($conn, 'SELECT rent_billing_mode FROM users WHERE id=1'))[0], 'Two months selects advance mode');
check('Paid', mysqli_fetch_row(accounting_query($conn, 'SELECT status FROM rent WHERE user_id=1'))[0], 'Joining rent has a paid invoice');
check(0, accounting_balances($conn, 1)['net_paise'], 'Joining rent not demanded again');
accounting_onboarding($conn, 2, '10000', 'Cash', 'join2', 'join2');
check('arrears', mysqli_fetch_row(accounting_query($conn, 'SELECT rent_billing_mode FROM users WHERE id=2'))[0], 'Deposit-only selects arrears');
check(0, accounting_balances($conn, 2)['credit_paise'], 'Security deposit is not wallet credit');
$input = ['bill_month'=>'2026-01','bill_date'=>'2026-02-03','current_reading'=>'100','previous_reading'=>'0','rate_per_unit'=>'8','rent_amount'=>'10000','maintenance'=>'500','extra_charges'=>'0','dues'=>'0'];
check('2026-02', accounting_atomic($conn, fn()=>accounting_validate_bill($conn, 1, $input))['rent_month'], 'January utilities with February advance rent');
check('2026-01', accounting_atomic($conn, fn()=>accounting_validate_bill($conn, 2, $input))['rent_month'], 'January utilities with January arrears rent');
check('11300.00', accounting_atomic($conn, fn()=>accounting_validate_bill($conn, 1, $input))['values']['total_amount'], 'Meter and bill calculation');
accounting_query($conn, "INSERT INTO electricity(user_id,month,rent_month,payment_date,previous_reading,current_reading,rent_amount,total_amount) VALUES(1,'January 2026','2026-02','2026-02-03',0,100,10000,11300),(1,'February 2026','2026-03','2026-03-03',100,150,10000,10900)");
$historicalId = mysqli_insert_id($conn);
$edit = array_merge($input, ['month'=>'January 2026', 'extra_charges'=>'0.01']);
accounting_query($conn, "UPDATE users SET rent_billing_mode='arrears' WHERE id=1");
accounting_update_bill($conn, $historicalId, 1, $edit);
$edited = mysqli_fetch_assoc(accounting_query($conn, "SELECT total_amount, rent_month FROM electricity WHERE id=$historicalId"));
check('11300.01', $edited['total_amount'], 'Historical invoice edit preserves exact paise');
check('2026-02', $edited['rent_month'], 'Historical invoice retains original rent period');
try {
    accounting_update_bill($conn, $historicalId, 1, array_merge($edit, ['current_reading'=>'101']));
    throw new Exception('Broken later meter continuity accepted');
} catch (InvalidArgumentException $expected) { $checks++; }
accounting_query($conn, "DELETE FROM electricity WHERE user_id=1");
accounting_query($conn, "UPDATE users SET rent_billing_mode='advance' WHERE id=1");
foreach (['January 2026','February 2026','March 2026'] as $month) accounting_query($conn, "INSERT INTO electricity(user_id,month,amount,rent_amount,total_amount,status,current_reading) VALUES(2,'$month',800,10000,10800,'Due',100)");
allocate_bulk_payment($conn, 2, '22000', 'UPI', 'utr1', 'receipt1');
check(['Paid','Paid','Partial'], array_column(mysqli_fetch_all(accounting_query($conn, 'SELECT status FROM electricity ORDER BY id'), MYSQLI_ASSOC), 'status'), 'Database multi-month statuses');
check(1040000, accounting_balances($conn, 2)['net_paise'], 'Three-month arrears after partial payment');
$adjustmentBill = (int)mysqli_fetch_row(accounting_query($conn, 'SELECT MAX(id) FROM electricity WHERE user_id=2'))[0];
$adjustmentKey = str_repeat('a', 32);
accounting_adjust_paid_bill($conn, 2, 'electricity', $adjustmentBill, 'extra_charges', 1, 'One paise correction', $adjustmentKey);
accounting_adjust_paid_bill($conn, 2, 'electricity', $adjustmentBill, 'extra_charges', 1, 'One paise correction', $adjustmentKey);
check(1040001, accounting_balances($conn, 2)['net_paise'], 'Debit adjustment applied once');
accounting_adjust_paid_bill($conn, 2, 'electricity', $adjustmentBill, 'extra_charges', -1, 'Reverse correction', str_repeat('b', 32));
check(1040000, accounting_balances($conn, 2)['net_paise'], 'Credit restores outstanding balance');
try {
    accounting_adjust_paid_bill($conn, 2, 'electricity', $adjustmentBill - 2, 'rent_amount', -1, 'Credit past amount paid', str_repeat('d', 32));
    throw new Exception('Credit exceeding balance accepted');
} catch (InvalidArgumentException $expected) {
    check(1040000, accounting_balances($conn, 2)['net_paise'], 'Rejected adjustment leaves balance intact');
}
try {
    accounting_adjust_paid_bill($conn, 3, 'electricity', $adjustmentBill, 'extra_charges', 1, 'Wrong owner', str_repeat('c', 32));
    throw new Exception('Wrong resident adjustment accepted');
} catch (InvalidArgumentException $expected) { $checks++; }
check(false, allocate_bulk_payment($conn, 2, '22000', 'UPI', 'utr1', 'receipt1'), 'Receipt replay is idempotent');
try { allocate_bulk_payment($conn, 2, '22000', 'UPI', 'different-utr', 'receipt1'); throw new Exception('Changed UTR accepted as a replay'); }
catch (RuntimeException $expected) { $checks++; }
check(1040000, accounting_balances($conn, 2)['net_paise'], 'Replay leaves balance unchanged');
allocate_bulk_payment($conn, 2, '10400.01', 'Cash', 'cash2', 'receipt2');
check(1, accounting_balances($conn, 2)['credit_paise'], 'Paise overpayment saved');
accounting_query($conn, "INSERT INTO rent(user_id,month,rent_amount,status) VALUES(2,'April 2026',1,'Due')");
allocate_bulk_payment($conn, 2, '0.01', 'wallet', 'wallet1', 'wallet1', null, true);
check(99, accounting_balances($conn, 2)['net_paise'], 'Wallet transfers exactly one paise');
check('Partial', mysqli_fetch_row(accounting_query($conn, 'SELECT status FROM rent WHERE user_id=2'))[0], 'One paise does not settle one rupee');
accounting_specific_payment($conn, 2, 'advance', 0, '50', 'Cash', 'cash3', 'receipt3');
try {
    accounting_atomic($conn, function () use ($conn) {
        allocate_bulk_payment($conn, 2, '50', 'wallet', 'fail', 'fail', null, true);
        throw new RuntimeException('Simulated failure');
    });
} catch (RuntimeException $e) {}
check(5000, accounting_balances($conn, 2)['credit_paise'], 'Failed outer transaction restores wallet');
check(0, (int)mysqli_fetch_row(accounting_query($conn, "SELECT COUNT(*) FROM payments WHERE sys_tx_id='fail'"))[0], 'Failed transaction leaves no postings');
try { accounting_specific_payment($conn, 3, 'electricity', 1, '50', 'Cash', 'wrong', 'wrong'); throw new Exception('Ownership check absent'); }
catch (RuntimeException $e) { $checks++; }
check(0, accounting_balances($conn, 3)['credit_paise'], 'Wrong resident cannot pay another invoice');
foreach ([['bill_date'=>'2099-01-01'], ['previous_reading'=>'0abc'], ['rent_amount'=>'9999.99'], ['maintenance'=>'499.99'], ['dues'=>'10800'], ['rate_per_unit'=>'-8'], ['current_reading'=>'-1'], ['previous_reading'=>'99'], ['bill_month'=>'2026-13'], ['rent_amount'=>'10000.001']] as $change) {
    try {
        accounting_atomic($conn, fn()=>accounting_validate_bill($conn, 1, array_merge($input, $change)));
        throw new Exception('Invalid invoice accepted');
    } catch (InvalidArgumentException $e) { $checks++; }
}
check(0, accounting_atomic($conn, fn()=>accounting_validate_bill($conn, 1, array_merge($input, ['current_reading'=>'0'])))['units'], 'Zero consumption is valid');
accounting_query($conn, "INSERT INTO electricity(user_id,month,amount,rent_amount,total_amount,status) VALUES(4,'January 2026',448,10000,10448,'Partial')");
$legacyBill = mysqli_insert_id($conn);
accounting_query($conn, "INSERT INTO payments(user_id,bill_type,bill_id,paid_amount,adjustment_type,adjustment_amount) VALUES(4,'electricity',$legacyBill,4248,'remaining',-6200)");
check(620000, accounting_balances($conn, 4)['net_paise'], 'Legacy negative adjustment does not extinguish arrears');
check(620000, accounting_balances($conn, 4, '2026-01')['net_paise'], 'Monthly view deducts receipt once');
// Replay and duplicate external-reference protection.
try { allocate_bulk_payment($conn, 2, '22001', 'UPI', 'utr1', 'receipt1'); throw new Exception('Changed replay accepted'); }
catch (RuntimeException $e) { $checks++; }
try { allocate_bulk_payment($conn, 3, '100', 'UPI', 'utr1', 'other-reference'); throw new Exception('Duplicate UTR accepted'); }
catch (RuntimeException $e) { $checks++; }
check(0, accounting_balances($conn, 3)['credit_paise'], 'Duplicate UTR leaves other resident unchanged');
accounting_onboarding($conn, 3, '0', 'Cash', 'zero', 'zero');
check(null, mysqli_fetch_row(accounting_query($conn, 'SELECT rent_billing_mode FROM users WHERE id=3'))[0], 'No joining receipt means no invented mode');
accounting_onboarding($conn, 3, '20000', 'UPI', 'new-join-utr', 'later-joining');
check('advance', mysqli_fetch_row(accounting_query($conn, 'SELECT rent_billing_mode FROM users WHERE id=3'))[0], 'Deferred verified joining payment selects advance automatically');
$firstPayment = (int)mysqli_fetch_row(accounting_query($conn,"SELECT id FROM payments WHERE sys_tx_id='later-joining' ORDER BY id LIMIT 1"))[0];
accounting_reverse_receipt($conn, $firstPayment, 'Test mistaken receipt');
check(1000000, accounting_balances($conn,3)['net_paise'], 'Receipt reversal reopens the joining invoice');
check('0.00', mysqli_fetch_row(accounting_query($conn,"SELECT SUM(paid_amount) FROM payments WHERE user_id=3 AND bill_type='security_deposit'"))[0], 'Receipt reversal also reverses its deposit split');
try { accounting_reverse_receipt($conn, $firstPayment, 'Repeated'); throw new Exception('Repeated reversal accepted'); }
catch (RuntimeException $e) { $checks++; }
check(1000000, accounting_balances($conn,3)['net_paise'], 'Repeated reversal cannot double the debt');

// Opaque authentication sessions, role restrictions, expiry and password-change revocation.
require_once __DIR__ . '/../website/backend/includes/api_auth.php';
accounting_query($conn,"ALTER TABLE users ADD username VARCHAR(50), ADD password VARCHAR(255)");
accounting_query($conn,"CREATE TEMPORARY TABLE api_sessions(token_hash CHAR(64) PRIMARY KEY,account_id INT,role VARCHAR(20),password_fingerprint CHAR(64),expires_at DATETIME,revoked_at DATETIME NULL) ENGINE=InnoDB");
accounting_query($conn,"UPDATE users SET username='test',password='hash-one' WHERE id=1");
$token = api_issue_token($conn, 1, 'resident', 'hash-one');
check(1, api_validate_token($conn, $token, 'resident')['id'], 'Issued session identifies actual account');
check(null, api_validate_token($conn, $token, 'admin'), 'Resident cannot call admin API');
check(null, api_validate_token($conn, base64_encode(json_encode(['id'=>1,'role'=>'admin']))), 'Forged legacy identity rejected');
check(null, api_validate_token($conn, str_repeat('a',64)), 'Unissued opaque token rejected');
accounting_query($conn,"UPDATE users SET password='hash-two' WHERE id=1");
check(null, api_validate_token($conn, $token), 'Password change invalidates old sessions');
$token = api_issue_token($conn, 1, 'resident', 'hash-two');
accounting_query($conn,"UPDATE api_sessions SET expires_at='2000-01-01'");
check(null, api_validate_token($conn, $token), 'Expired session rejected');
$token = api_issue_token($conn, 1, 'resident', 'hash-two');
accounting_query($conn,"UPDATE users SET status='inactive' WHERE id=1");
check(null, api_validate_token($conn, $token), 'Inactive account cannot use existing session');
accounting_query($conn, 'INSERT INTO users(id) VALUES(5)');
accounting_record_existing_deposit($conn, 5, '6000.01', 'paper-5a', 'historical-5a', '2026-01-01');
accounting_record_existing_deposit($conn, 5, '6000.01', 'paper-5a', 'historical-5a', '2026-01-01');
check(600001, accounting_deposit_paid($conn, 5), 'Historical deposit retry does not double-count');
try {
    accounting_record_existing_deposit($conn, 5, '100', 'paper-5a', 'historical-5b', '2026-01-01');
    throw new LogicException('Duplicate original receipt was accepted.');
} catch (InvalidArgumentException $expected) {
    check(600001, accounting_deposit_paid($conn, 5), 'Historical receipt cannot be recorded twice');
}
accounting_record_existing_deposit($conn, 5, '3999.99', 'paper-5b', 'historical-5c', '2026-01-02');
check(1000000, accounting_deposit_paid($conn, 5), 'Partial historical deposits add up exactly');
check(null, mysqli_fetch_row(accounting_query($conn, 'SELECT rent_billing_mode FROM users WHERE id=5'))[0], 'Historical deposit does not infer a rent agreement');
accounting_query($conn, "INSERT INTO users(id,fixed_rent,fixed_maintenance,rent_billing_mode) VALUES(6,100.01,0,'arrears'),(7,100.00,0,'arrears')");
foreach (['March 2026','January 2026','April 2026','February 2026'] as $month) {
    accounting_query($conn, "INSERT INTO rent(user_id,month,rent_amount,status) VALUES(6,'$month',100.01,'Due')");
}
check(40004, accounting_balances($conn, 6)['net_paise'], 'Four months unpaid simultaneously');
allocate_bulk_payment($conn, 6, '150.02', 'Cash', 'four-month-cash', 'four-month-receipt');
$postings = mysqli_fetch_all(accounting_query($conn, "SELECT month,paid_amount FROM payments WHERE user_id=6 ORDER BY id"), MYSQLI_ASSOC);
check([
    ['month'=>'January 2026','paid_amount'=>'100.01'],
    ['month'=>'February 2026','paid_amount'=>'50.01'],
], $postings, 'Four-month lump sum posts in invoice-month order');
foreach (['2026-01'=>0, '2026-02'=>5000, '2026-03'=>10001, '2026-04'=>10001] as $month=>$due) {
    check($due, accounting_balances($conn, 6, $month)['net_paise'], "Individual FIFO balance for $month");
}

$generate = function (string $month, string $display) use ($conn, $input): int {
    $invoice = array_replace($input, ['bill_month'=>$month, 'bill_date'=>'2026-02-28',
        'current_reading'=>'0', 'rent_amount'=>'100.00', 'maintenance'=>'0.00']);
    return accounting_atomic($conn, function () use ($conn, $invoice, $display) {
        $validated = accounting_validate_bill($conn, 7, $invoice);
        return accounting_post_generated_bill($conn, 7, $display, $invoice['bill_date'], 0, 0, $validated, '', 'wallet-test-' . $invoice['bill_month']);
    });
};
$generate('2026-01', 'January 2026');
allocate_bulk_payment($conn, 7, '100.01', 'Cash', 'carry-cash', 'carry-receipt');
check(1, accounting_balances($conn, 7)['credit_paise'], 'One paise credit awaits the next generated bill');
$nextBill = $generate('2026-02', 'February 2026');
check(1, accounting_bill_paid($conn, 7, 'electricity', $nextBill), 'Generation automatically allocates wallet credit to the next invoice');
check(9999, accounting_balances($conn, 7)['net_paise'], 'New bill has exact remaining balance');
check(0, accounting_balances($conn, 7)['credit_paise'], 'Applied credit is removed from wallet');
check('Partial', mysqli_fetch_row(accounting_query($conn, "SELECT status FROM electricity WHERE id=$nextBill"))[0], 'Generated invoice status reflects the applied credit');

$audit = AccountingReconciler::reconcileRenter($conn, 7);
check(true, $audit['is_balanced'], 'Signed receipt, wallet and generated invoices reconcile');
check([], $audit['mismatches'], 'Balanced invoices produce no drift');
check('99.99', $audit['net_payable'], 'Net payable includes one-paise wallet transfer exactly once');
check(hash_hmac('sha256', '7_0.01_carry', 'accounting-test-only-signing-key'),
    generate_payment_hash(7, '0.01', 'carry'), 'Existing signing wire format remains compatible');
check([], AccountingReconciler::reconcileRenter($conn, 2)['mismatches'], 'Adjusted charges reconcile with FIFO, partial payments and unspent wallet');
check([], AccountingReconciler::reconcileRenter($conn, 3)['mismatches'], 'Receipt reversals preserve reconciliation');
check('-0.01', AccountingReconciler::fromPaise(AccountingReconciler::toPaise('-0.01')), 'Exact signed paise');
foreach (['3e2', '1.999', ' 1.00', '1,234.56'] as $invalid) {
    try {
        AccountingReconciler::toPaise($invalid);
        throw new LogicException('Invalid decimal accepted.');
    } catch (InvalidArgumentException $expected) { $checks++; }
}
// Simulate corruption only in this connection's temporary tables. The production posting table is append-only.
accounting_query($conn, "UPDATE payments SET paid_amount=paid_amount+0.01 WHERE user_id=7 AND bill_id=$nextBill AND bill_type='elec_rent'");
$audit = AccountingReconciler::reconcileRenter($conn, 7);
check(false, $audit['is_balanced'], 'One paise of receipt allocation drift is detected on a partial invoice');
$receiptIssues = array_values(array_filter($audit['mismatches'], fn($m) => $m['field'] === 'receipt allocations'));
check(1, count($receiptIssues), 'One receipt disagrees with its posted allocations');
check($nextBill, $receiptIssues[0]['bill_id'], 'Mismatch identifies the owned invoice');
check(1, $receiptIssues[0]['drift_paise'], 'Receipt allocation drift is exactly one paise');
check($nextBill, $audit['signature_issues'][0]['bill_id'], 'One-paise change invalidates the original posting signature');
check('0.02', accounting_query($conn, "SELECT paid_amount FROM payments WHERE user_id=7 AND bill_id=$nextBill AND bill_type='elec_rent'")->fetch_row()[0], 'Audit does not repair evidence');
accounting_query($conn, "UPDATE users SET advance_payment=0.03 WHERE id=7");
accounting_query($conn, "UPDATE electricity SET total_amount=total_amount+0.02 WHERE id=$nextBill");
$issues = array_column(AccountingReconciler::reconcileRenter($conn, 7)['mismatches'], 'drift_paise', 'field');
check(3, $issues['wallet credit'], 'Stored wallet can drift independently of posted credit');
$walletAudit = AccountingReconciler::reconcileRenter($conn, 7);
check(3, $walletAudit['posting_net_payable_paise'] - $walletAudit['net_payable_paise'],
    'Reconciliation preserves the recorded wallet and exposes the independently posted balance');
check(2, $issues['invoice total'], 'Invoice components independently cross-check stored total');
accounting_query($conn, "UPDATE electricity SET total_amount=total_amount+0.04,extra_charges=extra_charges+0.04 WHERE id=$adjustmentBill");
$issues = array_column(AccountingReconciler::reconcileRenter($conn, 2)['mismatches'], 'drift_paise', 'field');
check(4, $issues['adjusted total'], 'Adjustment audit catches coordinated component and total drift');
$partialRent = accounting_query($conn, "SELECT id FROM rent WHERE user_id=6 AND status='Partial'")->fetch_row()[0];
accounting_query($conn, "UPDATE rent SET rent_amount=rent_amount+0.01 WHERE id=$partialRent");
$issues = array_column(AccountingReconciler::reconcileRenter($conn, 6)['mismatches'], 'drift_paise', 'field');
check(1, $issues['invoice total at posting'], 'Receipt snapshot checks a standalone rent charge with unchanged partial status');
accounting_query($conn, "INSERT INTO users(id) VALUES(81)");
accounting_record_deposit($conn, 81, '0.01', 'Cash', 'deposit-81', 'deposit-receipt-81');
$depositId = (int)accounting_query($conn, "SELECT id FROM payments WHERE user_id=81")->fetch_row()[0];
accounting_reverse_receipt($conn, $depositId, 'Fixture deposit refund');
check(true, AccountingReconciler::reconcileRenter($conn, 81)['is_balanced'], 'Complete deposit reversal reconciles');
accounting_query($conn, "DELETE FROM payments WHERE user_id=81 AND payment_mode='Reversal'");
$audit = AccountingReconciler::reconcileRenter($conn, 81);
check(false, $audit['is_balanced'], 'Incomplete one-paise deposit reversal is unbalanced');
$issues = array_column($audit['mismatches'], 'drift_paise', 'field');
check(1, $issues['missing reversal leg'], 'Missing deposit leg identifies exactly one paise');
check(1, $issues['deposit liability'], 'Deposit liability independently detects the unreturned paise');
$reverse = accounting_query($conn, "SELECT reversal_reference FROM accounting_reversals WHERE original_reference='deposit-receipt-81'")->fetch_row()[0];
for ($i = 0; $i < 2; $i++) {
    accounting_post($conn, 81, 'security_deposit', 0, 'Security Deposit', -1, 'Reversal', -1, 'deposit-receipt-81', $reverse);
}
$issues = array_column(AccountingReconciler::reconcileRenter($conn, 81)['mismatches'], 'drift_paise', 'field');
check(-1, $issues['excess reversal leg'], 'Duplicate reversal is one excess negative paise');
check(-1, $issues['deposit liability'], 'Excess refund is isolated from wallet and rent');
accounting_query($conn, "UPDATE users SET status='inactive', move_out_date='2026-02-28' WHERE id=7");
try {
    $generate('2026-03', 'March 2026');
    throw new LogicException('Generated a bill after move-out.');
} catch (InvalidArgumentException $e) {
    check('Regular billing is closed for this tenancy.', $e->getMessage(), 'Tenant lock protects billing after move-out');
}
accounting_query($conn, "UPDATE users SET status='inactive',move_out_date='2026-01-31',rent_billing_mode='advance' WHERE id=81");
$finalInput = array_replace($input, ['bill_date'=>'2026-02-01','bill_month'=>'2026-01',
    'final_bill'=>1,'rent_amount'=>'0','maintenance'=>'500','previous_reading'=>'0','current_reading'=>'1']);
$final = accounting_atomic($conn, fn()=>accounting_validate_bill($conn, 81, $finalInput));
check(true, $final['final_bill'], 'Explicit final bill settles the move-out month');
check('0.00', $final['values']['rent_amount'], 'Final advance invoice has no next-month rent');
require_once __DIR__.'/../website/backend/includes/tenancies.php';
require_once __DIR__.'/../website/backend/includes/accounting_reports.php';
accounting_query($conn,"CREATE TEMPORARY TABLE tenancy_settlements(user_id INT PRIMARY KEY,deposit DECIMAL(10,2),wallet DECIMAL(10,2),applied DECIMAL(10,2),refunded DECIMAL(10,2),refund_reference VARCHAR(100) UNIQUE,actor_id INT)");
accounting_query($conn,"INSERT INTO users(id) VALUES(91),(92)");
accounting_onboarding($conn,92,'4500.01','Cash','partial92','partial92');
check(450001,accounting_deposit_paid($conn,92),'Partial joining deposit');
accounting_record_deposit($conn,92,'5499.99','Cash','balance92','balance92');
check(1000000,accounting_deposit_paid($conn,92),'Deposit completed in instalments');
accounting_onboarding($conn,91,'20000','Cash','join91','join91');
try {
    accounting_atomic($conn,fn()=>accounting_validate_bill($conn,91,array_replace($input,['bill_month'=>'2026-02'])));
    throw new LogicException('Skipped first invoice');
} catch (InvalidArgumentException $e) {
    check(true,str_contains($e->getMessage(),'joining month'),'First invoice cannot skip January');
}
check(1100000,tenancy_deposit(['deposit_policy'=>'combined'],1000000,100000),'Combined policy');
check(1000000,tenancy_deposit([],1000000,100000),'Rent only default');
accounting_query($conn,"UPDATE users SET status='inactive',move_out_date='2026-01-31' WHERE id=91");
$before = accounting_report($conn)['former_paise'];
tenancy_final_invoice($conn,91,['reading'=>'1','rate'=>'8','charges'=>'0.01','reason'=>'Repair']);
check($before+50801,accounting_report($conn)['former_paise'],'Former resident receivable');
tenancy_settle($conn,91,1,'refund91',949199,50801);
check(0,accounting_deposit_paid($conn,91),'Deposit fully released');
check($before,accounting_report($conn)['former_paise'],'Settlement applied once');
check(true,AccountingReconciler::reconcileRenter($conn,91)['is_balanced'],'Settlement reconciles');
try {
    tenancy_settle($conn,91,1,'refund91',949199,50801);
    throw new LogicException('Settlement replayed');
} catch (InvalidArgumentException $e) {
    check('Already settled.',$e->getMessage(),'No second refund');
}
try {
    allocate_bulk_payment($conn,91,'1','Cash','late91','late91');
    throw new LogicException('Settlement reopened');
} catch (InvalidArgumentException $e) {
    check(0,accounting_balances($conn,91)['credit_paise'],'Closed tenancy rejects payments');
}
check(150000,billing_prorate(310000,'2026-01-17'),'Joining day is included');
check(10000,billing_prorate(290000,'2024-02-29'),'Leap day rent');
accounting_query($conn,"INSERT INTO users(id,joining_date,fixed_rent) VALUES(93,'2026-01-17',3100)");
accounting_event($conn,'joining_proration',93,'2026-01',['paise'=>150000]);
accounting_onboarding($conn,93,'11500','Cash','join93','join93');
check('1500.00',accounting_query($conn,'SELECT rent_amount FROM rent WHERE user_id=93')->fetch_row()[0],'Advance joining rent prorated');
billing_instruction($conn,93,'rent_schedule',['period'=>'2026-02','rent'=>'3500.01']);
billing_instruction($conn,93,'reading',['period'=>'2026-01','reading'=>'100','rate'=>'8']);
check('4800.01',accounting_query($conn,'SELECT total_amount FROM electricity WHERE user_id=93')->fetch_row()[0],'Scheduled advance rent in correct month');
billing_instruction($conn,93,'meter_change',['period'=>'2026-02','opening'=>'2','closing'=>'100']);
billing_instruction($conn,93,'reading',['period'=>'2026-02','reading'=>'9','rate'=>'8']);
check('4056.01',accounting_query($conn,'SELECT total_amount FROM electricity WHERE user_id=93 ORDER BY id DESC')->fetch_row()[0],'Replacement uses new opening');
try {
    billing_close_period($conn,'2026-01');
    throw new LogicException('Closed an unreconciled period');
} catch (InvalidArgumentException $e) {
    check(true,str_contains($e->getMessage(),'resident'),'Incomplete history prevents period closing');
}
// Simulate a transport outage without allowing a connection to an external SMTP host.
$shared = getenv('RMS_LOCAL_SHARED');
putenv('RMS_LOCAL_SHARED='.__FILE__.'/missing');
accounting_query($conn,"UPDATE users SET email='fixture@example.test', name='Test Resident' WHERE id=93");
accounting_query($conn,"INSERT INTO electricity(user_id,month,bill_invoice_id,total_amount) VALUES
    (93,'March 2026','retry-1',100),(93,'April 2026','retry-2',100),(93,'May 2026','retry-3',100)");
$firstId = $conn->insert_id;
foreach (range($firstId,$firstId+2) as $id) {
    accounting_atomic($conn,fn()=>bill_notice_queue($conn,93,$id));
    check('retry',bill_notice_send($conn,93,$id),'Transport error schedules retry');
    check('queued',bill_notice_send($conn,93,$id),'No immediate duplicate send during backoff');
    check('missing',bill_notice_send($conn,7,$id),'Different resident cannot claim email');
}
$lastId = $firstId+2;
accounting_query($conn,"DELETE FROM electricity WHERE id=$firstId");
accounting_query($conn,"UPDATE users SET email='changed@example.test' WHERE id=93");
// Advance the retry clock in the temporary table only. Production events are append-only.
accounting_query($conn,"UPDATE accounting_events SET detail=JSON_SET(detail,'$.retry_at',0)
    WHERE event_type='bill_email_retry' AND reference<>'bill-email-$lastId'");
bill_notice_retries($conn);
check(2,(int)accounting_query($conn,"SELECT COUNT(*) FROM accounting_events WHERE event_type='bill_email_cancelled'")->fetch_row()[0],
    'Changed destination and deleted bill both stop retries');
accounting_query($conn,"UPDATE users SET email='fixture@example.test' WHERE id=93");
accounting_query($conn,"UPDATE accounting_events SET detail=JSON_SET(detail,'$.retry_at',0)
    WHERE event_type='bill_email_retry' AND reference='bill-email-$lastId'");
check([],bill_notice_retries($conn,'other@example.test'),'Local worker ignores unrelated queued destinations');
check('skipped',bill_notice_send($conn,93,$lastId,'other@example.test'),'Direct retry rechecks the mailbox inside the claim');
check(1,bill_notice_pending($conn,'fixture@example.test')->num_rows,'Skipped retry stays pending for the original mailbox');
check(['retry'],bill_notice_retries($conn,'fixture@example.test'),'Matching local mailbox can claim a due retry');
check(2,(int)accounting_query($conn,"SELECT COUNT(*) FROM accounting_events WHERE event_type='bill_email_retry' AND reference='bill-email-$lastId'")->fetch_row()[0],
    'Second failure recorded for the unchanged invoice');
check(5,(int)accounting_query($conn,"SELECT COUNT(*) FROM app_notifications WHERE user_id=93")->fetch_row()[0],
    'Retries never duplicate alerts, including scheduled readings');
// Simulate a worker stopping after SMTP submission but before writing the outcome.
accounting_event($conn,'bill_email_sending',93,"bill-email-$lastId",['attempt'=>3,'retry_at'=>time()-1]);
check(['review'],bill_notice_retries($conn),'An interrupted send requires review');
check([],bill_notice_retries($conn),'Review jobs are not redelivered on subsequent scans');
check('review',bill_notice_send($conn,93,$lastId),'Direct retries also respect review status');
putenv($shared === false ? 'RMS_LOCAL_SHARED' : 'RMS_LOCAL_SHARED='.$shared);
echo "$checks total unit and database checks passed\n";
