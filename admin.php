<?php
require_once 'db.php';
require_once 'helpers.php';

ensureRoleSchema($pdo);
$roleSchedules = getRoleSchedules($pdo);
$validRoles = array_keys($roleSchedules);

$msg = "";
$msg_type = "success";

// การจัดการ Form Submit จาก Admin
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action_register'])) {
        $user_id   = trim($_POST['user_id'] ?? '');
        $user_name = trim($_POST['user_name'] ?? '');
        $role      = trim($_POST['role'] ?? '');
        $device_id = trim($_POST['device_id'] ?? '');

        if (!in_array($role, $validRoles, true)) {
            $msg = "กรุณาเลือกยศพนักงานให้ถูกต้อง";
            $msg_type = "danger";
        } elseif (!empty($user_id) && !empty($user_name) && !empty($device_id)) {
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO users_devices (user_id, user_name, role, device_id)
                    VALUES (:user_id, :user_name, :role, :device_id)
                    ON DUPLICATE KEY UPDATE
                        user_id = VALUES(user_id),
                        user_name = VALUES(user_name),
                        role = VALUES(role)
                ");
                $stmt->execute([
                    ':user_id'   => $user_id,
                    ':user_name' => $user_name,
                    ':role'      => $role,
                    ':device_id' => $device_id
                ]);
                $msg = "ลงทะเบียน/อัปเดตเครื่องให้พนักงาน {$user_name} (ยศ: {$role}) เรียบร้อยแล้ว!";
            } catch (PDOException $e) {
                $msg = "เกิดข้อผิดพลาด: " . $e->getMessage();
                $msg_type = "danger";
            }
        }
    } elseif (isset($_POST['action_update_role'])) {
        $device_db_id = intval($_POST['device_db_id'] ?? 0);
        $new_role     = trim($_POST['new_role'] ?? '');
        if ($device_db_id > 0 && in_array($new_role, $validRoles, true)) {
            try {
                $stmt = $pdo->prepare("UPDATE users_devices SET role = :role WHERE id = :id");
                $stmt->execute([
                    ':role' => $new_role,
                    ':id'   => $device_db_id
                ]);
                $msg = "อัปเดตยศพนักงานเป็น \"{$new_role}\" เรียบร้อยแล้ว";
            } catch (PDOException $e) {
                $msg = "เกิดข้อผิดพลาด: " . $e->getMessage();
                $msg_type = "danger";
            }
        } else {
            $msg = "ข้อมูลยศไม่ถูกต้อง";
            $msg_type = "danger";
        }
    } elseif (isset($_POST['action_save_schedules'])) {
        $postedSchedules = $_POST['schedules'] ?? [];
        try {
            $stmt = $pdo->prepare("
                INSERT INTO role_schedules (role_name, check_in_time, check_out_time)
                VALUES (:role_name, :check_in_time, :check_out_time)
                ON DUPLICATE KEY UPDATE
                    check_in_time = VALUES(check_in_time),
                    check_out_time = VALUES(check_out_time)
            ");
            $updatedCount = 0;
            foreach ($validRoles as $roleName) {
                if (!isset($postedSchedules[$roleName])) {
                    continue;
                }
                $inTime  = normalizeTimeString($postedSchedules[$roleName]['check_in_time'] ?? '');
                $outTime = normalizeTimeString($postedSchedules[$roleName]['check_out_time'] ?? '');
                if ($inTime !== null && $outTime !== null) {
                    $stmt->execute([
                        ':check_in_time'  => $inTime,
                        ':check_out_time' => $outTime,
                        ':role_name'      => $roleName,
                    ]);
                    $updatedCount++;
                }
            }
            $roleSchedules = getRoleSchedules($pdo);
            if ($updatedCount > 0) {
                $msg = "บันทึกเวลาเข้างาน-ออกงานของทั้ง {$updatedCount} ยศเรียบร้อยแล้ว! (มีผลทันทีกับการคำนวณคนเข้างานสาย)";
            } else {
                $msg = "ไม่พบข้อมูลเวลาที่ถูกต้องสำหรับบันทึก กรุณาตรวจสอบรูปแบบเวลาอีกครั้ง";
                $msg_type = "warning";
            }
        } catch (PDOException $e) {
            $msg = "เกิดข้อผิดพลาดในการบันทึกตารางเวลา: " . $e->getMessage();
            $msg_type = "danger";
        }
    } elseif (isset($_POST['action_delete_device'])) {
        $delete_id = intval($_POST['device_db_id'] ?? 0);
        try {
            $stmt = $pdo->prepare("DELETE FROM users_devices WHERE id = :id");
            $stmt->execute([':id' => $delete_id]);
            $msg = "ยกเลิกการลงทะเบียนเครื่องเรียบร้อยแล้ว";
        } catch (PDOException $e) {
            $msg = "เกิดข้อผิดพลาด: " . $e->getMessage();
            $msg_type = "danger";
        }
    }
}

