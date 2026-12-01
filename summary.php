<?php
require_once 'db.php';
require_once 'helpers.php';

ensureRoleSchema($pdo);
$roleSchedules = getRoleSchedules($pdo);
$validRoles = array_keys($roleSchedules);

// รับค่าตัวกรอง
$range     = $_GET['range'] ?? '';
$today     = date('Y-m-d');
$monthStart = date('Y-m-01');

if ($range === 'today') {
    $date_from = $today;
    $date_to   = $today;
} elseif ($range === '7days') {
    $date_from = date('Y-m-d', strtotime('-6 days'));
    $date_to   = $today;
} elseif ($range === 'month') {
    $date_from = $monthStart;
    $date_to   = $today;
} elseif ($range === 'all') {
    $date_from = '';
    $date_to   = '';
} else {
    $date_from = isset($_GET['date_from']) ? trim($_GET['date_from']) : $monthStart;
    $date_to   = isset($_GET['date_to']) ? trim($_GET['date_to']) : $today;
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

// ประมวลผลสถานะเข้างานสาย/ตรงเวลา และสรุปยอด
$baseDailyRows = [];
$kpiTotalCheckIns = 0;
$kpiOnTime = 0;
$kpiLate = 0;
$kpiCheckedOut = 0;
$kpiEarlyOut = 0;
$kpiNoCheckOut = 0;
$lateUserIds = [];

$userSummaries = [];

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

    // กรองตามยศ และคำค้นหา (ก่อนคำนวณ KPI เพื่อให้ตัวเลขตรงกับกลุ่มที่เลือก)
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

    if ($hasCheckIn) {
        $kpiTotalCheckIns++;
        if ($inEval['is_late']) {
            $kpiLate++;
            $lateUserIds[$uid] = true;
        } else {
            $kpiOnTime++;
        }
    }
    if ($hasCheckOut) {
        $kpiCheckedOut++;
        if ($outEval['is_early']) {
            $kpiEarlyOut++;
        }
    } elseif ($hasCheckIn) {
        $kpiNoCheckOut++;
    }

    // เก็บสถิติรายบุคคล
    if (!isset($userSummaries[$uid])) {
        $userSummaries[$uid] = [
            'user_id'            => $uid,
            'user_name'          => $uname,
            'role'               => $role,
            'sched_in'           => $schedIn,
            'sched_out'          => $schedOut,
            'total_days'         => 0,
            'ontime_days'        => 0,
            'late_days'          => 0,
            'total_late_minutes' => 0,
            'early_out_days'     => 0,
            'no_checkout_days'   => 0,
            'last_late_date'     => null,
            'sick_days'          => 0.0,
            'biz_days'           => 0.0,
            'other_leave_days'   => 0.0,
            'total_leave_days'   => 0.0,
        ];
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
}

// ดึงยอดการลา (ลาป่วย / ลากิจ / อื่นๆ) ในช่วงวันที่ที่เลือกมารวมในสรุปรายบุคคล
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
$stmtLeaveSum = $pdo->prepare("SELECT * FROM leave_records {$leaveWhereSql}");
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
        $userSummaries[$uid] = [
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
            'sick_days'          => 0.0,
            'biz_days'           => 0.0,
            'other_leave_days'   => 0.0,
            'total_leave_days'   => 0.0,
        ];
    }

    $d = (float)$lv['total_days'];
    $userSummaries[$uid]['total_leave_days'] += $d;
    if ($lv['leave_type'] === 'ลาป่วย') {
        $userSummaries[$uid]['sick_days'] += $d;
    } elseif ($lv['leave_type'] === 'ลากิจ') {
        $userSummaries[$uid]['biz_days'] += $d;
    } else {
        $userSummaries[$uid]['other_leave_days'] += $d;
    }
}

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
    return strcmp($a['user_name'], $b['user_name']);
});

