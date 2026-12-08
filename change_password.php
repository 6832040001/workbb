<?php
require_once 'db.php';
require_once 'helpers.php';

requireAdminAuth($pdo);

$msg = '';
$msg_type = 'success';
$adminId   = (int)($_SESSION['admin_id'] ?? 0);
$adminUser = $_SESSION['admin_username'] ?? 'Admin';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_change_password'])) {
    $currentPwd = $_POST['current_password'] ?? '';
    $newPwd     = $_POST['new_password'] ?? '';
    $confirmPwd = $_POST['confirm_password'] ?? '';

    if ($currentPwd === '' || $newPwd === '' || $confirmPwd === '') {
        $msg = 'กรุณากรอกข้อมูลให้ครบทุกช่อง';
        $msg_type = 'danger';
    } elseif (strlen($newPwd) < 4) {
        $msg = 'รหัสผ่านใหม่ต้องมีความยาวอย่างน้อย 4 ตัวอักษร';
        $msg_type = 'danger';
    } elseif ($newPwd !== $confirmPwd) {
        $msg = 'รหัสผ่านใหม่และการยืนยันรหัสผ่านไม่ตรงกัน';
        $msg_type = 'danger';
    } else {
        $stmt = $pdo->prepare("SELECT id, password_hash FROM admin_users WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $adminId]);
        $row = $stmt->fetch();

        if (!$row || !password_verify($currentPwd, $row['password_hash'])) {
            $msg = 'รหัสผ่านเดิมไม่ถูกต้อง';
            $msg_type = 'danger';
        } else {
            $stmtUpd = $pdo->prepare("UPDATE admin_users SET password_hash = :hash WHERE id = :id");
            $stmtUpd->execute([
                ':hash' => password_hash($newPwd, PASSWORD_DEFAULT),
                ':id'   => $adminId,
            ]);
            $msg = 'เปลี่ยนรหัสผ่านเรียบร้อยแล้ว! ใช้รหัสผ่านใหม่ในการเข้าสู่ระบบครั้งถัดไปได้ทันที';
            $msg_type = 'success';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>เปลี่ยนรหัสผ่านผู้ดูแลระบบ (Admin)</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body { background-color: #f4f6f9; font-family: 'Prompt', sans-serif; }
    </style>
</head>
<body class="pb-5">
    <?php renderAdminNavbar('password'); ?>

    <div class="container">
        <div class="row justify-content-center">
            <div class="col-md-6 col-lg-5">
                <div class="card shadow-sm border-0">
                    <div class="card-header bg-primary text-white fw-semibold">
                        🔑 เปลี่ยนรหัสผ่านผู้ดูแลระบบ
                    </div>
                    <div class="card-body p-4">
                        <?php if ($msg): ?>
                            <div class="alert alert-<?= $msg_type ?> alert-dismissible fade show" role="alert">
                                <?= htmlspecialchars($msg) ?>
                                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                            </div>
                        <?php endif; ?>

                        <form method="POST">
                            <input type="hidden" name="action_change_password" value="1">

                            <div class="mb-3">
                                <label class="form-label fw-semibold">ชื่อผู้ใช้</label>
                                <input type="text" class="form-control bg-light" value="<?= htmlspecialchars($adminUser) ?>" readonly>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-semibold">รหัสผ่านเดิม</label>
                                <input type="password" name="current_password" class="form-control" placeholder="กรอกรหัสผ่านปัจจุบัน" required>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-semibold">รหัสผ่านใหม่</label>
                                <input type="password" name="new_password" class="form-control" placeholder="อย่างน้อย 4 ตัวอักษร" minlength="4" required>
                            </div>

                            <div class="mb-4">
                                <label class="form-label fw-semibold">ยืนยันรหัสผ่านใหม่</label>
                                <input type="password" name="confirm_password" class="form-control" placeholder="กรอกรหัสผ่านใหม่อีกครั้ง" minlength="4" required>
                            </div>

                            <div class="d-flex gap-2">
                                <button type="submit" class="btn btn-primary fw-bold flex-grow-1">💾 บันทึกรหัสผ่านใหม่</button>
                                <a href="admin.php" class="btn btn-outline-secondary">กลับหน้า Admin</a>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