// ดึงข้อมูลอุปกรณ์ที่ลงทะเบียนแล้ว
$stmt_devices = $pdo->query("SELECT * FROM users_devices ORDER BY id DESC");
$devices = $stmt_devices->fetchAll();

// สร้างแผนที่ user_id -> ยศล่าสุด (fallback กรณี log เก่าใช้เครื่องอื่น)
$userRoleFallback = [];
foreach ($devices as $devRow) {
    if (!isset($userRoleFallback[$devRow['user_id']])) {
        $userRoleFallback[$devRow['user_id']] = $devRow['role'] ?? '';
    }
}

// ดึงประวัติการลงเวลาทั้งหมดพร้อมยศปัจจุบันจาก users_devices
$stmt_logs = $pdo->query("
    SELECT
        al.*,
        COALESCE(NULLIF(ud.role, ''), NULLIF(al.role, ''), '') AS effective_role
    FROM attendance_logs al
    LEFT JOIN users_devices ud ON ud.device_id = al.device_id
    ORDER BY al.created_at DESC
    LIMIT 100
");
$logs = $stmt_logs->fetchAll();
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - ระบบจัดการลงเวลาและอุปกรณ์พนักงาน</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body { background-color: #f4f6f9; font-family: 'Prompt', sans-serif; }
        .card-header { font-weight: 600; }
    </style>
</head>
<body class="pb-5">
    <?php renderAdminNavbar('admin'); ?>

    <div class="container">
        <?php if ($msg): ?>
            <div class="alert alert-<?= $msg_type ?> alert-dismissible fade show shadow-sm" role="alert">
                <?= htmlspecialchars($msg) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <div class="row g-4">
            <!-- ฟอร์มลงทะเบียน Device ID + เลือกยศ -->
            <div class="col-lg-5">
                <div class="card shadow-sm border-0 h-100">
                    <div class="card-header bg-primary text-white">
                        ➕ ลงทะเบียน/อนุมัติอุปกรณ์พนักงาน
                    </div>
                    <div class="card-body">
                        <form method="POST">
                            <input type="hidden" name="action_register" value="1">

                            <div class="mb-3">
                                <label class="form-label fw-semibold">Device ID พนักงาน</label>
                                <input type="text" name="device_id" class="form-control" placeholder="วาง Device ID จากแอปมือถือ" required>
                                <div class="form-text">ก๊อปปี้ Device ID จากแอปพนักงานมากรอกลงในช่องนี้</div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-semibold">รหัสพนักงาน (User ID)</label>
                                <input type="text" name="user_id" class="form-control" placeholder="เช่น EMP001" required>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-semibold">ชื่อ-นามสกุล พนักงาน</label>
                                <input type="text" name="user_name" class="form-control" placeholder="เช่น คุณสมชาย ใจดี" required>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-semibold">ยศ / ตำแหน่ง</label>
                                <select name="role" class="form-select" required>
                                    <option value="" disabled selected>-- เลือกยศ / ตำแหน่ง --</option>
                                    <?php foreach ($roleSchedules as $rName => $sched): ?>
                                        <option value="<?= htmlspecialchars($rName) ?>">
                                            <?= htmlspecialchars($rName) ?> (เข้า <?= formatTimeShort($sched['check_in_time']) ?> - ออก <?= formatTimeShort($sched['check_out_time']) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <button type="submit" class="btn btn-primary w-100 fw-bold">บันทึกและอนุมัติเครื่อง</button>
                        </form>
                    </div>
                </div>
            </div>

            <!-- ตั้งค่าเวลาเข้างาน-ออกงาน ของแต่ละยศ -->
            <div class="col-lg-7">
                <div class="card shadow-sm border-0 h-100">
                    <div class="card-header bg-warning text-dark d-flex justify-content-between align-items-center">
                        <span>⏰ กำหนดเวลาเข้างาน - ออกงาน ของแต่ละยศ</span>
                        <small class="text-dark opacity-75">แก้ไขได้ตลอดเวลา</small>
                    </div>
                    <div class="card-body">
                        <form method="POST">
                            <input type="hidden" name="action_save_schedules" value="1">
                            <div class="table-responsive">
                                <table class="table table-bordered align-middle mb-3">
                                    <thead class="table-light">
                                        <tr>
                                            <th>ยศ / ตำแหน่ง</th>
                                            <th style="width: 155px;">เวลาเข้างาน</th>
                                            <th style="width: 155px;">เวลาออกงาน</th>
                                            <th class="text-center">ค่าที่บันทึก (24 ชม.)</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($roleSchedules as $rName => $sched): ?>
                                            <tr>
                                                <td><?= getRoleBadgeHtml($rName) ?></td>
                                                <td>
                                                    <input
                                                        type="time"
                                                        name="schedules[<?= htmlspecialchars($rName) ?>][check_in_time]"
                                                        value="<?= htmlspecialchars(formatTimeShort($sched['check_in_time'])) ?>"
                                                        class="form-control form-control-sm"
                                                        required
                                                    >
                                                </td>
                                                <td>
                                                    <input
                                                        type="time"
                                                        name="schedules[<?= htmlspecialchars($rName) ?>][check_out_time]"
                                                        value="<?= htmlspecialchars(formatTimeShort($sched['check_out_time'])) ?>"
                                                        class="form-control form-control-sm"
                                                        required
                                                    >
                                                </td>
                                                <td class="text-center text-nowrap small fw-semibold text-primary">
                                                    <?= formatTimeShort($sched['check_in_time']) ?> - <?= formatTimeShort($sched['check_out_time']) ?> น.
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <small class="text-muted">
                                    * หากพนักงานลงเวลาเข้างานหลังเวลาที่กำหนด ระบบจะนับว่า <strong>เข้างานสาย</strong> อัตโนมัติ
                                </small>
                                <button type="submit" class="btn btn-warning fw-bold px-4">
                                    💾 บันทึกเวลาเข้า-ออกงานทั้งหมด
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <!-- ตารางรายการอุปกรณ์ที่ได้รับการอนุมัติ -->
        <div class="row mt-4">
            <div class="col-12">
                <div class="card shadow-sm border-0">
                    <div class="card-header bg-success text-white d-flex justify-content-between align-items-center">
                        <span>📱 รายชื่ออุปกรณ์พนักงานที่ได้รับการอนุมัติ (Registered Devices)</span>
                        <span class="badge bg-light text-success"><?= count($devices) ?> เครื่อง</span>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th>ID</th>
                                        <th>รหัสพนักงาน</th>
                                        <th>ชื่อ-นามสกุล</th>
                                        <th>ยศ / ตำแหน่ง (เปลี่ยนได้)</th>
                                        <th>เวลางานตามยศ</th>
                                        <th>Device ID</th>
                                        <th>วันที่ลงทะเบียน</th>
                                        <th>จัดการ</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($devices)): ?>
                                        <tr><td colspan="8" class="text-center text-muted py-4">ยังไม่มีอุปกรณ์ที่ได้รับการอนุมัติ</td></tr>
                                    <?php else: foreach ($devices as $dev):
                                        $devRole = $dev['role'] ?? '';
                                        $sched = $roleSchedules[$devRole] ?? null;
                                    ?>
                                        <tr>
                                            <td><?= $dev['id'] ?></td>
                                            <td><span class="badge bg-secondary"><?= htmlspecialchars($dev['user_id']) ?></span></td>
                                            <td class="fw-bold"><?= htmlspecialchars($dev['user_name']) ?></td>
                                            <td>
                                                <form method="POST" class="d-flex align-items-center gap-1">
                                                    <input type="hidden" name="action_update_role" value="1">
                                                    <input type="hidden" name="device_db_id" value="<?= $dev['id'] ?>">
                                                    <select name="new_role" class="form-select form-select-sm" style="width: auto; min-width: 140px;">
                                                        <?php foreach ($validRoles as $rName): ?>
                                                            <option value="<?= htmlspecialchars($rName) ?>" <?= $devRole === $rName ? 'selected' : '' ?>>
                                                                <?= htmlspecialchars($rName) ?>
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                    <button type="submit" class="btn btn-outline-primary btn-sm">บันทึก</button>
                                                </form>
                                            </td>
                                            <td>
                                                <?php if ($sched): ?>
                                                    <span class="text-nowrap small fw-semibold text-primary">
                                                        <?= formatTimeShort($sched['check_in_time']) ?> - <?= formatTimeShort($sched['check_out_time']) ?>
                                                    </span>
                                                <?php else: ?>
                                                    <span class="text-muted">-</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><code class="text-danger"><?= htmlspecialchars($dev['device_id']) ?></code></td>
                                            <td class="small text-muted"><?= $dev['created_at'] ?></td>
                                            <td>
                                                <form method="POST" onsubmit="return confirm('ยืนยันยกเลิกการอนุมัติเครื่องนี้?');">
                                                    <input type="hidden" name="action_delete_device" value="1">
                                                    <input type="hidden" name="device_db_id" value="<?= $dev['id'] ?>">
                                                    <button type="submit" class="btn btn-outline-danger btn-sm">ลบ/ยกเลิก</button>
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

        <!-- ตารางรายงานการลงเวลาทั้งหมด -->
        <div class="row mt-4">
            <div class="col-12">
                <div class="card shadow-sm border-0">
                    <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <span>📋 รายงานประวัติการลงเวลาเข้า-ออกงานล่าสุด (Attendance Logs)</span>
                        <a href="summary.php" class="btn btn-sm btn-info text-white fw-semibold">
                            📊 ไปหน้าสรุปเข้า-ออกงาน &amp; เช็กคนเข้าสาย →
                        </a>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-striped align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th>#</th>
                                        <th>เวลาลงบันทึก</th>
                                        <th>พนักงาน</th>
                                        <th>ยศ</th>
                                        <th>ประเภท</th>
                                        <th>สถานะเวลา</th>
                                        <th>ระยะห่าง</th>
                                        <th>พิกัด GPS</th>
                                        <th>Device ID</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($logs)): ?>
                                        <tr><td colspan="9" class="text-center text-muted py-4">ยังไม่มีประวัติการลงเวลาในระบบ</td></tr>
                                    <?php else: foreach ($logs as $log):
                                        $effRole = $log['effective_role'] ?? '';
                                        if ($effRole === '' && isset($userRoleFallback[$log['user_id']])) {
                                            $effRole = $userRoleFallback[$log['user_id']];
                                        }
                                        $sched = $roleSchedules[$effRole] ?? null;
                                    ?>
                                        <tr>
                                            <td><?= $log['id'] ?></td>
                                            <td class="text-nowrap"><?= $log['created_at'] ?></td>
                                            <td>
                                                <strong><?= htmlspecialchars($log['user_name']) ?></strong><br>
                                                <small class="text-muted">(<?= htmlspecialchars($log['user_id']) ?>)</small>
                                            </td>
                                            <td><?= getRoleBadgeHtml($effRole) ?></td>
                                            <td>
                                                <?php if ($log['type'] === 'CHECK_IN'): ?>
                                                    <span class="badge bg-success">เข้างาน (Check In)</span>
                                                <?php else: ?>
                                                    <span class="badge bg-danger">ออกงาน (Check Out)</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($log['type'] === 'CHECK_IN'):
                                                    $eval = evaluateCheckInStatus($log['created_at'], $sched['check_in_time'] ?? null);
                                                ?>
                                                    <?php if ($eval['is_late']): ?>
                                                        <span class="badge bg-danger">⚠️ <?= htmlspecialchars($eval['label']) ?></span>
                                                    <?php elseif ($sched): ?>
                                                        <span class="badge bg-success">✅ ตรงเวลา</span>
                                                    <?php else: ?>
                                                        <span class="text-muted">-</span>
                                                    <?php endif; ?>
                                                <?php else:
                                                    $evalOut = evaluateCheckOutStatus($log['created_at'], $sched['check_out_time'] ?? null);
                                                ?>
                                                    <?php if ($evalOut['is_early']): ?>
                                                        <span class="badge bg-warning text-dark">⏳ <?= htmlspecialchars($evalOut['label']) ?></span>
                                                    <?php elseif ($sched): ?>
                                                        <span class="badge bg-secondary">ปกติ</span>
                                                    <?php else: ?>
                                                        <span class="text-muted">-</span>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= number_format($log['distance_meters'], 1) ?> เมตร</td>
                                            <td>
                                                <a href="https://maps.google.com/?q=<?= $log['latitude'] ?>,<?= $log['longitude'] ?>" target="_blank" class="btn btn-sm btn-outline-primary text-nowrap">
                                                    📍 <?= number_format($log['latitude'], 4) ?>, <?= number_format($log['longitude'], 4) ?>
                                                </a>
                                            </td>
                                            <td><code><?= htmlspecialchars($log['device_id']) ?></code></td>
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
</body>
</html>
