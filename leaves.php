<?php
require_once 'db.php';
require_once 'helpers.php';

requireAdminAuth($pdo);
$roleSchedules = getRoleSchedules($pdo);
$validRoles = array_keys($roleSchedules);

$msg = "";
$msg_type = "success";

// ดึงรายชื่อพนักงานทั้งหมดจาก users_devices (ไม่ซ้ำ user_id)
$registeredUsers = [];
$stmtUsers = $pdo->query("SELECT user_id, user_name, role FROM users_devices ORDER BY user_name ASC, id DESC");
foreach ($stmtUsers->fetchAll() as $u) {
    if (!isset($registeredUsers[$u['user_id']])) {
        $registeredUsers[$u['user_id']] = $u;
    }
}

// จัดการ Form Submit
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action_save_leave'])) {
        $edit_id    = intval($_POST['edit_id'] ?? 0);
        $user_pick  = trim($_POST['user_pick'] ?? '');
        $leave_type = trim($_POST['leave_type'] ?? '');
        $start_date = trim($_POST['start_date'] ?? '');
        $end_date   = trim($_POST['end_date'] ?? '');
        $day_mode   = trim($_POST['day_mode'] ?? 'full');
        $reason     = trim($_POST['reason'] ?? '');

        if ($user_pick === '__manual__' || $user_pick === '') {
            $user_id   = trim($_POST['manual_user_id'] ?? '');
            $user_name = trim($_POST['manual_user_name'] ?? '');
            $role      = trim($_POST['manual_role'] ?? '');
        } elseif (isset($registeredUsers[$user_pick])) {
            $user_id   = $registeredUsers[$user_pick]['user_id'];
            $user_name = $registeredUsers[$user_pick]['user_name'];
            $role      = $registeredUsers[$user_pick]['role'];
        } else {
            $user_id   = trim($_POST['manual_user_id'] ?? $user_pick);
            $user_name = trim($_POST['manual_user_name'] ?? '');
            $role      = trim($_POST['manual_role'] ?? '');
        }

        if ($user_id === '' || $user_name === '') {
            $msg = "กรุณาเลือกพนักงาน หรือกรอกรหัสและชื่อ-นามสกุลพนักงานให้ครบถ้วน";
            $msg_type = "danger";
        } elseif (!in_array($leave_type, LEAVE_TYPES, true)) {
            $msg = "กรุณาเลือกประเภทการลาให้ถูกต้อง";
            $msg_type = "danger";
        } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_date)) {
            $msg = "กรุณาระบุวันที่เริ่มลาและวันที่สิ้นสุดให้ถูกต้อง";
            $msg_type = "danger";
        } elseif ($end_date < $start_date) {
            $msg = "วันที่สิ้นสุดต้องไม่น้อยกว่าวันที่เริ่มลา";
            $msg_type = "danger";
        } else {
            $d1 = new DateTime($start_date);
            $d2 = new DateTime($end_date);
            $diffDays = (int)$d1->diff($d2)->days + 1;
            $total_days = ($diffDays === 1 && $day_mode === 'half') ? 0.5 : (float)$diffDays;

            try {
                if ($edit_id > 0) {
                    $stmt = $pdo->prepare("
                        UPDATE leave_records
                        SET user_id = :user_id,
                            user_name = :user_name,
                            role = :role,
                            leave_type = :leave_type,
                            start_date = :start_date,
                            end_date = :end_date,
                            total_days = :total_days,
                            reason = :reason
                        WHERE id = :id
                    ");
                    $stmt->execute([
                        ':user_id'    => $user_id,
                        ':user_name'  => $user_name,
                        ':role'       => $role,
                        ':leave_type' => $leave_type,
                        ':start_date' => $start_date,
                        ':end_date'   => $end_date,
                        ':total_days' => $total_days,
                        ':reason'     => $reason,
                        ':id'         => $edit_id,
                    ]);
                    $msg = "อัปเดตข้อมูลการลา ({$leave_type}) ของ {$user_name} เรียบร้อยแล้ว!";
                } else {
                    $stmt = $pdo->prepare("
                        INSERT INTO leave_records (user_id, user_name, role, leave_type, start_date, end_date, total_days, reason)
                        VALUES (:user_id, :user_name, :role, :leave_type, :start_date, :end_date, :total_days, :reason)
                    ");
                    $stmt->execute([
                        ':user_id'    => $user_id,
                        ':user_name'  => $user_name,
                        ':role'       => $role,
                        ':leave_type' => $leave_type,
                        ':start_date' => $start_date,
                        ':end_date'   => $end_date,
                        ':total_days' => $total_days,
                        ':reason'     => $reason,
                    ]);
                    $msg = "บันทึกการ{$leave_type} ของ {$user_name} (" . formatLeaveDays($total_days) . " วัน) เรียบร้อยแล้ว!";
                }
            } catch (PDOException $e) {
                $msg = "เกิดข้อผิดพลาด: " . $e->getMessage();
                $msg_type = "danger";
            }
        }
    } elseif (isset($_POST['action_delete_leave'])) {
        $del_id = intval($_POST['leave_id'] ?? 0);
        try {
            $stmt = $pdo->prepare("DELETE FROM leave_records WHERE id = :id");
            $stmt->execute([':id' => $del_id]);
            $msg = "ลบรายการลาเรียบร้อยแล้ว";
        } catch (PDOException $e) {
            $msg = "เกิดข้อผิดพลาด: " . $e->getMessage();
            $msg_type = "danger";
        }
    }
}

