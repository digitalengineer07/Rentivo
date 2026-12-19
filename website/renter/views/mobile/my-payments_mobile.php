<?php
// EXCLUSIVE MOBILE VIEW FOR MY-PAYMENTS
?>
<!-- Mobile Header -->
<header class="premium-header-pill">
    <div class="m-header-left-group" style="display: flex; align-items: center; gap: 12px;">
        <div class="m-header-module m-header-left" onclick="if(typeof openMobileSidebar==='function') openMobileSidebar(event); else { document.querySelector('.sidebar')?.classList.add('mobile-drawer-open'); }">
            <i class='bx bx-menu-alt-left'></i>
        </div>
        <h1 class="m-page-title" style="font-size: 20px; font-weight: 800; color: #ffffff; margin: 0; letter-spacing: -0.5px; display: flex; align-items: center; gap: 2px;">
            <i class='bx bx-credit-card' style="font-size: 22px; color: #ffffff; margin-top: 2px;"></i>
            Payments
        </h1>
    </div>
    
    <div class="m-header-module m-header-right" style="display: flex; align-items: center; gap: 2px;">
        <div class="header-icon-btn" id="themeToggleMobile" onclick="if(typeof toggleTheme==='function'){toggleTheme(event);}else{const d=!document.documentElement.classList.contains('dark-theme');document.documentElement.classList.toggle('dark-theme',d);if(document.body)document.body.classList.toggle('dark-theme',d);localStorage.setItem('theme',d?'dark':'light');const i=this.querySelector('i');if(i)i.className=d?'bx bx-sun':'bx bx-moon';}">
            <i class='bx bx-moon'></i>
        </div>
        <div class="header-icon-btn" onclick="openMobileNotif()">
            <i class='bx bx-bell'></i>
            <?php if (isset($unread_count) && $unread_count > 0): ?>
                <span class="m-notif-badge"></span>
            <?php endif; ?>
        </div>
        <a href="#" class="header-profile-btn" onclick="openMobileProfile(); return false;" style="width: 38px; height: 38px; border-radius: 50%; overflow: hidden; border: 2px solid rgba(255,255,255,0.2); display: block; text-decoration: none;">
            <?php if (!empty($user['profile_pic'])): ?>
                <img src="<?= s(document_link($user['profile_pic'],0,'profiles')) ?>" alt="Profile" style="width: 100%; height: 100%; object-fit: cover;">
            <?php else: ?>
                <div style="width: 100%; height: 100%; background: #624BFF; display: flex; align-items: center; justify-content: center; color: #fff; font-size: 16px; font-weight: 800;">
                    <?php echo strtoupper(substr(trim($user['name'] ?? ($user['username'] ?? 'U')), 0, 1)); ?>
                </div>
            <?php endif; ?>
        </a>
    </div>
</header>
<div style="height: 90px; width: 100%; display: block; flex-shrink: 0;"></div>


