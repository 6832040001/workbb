<?php
require_once 'db.php';

$method = $_SERVER['REQUEST_METHOD'];
$action = isset($_GET['action']) ? $_GET['action'] : '';

// อ่านข้อมูล JSON ที่ส่งมาจาก Android App (POST Request Body)
$input_data = json_decode(file_get_contents('php://input'), true);
if (!$action && isset($input_data['action'])) {
    $action = $input_data['action'];
}

switch ($action) {
    case 'save_record':
        handleSaveRecord($pdo, $input_data);
        break;

    case 'get_history':
        handleGetHistory($pdo);
        break;

    default:
        http_response_code(400);
        echo json_encode([
            "status" => "error", 
            "message" => "Invalid action"
        ], JSON_UNESCAPED_UNICODE);
        break;
}

// ฟังก์ชันบันทึกเวลาเข้า-ออกงาน
function handleSaveRecord($pdo, $data) {
    if (!$data) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "No JSON data provided"], JSON_UNESCAPED_UNICODE);
        return;
    }

    $user_id         = isset($data['user_id']) ? $data['user_id'] : 'EMP001';
    $type            = isset($data['type']) ? $data['type'] : '';
    $latitude        = isset($data['latitude']) ? floatval($data['latitude']) : 0.0;
    $longitude       = isset($data['longitude']) ? floatval($data['longitude']) : 0.0;
    $distance_meters = isset($data['distance_meters']) ? floatval($data['distance_meters']) : 0.0;

    if (!in_array($type, ['CHECK_IN', 'CHECK_OUT'])) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Type ต้องเป็น CHECK_IN หรือ CHECK_OUT เท่านั้น"], JSON_UNESCAPED_UNICODE);
        return;
    }

    try {
        $stmt = $pdo->prepare("
            INSERT INTO attendance_logs (user_id, type, latitude, longitude, distance_meters) 
            VALUES (:user_id, :type, :latitude, :longitude, :distance_meters)
        ");
        
        $stmt->execute([
            ':user_id'         => $user_id,
            ':type'            => $type,
            ':latitude'        => $latitude,
            ':longitude'       => $longitude,
            ':distance_meters' => $distance_meters
        ]);

        $last_id = $pdo->lastInsertId();

        // ดึงข้อมูลแถวล่าสุดที่เพิ่งสร้าง
        $stmt_fetch = $pdo->prepare("SELECT * FROM attendance_logs WHERE id = :id");
        $stmt_fetch->execute([':id' => $last_id]);
        $inserted_row = $stmt_fetch->fetch();

        echo json_encode([
            "status"  => "success",
            "message" => "บันทึกเวลาเรียบร้อยแล้ว",
            "data"    => $inserted_row
        ], JSON_UNESCAPED_UNICODE);

    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode([
            "status" => "error", 
            "message" => "เกิดข้อผิดพลาดในการบันทึกข้อมูล: " . $e->getMessage()
        ], JSON_UNESCAPED_UNICODE);
    }
}

// ฟังก์ชันดึงประวัติการลงเวลา
function handleGetHistory($pdo) {
    $user_id = isset($_GET['user_id']) ? $_GET['user_id'] : 'EMP001';

    try {
        $stmt = $pdo->prepare("
            SELECT id, user_id, type, latitude, longitude, distance_meters, created_at 
            FROM attendance_logs 
            WHERE user_id = :user_id 
            ORDER BY created_at DESC 
            LIMIT 50
        ");
        $stmt->execute([':user_id' => $user_id]);
        $rows = $stmt->fetchAll();

        echo json_encode([
            "status" => "success",
            "data"   => $rows
        ], JSON_UNESCAPED_UNICODE);

    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode([
            "status" => "error", 
            "message" => "ไม่สามารถดึงข้อมูลได้: " . $e->getMessage()
        ], JSON_UNESCAPED_UNICODE);
    }
}
?>