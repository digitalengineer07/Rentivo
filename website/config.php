<?php
// config.php - Global configuration for the MalikSync

$dedicatedWorkspace = getenv('RMS_WORKSPACE') !== false;
define('HOUSE_NAME', getenv('RMS_PROPERTY_NAME') ?: ($dedicatedWorkspace ? 'Rental workspace' : 'Madhav Kunj'));
define('HOUSE_ADDRESS', getenv('RMS_PROPERTY_ADDRESS') ?: ($dedicatedWorkspace ? '' : 'Vastu Estate colony behind RPS residents school, Patna Bihar- 801503'));
define('OWNER_NAME', getenv('RMS_OWNER_NAME') ?: ($dedicatedWorkspace ? '' : 'Mr. Pramesh Kumar'));
define('CURRENCY', '₹');
if (file_exists(__DIR__ . '/db_credentials.php')) require_once __DIR__ . '/db_credentials.php';
define('PAYMENT_SECRET_KEY', getenv('RMS_PAYMENT_SECRET') ?: ($dedicatedWorkspace ? '' : ($RMS_PAYMENT_SECRET ?? '')));

define('RMS_UPI_PAYEE', getenv('RMS_UPI_PAYEE') ?: (getenv('RMS_UPI_ID') ?: ''));
define('SYSTEM_NAME', 'MalikSync');
define('SYSTEM_TAGLINE', 'Owners and Residents, Connected.');
define('DEFAULT_RATE', 8.00);

// Secret key for automated tasks (Cron Jobs)
define('CRON_KEY', getenv('RMS_CRON_KEY') ?: '');

/**
 * Format any number or amount into Indian Currency Format with proper comma grouping
 * e.g. 1000 => 1,000.00 | 100000 => 1,00,000.00 | 110318.5 => 1,10,318.50
 */
if (!function_exists('format_inr')) {
    function format_inr($amount, $decimals = 2) {
        if ($amount === null || $amount === '') return ($decimals > 0 ? '0.' . str_repeat('0', $decimals) : '0');
        $is_negative = false;
        $amount = (float)$amount;
        if ($amount < 0) {
            $is_negative = true;
            $amount = abs($amount);
        }
        $formatted = number_format($amount, $decimals, '.', '');
        $parts = explode('.', $formatted);
        $int_part = $parts[0];
        $dec_part = isset($parts[1]) && $decimals > 0 ? '.' . $parts[1] : '';
        if (strlen($int_part) > 3) {
            $last3 = substr($int_part, -3);
            $rest = substr($int_part, 0, -3);
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $int_part = $rest . ',' . $last3;
        }
        return ($is_negative ? '-' : '') . $int_part . $dec_part;
    }
}

function rms_app_url(string $path): ?string {
    $base = rtrim((string)getenv('RMS_APP_URL'), '/');
    $scheme = getenv('RMS_ENV') === 'production' ? 'https' : 'https?';
    return preg_match("~^$scheme://[A-Za-z0-9.-]+(?::[0-9]{1,5})?(?:/[A-Za-z0-9_-]+)*$~D", $base)
        ? $base . $path : null;
}
