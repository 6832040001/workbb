<?php
require_once 'db.php';
require_once 'helpers.php';

ensureRoleSchema($pdo);
$roleSchedules = getRoleSchedules($pdo);
$validRoles = array_keys($roleSchedules);

// รับค่าตัวกรองช่วงเวลา (รองรับทั้งเลือกช่วงเดือน "เดือนนี้ถึงเดือนนี้" และเลือกวันที่เฉพาะ)
$range        = trim($_GET['range'] ?? '');
$mode         = trim($_GET['mode'] ?? '');
$today        = date('Y-m-d');
$currentMonth = date('Y-m');
$monthStart   = date('Y-m-01');
$monthEnd     = date('Y-m-t');

$month_from = trim($_GET['month_from'] ?? '');
$month_to   = trim($_GET['month_to'] ?? '');
$isMonthRangeMode = false;

if ($range === 'today') {
    $date_from = $today;
    $date_to   = $today;
} elseif ($range === '7days') {
    $date_from = date('Y-m-d', strtotime('-6 days'));
    $date_to   = $today;
} elseif ($range === 'month') {
    $date_from  = $monthStart;
    $date_to    = $monthEnd;
    $month_from = $currentMonth;
    $month_to   = $currentMonth;
    $isMonthRangeMode = true;
} elseif ($range === '3months') {
    $month_from = date('Y-m', strtotime('first day of -2 months'));
    $month_to   = $currentMonth;
    $date_from  = $month_from . '-01';
    $date_to    = $monthEnd;
    $isMonthRangeMode = true;
} elseif ($range === '6months') {
    $month_from = date('Y-m', strtotime('first day of -5 months'));
    $month_to   = $currentMonth;
    $date_from  = $month_from . '-01';
    $date_to    = $monthEnd;
    $isMonthRangeMode = true;
} elseif ($range === 'year') {
    $month_from = date('Y') . '-01';
    $month_to   = date('Y') . '-12';
    $date_from  = $month_from . '-01';
    $date_to    = $month_to . '-31';
    $isMonthRangeMode = true;
} elseif ($range === 'all') {
    $date_from = '';
    $date_to   = '';
} elseif ($mode === 'month' && preg_match('/^\d{4}-\d{2}$/', $month_from) && preg_match('/^\d{4}-\d{2}$/', $month_to)) {
    if ($month_to < $month_from) {
        [$month_from, $month_to] = [$month_to, $month_from];
    }
    $date_from = $month_from . '-01';
    $date_to   = date('Y-m-t', strtotime($month_to . '-01'));
    $isMonthRangeMode = true;
} else {
    $date_from = isset($_GET['date_from']) ? trim($_GET['date_from']) : $monthStart;
    $date_to   = isset($_GET['date_to']) ? trim($_GET['date_to']) : $monthEnd;
    if (!isset($_GET['date_from']) && !isset($_GET['date_to'])) {
        $month_from = $currentMonth;
        $month_to   = $currentMonth;
        $isMonthRangeMode = true;
    }
}

// ซิงก์ค่า month_from / month_to ให้สอดคล้องกับช่วงวันที่ที่ใช้งานอยู่
if (!preg_match('/^\d{4}-\d{2}$/', $month_from)) {
    $month_from = ($date_from !== '' && strlen($date_from) >= 7) ? substr($date_from, 0, 7) : $currentMonth;
}
if (!preg_match('/^\d{4}-\d{2}$/', $month_to)) {
    $month_to = ($date_to !== '' && strlen($date_to) >= 7) ? substr($date_to, 0, 7) : $currentMonth;
}

// ป้ายแสดงช่วงเวลาภาษาไทย
if ($date_from === '' && $date_to === '') {
    $periodLabel = 'ข้อมูลทั้งหมด';
} elseif ($isMonthRangeMode) {
    $periodLabel = ($month_from === $month_to)
        ? formatThaiMonth($month_from)
        : (formatThaiMonth($month_from) . ' – ' . formatThaiMonth($month_to));
} elseif ($date_from === $date_to) {
    $periodLabel = formatThaiDateShort($date_from);
} else {
    $periodLabel = formatThaiDateShort($date_from) . ' – ' . formatThaiDateShort($date_to);
}

$filter_role   = trim($_GET['role'] ?? '');
$filter_status = trim($_GET['status'] ?? 'all');
$search_q      = trim($_GET['q'] ?? '');

// สร้างแผนที่ user_id -> ข้อมูลล่าสุดจาก users_devices (ใช้เป็น fallback กรณีเปลี่ยนเครื่อง)
$userRoleFallback = [];
$stmtUsers = $pdo->query("SELECT user_id, user_name, role FROM users_devices ORDER BY updated_at DESC, id DESC");
foreach ($stmtUsers->fetchAll() as $uRow) {
    if (!isset($userRoleFallback[$uRow['user_id']])) {
        $userRoleFallback[$uRow['user_id']] = $uRow;
    }
}

// ดึงข้อมูลสรุปรายวันต่อคน
$whereParts = [];
$params = [];

if ($date_from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_from)) {
    $whereParts[] = "al.created_at >= :date_from";
    $params[':date_from'] = $date_from . ' 00:00:00';
}
if ($date_to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_to)) {
    $whereParts[] = "al.created_at <= :date_to";
    $params[':date_to'] = $date_to . ' 23:59:59';
}

$whereSql = $whereParts ? ('WHERE ' . implode(' AND ', $whereParts)) : '';

$sql = "
    SELECT
        DATE(al.created_at) AS work_date,
        al.user_id,
        MAX(COALESCE(NULLIF(ud.user_name, ''), al.user_name)) AS user_name,
        MAX(COALESCE(NULLIF(ud.role, ''), NULLIF(al.role, ''), '')) AS effective_role,
        MIN(CASE WHEN al.type = 'CHECK_IN' THEN al.created_at END) AS first_check_in,
        MAX(CASE WHEN al.type = 'CHECK_OUT' THEN al.created_at END) AS last_check_out
    FROM attendance_logs al
    LEFT JOIN users_devices ud ON ud.device_id = al.device_id
    {$whereSql}
    GROUP BY DATE(al.created_at), al.user_id
    ORDER BY work_date DESC, first_check_in DESC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rawDailyRows = $stmt->fetchAll();

