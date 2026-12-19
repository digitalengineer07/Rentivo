<?php
declare(strict_types=1);
require_once __DIR__ . '/database_connection.php';
require_once __DIR__ . '/accounting_store.php';

final class SecureCommunicationService {
    public static function assertWorkspace(string $sessionWorkspace): string {
        $workspace = TenantConnectionManager::workspaceSlug();
        if ($workspace === '' || !hash_equals($workspace, $sessionWorkspace)) {
            throw new DomainException('Sign in to this workspace.', 403);
        }
        return $workspace;
    }

    private static function activeRenter(mysqli $conn, int $id, bool $lock): void {
        $sql = "SELECT id FROM users WHERE id=$id AND status='active'" . ($lock ? ' FOR UPDATE' : '');
        if (!accounting_query($conn, $sql)->fetch_row()) throw new DomainException('Resident not found.', 404);
    }

    private static function insert(mysqli $conn, string $workspace, int $admin, int $renter, string $role, string $body): int {
        $body = trim($body);
        if ($body === '' || strlen($body) > 8000 || !preg_match('//u', $body)) {
            throw new DomainException('Enter a UTF-8 message of up to 8000 bytes.', 400);
        }
        $stmt = $conn->prepare('INSERT INTO workspace_messages(workspace_slug,admin_id,renter_id,sender_role,message_body)
            VALUES (?,?,?,?,?)');
        $stmt->bind_param('siiss', $workspace, $admin, $renter, $role, $body);
        if (!$stmt->execute()) throw new RuntimeException('Message insert failed.');
        return (int)$stmt->insert_id;
    }

    public static function sendAdminMessage(mysqli $conn, string $sessionWorkspace, int $authAdminId, int $targetRenterId, string $messageBody): int {
        $workspace = self::assertWorkspace($sessionWorkspace);
        return accounting_atomic($conn, static function () use ($conn, $workspace, $authAdminId, $targetRenterId, $messageBody) {
            self::activeRenter($conn, $targetRenterId, true);
            if (!accounting_query($conn, "SELECT id FROM admin WHERE id=$authAdminId")->fetch_row()) {
                throw new DomainException('Admin access required.', 403);
            }
            return self::insert($conn, $workspace, $authAdminId, $targetRenterId, 'admin', $messageBody);
        });
    }

    public static function sendRenterReply(mysqli $conn, string $sessionWorkspace, int $authRenterId, string $messageBody): int {
        $workspace = self::assertWorkspace($sessionWorkspace);
        return accounting_atomic($conn, static function () use ($conn, $workspace, $authRenterId, $messageBody) {
            self::activeRenter($conn, $authRenterId, true);
            // Prefer the admin who wrote last, then the issuing landlord, then the sole admin in a legacy workspace.
            $stmt = $conn->prepare("SELECT a.id FROM workspace_messages m JOIN admin a ON a.id=m.admin_id
                WHERE m.workspace_slug=? AND m.renter_id=? AND m.sender_role='admin' ORDER BY m.id DESC LIMIT 1");
            $stmt->bind_param('si', $workspace, $authRenterId);
            if (!$stmt->execute()) throw new RuntimeException('Cannot resolve thread recipient.');
            $admin = $stmt->get_result()->fetch_row()[0] ?? null;
            if (!$admin) {
                $admin = accounting_query($conn, 'SELECT MIN(id) FROM admin HAVING COUNT(*)=1')->fetch_row()[0] ?? null;
            }
            if (!$admin && accounting_query($conn, "SELECT 1 FROM information_schema.TABLES
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='resident_enrollment'")->num_rows) {
                $admin = accounting_query($conn, "SELECT a.id FROM resident_enrollment e JOIN admin a ON a.id=e.issued_by
                    WHERE e.resident_id=$authRenterId")->fetch_row()[0] ?? null;
            }
            if (!$admin) throw new DomainException('A workspace admin must start this conversation.', 409);
            return self::insert($conn, $workspace, (int)$admin, $authRenterId, 'renter', $messageBody);
        });
    }

    public static function getThread(mysqli $conn, string $sessionWorkspace, int $scopedRenterId): array {
        $workspace = self::assertWorkspace($sessionWorkspace);
        self::activeRenter($conn, $scopedRenterId, false);
        $stmt = $conn->prepare('SELECT id,admin_id,renter_id,sender_role,message_body,created_at,read_at
            FROM workspace_messages WHERE workspace_slug=? AND renter_id=? ORDER BY created_at,id');
        $stmt->bind_param('si', $workspace, $scopedRenterId);
        if (!$stmt->execute()) throw new RuntimeException('Cannot read messages.');
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    }
}
