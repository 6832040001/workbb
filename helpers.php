<?php
date_default_timezone_set('Asia/Bangkok');

const DEFAULT_ROLES = [
    'ผู้อำนวยการ' => ['check_in_time' => '08:00:00', 'check_out_time' => '16:30:00', 'work_days' => '1,2,3,4,5'],
    'ครู'         => ['check_in_time' => '08:00:00', 'check_out_time' => '16:30:00', 'work_days' => '1,2,3,4,5'],
    'ผู้จัดการ'    => ['check_in_time' => '08:00:00', 'check_out_time' => '16:30:00', 'work_days' => '1,2,3,4,5'],
    'นักการภารโรง' => ['check_in_time' => '07:30:00', 'check_out_time' => '16:30:00', 'work_days' => '1,2,3,4,5'],
    'เด็กฝึกงาน'   => ['check_in_time' => '08:30:00', 'check_out_time' => '16:30:00', 'work_days' => '1,2,3,4,5'],
];

const WEEKDAY_LABELS = [
    1 => 'จ.',
    2 => 'อ.',
    3 => 'พ.',
    4 => 'พฤ.',
    5 => 'ศ.',
    6 => 'ส.',
    7 => 'อา.',
];

const LEAVE_TYPES = [
    'ลาป่วย',
    'ลากิจ',
    'ลาพักร้อน',
    'ลาอื่นๆ',
];

/**
 * ตรวจสอบและอัปเดตโครงสร้างฐานข้อมูลให้รองรับ Profile, วันทำงาน, การลา และ Admin Login โดยอัตโนมัติ
 */
