<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");
header("Content-Type: application/json; charset=UTF-8");

$host     = "localhost";
$db_name  = "work_attendance";
$username = "root";       // ปรับเป็น Username ของ MySQL (ค่าเริ่มต้น XAMPP คือ root)
$password = "";           // ปรับเป็น Password ของ MySQL (ค่าเริ่มต้น XAMPP คือค่าว่าง)
$charset  = "utf8mb4";

$dsn = "mysql:host=$host;dbname=$db_name;charset=$charset";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $username, $password, $options);
} catch (\PDOException $e) {
    http_response_code(500);
    echo json_encode([
        "status" => "error", 
        "message" => "ไม่สามารถเชื่อมต่อฐานข้อมูลได้: " . $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
?>