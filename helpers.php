<?php
date_default_timezone_set('Asia/Bangkok');

const DEFAULT_ROLES = [
    'ผู้อำนวยการ' => ['check_in_time' => '08:00:00', 'check_out_time' => '16:30:00'],
    'ครู'         => ['check_in_time' => '08:00:00', 'check_out_time' => '16:30:00'],
    'ผู้จัดการ'    => ['check_in_time' => '08:00:00', 'check_out_time' => '16:30:00'],
    'นักการภารโรง' => ['check_in_time' => '07:30:00', 'check_out_time' => '16:30:00'],
    'เด็กฝึกงาน'   => ['check_in_time' => '08:30:00', 'check_out_time' => '16:30:00'],
];

const LEAVE_TYPES = [
    'ลาป่วย',
    'ลากิจ',
    'ลาพักร้อน',
    'ลาอื่นๆ',
];

/**
 * ตรวจสอบและอัปเดตโครงสร้างฐานข้อมูลให้รองรับยศและเวลาเข้า-ออกงานโดยอัตโนมัติ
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
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $stmtSeed = $pdo->prepare("
        INSERT IGNORE INTO `role_schedules` (`role_name`, `check_in_time`, `check_out_time`)
        VALUES (:role_name, :check_in_time, :check_out_time)
    ");
    foreach (DEFAULT_ROLES as $roleName => $times) {
        $stmtSeed->execute([
            ':role_name'      => $roleName,
            ':check_in_time'  => $times['check_in_time'],
            ':check_out_time' => $times['check_out_time'],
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
}

/**
 * ดึงตารางเวลาเข้า-ออกของแต่ละยศ (เรียงตามลำดับยศหลัก)
 */
function getRoleSchedules(PDO $pdo): array {
    $rows = $pdo->query("SELECT * FROM `role_schedules`")->fetchAll();
    $map = [];
    foreach ($rows as $row) {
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

function getRoleBadgeHtml(?string $role): string {
    $role = trim((string)$role);
    if ($role === '') {
        return '<span class="badge bg-light text-dark border">ไม่ระบุยศ</span>';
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
 * ตรวจสอบสถานะการเข้างานเทียบกับเวลากำหนดของยศ (ใช้ Timezone Asia/Bangkok เสมอ)
 * return ['is_late' => bool, 'late_minutes' => int, 'label' => string]
 */
function evaluateCheckInStatus(?string $checkInDatetime, ?string $scheduledCheckInTime): array {
    $normSched = normalizeTimeString($scheduledCheckInTime);
    if (!$checkInDatetime || !$normSched) {
        return ['is_late' => false, 'late_minutes' => 0, 'label' => '-'];
    }
    try {
        $tz = new DateTimeZone('Asia/Bangkok');
        $actualDt = new DateTimeImmutable(trim($checkInDatetime), $tz);
        $schedDt  = new DateTimeImmutable($actualDt->format('Y-m-d') . ' ' . $normSched, $tz);
    } catch (Exception $e) {
        return ['is_late' => false, 'late_minutes' => 0, 'label' => '-'];
    }

    $diffSec = $actualDt->getTimestamp() - $schedDt->getTimestamp();
    if ($diffSec >= 60) {
        $lateMin = (int)floor($diffSec / 60);
        return [
            'is_late'      => true,
            'late_minutes' => $lateMin,
            'label'        => 'สาย ' . formatMinutesThai($lateMin),
        ];
    }
    return [
        'is_late'      => false,
        'late_minutes' => 0,
        'label'        => 'ตรงเวลา',
    ];
}

/**
 * ตรวจสอบสถานะการออกงานเทียบกับเวลากำหนดของยศ (ใช้ Timezone Asia/Bangkok เสมอ)
 * return ['is_early' => bool, 'early_minutes' => int, 'label' => string]
 */
function evaluateCheckOutStatus(?string $checkOutDatetime, ?string $scheduledCheckOutTime): array {
    if (!$checkOutDatetime) {
        return ['is_early' => false, 'early_minutes' => 0, 'label' => 'ยังไม่ลงเวลาออก'];
    }
    $normSched = normalizeTimeString($scheduledCheckOutTime);
    if (!$normSched) {
        return ['is_early' => false, 'early_minutes' => 0, 'label' => 'ออกงานแล้ว'];
    }
    try {
        $tz = new DateTimeZone('Asia/Bangkok');
        $actualDt = new DateTimeImmutable(trim($checkOutDatetime), $tz);
        $schedDt  = new DateTimeImmutable($actualDt->format('Y-m-d') . ' ' . $normSched, $tz);
    } catch (Exception $e) {
        return ['is_early' => false, 'early_minutes' => 0, 'label' => 'ออกงานแล้ว'];
    }

    $diffSec = $schedDt->getTimestamp() - $actualDt->getTimestamp();
    if ($diffSec >= 60) {
        $earlyMin = (int)floor($diffSec / 60);
        return [
            'is_early'      => true,
            'early_minutes' => $earlyMin,
            'label'         => 'ออกก่อน ' . formatMinutesThai($earlyMin),
        ];
    }
    return [
        'is_early'      => false,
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

function renderAdminNavbar(string $activePage): void {
    $isAdmin   = ($activePage === 'admin');
    $isLeaves  = ($activePage === 'leaves');
    $isSummary = ($activePage === 'summary');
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
                            🕒 เวลาไทย: <?= date('d/m/Y H:i') ?> น.
                        </span>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link text-nowrap <?= $isAdmin ? 'active fw-bold bg-white text-primary rounded px-3' : 'text-white px-3' ?>" href="admin.php">
                            ⚙️ จัดการผู้ใช้ &amp; เวลางาน
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link text-nowrap <?= $isLeaves ? 'active fw-bold bg-white text-primary rounded px-3' : 'text-white px-3' ?>" href="leaves.php">
                            📝 บันทึกการลา
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link text-nowrap <?= $isSummary ? 'active fw-bold bg-white text-primary rounded px-3' : 'text-white px-3' ?>" href="summary.php">
                            📊 สรุปเข้า-ลา-มาสาย
                        </a>
                    </li>
                </ul>
            </div>
        </div>
    </nav>
    <?php
}