function ensureRoleSchema(PDO $pdo): void {
    // บังคับ Timezone ฝั่ง Database Session เป็น UTC+7 เสมอ (รองรับกรณีไฟล์ db.php บนโฮสต์ตั้งค่าแยก)
    $pdo->exec("SET time_zone = '+07:00'");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `role_schedules` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `role_name` VARCHAR(50) NOT NULL UNIQUE,
            `check_in_time` TIME NOT NULL DEFAULT '08:00:00',
            `check_out_time` TIME NOT NULL DEFAULT '16:30:00',
            `work_days` VARCHAR(30) NOT NULL DEFAULT '1,2,3,4,5',
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $colWorkDays = $pdo->query("SHOW COLUMNS FROM `role_schedules` LIKE 'work_days'")->fetch();
    if (!$colWorkDays) {
        $pdo->exec("ALTER TABLE `role_schedules` ADD COLUMN `work_days` VARCHAR(30) NOT NULL DEFAULT '1,2,3,4,5' AFTER `check_out_time`");
    }

    $stmtSeed = $pdo->prepare("
        INSERT IGNORE INTO `role_schedules` (`role_name`, `check_in_time`, `check_out_time`, `work_days`)
        VALUES (:role_name, :check_in_time, :check_out_time, :work_days)
    ");
    foreach (DEFAULT_ROLES as $roleName => $times) {
        $stmtSeed->execute([
            ':role_name'      => $roleName,
            ':check_in_time'  => $times['check_in_time'],
            ':check_out_time' => $times['check_out_time'],
            ':work_days'      => $times['work_days'],
        ]);
    }

    $colUsers = $pdo->query("SHOW COLUMNS FROM `users_devices` LIKE 'role'")->fetch();
    if (!$colUsers) {
        $pdo->exec("ALTER TABLE `users_devices` ADD COLUMN `role` VARCHAR(50) NOT NULL DEFAULT 'ครู' AFTER `user_name`");
    }

    $colLogs = $pdo->query("SHOW COLUMNS FROM `attendance_logs` LIKE 'role'")->fetch();
    if (!$colLogs) {
        $pdo->exec("ALTER TABLE `attendance_logs` ADD COLUMN `role` VARCHAR(50) DEFAULT '' AFTER `user_name`");
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `leave_records` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` VARCHAR(50) NOT NULL,
            `user_name` VARCHAR(100) NOT NULL,
            `role` VARCHAR(50) DEFAULT '',
            `leave_type` ENUM('ลาป่วย', 'ลากิจ', 'ลาพักร้อน', 'ลาอื่นๆ') NOT NULL,
            `start_date` DATE NOT NULL,
            `end_date` DATE NOT NULL,
            `total_days` DECIMAL(4,1) NOT NULL DEFAULT 1.0,
            `reason` TEXT,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_leave_user_id` (`user_id`),
            INDEX `idx_leave_dates` (`start_date`, `end_date`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `admin_users` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `username` VARCHAR(50) NOT NULL UNIQUE,
            `password_hash` VARCHAR(255) NOT NULL,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // สร้างบัญชีผู้ดูแลระบบเริ่มต้น: Admin / 1234 (หากยังไม่มีบัญชีในระบบ)
    $adminCount = (int)$pdo->query("SELECT COUNT(*) FROM `admin_users`")->fetchColumn();
    if ($adminCount === 0) {
        $stmtAdmin = $pdo->prepare("
            INSERT IGNORE INTO `admin_users` (`username`, `password_hash`)
            VALUES (:username, :password_hash)
        ");
        $stmtAdmin->execute([
            ':username'      => 'Admin',
            ':password_hash' => password_hash('1234', PASSWORD_DEFAULT),
        ]);
    }
}

/**
 * บังคับให้ล็อกอินก่อนเข้าหน้า Admin ทุกหน้า
 */
function requireAdminAuth(PDO $pdo): void {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    ensureRoleSchema($pdo);
    if (empty($_SESSION['admin_logged_in'])) {
        $currentScript = basename($_SERVER['PHP_SELF'] ?? 'admin.php');
        $queryString   = $_SERVER['QUERY_STRING'] ?? '';
        $redirectTarget = $currentScript . ($queryString !== '' ? ('?' . $queryString) : '');
        header('Location: login.php?redirect=' . urlencode($redirectTarget));
        exit;
    }
}

/**
 * ดึงตารางวันและเวลาเข้า-ออกของแต่ละ Profile (เรียงตามลำดับหลัก)
 */
function getRoleSchedules(PDO $pdo): array {
    $rows = $pdo->query("SELECT * FROM `role_schedules`")->fetchAll();
    $map = [];
    foreach ($rows as $row) {
        if (!isset($row['work_days'])) {
            $row['work_days'] = '1,2,3,4,5';
        }
        $map[$row['role_name']] = $row;
    }

    $ordered = [];
    foreach (array_keys(DEFAULT_ROLES) as $roleName) {
        if (isset($map[$roleName])) {
            $ordered[$roleName] = $map[$roleName];
            unset($map[$roleName]);
        }
    }
    foreach ($map as $roleName => $row) {
        $ordered[$roleName] = $row;
    }
    return $ordered;
}

/**
 * แปลงสตริงวันทำงาน เช่น "1,2,3,4,5" เป็นอาร์เรย์ตัวเลข 1..7 ที่เรียงแล้ว
 */
function parseWorkDays(?string $workDaysCsv): array {
    $raw = trim((string)$workDaysCsv);
    if ($raw === '') {
        return [];
    }
    $days = [];
    foreach (explode(',', $raw) as $part) {
        $d = (int)trim($part);
        if ($d >= 1 && $d <= 7) {
            $days[$d] = $d;
        }
    }
    ksort($days);
    return array_values($days);
}

/**
 * แปลงอาร์เรย์วันทำงานจากฟอร์มเป็นสตริงมาตรฐานเก็บลงฐานข้อมูล
 */
function normalizeWorkDaysInput($inputDays): string {
    if (!is_array($inputDays)) {
        return '';
    }
    $days = [];
    foreach ($inputDays as $val) {
        $d = (int)$val;
        if ($d >= 1 && $d <= 7) {
            $days[$d] = $d;
        }
    }
    ksort($days);
    return implode(',', array_values($days));
}

/**
 * แสดงผลวันทำงานเป็นภาษาไทยกระชับ เช่น จ.-ศ. หรือ จ., พ., ศ.
 */
function formatWorkDaysThai(?string $workDaysCsv): string {
    $days = parseWorkDays($workDaysCsv);
    if (empty($days)) {
        return 'ไม่กำหนดวัน';
    }
    if ($days === [1, 2, 3, 4, 5, 6, 7]) {
        return 'ทุกวัน (จ.-อา.)';
    }
    // ตรวจสอบว่าเป็นช่วงวันติดกันตั้งแต่ 3 วันขึ้นไปหรือไม่
    $isContiguous = (count($days) >= 3);
    for ($i = 1; $i < count($days); $i++) {
        if ($days[$i] !== $days[$i - 1] + 1) {
            $isContiguous = false;
            break;
        }
    }
    if ($isContiguous) {
        $first = WEEKDAY_LABELS[$days[0]] ?? '';
        $last  = WEEKDAY_LABELS[$days[count($days) - 1]] ?? '';
        return "{$first}-{$last}";
    }
    $labels = array_map(fn($d) => WEEKDAY_LABELS[$d] ?? '', $days);
    return implode(', ', $labels);
}

/**
 * ตรวจสอบว่าวันที่ระบุเป็นวันทำงานของ Profile หรือไม่
 */
function isWorkDay(?string $dateOrDatetime, ?string $workDaysCsv): bool {
    if (!$dateOrDatetime) {
        return true;
    }
    $days = parseWorkDays($workDaysCsv);
    if (empty($days)) {
        return false;
    }
    try {
        $tz = new DateTimeZone('Asia/Bangkok');
        $dt = new DateTimeImmutable(trim($dateOrDatetime), $tz);
        $dow = (int)$dt->format('N'); // 1 (Mon) - 7 (Sun)
        return in_array($dow, $days, true);
    } catch (Exception $e) {
        return true;
    }
}

function getRoleBadgeHtml(?string $role): string {
    $role = trim((string)$role);
    if ($role === '') {
        return '<span class="badge bg-light text-dark border">ไม่ระบุ Profile</span>';
    }
    $styles = [
        'ผู้อำนวยการ' => 'background-color:#4f46e5;color:#fff;',
        'ผู้จัดการ'    => 'background-color:#0d6efd;color:#fff;',
        'ครู'         => 'background-color:#0d9488;color:#fff;',
        'นักการภารโรง' => 'background-color:#d97706;color:#fff;',
        'เด็กฝึกงาน'   => 'background-color:#64748b;color:#fff;',
    ];
    $style = $styles[$role] ?? 'background-color:#6c757d;color:#fff;';
    return '<span class="badge" style="' . $style . '">' . htmlspecialchars($role) . '</span>';
}

function formatTimeShort(?string $timeStr): string {
    if (!$timeStr) {
        return '-';
    }
    return substr($timeStr, 0, 5);
}

function formatMinutesThai(int $minutes): string {
    if ($minutes <= 0) {
        return '0 นาที';
    }
    $hours = intdiv($minutes, 60);
    $mins = $minutes % 60;
    if ($hours > 0 && $mins > 0) {
        return "{$hours} ชม. {$mins} นาที";
    }
    if ($hours > 0) {
        return "{$hours} ชม.";
    }
    return "{$mins} นาที";
}

/**
 * แปลงเวลาแบบ H:i หรือ H:i:s ให้เป็นมาตรฐาน HH:MM:SS
 */
function normalizeTimeString(?string $timeStr): ?string {
    $timeStr = trim((string)$timeStr);
    if (!preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $timeStr, $m)) {
        return null;
    }
    $h = (int)$m[1];
    $i = (int)$m[2];
    $s = isset($m[3]) ? (int)$m[3] : 0;
    if ($h < 0 || $h > 23 || $i < 0 || $i > 59 || $s < 0 || $s > 59) {
        return null;
    }
    return sprintf('%02d:%02d:%02d', $h, $i, $s);
}

/**
 * ตรวจสอบสถานะการเข้างานเทียบกับวันและเวลากำหนดของ Profile (ใช้ Timezone Asia/Bangkok เสมอ)
 * return ['is_late' => bool, 'is_off_day' => bool, 'late_minutes' => int, 'label' => string]
 */
function evaluateCheckInStatus(?string $checkInDatetime, ?string $scheduledCheckInTime, ?string $workDaysCsv = null): array {
    $normSched = normalizeTimeString($scheduledCheckInTime);
    if (!$checkInDatetime || !$normSched) {
        return ['is_late' => false, 'is_off_day' => false, 'late_minutes' => 0, 'label' => '-'];
    }
    if ($workDaysCsv !== null && !isWorkDay($checkInDatetime, $workDaysCsv)) {
        return ['is_late' => false, 'is_off_day' => true, 'late_minutes' => 0, 'label' => 'นอกวันทำงาน'];
    }
    try {
        $tz = new DateTimeZone('Asia/Bangkok');
        $actualDt = new DateTimeImmutable(trim($checkInDatetime), $tz);
        $schedDt  = new DateTimeImmutable($actualDt->format('Y-m-d') . ' ' . $normSched, $tz);
    } catch (Exception $e) {
        return ['is_late' => false, 'is_off_day' => false, 'late_minutes' => 0, 'label' => '-'];
    }

    $diffSec = $actualDt->getTimestamp() - $schedDt->getTimestamp();
    if ($diffSec >= 60) {
        $lateMin = (int)floor($diffSec / 60);
        return [
            'is_late'      => true,
            'is_off_day'   => false,
            'late_minutes' => $lateMin,
            'label'        => 'สาย ' . formatMinutesThai($lateMin),
        ];
    }
    return [
        'is_late'      => false,
        'is_off_day'   => false,
        'late_minutes' => 0,
        'label'        => 'ตรงเวลา',
    ];
}

/**
 * ตรวจสอบสถานะการออกงานเทียบกับวันและเวลากำหนดของ Profile (ใช้ Timezone Asia/Bangkok เสมอ)
 * return ['is_early' => bool, 'is_off_day' => bool, 'early_minutes' => int, 'label' => string]
 */
function evaluateCheckOutStatus(?string $checkOutDatetime, ?string $scheduledCheckOutTime, ?string $workDaysCsv = null): array {
    if (!$checkOutDatetime) {
        return ['is_early' => false, 'is_off_day' => false, 'early_minutes' => 0, 'label' => 'ยังไม่ลงเวลาออก'];
    }
    if ($workDaysCsv !== null && !isWorkDay($checkOutDatetime, $workDaysCsv)) {
        return ['is_early' => false, 'is_off_day' => true, 'early_minutes' => 0, 'label' => 'นอกวันทำงาน'];
    }
    $normSched = normalizeTimeString($scheduledCheckOutTime);
    if (!$normSched) {
        return ['is_early' => false, 'is_off_day' => false, 'early_minutes' => 0, 'label' => 'ออกงานแล้ว'];
    }
    try {
        $tz = new DateTimeZone('Asia/Bangkok');
        $actualDt = new DateTimeImmutable(trim($checkOutDatetime), $tz);
        $schedDt  = new DateTimeImmutable($actualDt->format('Y-m-d') . ' ' . $normSched, $tz);
    } catch (Exception $e) {
        return ['is_early' => false, 'is_off_day' => false, 'early_minutes' => 0, 'label' => 'ออกงานแล้ว'];
    }

    $diffSec = $schedDt->getTimestamp() - $actualDt->getTimestamp();
    if ($diffSec >= 60) {
        $earlyMin = (int)floor($diffSec / 60);
        return [
            'is_early'      => true,
            'is_off_day'    => false,
            'early_minutes' => $earlyMin,
            'label'         => 'ออกก่อน ' . formatMinutesThai($earlyMin),
        ];
    }
    return [
        'is_early'      => false,
        'is_off_day'    => false,
        'early_minutes' => 0,
        'label'         => 'ออกงานปกติ',
    ];
}

function getLeaveTypeBadgeHtml(?string $leaveType): string {
    $styles = [
        'ลาป่วย'   => 'bg-danger',
        'ลากิจ'    => 'bg-warning text-dark',
        'ลาพักร้อน' => 'bg-info text-dark',
        'ลาอื่นๆ'   => 'bg-secondary',
    ];
    $icons = [
        'ลาป่วย'   => '🤒 ',
        'ลากิจ'    => '📋 ',
        'ลาพักร้อน' => '🏖️ ',
        'ลาอื่นๆ'   => '📌 ',
    ];
    $cls = $styles[$leaveType] ?? 'bg-secondary';
    $icon = $icons[$leaveType] ?? '';
    return '<span class="badge ' . $cls . '">' . $icon . htmlspecialchars((string)$leaveType) . '</span>';
}

function formatLeaveDays($days): string {
    $val = (float)$days;
    return (fmod($val, 1.0) == 0.0) ? (string)(int)$val : number_format($val, 1);
}

function formatThaiMonth(string $ym): string {
    if (!preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)) {
        return $ym;
    }
    $months = [
        '01' => 'มกราคม', '02' => 'กุมภาพันธ์', '03' => 'มีนาคม',
        '04' => 'เมษายน', '05' => 'พฤษภาคม', '06' => 'มิถุนายน',
        '07' => 'กรกฎาคม', '08' => 'สิงหาคม', '09' => 'กันยายน',
        '10' => 'ตุลาคม', '11' => 'พฤศจิกายน', '12' => 'ธันวาคม',
    ];
    $beYear = (int)$m[1] + 543;
    return ($months[$m[2]] ?? $m[2]) . ' ' . $beYear;
}

function formatThaiDateShort(string $ymd): string {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m)) {
        return $ymd;
    }
    $months = [
        '01' => 'ม.ค.', '02' => 'ก.พ.', '03' => 'มี.ค.',
        '04' => 'เม.ย.', '05' => 'พ.ค.', '06' => 'มิ.ย.',
        '07' => 'ก.ค.', '08' => 'ส.ค.', '09' => 'ก.ย.',
        '10' => 'ต.ค.', '11' => 'พ.ย.', '12' => 'ธ.ค.',
    ];
    $beYear = (int)$m[1] + 543;
    return (int)$m[3] . ' ' . ($months[$m[2]] ?? $m[2]) . ' ' . $beYear;
}

