<?php
require_once 'db.php';
require_once 'helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
ensureRoleSchema($pdo);

// ตรวจสอบ redirect ปลายทางให้ปลอดภัย (เฉพาะหน้าภายในระบบ)
function sanitizeRedirectTarget(?string $target): string {
    $target = trim((string)$target);
    if ($target === '') {
        return 'admin.php';
    }
    $allowedPages = ['admin.php', 'summary.php', 'leaves.php', 'change_password.php'];
    $parts = explode('?', $target, 2);
    $page = basename($parts[0]);
    if (!in_array($page, $allowedPages, true)) {
        return 'admin.php';
    }
    return $page . (isset($parts[1]) && $parts[1] !== '' ? ('?' . $parts[1]) : '');
}

$redirect = sanitizeRedirectTarget($_GET['redirect'] ?? ($_POST['redirect'] ?? 'admin.php'));

if (!empty($_SESSION['admin_logged_in'])) {
    header('Location: ' . $redirect);
    exit;
}

$error = '';
$info  = isset($_GET['logged_out']) ? 'ออกจากระบบเรียบร้อยแล้ว' : '';
$usernameInput = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $usernameInput = trim($_POST['username'] ?? '');
    $passwordInput = $_POST['password'] ?? '';

    if ($usernameInput === '' || $passwordInput === '') {
        $error = 'กรุณากรอกชื่อผู้ใช้และรหัสผ่านให้ครบถ้วน';
    } else {
        $stmt = $pdo->prepare("SELECT id, username, password_hash FROM admin_users WHERE username = :username LIMIT 1");
        $stmt->execute([':username' => $usernameInput]);
        $admin = $stmt->fetch();

        if ($admin && password_verify($passwordInput, $admin['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['admin_logged_in'] = true;
            $_SESSION['admin_id']        = (int)$admin['id'];
            $_SESSION['admin_username']  = $admin['username'];
            header('Location: ' . $redirect);
            exit;
        } else {
            $error = 'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>เข้าสู่ระบบผู้ดูแล (Admin Login)</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body {
            background: linear-gradient(135deg, #0d6efd 0%, #3b82f6 50%, #1d4ed8 100%);
            min-height: 100vh;
            font-family: 'Prompt', sans-serif;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1rem;
        }
        .login-card {
            width: 100%;
            max-width: 420px;
            border-radius: 1rem;
        }
    </style>
</head>
<body>
    <div class="card login-card shadow-lg border-0">
        <div class="card-body p-4 p-md-5">
            <div class="text-center mb-4">
                <div class="fs-1 mb-2">🔐</div>
                <h4 class="fw-bold text-primary mb-1">เข้าสู่ระบบ Admin</h4>
                <p class="text-muted small mb-0">ระบบจัดการลงเวลาพนักงานและ Profile</p>
            </div>

            <?php if ($info): ?>
                <div class="alert alert-info py-2 small"><?= htmlspecialchars($info) ?></div>
            <?php endif; ?>

            <?php if ($error): ?>
                <div class="alert alert-danger py-2 small"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <form method="POST" autocomplete="on">
                <input type="hidden" name="redirect" value="<?= htmlspecialchars($redirect) ?>">

                <div class="mb-3">
                    <label class="form-label fw-semibold">ชื่อผู้ใช้ (Username)</label>
                    <input
                        type="text"
                        name="username"
                        value="<?= htmlspecialchars($usernameInput) ?>"
                        class="form-control form-control-lg"
                        placeholder="Admin"
                        required
                        autofocus
                    >
                </div>

                <div class="mb-4">
                    <label class="form-label fw-semibold">รหัสผ่าน (Password)</label>
                    <div class="input-group input-group-lg">
                        <input
                            type="password"
                            name="password"
                            id="passwordInput"
                            class="form-control"
                            placeholder="กรอกรหัสผ่าน"
                            required
                        >
                        <button class="btn btn-outline-secondary" type="button" id="togglePwd" title="แสดง/ซ่อนรหัสผ่าน">👁️</button>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-lg w-100 fw-bold">
                    เข้าสู่ระบบ
                </button>
            </form>

            <div class="text-center text-muted small mt-4 pt-3 border-top">
                🕒 เวลาไทย (UTC+7): <?= date('d/m/Y H:i') ?> น.
            </div>
        </div>
    </div>

    <script>
        const toggleBtn = document.getElementById('togglePwd');
        const pwdInput = document.getElementById('passwordInput');
        toggleBtn.addEventListener('click', () => {
            const isHidden = pwdInput.type === 'password';
            pwdInput.type = isHidden ? 'text' : 'password';
            toggleBtn.textContent = isHidden ? '🙈' : '👁️';
        });
    </script>
</body>
</html>