// โหลดรายการที่จะแก้ไข (ถ้ามี ?edit=ID)
$editRow = null;
if (isset($_GET['edit']) && intval($_GET['edit']) > 0) {
    $stmtEdit = $pdo->prepare("SELECT * FROM leave_records WHERE id = :id LIMIT 1");
    $stmtEdit->execute([':id' => intval($_GET['edit'])]);
    $editRow = $stmtEdit->fetch() ?: null;
}

// ตัวกรองการค้นหา
$range = $_GET['range'] ?? '';
$today = date('Y-m-d');
$monthStart = date('Y-m-01');
$yearStart  = date('Y-01-01');

if ($range === 'today') {
    $date_from = $today;
    $date_to   = $today;
} elseif ($range === 'month') {
    $date_from = $monthStart;
    $date_to   = date('Y-m-t');
} elseif ($range === 'year') {
    $date_from = $yearStart;
    $date_to   = date('Y-12-31');
} elseif ($range === 'all') {
    $date_from = '';
    $date_to   = '';
} else {
    $date_from = isset($_GET['date_from']) ? trim($_GET['date_from']) : $monthStart;
    $date_to   = isset($_GET['date_to']) ? trim($_GET['date_to']) : date('Y-m-t');
}

$filter_role = trim($_GET['role'] ?? '');
$filter_type = trim($_GET['leave_type'] ?? '');
$search_q    = trim($_GET['q'] ?? '');

// Query รายการลา (รองรับช่วงวันที่คาบเกี่ยว)
$whereParts = [];
$params = [];

if ($date_from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_from)) {
    $whereParts[] = "end_date >= :date_from";
    $params[':date_from'] = $date_from;
}
if ($date_to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_to)) {
    $whereParts[] = "start_date <= :date_to";
    $params[':date_to'] = $date_to;
}
if ($filter_type !== '' && in_array($filter_type, LEAVE_TYPES, true)) {
    $whereParts[] = "leave_type = :leave_type";
    $params[':leave_type'] = $filter_type;
}

$whereSql = $whereParts ? ('WHERE ' . implode(' AND ', $whereParts)) : '';
$stmtLeaves = $pdo->prepare("SELECT * FROM leave_records {$whereSql} ORDER BY start_date DESC, id DESC");
$stmtLeaves->execute($params);
$allLeaves = $stmtLeaves->fetchAll();

