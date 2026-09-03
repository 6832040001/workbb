<?php
require_once 'db.php';

$msg = "";
$msg_type = "success";

// การจัดการ Form Submit จาก Admin
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action_register'])) {
        $user_id   = trim($_POST['user_id']);
        $user_name = trim($_POST['user_name']);
        $device_id = trim($_POST['device_id']);

        if (!empty($user_id) && !empty($user_name) && !empty($device_id)) {
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO users_devices (user_id, user_name, device_id)
                    VALUES (:user_id, :user_name, :device_id)
                    ON DUPLICATE KEY UPDATE
                        user_id = VALUES(user_id),
                        user_name = VALUES(user_name)
                ");
                $stmt->execute([
                    ':user_id'   => $user_id,
                    ':user_name' => $user_name,
                    ':device_id' => $device_id
                ]);
                $msg = "ลงทะเบียน/อัปเดตเครื่องให้พนักงาน $user_name เรียบร้อยแล้ว!";
            } catch (PDOException $e) {
                $msg = "เกิดข้อผิดพลาด: " . $e->getMessage();
                $msg_type = "danger";
            }
        }
    } elseif (isset($_POST['action_delete_device'])) {
        $delete_id = intval($_POST['device_db_id']);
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

// ดึงประวัติการลงเวลาทั้งหมด
$stmt_logs = $pdo->query("SELECT * FROM attendance_logs ORDER BY created_at DESC LIMIT 100");
$logs = $stmt_logs->fetchAll();
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - ระบบจัดการลงเวลาและอุปกรณ์พนักงาน</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background-color: #f8f9fa; font-family: 'Prompt', sans-serif; }
        .card-header { font-weight: bold; }
    </style>
</head>
<body class="py-4">
    <div class="container">
        <h2 class="mb-4 text-primary font-weight-bold">🛠️ Admin Management Dashboard</h2>

        <?php if ($msg): ?>
            <div class="alert alert-<?= $msg_type ?> alert-dismissible fade show" role="alert">
                <?= htmlspecialchars($msg) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <div class="row g-4">
            <!-- ฟอร์มลงทะเบียน Device ID -->
            <div class="col-lg-4">
                <div class="card shadow-sm border-0">
                    <div class="card-header bg-primary text-white">
                        ➕ ลงทะเบียน/อนุมัติอุปกรณ์พนักงาน
                    </div>
                    <div class="card-body">
                        <form method="POST">
                            <input type="hidden" name="action_register" value="1">

                            <div class="mb-3">
                                <label class="form-label font-weight-bold">Device ID พนักงาน</label>
                                <input type="text" name="device_id" class="form-control" placeholder="วาง Device ID จากแอปมือถือ" required>
                                <div class="form-text">ก๊อปปี้ Device ID จากแอปพนักงานมากรอกลงในช่องนี้</div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label font-weight-bold">รหัสพนักงาน (User ID)</label>
                                <input type="text" name="user_id" class="form-control" placeholder="เช่น EMP001" required>
                            </div>

                            <div class="mb-3">
                                <label class="form-label font-weight-bold">ชื่อ-นามสกุล พนักงาน</label>
                                <input type="text" name="user_name" class="form-control" placeholder="เช่น คุณสมชาย ใจดี" required>
                            </div>

                            <button type="submit" class="btn btn-primary w-100 fw-bold">บันทึกและอนุมัติเครื่อง</button>
                        </form>
                    </div>
                </div>
            </div>

            <!-- ตารางรายการอุปกรณ์ที่ได้รับการอนุมัติ -->
            <div class="col-lg-8">
                <div class="card shadow-sm border-0">
                    <div class="card-header bg-success text-white">
                        📱 รายชื่ออุปกรณ์พนักงานที่ได้รับการอนุมัติ (Registered Devices)
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th>ID</th>
                                        <th>รหัสพนักงาน</th>
                                        <th>ชื่อ-นามสกุล</th>
                                        <th>Device ID</th>
                                        <th>วันที่ลงทะเบียน</th>
                                        <th>จัดการ</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($devices)): ?>
                                        <tr><td colspan="6" class="text-center text-muted py-4">ยังไม่มีอุปกรณ์ที่ได้รับการอนุมัติ</td></tr>
                                    <?php else: foreach ($devices as $dev): ?>
                                        <tr>
                                            <td><?= $dev['id'] ?></td>
                                            <td><span class="badge bg-secondary"><?= htmlspecialchars($dev['user_id']) ?></span></td>
                                            <td class="fw-bold"><?= htmlspecialchars($dev['user_name']) ?></td>
                                            <td><code class="text-danger"><?= htmlspecialchars($dev['device_id']) ?></code></td>
                                            <td><?= $dev['created_at'] ?></td>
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
                    <div class="card-header bg-dark text-white">
                        📋 รายงานประวัติการลงเวลาเข้า-ออกงาน (Attendance Logs)
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-striped align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th>#</th>
                                        <th>เวลาลงบันทึก</th>
                                        <th>พนักงาน</th>
                                        <th>ประเภท</th>
                                        <th>ระยะห่าง</th>
                                        <th>พิกัด GPS</th>
                                        <th>Device ID</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($logs)): ?>
                                        <tr><td colspan="7" class="text-center text-muted py-4">ยังไม่มีประวัติการลงเวลาในระบบ</td></tr>
                                    <?php else: foreach ($logs as $log): ?>
                                        <tr>
                                            <td><?= $log['id'] ?></td>
                                            <td><?= $log['created_at'] ?></td>
                                            <td>
                                                <strong><?= htmlspecialchars($log['user_name']) ?></strong><br>
                                                <small class="text-muted">(<?= htmlspecialchars($log['user_id']) ?>)</small>
                                            </td>
                                            <td>
                                                <?php if ($log['type'] === 'CHECK_IN'): ?>
                                                    <span class="badge bg-success">เข้างาน (Check In)</span>
                                                <?php else: ?>
                                                    <span class="badge bg-danger">ออกงาน (Check Out)</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= number_format($log['distance_meters'], 1) ?> เมตร</td>
                                            <td>
                                                <a href="https://maps.google.com/?q=<?= $log['latitude'] ?>,<?= $log['longitude'] ?>" target="_blank" class="btn btn-sm btn-outline-primary">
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