// เตรียมโครงสร้างสรุปรายเดือน (หากเลือกช่วงเดือน ให้แสดงทุกเดือนในช่วงสูงสุด 24 เดือน)
$monthlySummaries = [];
function initMonthRow(string $ym): array {
    return [
        'ym'                 => $ym,
        'check_in_count'     => 0,
        'ontime_count'       => 0,
        'late_count'         => 0,
        'total_late_minutes' => 0,
        'early_out_count'    => 0,
        'leave_count'        => 0,
        'leave_days'         => 0.0,
        'sick_count'         => 0,
        'sick_days'          => 0.0,
        'biz_count'          => 0,
        'biz_days'           => 0.0,
        'other_leave_count'  => 0,
        'other_leave_days'   => 0.0,
    ];
}

if ($isMonthRangeMode && preg_match('/^\d{4}-\d{2}$/', $month_from) && preg_match('/^\d{4}-\d{2}$/', $month_to)) {
    $cur = new DateTime($month_from . '-01');
    $end = new DateTime($month_to . '-01');
    $guard = 0;
    while ($cur <= $end && $guard < 24) {
        $ymKey = $cur->format('Y-m');
        $monthlySummaries[$ymKey] = initMonthRow($ymKey);
        $cur->modify('+1 month');
        $guard++;
    }
}

// ประมวลผลสถานะเข้างานสาย/ตรงเวลา และสรุปยอด
$baseDailyRows = [];
$kpiTotalCheckIns = 0;
$kpiOnTime = 0;
$kpiLate = 0;
$kpiTotalLateMinutes = 0;
$kpiCheckedOut = 0;
$kpiEarlyOut = 0;
$kpiNoCheckOut = 0;
$lateUserIds = [];

$kpiLeaveCount = 0;
$kpiLeaveDays  = 0.0;
$kpiSickCount  = 0;
$kpiSickDays   = 0.0;
$kpiBizCount   = 0;
$kpiBizDays    = 0.0;
$kpiOtherLeaveCount = 0;
$kpiOtherLeaveDays  = 0.0;

$userSummaries = [];

function initUserSummaryRow(string $uid, string $uname, string $role, ?array $sched): array {
    return [
        'user_id'            => $uid,
        'user_name'          => $uname,
        'role'               => $role,
        'sched_in'           => $sched['check_in_time'] ?? null,
        'sched_out'          => $sched['check_out_time'] ?? null,
        'total_days'         => 0,
        'ontime_days'        => 0,
        'late_days'          => 0,
        'total_late_minutes' => 0,
        'early_out_days'     => 0,
        'no_checkout_days'   => 0,
        'last_late_date'     => null,
        'leave_count'        => 0,
        'sick_count'         => 0,
        'sick_days'          => 0.0,
        'biz_count'          => 0,
        'biz_days'           => 0.0,
        'other_leave_count'  => 0,
        'other_leave_days'   => 0.0,
        'total_leave_days'   => 0.0,
    ];
}

foreach ($rawDailyRows as $row) {
    $uid = $row['user_id'];
    $uname = $row['user_name'];
    $role = $row['effective_role'];

    if ($role === '' && isset($userRoleFallback[$uid])) {
        $role = $userRoleFallback[$uid]['role'] ?? '';
    }
    if ($uname === '' && isset($userRoleFallback[$uid])) {
        $uname = $userRoleFallback[$uid]['user_name'] ?? '';
    }

    if ($filter_role !== '' && $role !== $filter_role) {
        continue;
    }
    if ($search_q !== '') {
        $haystack = mb_strtolower($uid . ' ' . $uname . ' ' . $role, 'UTF-8');
        if (mb_strpos($haystack, mb_strtolower($search_q, 'UTF-8')) === false) {
            continue;
        }
    }

    $sched = $roleSchedules[$role] ?? null;
    $schedIn  = $sched['check_in_time'] ?? null;
    $schedOut = $sched['check_out_time'] ?? null;

    $hasCheckIn  = !empty($row['first_check_in']);
    $hasCheckOut = !empty($row['last_check_out']);

    $inEval  = evaluateCheckInStatus($row['first_check_in'], $schedIn);
    $outEval = evaluateCheckOutStatus($row['last_check_out'], $schedOut);

    $workDurationText = '-';
    if ($hasCheckIn && $hasCheckOut) {
        $diffSec = strtotime($row['last_check_out']) - strtotime($row['first_check_in']);
        if ($diffSec > 0) {
            $workDurationText = formatMinutesThai((int)floor($diffSec / 60));
        }
    }

    $ym = substr($row['work_date'], 0, 7);
    if (!isset($monthlySummaries[$ym])) {
        $monthlySummaries[$ym] = initMonthRow($ym);
    }

    if ($hasCheckIn) {
        $kpiTotalCheckIns++;
        $monthlySummaries[$ym]['check_in_count']++;
        if ($inEval['is_late']) {
            $kpiLate++;
            $kpiTotalLateMinutes += $inEval['late_minutes'];
            $lateUserIds[$uid] = true;
            $monthlySummaries[$ym]['late_count']++;
            $monthlySummaries[$ym]['total_late_minutes'] += $inEval['late_minutes'];
        } else {
            $kpiOnTime++;
            $monthlySummaries[$ym]['ontime_count']++;
        }
    }
    if ($hasCheckOut) {
        $kpiCheckedOut++;
        if ($outEval['is_early']) {
            $kpiEarlyOut++;
            $monthlySummaries[$ym]['early_out_count']++;
        }
    } elseif ($hasCheckIn) {
        $kpiNoCheckOut++;
    }

    if (!isset($userSummaries[$uid])) {
        $userSummaries[$uid] = initUserSummaryRow($uid, $uname, $role, $sched);
    }

    if ($hasCheckIn) {
        $userSummaries[$uid]['total_days']++;
        if ($inEval['is_late']) {
            $userSummaries[$uid]['late_days']++;
            $userSummaries[$uid]['total_late_minutes'] += $inEval['late_minutes'];
            if ($userSummaries[$uid]['last_late_date'] === null || $row['work_date'] > $userSummaries[$uid]['last_late_date']) {
                $userSummaries[$uid]['last_late_date'] = $row['work_date'];
            }
        } else {
            $userSummaries[$uid]['ontime_days']++;
        }
    }
    if ($hasCheckOut && $outEval['is_early']) {
        $userSummaries[$uid]['early_out_days']++;
    } elseif ($hasCheckIn && !$hasCheckOut) {
        $userSummaries[$uid]['no_checkout_days']++;
    }

    $baseDailyRows[] = [
        'work_date'      => $row['work_date'],
        'user_id'        => $uid,
        'user_name'      => $uname,
        'role'           => $role,
        'sched_in'       => $schedIn,
        'sched_out'      => $schedOut,
        'first_check_in' => $row['first_check_in'],
        'last_check_out' => $row['last_check_out'],
        'has_check_in'   => $hasCheckIn,
        'has_check_out'  => $hasCheckOut,
        'in_eval'        => $inEval,
        'out_eval'       => $outEval,
        'work_duration'  => $workDurationText,
    ];
}

