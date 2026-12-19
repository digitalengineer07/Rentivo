<?php
const RMS_SHARED_REPORT_SECTIONS = ['summary','timeseries','aging','delinquent','anomalies','usage_bar','revenue_split'];
function rms_report_share($conn, $token): ?array {
    if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/D', $token)) return null;
    $stmt = $conn->prepare('SELECT created_by,expires_at,report_type,billing_period FROM shared_reports
        WHERE token=? AND revoked_at IS NULL AND expires_at>NOW()');
    if (!$stmt) return null;
    $stmt->bind_param('s',$token);
    if (!$stmt->execute()) return null;
    $row = $stmt->get_result()->fetch_assoc();
    return $row && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $row['billing_period'] ?? '')
        && in_array($row['report_type'], array_merge(['monthly_dashboard'], RMS_SHARED_REPORT_SECTIONS), true) ? $row : null;
}
