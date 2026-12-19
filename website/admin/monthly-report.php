<?php
// admin/monthly-report.php
require_once "../db.php";
session_start();

if (!isset($_SESSION['admin'])) {
    header("Location: login.php");
    exit;
}

$month_filter = trim($_GET['month'] ?? '');
$export = (isset($_GET['export']) && $_GET['export'] === 'csv');

require_once __DIR__ . '/../backend/includes/accounting_reports.php';
$rent_rows=[]; $elec_rows=[];
foreach (accounting_report_periods($conn) as $period) {
    if ($month_filter !== '' && accounting_month($month_filter) !== $period) continue;
    $r=accounting_report($conn,$period);
    $label=(new DateTimeImmutable($period.'-01'))->format('F Y');
    $rent_rows[$label]=($r['billed']['rent_amount']+$r['billed']['maintenance']+$r['billed']['extra_charges']+$r['billed']['dues'])/100;
    $elec_rows[$label]=$r['billed']['amount']/100;
}
$months=array_reverse(array_keys($rent_rows));

if ($export) {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="monthly_report.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Month', 'Rent and Other Charges Billed', 'Electricity Billed', 'Grand Total']);
    foreach ($months as $m) {
        $tr = $rent_rows[$m] ?? 0;
        $te = $elec_rows[$m] ?? 0;
        fputcsv($out, [$m, number_format($tr, 2, '.', ''), number_format($te, 2, '.', ''), number_format($tr + $te, 2, '.', '')]);
    }
    fclose($out);
    exit;
}

$admin_user = htmlspecialchars($_SESSION['admin'], ENT_QUOTES, 'UTF-8');

/* Totals for KPI cards (selected filter or overall top month) */
$display_month = $month_filter ?: ($months[0] ?? 'N/A');
$disp_rent = $rent_rows[$display_month] ?? 0;
$disp_elec = $elec_rows[$display_month] ?? 0;
$disp_total = $disp_rent + $disp_elec;

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Monthly Report | MalikSync</title>
    <!-- Icons & Fonts -->
    <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=maliksync">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/admin-design-system.css?v=<?php echo time(); ?>">
    <style>
        @media (max-width: 768px) {
            .welcome { text-align: center !important; margin-bottom: 24px !important; }
            .kpi-grid { grid-template-columns: 1fr 1fr !important; gap: 12px !important; }
            .kpi-card { text-align: center !important; align-items: center !important; }
            .kpi-header { justify-content: center !important; }
            .dashboard-grid-70 { display: flex !important; flex-direction: column !important; gap: 24px !important; align-items: stretch !important; }
            .left-col, .right-col { width: 100% !important; }

            .panel-header { 
                flex-direction: column !important; 
                align-items: stretch !important; 
                gap: 16px !important; 
            }
            .panel-header div, .panel-header form { width: 100% !important; display: flex !important; flex-direction: column !important; gap: 10px !important; }
            .panel-header select, .panel-header a { width: 100% !important; justify-content: center !important; }

            /* Card View for Revenue History */
            table, thead, tbody, th, td, tr { display: block !important; width: 100% !important; }
            thead { display: none !important; }
            tr { background: var(--bg-main); border-radius: 16px; padding: 16px; margin-bottom: 16px; border: 1px solid var(--border); }
            td { padding: 8px 0 !important; border: none !important; display: flex !important; justify-content: space-between !important; align-items: center !important; }
            td::before { content: attr(data-label); font-weight: 700; font-size: 13px; color: var(--text-gray); }
            td:last-child { 
                border-top: 1px solid var(--border); 
                margin-top: 8px; 
                padding-top: 12px !important; 
                font-weight: 800 !important;
                color: var(--primary-purple) !important;
            }
        }
    </style>
<link rel="stylesheet" href="../assets/css/scrollbars.css?v=1">
</head>
<body>

<?php include "sidebar.php"; ?>

