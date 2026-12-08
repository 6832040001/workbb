<?php
// ตั้งค่า Timezone ฝั่ง PHP เป็นเวลาประเทศไทย (UTC+7)
date_default_timezone_set('Asia/Bangkok');

// db.php: ทำหน้าที่เชื่อมต่อ MySQL PDO และตั้งค่า Timezone ฝั่งฐานข้อมูล
$host     = "localhost";
$db_name  = "work_attendance";
$username = "root";
$password = "";
$charset  = "utf8mb4";

$dsn = "mysql:host=$host;dbname=$db_name;charset=$charset";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $username, $password, $options);
    // ตั้งค่า Timezone ของ MySQL Session เป็น UTC+7 (เวลาประเทศไทย)
    $pdo->exec("SET time_zone = '+07:00'");
} catch (\PDOException $e) {
    http_response_code(500);
    die("Database connection failed: " . $e->getMessage());
}
?>