// ดึงยอดการลา (ลาป่วย / ลากิจ / อื่นๆ) ในช่วงวันที่ที่เลือกมารวมทั้ง KPI, รายเดือน และรายบุคคล
$leaveWhere = [];
$leaveParams = [];
if ($date_from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_from)) {
    $leaveWhere[] = "end_date >= :l_from";
    $leaveParams[':l_from'] = $date_from;
}
if ($date_to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_to)) {
    $leaveWhere[] = "start_date <= :l_to";
    $leaveParams[':l_to'] = $date_to;
}
$leaveWhereSql = $leaveWhere ? ('WHERE ' . implode(' AND ', $leaveWhere)) : '';
$stmtLeaveSum = $pdo->prepare("SELECT * FROM leave_records {$leaveWhereSql} ORDER BY start_date DESC");
$stmtLeaveSum->execute($leaveParams);

foreach ($stmtLeaveSum->fetchAll() as $lv) {
    $uid = $lv['user_id'];
    $uname = $userRoleFallback[$uid]['user_name'] ?? $lv['user_name'];
    $role = $userRoleFallback[$uid]['role'] ?? $lv['role'];

    if ($filter_role !== '' && $role !== $filter_role) {
        continue;
    }
    if ($search_q !== '') {
        $haystack = mb_strtolower($uid . ' ' . $uname . ' ' . $role, 'UTF-8');
        if (mb_strpos($haystack, mb_strtolower($search_q, 'UTF-8')) === false) {
            continue;
        }
    }

    if (!isset($userSummaries[$uid])) {
        $sched = $roleSchedules[$role] ?? null;
        $userSummaries[$uid] = initUserSummaryRow($uid, $uname, $role, $sched);
    }

    $d = (float)$lv['total_days'];
    $ym = substr($lv['start_date'], 0, 7);
    if (!isset($monthlySummaries[$ym])) {
        $monthlySummaries[$ym] = initMonthRow($ym);
    }

    $kpiLeaveCount++;
    $kpiLeaveDays += $d;
    $monthlySummaries[$ym]['leave_count']++;
    $monthlySummaries[$ym]['leave_days'] += $d;

    $userSummaries[$uid]['leave_count']++;
    $userSummaries[$uid]['total_leave_days'] += $d;

    if ($lv['leave_type'] === 'ลาป่วย') {
        $kpiSickCount++;
        $kpiSickDays += $d;
        $monthlySummaries[$ym]['sick_count']++;
        $monthlySummaries[$ym]['sick_days'] += $d;
        $userSummaries[$uid]['sick_count']++;
        $userSummaries[$uid]['sick_days'] += $d;
    } elseif ($lv['leave_type'] === 'ลากิจ') {
        $kpiBizCount++;
        $kpiBizDays += $d;
        $monthlySummaries[$ym]['biz_count']++;
        $monthlySummaries[$ym]['biz_days'] += $d;
        $userSummaries[$uid]['biz_count']++;
        $userSummaries[$uid]['biz_days'] += $d;
    } else {
        $kpiOtherLeaveCount++;
        $kpiOtherLeaveDays += $d;
        $monthlySummaries[$ym]['other_leave_count']++;
        $monthlySummaries[$ym]['other_leave_days'] += $d;
        $userSummaries[$uid]['other_leave_count']++;
        $userSummaries[$uid]['other_leave_days'] += $d;
    }
}

ksort($monthlySummaries);
$monthlySummaryList = array_values($monthlySummaries);

// กรองตามสถานะที่เลือก
$dailyRows = array_values(array_filter($baseDailyRows, function ($item) use ($filter_status) {
    if ($filter_status === 'late') {
        return $item['has_check_in'] && $item['in_eval']['is_late'];
    }
    if ($filter_status === 'ontime') {
        return $item['has_check_in'] && !$item['in_eval']['is_late'];
    }
    if ($filter_status === 'early_out') {
        return $item['has_check_out'] && $item['out_eval']['is_early'];
    }
    if ($filter_status === 'no_checkout') {
        return $item['has_check_in'] && !$item['has_check_out'];
    }
    return true;
}));

