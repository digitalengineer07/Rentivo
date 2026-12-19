<?php
// admin/bill-generator.php - Light SaaS UI
require_once "../db.php";
session_start();

if (!isset($_SESSION['admin'])) {
    header("Location: login.php");
    exit;
}

// Fetch all renters for dropdown
$roomLabel = mysqli_num_rows(mysqli_query($conn,"SHOW TABLES LIKE 'property_units'"))
    ? "CONCAT_WS(' / ',(SELECT p.name FROM property_units x JOIN properties p ON p.id=x.property_id WHERE x.id=users.unit_id),room_no)"
    : "room_no";
$renters_query = mysqli_query($conn, "SELECT id, name, $roomLabel AS room_no, phone FROM users WHERE status = 'active' ORDER BY name ASC");
$renters = [];
while ($row = mysqli_fetch_assoc($renters_query)) {
    $renters[] = $row;
}



$admin_user = s($_SESSION['admin']);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta charset="UTF-8">
    <title>Bill Generator | MalikSync</title>
    <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=maliksync">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/admin-design-system.css?v=2.0">
    <!-- Cropper.js CSS -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.5.13/cropper.min.css">
    <style>
        .bill-page {
            max-width: 1100px;
            margin: 0 auto -20px auto;
            padding: 0 24px 0px;
            box-sizing: border-box;
        }

        .aesthetic-card {
            background: var(--white);
            border-radius: 20px;
            padding: 24px;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.02);
            border: 1px solid var(--border);
            position: relative;
            margin-bottom: 20px;
        }

        .panel-header {
            display: flex;
            align-items: center;
            gap: 20px;
            border-bottom: 1px solid var(--border);
            padding-bottom: 12px;
            margin-bottom: 20px;
        }

        .section-title {
            display: flex;
            align-items: center;
            gap: 12px;
            font-size: 16px;
            font-weight: 700;
            color: var(--text-dark);
            min-width: 200px;
        }

        .section-title i {
            font-size: 20px;
            color: var(--primary-purple);
            background: rgba(98, 75, 255, 0.1);
            padding: 8px;
            border-radius: 10px;
        }

        .panel-desc {
            color: var(--text-gray);
            font-size: 12px;
            margin: 0;
            flex: 1;
        }

        .form-group {
            margin-bottom: 24px;
        }

        .form-group label {
            display: block;
            margin-bottom: 6px;
            font-weight: 800;
            font-size: 11.5px;
            color: var(--text-gray);
            text-transform: uppercase;
            letter-spacing: 0.6px;
        }

        .form-group input,
        .form-group select {
            width: 100%;
            padding: 10px 14px;
            border: 1px solid rgba(0,0,0,0.08);
            border-radius: 10px;
            background: var(--white);
            color: var(--text-dark);
            outline: none;
            transition: var(--transition);
            font-size: 14px;
            font-weight: 600;
            box-shadow: 0 2px 4px rgba(0,0,0,0.015);
        }

        .form-group input:focus,
        .form-group select:focus {
            border-color: var(--primary-purple);
            background: var(--white);
            box-shadow: 0 0 0 4px rgba(98, 75, 255, 0.08);
        }

        .info-pill {
            background: var(--bg-main);
            border: 1px dashed var(--border);
            border-radius: 12px;
            padding: 16px;
            display: none;
        }

        .info-pill.active {
            display: block;
            animation: fadeIn 0.3s ease;
        }

        :root.dark-theme .info-pill {
            background: rgba(255, 255, 255, 0.02);
        }

        /* Premium Custom Select Component */
        .custom-select-wrapper {
            position: relative;
            user-select: none;
            width: 100%;
        }

        .custom-select-trigger {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 10px 14px;
            border: 1.5px solid var(--border);
            border-radius: 10px;
            background: var(--bg-main);
            color: var(--text-dark);
            cursor: pointer;
            font-size: 14px;
            font-weight: 500;
            transition: var(--transition);
        }

        .custom-select-trigger:hover,
        .custom-select.open .custom-select-trigger {
            border-color: var(--primary-purple);
            background: var(--white);
            box-shadow: 0 0 0 4px rgba(98, 75, 255, 0.08);
        }

        .custom-options-container {
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            margin-top: 8px;
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 14px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.08);
            z-index: 1000;
            opacity: 0;
            visibility: hidden;
            transform: translateY(-10px);
            transition: all 0.2s ease;
            overflow: hidden;
            display: flex;
            flex-direction: column;
        }

        .custom-select.open .custom-options-container {
            opacity: 1;
            visibility: visible;
            transform: translateY(0);
        }

        .custom-search-box {
            padding: 12px;
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            gap: 8px;
            background: var(--bg-main);
            flex-shrink: 0;
        }

        .custom-search-box i {
            color: var(--text-gray);
            font-size: 18px;
        }

        .custom-search-box input {
            border: none;
            background: transparent;
            outline: none;
            width: 100%;
            color: var(--text-dark);
            font-size: 14px;
        }

        .custom-options-list {
            max-height: 250px;
            overflow-y: auto;
        }

        .custom-option {
            padding: 12px 18px;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            transition: all 0.2s ease;
            border-bottom: 1px solid rgba(0, 0, 0, 0.02);
            border-left: 3px solid transparent;
        }

        .custom-option:last-child {
            border-bottom: none;
        }

        .custom-option:hover {
            background: rgba(98, 75, 255, 0.08);
            border-left-color: var(--primary-purple);
            padding-left: 24px;
        }

        .custom-option.selected {
            background: rgba(98, 75, 255, 0.1);
            border-left-color: var(--primary-purple);
        }

        .custom-option.selected .opt-name {
            color: var(--primary-purple);
        }

        .opt-name {
            font-size: 14px;
            font-weight: 600;
            color: var(--text-dark);
            transition: color 0.15s;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            flex: 1;
        }

        .opt-room {
            font-size: 12px;
            color: var(--text-gray);
            background: rgba(0, 0, 0, 0.04);
            padding: 3px 8px;
            border-radius: 10px;
            flex-shrink: 0;
            white-space: nowrap;
        }

        :root.dark-theme .custom-options-container {
            background: #1E293B;
            border-color: var(--text-dark);
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.5);
        }

        :root.dark-theme .custom-search-box {
            background: #0F172A;
            border-color: var(--text-dark);
        }

        :root.dark-theme .custom-option {
            border-bottom-color: rgba(255, 255, 255, 0.02);
        }

        :root.dark-theme .custom-option.selected {
            background: rgba(98, 75, 255, 0.15);
        }

        :root.dark-theme .opt-name {
            color: #F8FAFC;
        }

        :root.dark-theme .opt-room {
            background: rgba(255, 255, 255, 0.1);
            color: var(--text-gray);
        }

        @keyframes fadeIn {
            from {
                opacity: 0;
                transform: translateY(5px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        /* The Digital Wallet Card */
        .wallet-card {
            background: var(--primary-purple);
            border-radius: 28px;
            padding: 32px 28px;
            color: #fff;
            box-shadow: 0 10px 30px rgba(59, 130, 246, 0.2);
            position: relative;
            overflow: hidden;
            margin-bottom: 24px;
        }

        .wallet-card::before {
            content: '';
            position: absolute;
            top: -50px;
            right: -50px;
            width: 250px;
            height: 250px;
            background: radial-gradient(circle, rgba(255, 255, 255, 0.2) 0%, transparent 70%);
            border-radius: 50%;
        }

        .wallet-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 30px;
            position: relative;
            z-index: 1;
        }

        .wallet-header p {
            margin: 0 0 6px 0;
            font-size: 11px;
            opacity: 0.85;
            text-transform: uppercase;
            letter-spacing: 1.5px;
        }

        .wallet-header h3 {
            margin: 0;
            font-size: 16px;
            font-weight: 700;
            line-height: 1.3;
        }

        .wallet-total {
            margin-bottom: 30px;
            position: relative;
            z-index: 1;
        }

        .wallet-total p {
            margin: 0 0 8px 0;
            font-size: 12px;
            opacity: 0.85;
            text-transform: uppercase;
            letter-spacing: 1.5px;
        }

        .wallet-total h1 {
            margin: 0;
            font-size: 46px;
            font-weight: 800;
            letter-spacing: -1.5px;
            text-shadow: 0 4px 15px rgba(0, 0, 0, 0.2);
        }

        .wallet-details {
            background: rgba(255, 255, 255, 0.15);
            border-radius: 20px;
            padding: 24px;
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
            position: relative;
            z-index: 1;
            border: 1px solid rgba(255, 255, 255, 0.2);
        }

        .wallet-row {
            display: flex;
            justify-content: space-between;
            margin-bottom: 14px;
            font-size: 14px;
        }

        .wallet-row:last-child {
            margin-bottom: 0;
        }

        .wallet-row span:first-child {
            opacity: 0.9;
            font-weight: 500;
        }

        .wallet-row span:last-child {
            font-weight: 700;
        }

        .wallet-divider {
            height: 1px;
            background: rgba(255, 255, 255, 0.2);
            margin: 16px 0;
        }

        .section-divider {
            margin-bottom: 24px;
            padding-top: 24px;
            border-top: 1px dashed var(--border);
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .section-divider h4 {
            font-size: 13px;
            color: var(--primary-purple);
            text-transform: uppercase;
            letter-spacing: 1px;
            margin: 0;
            font-weight: 800;
        }

        .section-divider i {
            font-size: 18px;
            color: var(--primary-purple);
        }

        .section-divider::after {
            content: '';
            flex: 1;
            height: 1px;
            background: var(--border);
        }

        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 20px rgba(59, 130, 246, 0.25);
        }

        .btn-primary:active {
            transform: scale(0.95);
            opacity: 0.9;
        }

        .btn-outline:active {
            transform: scale(0.95);
            background: rgba(255,255,255,0.2) !important;
        }

        /* New Redesign Styles */
        .page-header-container {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 24px;
        }
        
        .header-illustration {
            display: none;
        }
        @media (min-width: 1024px) {
            .header-illustration {
                display: block;
                height: 160px;
                transform: translateY(-5px) scale(1.1);
                margin-right: 20px;
                filter: contrast(1.1) brightness(1.05);
            }
        }
        
        .steps-container {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: var(--white);
            border-radius: 20px;
            padding: 24px 32px;
            box-shadow: 0 10px 40px rgba(0, 0, 0, 0.03);
            border: 1px solid var(--border);
            margin-bottom: 24px;
        }

        .step {
            display: flex;
            align-items: center;
            gap: 16px;
        }

        .step-circle {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: var(--bg-main);
            color: var(--text-gray);
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 800;
            font-size: 16px;
        }

        .step.active .step-circle {
            background: var(--primary-purple);
            color: white;
            box-shadow: 0 4px 15px rgba(98, 75, 255, 0.3);
        }

        .step-info h4 {
            margin: 0 0 4px 0;
            font-size: 14px;
            font-weight: 700;
            color: var(--text-dark);
            white-space: nowrap;
        }

        .step-info p {
            margin: 0;
            font-size: 12px;
            color: var(--text-gray);
            white-space: nowrap;
        }

        .step-line {
            flex: 1;
            height: 2px;
            background: #E2E8F0;
            margin: 0 20px;
            position: relative;
        }
        
        @media (max-width: 1024px) {
            .steps-container { overflow-x: auto; padding: 20px; gap: 20px; }
            .step-line { min-width: 40px; }
            .guide-container { grid-template-columns: 1fr 1fr; }
        }
        @media (max-width: 768px) {
            .guide-container { grid-template-columns: 1fr; }
            .bill-grid { grid-template-columns: 1fr !important; }
        }

        .avatar {
            width: 40px; height: 40px; border-radius: 50%;
            background: var(--primary-purple); color: white;
            display: flex; align-items: center; justify-content: center;
            font-weight: 700; font-size: 14px;
        }

        /* Guide Cards */
        .guide-container {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 20px;
            margin-top: 12px;
        }
        .guide-card {
            background: var(--white);
            border-radius: 20px;
            padding: 16px 20px;
            border: 1px solid var(--border);
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            gap: 8px;
            transition: transform 0.2s;
        }
        .guide-card:hover {
            transform: translateY(-4px);
        }
        
        .guide-icon {
            width: 40px; height: 40px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 20px; margin-bottom: 4px;
        }
        .guide-card:nth-child(1) .guide-icon { background: rgba(98, 75, 255, 0.1); color: #624BFF; }
        .guide-card:nth-child(2) .guide-icon { background: rgba(59, 130, 246, 0.1); color: #3B82F6; }
        .guide-card:nth-child(3) .guide-icon { background: rgba(16, 185, 129, 0.1); color: #10B981; }
        .guide-card:nth-child(4) .guide-icon { background: rgba(245, 158, 11, 0.1); color: #F59E0B; }

        .guide-card h4 { margin: 0; font-size: 14px; font-weight: 700; color: var(--text-dark); }
        .guide-card p { margin: 0; font-size: 12px; color: var(--text-gray); line-height: 1.4; }

        .empty-state {
            background: var(--bg-main);
            border-radius: 12px;
            border: 1px dashed #CBD5E1;
            padding: 20px;
            display: flex;
            align-items: center;
            gap: 16px;
            margin-top: 16px;
        }
        
        .empty-icon {
            width: 44px; height: 44px; border-radius: 50%;
            background: rgba(98, 75, 255, 0.1);
            color: #624BFF; font-size: 20px;
            display: flex; align-items: center; justify-content: center; flex-shrink: 0;
        }

        .bill-grid {
            display: flex;
            flex-direction: column;
            gap: 24px;
            width: 100%;
        }
    </style>
<link rel="stylesheet" href="../assets/css/scrollbars.css?v=1">
</head>

<body>

    <?php include "sidebar.php"; ?>

    <main class="main">
        <?php include 'header.php'; ?>

        <div id="alertBox"
            style="position: fixed; top: 20px; right: 20px; z-index: 10000; padding: 15px 25px; border-radius: 12px; display: none;"
            class="animate-up"></div>

        <div class="bill-page animate-up">
            <div class="page-header-container">
                <div class="welcome" style="margin-bottom: 0; transform: translateY(-20px);">
                    <h1 style="font-size: 38px; font-weight: 800; letter-spacing: -1.5px; background: linear-gradient(135deg, #0F172A 0%, #624BFF 100%); -webkit-background-clip: text; -webkit-text-fill-color: transparent; margin: 0 0 8px 0; display: flex; align-items: center; gap: 12px;">
                        <i class='bx bx-receipt' style="color: #624BFF; -webkit-text-fill-color: #624BFF; font-size: 42px;"></i>
                        Create New Bill
                    </h1>
                    <p style="font-size: 16px; color: var(--text-gray); font-weight: 500; margin: 0;">Generate a professional utility bill for your renters</p>
                </div>
                <div class="header-illustration">
                    <img src="../assets/img/login-illustration.png" alt="Illustration" style="height: 100%; object-fit: contain; filter: drop-shadow(0 10px 15px rgba(98, 75, 255, 0.2)); opacity: 0.9;">
                </div>
            </div>
            
            <div class="steps-container animate-up">
                <div class="step active" id="step1">
                    <div class="step-circle">1</div>
                    <div class="step-info">
                        <h4>Select Resident</h4>
                        <p>Choose resident account</p>
                    </div>
                </div>
                <div class="step-line"></div>
                <div class="step" id="step2">
                    <div class="step-circle">2</div>
                    <div class="step-info">
                        <h4>Electricity Details</h4>
                        <p>Enter meter & usage</p>
                    </div>
                </div>
                <div class="step-line"></div>
                <div class="step" id="step3">
                    <div class="step-circle">3</div>
                    <div class="step-info">
                        <h4>Bill Summary</h4>
                        <p>Review & confirm</p>
                    </div>
                </div>
                <div class="step-line"></div>
                <div class="step" id="step4">
                    <div class="step-circle">4</div>
                    <div class="step-info">
                        <h4>Generate Bill</h4>
                        <p>Create & save bill</p>
                    </div>
                </div>
            </div>

            <div class="bill-grid">
                <div class="left-col">
                    <div class="aesthetic-card animate-up" style="z-index: 50; background: var(--bg-main); border-color: var(--border);">
                        <div class="panel-header">
                            <div class="section-title">
                                <i class='bx bx-user'></i>
                                <span>Select Resident Account</span>
                            </div>
                            <p class="panel-desc">Choose the resident for whom you want to generate the bill</p>
                        </div>
                        <div class="form-group" style="margin-bottom: 0;">
                            <label>Resident Account</label>
                            <div class="custom-select-wrapper">
                                <div class="custom-select" id="customRenterSelect">
                                    <div class="custom-select-trigger">
                                        <span id="customSelectText">-- Choose a Resident --</span>
                                        <i class='bx bx-chevron-down'></i>
                                    </div>
                                    <div class="custom-options-container">
                                        <div class="custom-search-box">
                                            <i class='bx bx-search'></i>
                                            <input type="text" id="customSelectSearch"
                                                placeholder="Search resident...">
                                        </div>
                                        <div class="custom-options-list">
                                            <div class="custom-option" data-value="">-- Choose a Resident --</div>
                                            <?php foreach ($renters as $renter): ?>
                                                <div class="custom-option" data-value="<?php echo $renter['id']; ?>"
                                                    data-name="<?php echo htmlspecialchars($renter['name']); ?>"
                                                    data-room="<?php echo htmlspecialchars($renter['room_no']); ?>">
                                                    <div class="opt-name">
                                                        <?php echo htmlspecialchars($renter['name']); ?></div>
                                                    <div class="opt-room">
                                                        <?php echo htmlspecialchars($renter['room_no']); ?></div>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Hidden native select to preserve backend logic -->
                            <select id="renterSelect" onchange="loadRenterInfo()" style="display: none;">
                                <option value="">-- Choose a Resident --</option>
                                <?php foreach ($renters as $renter): ?>
                                    <option value="<?php echo $renter['id']; ?>"
                                        data-name="<?php echo htmlspecialchars($renter['name']); ?>"
                                        data-room="<?php echo htmlspecialchars($renter['room_no']); ?>"
                                        data-phone="<?php echo htmlspecialchars($renter['phone']); ?>">
                                        <?php echo htmlspecialchars($renter['name']); ?> - Room
                                        <?php echo htmlspecialchars($renter['room_no']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div id="emptyState" class="empty-state">
                            <div class="empty-icon"><i class='bx bx-group'></i></div>
                            <div>
                                <h4 style="margin: 0 0 2px 0; font-size: 14px; color: var(--text-dark); font-weight: 700;">No resident selected</h4>
                                <p style="margin: 0; font-size: 12px; color: var(--text-gray);">Select a resident to view details</p>
                            </div>
                        </div>

                        <div id="renterInfo" class="info-pill" style="margin-top: 24px; padding: 15px 20px;">
                            <div style="display: flex; justify-content: space-between; gap: 15px; flex-wrap: wrap;">
                                <div><small style="color:var(--text-gray)">Name</small>
                                    <div id="infoName" style="font-weight:600; font-size: 15px;">--</div>
                                </div>
                                <div><small style="color:var(--text-gray)">Room</small>
                                    <div id="infoRoom" style="font-weight:600; font-size: 15px;">--</div>
                                </div>
                                <div><small style="color:var(--text-gray)">Previous Reading</small>
                                    <div id="infoLastReading"
                                        style="font-weight:700; color:var(--primary-purple); font-size: 15px;">
                                        Loading...</div>
                                </div>
                                <div><small style="color:var(--text-gray)">Pending Balance</small>
                                    <div id="infoBalance" style="font-weight:700; font-size: 15px;">--</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="aesthetic-card" id="electricitySection" style="background: var(--white);">
                        <div class="panel-header">
                            <div class="section-title">
                                <i class='bx bxs-zap' style="color: #F59E0B; background: rgba(245, 158, 11, 0.15);"></i>
                                <span>Electricity Details</span>
                            </div>
                            <p class="panel-desc">Enter meter & usage details</p>
                        </div>
                        <!-- Main Form Grid: 2-Column Layout for balance -->
                        <div class="form-grid"
                            style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 20px;">
                            <div class="form-group" style="margin-bottom: 0;">
                                <label style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                                    <span style="font-weight: 700; color: var(--text-dark);">Invoice Issue Date</span>
                                    <span style="background: var(--bg-main); color: var(--text-gray); font-size: 11px; padding: 2px 8px; border-radius: 6px; font-weight: 600;"><i class='bx bx-calendar'></i> Date Generated</span>
                                </label>
                                <input type="date" id="billDate" style="font-weight: 600;">
                                <small style="color: var(--text-gray); font-size: 11px; display: block; margin-top: 4px;">Actual date when this invoice is created (defaults to today).</small>
                            </div>

                            <div class="form-group" style="margin-bottom: 0;">
                                <label style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                                    <span style="font-weight: 700; color: var(--text-dark);">Bill For Month <span style="color: #EF4444;">*</span></span>
                                    <span style="background: var(--bg-main); color: #4F46E5; font-size: 11px; padding: 2px 8px; border-radius: 6px; font-weight: 700;"><i class='bx bx-time'></i> Consumption Period</span>
                                </label>
                                <div style="display: flex; gap: 10px;">
                                    <select id="selectMonth" onchange="updateMonthField()" style="flex: 1.5; font-weight: 600;">
                                        <option value="01">January</option>
                                        <option value="02">February</option>
                                        <option value="03">March</option>
                                        <option value="04">April</option>
                                        <option value="05">May</option>
                                        <option value="06">June</option>
                                        <option value="07">July</option>
                                        <option value="08">August</option>
                                        <option value="09">September</option>
                                        <option value="10">October</option>
                                        <option value="11">November</option>
                                        <option value="12">December</option>
                                    </select>
                                    <select id="selectYear" onchange="updateMonthField()" style="flex: 1; font-weight: 600;">
                                        <option value="2024">2024</option>
                                        <option value="2025">2025</option>
                                        <option value="2026">2026</option>
                                        <option value="2027">2027</option>
                                    </select>
                                </div>
                                <small style="color: #4F46E5; font-size: 11px; font-weight: 600; display: block; margin-top: 4px;">Select the exact month during which electricity/rent was consumed.</small>
                                <input type="hidden" id="billMonth">
                            </div>
                        </div>

                        <!-- Readings Section -->
                        <div class="section-divider" style="margin-top: 10px; padding-top: 10px; border-top: 1px solid var(--border);">
                            <h4 style="font-size: 12px; font-weight: 700; color: var(--text-gray); margin-bottom: 16px; display: flex; align-items: center; gap: 8px;"><i class='bx bx-tachometer' style="color: var(--primary-purple);"></i> METER READINGS</h4>
                        </div>

                        <div class="form-grid"
                            style="display: grid; grid-template-columns: 1fr 1fr 1fr 1fr; gap: 16px; margin-bottom: 16px;">
                            <div class="form-group" style="margin-bottom: 0;">
                                <label>Last Reading</label>
                                <input type="number" id="previousReading" disabled
                                    style="background: var(--bg-main); border-color: transparent; cursor: not-allowed; color: var(--text-gray); font-weight: 600;">
                            </div>

                            <div class="form-group" style="margin-bottom: 0;">
                                <label>Current Reading <span style="color: #EF4444;">*</span></label>
                                <input type="number" id="currentReading" oninput="calculateBill()" placeholder="0"
                                    style="border-color: var(--primary-purple); box-shadow: 0 0 0 2px rgba(98, 75, 255, 0.05); font-weight: 600;">
                            </div>

                            <div class="form-group" style="margin-bottom: 0;">
                                <label>Rate / Unit</label>
                                <div style="position: relative; display: flex; align-items: center;">
                                    <span style="position: absolute; left: 16px; font-size: 15px; color: #94A3B8; font-weight: 600; pointer-events: none;">₹</span>
                                    <input type="number" id="ratePerUnit" value="<?php echo DEFAULT_RATE; ?>"
                                        oninput="calculateBill()" style="padding-left: 40px;">
                                </div>
                            </div>

                            <div class="form-group" style="margin-bottom: 0;">
                                <label>Advance Applied (Auto)</label>
                                <div style="position: relative; display: flex; align-items: center;">
                                    <span style="position: absolute; left: 16px; font-size: 15px; color: #94A3B8; font-weight: 600; pointer-events: none;">₹</span>
                                    <input type="number" id="dues" placeholder="0" readonly style="padding-left: 40px; background-color: var(--bg-main); cursor: not-allowed; color: #10B981; font-weight: 700;">
                                </div>
                            </div>
                        </div>

                        <!-- Fixed Charges Section -->
                        <div class="section-divider" style="margin-top: 10px; padding-top: 10px; border-top: 1px solid var(--border);">
                            <h4 style="font-size: 12px; font-weight: 700; color: var(--text-gray); margin-bottom: 16px; display: flex; align-items: center; gap: 8px;"><i class='bx bx-home-heart' style="color: var(--primary-purple);"></i> FIXED CHARGES & ADJUSTMENTS</h4>
                        </div>

                        <div class="form-grid"
                            style="display: grid; grid-template-columns: 1fr 1fr 1fr 1fr; gap: 16px; margin-bottom: 16px;">
                            <div class="form-group" style="margin-bottom: 0;">
                                <label>Rent</label>
                                <div style="position: relative; display: flex; align-items: center;">
                                    <span style="position: absolute; left: 16px; font-size: 15px; color: #94A3B8; font-weight: 600; pointer-events: none;">₹</span>
                                    <input type="number" id="rentAmount" readonly placeholder="0" oninput="calculateBill()" style="padding-left: 40px;">
                                </div>
                            </div>

                            <div class="form-group" style="margin-bottom: 0;">
                                <label>Maintenance</label>
                                <div style="position: relative; display: flex; align-items: center;">
                                    <span style="position: absolute; left: 16px; font-size: 15px; color: #94A3B8; font-weight: 600; pointer-events: none;">₹</span>
                                    <input type="number" id="maintenance" readonly placeholder="0" oninput="calculateBill()" style="padding-left: 40px;">
                                </div>
                            </div>

                            <div class="form-group" style="margin-bottom: 0;">
                                <label>Extra Amount</label>
                                <div style="position: relative; display: flex; align-items: center;">
                                    <span style="position: absolute; left: 16px; font-size: 15px; color: #94A3B8; font-weight: 600; pointer-events: none;">₹</span>
                                    <input type="number" id="extraCharges" placeholder="0" oninput="calculateBill()" style="padding-left: 40px;">
                                </div>
                            </div>

                            <div class="form-group" style="margin-bottom: 0;">
                                <label>Extra Reason</label>
                                <input type="text" id="extraChargesDesc" placeholder="e.g., Fix" oninput="calculateBill()">
                            </div>
                        </div>

                        <!-- Attachment -->
                        <div class="form-group" style="margin-top: 16px; margin-bottom: 0;">
                            <label><i class='bx bx-camera'></i> Attach Meter Screenshot (Optional)</label>
                            <input type="file" id="meterScreenshot" accept="image/*"
                                style="padding: 10px; border: 1px dashed var(--border); border-radius: 10px; height: auto; width: 100%; cursor: pointer; background: var(--bg-main);">
                        </div>
                    </div>
                </div>

                    <!-- Horizontal Summary Panel -->
                    <div id="billSummaryPanel" class="aesthetic-card animate-up" style="display: none; background: linear-gradient(135deg, #624BFF 0%, #4B36D3 100%); color: white; border: none; padding: 24px;">
                        <div style="display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 24px;">
                            
                            <!-- Left: Total & Info -->
                            <div style="flex: 1; min-width: 250px;">
                                <p style="color: rgba(255,255,255,0.8); font-size: 12px; text-transform: uppercase; letter-spacing: 1px; margin: 0 0 4px 0;">Total Payable</p>
                                <h1 id="calcTotal" style="font-size: 42px; margin: 0; font-weight: 800; letter-spacing: -1px;">₹0</h1>
                                <div style="margin-top: 12px; display: flex; flex-direction: column; gap: 8px; font-size: 14.5px; font-weight: 500; color: rgba(255,255,255,0.95);">
                                    <div style="display: flex; align-items: flex-start; gap: 6px;">
                                        <i class='bx bx-user' style="margin-top: 2px;"></i> 
                                        <span id="receiptRenter" style="line-height: 1.4;">Not Selected</span>
                                    </div>
                                </div>
                            </div>
                            
                            <!-- Middle: Breakdown -->
                            <div style="flex: 2; min-width: 300px; background: rgba(255,255,255,0.1); border-radius: 16px; padding: 16px;">
                                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px 16px; font-size: 12px;">
                                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 6px;">
                                        <span style="color: rgba(255,255,255,0.8); line-height: 1.2; white-space: nowrap;">Units Consumed</span><strong id="calcUnits" style="white-space: nowrap; text-align: right;">0</strong>
                                    </div>
                                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 6px;">
                                        <span style="color: rgba(255,255,255,0.8); line-height: 1.2; white-space: nowrap;">Standard Rent</span><strong id="calcRent" style="white-space: nowrap; text-align: right;">₹0</strong>
                                    </div>
                                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 6px;">
                                        <span style="color: rgba(255,255,255,0.8); line-height: 1.2; white-space: nowrap;">Electricity Cost</span><strong id="calcElectricity" style="white-space: nowrap; text-align: right;">₹0</strong>
                                    </div>
                                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 6px;">
                                        <span style="color: rgba(255,255,255,0.8); line-height: 1.2; white-space: nowrap;">Maintenance</span><strong id="calcMaintenance" style="white-space: nowrap; text-align: right;">₹0</strong>
                                    </div>
                                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 6px;">
                                        <span style="color: rgba(255,255,255,0.8); line-height: 1.2; white-space: nowrap;">Advance Applied</span><strong id="calcDues" style="white-space: nowrap; text-align: right;">₹0</strong>
                                    </div>
                                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 6px;">
                                        <span style="color: rgba(255,255,255,0.8); line-height: 1.2; white-space: nowrap;">Billing Month</span><strong style="white-space: nowrap; text-align: right; display: flex; align-items: center; gap: 4px;"><i class='bx bx-calendar'></i> <span id="receiptMonthYear">--</span></strong>
                                    </div>
                                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 6px;" id="extraChargesDiv">
                                        <span style="color: rgba(255,255,255,0.8); line-height: 1.2; white-space: nowrap;">Extra Charges</span><strong id="calcExtraCharges" style="white-space: nowrap; text-align: right;">₹0</strong>
                                    </div>
                                </div>
                            </div>
                            
                            <!-- Right: Actions -->
                            <div style="flex: 1; min-width: 200px; display: flex; flex-direction: column; gap: 12px;">
                                <button type="button" id="generateBtn" class="btn-primary hover-scale" style="width: 100%; background: var(--white); color: #624BFF; border: none; padding: 16px; font-weight: 700; font-size: 15px; border-radius: 12px; display: flex; align-items: center; justify-content: center; gap: 8px; cursor: pointer; transition: 0.3s;" onclick="generateBill()">
                                    <i class='bx bx-printer' style="font-size: 20px;"></i> Generate Bill
                                </button>
                                <button type="button" class="btn-outline" style="width: 100%; background: rgba(255,255,255,0.1); color: white; border: 1px solid rgba(255,255,255,0.2); padding: 12px; border-radius: 12px; font-weight: 600; cursor: pointer; transition: 0.3s; display: flex; align-items: center; justify-content: center; gap: 8px;" onclick="resetForm()">
                                    <i class='bx bx-refresh'></i> Reset Form
                                </button>
                            </div>
                            
                        </div>
                        </div>
                    </div>

            <!-- Bottom Guide Section -->
            <div class="aesthetic-card animate-up" style="width: 100%; box-sizing: border-box; padding: 16px 32px; background: var(--bg-main);">
                <div class="panel-header">
                    <div class="section-title">
                        <i class='bx bx-book-open'></i>
                        <span>Bill Generation Guide</span>
                    </div>
                    <p class="panel-desc">Follow these simple steps to generate a new bill</p>
                </div>
                <div class="guide-container">
                    <div class="guide-card purple">
                        <div class="guide-icon"><i class='bx bx-user'></i></div>
                        <div>
                            <h4>Select Resident</h4>
                            <p>Choose the resident account from the dropdown list</p>
                        </div>
                    </div>
                    <div class="guide-card blue">
                        <div class="guide-icon"><i class='bx bxs-bolt'></i></div>
                        <div>
                            <h4>Enter Details</h4>
                            <p>Add meter reading and electricity usage details</p>
                        </div>
                    </div>
                    <div class="guide-card green">
                        <div class="guide-icon"><i class='bx bx-calculator'></i></div>
                        <div>
                            <h4>Review Bill</h4>
                            <p>Review all charges and verify the calculated total</p>
                        </div>
                    </div>
                    <div class="guide-card orange">
                        <div class="guide-icon"><i class='bx bx-file'></i></div>
                        <div>
                            <h4>Generate</h4>
                            <p>Generate and save the bill. It's that simple!</p>
                        </div>
                    </div>
                </div>
            </div>

                </div> <!-- End .left-col -->
            </div> <!-- End .bill-grid -->

        </div> <!-- End .bill-page -->

        <!-- Crop Modal -->
        <div id="cropModal"
            style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.9); z-index: 10000; flex-direction: column; align-items: center; justify-content: center; padding: 20px;">
            <div class="panel"
                style="max-width: 90%; width: 600px; height: 80vh; display: flex; flex-direction: column; padding: 0; overflow: hidden; border-radius: 20px;">
                <div
                    style="padding: 15px 20px; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center;">
                    <h3 style="font-size: 16px; font-weight: 700;">Crop Meter Display</h3>
                    <button type="button" onclick="closeCropModal()"
                        style="background: none; border: none; color: var(--text-gray); cursor: pointer; font-size: 24px;"><i
                            class='bx bx-x'></i></button>
                </div>
                <div
                    style="flex: 1; background: #000; position: relative; overflow: hidden; display: flex; align-items: center; justify-content: center;">
                    <img id="cropImage" src="" style="max-width: 100%; max-height: 100%;">
                </div>
                <div style="padding: 15px; background: var(--white); border-top: 1px solid var(--border);">
                    <div
                        style="display: flex; justify-content: center; gap: 15px; margin-bottom: 15px; flex-wrap: wrap;">
                        <button type="button" onclick="cropper.rotate(-90)" class="btn-outline" style="padding: 8px;"><i
                                class='bx bx-rotate-left'></i> -90°</button>
                        <button type="button" onclick="cropper.rotate(90)" class="btn-outline" style="padding: 8px;"><i
                                class='bx bx-rotate-right'></i> +90°</button>
                        <button type="button" onclick="cropper.zoom(0.1)" class="btn-outline" style="padding: 8px;"><i
                                class='bx bx-zoom-in'></i></button>
                        <button type="button" onclick="cropper.zoom(-0.1)" class="btn-outline" style="padding: 8px;"><i
                                class='bx bx-zoom-out'></i></button>
                    </div>
                    <div style="display: flex; gap: 10px;">
                        <button type="button" onclick="closeCropModal()" class="btn-outline"
                            style="flex: 1; justify-content: center;">Cancel</button>
                        <button type="button" onclick="saveCrop()" class="btn-primary"
                            style="flex: 2; justify-content: center; background: #10B981;">Confirm Crop</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Cropper.js Script -->
        <script src="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.5.13/cropper.min.js"></script>
    </main>

    <script>
        // Custom Select Logic Initialization
        document.addEventListener('DOMContentLoaded', () => {
            const customSelect = document.getElementById('customRenterSelect');
            const trigger = customSelect.querySelector('.custom-select-trigger');
            const options = customSelect.querySelectorAll('.custom-option');
            const searchInput = document.getElementById('customSelectSearch');
            const hiddenSelect = document.getElementById('renterSelect');
            const selectText = document.getElementById('customSelectText');

            trigger.addEventListener('click', () => {
                customSelect.classList.toggle('open');
                if (customSelect.classList.contains('open')) {
                    searchInput.focus();
                }
            });

            options.forEach(option => {
                option.addEventListener('click', function () {
                    options.forEach(opt => opt.classList.remove('selected'));
                    this.classList.add('selected');

                    const val = this.getAttribute('data-value');
                    if (val === '') {
                        selectText.textContent = '-- Choose a Resident --';
                    } else {
                        selectText.textContent = this.querySelector('.opt-name').textContent + ' - Room ' + this.querySelector('.opt-room').textContent;
                    }

                    // Sync with hidden select
                    hiddenSelect.value = val;
                    hiddenSelect.dispatchEvent(new Event('change'));

                    customSelect.classList.remove('open');
                    searchInput.value = '';
                    filterOptions('');
                });
            });

            searchInput.addEventListener('input', (e) => {
                filterOptions(e.target.value.toLowerCase());
            });

            function filterOptions(searchTerm) {
                options.forEach(option => {
                    if (option.getAttribute('data-value') === '') return;
                    const name = option.getAttribute('data-name').toLowerCase();
                    const room = option.getAttribute('data-room').toLowerCase();
                    if (name.includes(searchTerm) || room.includes(searchTerm)) {
                        option.style.display = 'flex';
                    } else {
                        option.style.display = 'none';
                    }
                });
            }

            // Close on click outside
            document.addEventListener('click', (e) => {
                if (!customSelect.contains(e.target)) {
                    customSelect.classList.remove('open');
                }
            });
        });

        // Init dates
        document.getElementById('billDate').valueAsDate = new Date();
        const now = new Date();
        const prevMonthDate = new Date(now.getFullYear(), now.getMonth() - 1, 1);
        const prevMonth = String(prevMonthDate.getMonth() + 1).padStart(2, '0');
        const prevYear = String(prevMonthDate.getFullYear());

        document.getElementById('selectMonth').value = prevMonth;
        document.getElementById('selectYear').value = prevYear;
        updateMonthField();

        let cropper = null;
        let croppedBlob = null;
        let originalFile = null;

        // Handle File Input
        document.getElementById('meterScreenshot').addEventListener('change', function (e) {
            const file = e.target.files[0];
            if (!file) return;

            originalFile = file;
            const reader = new FileReader();
            reader.onload = function (event) {
                openCropModal(event.target.result);
            };
            reader.readAsDataURL(file);
        });

        function openCropModal(src) {
            const modal = document.getElementById('cropModal');
            const image = document.getElementById('cropImage');
            image.src = src;
            modal.style.display = 'flex';

            if (cropper) cropper.destroy();

            cropper = new Cropper(image, {
                aspectRatio: 300 / 140, // Lock crop ratio to match the 300x140 electrical bill display
                viewMode: 1, // Restrict crop box to not exceed the size of the canvas (image)
                autoCropArea: 1, // Maximize the initial crop area
                guides: true,
                highlight: true,
                dragMode: 'move',
                cropBoxMovable: false, // Fix the crop box position
                cropBoxResizable: false, // Prevent admin from shrinking or enlarging the crop box
                toggleDragModeOnDblclick: false,
            });
        }

        function closeCropModal() {
            document.getElementById('cropModal').style.display = 'none';
            if (!croppedBlob) {
                document.getElementById('meterScreenshot').value = '';
            }
        }

        function saveCrop() {
            if (!cropper) return;

            // Get high quality crop
            const canvas = cropper.getCroppedCanvas({
                maxWidth: 2048,
                maxHeight: 2048,
                imageSmoothingEnabled: true,
                imageSmoothingQuality: 'high',
            });

            canvas.toBlob((blob) => {
                croppedBlob = blob;
                document.getElementById('cropModal').style.display = 'none';
                showMsg('Meter area cropped successfully!', 'success');

                // OCR Suggestion (Optional Mock)
                // runOCR(blob);
            }, 'image/jpeg', 0.9);
        }

        function updateMonthField() {
            const m = document.getElementById('selectMonth').value;
            const y = document.getElementById('selectYear').value;
            document.getElementById('billMonth').value = `${y}-${m}`;

            // Update Receipt preview
            const monthNames = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
            const mText = monthNames[parseInt(m) - 1];
            document.getElementById('receiptMonthYear').textContent = `${mText} ${y}`;
        }

        let selectedRenterId = null;

        function updateSteps(step) {
            document.getElementById('step1').classList.remove('active', 'completed');
            document.getElementById('step2').classList.remove('active', 'completed');
            document.getElementById('step3').classList.remove('active', 'completed');
            document.getElementById('step4').classList.remove('active', 'completed');
            
            if(step >= 1) document.getElementById('step1').classList.add('active');
            if(step >= 2) {
                document.getElementById('step1').classList.add('completed');
                document.getElementById('step2').classList.add('active');
            }
            if(step >= 3) {
                document.getElementById('step2').classList.add('completed');
                document.getElementById('step3').classList.add('active');
            }
            if(step >= 4) {
                document.getElementById('step3').classList.add('completed');
                document.getElementById('step4').classList.add('active');
            }
        }

        function selectRenterDropdown(id) {
            const hiddenSelect = document.getElementById('renterSelect');
            hiddenSelect.value = id;
            hiddenSelect.dispatchEvent(new Event('change'));
            
            // Also update custom select visually
            const customSelect = document.getElementById('customRenterSelect');
            const options = customSelect.querySelectorAll('.custom-option');
            const selectText = document.getElementById('customSelectText');
            
            options.forEach(opt => opt.classList.remove('selected'));
            if (!id) {
                selectText.textContent = '-- Choose a Resident --';
                return;
            }
            const targetOpt = Array.from(options).find(opt => opt.getAttribute('data-value') == id);
            if(targetOpt) {
                targetOpt.classList.add('selected');
                selectText.textContent = targetOpt.querySelector('.opt-name').textContent + ' - Room ' + targetOpt.querySelector('.opt-room').textContent;
            }
        }

        async function loadRenterInfo() {
            const select = document.getElementById('renterSelect');
            const renterId = select.value;
            if (!renterId) {
                document.getElementById('emptyState').style.display = 'flex';
                document.getElementById('renterInfo').style.display = 'none';
                document.getElementById('billSummaryPanel').style.display = 'none';
                updateSteps(1);
                return;
            }
            selectedRenterId = renterId;
            const option = select.options[select.selectedIndex];
            document.getElementById('infoName').textContent = option.dataset.name;
            document.getElementById('infoRoom').textContent = option.dataset.room;
            
            document.getElementById('emptyState').style.display = 'none';
            document.getElementById('renterInfo').style.display = 'block';
            document.getElementById('billSummaryPanel').style.display = 'block';
            
            updateSteps(2);

            // Update Receipt Preview
            document.getElementById('receiptRenter').textContent = `${option.dataset.name} (Rm ${option.dataset.room})`;

            try {
                const res = await fetch(`get-last-reading.php?user_id=${renterId}`);
                const data = await res.json();
                const lastReading = data.last_reading || '0';
                document.getElementById('infoLastReading').textContent = lastReading;

                // Store last billed month and auto-select next month
                window.lastBilledMonth = data.last_month || null;
                if (window.lastBilledMonth) {
                    const mNames = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];
                    const parts = window.lastBilledMonth.split(' ');
                    if (parts.length === 2) {
                        let mIdx = mNames.indexOf(parts[0]);
                        let yVal = parseInt(parts[1], 10);
                        if (mIdx !== -1) {
                            let nextIdx = (mIdx + 1) % 12;
                            if (nextIdx === 0) yVal++;
                            let nextMStr = (nextIdx + 1).toString().padStart(2, '0');
                            if (document.getElementById('selectMonth').querySelector(`option[value="${nextMStr}"]`)) {
                                document.getElementById('selectMonth').value = nextMStr;
                            }
                            if (document.getElementById('selectYear').querySelector(`option[value="${yVal}"]`)) {
                                document.getElementById('selectYear').value = yVal.toString();
                            }
                            updateMonthField();
                        }
                    }
                }

                // Handle Advance Wallet (Auto-Credit applied backend)
                const balanceDiv = document.getElementById('infoBalance');
                balanceDiv.textContent = data.rent_billing_mode === 'advance' ? 'Advance rent · utilities for selected month' : (data.rent_billing_mode === 'arrears' ? 'Arrears rent · selected month' : 'Joining payment evidence needed: review resident billing mode');
                balanceDiv.style.color = 'rgba(255,255,255,0.7)';
                
                // Note: Advance wallet is handled entirely securely on the backend in save-bill.php
                document.getElementById('dues').value = '';

                const prevInput = document.getElementById('previousReading');
                prevInput.value = lastReading;

                // Auto fill Rent and Maintenance if missing or keep previous values
                document.getElementById('rentAmount').value = data.fixed_rent > 0 ? data.fixed_rent : '';
                document.getElementById('maintenance').value = data.fixed_maintenance ?? 0;

                if (data.is_base) {
                    prevInput.disabled = false;
                } else {
                    prevInput.disabled = true;
                }
            } catch (e) { console.error(e); }
            calculateBill();
        }

        function calculateBill() {
            const prev = parseFloat(document.getElementById('previousReading').value) || 0;
            const curr = parseFloat(document.getElementById('currentReading').value) || 0;
            const rate = parseFloat(document.getElementById('ratePerUnit').value) || 0;
            const rent = parseFloat(document.getElementById('rentAmount').value) || 0;
            const maint = parseFloat(document.getElementById('maintenance').value) || 0;
            const dues = parseFloat(document.getElementById('dues').value) || 0;
            const extra = parseFloat(document.getElementById('extraCharges').value) || 0;

            const units = Math.max(0, curr - prev);
            const elecCost = units * rate;
            const total = elecCost + rent + maint + dues + extra;

            document.getElementById('calcUnits').textContent = units;
            document.getElementById('calcElectricity').textContent = '₹' + Math.round(elecCost).toLocaleString('en-IN');
            document.getElementById('calcRent').textContent = '₹' + rent.toLocaleString('en-IN');
            document.getElementById('calcMaintenance').textContent = '₹' + maint.toLocaleString('en-IN');
            document.getElementById('calcDues').textContent = '₹' + dues.toLocaleString('en-IN');

            if (extra > 0) {
                document.getElementById('extraChargesDiv').style.display = 'flex';
                document.getElementById('calcExtraCharges').textContent = '₹' + Math.round(extra).toLocaleString('en-IN');
            } else {
                document.getElementById('extraChargesDiv').style.display = 'none';
            }

            document.getElementById('calcTotal').textContent = '₹' + Math.round(total).toLocaleString('en-IN');
            
            if (curr > 0 && curr >= prev) {
                updateSteps(3); // Bill Summary active
            } else {
                updateSteps(2);
            }
        }

        async function generateBill() {
            if (!selectedRenterId) { showMsg('Please select a renter', 'error'); return; }
            const curr = document.getElementById('currentReading').value;
            if (!curr) { showMsg('Enter current reading', 'error'); return; }
            
            const currVal = parseFloat(curr);
            const prevVal = parseFloat(document.getElementById('previousReading').value) || 0;
            if (currVal < prevVal) {
                showMsg('Current reading cannot be less than the last reading', 'error');
                return;
            }

            // Strict Protocol: Cannot generate bill for upcoming months relative to Invoice Issue Date or Current Calendar Date
            const billDateStr = document.getElementById('billDate').value;
            const billMonthStr = document.getElementById('billMonth').value; // e.g., "2026-03"
            if (billDateStr && billMonthStr) {
                const issueYearMonth = parseInt(billDateStr.substring(0, 4) + billDateStr.substring(5, 7), 10);
                const consumptionYearMonth = parseInt(billMonthStr.substring(0, 4) + billMonthStr.substring(5, 7), 10);
                const now = new Date();
                const currentYearMonth = now.getFullYear() * 100 + (now.getMonth() + 1);

                if (consumptionYearMonth > issueYearMonth) {
                    const mNames = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];
                    const cM = parseInt(billMonthStr.substring(5, 7), 10);
                    const cY = billMonthStr.substring(0, 4);
                    showMsg(`Protocol Violation: Cannot generate a bill for upcoming month (${mNames[cM-1]} ${cY}) when invoice issue date is ${billDateStr}. You can only generate bills up to the issue month.`, 'error');
                    return;
                }
                if (consumptionYearMonth > currentYearMonth) {
                    showMsg('Protocol Violation: Cannot generate a bill for an upcoming future month beyond the current calendar date.', 'error');
                    return;
                }

                // Check for skipped months against lastBilledMonth
                if (window.lastBilledMonth) {
                    const mNames = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];
                    const parts = window.lastBilledMonth.split(' ');
                    if (parts.length === 2) {
                        let mIdx = mNames.indexOf(parts[0]);
                        let yVal = parseInt(parts[1], 10);
                        if (mIdx !== -1) {
                            let nextIdx = (mIdx + 1) % 12;
                            if (nextIdx === 0) yVal++;
                            let expectedYM = yVal * 100 + (nextIdx + 1);
                            if (consumptionYearMonth > expectedYM) {
                                showMsg(`Protocol Violation: Skipped Month! The bill for ${mNames[nextIdx]} ${yVal} has not been generated yet. Please generate the ${mNames[nextIdx]} ${yVal} bill first.`, 'error');
                                return;
                            }
                        }
                    }
                }
            }

            const btn = document.getElementById('generateBtn');
            const originalText = btn.innerHTML;
            btn.innerHTML = "<i class='bx bx-loader bx-spin' style='font-size: 20px;'></i> Generating...";
            btn.style.pointerEvents = 'none';
            btn.style.opacity = '0.8';

            // Force browser repaint to show loading animation
            await new Promise(resolve => setTimeout(resolve, 50));

            const fd = new FormData();
            fd.append('csrf', '<?php echo getCsrfToken(); ?>');
            fd.append('user_id', selectedRenterId);
            fd.append('bill_date', document.getElementById('billDate').value);
            fd.append('bill_month', document.getElementById('billMonth').value);
            fd.append('previous_reading', document.getElementById('previousReading').value);
            fd.append('current_reading', curr);
            fd.append('rate_per_unit', document.getElementById('ratePerUnit').value);
            fd.append('rent_amount', document.getElementById('rentAmount').value);
            fd.append('maintenance', document.getElementById('maintenance').value);
            fd.append('dues', document.getElementById('dues').value);
            fd.append('extra_charges_desc', document.getElementById('extraChargesDesc').value);
            fd.append('extra_charges', document.getElementById('extraCharges').value);

            const screenshotFile = document.getElementById('meterScreenshot').files[0];
            if (originalFile) {
                fd.append('meter_original', originalFile);
            }
            if (croppedBlob) {
                fd.append('meter_crop', croppedBlob, 'meter_crop.jpg');
            }

            try {
                const res = await fetch('save-bill.php', { method: 'POST', body: fd });
                const text = await res.text();
                let data;
                try {
                    data = JSON.parse(text);
                } catch (e) {
                    console.error("Server raw response:", text);
                    showMsg('Server Error: Invalid response format. Check console.', 'error');
                    return;
                }

                if (data.success) {
                    showMsg('Bill generated successfully!', 'success');
                    localStorage.removeItem('billFormState');
                    updateSteps(4);
                    // Refresh the "Last Reading" display without redirecting
                    document.getElementById('infoLastReading').textContent = curr;
                    document.getElementById('previousReading').value = curr;
                    document.getElementById('currentReading').value = '';

                    // Optionally add a "View Slip" link in the success message area
                    const slipLink = document.createElement('a');
                    slipLink.href = 'slip.php?elec_id=' + data.bill_id;
                    slipLink.target = '_blank';
                    slipLink.innerHTML = "<i class='bx bxs-file-pdf' style='font-size: 16px; margin-right: 4px;'></i> View Slip";
                    slipLink.style.display = 'inline-flex';
                    slipLink.style.alignItems = 'center';
                    slipLink.style.background = '#10B981';
                    slipLink.style.color = '#fff';
                    slipLink.style.padding = '6px 12px';
                    slipLink.style.borderRadius = '8px';
                    slipLink.style.fontSize = '13px';
                    slipLink.style.fontWeight = '700';
                    slipLink.style.textDecoration = 'none';
                    slipLink.style.marginLeft = '16px';
                    slipLink.style.boxShadow = '0 4px 6px rgba(16, 185, 129, 0.2)';
                    slipLink.style.transition = 'transform 0.2s';
                    slipLink.onmouseover = () => slipLink.style.transform = 'scale(1.05)';
                    slipLink.onmouseout = () => slipLink.style.transform = 'scale(1)';
                    
                    document.getElementById('alertBox').appendChild(slipLink);

                    calculateBill();
                } else {
                    showMsg(data.message || 'Error saving bill', 'error');
                }
            } catch (e) {
                console.error(e);
                showMsg('Network error: Unable to connect to server.', 'error');
            } finally {
                const btn = document.getElementById('generateBtn');
                btn.innerHTML = "<i class='bx bx-printer' style='font-size: 20px;'></i> Generate Bill";
                btn.style.pointerEvents = 'auto';
                btn.style.opacity = '1';
            }
        }

        function showMsg(m, t) {
            const box = document.getElementById('alertBox');
            box.style.display = 'flex';
            box.style.alignItems = 'center';
            box.style.boxShadow = '0 10px 25px rgba(0,0,0,0.1)';
            box.style.border = '1px solid';
            box.style.transition = 'all 0.3s ease';
            
            if (t == 'success') {
                box.style.background = '#ECFDF5';
                box.style.color = '#065F46';
                box.style.borderColor = '#A7F3D0';
                box.innerHTML = `<i class='bx bx-check-circle' style='font-size: 24px; color: #10B981; margin-right: 12px;'></i> <div style='font-weight: 600; font-size: 14px;'>${m}</div>`;
            } else {
                box.style.background = '#FEF2F2';
                box.style.color = '#991B1B';
                box.style.borderColor = '#FECACA';
                box.innerHTML = `<i class='bx bx-error-circle' style='font-size: 24px; color: #EF4444; margin-right: 12px;'></i> <div style='font-weight: 600; font-size: 14px;'>${m}</div>`;
            }
            
            if(window.alertTimeout) clearTimeout(window.alertTimeout);
            // keep it visible slightly longer since it has a button
            window.alertTimeout = setTimeout(() => { box.style.display = 'none'; }, 6000);
        }

        function resetForm(showMessage = true) {
            // Clear only the specified data fields
            document.getElementById('currentReading').value = '';
            document.getElementById('dues').value = '';
            document.getElementById('extraCharges').value = '';
            document.getElementById('extraChargesDesc').value = '';
            
            // Clear the meter screenshot
            document.getElementById('meterScreenshot').value = '';
            croppedBlob = null;
            originalFile = null;

            // Optional: update the calculation immediately to show 0
            if (typeof calculateBill === 'function') {
                calculateBill();
            }

            // Update the form state in localStorage so the cleared values persist
            saveFormState();

            if (showMessage) {
                showMsg('Form reset successfully!', 'success');
            }
        }

        function saveFormState() {
            const state = {
                renterId: document.getElementById('renterSelect').value,
                billDate: document.getElementById('billDate').value,
                selectMonth: document.getElementById('selectMonth').value,
                selectYear: document.getElementById('selectYear').value,
                previousReading: document.getElementById('previousReading').value,
                currentReading: document.getElementById('currentReading').value,
                ratePerUnit: document.getElementById('ratePerUnit').value,
                rentAmount: document.getElementById('rentAmount').value,
                maintenance: document.getElementById('maintenance').value,
                dues: document.getElementById('dues').value,
                extraCharges: document.getElementById('extraCharges').value,
                extraChargesDesc: document.getElementById('extraChargesDesc').value
            };
            localStorage.setItem('billFormState', JSON.stringify(state));
        }

        async function restoreFormState() {
            const saved = localStorage.getItem('billFormState');
            if (saved) {
                try {
                    const state = JSON.parse(saved);
                    if (state.renterId) {
                        const hiddenSelect = document.getElementById('renterSelect');
                        hiddenSelect.value = state.renterId;
                        const customSelect = document.getElementById('customRenterSelect');
                        if (customSelect) {
                            const options = customSelect.querySelectorAll('.custom-option');
                            const selectText = document.getElementById('customSelectText');
                            options.forEach(opt => opt.classList.remove('selected'));
                            const targetOpt = Array.from(options).find(opt => opt.getAttribute('data-value') == state.renterId);
                            if(targetOpt) {
                                targetOpt.classList.add('selected');
                                selectText.textContent = targetOpt.querySelector('.opt-name').textContent + ' - Room ' + targetOpt.querySelector('.opt-room').textContent;
                            }
                        }

                        await loadRenterInfo();
                        
                        if(state.billDate) document.getElementById('billDate').value = state.billDate;
                        if(state.selectMonth) document.getElementById('selectMonth').value = state.selectMonth;
                        if(state.selectYear) document.getElementById('selectYear').value = state.selectYear;
                        updateMonthField();
                        
                        if(state.previousReading) document.getElementById('previousReading').value = state.previousReading;
                        if(state.currentReading) document.getElementById('currentReading').value = state.currentReading;
                        if(state.ratePerUnit) document.getElementById('ratePerUnit').value = state.ratePerUnit;
                        if(state.rentAmount) document.getElementById('rentAmount').value = state.rentAmount;
                        if(state.maintenance) document.getElementById('maintenance').value = state.maintenance;
                        if(state.dues) document.getElementById('dues').value = state.dues;
                        if(state.extraCharges) document.getElementById('extraCharges').value = state.extraCharges;
                        if(state.extraChargesDesc) document.getElementById('extraChargesDesc').value = state.extraChargesDesc;
                        calculateBill();
                    }
                } catch(e) { console.error('Error restoring state', e); }
            }
        }

        document.addEventListener('input', (e) => {
            if(e.target.tagName === 'INPUT' || e.target.tagName === 'SELECT' || e.target.tagName === 'TEXTAREA') {
                saveFormState();
            }
        });
        
        document.addEventListener('DOMContentLoaded', () => {
            const urlParams = new URLSearchParams(window.location.search);
            const getUserId = urlParams.get('user_id');
            
            if (getUserId) {
                selectRenterDropdown(getUserId);
                setTimeout(() => {
                    const step2 = document.getElementById('step2');
                    if (step2) {
                        step2.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    }
                }, 300);
            } else {
                localStorage.removeItem('billFormState');
                selectRenterDropdown('');
                if (typeof resetForm === 'function') resetForm(false);
            }
        });

    </script>
</body>

</html>