// กรองตามยศและคำค้นหา + คำนวณ KPI และสรุปรายคน
$leaves = [];
$kpi = [
    'total_count' => 0, 'total_days' => 0.0,
    'sick_count'  => 0, 'sick_days'  => 0.0,
    'biz_count'   => 0, 'biz_days'   => 0.0,
    'other_count' => 0, 'other_days' => 0.0,
];
$userLeaveSummary = [];

foreach ($allLeaves as $lv) {
    $uid = $lv['user_id'];
    $effRole = $registeredUsers[$uid]['role'] ?? $lv['role'];
    $lv['effective_role'] = $effRole;

    if ($filter_role !== '' && $effRole !== $filter_role) {
        continue;
    }
    if ($search_q !== '') {
        $haystack = mb_strtolower($uid . ' ' . $lv['user_name'] . ' ' . $effRole . ' ' . ($lv['reason'] ?? ''), 'UTF-8');
        if (mb_strpos($haystack, mb_strtolower($search_q, 'UTF-8')) === false) {
            continue;
        }
    }

    $leaves[] = $lv;
    $days = (float)$lv['total_days'];

    $kpi['total_count']++;
    $kpi['total_days'] += $days;

    if ($lv['leave_type'] === 'ลาป่วย') {
        $kpi['sick_count']++;
        $kpi['sick_days'] += $days;
    } elseif ($lv['leave_type'] === 'ลากิจ') {
        $kpi['biz_count']++;
        $kpi['biz_days'] += $days;
    } else {
        $kpi['other_count']++;
        $kpi['other_days'] += $days;
    }

    if (!isset($userLeaveSummary[$uid])) {
        $userLeaveSummary[$uid] = [
            'user_id'    => $uid,
            'user_name'  => $lv['user_name'],
            'role'       => $effRole,
            'sick_days'  => 0.0,
            'biz_days'   => 0.0,
            'vac_days'   => 0.0,
            'other_days' => 0.0,
            'total_days' => 0.0,
            'count'      => 0,
        ];
    }
    $userLeaveSummary[$uid]['count']++;
    $userLeaveSummary[$uid]['total_days'] += $days;
    if ($lv['leave_type'] === 'ลาป่วย') {
        $userLeaveSummary[$uid]['sick_days'] += $days;
    } elseif ($lv['leave_type'] === 'ลากิจ') {
        $userLeaveSummary[$uid]['biz_days'] += $days;
    } elseif ($lv['leave_type'] === 'ลาพักร้อน') {
        $userLeaveSummary[$uid]['vac_days'] += $days;
    } else {
        $userLeaveSummary[$uid]['other_days'] += $days;
    }
}

$userLeaveList = array_values($userLeaveSummary);
usort($userLeaveList, fn($a, $b) => $b['total_days'] <=> $a['total_days']);

