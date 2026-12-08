<?php
require_once 'db.php';
require_once 'helpers.php';

requireAdminAuth($pdo);
$roleSchedules = getRoleSchedules($pdo);
$validRoles = array_keys($roleSchedules);

// กำหนดโหมดรายงาน: รายอาทิตย์ (weekly) หรือ รายเดือน (monthly)
$range        = trim($_GET['range'] ?? '');
$mode         = trim($_GET['mode'] ?? '');
$viewParam    = trim($_GET['view'] ?? '');
$today        = date('Y-m-d');
$currentMonth = date('Y-m');
$monthStart   = date('Y-m-01');
$monthEnd     = date('Y-m-t');

if ($viewParam === 'weekly' || $viewParam === 'monthly') {
    $view = $viewParam;
} elseif (in_array($range, ['this_week', 'last_week', '7days'], true) || isset($_GET['week_date'])) {
    $view = 'weekly';
} else {
    $view = 'monthly';
}

$month_from = trim($_GET['month_from'] ?? '');
$month_to   = trim($_GET['month_to'] ?? '');
$week_date  = trim($_GET['week_date'] ?? '');
$isMonthRangeMode = false;

if ($view === 'weekly') {
    if ($range === 'last_week') {
        $refDate = date('Y-m-d', strtotime('-7 days'));
    } elseif ($range === 'this_week') {
        $refDate = $today;
    } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $week_date)) {
        $refDate = $week_date;
    } elseif (isset($_GET['date_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($_GET['date_from']))) {
        $refDate = trim($_GET['date_from']);
    } else {
        $refDate = $today;
    }
    $activeWeek = getThaiWeekInfo($refDate);
    $date_from  = $activeWeek['monday'];
    $date_to    = $activeWeek['sunday'];
    $week_date  = $activeWeek['monday'];
    $prevWeekDate = date('Y-m-d', strtotime($activeWeek['monday'] . ' -7 days'));
    $nextWeekDate = date('Y-m-d', strtotime($activeWeek['monday'] . ' +7 days'));
} else {
    if ($range === 'today') {
        $date_from = $today;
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
    $activeWeek = getThaiWeekInfo($date_from !== '' ? $date_from : $today);
    $week_date  = $activeWeek['monday'];
    $prevWeekDate = date('Y-m-d', strtotime($activeWeek['monday'] . ' -7 days'));
    $nextWeekDate = date('Y-m-d', strtotime($activeWeek['monday'] . ' +7 days'));
}

// ซิงก์ค่า month_from / month_to
if (!preg_match('/^\d{4}-\d{2}$/', $month_from)) {
    $month_from = ($date_from !== '' && strlen($date_from) >= 7) ? substr($date_from, 0, 7) : $currentMonth;
}
if (!preg_match('/^\d{4}-\d{2}$/', $month_to)) {
    $month_to = ($date_to !== '' && strlen($date_to) >= 7) ? substr($date_to, 0, 7) : $currentMonth;
}

// ป้ายแสดงช่วงเวลาภาษาไทย
if ($view === 'weekly') {
    $periodLabel = formatThaiDateCE($date_from) . ' - ' . formatThaiDateCE($date_to);
} elseif ($date_from === '' && $date_to === '') {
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

// สร้างแผนที่รายชื่อพนักงานจาก users_devices
$userRoleFallback = [];
$employeeRoster   = [];
$stmtUsers = $pdo->query("SELECT user_id, user_name, role FROM users_devices ORDER BY id ASC");
foreach ($stmtUsers->fetchAll() as $uRow) {
    $uid = $uRow['user_id'];
    $userRoleFallback[$uid] = $uRow;
    $role = $uRow['role'] ?? '';
    if ($filter_role !== '' && $role !== $filter_role) {
        continue;
    }
    if ($search_q !== '') {
        $haystack = mb_strtolower($uid . ' ' . $uRow['user_name'] . ' ' . $role, 'UTF-8');
        if (mb_strpos($haystack, mb_strtolower($search_q, 'UTF-8')) === false) {
            continue;
        }
    }
    $employeeRoster[$uid] = [
        'user_id'   => $uid,
        'user_name' => $uRow['user_name'],
        'role'      => $role,
    ];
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

// โครงสร้างสรุปรายเดือน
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

// โครงสร้างสรุปรายสัปดาห์ (จันทร์ - อาทิตย์)
$weeklySummaries = [];
function initWeekRow(array $weekInfo): array {
    return [
        'key'                => $weekInfo['key'],
        'week_no'            => $weekInfo['week_no'],
        'monday'             => $weekInfo['monday'],
        'sunday'             => $weekInfo['sunday'],
        'label'              => $weekInfo['label'],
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

if ($date_from !== '' && $date_to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_from) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_to)) {
    $firstWk = getThaiWeekInfo($date_from);
    $lastWk  = getThaiWeekInfo($date_to);
    $curWkDt = new DateTime($firstWk['monday']);
    $endWkDt = new DateTime($lastWk['monday']);
    $wkGuard = 0;
    while ($curWkDt <= $endWkDt && $wkGuard < 16) {
        $wkInfo = getThaiWeekInfo($curWkDt->format('Y-m-d'));
        $weeklySummaries[$wkInfo['key']] = initWeekRow($wkInfo);
        $curWkDt->modify('+7 days');
        $wkGuard++;
    }
}

// ประมวลผลสถานะเข้างานสาย/ตรงเวลา และจัดเก็บแมปสำหรับตารางเมทริกซ์รายสัปดาห์
$baseDailyRows = [];
$attendanceByUserDate = []; // [user_id][YYYY-MM-DD] => enriched row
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
        'work_days'          => $sched['work_days'] ?? null,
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

    if (!isset($employeeRoster[$uid])) {
        $employeeRoster[$uid] = [
            'user_id'   => $uid,
            'user_name' => $uname,
            'role'      => $role,
        ];
    }

    $sched = $roleSchedules[$role] ?? null;
    $schedIn  = $sched['check_in_time'] ?? null;
    $schedOut = $sched['check_out_time'] ?? null;
    $workDaysCsv = $sched['work_days'] ?? null;

    $hasCheckIn  = !empty($row['first_check_in']);
    $hasCheckOut = !empty($row['last_check_out']);

    $inEval  = evaluateCheckInStatus($row['first_check_in'], $schedIn, $workDaysCsv);
    $outEval = evaluateCheckOutStatus($row['last_check_out'], $schedOut, $workDaysCsv);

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

    $wkInfo = getThaiWeekInfo($row['work_date']);
    $wkKey  = $wkInfo['key'];
    if (!isset($weeklySummaries[$wkKey])) {
        $weeklySummaries[$wkKey] = initWeekRow($wkInfo);
    }

    if ($hasCheckIn) {
        $kpiTotalCheckIns++;
        $monthlySummaries[$ym]['check_in_count']++;
        $weeklySummaries[$wkKey]['check_in_count']++;
        if ($inEval['is_late']) {
            $kpiLate++;
            $kpiTotalLateMinutes += $inEval['late_minutes'];
            $lateUserIds[$uid] = true;
            $monthlySummaries[$ym]['late_count']++;
            $monthlySummaries[$ym]['total_late_minutes'] += $inEval['late_minutes'];
            $weeklySummaries[$wkKey]['late_count']++;
            $weeklySummaries[$wkKey]['total_late_minutes'] += $inEval['late_minutes'];
        } else {
            $kpiOnTime++;
            $monthlySummaries[$ym]['ontime_count']++;
            $weeklySummaries[$wkKey]['ontime_count']++;
        }
    }
    if ($hasCheckOut) {
        $kpiCheckedOut++;
        if ($outEval['is_early']) {
            $kpiEarlyOut++;
            $monthlySummaries[$ym]['early_out_count']++;
            $weeklySummaries[$wkKey]['early_out_count']++;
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

    $enriched = [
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
    $baseDailyRows[] = $enriched;
    $attendanceByUserDate[$uid][$row['work_date']] = $enriched;
}

// ดึงยอดการลา (ลาป่วย / ลากิจ / อื่นๆ) และสร้างแมป [user_id][YYYY-MM-DD] => leave_type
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

$filteredLeaves = [];
$leaveByUserDate = []; // [user_id][YYYY-MM-DD] => leave_type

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

    if (!isset($employeeRoster[$uid])) {
        $employeeRoster[$uid] = [
            'user_id'   => $uid,
            'user_name' => $uname,
            'role'      => $role,
        ];
    }

    $lv['resolved_user_name'] = $uname;
    $lv['resolved_role']      = $role;
    $filteredLeaves[] = $lv;

    // เติมวันที่ลาลงในแมปรายวันสำหรับตารางรายสัปดาห์
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $lv['start_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $lv['end_date'])) {
        $curLv = new DateTime($lv['start_date']);
        $endLv = new DateTime($lv['end_date']);
        $lvGuard = 0;
        while ($curLv <= $endLv && $lvGuard < 60) {
            $leaveByUserDate[$uid][$curLv->format('Y-m-d')] = $lv['leave_type'];
            $curLv->modify('+1 day');
            $lvGuard++;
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

    $lvWkInfo = getThaiWeekInfo($lv['start_date']);
    $lvWkKey  = $lvWkInfo['key'];
    if (!isset($weeklySummaries[$lvWkKey])) {
        $weeklySummaries[$lvWkKey] = initWeekRow($lvWkInfo);
    }

    $kpiLeaveCount++;
    $kpiLeaveDays += $d;
    $monthlySummaries[$ym]['leave_count']++;
    $monthlySummaries[$ym]['leave_days'] += $d;
    $weeklySummaries[$lvWkKey]['leave_count']++;
    $weeklySummaries[$lvWkKey]['leave_days'] += $d;

    $userSummaries[$uid]['leave_count']++;
    $userSummaries[$uid]['total_leave_days'] += $d;

    if ($lv['leave_type'] === 'ลาป่วย') {
        $kpiSickCount++;
        $kpiSickDays += $d;
        $monthlySummaries[$ym]['sick_count']++;
        $monthlySummaries[$ym]['sick_days'] += $d;
        $weeklySummaries[$lvWkKey]['sick_count']++;
        $weeklySummaries[$lvWkKey]['sick_days'] += $d;
        $userSummaries[$uid]['sick_count']++;
        $userSummaries[$uid]['sick_days'] += $d;
    } elseif ($lv['leave_type'] === 'ลากิจ') {
        $kpiBizCount++;
        $kpiBizDays += $d;
        $monthlySummaries[$ym]['biz_count']++;
        $monthlySummaries[$ym]['biz_days'] += $d;
        $weeklySummaries[$lvWkKey]['biz_count']++;
        $weeklySummaries[$lvWkKey]['biz_days'] += $d;
        $userSummaries[$uid]['biz_count']++;
        $userSummaries[$uid]['biz_days'] += $d;
    } else {
        $kpiOtherLeaveCount++;
        $kpiOtherLeaveDays += $d;
        $monthlySummaries[$ym]['other_leave_count']++;
        $monthlySummaries[$ym]['other_leave_days'] += $d;
        $weeklySummaries[$lvWkKey]['other_leave_count']++;
        $weeklySummaries[$lvWkKey]['other_leave_days'] += $d;
        $userSummaries[$uid]['other_leave_count']++;
        $userSummaries[$uid]['other_leave_days'] += $d;
    }
}

ksort($monthlySummaries);
$monthlySummaryList = array_values($monthlySummaries);

ksort($weeklySummaries);
$weeklySummaryList = array_values($weeklySummaries);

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

// เรียงรายชื่อพนักงานสำหรับตารางแบบฟอร์มรายสัปดาห์ (ตามชื่อ)
$rosterList = array_values($employeeRoster);
usort($rosterList, fn($a, $b) => strcmp($a['user_name'], $b['user_name']));

/**
 * สร้างโครงสร้างตารางรายสัปดาห์ตามตัวอย่าง:
 * ลำดับ | ชื่อ | จันทร์ (เวลาเข้า/เวลาออก) ... อาทิตย์ (เวลาเข้า/เวลาออก) | ลายเซ็นต์
 */
function buildWeeklyMatrixData(
    string $mondayYmd,
    array $rosterList,
    array $attendanceByUserDate,
    array $leaveByUserDate
): array {
    $tz = new DateTimeZone('Asia/Bangkok');
    $monDt = new DateTimeImmutable($mondayYmd, $tz);
    $sunDt = $monDt->modify('+6 days');
    $dayDates = [];
    for ($i = 0; $i < 7; $i++) {
        $dayDates[$i] = $monDt->modify("+{$i} days")->format('Y-m-d');
    }

    $title = 'รายงานรายสัปดาห์ประจำวันที่ '
        . formatThaiDateCE($monDt->format('Y-m-d'))
        . ' - '
        . formatThaiDateCE($sunDt->format('Y-m-d'));

    $rows = [];
    $seq = 1;
    foreach ($rosterList as $emp) {
        $uid = $emp['user_id'];
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $dStr = $dayDates[$i];
            $att  = $attendanceByUserDate[$uid][$dStr] ?? null;
            $lv   = $leaveByUserDate[$uid][$dStr] ?? null;

            if ($att && ($att['has_check_in'] || $att['has_check_out'])) {
                $inText  = $att['has_check_in'] ? substr($att['first_check_in'], 11, 5) : '-';
                $outText = $att['has_check_out'] ? substr($att['last_check_out'], 11, 5) : '-';
                $isLate  = $att['has_check_in'] && !empty($att['in_eval']['is_late']);
                $days[$i] = [
                    'in'       => $inText,
                    'out'      => $outText,
                    'is_late'  => $isLate,
                    'is_leave' => false,
                ];
            } elseif ($lv) {
                $days[$i] = [
                    'in'       => $lv,
                    'out'      => '-',
                    'is_late'  => false,
                    'is_leave' => true,
                ];
            } else {
                $days[$i] = [
                    'in'       => '-',
                    'out'      => '-',
                    'is_late'  => false,
                    'is_leave' => false,
                ];
            }
        }
        $rows[] = [
            'seq'       => $seq++,
            'user_id'   => $uid,
            'user_name' => $emp['user_name'],
            'role'      => $emp['role'],
            'days'      => $days,
        ];
    }

    return [
        'monday'    => $monDt->format('Y-m-d'),
        'sunday'    => $sunDt->format('Y-m-d'),
        'day_dates' => $dayDates,
        'title'     => $title,
        'rows'      => $rows,
    ];
}

function buildWeeklyMatrixExcelSheet(array $matrix, string $sheetName): array {
    $excelRows = [];
    foreach ($matrix['rows'] as $row) {
        $cells = [
            ['v' => (int)$row['seq'], 's' => 9],
            ['v' => $row['user_name'], 's' => 8],
        ];
        for ($i = 0; $i < 7; $i++) {
            $d = $row['days'][$i];
            if ($d['is_late']) {
                $inStyle = 10; // ตัวอักษรสีแดงบนพื้นขาว (ตามตัวอย่าง)
            } elseif ($d['is_leave']) {
                $inStyle = 11; // สีน้ำเงินสำหรับวันลา
            } else {
                $inStyle = 7;
            }
            $cells[] = ['v' => $d['in'], 's' => $inStyle];
            $cells[] = ['v' => $d['out'], 's' => 7];
        }
        $cells[] = ['v' => '', 's' => 7]; // ช่องลายเซ็นต์ว่างพร้อมกรอบดำ
        $excelRows[] = [
            'cells'  => $cells,
            'style'  => 7,
            'height' => 24,
        ];
    }

    // กรณีไม่มีข้อมูลพนักงาน ให้ใส่แถวว่าง 1 แถวเพื่อให้แบบฟอร์มสมบูรณ์
    if (empty($excelRows)) {
        $emptyCells = array_fill(0, 17, ['v' => '', 's' => 7]);
        $emptyCells[1] = ['v' => 'ยังไม่มีข้อมูลพนักงาน', 's' => 8];
        $excelRows[] = ['cells' => $emptyCells, 'style' => 7, 'height' => 24];
    }

    return [
        'name'              => $sheetName,
        'title'             => $matrix['title'],
        'blank_after_title' => true,
        'header_rows'       => [
            [
                'cells'  => ['ลำดับ', 'ชื่อ', 'จันทร์', '', 'อังคาร', '', 'พุธ', '', 'พฤหัสบดี', '', 'ศุกร์', '', 'เสาร์', '', 'อาทิตย์', '', 'ลายเซ็นต์'],
                'style'  => 6,
                'height' => 22,
            ],
            [
                'cells'  => ['', '', 'เวลาเข้า', 'เวลาออก', 'เวลาเข้า', 'เวลาออก', 'เวลาเข้า', 'เวลาออก', 'เวลาเข้า', 'เวลาออก', 'เวลาเข้า', 'เวลาออก', 'เวลาเข้า', 'เวลาออก', 'เวลาเข้า', 'เวลาออก', ''],
                'style'  => 6,
                'height' => 21,
            ],
        ],
        'merges' => [
            'A3:A4', 'B3:B4',
            'C3:D3', 'E3:F3', 'G3:H3', 'I3:J3', 'K3:L3', 'M3:N3', 'O3:P3',
            'Q3:Q4',
        ],
        'col_widths' => [
            0 => 7, 1 => 22,
            2 => 9, 3 => 9, 4 => 9, 5 => 9, 6 => 9, 7 => 9,
            8 => 9, 9 => 9, 10 => 9, 11 => 9, 12 => 9, 13 => 9,
            14 => 9, 15 => 9, 16 => 18,
        ],
        'rows'      => $excelRows,
        'landscape' => true,
    ];
}

function renderWeeklyMatrixHtml(array $matrix): void {
    $dayNames = ['จันทร์', 'อังคาร', 'พุธ', 'พฤหัสบดี', 'ศุกร์', 'เสาร์', 'อาทิตย์'];
    ?>
    <div class="weekly-sheet-block mb-4">
        <div class="weekly-sheet-title mb-2"><?= htmlspecialchars($matrix['title']) ?></div>
        <div class="table-responsive">
            <table class="weekly-print-table">
                <thead>
                    <tr>
                        <th rowspan="2" style="width: 52px;">ลำดับ</th>
                        <th rowspan="2" style="min-width: 170px;">ชื่อ</th>
                        <?php foreach ($dayNames as $dn): ?>
                            <th colspan="2"><?= $dn ?></th>
                        <?php endforeach; ?>
                        <th rowspan="2" style="min-width: 130px;">ลายเซ็นต์</th>
                    </tr>
                    <tr>
                        <?php for ($i = 0; $i < 7; $i++): ?>
                            <th style="width: 68px;">เวลาเข้า</th>
                            <th style="width: 68px;">เวลาออก</th>
                        <?php endfor; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($matrix['rows'])): ?>
                        <tr>
                            <td colspan="17" class="text-center text-muted py-3">ยังไม่มีข้อมูลพนักงานในระบบ</td>
                        </tr>
                    <?php else: foreach ($matrix['rows'] as $row): ?>
                        <tr>
                            <td class="text-end pe-2"><?= $row['seq'] ?></td>
                            <td class="text-start ps-2 text-nowrap"><?= htmlspecialchars($row['user_name']) ?></td>
                            <?php for ($i = 0; $i < 7; $i++): $d = $row['days'][$i]; ?>
                                <td class="text-center <?= $d['is_late'] ? 'text-late-red' : ($d['is_leave'] ? 'text-leave-blue' : '') ?>">
                                    <?= htmlspecialchars($d['in']) ?>
                                </td>
                                <td class="text-center"><?= htmlspecialchars($d['out']) ?></td>
                            <?php endfor; ?>
                            <td class="sig-cell"></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
}

// เตรียมตารางเมทริกซ์รายสัปดาห์ตามโหมดที่เลือก
$weeklyMatrices = [];
if ($view === 'weekly') {
    $weeklyMatrices[] = buildWeeklyMatrixData($activeWeek['monday'], $rosterList, $attendanceByUserDate, $leaveByUserDate);
} else {
    // ในโหมดรายเดือน สร้างตารางรายสัปดาห์ของแต่ละสัปดาห์ในช่วง (สูงสุด 6 สัปดาห์เพื่อไม่ให้ไฟล์ใหญ่เกินไป)
    $sliceWeeks = array_slice($weeklySummaryList, 0, 6);
    foreach ($sliceWeeks as $wkItem) {
        $weeklyMatrices[] = buildWeeklyMatrixData($wkItem['monday'], $rosterList, $attendanceByUserDate, $leaveByUserDate);
    }
}

function buildFilterUrl(array $overrides = []): string {
    $params = [
        'view'       => $GLOBALS['view'],
        'date_from'  => $GLOBALS['date_from'],
        'date_to'    => $GLOBALS['date_to'],
        'month_from' => $GLOBALS['month_from'],
        'month_to'   => $GLOBALS['month_to'],
        'week_date'  => $GLOBALS['week_date'],
        'role'       => $GLOBALS['filter_role'],
        'status'     => $GLOBALS['filter_status'],
        'q'          => $GLOBALS['search_q'],
    ];
    if ($GLOBALS['isMonthRangeMode'] && $GLOBALS['view'] === 'monthly') {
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

// ส่งออกรายงานเป็นไฟล์ Microsoft Excel (.xlsx) หน้าตาตรงตามตัวอย่าง
if (isset($_GET['export']) && $_GET['export'] === 'excel') {
    require_once 'excel_exporter.php';

    $periodSuffix = ($date_from !== '' && $date_to !== '') ? "{$date_from}_to_{$date_to}" : 'all';
    $filename = ($view === 'weekly' ? "weekly_report_" : "monthly_report_") . "{$periodSuffix}.xlsx";

    $sheets = [];

    // ชีตหลัก: แบบฟอร์มตารางรายสัปดาห์หน้าตาตามตัวอย่าง (ลำดับ | ชื่อ | จันทร์..อาทิตย์ | ลายเซ็นต์)
    if ($view === 'weekly' && !empty($weeklyMatrices)) {
        $sheets[] = buildWeeklyMatrixExcelSheet($weeklyMatrices[0], 'รายงานรายสัปดาห์');
    } else {
        foreach ($weeklyMatrices as $idx => $mtx) {
            $shortName = 'สัปดาห์ที่ ' . ($idx + 1) . ' (' . substr($mtx['monday'], 5, 5) . ')';
            $sheets[] = buildWeeklyMatrixExcelSheet($mtx, $shortName);
        }
    }

    // ชีตสรุปรายบุคคล (เข้ากี่ครั้ง / สายกี่ครั้ง / ลากี่ครั้ง)
    $sheetUserRows = [];
    foreach ($userSummaryList as $u) {
        $statusText = $u['late_days'] > 0
            ? "เคยเข้างานสาย (ล่าสุด {$u['last_late_date']})"
            : (($u['total_days'] === 0 && $u['leave_count'] > 0) ? 'มีบันทึกการลา' : 'ตรงเวลาทุกวัน');
        $sheetUserRows[] = [
            'cells' => [
                $u['user_id'],
                $u['user_name'],
                $u['role'] ?: 'ไม่ระบุ Profile',
                $u['sched_in'] ? formatWorkDaysThai($u['work_days'] ?? '1,2,3,4,5') : '-',
                $u['sched_in'] ? (formatTimeShort($u['sched_in']) . ' - ' . formatTimeShort($u['sched_out'])) : '-',
                (int)$u['total_days'],
                (int)$u['ontime_days'],
                $u['late_days'] > 0 ? ['v' => (int)$u['late_days'], 's' => 5] : 0,
                (int)$u['total_late_minutes'],
                $u['total_late_minutes'] > 0 ? formatMinutesThai((int)$u['total_late_minutes']) : '-',
                (int)$u['leave_count'],
                (float)$u['total_leave_days'],
                (int)$u['sick_count'],
                (float)$u['sick_days'],
                (int)$u['biz_count'],
                (float)$u['biz_days'],
                (int)$u['other_leave_count'],
                (float)$u['other_leave_days'],
                (int)$u['early_out_days'],
                $statusText,
                '',
            ],
            'style'  => 3,
            'height' => 24,
        ];
    }
    $sheetUserRows[] = [
        'cells' => [
            'รวมทั้งหมด',
            count($userSummaryList) . ' คน',
            '', '', '',
            (int)$userTotals['total_days'],
            (int)$userTotals['ontime_days'],
            (int)$userTotals['late_days'],
            (int)$userTotals['total_late_minutes'],
            $userTotals['total_late_minutes'] > 0 ? formatMinutesThai((int)$userTotals['total_late_minutes']) : '-',
            (int)$userTotals['leave_count'],
            (float)$userTotals['total_leave_days'],
            (int)$kpiSickCount,
            (float)$kpiSickDays,
            (int)$kpiBizCount,
            (float)$kpiBizDays,
            (int)$kpiOtherLeaveCount,
            (float)$kpiOtherLeaveDays,
            (int)$userTotals['early_out_days'],
            '',
            '',
        ],
        'style' => 4,
    ];

    $sheets[] = [
        'name'    => 'สรุปรายบุคคล',
        'title'   => "รายงานสรุปการเข้า-ลา-มาสาย รายบุคคล ช่วง {$periodLabel}",
        'headers' => [
            'รหัสพนักงาน', 'ชื่อ-นามสกุล', 'Profile', 'วันทำงาน', 'เวลางาน',
            'เข้างาน (ครั้ง)', 'ตรงเวลา (ครั้ง)', 'มาสาย (ครั้ง)', 'รวมเวลาสาย (นาที)', 'รวมเวลาสาย',
            'ลารวม (ครั้ง)', 'ลารวม (วัน)', 'ลาป่วย (ครั้ง)', 'ลาป่วย (วัน)',
            'ลากิจ (ครั้ง)', 'ลากิจ (วัน)', 'ลาอื่นๆ (ครั้ง)', 'ลาอื่นๆ (วัน)',
            'ออกก่อนเวลา (ครั้ง)', 'สถานะภาพรวม', 'ลายเซ็นต์',
        ],
        'rows' => $sheetUserRows,
        'include_signatures' => true,
    ];

    if ($view === 'monthly') {
        $sheetMonthRows = [];
        foreach ($monthlySummaryList as $m) {
            $sheetMonthRows[] = [
                formatThaiMonth($m['ym']),
                (int)$m['check_in_count'],
                (int)$m['ontime_count'],
                $m['late_count'] > 0 ? ['v' => (int)$m['late_count'], 's' => 5] : 0,
                (int)$m['total_late_minutes'],
                $m['total_late_minutes'] > 0 ? formatMinutesThai((int)$m['total_late_minutes']) : '-',
                (int)$m['leave_count'],
                (float)$m['leave_days'],
                (int)$m['sick_count'],
                (float)$m['sick_days'],
                (int)$m['biz_count'],
                (float)$m['biz_days'],
                (int)$m['other_leave_count'],
                (float)$m['other_leave_days'],
                (int)$m['early_out_count'],
            ];
        }
        $sheetMonthRows[] = [
            'cells' => [
                'รวมทั้งหมด (' . count($monthlySummaryList) . ' เดือน)',
                (int)$kpiTotalCheckIns,
                (int)$kpiOnTime,
                (int)$kpiLate,
                (int)$kpiTotalLateMinutes,
                $kpiTotalLateMinutes > 0 ? formatMinutesThai((int)$kpiTotalLateMinutes) : '-',
                (int)$kpiLeaveCount,
                (float)$kpiLeaveDays,
                (int)$kpiSickCount,
                (float)$kpiSickDays,
                (int)$kpiBizCount,
                (float)$kpiBizDays,
                (int)$kpiOtherLeaveCount,
                (float)$kpiOtherLeaveDays,
                (int)$kpiEarlyOut,
            ],
            'style' => 4,
        ];
        $sheets[] = [
            'name'    => 'สรุปรายเดือน',
            'title'   => "รายงานสรุปการเข้า-ลา-มาสาย รายเดือน ช่วง {$periodLabel}",
            'headers' => [
                'เดือน / ปี', 'เข้างาน (ครั้ง)', 'ตรงเวลา (ครั้ง)', 'มาสาย (ครั้ง)',
                'รวมเวลาสาย (นาที)', 'รวมเวลาสาย', 'ลารวม (ครั้ง)', 'ลารวม (วัน)',
                'ลาป่วย (ครั้ง)', 'ลาป่วย (วัน)', 'ลากิจ (ครั้ง)', 'ลากิจ (วัน)',
                'ลาอื่นๆ (ครั้ง)', 'ลาอื่นๆ (วัน)', 'ออกก่อนเวลา (ครั้ง)',
            ],
            'rows' => $sheetMonthRows,
            'include_signatures' => true,
        ];
    }

    if (!empty($filteredLeaves)) {
        $sheetLeaveRows = [];
        foreach ($filteredLeaves as $lv) {
            $sheetLeaveRows[] = [
                $lv['start_date'],
                $lv['end_date'],
                (float)$lv['total_days'],
                $lv['user_id'],
                $lv['resolved_user_name'],
                $lv['resolved_role'] ?: 'ไม่ระบุ Profile',
                $lv['leave_type'],
                $lv['reason'] ?: '-',
            ];
        }
        $sheets[] = [
            'name'    => 'รายการลา',
            'title'   => "รายการบันทึกการลา ช่วง {$periodLabel}",
            'headers' => [
                'วันที่เริ่มลา', 'วันที่สิ้นสุด', 'จำนวนวัน', 'รหัสพนักงาน',
                'ชื่อ-นามสกุล', 'Profile', 'ประเภทการลา', 'เหตุผล / หมายเหตุ',
            ],
            'rows' => $sheetLeaveRows,
        ];
    }

    outputXlsxDownload($filename, $sheets);
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>สรุปการเข้า-ลา-มาสาย (<?= $view === 'weekly' ? 'รายอาทิตย์' : 'รายเดือน' ?>)</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body { background-color: #f4f6f9; font-family: 'Prompt', sans-serif; }
        .card-header { font-weight: 600; }
        .kpi-card { transition: transform .15s ease; }
        .kpi-card:hover { transform: translateY(-2px); }

        /* สไตล์ตารางรายงานรายสัปดาห์ตามตัวอย่าง (ขอบดำคมชัด, มาสายตัวแดง) */
        .weekly-sheet-title {
            font-size: 1.05rem;
            font-weight: 600;
            color: #000;
        }
        .weekly-print-table {
            width: 100%;
            border-collapse: collapse;
            background: #fff;
            color: #000;
            font-size: 0.9rem;
        }
        .weekly-print-table th,
        .weekly-print-table td {
            border: 1px solid #000;
            padding: 5px 6px;
            vertical-align: middle;
        }
        .weekly-print-table thead th {
            text-align: center;
            font-weight: 600;
            background-color: #fff;
            color: #000;
        }
        .weekly-print-table .text-late-red {
            color: #dc2626 !important;
            font-weight: 500;
        }
        .weekly-print-table .text-leave-blue {
            color: #1d4ed8 !important;
            font-size: 0.8rem;
        }
        .weekly-print-table .sig-cell {
            height: 34px;
            min-width: 120px;
        }

        @page {
            size: A4 landscape;
            margin: 10mm;
        }
        @media print {
            body {
                background: #fff !important;
                padding: 0 !important;
                margin: 0 !important;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
            .container {
                max-width: 100% !important;
                width: 100% !important;
                padding: 0 !important;
                margin: 0 !important;
            }
            .card {
                box-shadow: none !important;
                border: none !important;
            }
            .weekly-sheet-block {
                page-break-inside: avoid;
            }
            .weekly-print-table {
                font-size: 11px !important;
            }
            .weekly-print-table th,
            .weekly-print-table td {
                padding: 4px 4px !important;
            }
            .weekly-print-table .sig-cell {
                height: 28px !important;
            }
        }
    </style>
</head>
<body class="pb-5">
    <?php renderAdminNavbar('summary'); ?>

    <div class="container">
        <!-- แถบแสดงวันและเวลางานอ้างอิงของแต่ละ Profile -->
        <div class="card shadow-sm border-0 mb-3 d-print-none">
            <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div class="d-flex align-items-center flex-wrap gap-2 small">
                    <span class="fw-bold text-secondary">⏰ เกณฑ์วันและเวลางานปัจจุบัน:</span>
                    <?php foreach ($roleSchedules as $rName => $sched): ?>
                        <span class="border rounded px-2 py-1 bg-light">
                            <?= getRoleBadgeHtml($rName) ?>
                            <span class="ms-1 text-muted"><?= htmlspecialchars(formatWorkDaysThai($sched['work_days'] ?? '1,2,3,4,5')) ?></span>
                            <span class="ms-1 fw-semibold"><?= formatTimeShort($sched['check_in_time']) ?> - <?= formatTimeShort($sched['check_out_time']) ?></span>
                        </span>
                    <?php endforeach; ?>
                </div>
                <a href="admin.php" class="btn btn-sm btn-outline-primary">แก้ไขวัน/เวลางาน →</a>
            </div>
        </div>

        <!-- กล่องเลือกโหมด รายอาทิตย์ / รายเดือน และตัวกรอง -->
        <div class="card shadow-sm border-0 mb-4 d-print-none">
            <div class="card-header bg-white border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2 py-3">
                <div class="btn-group" role="group" aria-label="เลือกโหมดรายงาน">
                    <a href="<?= htmlspecialchars(buildFilterUrl(['view' => 'weekly', 'range' => 'this_week', 'mode' => null, 'date_from' => null, 'date_to' => null])) ?>"
                       class="btn <?= $view === 'weekly' ? 'btn-primary fw-bold' : 'btn-outline-primary' ?> px-4">
                        🗓️ สรุปรายอาทิตย์
                    </a>
                    <a href="<?= htmlspecialchars(buildFilterUrl(['view' => 'monthly', 'range' => 'month', 'mode' => null, 'date_from' => null, 'date_to' => null])) ?>"
                       class="btn <?= $view === 'monthly' ? 'btn-primary fw-bold' : 'btn-outline-primary' ?> px-4">
                        📆 สรุปรายเดือน
                    </a>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <a href="<?= htmlspecialchars(buildFilterUrl(['export' => 'excel'])) ?>" class="btn btn-success btn-sm fw-bold px-3">
                        📥 ส่งออก Excel (.xlsx)
                    </a>
                    <button type="button" onclick="window.print()" class="btn btn-dark btn-sm fw-bold px-3">
                        🖨️ สั่งปริ้นรายงาน
                    </button>
                </div>
            </div>

            <div class="card-body">
                <?php if ($view === 'weekly'): ?>
                    <!-- ตัวกรองโหมดรายอาทิตย์ -->
                    <form method="GET" class="row g-2 align-items-end">
                        <input type="hidden" name="view" value="weekly">
                        <div class="col-12 col-md-auto d-flex gap-1">
                            <a href="<?= htmlspecialchars(buildFilterUrl(['view' => 'weekly', 'week_date' => $prevWeekDate, 'range' => null, 'date_from' => null, 'date_to' => null])) ?>" class="btn btn-outline-secondary btn-sm">◀ สัปดาห์ก่อน</a>
                            <a href="<?= htmlspecialchars(buildFilterUrl(['view' => 'weekly', 'range' => 'this_week', 'week_date' => null, 'date_from' => null, 'date_to' => null])) ?>" class="btn btn-outline-primary btn-sm fw-semibold">สัปดาห์นี้</a>
                            <a href="<?= htmlspecialchars(buildFilterUrl(['view' => 'weekly', 'week_date' => $nextWeekDate, 'range' => null, 'date_from' => null, 'date_to' => null])) ?>" class="btn btn-outline-secondary btn-sm">สัปดาห์ถัดไป ▶</a>
                        </div>
                        <div class="col-6 col-md-2">
                            <label class="form-label small fw-semibold mb-1">เลือกวันที่ในสัปดาห์</label>
                            <input type="date" name="week_date" value="<?= htmlspecialchars($week_date) ?>" class="form-control form-control-sm">
                        </div>
                        <div class="col-6 col-md-2">
                            <label class="form-label small fw-semibold mb-1">Profile</label>
                            <select name="role" class="form-select form-select-sm">
                                <option value="">ทุก Profile</option>
                                <?php foreach ($validRoles as $rName): ?>
                                    <option value="<?= htmlspecialchars($rName) ?>" <?= $filter_role === $rName ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($rName) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-8 col-md-2">
                            <label class="form-label small fw-semibold mb-1">ค้นหาชื่อ / รหัส</label>
                            <input type="text" name="q" value="<?= htmlspecialchars($search_q) ?>" class="form-control form-control-sm" placeholder="ชื่อ หรือ EMP...">
                        </div>
                        <div class="col-4 col-md-auto d-flex gap-1">
                            <button type="submit" class="btn btn-primary btn-sm fw-bold px-3">🔍 แสดงสัปดาห์นี้</button>
                            <a href="summary.php?view=weekly" class="btn btn-outline-secondary btn-sm">รีเซ็ต</a>
                        </div>
                    </form>
                <?php else: ?>
                    <!-- ตัวกรองโหมดรายเดือน -->
                    <form method="GET" class="row g-2 align-items-end pb-3 mb-3 border-bottom">
                        <input type="hidden" name="view" value="monthly">
                        <input type="hidden" name="mode" value="month">
                        <input type="hidden" name="role" value="<?= htmlspecialchars($filter_role) ?>">
                        <input type="hidden" name="status" value="<?= htmlspecialchars($filter_status) ?>">
                        <input type="hidden" name="q" value="<?= htmlspecialchars($search_q) ?>">

                        <div class="col-12 col-md-auto">
                            <span class="fw-bold text-primary small">📆 เลือกช่วงเดือน:</span>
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
                            <a href="<?= htmlspecialchars(buildFilterUrl(['view' => 'monthly', 'range' => 'month', 'mode' => null, 'date_from' => null, 'date_to' => null, 'month_from' => null, 'month_to' => null])) ?>" class="btn btn-outline-primary btn-sm py-1">เดือนนี้</a>
                            <a href="<?= htmlspecialchars(buildFilterUrl(['view' => 'monthly', 'range' => '3months', 'mode' => null, 'date_from' => null, 'date_to' => null, 'month_from' => null, 'month_to' => null])) ?>" class="btn btn-outline-primary btn-sm py-1">3 เดือนล่าสุด</a>
                            <a href="<?= htmlspecialchars(buildFilterUrl(['view' => 'monthly', 'range' => '6months', 'mode' => null, 'date_from' => null, 'date_to' => null, 'month_from' => null, 'month_to' => null])) ?>" class="btn btn-outline-primary btn-sm py-1">6 เดือนล่าสุด</a>
                            <a href="<?= htmlspecialchars(buildFilterUrl(['view' => 'monthly', 'range' => 'year', 'mode' => null, 'date_from' => null, 'date_to' => null, 'month_from' => null, 'month_to' => null])) ?>" class="btn btn-outline-primary btn-sm py-1">ทั้งปีนี้</a>
                        </div>
                    </form>

                    <form method="GET" class="row g-2 align-items-end">
                        <input type="hidden" name="view" value="monthly">
                        <div class="col-6 col-md-2">
                            <label class="form-label small fw-semibold mb-1">ตั้งแต่วันที่</label>
                            <input type="date" name="date_from" value="<?= htmlspecialchars($date_from) ?>" class="form-control form-control-sm">
                        </div>
                        <div class="col-6 col-md-2">
                            <label class="form-label small fw-semibold mb-1">ถึงวันที่</label>
                            <input type="date" name="date_to" value="<?= htmlspecialchars($date_to) ?>" class="form-control form-control-sm">
                        </div>
                        <div class="col-6 col-md-2">
                            <label class="form-label small fw-semibold mb-1">Profile</label>
                            <select name="role" class="form-select form-select-sm">
                                <option value="">ทุก Profile</option>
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
                            <a href="summary.php?view=monthly" class="btn btn-outline-secondary btn-sm">รีเซ็ต</a>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <!-- แถบสรุปภาพรวมช่วงเวลา (ซ่อนตอนสั่งปริ้นเพื่อให้หน้ากระดาษสะอาดตรงตามตัวอย่าง) -->
        <div class="alert alert-primary border-0 shadow-sm d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 d-print-none">
            <div>
                <div class="fw-bold fs-6">
                    📌 สรุป<?= $view === 'weekly' ? 'รายอาทิตย์' : 'รายเดือน' ?> ช่วง: <span class="text-decoration-underline"><?= htmlspecialchars($periodLabel) ?></span>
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

        <!-- การ์ด KPI 5 ช่อง (ซ่อนตอนสั่งปริ้น) -->
        <div class="row row-cols-2 row-cols-md-3 row-cols-lg-5 g-3 mb-4 d-print-none">
            <div class="col">
                <a href="<?= htmlspecialchars(buildFilterUrl(['status' => 'all'])) ?>" class="text-decoration-none">
                    <div class="card kpi-card shadow-sm border-0 border-start border-4 border-primary h-100">
                        <div class="card-body p-3">
                            <div class="text-muted small">📋 เข้างานทั้งหมด</div>
                            <div class="fs-2 fw-bold text-primary"><?= $kpiTotalCheckIns ?> <span class="fs-6 fw-normal">ครั้ง</span></div>
                            <div class="small text-muted"><?= count($rosterList) ?> คนในรายการ</div>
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

        <!-- แบบฟอร์มตารางรายงานสำหรับสั่งปริ้น (หน้าตาตรงตามตัวอย่างเป๊ะ!) -->
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2 d-print-none">
                <span class="fw-bold text-dark">
                    📄 แบบฟอร์มรายงานสำหรับสั่งปริ้น / ส่งออก Excel (<?= $view === 'weekly' ? 'รายอาทิตย์' : 'แยกทีละสัปดาห์ในเดือนที่เลือก' ?>)
                </span>
                <div class="small text-muted">
                    <span class="text-danger fw-semibold">ตัวอักษรสีแดง</span> = เข้างานสาย ·
                    <span class="text-primary">สีน้ำเงิน</span> = วันลา
                </div>
            </div>
            <div class="card-body bg-white p-3 p-print-0">
                <?php foreach ($weeklyMatrices as $mtx): ?>
                    <?php renderWeeklyMatrixHtml($mtx); ?>
                <?php endforeach; ?>
            </div>
        </div>

        <?php if ($view === 'monthly'): ?>
            <!-- ตารางสรุปรายเดือน (แสดงเฉพาะโหมดรายเดือน, ซ่อนตอนสั่งปริ้นเพื่อพิมพ์เฉพาะแบบฟอร์มสะอาดๆ) -->
            <div class="card shadow-sm border-0 mb-4 d-print-none">
                <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span>📆 สรุปยอดรวมรายเดือน (<?= htmlspecialchars($periodLabel) ?>)</span>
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
                                            <a href="<?= htmlspecialchars(buildFilterUrl(['view' => 'monthly', 'mode' => 'month', 'month_from' => $m['ym'], 'month_to' => $m['ym'], 'range' => null])) ?>" class="text-decoration-none">
                                                📅 <?= htmlspecialchars(formatThaiMonth($m['ym'])) ?>
                                            </a>
                                        </td>
                                        <td class="text-center fw-bold text-primary"><?= $m['check_in_count'] ?> ครั้ง</td>
                                        <td class="text-center text-success fw-semibold"><?= $m['ontime_count'] ?> ครั้ง</td>
                                        <td class="text-center">
                                            <?= $m['late_count'] > 0 ? '<span class="badge bg-danger">' . $m['late_count'] . ' ครั้ง</span>' : '<span class="text-muted">0</span>' ?>
                                        </td>
                                        <td class="text-center small">
                                            <?= $m['total_late_minutes'] > 0 ? '<span class="text-danger fw-semibold">' . formatMinutesThai($m['total_late_minutes']) . '</span>' : '<span class="text-muted">-</span>' ?>
                                        </td>
                                        <td class="text-center">
                                            <?= $m['leave_count'] > 0 ? '<span class="badge bg-info text-dark">' . $m['leave_count'] . ' ครั้ง (' . formatLeaveDays($m['leave_days']) . ' วัน)</span>' : '<span class="text-muted">0</span>' ?>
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
        <?php endif; ?>

        <!-- ตารางสรุปรายบุคคล (แสดงบนหน้าจอ ซ่อนตอนสั่งปริ้นแบบตารางตัวอย่าง) -->
        <div class="card shadow-sm border-0 mb-4 d-print-none">
            <div class="card-header bg-danger text-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span>🚨 สรุปการเข้า-ลา-มาสาย รายบุคคล (<?= htmlspecialchars($periodLabel) ?>)</span>
                <div class="d-flex align-items-center gap-2">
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
                                <th>Profile</th>
                                <th>วันและเวลางาน</th>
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
                                <tr><td colspan="11" class="text-center text-muted py-4">ไม่พบข้อมูลการลงเวลาในช่วงที่เลือก</td></tr>
                            <?php else: foreach ($userSummaryList as $u): ?>
                                <tr class="<?= $u['late_days'] > 0 ? 'table-danger' : '' ?>">
                                    <td><span class="badge bg-secondary"><?= htmlspecialchars($u['user_id']) ?></span></td>
                                    <td class="fw-bold"><?= htmlspecialchars($u['user_name']) ?></td>
                                    <td><?= getRoleBadgeHtml($u['role']) ?></td>
                                    <td class="small text-nowrap">
                                        <?php if ($u['sched_in']): ?>
                                            <div><?= htmlspecialchars(formatWorkDaysThai($u['work_days'] ?? '1,2,3,4,5')) ?></div>
                                            <div class="text-muted"><?= formatTimeShort($u['sched_in']) ?> - <?= formatTimeShort($u['sched_out']) ?></div>
                                        <?php else: ?>
                                            -
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center fw-bold text-primary"><?= $u['total_days'] ?> ครั้ง</td>
                                    <td class="text-center text-success fw-semibold"><?= $u['ontime_days'] ?></td>
                                    <td class="text-center">
                                        <?= $u['late_days'] > 0 ? '<span class="badge bg-danger fs-6">' . $u['late_days'] . ' ครั้ง</span>' : '<span class="text-muted">0</span>' ?>
                                    </td>
                                    <td class="text-center">
                                        <?= $u['total_late_minutes'] > 0 ? '<span class="text-danger fw-bold">' . formatMinutesThai($u['total_late_minutes']) . '</span>' : '<span class="text-muted">-</span>' ?>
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
                                        <?= $u['early_out_days'] > 0 ? '<span class="badge bg-warning text-dark">' . $u['early_out_days'] . ' ครั้ง</span>' : '<span class="text-muted">0</span>' ?>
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

        <!-- รายละเอียดเวลาเข้า-ออกงานรายวัน (แสดงบนหน้าจอ) -->
        <div class="card shadow-sm border-0 d-print-none">
            <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span>📅 รายละเอียดประวัติการเข้า-ออกงานรายวัน</span>
                <span class="badge bg-light text-primary"><?= count($dailyRows) ?> รายการ</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>วันที่</th>
                                <th>พนักงาน</th>
                                <th>Profile</th>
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
                                        <?php elseif (!empty($r['in_eval']['is_off_day'])): ?>
                                            <span class="badge bg-info text-dark">🌟 นอกวันทำงาน</span>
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
                                        <?php elseif (!empty($r['out_eval']['is_off_day'])): ?>
                                            <span class="badge bg-info text-dark">🌟 นอกวันทำงาน</span>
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