// เรียงรายชื่อสรุปรายบุคคลให้คนที่มาสายมากสุดขึ้นก่อน
$userSummaryList = array_values($userSummaries);
if ($filter_status === 'late') {
    $userSummaryList = array_values(array_filter($userSummaryList, fn($u) => $u['late_days'] > 0));
}
usort($userSummaryList, function ($a, $b) {
    if ($b['late_days'] !== $a['late_days']) {
        return $b['late_days'] <=> $a['late_days'];
    }
    if ($b['total_late_minutes'] !== $a['total_late_minutes']) {
        return $b['total_late_minutes'] <=> $a['total_late_minutes'];
    }
    if ($b['leave_count'] !== $a['leave_count']) {
        return $b['leave_count'] <=> $a['leave_count'];
    }
    return strcmp($a['user_name'], $b['user_name']);
});

// ยอดรวมท้ายตารางสรุปรายบุคคล (อิงตามรายการที่แสดง)
$userTotals = [
    'total_days' => 0, 'ontime_days' => 0, 'late_days' => 0,
    'total_late_minutes' => 0, 'early_out_days' => 0,
    'leave_count' => 0, 'total_leave_days' => 0.0,
];
foreach ($userSummaryList as $u) {
    $userTotals['total_days']         += $u['total_days'];
    $userTotals['ontime_days']        += $u['ontime_days'];
    $userTotals['late_days']          += $u['late_days'];
    $userTotals['total_late_minutes'] += $u['total_late_minutes'];
    $userTotals['early_out_days']     += $u['early_out_days'];
    $userTotals['leave_count']        += $u['leave_count'];
    $userTotals['total_leave_days']   += $u['total_leave_days'];
}

