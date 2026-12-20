<?php
// Only read existing assignments. A profile view must never allocate a new code.
function profile_has_table(mysqli $conn, string $name): bool {
    $stmt = $conn->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
    $stmt->bind_param('s',$name);
    $stmt->execute();
    return $stmt->get_result()->num_rows > 0;
}

function admin_profile_data(mysqli $conn, int $id): array {
    static $profiles = [];
    if (isset($profiles[$id])) return $profiles[$id];
    $profile = [];
    if (profile_has_table($conn,'landlord_profiles')) {
        $profile = $conn->query("SELECT l.full_name,l.email,l.phone,l.birth_date,l.location,l.floors,
            l.resident_count,p.name AS property_name FROM landlord_profiles l
            LEFT JOIN properties p ON p.id=l.property_id WHERE l.admin_id=$id")->fetch_assoc() ?? [];
    }
    if (profile_has_table($conn,'landlord_codes')) {
        $profile['code'] = $conn->query("SELECT code FROM landlord_codes WHERE admin_id=$id")->fetch_assoc()['code'] ?? null;
    }
    return $profiles[$id] = $profile;
}

function resident_profile_connection(mysqli $conn, array $user): array {
    $id = (int)$user['id'];
    $unit = (int)($user['unit_id'] ?? 0);
    $property = '';
    if ($unit && profile_has_table($conn,'property_units')) {
        $property = $conn->query("SELECT p.name FROM property_units u JOIN properties p ON p.id=u.property_id WHERE u.id=$unit")->fetch_assoc()['name'] ?? '';
    }
    $owner = [];
    if (profile_has_table($conn,'landlord_codes')) {
        $issuer = 0;
        if (profile_has_table($conn,'resident_enrollment')) {
            $issuer = (int)($conn->query("SELECT issued_by FROM resident_enrollment WHERE resident_id=$id AND claimed_at IS NOT NULL")->fetch_assoc()['issued_by'] ?? 0);
        }
        $rows = $conn->query('SELECT admin_id,code FROM landlord_codes'.($issuer ? " WHERE admin_id=$issuer" : '').' LIMIT 2');
        if ($rows->num_rows === 1) {
            $owner = $rows->fetch_assoc();
            if (profile_has_table($conn,'landlord_profiles')) {
                $admin = (int)$owner['admin_id'];
                $owner += $conn->query("SELECT l.full_name,p.name AS property_name FROM landlord_profiles l
                    LEFT JOIN properties p ON p.id=l.property_id WHERE l.admin_id=$admin")->fetch_assoc() ?? [];
            }
        }
    }
    return ['Landlord'=>$owner['full_name'] ?? 'Not recorded', 'Landlord code'=>$owner['code'] ?? 'Not assigned',
        'Property'=>$property ?: ($owner['property_name'] ?? HOUSE_NAME)];
}
