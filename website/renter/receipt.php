<?php
session_start();
require_once "../db.php";

if (!isset($_SESSION['user_id']) && !isset($_SESSION['admin'])) {
    header("Location: ../login.php");
    exit;
}

$user_id = (isset($_SESSION['admin']) && isset($_GET['uid'])) ? intval($_GET['uid']) : ($_SESSION['user_id'] ?? 0);

if (!$user_id) {
    die("Invalid access.");
}
$month = $_GET['month'] ?? '';
$bill_id_param = $_GET['bill_id'] ?? null;

// Fetch user info
$user_stmt = mysqli_prepare($conn, "SELECT name, room_no, phone FROM users WHERE id = ?");
mysqli_stmt_bind_param($user_stmt, "i", $user_id);
mysqli_stmt_execute($user_stmt);
$user_res = mysqli_stmt_get_result($user_stmt);
$user = mysqli_fetch_assoc($user_res);

$receipt = [
    'user_name' => $user['name'] ?? 'N/A',
    'room_no' => 'Room No. ' . ($user['room_no'] ?? 'N/A'),
    'phone' => '+91 ' . ltrim(str_replace('+91', '', $user['phone']), ' '),
    'residence' => HOUSE_NAME,
    'charges' => []
];

// Fetch payment record
if ($bill_id_param) {
    $pay_stmt = mysqli_prepare($conn, "SELECT * FROM payments WHERE user_id = ? AND month = ? AND bill_id = ? ORDER BY id DESC LIMIT 1");
    mysqli_stmt_bind_param($pay_stmt, "isi", $user_id, $month, $bill_id_param);
} else {
    $pay_stmt = mysqli_prepare($conn, "SELECT * FROM payments WHERE user_id = ? AND month = ? ORDER BY id DESC LIMIT 1");
    mysqli_stmt_bind_param($pay_stmt, "is", $user_id, $month);
}
mysqli_stmt_execute($pay_stmt);
$pay_res = mysqli_stmt_get_result($pay_stmt);
$payment = mysqli_fetch_assoc($pay_res);

if (!$payment) {
    http_response_code(404);
    echo "<div style='padding:40px; text-align:center; font-family:sans-serif;'><h3>Receipt Not Found!</h3><p>Payment record for the requested month could not be located.</p><a href='my-payments.php'>Go Back</a></div>";
    exit;
}

$receipt['date'] = date('d M Y, h:i A', strtotime($payment['payment_date'] . ' ' . ($payment['payment_time'] ?? '00:00:00')));
$receipt['payment_id'] = $payment['sys_tx_id'] ?: 'SYS_TX_' . $payment['id'];
$receipt['payment_method'] = $payment['payment_mode'] ?? 'UPI';
$receipt['utr'] = $payment['transaction_id'] ?: 'N/A';
$receipt['total_amount'] = format_inr($payment['paid_amount'], 2);

function numberToWords($number) {
    $no = floor($number);
    $point = round($number - $no, 2) * 100;
    $hundred = null;
    $digits_1 = strlen($no);
    $i = 0;
    $str = array();
    $words = array('0' => '', '1' => 'One', '2' => 'Two',
    '3' => 'Three', '4' => 'Four', '5' => 'Five', '6' => 'Six',
    '7' => 'Seven', '8' => 'Eight', '9' => 'Nine',
    '10' => 'Ten', '11' => 'Eleven', '12' => 'Twelve',
    '13' => 'Thirteen', '14' => 'Fourteen',
    '15' => 'Fifteen', '16' => 'Sixteen', '17' => 'Seventeen',
    '18' => 'Eighteen', '19' =>'Nineteen', '20' => 'Twenty',
    '30' => 'Thirty', '40' => 'Forty', '50' => 'Fifty',
    '60' => 'Sixty', '70' => 'Seventy',
    '80' => 'Eighty', '90' => 'Ninety');
    $digits = array('', 'Hundred', 'Thousand', 'Lakh', 'Crore');
    while ($i < $digits_1) {
      $divider = ($i == 2) ? 10 : 100;
      $number = floor($no % $divider);
      $no = floor($no / $divider);
      $i += ($divider == 10) ? 1 : 2;
      if ($number) {
        $plural = (($counter = count($str)) && $number > 9) ? 's' : null;
        $hundred = ($counter == 1 && $str[0]) ? ' and ' : null;
        $str [] = ($number < 21) ? $words[$number] .
            " " . $digits[$counter] . $plural . " " . $hundred
            :
            $words[floor($number / 10) * 10]
            . " " . $words[$number % 10] . " "
            . $digits[$counter] . $plural . " " . $hundred;
      } else $str[] = null;
    }
    $str = array_reverse($str);
    $result = implode('', $str);
    $points = ($point) ? " and " . $words[$point / 10] . " " . $words[$point = $point % 10] . " Paise" : '';
    return '(Rupees ' . trim($result . $points) . ' Only)';
}

