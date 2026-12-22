<?php
final class TenantConnectionManager {
    private static string $standaloneScope = '';

    public static function workspaceSlug(): string {
        $configured = getenv('RMS_WORKSPACE');
        return $configured === false ? self::$standaloneScope : $configured;
    }

    public static function workspacePrefix(): string {
        $workspace = getenv('RMS_WORKSPACE');
        $database = getenv('RMS_DB_NAME');
        return $workspace && $database ? substr(hash('sha256', $workspace . ':' . $database), 0, 24) . '.' : '';
    }

    public static function connect() {
        $workspace = getenv('RMS_WORKSPACE');
        if ($workspace !== false) {
            // Each site deployment selects one workspace. Request data cannot select it.
            if (!preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D', $workspace)) {
                throw new RuntimeException('Invalid workspace configuration.');
            }
            $pendingSetup = defined('RENTIVO_HOSTED') && !getenv('RMS_UPI_PAYEE') && defined('RENTIVO_OWNER_SETUP');
            if ((!$pendingSetup && !preg_match('/^[A-Za-z0-9._-]+@[A-Za-z0-9._-]+$/D', (string)(getenv('RMS_UPI_PAYEE') ?: getenv('RMS_UPI_ID')))) ||
                strlen((string)getenv('RMS_PAYMENT_SECRET')) < 32) {
                throw new RuntimeException('Workspace payment configuration is incomplete.');
            }
            foreach (['RMS_DB_HOST', 'RMS_DB_NAME', 'RMS_DB_USER', 'RMS_DB_PASSWORD'] as $setting) {
                $value = getenv($setting);
                if ($value === false || $value === '') {
                    throw new RuntimeException('Workspace database configuration is incomplete.');
                }
            }
        }
        if (file_exists(__DIR__ . '/../../db_credentials.php')) require __DIR__ . '/../../db_credentials.php';
        // Deployment choice comes from configuration, never a client-controlled Host header.
        $production = getenv('RMS_ENV') === 'production';
        $host = getenv('RMS_DB_HOST') ?: ($production ? ($DB_PROD_HOST ?? '') : ($DB_LOCAL_HOST ?? '127.0.0.1'));
        $user = getenv('RMS_DB_USER') ?: ($production ? ($DB_PROD_USER ?? '') : ($DB_LOCAL_USER ?? 'root'));
        $password = getenv('RMS_DB_PASSWORD');
        if ($password === false) $password = $production ? ($DB_PROD_PASS ?? '') : ($DB_LOCAL_PASS ?? '');
        $database = getenv('RMS_DB_NAME') ?: ($production ? ($DB_PROD_NAME ?? '') : ($DB_LOCAL_NAME ?? 'renter_system'));
        $port = (int)(getenv('RMS_DB_PORT') ?: 3306);
        if (!$host || !$user || !$database) throw new RuntimeException('Database configuration missing.');
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        if (getenv('RMS_DB_MODE') === 'shared' || strcasecmp($database, 'rentivo') === 0) {
            if ($production) {
                $tenantId = getenv('RMS_TENANT_ID');
                if (getenv('RMS_DB_MODE') !== 'shared' || !$workspace ||
                    !preg_match('/^[1-9][0-9]{0,8}$/D', (string)$tenantId) ||
                    strcasecmp($user,'root') === 0) {
                    throw new RuntimeException('Incomplete shared workspace configuration.');
                }
            } elseif ($host !== '127.0.0.1' || !preg_match('/^dev-([1-9][0-9]*)$/D', (string)$workspace, $slot)) {
                throw new RuntimeException('Rentivo requires a local workspace.');
            } else {
                $tenantId = $slot[1];
            }
            require_once __DIR__ . '/LocalRentivoConnection.php';
            $conn = new LocalRentivoConnection($host, $user, $password, $database, $port, $tenantId);
        } else {
            $conn = mysqli_connect($host, $user, $password, $database, $port);
        }
        if ($workspace === false) {
            self::$standaloneScope = 'standalone-' . substr(hash('sha256', "$host:$port:$database"), 0, 40);
        }
        mysqli_set_charset($conn, 'utf8mb4');
        date_default_timezone_set('Asia/Kolkata');
        $conn->query("SET time_zone='+05:30'");
        // Existing presentation code handles optional legacy tables with false returns.
        mysqli_report(MYSQLI_REPORT_OFF);
        return $conn;
    }
}

function rms_database_connection() {
    return TenantConnectionManager::connect();
}