function buildFilterUrl(array $overrides = []): string {
    $params = [
        'date_from'  => $GLOBALS['date_from'],
        'date_to'    => $GLOBALS['date_to'],
        'month_from' => $GLOBALS['month_from'],
        'month_to'   => $GLOBALS['month_to'],
        'role'       => $GLOBALS['filter_role'],
        'status'     => $GLOBALS['filter_status'],
        'q'          => $GLOBALS['search_q'],
    ];
    if ($GLOBALS['isMonthRangeMode']) {
        $params['mode'] = 'month';
    }
    foreach ($overrides as $k => $v) {
        if ($v === null) {
            unset($params[$k]);
        } else {
            $params[$k] = $v;
        }
    }
    return 'summary.php?' . http_build_query($params);
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>สรุปการเข้า-ลา-มาสาย &amp; รายชื่อคนเข้างานสาย</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body { background-color: #f4f6f9; font-family: 'Prompt', sans-serif; }
        .card-header { font-weight: 600; }
        .kpi-card { transition: transform .15s ease; }
        .kpi-card:hover { transform: translateY(-2px); }
        @media print {
            body { background: #fff !important; }
            .card { box-shadow: none !important; border: 1px solid #dee2e6 !important; }
        }
    </style>
</head>
<body class="pb-5">
    <?php renderAdminNavbar('summary'); ?>

    <div class="container">
        <!-- แถบแสดงเวลางานอ้างอิงของแต่ละยศ -->
        <div class="card shadow-sm border-0 mb-3 d-print-none">
            <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div class="d-flex align-items-center flex-wrap gap-2 small">
                    <span class="fw-bold text-secondary">⏰ เกณฑ์เวลางานปัจจุบัน:</span>
                    <?php foreach ($roleSchedules as $rName => $sched): ?>
                        <span class="border rounded px-2 py-1 bg-light">
                            <?= getRoleBadgeHtml($rName) ?>
                            <span class="ms-1 fw-semibold"><?= formatTimeShort($sched['check_in_time']) ?> - <?= formatTimeShort($sched['check_out_time']) ?></span>
                        </span>
                    <?php endforeach; ?>
                </div>
                <a href="admin.php" class="btn btn-sm btn-outline-primary">แก้ไขเวลางาน →</a>
            </div>
        </div>

        <!-- กล่องตัวกรอง: เลือกช่วงเดือน (เดือนนี้ถึงเดือนนี้) + กรองละเอียดตามวันที่/ยศ/สถานะ -->
        <div class="card shadow-sm border-0 mb-4 d-print-none">
            <div class="card-body">
                <!-- แถวที่ 1: เลือกสรุปช่วงเดือน (ตั้งแต่เดือน - ถึงเดือน) -->
                <form method="GET" class="row g-2 align-items-end pb-3 mb-3 border-bottom">
                    <input type="hidden" name="mode" value="month">
                    <input type="hidden" name="role" value="<?= htmlspecialchars($filter_role) ?>">
                    <input type="hidden" name="status" value="<?= htmlspecialchars($filter_status) ?>">
                    <input type="hidden" name="q" value="<?= htmlspecialchars($search_q) ?>">

                    <div class="col-12 col-md-auto">
                        <span class="fw-bold text-primary small">📆 สรุปการเข้า-ลา-มาสาย รายช่วงเดือน:</span>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-semibold mb-1">ตั้งแต่เดือน</label>
                        <input type="month" name="month_from" value="<?= htmlspecialchars($month_from) ?>" class="form-control form-control-sm" required>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-semibold mb-1">ถึงเดือน</label>
                        <input type="month" name="month_to" value="<?= htmlspecialchars($month_to) ?>" class="form-control form-control-sm" required>
                    </div>
                    <div class="col-12 col-md-auto">
                        <button type="submit" class="btn btn-success btn-sm fw-bold px-3">📊 สรุปช่วงเดือนที่เลือก</button>
                    </div>
                    <div class="col-12 col-md d-flex flex-wrap gap-1 justify-content-md-end align-items-center">
                        <a href="<?= htmlspecialchars(buildFilterUrl(['range' => 'month', 'mode' => null, 'date_from' => null, 'date_to' => null, 'month_from' => null, 'month_to' => null])) ?>" class="btn btn-outline-primary btn-sm py-1">เดือนนี้</a>
                        <a href="<?= htmlspecialchars(buildFilterUrl(['range' => '3months', 'mode' => null, 'date_from' => null, 'date_to' => null, 'month_from' => null, 'month_to' => null])) ?>" class="btn btn-outline-primary btn-sm py-1">3 เดือนล่าสุด</a>
                        <a href="<?= htmlspecialchars(buildFilterUrl(['range' => '6months', 'mode' => null, 'date_from' => null, 'date_to' => null, 'month_from' => null, 'month_to' => null])) ?>" class="btn btn-outline-primary btn-sm py-1">6 เดือนล่าสุด</a>
                        <a href="<?= htmlspecialchars(buildFilterUrl(['range' => 'year', 'mode' => null, 'date_from' => null, 'date_to' => null, 'month_from' => null, 'month_to' => null])) ?>" class="btn btn-outline-primary btn-sm py-1">ทั้งปีนี้</a>
                        <button type="button" onclick="window.print()" class="btn btn-outline-dark btn-sm py-1">🖨️ พิมพ์รายงาน</button>
                    </div>
                </form>

                <!-- แถวที่ 2: กรองละเอียดตามวันที่ / ยศ / สถานะ / ค้นหา -->
                <form method="GET" class="row g-2 align-items-end">
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-semibold mb-1">ตั้งแต่วันที่</label>
                        <input type="date" name="date_from" value="<?= htmlspecialchars($date_from) ?>" class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-semibold mb-1">ถึงวันที่</label>
                        <input type="date" name="date_to" value="<?= htmlspecialchars($date_to) ?>" class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-semibold mb-1">ยศ / ตำแหน่ง</label>
                        <select name="role" class="form-select form-select-sm">
                            <option value="">ทุกยศ</option>
                            <?php foreach ($validRoles as $rName): ?>
                                <option value="<?= htmlspecialchars($rName) ?>" <?= $filter_role === $rName ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($rName) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-semibold mb-1">สถานะ</label>
                        <select name="status" class="form-select form-select-sm">
                            <option value="all" <?= $filter_status === 'all' ? 'selected' : '' ?>>ทั้งหมด</option>
                            <option value="late" <?= $filter_status === 'late' ? 'selected' : '' ?>>⚠️ เฉพาะเข้างานสาย</option>
                            <option value="ontime" <?= $filter_status === 'ontime' ? 'selected' : '' ?>>✅ เฉพาะตรงเวลา</option>
                            <option value="early_out" <?= $filter_status === 'early_out' ? 'selected' : '' ?>>⏳ ออกก่อนเวลา</option>
                            <option value="no_checkout" <?= $filter_status === 'no_checkout' ? 'selected' : '' ?>>⚪ ยังไม่ลงเวลาออก</option>
                        </select>
                    </div>
                    <div class="col-8 col-md-2">
                        <label class="form-label small fw-semibold mb-1">ค้นหาชื่อ / รหัส</label>
                        <input type="text" name="q" value="<?= htmlspecialchars($search_q) ?>" class="form-control form-control-sm" placeholder="ชื่อ หรือ EMP...">
                    </div>
                    <div class="col-4 col-md-2 d-flex gap-1">
                        <button type="submit" class="btn btn-primary btn-sm flex-grow-1 fw-bold">🔍 ค้นหา</button>
                        <a href="summary.php" class="btn btn-outline-secondary btn-sm">รีเซ็ต</a>
                    </div>
                </form>

                <div class="mt-2 pt-2 border-top d-flex flex-wrap gap-1 align-items-center small">
                    <span class="text-muted me-1">ช่วงวันด่วน:</span>
                    <a href="<?= htmlspecialchars(buildFilterUrl(['range' => 'today', 'mode' => null, 'date_from' => null, 'date_to' => null])) ?>" class="btn btn-outline-secondary btn-sm py-0">วันนี้</a>
                    <a href="<?= htmlspecialchars(buildFilterUrl(['range' => '7days', 'mode' => null, 'date_from' => null, 'date_to' => null])) ?>" class="btn btn-outline-secondary btn-sm py-0">7 วันล่าสุด</a>
                    <a href="<?= htmlspecialchars(buildFilterUrl(['range' => 'all', 'mode' => null, 'date_from' => null, 'date_to' => null])) ?>" class="btn btn-outline-secondary btn-sm py-0">ข้อมูลทั้งหมด</a>
                </div>
            </div>
        </div>

        <!-- แถบสรุปภาพรวมช่วงเวลาที่เลือก (เข้ากี่ครั้ง / สายกี่ครั้ง / ลากี่ครั้ง) -->
        <div class="alert alert-primary border-0 shadow-sm d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <div>
                <div class="fw-bold fs-6">
                    📌 สรุปการเข้า-ลา-มาสาย ช่วง: <span class="text-decoration-underline"><?= htmlspecialchars($periodLabel) ?></span>
                    <?php if ($filter_role !== ''): ?>
                        <span class="ms-1"><?= getRoleBadgeHtml($filter_role) ?></span>
                    <?php endif; ?>
                </div>
                <div class="small text-muted">
                    <?= ($date_from !== '' && $date_to !== '') ? "ช่วงวันที่ {$date_from} ถึง {$date_to}" : "แสดงข้อมูลทั้งหมดในระบบ" ?>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <span class="badge bg-primary fs-6 py-2 px-3">เข้างาน <?= $kpiTotalCheckIns ?> ครั้ง</span>
                <span class="badge bg-danger fs-6 py-2 px-3">สาย <?= $kpiLate ?> ครั้ง</span>
                <span class="badge bg-info text-dark fs-6 py-2 px-3">ลา <?= $kpiLeaveCount ?> ครั้ง (<?= formatLeaveDays($kpiLeaveDays) ?> วัน)</span>
            </div>
        </div>

        <!-- การ์ด KPI 5 ช่อง: เข้างาน / ตรงเวลา / มาสาย / การลา / ออกงาน -->
        <div class="row row-cols-2 row-cols-md-3 row-cols-lg-5 g-3 mb-4">
            <div class="col">
                <a href="<?= htmlspecialchars(buildFilterUrl(['status' => 'all'])) ?>" class="text-decoration-none">
                    <div class="card kpi-card shadow-sm border-0 border-start border-4 border-primary h-100">
                        <div class="card-body p-3">
                            <div class="text-muted small">📋 เข้างานทั้งหมด</div>
                            <div class="fs-2 fw-bold text-primary"><?= $kpiTotalCheckIns ?> <span class="fs-6 fw-normal">ครั้ง</span></div>
                            <div class="small text-muted"><?= count($userSummaries) ?> คน</div>
                        </div>
                    </div>
                </a>
            </div>
            <div class="col">
                <a href="<?= htmlspecialchars(buildFilterUrl(['status' => 'ontime'])) ?>" class="text-decoration-none">
                    <div class="card kpi-card shadow-sm border-0 border-start border-4 border-success h-100">
                        <div class="card-body p-3">
                            <div class="text-muted small">✅ เข้างานตรงเวลา</div>
                            <div class="fs-2 fw-bold text-success"><?= $kpiOnTime ?> <span class="fs-6 fw-normal">ครั้ง</span></div>
                            <div class="small text-muted">
                                <?= $kpiTotalCheckIns > 0 ? number_format(($kpiOnTime / $kpiTotalCheckIns) * 100, 1) : '0.0' ?>% ของการเข้างาน
                            </div>
                        </div>
                    </div>
                </a>
            </div>
            <div class="col">
                <a href="<?= htmlspecialchars(buildFilterUrl(['status' => 'late'])) ?>" class="text-decoration-none">
                    <div class="card kpi-card shadow-sm border-0 border-start border-4 border-danger h-100 <?= $kpiLate > 0 ? 'bg-danger bg-opacity-10' : '' ?>">
                        <div class="card-body p-3">
                            <div class="text-danger small fw-semibold">⚠️ เข้างานสาย</div>
                            <div class="fs-2 fw-bold text-danger"><?= $kpiLate ?> <span class="fs-6 fw-normal">ครั้ง</span></div>
                            <div class="small text-danger">
                                <?= count($lateUserIds) ?> คน<?= $kpiTotalLateMinutes > 0 ? ' · รวม ' . formatMinutesThai($kpiTotalLateMinutes) : '' ?>
                            </div>
                        </div>
                    </div>
                </a>
            </div>
            <div class="col">
                <a href="leaves.php" class="text-decoration-none">
                    <div class="card kpi-card shadow-sm border-0 border-start border-4 border-info h-100">
                        <div class="card-body p-3">
                            <div class="text-info-emphasis small fw-semibold">📝 การลาทั้งหมด</div>
                            <div class="fs-2 fw-bold text-info"><?= $kpiLeaveCount ?> <span class="fs-6 fw-normal">ครั้ง</span></div>
                            <div class="small text-muted">
                                <?= formatLeaveDays($kpiLeaveDays) ?> วัน (ป่วย <?= $kpiSickCount ?> | กิจ <?= $kpiBizCount ?>)
                            </div>
                        </div>
                    </div>
                </a>
            </div>
            <div class="col">
                <a href="<?= htmlspecialchars(buildFilterUrl(['status' => 'no_checkout'])) ?>" class="text-decoration-none">
                    <div class="card kpi-card shadow-sm border-0 border-start border-4 border-warning h-100">
                        <div class="card-body p-3">
                            <div class="text-muted small">🚪 สถานะออกงาน</div>
                            <div class="fs-2 fw-bold text-dark"><?= $kpiCheckedOut ?> <span class="fs-6 fw-normal">ครั้ง</span></div>
                            <div class="small text-muted">
                                ออกก่อน <?= $kpiEarlyOut ?> | ยังไม่ออก <?= $kpiNoCheckOut ?>
                            </div>
                        </div>
                    </div>
                </a>
            </div>
        </div>

        <!-- ตารางที่ 1: สรุปการเข้า-ลา-มาสาย รายเดือน -->
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span>📆 สรุปการเข้า-ลา-มาสาย รายเดือน (<?= htmlspecialchars($periodLabel) ?>)</span>
                <span class="badge bg-light text-dark"><?= count($monthlySummaryList) ?> เดือน</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>เดือน / ปี</th>
                                <th class="text-center">เข้างาน (ครั้ง)</th>
                                <th class="text-center">ตรงเวลา (ครั้ง)</th>
                                <th class="text-center">มาสาย (ครั้ง)</th>
                                <th class="text-center">รวมเวลาสาย</th>
                                <th class="text-center">ลารวม (ครั้ง / วัน)</th>
                                <th class="text-center">ลาป่วย</th>
                                <th class="text-center">ลากิจ</th>
                                <th class="text-center">ลาอื่นๆ</th>
                                <th class="text-center">ออกก่อนเวลา</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($monthlySummaryList)): ?>
                                <tr><td colspan="10" class="text-center text-muted py-4">ไม่พบข้อมูลในช่วงเวลาที่เลือก</td></tr>
                            <?php else: foreach ($monthlySummaryList as $m): ?>
                                <tr>
                                    <td class="fw-bold text-nowrap">
                                        <a href="<?= htmlspecialchars(buildFilterUrl(['mode' => 'month', 'month_from' => $m['ym'], 'month_to' => $m['ym'], 'range' => null])) ?>" class="text-decoration-none">
                                            📅 <?= htmlspecialchars(formatThaiMonth($m['ym'])) ?>
                                        </a>
                                    </td>
                                    <td class="text-center fw-bold text-primary"><?= $m['check_in_count'] ?> ครั้ง</td>
                                    <td class="text-center text-success fw-semibold"><?= $m['ontime_count'] ?> ครั้ง</td>
                                    <td class="text-center">
                                        <?php if ($m['late_count'] > 0): ?>
                                            <span class="badge bg-danger"><?= $m['late_count'] ?> ครั้ง</span>
                                        <?php else: ?>
                                            <span class="text-muted">0</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center small">
                                        <?= $m['total_late_minutes'] > 0 ? '<span class="text-danger fw-semibold">' . formatMinutesThai($m['total_late_minutes']) . '</span>' : '<span class="text-muted">-</span>' ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($m['leave_count'] > 0): ?>
                                            <span class="badge bg-info text-dark"><?= $m['leave_count'] ?> ครั้ง (<?= formatLeaveDays($m['leave_days']) ?> วัน)</span>
                                        <?php else: ?>
                                            <span class="text-muted">0</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center small">
                                        <?= $m['sick_count'] > 0 ? '<span class="text-danger fw-semibold">' . $m['sick_count'] . ' ครั้ง (' . formatLeaveDays($m['sick_days']) . ' ว.)</span>' : '<span class="text-muted">-</span>' ?>
                                    </td>
                                    <td class="text-center small">
                                        <?= $m['biz_count'] > 0 ? '<span class="text-warning-emphasis fw-semibold">' . $m['biz_count'] . ' ครั้ง (' . formatLeaveDays($m['biz_days']) . ' ว.)</span>' : '<span class="text-muted">-</span>' ?>
                                    </td>
                                    <td class="text-center small">
                                        <?= $m['other_leave_count'] > 0 ? $m['other_leave_count'] . ' ครั้ง (' . formatLeaveDays($m['other_leave_days']) . ' ว.)' : '<span class="text-muted">-</span>' ?>
                                    </td>
                                    <td class="text-center">
                                        <?= $m['early_out_count'] > 0 ? '<span class="badge bg-warning text-dark">' . $m['early_out_count'] . ' ครั้ง</span>' : '<span class="text-muted">0</span>' ?>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                        <?php if (!empty($monthlySummaryList)): ?>
                            <tfoot class="table-secondary fw-bold">
                                <tr>
                                    <td>รวมทั้งหมด (<?= count($monthlySummaryList) ?> เดือน)</td>
                                    <td class="text-center text-primary"><?= $kpiTotalCheckIns ?> ครั้ง</td>
                                    <td class="text-center text-success"><?= $kpiOnTime ?> ครั้ง</td>
                                    <td class="text-center text-danger"><?= $kpiLate ?> ครั้ง</td>
                                    <td class="text-center text-danger"><?= $kpiTotalLateMinutes > 0 ? formatMinutesThai($kpiTotalLateMinutes) : '-' ?></td>
                                    <td class="text-center text-info-emphasis"><?= $kpiLeaveCount ?> ครั้ง (<?= formatLeaveDays($kpiLeaveDays) ?> วัน)</td>
                                    <td class="text-center text-danger"><?= $kpiSickCount ?> ครั้ง (<?= formatLeaveDays($kpiSickDays) ?> ว.)</td>
                                    <td class="text-center"><?= $kpiBizCount ?> ครั้ง (<?= formatLeaveDays($kpiBizDays) ?> ว.)</td>
                                    <td class="text-center"><?= $kpiOtherLeaveCount ?> ครั้ง (<?= formatLeaveDays($kpiOtherLeaveDays) ?> ว.)</td>
                                    <td class="text-center"><?= $kpiEarlyOut ?> ครั้ง</td>
                                </tr>
                            </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
            </div>
        </div>

        <!-- ตารางที่ 2: สรุปรายบุคคล (เข้ากี่ครั้ง / สายกี่ครั้ง / ลากี่ครั้ง ของแต่ละคน) -->
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-danger text-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span>🚨 สรุปการเข้า-ลา-มาสาย รายบุคคล (<?= htmlspecialchars($periodLabel) ?>)</span>
                <div class="d-flex align-items-center gap-2 d-print-none">
                    <span class="badge bg-light text-danger">เรียงคนเข้าสายมากสุดขึ้นก่อน</span>
                    <a href="leaves.php" class="btn btn-sm btn-light text-dark fw-semibold">📝 บันทึกการลา →</a>
                </div>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>รหัสพนักงาน</th>
                                <th>ชื่อ-นามสกุล</th>
                                <th>ยศ / ตำแหน่ง</th>
                                <th>เวลางานตามยศ</th>
                                <th class="text-center">เข้างาน (ครั้ง)</th>
                                <th class="text-center">ตรงเวลา (ครั้ง)</th>
                                <th class="text-center">เข้างานสาย (ครั้ง)</th>
                                <th class="text-center">รวมเวลาสาย</th>
                                <th class="text-center">ลารวม (ครั้ง / วัน)</th>
                                <th class="text-center">ออกก่อนเวลา</th>
                                <th>สถานะภาพรวม</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($userSummaryList)): ?>
                                <tr><td colspan="11" class="text-center text-muted py-4">ไม่พบข้อมูลพนักงานในช่วงที่เลือก</td></tr>
                            <?php else: foreach ($userSummaryList as $u): ?>
                                <tr class="<?= $u['late_days'] > 0 ? 'table-danger' : '' ?>">
                                    <td><span class="badge bg-secondary"><?= htmlspecialchars($u['user_id']) ?></span></td>
                                    <td class="fw-bold"><?= htmlspecialchars($u['user_name']) ?></td>
                                    <td><?= getRoleBadgeHtml($u['role']) ?></td>
                                    <td class="small text-nowrap">
                                        <?= $u['sched_in'] ? (formatTimeShort($u['sched_in']) . ' - ' . formatTimeShort($u['sched_out'])) : '-' ?>
                                    </td>
                                    <td class="text-center fw-bold text-primary"><?= $u['total_days'] ?> ครั้ง</td>
                                    <td class="text-center text-success fw-semibold"><?= $u['ontime_days'] ?></td>
                                    <td class="text-center">
                                        <?php if ($u['late_days'] > 0): ?>
                                            <span class="badge bg-danger fs-6"><?= $u['late_days'] ?> ครั้ง</span>
                                        <?php else: ?>
                                            <span class="text-muted">0</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($u['total_late_minutes'] > 0): ?>
                                            <span class="text-danger fw-bold"><?= formatMinutesThai($u['total_late_minutes']) ?></span>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center text-nowrap small">
                                        <?php if ($u['leave_count'] > 0): ?>
                                            <div class="fw-bold text-info-emphasis mb-1"><?= $u['leave_count'] ?> ครั้ง (<?= formatLeaveDays($u['total_leave_days']) ?> วัน)</div>
                                            <?php if ($u['sick_count'] > 0): ?>
                                                <span class="badge bg-danger">ป่วย <?= $u['sick_count'] ?> (<?= formatLeaveDays($u['sick_days']) ?>ว.)</span>
                                            <?php endif; ?>
                                            <?php if ($u['biz_count'] > 0): ?>
                                                <span class="badge bg-warning text-dark">กิจ <?= $u['biz_count'] ?> (<?= formatLeaveDays($u['biz_days']) ?>ว.)</span>
                                            <?php endif; ?>
                                            <?php if ($u['other_leave_count'] > 0): ?>
                                                <span class="badge bg-info text-dark">อื่นๆ <?= $u['other_leave_count'] ?> (<?= formatLeaveDays($u['other_leave_days']) ?>ว.)</span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="text-muted">0</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($u['early_out_days'] > 0): ?>
                                            <span class="badge bg-warning text-dark"><?= $u['early_out_days'] ?> ครั้ง</span>
                                        <?php else: ?>
                                            <span class="text-muted">0</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($u['late_days'] > 0): ?>
                                            <span class="badge bg-danger">⚠️ เคยเข้างานสาย (ล่าสุด <?= htmlspecialchars($u['last_late_date']) ?>)</span>
                                        <?php elseif ($u['total_days'] === 0 && $u['leave_count'] > 0): ?>
                                            <span class="badge bg-info text-dark">📝 มีบันทึกการลา</span>
                                        <?php else: ?>
                                            <span class="badge bg-success">✅ ตรงเวลาทุกวัน</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                        <?php if (!empty($userSummaryList)): ?>
                            <tfoot class="table-secondary fw-bold">
                                <tr>
                                    <td colspan="4">รวมทั้งหมด (<?= count($userSummaryList) ?> คน)</td>
                                    <td class="text-center text-primary"><?= $userTotals['total_days'] ?> ครั้ง</td>
                                    <td class="text-center text-success"><?= $userTotals['ontime_days'] ?></td>
                                    <td class="text-center text-danger"><?= $userTotals['late_days'] ?> ครั้ง</td>
                                    <td class="text-center text-danger"><?= $userTotals['total_late_minutes'] > 0 ? formatMinutesThai($userTotals['total_late_minutes']) : '-' ?></td>
                                    <td class="text-center text-info-emphasis"><?= $userTotals['leave_count'] ?> ครั้ง (<?= formatLeaveDays($userTotals['total_leave_days']) ?> วัน)</td>
                                    <td class="text-center"><?= $userTotals['early_out_days'] ?> ครั้ง</td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
            </div>
        </div>

        <!-- ตารางที่ 3: สรุปการเข้างาน-ออกงานรายวัน -->
        <div class="card shadow-sm border-0">
            <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span>📅 รายละเอียดสรุปเวลาเข้า-ออกงานรายวัน</span>
                <span class="badge bg-light text-primary"><?= count($dailyRows) ?> รายการ</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>วันที่</th>
                                <th>พนักงาน</th>
                                <th>ยศ</th>
                                <th>เวลากำหนด</th>
                                <th>เวลาเข้างานจริง</th>
                                <th>สถานะเข้างาน</th>
                                <th>เวลาออกงานจริง</th>
                                <th>สถานะออกงาน</th>
                                <th>ชั่วโมงทำงาน</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($dailyRows)): ?>
                                <tr><td colspan="9" class="text-center text-muted py-4">ไม่พบข้อมูลการลงเวลาตามเงื่อนไขที่เลือก</td></tr>
                            <?php else: foreach ($dailyRows as $r): ?>
                                <tr class="<?= ($r['has_check_in'] && $r['in_eval']['is_late']) ? 'table-warning' : '' ?>">
                                    <td class="text-nowrap fw-semibold"><?= htmlspecialchars($r['work_date']) ?></td>
                                    <td>
                                        <strong><?= htmlspecialchars($r['user_name']) ?></strong><br>
                                        <small class="text-muted">(<?= htmlspecialchars($r['user_id']) ?>)</small>
                                    </td>
                                    <td><?= getRoleBadgeHtml($r['role']) ?></td>
                                    <td class="text-nowrap small text-muted">
                                        <?= $r['sched_in'] ? (formatTimeShort($r['sched_in']) . ' - ' . formatTimeShort($r['sched_out'])) : '-' ?>
                                    </td>
                                    <td class="text-nowrap fw-semibold">
                                        <?= $r['has_check_in'] ? htmlspecialchars(substr($r['first_check_in'], 11, 8)) : '<span class="text-muted">-</span>' ?>
                                    </td>
                                    <td>
                                        <?php if (!$r['has_check_in']): ?>
                                            <span class="badge bg-secondary">ไม่มีบันทึกเข้า</span>
                                        <?php elseif ($r['in_eval']['is_late']): ?>
                                            <span class="badge bg-danger">⚠️ <?= htmlspecialchars($r['in_eval']['label']) ?></span>
                                        <?php else: ?>
                                            <span class="badge bg-success">✅ ตรงเวลา</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-nowrap fw-semibold">
                                        <?= $r['has_check_out'] ? htmlspecialchars(substr($r['last_check_out'], 11, 8)) : '<span class="text-muted">-</span>' ?>
                                    </td>
                                    <td>
                                        <?php if (!$r['has_check_out']): ?>
                                            <span class="badge bg-light text-secondary border">ยังไม่ลงเวลาออก</span>
                                        <?php elseif ($r['out_eval']['is_early']): ?>
                                            <span class="badge bg-warning text-dark">⏳ <?= htmlspecialchars($r['out_eval']['label']) ?></span>
                                        <?php else: ?>
                                            <span class="badge bg-success">ปกติ</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-nowrap"><?= htmlspecialchars($r['work_duration']) ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