<main class="main">
    <?php include 'header.php'; ?>

    <div class="welcome animate-up">
        <h1>Monthly Report</h1>
        <p>This is your monthly revenue report for <?php echo HOUSE_NAME; ?></p>
    </div>

    <div class="kpi-grid animate-up">
        <div class="kpi-card hover-lift">
            <div class="kpi-header">
                <i class='bx bx-credit-card kpi-icon'></i>
                <div class="trend trend-up"><i class='bx bx-trending-up'></i> Healthy</div>
            </div>
            <div class="kpi-value">₹<?php echo format_inr($disp_rent, 2); ?></div>
            <div class="kpi-label">Rent & Other Charges Billed</div>
        </div>
        <div class="kpi-card hover-lift">
            <div class="kpi-header">
                <i class='bx bx-bolt kpi-icon' style="color: #F59E0B; background: rgba(245, 158, 11, 0.1);"></i>
                <div class="trend trend-up"><i class='bx bx-trending-up'></i> Stable</div>
            </div>
            <div class="kpi-value">₹<?php echo format_inr($disp_elec, 2); ?></div>
            <div class="kpi-label">Electricity Revenue</div>
        </div>
        <div class="kpi-card hover-lift">
            <div class="kpi-header">
                <i class='bx bx-wallet kpi-icon' style="color: #10B981; background: rgba(16, 185, 129, 0.1);"></i>
            </div>
            <div class="kpi-value">₹<?php echo format_inr($disp_total, 2); ?></div>
            <div class="kpi-label">Gross Revenue</div>
        </div>
        <div class="kpi-card hover-lift">
            <div class="kpi-header">
                <i class='bx bx-calendar kpi-icon'></i>
            </div>
            <div class="kpi-value"><?php echo count($months); ?></div>
            <div class="kpi-label">Months Audited</div>
        </div>
    </div>

    <div class="dashboard-grid-70 animate-up">
        <div class="left-col">
            <div class="panel">
                <div class="panel-header">
                    <h2 style="font-size: 20px; font-weight: 700;">Revenue History</h2>
                    <div style="display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
                        <form method="GET" style="display:flex; gap:10px;">
                            <select name="month" class="btn-outline" style="padding: 8px 16px; font-size: 13px;" onchange="this.form.submit()">
                                <option value="">All months</option>
                                <?php foreach ($months as $m): ?>
                                    <option value="<?php echo htmlspecialchars($m); ?>" <?php if ($month_filter === $m) echo 'selected'; ?>><?php echo htmlspecialchars($m); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                        <a href="monthly-report.php?<?php echo ($month_filter ? 'month=' . urlencode($month_filter) . '&' : '') ?>export=csv" class="btn-primary" style="padding: 8px 16px; font-size: 13px; text-decoration:none">
                            <i class='bx bx-download'></i> Export CSV
                        </a>
                    </div>
                </div>
                
                <div class="table-responsive">
                    <table>
                        <thead>
                            <tr>
                                <th>Month / Period</th>
                                <th>Rent & Other Billed</th>
                                <th>Electricity Billed</th>
                                <th>Grand Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($months)): ?>
                                <tr><td colspan="4" style="text-align: center; color: var(--text-gray);">No revenue data found.</td></tr>
                            <?php else: foreach ($months as $m): 
                                $tr = $rent_rows[$m] ?? 0; 
                                $te = $elec_rows[$m] ?? 0; 
                            ?>
                                <tr class="animate-up">
                                    <td data-label="Month / Period" style="font-weight: 600;"><?php echo htmlspecialchars($m); ?></td>
                                    <td data-label="Rent & Other Billed" style="color: var(--text-gray);">₹<?php echo format_inr($tr, 2); ?></td>
                                    <td data-label="Electricity Billed" style="color: var(--text-gray);">₹<?php echo format_inr($te, 2); ?></td>
                                    <td data-label="Grand Total" style="font-weight: 700; color: var(--primary-purple);">₹<?php echo format_inr($tr + $te, 2); ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div> <!-- End Left Col -->

        <div class="right-col">
            <div class="panel">
                <h2 style="font-size: 18px; font-weight: 700; margin-bottom: 24px;">Revenue Split</h2>
                <div class="chart-box">
                    <div class="donut">
                        <div class="donut-val">
                            <?php 
                                $rent_pct = ($disp_total > 0) ? round(($disp_rent / $disp_total) * 100) : 0;
                            ?>
                            <h2><?php echo $rent_pct; ?>%</h2>
                            <p>Rent Split</p>
                        </div>
                    </div>
                    <div style="margin-top: 32px; width: 100%;">
                        <div style="display:flex; justify-content: space-between; margin-bottom: 12px;">
                            <div style="display:flex; align-items:center; gap:8px;">
                                <div style="width:10px; height:10px; border-radius:3px; background: var(--primary-purple);"></div>
                                <span style="font-size:13px; color: var(--text-gray);">Rent & Other Billed</span>
                            </div>
                            <span style="font-weight:600; font-size:13px; color: var(--text-dark);"><?php echo $rent_pct; ?>%</span>
                        </div>
                        <div style="display:flex; justify-content: space-between;">
                            <div style="display:flex; align-items:center; gap:8px;">
                                <div style="width:10px; height:10px; border-radius:3px; background: var(--bg-main); border: 1px solid var(--border);"></div>
                                <span style="font-size:13px; color: var(--text-gray);">Electricity</span>
                            </div>
                            <span style="font-weight:600; font-size:13px; color: var(--text-dark);"><?php echo 100 - $rent_pct; ?>%</span>
                        </div>
                    </div>
                </div>
                
                <button class="btn-outline" style="width:100%; margin-top: 32px; justify-content: center;" onclick="window.print()">
                    <i class='bx bx-printer'></i> Print Report
                </button>
            </div>
        </div>
    </div>
</main>

</body>
</html>