$receipt['amount_words'] = numberToWords($payment['paid_amount']);
$receipt['bill_month'] = $payment['month'];
$receipt['bill_id'] = 'BIL-' . date('Ym', strtotime("1 " . $payment['month'])) . '-' . str_pad($payment['bill_id'] ?? $payment['id'], 6, '0', STR_PAD_LEFT);

$charges = [];
$due_date = 'N/A';
$total_paid_so_far = 0;

if ($bill_id_param) {
    $all_pay_stmt = mysqli_prepare($conn, "SELECT * FROM payments WHERE user_id = ? AND month = ? AND bill_id = ? AND bill_type IN ('elec_rent', 'electricity', 'rent') ORDER BY id ASC");
    mysqli_stmt_bind_param($all_pay_stmt, "isi", $user_id, $month, $bill_id_param);
} else {
    $all_pay_stmt = mysqli_prepare($conn, "SELECT * FROM payments WHERE user_id = ? AND month = ? ORDER BY id ASC");
    mysqli_stmt_bind_param($all_pay_stmt, "is", $user_id, $month);
}
mysqli_stmt_execute($all_pay_stmt);
$all_pay_res = mysqli_stmt_get_result($all_pay_stmt);

$pay_count = 1;
$modes = [];
while ($p = mysqli_fetch_assoc($all_pay_res)) {
    $tx_id = $p['sys_tx_id'] ?: 'SYS_TX_' . $p['id'];
    $charges[] = [
        'particular' => 'Payment ' . $pay_count . ' (' . $tx_id . ')',
        'amount' => format_inr($p['paid_amount'], 2)
    ];
    $total_paid_so_far += $p['paid_amount'];
    if (!empty($p['payment_mode'])) {
        $modes[] = $p['payment_mode'];
    }
    $pay_count++;
}
$unique_modes = array_unique($modes);
if (count($unique_modes) > 1) {
    $receipt['payment_method_display'] = 'Multiple Modes';
    $receipt['payment_method_type'] = 'Multiple';
} else {
    $single_mode = count($unique_modes) == 1 ? array_values($unique_modes)[0] : 'System Adjusted';
    $receipt['payment_method_display'] = $single_mode;
    $receipt['payment_method_type'] = $single_mode;
}
$receipt['payment_method'] = $receipt['payment_method_display'];

if ($payment['bill_type'] == 'electricity' || $payment['bill_type'] == 'elec_rent') {
    $receipt['bill_type'] = 'Monthly Maintenance';
    $bill_stmt = mysqli_prepare($conn, "SELECT * FROM electricity WHERE id = ? AND user_id = ?");
    $bid = $payment['bill_id'];
    mysqli_stmt_bind_param($bill_stmt, "ii", $bid, $user_id);
    mysqli_stmt_execute($bill_stmt);
    $bill = mysqli_fetch_assoc(mysqli_stmt_get_result($bill_stmt));
    if ($bill) {
        $due_date = $bill['due_date'] ? date('d M Y', strtotime($bill['due_date'])) : 'N/A';
        
        // Fix: always show the breakdown if it's an electricity record, because elec_rent and electricity are often split.
        $breakdown = [];
        if ($bill['rent_amount'] > 0) $breakdown[] = ['particular' => 'Room Rent', 'amount' => format_inr($bill['rent_amount'], 2)];
        $elec_amt = ($bill['current_reading'] - $bill['previous_reading']) * $bill['rate_per_unit'];
        if ($elec_amt > 0) $breakdown[] = ['particular' => 'Electricity Charges', 'amount' => format_inr($elec_amt, 2)];
        if ($bill['maintenance'] > 0) $breakdown[] = ['particular' => 'Maintenance', 'amount' => format_inr($bill['maintenance'], 2)];
        if ($bill['dues'] > 0) $breakdown[] = ['particular' => 'Previous Dues', 'amount' => format_inr($bill['dues'], 2)];
        if ($bill['extra_charges'] > 0) $breakdown[] = ['particular' => ($bill['extra_charges_desc'] ?: 'Extra Charges'), 'amount' => format_inr($bill['extra_charges'], 2)];
        
        if (!empty($breakdown)) {
            $charges = array_merge($breakdown, [['particular' => '--- Payments Received ---', 'amount' => '']], $charges);
        }
    }
} elseif ($payment['bill_type'] == 'rent') {
    $receipt['bill_type'] = 'Rent Bill';
    $bill_stmt = mysqli_prepare($conn, "SELECT due_date FROM rent WHERE id = ? AND user_id = ?");
    $bid = $payment['bill_id'];
    mysqli_stmt_bind_param($bill_stmt, "ii", $bid, $user_id);
    mysqli_stmt_execute($bill_stmt);
    $bill = mysqli_fetch_assoc(mysqli_stmt_get_result($bill_stmt));
    if ($bill) {
        $due_date = $bill['due_date'] ? date('d M Y', strtotime($bill['due_date'])) : 'N/A';
    }
} else {
    $receipt['bill_type'] = ucfirst($payment['bill_type']);
}

$receipt['due_date'] = $due_date;