<div class="animate-up" style="padding: 0 16px 15px 16px;">
    
    <!-- KPI Grid -->
    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 24px; margin-top: 8px;">
        <!-- Card 1 -->
        <div style="background: var(--white); border-radius: 16px; padding: 16px; box-shadow: 0 4px 15px rgba(0,0,0,0.03); border: 1px solid var(--border); display: flex; flex-direction: column; align-items: center; text-align: center;">
            <div style="width: 44px; height: 44px; border-radius: 12px; background: rgba(255,75,107,0.1); color: #FF4B6B; display: flex; align-items: center; justify-content: center; font-size: 24px; margin-bottom: 12px;">
                <i class='bx bx-credit-card-alt'></i>
            </div>
            <p style="font-size: 11px; color: var(--text-dark); font-weight: 700; margin: 0 0 4px 0;">Total Outstanding</p>
            <h2 style="font-size: 20px; font-weight: 800; color: #FF4B6B; margin: 0 0 12px 0;">₹<?php echo number_format((float)$total_due); ?></h2>
            <span style="background: rgba(255,75,107,0.1); color: #FF4B6B; font-size: 10px; font-weight: 700; padding: 4px 12px; border-radius: 12px; width: 100%; box-sizing: border-box;"><?php echo $total_due > 0 ? 'Payment Due' : 'All Clear'; ?></span>
        </div>
        <!-- Card 2 -->
        <div style="background: var(--white); border-radius: 16px; padding: 16px; box-shadow: 0 4px 15px rgba(0,0,0,0.03); border: 1px solid var(--border); display: flex; flex-direction: column; align-items: center; text-align: center;">
            <div style="width: 44px; height: 44px; border-radius: 12px; background: rgba(245,158,11,0.1); color: #F59E0B; display: flex; align-items: center; justify-content: center; font-size: 24px; margin-bottom: 12px;">
                <i class='bx bx-bolt-circle'></i>
            </div>
            <p style="font-size: 11px; color: var(--text-dark); font-weight: 700; margin: 0 0 4px 0;">Electricity Due</p>
            <h2 style="font-size: 20px; font-weight: 800; color: var(--text-dark); margin: 0 0 12px 0;">₹<?php echo number_format((float)$elec_due); ?></h2>
            <span style="background: rgba(245,158,11,0.1); color: #D97706; font-size: 10px; font-weight: 700; padding: 4px 12px; border-radius: 12px; width: 100%; box-sizing: border-box;">Due on <?php echo date('31 M Y'); ?></span>
        </div>
        <!-- Card 3 -->
        <div style="background: var(--white); border-radius: 16px; padding: 16px; box-shadow: 0 4px 15px rgba(0,0,0,0.03); border: 1px solid var(--border); display: flex; flex-direction: column; align-items: center; text-align: center;">
            <div style="width: 44px; height: 44px; border-radius: 12px; background: rgba(98,75,255,0.1); color: #624BFF; display: flex; align-items: center; justify-content: center; font-size: 24px; margin-bottom: 12px;">
                <i class='bx bx-home-alt'></i>
            </div>
            <p style="font-size: 11px; color: var(--text-dark); font-weight: 700; margin: 0 0 4px 0;">Rent Due</p>
            <h2 style="font-size: 20px; font-weight: 800; color: var(--text-dark); margin: 0 0 12px 0;">₹<?php echo number_format((float)$rent_due); ?></h2>
            <span style="background: rgba(98,75,255,0.1); color: #624BFF; font-size: 10px; font-weight: 700; padding: 4px 12px; border-radius: 12px; width: 100%; box-sizing: border-box;">Due on <?php echo date('05 M Y', strtotime('+1 month')); ?></span>
        </div>
        <!-- Card 4 -->
        <div style="background: var(--white); border-radius: 16px; padding: 16px; box-shadow: 0 4px 15px rgba(0,0,0,0.03); border: 1px solid var(--border); display: flex; flex-direction: column; align-items: center; text-align: center;">
            <div style="width: 44px; height: 44px; border-radius: 12px; background: rgba(16,185,129,0.1); color: #10B981; display: flex; align-items: center; justify-content: center; font-size: 24px; margin-bottom: 12px;">
                <i class='bx bx-check-circle'></i>
            </div>
            <p style="font-size: 11px; color: var(--text-dark); font-weight: 700; margin: 0 0 4px 0;">Last Payment</p>
            <h2 style="font-size: 20px; font-weight: 800; color: var(--text-dark); margin: 0 0 12px 0;">₹<?php echo number_format((float)($last_payment['total_amount'] ?? 0)); ?></h2>
            <span style="background: rgba(16,185,129,0.1); color: #10B981; font-size: 10px; font-weight: 700; padding: 4px 12px; border-radius: 12px; width: 100%; box-sizing: border-box;">Paid on <?php echo isset($last_payment['payment_date']) ? date('d M Y', strtotime($last_payment['payment_date'])) : 'N/A'; ?></span>
        </div>
    </div>

    <!-- Tabs -->
    <div style="display: flex; justify-content: space-between; border-bottom: 2px solid var(--border); margin-bottom: 16px;">
        <button class="m-ptab active" onclick="filterMobilePayments('all', this)">All Payments</button>
        <button class="m-ptab" onclick="filterMobilePayments('rent', this)">Rent</button>
        <button class="m-ptab" onclick="filterMobilePayments('electricity', this)">Electricity</button>
        <button class="m-ptab" onclick="filterMobilePayments('other', this)">Other</button>
    </div>

    <!-- Filters -->
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
        <div style="display: flex; align-items: center; gap: 2px; border: 1px solid var(--border); padding: 4px 12px; border-radius: 8px; font-size: 12px; font-weight: 600; color: var(--text-dark); background: var(--white);">
            <i class='bx bx-calendar'></i>
            <select style="border: none; background: transparent; font-weight: 600; color: var(--text-dark); outline: none;" onchange="filterMobileByYear(this.value)">
                <option value="all">All Years</option>
                <option value="<?php echo date('Y'); ?>"><?php echo date('Y'); ?></option>
                <option value="<?php echo date('Y') - 1; ?>"><?php echo date('Y') - 1; ?></option>
            </select>
        </div>
        <button style="border: 1px solid var(--border); background: var(--white); padding: 8px 12px; border-radius: 8px; font-size: 12px; font-weight: 600; color: var(--text-dark); display: flex; align-items: center; gap: 2px; cursor: pointer;">
            <i class='bx bx-filter-alt'></i> Filter
        </button>
    </div>

    <!-- Transactions List -->
    <div style="display: flex; flex-direction: column; background: var(--white); border-radius: 16px; border: 1px solid var(--border); overflow: hidden; margin-bottom: 24px;">
                <?php 
        $all_mobile = [];
        foreach ($merged_rents as $t) {
            $t['item_type'] = 'rent_or_other';
            $all_mobile[] = $t;
        }
        // Take all elecs, or maybe just the same slice? The original code did array_slice($elecs, 0, 3).
        // Let's take all of them so it matches desktop, but if we need slice, we will do it.
        // Actually, since they want "month wise with both electricity record and rent record just like payment page on desktop view mode", desktop takes all bills!
        foreach ($elecs as $t) {
            $t['item_type'] = 'elec_only';
            $all_mobile[] = $t;
        }
        
        $mobile_aggregates = [];
        foreach($all_mobile as $t) {
            $m = $t['month'];
            if(!isset($mobile_aggregates[$m])) {
                $mobile_aggregates[$m] = [
                    'item_type' => 'aggregate',
                    'month' => $m,
                    'amount' => 0,
                    'id' => 0,
                    'remaining_amount' => 0,
                    'status' => 'Paid',
                    'has_unpaid' => false,
                    'has_partial' => false,
                    'has_paid' => false
                ];
            }
            if (!empty($t['id']) && (!isset($mobile_aggregates[$m]['id']) || empty($mobile_aggregates[$m]['id']))) {
                $mobile_aggregates[$m]['id'] = $t['id'];
            }
            
            // EXCLUDE arrears from the monthly aggregate sum
            if (isset($t['split_type']) && $t['split_type'] === 'dues_only') {
                // Do not add arrears/dues amount to the "Total Payment" row for this month
            } else {
                $mobile_aggregates[$m]['amount'] += (float)$t['amount'];
                $mobile_aggregates[$m]['remaining_amount'] += isset($t['remaining_amount']) ? (float)$t['remaining_amount'] : (float)$t['amount'];
            }
            $st = strtolower($t['status'] ?? 'paid');
            if($st == 'unpaid' || $st == 'due') $mobile_aggregates[$m]['has_unpaid'] = true;
            elseif($st == 'partial') $mobile_aggregates[$m]['has_partial'] = true;
            elseif($st == 'paid') $mobile_aggregates[$m]['has_paid'] = true;
        }

        foreach($mobile_aggregates as &$agg) {
            $agg['status'] = 'Unpaid';
            if ($agg['has_partial'] || ($agg['has_paid'] && $agg['has_unpaid'])) {
                $agg['status'] = 'Partial';
            } elseif ($agg['has_paid'] && !$agg['has_unpaid'] && !$agg['has_partial']) {
                $agg['status'] = 'Paid';
            }
        }
        unset($agg);

        foreach($mobile_aggregates as $agg) {
            $all_mobile[] = $agg;
        }

        usort($all_mobile, function($a, $b) {
            $t1 = strtotime($b['month'] . '-01');
            $t2 = strtotime($a['month'] . '-01');
            return $t1 <=> $t2;
        });
        
        foreach ($all_mobile as $idx => $t): 
            $isLast = ($idx === count($all_mobile) - 1);
            $isPending = ($t['status'] === 'Due');
            $amount = (float)$t['amount'];
            $displayAmount = ($t['status'] === 'Paid') ? $amount : (isset($t['remaining_amount']) ? (float)$t['remaining_amount'] : $amount);
            $dataYear = date('Y', strtotime($t['month'] . '-01'));

            if ($t['item_type'] === 'aggregate'):
                $icon = "<i class='bx bx-receipt'></i>";
                $iconStyle = "background: rgba(98, 75, 255, 0.1); color: #624BFF;";
                $title = "Total Payment";
                $subtitle = date('M Y', strtotime($t['month'] . '-01'));
                $dataType = 'all-aggregate';
                $isPending = ($t['status'] === 'Unpaid' || $t['status'] === 'Partial');
        ?>
            <div class="m-pay-card-item" data-type="<?php echo $dataType; ?>" data-year="<?php echo $dataYear; ?>" style="display: flex; align-items: center; padding: 16px; border-bottom: <?php echo $isLast ? 'none' : '1px solid var(--border)'; ?>; position: relative; overflow: hidden;">
                <?php if ($t['status'] === 'Partial'): ?>
                    <span style="position: absolute; top: 0; right: 0; background: rgba(245,158,11,0.1); color: #D97706; padding: 4px 12px; border-radius: 0 16px 0 12px; font-size: 10px; font-weight: 800;">Partial</span>
                <?php elseif ($isPending): ?>
                    <span style="position: absolute; top: 0; right: 0; background: rgba(245,158,11,0.1); color: #D97706; padding: 4px 12px; border-radius: 0 16px 0 12px; font-size: 10px; font-weight: 800;">Pending</span>
                <?php else: ?>
                    <span style="position: absolute; top: 0; right: 0; background: rgba(16,185,129,0.1); color: #10B981; padding: 4px 12px; border-radius: 0 16px 0 12px; font-size: 10px; font-weight: 800;">Paid</span>
                <?php endif; ?>
                <!-- Icon -->
                <div style="<?php echo $iconStyle; ?> width: 44px; height: 44px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 24px; flex-shrink: 0;">
                    <?php echo $icon; ?>
                </div>
                
                <!-- Body -->
                <div style="flex: 1; min-width: 0; margin-left: 12px;">
                    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 4px;">
                        <h4 style="font-size: 13px; font-weight: 800; color: var(--text-dark); margin: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: flex; align-items: center; gap: 2px;">
                            <?php echo $title; ?>
                        </h4>
                        <div style="text-align: right;">
                            <div style="font-size: 13px; font-weight: 800; color: var(--text-dark);">₹<?php echo number_format($displayAmount); ?></div>
                            <?php if ($t['status'] === 'Partial' && $displayAmount < $amount): ?>
                                <div style="font-size: 10px; color: var(--text-gray); font-weight: 500;">Orig: ₹<?php echo number_format($amount); ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div style="display: flex; align-items: center; justify-content: space-between;">
                        <p style="font-size: 11px; color: var(--text-gray); margin: 0; display: flex; align-items: center; gap: 2px;">
                            <?php echo $subtitle; ?>
                        </p>
                        <?php if ($t['status'] === 'Partial'): ?>
                            <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                                <button onclick="openPaymentModal(<?php echo max(0, min((float)$displayAmount, (float)$total_due)); ?>, 'Total Payment', 'monthly', 0, '<?php echo addslashes(date('F Y', strtotime($t['month'].'-01'))); ?>')" style="background: white; border: 1px solid rgba(255, 75, 107, 0.3); color: #FF4B6B; border-radius: 12px; padding: 4px 10px; font-size: 10px; font-weight: 700; display: inline-flex; align-items: center; gap: 2px; cursor: pointer;">
                                    <i class='bx bx-revision'></i> Pay Now
                                </button>
                                <a href="payment-history.php?month=<?php echo urlencode(date('F Y', strtotime($t['month'].'-01'))); ?>" style="background: white; border: 1px solid rgba(98, 75, 255, 0.3); color: #624BFF; border-radius: 12px; padding: 4px 10px; font-size: 10px; font-weight: 700; display: inline-flex; align-items: center; gap: 2px; cursor: pointer; text-decoration: none;">
                                    <i class='bx bx-history'></i> History
                                </a>
                            </div>
                        <?php elseif ($isPending): ?>
                            <button onclick="openPaymentModal(<?php echo max(0, min((float)$displayAmount, (float)$total_due)); ?>, 'Total Payment', 'monthly', 0, '<?php echo addslashes(date('F Y', strtotime($t['month'].'-01'))); ?>')" style="background: white; border: 1px solid rgba(255, 75, 107, 0.3); color: #FF4B6B; border-radius: 12px; padding: 4px 10px; font-size: 10px; font-weight: 700; display: inline-flex; align-items: center; gap: 2px; cursor: pointer;">
                                <i class='bx bx-revision'></i> Pay Now
                            </button>
                        <?php else: ?>
                            <div style="display: flex; align-items: center; gap: 2px;">
                                <span style="font-size: 10px; color: var(--text-gray);"><?php echo date('d M Y', strtotime($t['month']. '-05')); ?></span>
                                <?php if(!empty($t['id'])): ?>
                                    <a href="receipt.php?month=<?php echo urlencode(date('F Y', strtotime($t['month'].'-01'))); ?>" style="text-decoration: none; background: rgba(98, 75, 255, 0.05); border: 1px solid rgba(98, 75, 255, 0.2); border-radius: 8px; padding: 6px 10px; display: inline-flex; align-items: center; justify-content: center; color: #624BFF; cursor: pointer;"><i class='bx bx-download' style="font-size: 16px;"></i></a>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php elseif ($t['item_type'] === 'rent_or_other'):
                // Determine icons based on source
                if (isset($t['split_type']) && $t['split_type'] === 'dues_only') {
                    $icon = "<i class='bx bx-receipt'></i>";
                    $iconStyle = "background: rgba(245, 158, 11, 0.1); color: #F59E0B;";
                    $title = "Other Charges";
                    $subtitle = isset($t['extra_charges_desc']) && !empty($t['extra_charges_desc']) ? $t['extra_charges_desc'] : 'Miscellaneous';
                    $dataType = 'other';
                } else if ($t['source'] === 'rent_table' || $t['source'] === 'elec_table' && $amount > 0) {
                    $icon = "<i class='bx bx-home-alt'></i>";
                    $iconStyle = "background: rgba(98, 75, 255, 0.1); color: #624BFF;";
                    $title = "Rent & Maintenance";
                    $subtitle = date('M Y', strtotime($t['month'] . '-01'));
                    $dataType = 'rent';
                } else if ($t['source'] === 'advance') {
                    $icon = "<i class='bx bx-receipt'></i>";
                    $iconStyle = "background: rgba(59, 130, 246, 0.1); color: #3B82F6;";
                    $title = "Advance Payment";
                    $subtitle = date('M Y', strtotime($t['month'] . '-01'));
                    $dataType = 'other';
                } else {
                    $icon = "<i class='bx bx-wrench'></i>";
                    $iconStyle = "background: rgba(255, 75, 107, 0.1); color: #FF4B6B;";
                    $title = "Maintenance Charge";
                    $subtitle = date('M Y', strtotime($t['month'] . '-01'));
                    $dataType = 'other';
                }
        ?>
            <div class="m-pay-card-item" data-type="<?php echo $dataType; ?>" data-year="<?php echo $dataYear; ?>" style="display: flex; align-items: center; padding: 16px; border-bottom: <?php echo $isLast ? 'none' : '1px solid var(--border)'; ?>; position: relative; overflow: hidden;">
                <?php if ($t['status'] === 'Partial'): ?>
                    <span style="position: absolute; top: 0; right: 0; background: rgba(245,158,11,0.1); color: #D97706; padding: 4px 12px; border-radius: 0 16px 0 12px; font-size: 10px; font-weight: 800;">Partial</span>
                <?php elseif ($isPending): ?>
                    <span style="position: absolute; top: 0; right: 0; background: rgba(245,158,11,0.1); color: #D97706; padding: 4px 12px; border-radius: 0 16px 0 12px; font-size: 10px; font-weight: 800;">Pending</span>
                <?php else: ?>
                    <span style="position: absolute; top: 0; right: 0; background: rgba(16,185,129,0.1); color: #10B981; padding: 4px 12px; border-radius: 0 16px 0 12px; font-size: 10px; font-weight: 800;">Paid</span>
                <?php endif; ?>
                <!-- Icon -->
                <div style="<?php echo $iconStyle; ?> width: 44px; height: 44px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 24px; flex-shrink: 0;">
                    <?php echo $icon; ?>
                </div>
                
                <!-- Body -->
                <div style="flex: 1; min-width: 0; margin-left: 12px;">
                    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 4px;">
                        <h4 style="font-size: 13px; font-weight: 800; color: var(--text-dark); margin: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: flex; align-items: center; gap: 2px;">
                            <?php echo $title; ?>
                        </h4>
                        <div style="text-align: right;">
                            <div style="font-size: 13px; font-weight: 800; color: var(--text-dark);">₹<?php echo number_format($displayAmount); ?></div>
                            <?php if ($t['status'] === 'Partial' && $displayAmount < $amount): ?>
                                <div style="font-size: 10px; color: var(--text-gray); font-weight: 500;">Orig: ₹<?php echo number_format($amount); ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div style="display: flex; align-items: center; justify-content: space-between;">
                        <p style="font-size: 11px; color: var(--text-gray); margin: 0; display: flex; align-items: center; gap: 2px;">
                            <?php echo $subtitle; ?>
                        </p>
                        <?php if ($t['status'] === 'Partial'): ?>
                            <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                                <button onclick="openPaymentModal(<?php echo max(0, min((float)$displayAmount, (float)$total_due)); ?>, '<?php echo addslashes($title); ?>', '<?php echo $t['source'] === 'advance' ? 'advance' : 'rent'; ?>', <?php echo $t['id']; ?>, '<?php echo addslashes(date('F Y', strtotime($t['month'].'-01'))); ?>')" style="background: white; border: 1px solid rgba(255, 75, 107, 0.3); color: #FF4B6B; border-radius: 12px; padding: 4px 10px; font-size: 10px; font-weight: 700; display: inline-flex; align-items: center; gap: 2px; cursor: pointer;">
                                    <i class='bx bx-revision'></i> Pay Now
                                </button>
                                <a href="payment-history.php?month=<?php echo urlencode(date('F Y', strtotime($t['month'].'-01'))); ?>" style="background: white; border: 1px solid rgba(98, 75, 255, 0.3); color: #624BFF; border-radius: 12px; padding: 4px 10px; font-size: 10px; font-weight: 700; display: inline-flex; align-items: center; gap: 2px; cursor: pointer; text-decoration: none;">
                                    <i class='bx bx-history'></i> History
                                </a>
                            </div>
                        <?php elseif ($isPending): ?>
                            <button onclick="openPaymentModal(<?php echo max(0, min((float)$displayAmount, (float)$total_due)); ?>, '<?php echo addslashes($title); ?>', '<?php echo $t['source'] === 'advance' ? 'advance' : 'rent'; ?>', <?php echo $t['id']; ?>, '<?php echo addslashes(date('F Y', strtotime($t['month'].'-01'))); ?>')" style="background: white; border: 1px solid rgba(255, 75, 107, 0.3); color: #FF4B6B; border-radius: 12px; padding: 4px 10px; font-size: 10px; font-weight: 700; display: inline-flex; align-items: center; gap: 2px; cursor: pointer;">
                                <i class='bx bx-revision'></i> Pay Now
                            </button>
                        <?php else: ?>
                            <div style="display: flex; align-items: center; gap: 2px;">
                                <span style="font-size: 10px; color: var(--text-gray);"><?php echo date('d M Y', strtotime($t['month']. '-05')); ?></span>
                                <?php if(!empty($t['id']) && isset($t['source']) && $t['source'] === 'elec_table'): ?>
                                    <a href="receipt.php?month=<?php echo urlencode(date('F Y', strtotime($t['month'].'-01'))); ?>" style="text-decoration: none; background: rgba(98, 75, 255, 0.05); border: 1px solid rgba(98, 75, 255, 0.2); border-radius: 8px; padding: 6px 10px; display: inline-flex; align-items: center; justify-content: center; color: #624BFF; cursor: pointer;"><i class='bx bx-download' style="font-size: 16px;"></i></a>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <div class="m-pay-card-item" data-type="electricity" data-year="<?php echo $dataYear; ?>" style="display: flex; align-items: center; padding: 16px; border-bottom: <?php echo $isLast ? 'none' : '1px solid var(--border)'; ?>; position: relative; overflow: hidden;">
                <?php if ($t['status'] === 'Partial'): ?>
                    <span style="position: absolute; top: 0; right: 0; background: rgba(245,158,11,0.1); color: #D97706; padding: 4px 12px; border-radius: 0 16px 0 12px; font-size: 10px; font-weight: 800;">Partial</span>
                <?php elseif ($isPending): ?>
                    <span style="position: absolute; top: 0; right: 0; background: rgba(245,158,11,0.1); color: #D97706; padding: 4px 12px; border-radius: 0 16px 0 12px; font-size: 10px; font-weight: 800;">Pending</span>
                <?php else: ?>
                    <span style="position: absolute; top: 0; right: 0; background: rgba(16,185,129,0.1); color: #10B981; padding: 4px 12px; border-radius: 0 16px 0 12px; font-size: 10px; font-weight: 800;">Paid</span>
                <?php endif; ?>
                <!-- Icon -->
                <div style="background: rgba(245, 158, 11, 0.1); color: #F59E0B; width: 44px; height: 44px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 24px; flex-shrink: 0;">
                    <i class='bx bx-bolt-circle'></i>
                </div>
                
                <!-- Body -->
                <div style="flex: 1; min-width: 0; margin-left: 12px;">
                    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 4px;">
                        <h4 style="font-size: 13px; font-weight: 800; color: var(--text-dark); margin: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: flex; align-items: center; gap: 2px;">
                            Electricity Payment
                        </h4>
                        <div style="font-size: 13px; font-weight: 800; color: var(--text-dark);">₹<?php echo number_format($amount); ?></div>
                    </div>
                    <div style="display: flex; align-items: center; justify-content: space-between;">
                        <p style="font-size: 11px; color: var(--text-gray); margin: 0; display: flex; align-items: center; gap: 2px;">
                            <?php echo date('M Y', strtotime($t['month'] . '-01')); ?> • Units: <?php echo htmlspecialchars($t['units_consumed']); ?>
                        </p>
                        <?php if ($t['status'] === 'Partial'): ?>
                            <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                                <button onclick="openPaymentModal(<?php echo max(0, min((float)$displayAmount, (float)$total_due)); ?>, 'Electricity Bill', 'electricity', <?php echo $t['id']; ?>, '<?php echo addslashes(date('F Y', strtotime($t['month'].'-01'))); ?>')" style="background: white; border: 1px solid rgba(255, 75, 107, 0.3); color: #FF4B6B; border-radius: 12px; padding: 4px 10px; font-size: 10px; font-weight: 700; display: inline-flex; align-items: center; gap: 2px; cursor: pointer;">
                                    <i class='bx bx-revision'></i> Pay Now
                                </button>
                                <a href="payment-history.php?month=<?php echo urlencode(date('F Y', strtotime($t['month'].'-01'))); ?>" style="background: white; border: 1px solid rgba(98, 75, 255, 0.3); color: #624BFF; border-radius: 12px; padding: 4px 10px; font-size: 10px; font-weight: 700; display: inline-flex; align-items: center; gap: 2px; cursor: pointer; text-decoration: none;">
                                    <i class='bx bx-history'></i> History
                                </a>
                            </div>
                        <?php elseif ($isPending): ?>
                            <button onclick="openPaymentModal(<?php echo max(0, min((float)$displayAmount, (float)$total_due)); ?>, 'Electricity Bill', 'electricity', <?php echo $t['id']; ?>, '<?php echo addslashes(date('F Y', strtotime($t['month'].'-01'))); ?>')" style="background: white; border: 1px solid rgba(255, 75, 107, 0.3); color: #FF4B6B; border-radius: 12px; padding: 4px 10px; font-size: 10px; font-weight: 700; display: inline-flex; align-items: center; gap: 2px; cursor: pointer;">
                                <i class='bx bx-revision'></i> Pay Now
                            </button>
                        <?php else: ?>
                            <div style="display: flex; align-items: center; gap: 2px;">
                                <span style="font-size: 10px; color: var(--text-gray);"><?php echo date('d M Y', strtotime($t['month']. '-03')); ?></span>
                                <?php if(!empty($t['id'])): ?>
                                    <a href="receipt.php?month=<?php echo urlencode(date('F Y', strtotime($t['month'].'-01'))); ?>" style="text-decoration: none; background: rgba(98, 75, 255, 0.05); border: 1px solid rgba(98, 75, 255, 0.2); border-radius: 8px; padding: 6px 10px; display: inline-flex; align-items: center; justify-content: center; color: #624BFF; cursor: pointer;"><i class='bx bx-download' style="font-size: 16px;"></i></a>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>
        <?php endforeach; ?>
    </div>

    <!-- Pagination Controls -->
    <div id="mPaymentsPagination" style="display: flex; justify-content: center; align-items: center; padding: 0 0 24px 0; gap: 24px;">
        <button id="mPaymentsPrev" style="background: var(--white); border: 1px solid var(--border); border-radius: 12px; width: 40px; height: 40px; display: flex; align-items: center; justify-content: center; cursor: pointer; color: var(--text-dark); box-shadow: 0 2px 8px rgba(0,0,0,0.02);"><i class='bx bx-chevron-left' style="font-size: 20px;"></i></button>
        <span id="mPaymentsPageNum" style="font-size: 16px; font-weight: 800; color: #624BFF;">1</span>
        <button id="mPaymentsNext" style="background: var(--white); border: 1px solid var(--border); border-radius: 12px; width: 40px; height: 40px; display: flex; align-items: center; justify-content: center; cursor: pointer; color: var(--text-dark); box-shadow: 0 2px 8px rgba(0,0,0,0.02);"><i class='bx bx-chevron-right' style="font-size: 20px;"></i></button>
    </div>

    <script>
    (function() {
        const mobileWrapper = document.querySelector('.mobile-view-wrapper');
        if (!mobileWrapper) return;
        
        const tabs = mobileWrapper.querySelectorAll('.m-ptab');
        const select = mobileWrapper.querySelector('select');
        const items = Array.from(mobileWrapper.querySelectorAll('.m-pay-card-item'));
        
        const prevBtn = mobileWrapper.querySelector('#mPaymentsPrev');
        const nextBtn = mobileWrapper.querySelector('#mPaymentsNext');
        const pageNum = mobileWrapper.querySelector('#mPaymentsPageNum');
        
        let currentType = 'all';
        let currentYear = 'all';
        let currentPage = 1;
        const itemsPerPage = 6;
        
        function applyFiltersAndPagination() {
            const visibleItems = items.filter(it => {
                const type = it.getAttribute('data-type');
                const year = it.getAttribute('data-year');
                
                let typeMatch = false;
                if (currentType === 'all') {
                    typeMatch = (type === 'all-aggregate');
                } else {
                    typeMatch = (type === currentType);
                }
                
                const yearMatch = (currentYear === 'all' || year === currentYear || currentYear.includes('all') || currentYear.includes('All'));
                return typeMatch && yearMatch;
            });
            
            const totalPages = Math.ceil(visibleItems.length / itemsPerPage);
            if (currentPage > totalPages && totalPages > 0) currentPage = totalPages;
            if (currentPage === 0 && totalPages > 0) currentPage = 1;
            
            items.forEach(it => it.style.display = 'none');
            
            const start = (currentPage - 1) * itemsPerPage;
            const pageItems = visibleItems.slice(start, start + itemsPerPage);
            
            pageItems.forEach((it, idx) => {
                it.style.display = 'flex';
                if (idx === pageItems.length - 1) {
                    it.style.borderBottom = 'none';
                } else {
                    it.style.borderBottom = '1px solid var(--border)';
                }
            });
            
            if (pageNum) pageNum.textContent = currentPage;
            if (prevBtn) {
                prevBtn.style.opacity = currentPage <= 1 ? '0.4' : '1';
                prevBtn.style.pointerEvents = currentPage <= 1 ? 'none' : 'auto';
            }
            if (nextBtn) {
                nextBtn.style.opacity = currentPage >= totalPages || totalPages === 0 ? '0.4' : '1';
                nextBtn.style.pointerEvents = currentPage >= totalPages || totalPages === 0 ? 'none' : 'auto';
            }
            
            const paginationContainer = mobileWrapper.querySelector('#mPaymentsPagination');
            if (paginationContainer) {
                paginationContainer.style.display = totalPages <= 1 ? 'none' : 'flex';
            }
        }
        
        tabs.forEach(btn => {
            btn.removeAttribute('onclick');
            btn.addEventListener('click', (e) => {
                tabs.forEach(b => b.classList.remove('active'));
                e.currentTarget.classList.add('active');
                
                const text = e.currentTarget.textContent.trim().toLowerCase();
                if(text.includes('all')) currentType = 'all';
                else if(text.includes('rent')) currentType = 'rent';
                else if(text.includes('electric')) currentType = 'electricity';
                else currentType = 'other';
                
                currentPage = 1;
                applyFiltersAndPagination();
            });
        });
        
        if (select) {
            select.removeAttribute('onchange');
            select.addEventListener('change', (e) => {
                currentYear = e.target.value;
                currentPage = 1;
                applyFiltersAndPagination();
            });
        }
        
        if (prevBtn) {
            prevBtn.addEventListener('click', () => {
                if (currentPage > 1) {
                    currentPage--;
                    applyFiltersAndPagination();
                }
            });
        }
        
        if (nextBtn) {
            nextBtn.addEventListener('click', () => {
                const visibleItems = items.filter(it => {
                    const type = it.getAttribute('data-type');
                    const year = it.getAttribute('data-year');
                    const typeMatch = (currentType === 'all' || type === currentType);
                    const yearMatch = (currentYear === 'all' || year === currentYear || currentYear.includes('all') || currentYear.includes('All'));
                    return typeMatch && yearMatch;
                });
                const totalPages = Math.ceil(visibleItems.length / itemsPerPage);
                if (currentPage < totalPages) {
                    currentPage++;
                    applyFiltersAndPagination();
                }
            });
        }
        
        applyFiltersAndPagination();
    })();
    </script>

    <!-- Notice & Pay All Button -->
    <?php if ($total_due > 0): ?>
    <div class="pending-payment-notice">
        <div class="pending-payment-text">
            <i class='bx bx-info-circle'></i>
            <div>
                <strong>Note:</strong> Please clear your pending payments before the due date to avoid service interruptions.
            </div>
        </div>
        <button onclick="openPaymentModal(<?php echo $total_due; ?>, 'Total Outstanding Balance', 'total')" style="width: 100%; background: #624BFF; color: white; border: none; border-radius: 10px; padding: 12px; font-size: 13px; font-weight: 600; display: flex; align-items: center; justify-content: center; gap: 2px; cursor: pointer;">
            <i class='bx bx-credit-card-alt'></i> Pay Pending Amount
        </button>
    </div>
    <?php endif; ?>

</div>

<?php include 'mobile_notifications.php'; ?>

<?php include_once __DIR__ . '/mobile_sidebar.php'; ?>