/**
 * แสดงวันที่แบบไทยปี ค.ศ. ตามตัวอย่างรายงาน เช่น "30 พ.ย. 2026"
 */
function formatThaiDateCE(string $ymd): string {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m)) {
        return $ymd;
    }
    $months = [
        '01' => 'ม.ค.', '02' => 'ก.พ.', '03' => 'มี.ค.',
        '04' => 'เม.ย.', '05' => 'พ.ค.', '06' => 'มิ.ย.',
        '07' => 'ก.ค.', '08' => 'ส.ค.', '09' => 'ก.ย.',
        '10' => 'ต.ค.', '11' => 'พ.ย.', '12' => 'ธ.ค.',
    ];
    return (int)$m[3] . ' ' . ($months[$m[2]] ?? $m[2]) . ' ' . $m[1];
}

/**
 * หาวันจันทร์ (เริ่มต้นสัปดาห์) และวันอาทิตย์ (สิ้นสุดสัปดาห์) จากวันที่ YYYY-MM-DD
 * return ['key' => 'YYYY-MM-DD' (Monday), 'week_no' => int, 'monday' => 'YYYY-MM-DD', 'sunday' => 'YYYY-MM-DD', 'label' => string]
 */
function getThaiWeekInfo(string $ymd): array {
    $tz = new DateTimeZone('Asia/Bangkok');
    $dt = new DateTimeImmutable($ymd, $tz);
    $dow = (int)$dt->format('N'); // 1=Mon .. 7=Sun
    $monday = $dt->modify('-' . ($dow - 1) . ' days');
    $sunday = $monday->modify('+6 days');
    $monStr = $monday->format('Y-m-d');
    $sunStr = $sunday->format('Y-m-d');
    $weekNo = (int)$monday->format('W');
    return [
        'key'     => $monStr,
        'week_no' => $weekNo,
        'monday'  => $monStr,
        'sunday'  => $sunStr,
        'label'   => "สัปดาห์ที่ {$weekNo} (" . formatThaiDateShort($monStr) . ' – ' . formatThaiDateShort($sunStr) . ')',
    ];
}