// ส่งออกรายงานการลาเป็นไฟล์ Excel (.xlsx)
if (isset($_GET['export']) && $_GET['export'] === 'excel') {
    require_once 'excel_exporter.php';

    $periodText = ($date_from !== '' && $date_to !== '') ? "{$date_from} ถึง {$date_to}" : 'ทั้งหมด';
    $suffix     = ($date_from !== '' && $date_to !== '') ? "{$date_from}_to_{$date_to}" : 'all';
    $filename   = "leave_report_{$suffix}.xlsx";

    $sumRows = [];
    $totalVacDays = 0.0;
    $totalOtherOnlyDays = 0.0;
    foreach ($userLeaveList as $ul) {
        $totalVacDays += (float)$ul['vac_days'];
        $totalOtherOnlyDays += (float)$ul['other_days'];
        $sumRows[] = [
            $ul['user_id'],
            $ul['user_name'],
            $ul['role'] ?: 'ไม่ระบุ Profile',
            (float)$ul['sick_days'],
            (float)$ul['biz_days'],
            (float)$ul['vac_days'],
            (float)$ul['other_days'],
            (int)$ul['count'],
            (float)$ul['total_days'],
        ];
    }
    $sumRows[] = [
        'cells' => [
            'รวมทั้งหมด',
            count($userLeaveList) . ' คน',
            '',
            (float)$kpi['sick_days'],
            (float)$kpi['biz_days'],
            $totalVacDays,
            $totalOtherOnlyDays,
            (int)$kpi['total_count'],
            (float)$kpi['total_days'],
        ],
        'style' => 4,
    ];

    $detailRows = [];
    foreach ($leaves as $lv) {
        $detailRows[] = [
            $lv['start_date'],
            $lv['end_date'],
            (float)$lv['total_days'],
            $lv['user_id'],
            $lv['user_name'],
            $lv['effective_role'] ?: 'ไม่ระบุ Profile',
            $lv['leave_type'],
            $lv['reason'] ?: '-',
            $lv['created_at'],
        ];
    }

    outputXlsxDownload($filename, [
        [
            'name'    => 'สรุปยอดลารายบุคคล',
            'title'   => "รายงานสรุปยอดวันลารายบุคคล ช่วง {$periodText} (ส่งออกเมื่อ " . date('d/m/Y H:i') . " น.)",
            'headers' => [
                'รหัสพนักงาน', 'ชื่อ-นามสกุล', 'Profile',
                'ลาป่วย (วัน)', 'ลากิจ (วัน)', 'ลาพักร้อน (วัน)', 'ลาอื่นๆ (วัน)',
                'รวมจำนวนครั้ง', 'รวมจำนวนวันลา',
            ],
            'rows' => $sumRows,
            'include_signatures' => true,
        ],
        [
            'name'    => 'รายการบันทึกการลา',
            'title'   => "รายละเอียดการบันทึกการลา ช่วง {$periodText}",
            'headers' => [
                'วันที่เริ่มลา', 'วันที่สิ้นสุด', 'จำนวนวัน', 'รหัสพนักงาน',
                'ชื่อ-นามสกุล', 'Profile', 'ประเภทการลา', 'เหตุผล / หมายเหตุ', 'วันที่บันทึก',
            ],
            'rows' => $detailRows,
            'include_signatures' => true,
        ],
    ]);
}

$leaveExportUrl = 'leaves.php?' . http_build_query([
    'date_from'  => $date_from,
    'date_to'    => $date_to,
    'role'       => $filter_role,
    'leave_type' => $filter_type,
    'q'          => $search_q,
    'export'     => 'excel',
]);

// ค่าเริ่มต้นในฟอร์ม (รองรับโหมดแก้ไข)
$formUserPick   = '__manual__';
$formManualUid  = '';
$formManualName = '';
$formManualRole = $validRoles[0] ?? 'ครู';
$formType       = 'ลาป่วย';
$formStart      = $today;
$formEnd        = $today;
$formDayMode    = 'full';
$formReason     = '';