if ($payment['adjustment_amount'] > 0) {
    if ($payment['adjustment_type'] == 'extra') {
        $charges[] = ['particular' => 'Extra Paid (Added to Advance)', 'amount' => '+' . format_inr($payment['adjustment_amount'], 2)];
    } else if ($payment['adjustment_type'] == 'remaining') {
        $charges[] = ['particular' => 'Used from Advance', 'amount' => format_inr($payment['adjustment_amount'], 2)];
        $total_paid_so_far += $payment['adjustment_amount'];
    }
}

$receipt['total_amount'] = format_inr($total_paid_so_far, 2);
$receipt['amount_words'] = numberToWords($total_paid_so_far);

$receipt['charges'] = $charges;

$receipt['upi_id'] = (getenv('RMS_WORKSPACE') !== false ? RMS_UPI_PAYEE : 'madhavkunj@upi');
$receipt['bank_name'] = 'HDFC Bank';
$receipt['account_holder'] = HOUSE_NAME;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment Receipt</title>
    <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=maliksync">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    
    <!-- Immediate Theme Setter to prevent flashes -->
    <script>
        (function() {
            if (localStorage.getItem('theme') === 'dark') {
                document.documentElement.classList.add('dark-theme');
            }
        })();
    </script>
    <style>
        :root {
            --primary: #4A3AFF;
            --primary-light: #F0EDFF;
            --success: #10B981;
            --success-light: #D1FAE5;
            --danger: #EF4444;
            --text-dark: #1F2937;
            --text-gray: #6B7280;
            --border: #E5E7EB;
            --bg-body: #F3F4F6;
        }

        * { margin: 0; padding: 0; box-sizing: border-box; }
        
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            background: var(--bg-body);
            color: var(--text-dark);
            padding: 40px 20px;
        }

        .receipt-container {
            max-width: 1000px;
            margin: 0 auto;
            background: #fff;
            border-radius: 16px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.05);
            padding: 40px;
            position: relative;
        }

        /* HEADER */
        .header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 40px;
            border-bottom: 1px solid var(--border);
            padding-bottom: 30px;
        }

        .h-left, .h-center, .h-right {
            flex: 1;
        }

        .h-center {
            text-align: center;
        }

        .h-right {
            text-align: right;
            display: flex;
            flex-direction: column;
            align-items: flex-end;
        }

        .logo-text {
            margin-bottom: 20px;
        }

        .address-info {
            font-size: 13px;
            color: #374151;
            line-height: 1.6;
            margin-bottom: 16px;
            font-weight: 500;
        }

        .contact-info {
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 12px;
            color: #374151;
            font-weight: 600;
        }

        .contact-info i {
            color: var(--primary);
            font-size: 16px;
        }
        
        .contact-info span {
            display: flex;
            align-items: center;
            gap: 6px;
            white-space: nowrap;
        }

        .stamp {
            width: 140px;
            height: 140px;
            border: 3px solid #10B981;
            border-radius: 50%;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            color: #10B981;
            font-weight: 800;
            transform: rotate(-15deg);
            margin-bottom: 20px;
            position: relative;
        }
        
        .stamp::before {
            content: '';
            position: absolute;
            top: 6px; left: 6px; right: 6px; bottom: 6px;
            border: 1px dashed #10B981;
            border-radius: 50%;
        }

        .stamp .s-top { position: absolute; top: 12px; font-size: 13px; letter-spacing: 1px; font-weight: 800; }
        .stamp .s-main { font-size: 28px; font-weight: 900; background: #10B981; color: white; padding: 4px 20px; border-radius: 4px; z-index: 1; letter-spacing: 2px; }
        .stamp .s-bottom { position: absolute; bottom: 12px; font-size: 11px; letter-spacing: 1px; font-weight: 800; }
        .stamp .s-stars { position: absolute; display: flex; gap: 8px; font-size: 10px; width: 100%; justify-content: center; }
        .stamp .s-stars.top { top: 32px; }
        .stamp .s-stars.bottom { bottom: 32px; }

        .receipt-date {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            justify-content: flex-end;
        }
        
        .receipt-date i {
            color: var(--primary);
            font-size: 20px;
            margin-top: 2px;
        }

        .receipt-date .rd-text {
            text-align: left;
        }

        .receipt-date .rd-text h5 {
            font-size: 13px;
            color: #000;
            font-weight: 800;
            margin-bottom: 4px;
        }

        .receipt-date .rd-text p {
            font-size: 14px;
            color: #4B5563;
            font-weight: 500;
        }

        /* META GRID */
        .meta-grid {
            display: grid;
            grid-template-columns: 1fr 1fr 1.2fr;
            gap: 20px;
            margin-bottom: 30px;
        }

        .meta-card {
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 24px;
        }

        .card-header {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 20px;
        }

        .card-icon {
            width: 40px;
            height: 40px;
            background: var(--primary-light);
            color: var(--primary);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
        }
        
        .meta-card:nth-child(3) .card-icon {
            background: var(--success-light);
            color: var(--success);
        }

        .card-title {
            font-size: 13px;
            font-weight: 700;
            color: var(--primary);
            letter-spacing: 0.5px;
        }

        .meta-card:nth-child(3) .card-title {
            color: var(--success);
        }

        .user-details h3 {
            font-size: 18px;
            font-weight: 700;
            color: var(--text-dark);
            margin-bottom: 8px;
        }

        .user-details p {
            font-size: 13px;
            color: var(--text-gray);
            line-height: 1.6;
        }
        
        .user-phone {
            margin-top: 12px;
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 13px;
            font-weight: 600;
            color: var(--text-dark);
        }
        
        .user-phone i {
            color: var(--primary);
            font-size: 16px;
        }

        .dl-grid {
            display: grid;
            grid-template-columns: max-content 1fr;
            gap: 12px 16px;
            font-size: 13px;
        }

        .dl-label {
            color: var(--text-gray);
            font-weight: 500;
        }

        .dl-value {
            color: var(--text-dark);
            font-weight: 700;
            text-align: right;
            white-space: nowrap;
        }
        
        .text-danger { color: var(--danger); }

        /* TOTAL SECTION */
        .total-section {
            background: rgba(16, 185, 129, 0.04);
            border: 1px solid rgba(16, 185, 129, 0.1);
            border-radius: 12px;
            padding: 24px 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 30px;
        }

        .ts-left h4 {
            font-size: 12px;
            font-weight: 700;
            color: var(--success);
            letter-spacing: 0.5px;
            margin-bottom: 8px;
        }

        .ts-left h2 {
            font-size: 32px;
            font-weight: 800;
            color: var(--success);
            margin-bottom: 6px;
        }

        .ts-left p {
            font-size: 13px;
            color: var(--text-dark);
            font-weight: 500;
        }

        .ts-divider {
            width: 1px;
            height: 60px;
            background: rgba(16, 185, 129, 0.2);
            margin: 0 40px;
        }

        .ts-right {
            display: flex;
            align-items: center;
            gap: 20px;
            flex: 1;
        }

        .ts-right i {
            font-size: 48px;
            color: var(--success);
        }

        .ts-r-text h4 {
            font-size: 12px;
            font-weight: 700;
            color: var(--success);
            margin-bottom: 8px;
        }

        .status-pill {
            background: var(--success-light);
            color: var(--success);
            padding: 6px 16px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 700;
            display: inline-block;
        }

        /* TABLE SECTION */
        .table-section {
            border: 1px solid var(--border);
            border-radius: 12px;
            overflow: hidden;
            margin-bottom: 30px;
        }

        .table-title {
            padding: 20px 24px;
            font-size: 14px;
            font-weight: 700;
            color: var(--primary);
            border-bottom: 1px solid var(--border);
            letter-spacing: 0.5px;
        }

        .receipt-table {
            width: 100%;
            border-collapse: collapse;
        }

        .receipt-table th {
            background: rgba(74, 58, 255, 0.03);
            color: var(--primary);
            font-size: 12px;
            font-weight: 700;
            text-align: left;
            padding: 16px 24px;
        }

        .receipt-table th:last-child {
            text-align: right;
        }

        .receipt-table td {
            padding: 16px 24px;
            font-size: 14px;
            color: var(--text-dark);
            font-weight: 600;
            border-bottom: 1px solid var(--border);
        }

        .receipt-table td:last-child {
            text-align: right;
        }
        
        .receipt-table tr:last-child td {
            border-bottom: none;
        }

        .table-footer {
            background: #FAFAFB;
            padding: 20px 24px;
            display: flex;
            justify-content: flex-end;
            align-items: center;
            gap: 40px;
            border-top: 1px solid var(--border);
        }
        
        .table-footer span {
            font-size: 15px;
            font-weight: 700;
            color: var(--primary);
        }
        
        .table-footer h3 {
            font-size: 20px;
            font-weight: 800;
            color: var(--primary);
        }

        /* PAYMENT METHOD DETAILS */
        .payment-method-box {
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 30px;
            display: flex;
            align-items: center;
            margin-bottom: 20px;
        }

        .pm-title {
            font-size: 13px;
            font-weight: 700;
            color: var(--primary);
            position: absolute;
            top: -10px; left: 24px;
            background: white;
            padding: 0 10px;
        }
        
        .payment-method-box { position: relative; }

        .pm-logo {
            font-size: 40px;
            font-weight: 900;
            font-style: italic;
            color: #1F2937;
            width: 150px;
            text-align: center;
        }
        
        .pm-logo span { color: #FF7B00; }
        
        .pm-details {
            flex: 1;
            display: grid;
            grid-template-columns: 1fr 1fr 1fr;
            gap: 20px;
            border-left: 1px solid var(--border);
            border-right: 1px solid var(--border);
            padding: 0 30px;
            margin: 0 30px;
        }

        .pm-item {
            position: relative;
        }
        
        .pm-item:not(:last-child)::after {
            content: '';
            position: absolute;
            right: -10px;
            top: 15%;
            height: 70%;
            width: 1px;
            background: #E2E8F0;
        }

        .pm-item h5 {
            font-size: 12px;
            color: var(--text-gray);
            font-weight: 600;
            margin-bottom: 4px;
        }
        
        .pm-item p {
            font-size: 14px;
            color: var(--text-dark);
            font-weight: 600;
        }

        .pm-status {
            display: flex;
            align-items: center;
            gap: 16px;
            width: 250px;
        }
        
        .pm-status i {
            font-size: 28px;
            color: white;
            background: var(--success);
            border-radius: 50%;
        }
        
        .pm-status p {
            font-size: 13px;
            color: var(--text-dark);
            font-weight: 600;
            line-height: 1.4;
        }

        /* FOOTER INFO */
        .footer-info {
            background: #F8F8FC;
            border-radius: 8px;
            padding: 18px 24px;
            display: grid;
            grid-template-columns: 1fr 1fr 1fr;
            gap: 20px;
            margin-bottom: 30px;
            border: 1px solid #EDEDF5;
        }

        .fi-item {
            display: flex;
            align-items: flex-start;
            gap: 16px;
            position: relative;
        }

        .fi-item:not(:last-child)::after {
            content: '';
            position: absolute;
            right: -10px;
            top: 15%;
            height: 70%;
            width: 1px;
            background: rgba(49, 27, 146, 0.15);
        }
        
        .fi-item:last-child { cursor: pointer; transition: 0.2s; }
        .fi-item:last-child:hover { opacity: 0.8; }

        .fi-icon {
            width: 42px; height: 42px;
            background: #EBE8FA;
            color: #311B92;
            border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            font-size: 22px;
            flex-shrink: 0;
        }

        .fi-text h4 {
            font-size: 13px;
            font-weight: 700;
            color: #311B92;
            margin-bottom: 4px;
        }

        .fi-text p {
            font-size: 12px;
            color: #4B5563;
            line-height: 1.5;
            font-weight: 500;
        }

        .bottom-thank {
            text-align: center;
            color: var(--primary);
            position: relative;
        }

        .bottom-thank::before, .bottom-thank::after {
            content: '♥';
            display: inline-block;
            margin: 0 16px;
            font-size: 12px;
        }

        .bottom-thank-inner {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 16px;
            margin-bottom: 8px;
        }
        
        .bottom-thank-inner::before, .bottom-thank-inner::after {
            content: '';
            height: 1px;
            width: 100px;
            background: rgba(74, 58, 255, 0.2);
        }

        .bottom-thank h2 {
            font-family: cursive;
            font-size: 24px;
            font-weight: 600;
            margin: 0 16px;
        }

        .bottom-thank h3 {
            font-size: 14px;
            font-weight: 700;
        }

        @media print {
            @page {
                size: A4;
                margin: 0; /* Removes browser default headers and footers containing the URL */
            }
            body {
                background: white;
                margin: 0;
                padding: 1.5cm; /* Physical margin for the content */
            }
            .receipt-container {
                box-shadow: none !important;
                padding: 0 !important;
                margin: 0 !important;
                border-radius: 0 !important;
                max-width: 100% !important;
                zoom: 0.85;
            }
            .meta-grid {
                grid-template-columns: 1.2fr 1fr 1.3fr !important;
                gap: 12px !important;
            }
            .meta-card {
                padding: 16px !important;
            }
            .card-title, .user-phone {
                white-space: nowrap !important;
            }
            .user-phone {
                font-size: 12px !important;
            }
            .pm-details {
                padding: 0 15px !important;
                margin: 0 15px !important;
                gap: 10px !important;
            }
            .pm-item h5, .pm-item p {
                white-space: nowrap !important;
            }
            .pm-item h5 { font-size: 10px !important; }
            .pm-item p { font-size: 12px !important; }
            .pm-status {
                width: auto !important;
            }
            .footer-info {
                padding: 12px 16px !important;
                gap: 12px !important;
            }
            .fi-item {
                gap: 10px !important;
            }
            .bottom-thank h2 { font-size: 18px !important; margin-bottom: 4px; }
            .bottom-thank h3 { font-size: 11px !important; }
            .btn-close-receipt { display: none !important; }
        }
        
        .btn-close-receipt {
            position: fixed;
            top: 20px;
            left: 20px;
            background: white;
            color: var(--text-dark);
            border: 1px solid var(--border);
            padding: 8px 16px;
            border-radius: 8px;
            text-decoration: none;
            font-weight: 600;
            font-size: 14px;
            display: flex;
            align-items: center;
            gap: 8px;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);
            transition: 0.2s;
            z-index: 1000;
            cursor: pointer;
        }
        .btn-close-receipt:hover {
            background: #F8FAFC;
        }
        .btn-close-receipt:active {
            transform: scale(0.95);
        }

        @media screen and (max-width: 768px) {
            body { padding: 10px; }
            .receipt-container { padding: 20px; border-radius: 12px; }
            .header { flex-direction: column; align-items: center; text-align: center; gap: 20px; padding-bottom: 20px; }
            .h-left, .h-center, .h-right { width: 100%; display: flex; flex-direction: column; align-items: center; text-align: center; gap: 10px; }
            .logo-text > div { justify-content: center; }
            .address-info { text-align: center; }
            .contact-info { flex-direction: column; gap: 5px; }
            .contact-info span:nth-child(2) { display: none; }
            .stamp { transform: scale(0.8) rotate(-15deg); margin-bottom: 0; }
            .receipt-date { justify-content: center; text-align: center; margin-top: 10px; }
            .receipt-date .rd-text { text-align: center; }

            .meta-grid { grid-template-columns: 1fr; gap: 15px; margin-bottom: 20px; }
            .total-section { flex-direction: column; text-align: center; gap: 20px; padding: 20px; margin-bottom: 20px; }
            .ts-divider { width: 100%; height: 1px; margin: 0; }
            .ts-right { flex-direction: column; justify-content: center; width: 100%; gap: 15px; }

            .table-section { margin-bottom: 20px; }
            .table-container { overflow-x: auto; }
            .receipt-table th, .receipt-table td { padding: 12px 10px; font-size: 12px; }
            .table-footer { padding: 15px; flex-direction: column; gap: 5px; text-align: center; justify-content: center; }
            
            .payment-method-box { flex-direction: column; text-align: center; padding: 30px 10px 20px; }
            .pm-title { left: 50%; transform: translateX(-50%); white-space: nowrap; font-size: 11px; }
            .pm-logo { margin-bottom: 15px; width: 100%; }
            .pm-details { grid-template-columns: 1fr 1fr 1fr; border-left: none; border-right: none; border-top: 1px solid var(--border); border-bottom: 1px solid var(--border); padding: 15px 0; margin: 0 0 15px 0; width: 100%; gap: 5px; }
            .pm-item:not(:last-child)::after { display: block; right: -2px; }
            .pm-item h5 { font-size: 10px; }
            .pm-item p { font-size: 11px; word-break: break-word; }
            .pm-status { width: 100%; justify-content: center; }

            .footer-info { grid-template-columns: 1fr 1fr 1fr; gap: 5px; padding: 15px 5px; margin-bottom: 20px; }
            .fi-item { flex-direction: column; align-items: center; text-align: center; gap: 6px; }
            .fi-icon { width: 32px; height: 32px; font-size: 16px; }
            .fi-text h4 { font-size: 9px; margin-bottom: 2px; }
            .fi-text p { font-size: 8px; line-height: 1.2; }
            .fi-item:not(:last-child)::after { display: block; right: -2px; top: 10%; height: 80%; }
            
            .bottom-thank-inner::before, .bottom-thank-inner::after { width: 30px; }
            .bottom-thank h2 { font-size: 14px; white-space: nowrap; margin: 0 8px; }
            
            .btn-close-receipt { position: static; display: block; width: 100%; text-align: center; margin-bottom: 20px; box-shadow: none; }
        }

    </style>
<link rel="stylesheet" href="../assets/css/scrollbars.css?v=1">
</head>
<body>
    
    <button onclick="if(window.history.length > 1) { window.history.back(); } else { window.close(); }" class="btn-close-receipt">
        <i class='bx bx-x' style="font-size: 20px;"></i> Close
    </button>

    <div class="receipt-container">
        
        <!-- Header -->
        <div class="header">
            <div class="h-left">
                <div class="logo-text">
                    <div style="display: flex; align-items: center; gap: 16px;">
                        <!-- SVG Logo -->
                        <div style="width: 70px; height: 60px;">
                            <img src="../assets/img/logo.png?v=<?php echo time(); ?>" alt="Logo" style="width: 100%; height: 100%; object-fit: contain;">
                        </div>
                        <div>
                            <h1 style="font-size: 22px; font-weight: 900; color: #000; letter-spacing: 0.5px; line-height: 1.1; margin-bottom: 4px;"><?= htmlspecialchars(HOUSE_NAME, ENT_QUOTES, "UTF-8") ?></h1>
                            <div style="display: flex; align-items: center; gap: 8px;">
                                <div style="height: 1px; background: #9CA3AF; flex: 1;"></div>
                                <span style="font-size: 11px; color: #4B5563; font-weight: 600; letter-spacing: 4px;">RESIDENCE</span>
                                <div style="height: 1px; background: #9CA3AF; flex: 1;"></div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="address-info">
                    Vastu Estate colony behind RPS residents school,<br>
                    Patna Bihar - 801503
                </div>
                <div class="contact-info">
                    <span><i class='bx bx-phone-call'></i> +91 6206936907</span>
                    <span style="color: #D1D5DB;">|</span>
                    <span><i class='bx bx-envelope'></i> madhavkunj@succorkart.in</span>
                </div>
            </div>

            <div class="h-center">
                <div style="position: relative; width: 64px; height: 64px; margin: 0 auto 16px;">
                    <!-- Wavy Ribbon Base -->
                    <svg viewBox="0 0 100 100" style="width: 100%; height: 100%; color: #EEF2FF;">
                        <path fill="currentColor" d="M50 0 L58 8 L69 5 L75 14 L86 15 L88 26 L98 31 L95 41 L100 50 L95 59 L98 69 L88 74 L86 85 L75 86 L69 95 L58 92 L50 100 L42 92 L31 95 L25 86 L14 85 L12 74 L2 69 L5 59 L0 50 L5 41 L2 31 L12 26 L14 15 L25 14 L31 5 L42 8 Z"/>
                    </svg>
                    <!-- Inner Checkmark -->
                    <div style="position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); width: 32px; height: 32px; background: #4A3AFF; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: white; font-size: 18px; font-weight: bold;">
                        <i class='bx bx-check'></i>
                    </div>
                    <!-- Ribbon Tails -->
                    <div style="position: absolute; bottom: -8px; left: 50%; transform: translateX(-50%); display: flex; gap: 4px; z-index: -1;">
                        <div style="width: 12px; height: 24px; background: #4A3AFF; clip-path: polygon(0 0, 100% 0, 100% 100%, 50% 75%, 0 100%);"></div>
                        <div style="width: 12px; height: 24px; background: #4A3AFF; clip-path: polygon(0 0, 100% 0, 100% 100%, 50% 75%, 0 100%);"></div>
                    </div>
                </div>
                <h2 style="font-size: 24px; font-weight: 900; color: #000; letter-spacing: 0.5px; margin-bottom: 8px;">PAYMENT RECEIPT</h2>
                <p style="font-size: 14px; color: #4B5563; font-weight: 500;">Thank you for your payment!</p>
                <div style="width: 32px; height: 2px; background: #4A3AFF; margin: 16px auto 0; border-radius: 2px;"></div>
            </div>

            <div class="h-right">
                <div class="stamp">
                    <div class="s-top">PAYMENT</div>
                    <div class="s-stars top"><i class='bx bxs-star'></i><i class='bx bxs-star'></i><i class='bx bxs-star'></i></div>
                    <div class="s-main">PAID</div>
                    <div class="s-stars bottom"><i class='bx bxs-star'></i><i class='bx bxs-star'></i><i class='bx bxs-star'></i></div>
                    <div class="s-bottom">SUCCESSFUL</div>
                </div>
                <div class="receipt-date">
                    <i class='bx bx-calendar'></i>
                    <div class="rd-text">
                        <h5>Receipt Date</h5>
                        <p><?= $receipt['date'] ?></p>
                    </div>
                </div>
            </div>
        </div>

        <!-- Meta Info Boxes -->
        <div class="meta-grid">
            <!-- Receipt To -->
            <div class="meta-card">
                <div class="card-header">
                    <div class="card-icon"><i class='bx bx-user'></i></div>
                    <div class="card-title">RECEIPT TO</div>
                </div>
                <div class="user-details">
                    <h3><?= $receipt['user_name'] ?></h3>
                    <p><?= $receipt['room_no'] ?><br><?= $receipt['residence'] ?></p>
                    <div class="user-phone">
                        <i class='bx bxs-phone'></i> <?= $receipt['phone'] ?>
                    </div>
                </div>
            </div>

            <!-- Bill Details -->
            <div class="meta-card">
                <div class="card-header">
                    <div class="card-icon"><i class='bx bx-file'></i></div>
                    <div class="card-title">BILL DETAILS</div>
                </div>
                <div class="dl-grid">
                    <div class="dl-label">Bill ID</div><div class="dl-value"><?= $receipt['bill_id'] ?></div>
                    <div class="dl-label">Bill Month</div><div class="dl-value"><?= $receipt['bill_month'] ?></div>
                    <div class="dl-label">Bill Type</div><div class="dl-value"><?= $receipt['bill_type'] ?></div>
                    <div class="dl-label">Due Date</div><div class="dl-value text-danger"><?= $receipt['due_date'] ?></div>
                </div>
            </div>

            <!-- Payment Details -->
            <div class="meta-card">
                <div class="card-header">
                    <div class="card-icon"><i class='bx bx-credit-card-front'></i></div>
                    <div class="card-title">PAYMENT DETAILS</div>
                </div>
                <div class="dl-grid">
                    <div class="dl-label">Payment ID</div><div class="dl-value"><?= $receipt['payment_id'] ?></div>
                    <div class="dl-label">Payment Date</div><div class="dl-value"><?= $receipt['date'] ?></div>
                    <div class="dl-label">Payment Method</div><div class="dl-value"><?= $receipt['payment_method'] ?></div>
                    <div class="dl-label">Transaction ID (UTR)</div><div class="dl-value"><?= $receipt['utr'] ?></div>
                </div>
            </div>
        </div>

        <!-- Total Box -->
        <div class="total-section">
            <div class="ts-left">
                <h4>TOTAL AMOUNT PAID</h4>
                <h2>₹<?= $receipt['total_amount'] ?></h2>
                <p><?= $receipt['amount_words'] ?></p>
            </div>
            <div class="ts-right">
                <div class="ts-divider"></div>
                <i class='bx bx-check-circle'></i>
                <div class="ts-r-text">
                    <h4>PAYMENT STATUS</h4>
                    <div class="status-pill">SUCCESSFULLY PAID</div>
                </div>
            </div>
        </div>

        <!-- Table -->
        <div class="table-section">
            <div class="table-title">CHARGES SUMMARY</div>
            <table class="receipt-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>PARTICULARS</th>
                        <th>AMOUNT (₹)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($receipt['charges'] as $i => $ch): ?>
                    <tr>
                        <td><?= $i + 1 ?></td>
                        <td <?= isset($ch['is_red']) ? 'class="text-danger"' : '' ?>><?= htmlspecialchars($ch['particular'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td <?= isset($ch['is_red']) ? 'class="text-danger"' : '' ?>><?= $ch['amount'] ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <div class="table-footer">
                <span>Total Amount Paid</span>
                <h3>₹<?= $receipt['total_amount'] ?></h3>
            </div>
        </div>

        <!-- Payment Method Details -->
        <div class="payment-method-box">
            <div class="pm-title">PAYMENT METHOD DETAILS</div>
            <?php if (strtolower($receipt['payment_method_type']) == 'online' || strtolower($receipt['payment_method_type']) == 'upi'): ?>
                <div class="pm-logo">
                    UPI<span>&#9658;</span>
                    <div style="font-size: 8px; font-weight: 500; font-style: normal; color: #666;">UNIFIED PAYMENTS INTERFACE</div>
                </div>
                <div class="pm-details">
                    <div class="pm-item">
                        <h5>UPI ID</h5>
                        <p><?= $receipt['upi_id'] ?></p>
                    </div>
                    <div class="pm-item">
                        <h5>Bank Name</h5>
                        <p><?= $receipt['bank_name'] ?></p>
                    </div>
                    <div class="pm-item">
                        <h5>Account Holder</h5>
                        <p><?= $receipt['account_holder'] ?></p>
                    </div>
                </div>
            <?php elseif (strtolower($receipt['payment_method_type']) == 'cash'): ?>
                <div class="pm-logo" style="color: #10B981; font-style: normal; display: flex; flex-direction: column; align-items: center; justify-content: center; margin-top: -10px;">
                    <i class='bx bx-money' style="font-size: 42px;"></i>
                    <div style="font-size: 10px; font-weight: 700; color: #666; margin-top: 4px; letter-spacing: 1px;">CASH PAYMENT</div>
                </div>
                <div class="pm-details">
                    <div class="pm-item">
                        <h5>Payment Mode</h5>
                        <p>Cash</p>
                    </div>
                    <div class="pm-item">
                        <h5>Status</h5>
                        <p style="color: #10B981;">Received</p>
                    </div>
                    <div class="pm-item">
                        <h5>Verified By</h5>
                        <p>Admin</p>
                    </div>
                </div>
            <?php else: ?>
                <div class="pm-logo" style="color: #4A3AFF; font-style: normal; display: flex; flex-direction: column; align-items: center; justify-content: center; margin-top: -10px;">
                    <i class='bx bx-layer' style="font-size: 42px;"></i>
                    <div style="font-size: 10px; font-weight: 700; color: #666; margin-top: 4px; letter-spacing: 1px;">SPLIT MODES</div>
                </div>
                <div class="pm-details">
                    <div class="pm-item">
                        <h5>Payment Modes</h5>
                        <p><?= $receipt['payment_method_display'] ?></p>
                    </div>
                    <div class="pm-item">
                        <h5>Status</h5>
                        <p style="color: #10B981;">Received</p>
                    </div>
                    <div class="pm-item">
                        <h5>Verified By</h5>
                        <p>Admin</p>
                    </div>
                </div>
            <?php endif; ?>
            <div class="pm-status">
                <i class='bx bxs-check-circle'></i>
                <p>Payment successfully received. Thank you!</p>
            </div>
        </div>

        <!-- Footer Info -->
        <div class="footer-info">
            <div class="fi-item">
                <div class="fi-icon"><i class='bx bx-check-shield'></i></div>
                <div class="fi-text">
                    <h4>Secure Payment</h4>
                    <p>This is a system generated receipt and does not require signature.</p>
                </div>
            </div>
            <div class="fi-item">
                <div class="fi-icon"><i class='bx bx-headphone'></i></div>
                <div class="fi-text">
                    <h4>Need Help?</h4>
                    <p><?= $receipt['phone'] ?></p>
                </div>
            </div>
            <div class="fi-item" onclick="window.print()">
                <div class="fi-icon"><i class='bx bx-download'></i></div>
                <div class="fi-text">
                    <h4>Download Receipt</h4>
                    <p>You can download this receipt for your records.</p>
                </div>
            </div>
        </div>

        <div class="bottom-thank">
            <div class="bottom-thank-inner">
                <h2>Thank you for being a valued resident!</h2>
            </div>
            <h3>MalikSync</h3>
        </div>

    </div>

</body>
</html>