function renderAdminNavbar(string $activePage): void {
    $isAdmin    = ($activePage === 'admin');
    $isLeaves   = ($activePage === 'leaves');
    $isSummary  = ($activePage === 'summary');
    $isPassword = ($activePage === 'password');
    $adminUser  = $_SESSION['admin_username'] ?? 'Admin';
    ?>
    <nav class="navbar navbar-expand-lg navbar-dark bg-primary shadow-sm mb-4 d-print-none">
        <div class="container">
            <a class="navbar-brand fw-bold text-nowrap" href="admin.php">🛠️ ระบบลงเวลาพนักงาน</a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="mainNav">
                <ul class="navbar-nav ms-auto align-items-lg-center gap-1">
                    <li class="nav-item me-lg-2">
                        <span class="badge bg-light text-dark fw-normal px-2 py-2 text-nowrap">
                            🕒 <?= date('d/m/Y H:i') ?> น.
                        </span>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link text-nowrap <?= $isAdmin ? 'active fw-bold bg-white text-primary rounded px-3' : 'text-white px-2' ?>" href="admin.php">
                            ⚙️ จัดการ Profile &amp; เวลางาน
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link text-nowrap <?= $isLeaves ? 'active fw-bold bg-white text-primary rounded px-3' : 'text-white px-2' ?>" href="leaves.php">
                            📝 บันทึกการลา
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link text-nowrap <?= $isSummary ? 'active fw-bold bg-white text-primary rounded px-3' : 'text-white px-2' ?>" href="summary.php">
                            📊 สรุปเข้า-ลา-มาสาย
                        </a>
                    </li>
                    <li class="nav-item dropdown ms-lg-1">
                        <a class="nav-link dropdown-toggle text-nowrap <?= $isPassword ? 'active fw-bold bg-white text-primary rounded px-3' : 'text-white bg-white bg-opacity-10 rounded px-2' ?>" href="#" role="button" data-bs-toggle="dropdown">
                            👤 <?= htmlspecialchars($adminUser) ?>
                        </a>
                        <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                            <li>
                                <a class="dropdown-item <?= $isPassword ? 'active' : '' ?>" href="change_password.php">
                                    🔑 เปลี่ยนรหัสผ่าน
                                </a>
                            </li>
                            <li><hr class="dropdown-divider"></li>
                            <li>
                                <a class="dropdown-item text-danger" href="logout.php">
                                    🚪 ออกจากระบบ
                                </a>
                            </li>
                        </ul>
                    </li>
                </ul>
            </div>
        </div>
    </nav>
    <?php
}
