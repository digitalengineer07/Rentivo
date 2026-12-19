<?php
require_once __DIR__ . "/../../../db.php";
require_once __DIR__ . '/../../includes/api_auth.php';
$api_identity = api_require_auth($conn, 'admin');

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

try {
    $query = "
        SELECT 
            id, 
            username, 
            name, 
            room_no, 
            phone, 
            profile_pic, aadhaar_file, agreement_document, electricity_document, 
            agreement_expiry_date, 
            fixed_rent, 
            fixed_maintenance 
        FROM users 
        ORDER BY name ASC
    ";

    $result = mysqli_query($conn, $query);
    $residents = [];

    if ($result) {
        $today = new DateTime();
        while ($row = mysqli_fetch_assoc($result)) {
            // Calculate agreement status
            $status = 'Active';
            if (!empty($row['agreement_expiry_date'])) {
                try {
                    $expiry = new DateTime($row['agreement_expiry_date']);
                    $interval = $today->diff($expiry);
                    $days = (int)$interval->format('%R%a'); // e.g. -5, +30
                    
                    if ($days < 0) {
                        $status = 'Expired';
                    } elseif ($days <= 30) {
                        $status = 'Expiring Soon';
                    }
                } catch (Exception $e) {
                    $status = 'Active';
                }
            }

            $residents[] = [
                'id' => (int)$row['id'],
                'username' => $row['username'],
                'name' => $row['name'],
                'room_no' => $row['room_no'],
                'phone' => $row['phone'],
                'profile_pic' => SecureDocumentAccess::url($conn,(string)$row['profile_pic'],(int)$row['id'],'profiles'),
                'aadhaar_file' => SecureDocumentAccess::url($conn,(string)$row['aadhaar_file'],(int)$row['id'],'aadhaar'),
                'agreement_document' => SecureDocumentAccess::url($conn,(string)$row['agreement_document'],(int)$row['id'],'agreements'),
                'electricity_document' => SecureDocumentAccess::url($conn,(string)$row['electricity_document'],(int)$row['id'],'documents'),
                'agreement_expiry_date' => $row['agreement_expiry_date'],
                'fixed_rent' => (float)$row['fixed_rent'],
                'fixed_maintenance' => (float)$row['fixed_maintenance'],
                'status' => $status
            ];
        }
    }

    http_response_code(200);
    echo json_encode([
        "status" => "success",
        "data" => $residents
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["status" => "error", "message" => "Failed to fetch residents"]);
}
?>