// Helper สร้าง query string สำหรับปุ่มลัด
function buildFilterUrl(array $overrides = []): string {
    $params = [
        'date_from' => $_GET['date_from'] ?? $GLOBALS['date_from'],
        'date_to'   => $_GET['date_to'] ?? $GLOBALS['date_to'],
        'role'      => $GLOBALS['filter_role'],
        'status'    => $GLOBALS['filter_status'],
        'q'         => $GLOBALS['search_q'],
    ];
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
    <title>สรุปการเข้า-ออกงาน &amp; รายชื่อคนเข้างานสาย</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body { background-color: #f4f6f9; font-family: 'Prompt', sans-serif; }
        .card-header { font-weight: 600; }
        .kpi-card { transition: transform .15s ease; }
        .kpi-card:hover { transform: translateY(-2px); }
    </style>
</head>
<body class="pb-5">
    <?php renderAdminNavbar('summary'); ?>

    <div class="container">
        <!-- แถบแสดงเวลางานอ้างอิงของแต่ละยศ -->
        <div class="card shadow-sm border-0 mb-3">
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

        <!-- ตัวกรองข้อมูล -->
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-body">
                <form method="GET" class="row g-2 align-items-end">
                    <div class="col-md-2">
                        <label class="form-label small fw-semibold mb-1">ตั้งแต่วันที่</label>
                        <input type="date" name="date_from" value="<?= htmlspecialchars($date_from) ?>" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-semibold mb-1">ถึงวันที่</label>
                        <input type="date" name="date_to" value="<?= htmlspecialchars($date_to) ?>" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-2">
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
                    <div class="col-md-2">
                        <label class="form-label small fw-semibold mb-1">สถานะ</label>
                        <select name="status" class="form-select form-select-sm">
                            <option value="all" <?= $filter_status === 'all' ? 'selected' : '' ?>>ทั้งหมด</option>
                            <option value="late" <?= $filter_status === 'late' ? 'selected' : '' ?>>⚠️ เฉพาะเข้างานสาย</option>
                            <option value="ontime" <?= $filter_status === 'ontime' ? 'selected' : '' ?>>✅ เฉพาะตรงเวลา</option>
                            <option value="early_out" <?= $filter_status === 'early_out' ? 'selected' : '' ?>>⏳ ออกก่อนเวลา</option>
                            <option value="no_checkout" <?= $filter_status === 'no_checkout' ? 'selected' : '' ?>>⚪ ยังไม่ลงเวลาออก</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-semibold mb-1">ค้นหาชื่อ / รหัส</label>
                        <input type="text" name="q" value="<?= htmlspecialchars($search_q) ?>" class="form-control form-control-sm" placeholder="ชื่อ หรือ EMP...">
                    </div>
                    <div class="col-md-2 d-flex gap-1">
                        <button type="submit" class="btn btn-primary btn-sm flex-grow-1 fw-bold">🔍 ค้นหา</button>
                        <a href="summary.php" class="btn btn-outline-secondary btn-sm">รีเซ็ต</a>
                    </div>
                </form>

                <div class="mt-2 pt-2 border-top d-flex flex-wrap gap-1 align-items-center small">
                    <span class="text-muted me-1">ช่วงเวลาด่วน:</span>
                    <a href="<?= htmlspecialchars(buildFilterUrl(['range' => 'today', 'date_from' => null, 'date_to' => null])) ?>" class="btn btn-outline-secondary btn-sm py-0">วันนี้</a>
                    <a href="<?= htmlspecialchars(buildFilterUrl(['range' => '7days', 'date_from' => null, 'date_to' => null])) ?>" class="btn btn-outline-secondary btn-sm py-0">7 วันล่าสุด</a>
                    <a href="<?= htmlspecialchars(buildFilterUrl(['range' => 'month', 'date_from' => null, 'date_to' => null])) ?>" class="btn btn-outline-secondary btn-sm py-0">เดือนนี้</a>
                    <a href="<?= htmlspecialchars(buildFilterUrl(['range' => 'all', 'date_from' => null, 'date_to' => null])) ?>" class="btn btn-outline-secondary btn-sm py-0">ทั้งหมด</a>
                </div>
            </div>
        </div>

        <!-- การ์ด KPI สรุปภาพรวม -->
        <div class="row g-3 mb-4">
            <div class="col-6 col-lg-3">
                <a href="<?= htmlspecialchars(buildFilterUrl(['status' => 'all'])) ?>" class="text-decoration-none">
                    <div class="card kpi-card shadow-sm border-0 border-start border-4 border-primary h-100">
                        <div class="card-body">
                            <div class="text-muted small">📋 ลงเวลาเข้างานทั้งหมด</div>
                            <div class="fs-2 fw-bold text-primary"><?= $kpiTotalCheckIns ?></div>
                            <div class="small text-muted">รายการ (<?= count($userSummaries) ?> คน)</div>
                        </div>
                    </div>
                </a>
            </div>
            <div class="col-6 col-lg-3">
                <a href="<?= htmlspecialchars(buildFilterUrl(['status' => 'ontime'])) ?>" class="text-decoration-none">
                    <div class="card kpi-card shadow-sm border-0 border-start border-4 border-success h-100">
                        <div class="card-body">
                            <div class="text-muted small">✅ เข้างานตรงเวลา</div>
                            <div class="fs-2 fw-bold text-success"><?= $kpiOnTime ?></div>
                            <div class="small text-muted">
                                <?= $kpiTotalCheckIns > 0 ? number_format(($kpiOnTime / $kpiTotalCheckIns) * 100, 1) : '0.0' ?>% ของทั้งหมด
                            </div>
                        </div>
                    </div>
                </a>
            </div>
            <div class="col-6 col-lg-3">
                <a href="<?= htmlspecialchars(buildFilterUrl(['status' => 'late'])) ?>" class="text-decoration-none">
                    <div class="card kpi-card shadow-sm border-0 border-start border-4 border-danger h-100 <?= $kpiLate > 0 ? 'bg-danger bg-opacity-10' : '' ?>">
                        <div class="card-body">
                            <div class="text-danger small fw-semibold">⚠️ เข้างานสาย (คลิกดูเฉพาะคนสาย)</div>
                            <div class="fs-2 fw-bold text-danger"><?= $kpiLate ?></div>
                            <div class="small text-danger">จำนวน <?= count($lateUserIds) ?> คน ที่มาสาย</div>
                        </div>
                    </div>
                </a>
            </div>
            <div class="col-6 col-lg-3">
                <a href="<?= htmlspecialchars(buildFilterUrl(['status' => 'no_checkout'])) ?>" class="text-decoration-none">
                    <div class="card kpi-card shadow-sm border-0 border-start border-4 border-warning h-100">
                        <div class="card-body">
                            <div class="text-muted small">🚪 สถานะออกงาน</div>
                            <div class="fs-2 fw-bold text-dark"><?= $kpiCheckedOut ?></div>
                            <div class="small text-muted">
                                ออกก่อน <?= $kpiEarlyOut ?> | ยังไม่ออก <?= $kpiNoCheckOut ?>
                            </div>
                        </div>
                    </div>
                </a>
            </div>
        </div>

        <!-- ตารางที่ 1: สรุปรายบุคคล (ดูทันทีว่า User ไหนเข้างานสาย) -->
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-danger text-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span>🚨 สรุปรายบุคคล — ตรวจสอบพนักงานที่เข้างานสาย &amp; ยอดการลา</span>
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
                                <th>ยศ / ตำแหน่ง</th>
                                <th>เวลางานตามยศ</th>
                                <th class="text-center">มาทำงาน (วัน)</th>
                                <th class="text-center">ตรงเวลา</th>
                                <th class="text-center">เข้างานสาย (ครั้ง)</th>
                                <th class="text-center">รวมเวลาสาย</th>
                                <th class="text-center">ออกก่อนเวลา</th>
                                <th class="text-center">ลา (ป่วย / กิจ / อื่นๆ)</th>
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
                                    <td class="text-center fw-semibold"><?= $u['total_days'] ?></td>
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
                                    <td class="text-center">
                                        <?php if ($u['early_out_days'] > 0): ?>
                                            <span class="badge bg-warning text-dark"><?= $u['early_out_days'] ?> ครั้ง</span>
                                        <?php else: ?>
                                            <span class="text-muted">0</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center text-nowrap small">
                                        <?php if ($u['total_leave_days'] > 0): ?>
                                            <span class="badge bg-danger">ป่วย <?= formatLeaveDays($u['sick_days']) ?></span>
                                            <span class="badge bg-warning text-dark">กิจ <?= formatLeaveDays($u['biz_days']) ?></span>
                                            <?php if ($u['other_leave_days'] > 0): ?>
                                                <span class="badge bg-info text-dark">อื่นๆ <?= formatLeaveDays($u['other_leave_days']) ?></span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($u['late_days'] > 0): ?>
                                            <span class="badge bg-danger">⚠️ เคยเข้างานสาย (ล่าสุด <?= htmlspecialchars($u['last_late_date']) ?>)</span>
                                        <?php elseif ($u['total_days'] === 0 && $u['total_leave_days'] > 0): ?>
                                            <span class="badge bg-info text-dark">📝 มีบันทึกการลา</span>
                                        <?php else: ?>
                                            <span class="badge bg-success">✅ ตรงเวลาทุกวัน</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- ตารางที่ 2: สรุปการเข้างาน-ออกงานรายวัน -->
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