if ($editRow) {
    if (isset($registeredUsers[$editRow['user_id']])) {
        $formUserPick = $editRow['user_id'];
    } else {
        $formUserPick   = '__manual__';
        $formManualUid  = $editRow['user_id'];
        $formManualName = $editRow['user_name'];
        $formManualRole = $editRow['role'] ?: ($validRoles[0] ?? 'ครู');
    }
    $formType    = $editRow['leave_type'];
    $formStart   = $editRow['start_date'];
    $formEnd     = $editRow['end_date'];
    $formDayMode = ((float)$editRow['total_days'] === 0.5) ? 'half' : 'full';
    $formReason  = $editRow['reason'] ?? '';
} elseif (!empty($registeredUsers)) {
    $formUserPick = '';
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>บันทึกการลา / ลาป่วย / ลากิจ - Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body { background-color: #f4f6f9; font-family: 'Prompt', sans-serif; }
        .card-header { font-weight: 600; }
    </style>
</head>
<body class="pb-5">
    <?php renderAdminNavbar('leaves'); ?>

    <div class="container">
        <?php if ($msg): ?>
            <div class="alert alert-<?= $msg_type ?> alert-dismissible fade show shadow-sm" role="alert">
                <?= htmlspecialchars($msg) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <!-- การ์ด KPI สรุปการลา -->
        <div class="row g-3 mb-4">
            <div class="col-6 col-lg-3">
                <div class="card shadow-sm border-0 border-start border-4 border-primary h-100">
                    <div class="card-body">
                        <div class="text-muted small">📝 การลาทั้งหมด</div>
                        <div class="fs-2 fw-bold text-primary"><?= formatLeaveDays($kpi['total_days']) ?> <span class="fs-6 fw-normal">วัน</span></div>
                        <div class="small text-muted"><?= $kpi['total_count'] ?> รายการ</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="card shadow-sm border-0 border-start border-4 border-danger h-100">
                    <div class="card-body">
                        <div class="text-danger small fw-semibold">🤒 ลาป่วย</div>
                        <div class="fs-2 fw-bold text-danger"><?= formatLeaveDays($kpi['sick_days']) ?> <span class="fs-6 fw-normal">วัน</span></div>
                        <div class="small text-muted"><?= $kpi['sick_count'] ?> รายการ</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="card shadow-sm border-0 border-start border-4 border-warning h-100">
                    <div class="card-body">
                        <div class="text-warning-emphasis small fw-semibold">📋 ลากิจ</div>
                        <div class="fs-2 fw-bold text-dark"><?= formatLeaveDays($kpi['biz_days']) ?> <span class="fs-6 fw-normal">วัน</span></div>
                        <div class="small text-muted"><?= $kpi['biz_count'] ?> รายการ</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="card shadow-sm border-0 border-start border-4 border-info h-100">
                    <div class="card-body">
                        <div class="text-info-emphasis small fw-semibold">🏖️ ลาพักร้อน / อื่นๆ</div>
                        <div class="fs-2 fw-bold text-info"><?= formatLeaveDays($kpi['other_days']) ?> <span class="fs-6 fw-normal">วัน</span></div>
                        <div class="small text-muted"><?= $kpi['other_count'] ?> รายการ</div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-4">
            <!-- ฟอร์มบันทึกการลา -->
            <div class="col-lg-4">
                <div class="card shadow-sm border-0">
                    <div class="card-header <?= $editRow ? 'bg-warning text-dark' : 'bg-primary text-white' ?> d-flex justify-content-between align-items-center">
                        <span><?= $editRow ? '✏️ แก้ไขบันทึกการลา #' . $editRow['id'] : '➕ บันทึกการลา / ลาป่วย / ลากิจ' ?></span>
                        <?php if ($editRow): ?>
                            <a href="leaves.php" class="btn btn-sm btn-light">ยกเลิก</a>
                        <?php endif; ?>
                    </div>
                    <div class="card-body">
                        <form method="POST" action="leaves.php">
                            <input type="hidden" name="action_save_leave" value="1">
                            <input type="hidden" name="edit_id" value="<?= $editRow ? (int)$editRow['id'] : 0 ?>">

                            <div class="mb-3">
                                <label class="form-label fw-semibold">เลือกพนักงาน</label>
                                <select name="user_pick" id="user_pick" class="form-select" required>
                                    <?php if (!empty($registeredUsers)): ?>
                                        <option value="" <?= $formUserPick === '' ? 'selected' : '' ?> disabled>-- เลือกพนักงาน --</option>
                                        <?php foreach ($registeredUsers as $u): ?>
                                            <option value="<?= htmlspecialchars($u['user_id']) ?>" <?= $formUserPick === $u['user_id'] ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($u['user_id'] . ' - ' . $u['user_name'] . ' (' . ($u['role'] ?: 'ไม่ระบุ Profile') . ')') ?>
                                            </option>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                    <option value="__manual__" <?= $formUserPick === '__manual__' ? 'selected' : '' ?>>
                                        ✏️ กรอกข้อมูลพนักงานเอง
                                    </option>
                                </select>
                            </div>

                            <div id="manual_user_box" class="border rounded p-2 mb-3 bg-light" style="<?= $formUserPick === '__manual__' ? '' : 'display:none;' ?>">
                                <div class="mb-2">
                                    <label class="form-label small fw-semibold mb-1">รหัสพนักงาน (User ID)</label>
                                    <input type="text" name="manual_user_id" id="manual_user_id" value="<?= htmlspecialchars($formManualUid) ?>" class="form-control form-control-sm" placeholder="เช่น EMP001">
                                </div>
                                <div class="mb-2">
                                    <label class="form-label small fw-semibold mb-1">ชื่อ-นามสกุล</label>
                                    <input type="text" name="manual_user_name" id="manual_user_name" value="<?= htmlspecialchars($formManualName) ?>" class="form-control form-control-sm" placeholder="เช่น คุณสมชาย ใจดี">
                                </div>
                                <div>
                                    <label class="form-label small fw-semibold mb-1">Profile</label>
                                    <select name="manual_role" class="form-select form-select-sm">
                                        <?php foreach ($validRoles as $rName): ?>
                                            <option value="<?= htmlspecialchars($rName) ?>" <?= $formManualRole === $rName ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($rName) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-semibold">ประเภทการลา</label>
                                <select name="leave_type" class="form-select" required>
                                    <?php foreach (LEAVE_TYPES as $lt): ?>
                                        <option value="<?= htmlspecialchars($lt) ?>" <?= $formType === $lt ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($lt) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="row g-2 mb-3">
                                <div class="col-6">
                                    <label class="form-label fw-semibold small">วันที่เริ่มลา</label>
                                    <input type="date" name="start_date" id="start_date" value="<?= htmlspecialchars($formStart) ?>" class="form-control" required>
                                </div>
                                <div class="col-6">
                                    <label class="form-label fw-semibold small">วันที่สิ้นสุด</label>
                                    <input type="date" name="end_date" id="end_date" value="<?= htmlspecialchars($formEnd) ?>" class="form-control" required>
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-semibold small">ระยะเวลา</label>
                                <div class="d-flex align-items-center justify-content-between gap-2">
                                    <select name="day_mode" id="day_mode" class="form-select form-select-sm">
                                        <option value="full" <?= $formDayMode === 'full' ? 'selected' : '' ?>>เต็มวัน</option>
                                        <option value="half" <?= $formDayMode === 'half' ? 'selected' : '' ?>>ครึ่งวัน (0.5 วัน - ใช้เมื่อลา 1 วัน)</option>
                                    </select>
                                    <span id="days_preview" class="badge bg-primary fs-6 text-nowrap">1 วัน</span>
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-semibold">เหตุผล / หมายเหตุ</label>
                                <textarea name="reason" rows="3" class="form-control" placeholder="ระบุอาการป่วย เหตุผลลากิจ หรือรายละเอียดเพิ่มเติม..."><?= htmlspecialchars($formReason) ?></textarea>
                            </div>

                            <button type="submit" class="btn <?= $editRow ? 'btn-warning' : 'btn-primary' ?> w-100 fw-bold">
                                <?= $editRow ? '💾 บันทึกการแก้ไข' : '💾 บันทึกข้อมูลการลา' ?>
                            </button>
                        </form>
                    </div>
                </div>
            </div>

            <!-- ฝั่งขวา: ตัวกรอง + สรุปรายบุคคล + ตารางประวัติการลา -->
            <div class="col-lg-8">
                <!-- ตัวกรอง -->
                <div class="card shadow-sm border-0 mb-4">
                    <div class="card-body">
                        <form method="GET" class="row g-2 align-items-end">
                            <div class="col-md-3">
                                <label class="form-label small fw-semibold mb-1">ตั้งแต่วันที่</label>
                                <input type="date" name="date_from" value="<?= htmlspecialchars($date_from) ?>" class="form-control form-control-sm">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-semibold mb-1">ถึงวันที่</label>
                                <input type="date" name="date_to" value="<?= htmlspecialchars($date_to) ?>" class="form-control form-control-sm">
                            </div>
                            <div class="col-md-2">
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
                            <div class="col-md-2">
                                <label class="form-label small fw-semibold mb-1">ประเภทการลา</label>
                                <select name="leave_type" class="form-select form-select-sm">
                                    <option value="">ทั้งหมด</option>
                                    <?php foreach (LEAVE_TYPES as $lt): ?>
                                        <option value="<?= htmlspecialchars($lt) ?>" <?= $filter_type === $lt ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($lt) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-2 d-flex gap-1">
                                <button type="submit" class="btn btn-primary btn-sm flex-grow-1 fw-bold">🔍 ค้นหา</button>
                                <a href="leaves.php" class="btn btn-outline-secondary btn-sm">รีเซ็ต</a>
                            </div>
                            <div class="col-md-6">
                                <input type="text" name="q" value="<?= htmlspecialchars($search_q) ?>" class="form-control form-control-sm" placeholder="ค้นหาชื่อ, รหัสพนักงาน หรือเหตุผลการลา...">
                            </div>
                            <div class="col-md-6 d-flex flex-wrap gap-1 align-items-center small justify-content-md-end">
                                <span class="text-muted">ช่วงด่วน:</span>
                                <a href="leaves.php?range=today" class="btn btn-outline-secondary btn-sm py-0">วันนี้</a>
                                <a href="leaves.php?range=month" class="btn btn-outline-secondary btn-sm py-0">เดือนนี้</a>
                                <a href="leaves.php?range=year" class="btn btn-outline-secondary btn-sm py-0">ปีนี้</a>
                                <a href="leaves.php?range=all" class="btn btn-outline-secondary btn-sm py-0">ทั้งหมด</a>
                                <a href="<?= htmlspecialchars($leaveExportUrl) ?>" class="btn btn-success btn-sm py-0 fw-bold ms-1">📥 ส่งออก Excel (.xlsx)</a>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- สรุปยอดวันลารายบุคคล -->
                <div class="card shadow-sm border-0 mb-4">
                    <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center">
                        <span>👥 สรุปยอดวันลารายบุคคล</span>
                        <span class="badge bg-light text-dark"><?= count($userLeaveList) ?> คน</span>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th>พนักงาน</th>
                                        <th>Profile</th>
                                        <th class="text-center">ลาป่วย</th>
                                        <th class="text-center">ลากิจ</th>
                                        <th class="text-center">ลาพักร้อน</th>
                                        <th class="text-center">ลาอื่นๆ</th>
                                        <th class="text-center">รวมทั้งหมด</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($userLeaveList)): ?>
                                        <tr><td colspan="7" class="text-center text-muted py-3">ยังไม่มีบันทึกการลาในช่วงที่เลือก</td></tr>
                                    <?php else: foreach ($userLeaveList as $ul): ?>
                                        <tr>
                                            <td>
                                                <strong><?= htmlspecialchars($ul['user_name']) ?></strong>
                                                <small class="text-muted d-block"><?= htmlspecialchars($ul['user_id']) ?></small>
                                            </td>
                                            <td><?= getRoleBadgeHtml($ul['role']) ?></td>
                                            <td class="text-center text-danger fw-semibold"><?= formatLeaveDays($ul['sick_days']) ?> วัน</td>
                                            <td class="text-center text-warning-emphasis fw-semibold"><?= formatLeaveDays($ul['biz_days']) ?> วัน</td>
                                            <td class="text-center text-info-emphasis"><?= formatLeaveDays($ul['vac_days']) ?> วัน</td>
                                            <td class="text-center text-secondary"><?= formatLeaveDays($ul['other_days']) ?> วัน</td>
                                            <td class="text-center"><span class="badge bg-primary"><?= formatLeaveDays($ul['total_days']) ?> วัน (<?= $ul['count'] ?> ครั้ง)</span></td>
                                        </tr>
                                    <?php endforeach; endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- ตารางรายการบันทึกการลาทั้งหมด -->
                <div class="card shadow-sm border-0">
                    <div class="card-header bg-success text-white d-flex justify-content-between align-items-center">
                        <span>📋 รายการบันทึกการลาทั้งหมด</span>
                        <span class="badge bg-light text-success"><?= count($leaves) ?> รายการ</span>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-striped table-hover align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th>วันที่ลา</th>
                                        <th>จำนวน</th>
                                        <th>พนักงาน</th>
                                        <th>Profile</th>
                                        <th>ประเภท</th>
                                        <th>เหตุผล / หมายเหตุ</th>
                                        <th>จัดการ</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($leaves)): ?>
                                        <tr><td colspan="7" class="text-center text-muted py-4">ไม่พบรายการบันทึกการลา</td></tr>
                                    <?php else: foreach ($leaves as $lv): ?>
                                        <tr>
                                            <td class="text-nowrap small fw-semibold">
                                                <?= htmlspecialchars($lv['start_date']) ?>
                                                <?php if ($lv['end_date'] !== $lv['start_date']): ?>
                                                    <br><span class="text-muted">ถึง <?= htmlspecialchars($lv['end_date']) ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-nowrap">
                                                <span class="badge bg-light text-dark border"><?= formatLeaveDays($lv['total_days']) ?> วัน</span>
                                            </td>
                                            <td>
                                                <strong><?= htmlspecialchars($lv['user_name']) ?></strong><br>
                                                <small class="text-muted">(<?= htmlspecialchars($lv['user_id']) ?>)</small>
                                            </td>
                                            <td><?= getRoleBadgeHtml($lv['effective_role']) ?></td>
                                            <td class="text-nowrap"><?= getLeaveTypeBadgeHtml($lv['leave_type']) ?></td>
                                            <td class="small"><?= nl2br(htmlspecialchars($lv['reason'] ?: '-')) ?></td>
                                            <td class="text-nowrap">
                                                <a href="leaves.php?edit=<?= (int)$lv['id'] ?>" class="btn btn-outline-primary btn-sm">แก้ไข</a>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('ยืนยันลบรายการลานี้?');">
                                                    <input type="hidden" name="action_delete_leave" value="1">
                                                    <input type="hidden" name="leave_id" value="<?= (int)$lv['id'] ?>">
                                                    <button type="submit" class="btn btn-outline-danger btn-sm">ลบ</button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        const userPick = document.getElementById('user_pick');
        const manualBox = document.getElementById('manual_user_box');
        const manualUid = document.getElementById('manual_user_id');
        const manualName = document.getElementById('manual_user_name');
        const startInput = document.getElementById('start_date');
        const endInput = document.getElementById('end_date');
        const dayMode = document.getElementById('day_mode');
        const daysPreview = document.getElementById('days_preview');

        function toggleManual() {
            const isManual = userPick.value === '__manual__';
            manualBox.style.display = isManual ? '' : 'none';
            manualUid.required = isManual;
            manualName.required = isManual;
        }

        function updateDaysPreview() {
            if (!startInput.value || !endInput.value) return;
            if (endInput.value < startInput.value) {
                endInput.value = startInput.value;
            }
            const d1 = new Date(startInput.value + 'T00:00:00');
            const d2 = new Date(endInput.value + 'T00:00:00');
            const diff = Math.round((d2 - d1) / 86400000) + 1;
            if (diff === 1) {
                dayMode.disabled = false;
                daysPreview.textContent = (dayMode.value === 'half' ? '0.5' : '1') + ' วัน';
            } else {
                dayMode.value = 'full';
                dayMode.disabled = true;
                daysPreview.textContent = diff + ' วัน';
            }
        }

        userPick.addEventListener('change', toggleManual);
        startInput.addEventListener('change', updateDaysPreview);
        endInput.addEventListener('change', updateDaysPreview);
        dayMode.addEventListener('change', updateDaysPreview);
        toggleManual();
        updateDaysPreview();
    </script>
</body>
</html>
