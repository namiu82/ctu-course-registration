<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

if (isLoggedIn()) {
    header('Location: ' . getDefaultPortalUrl(currentUser()['roles'] ?? []));
    exit;
}

$error = '';
$usernameValue = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $captchaInput = strtoupper(trim((string)($_POST['captcha'] ?? '')));
    $usernameValue = $username;

    $sessionCaptcha = strtoupper((string)($_SESSION['captcha_code'] ?? ''));
    // Hủy mã captcha ngay sau mỗi lần kiểm tra để chống gửi lại
    unset($_SESSION['captcha_code']);

    if ($username === '' || $password === '' || $captchaInput === '') {
        $error = 'Vui lòng nhập đầy đủ Tài khoản, Mật khẩu và Mã bảo vệ!';
    } elseif ($sessionCaptcha === '' || !hash_equals($sessionCaptcha, $captchaInput)) {
        $error = 'Mã bảo vệ (Captcha) không chính xác hoặc đã hết hạn. Vui lòng thử lại!';
    } else {
        $stmtTK = $pdo->prepare("
            SELECT Ten_dang_nhap, Mat_khau_hash, Trang_thai
            FROM TAI_KHOAN
            WHERE Ten_dang_nhap = :u
            LIMIT 1
        ");
        $stmtTK->execute(['u' => $username]);
        $account = $stmtTK->fetch();

        if (!$account || !password_verify($password, $account['Mat_khau_hash'])) {
            $error = 'Tài khoản hoặc mật khẩu không chính xác!';
        } elseif ($account['Trang_thai'] !== 'Hoat_dong') {
            $error = 'Tài khoản này đang bị khóa. Vui lòng liên hệ Phòng Đào tạo để được hỗ trợ!';
        } else {
            // Nạp toàn bộ danh sách vai trò từ PHAN_QUYEN
            $stmtRoles = $pdo->prepare("
                SELECT Ma_vai_tro
                FROM PHAN_QUYEN
                WHERE Ten_dang_nhap = :u
            ");
            $stmtRoles->execute(['u' => $account['Ten_dang_nhap']]);
            $roles = $stmtRoles->fetchAll(PDO::FETCH_COLUMN);

            if (empty($roles)) {
                $error = 'Tài khoản chưa được phân quyền sử dụng hệ thống!';
            } else {
                // Cập nhật thời điểm đăng nhập cuối
                $stmtUp = $pdo->prepare("UPDATE TAI_KHOAN SET Lan_dang_nhap_cuoi = NOW() WHERE Ten_dang_nhap = :u");
                $stmtUp->execute(['u' => $account['Ten_dang_nhap']]);

                // Nạp hồ sơ chi tiết từ CAN_BO hoặc SINH_VIEN
                $profile = [
                    'username'       => $account['Ten_dang_nhap'],
                    'ho_ten'         => $account['Ten_dang_nhap'],
                    'loai_tai_khoan' => 'CAN_BO',
                    'roles'          => $roles,
                ];

                $stmtCB = $pdo->prepare("
                    SELECT cb.*, dv.Ten_DV, dv.Nhom_khoa
                    FROM CAN_BO cb
                    JOIN DON_VI dv ON cb.Ma_DV = dv.Ma_DV
                    WHERE cb.Ma_CB = :u
                    LIMIT 1
                ");
                $stmtCB->execute(['u' => $account['Ten_dang_nhap']]);
                $cb = $stmtCB->fetch();

                if ($cb) {
                    $profile['ho_ten'] = $cb['Ho_ten'];
                    $profile['loai_tai_khoan'] = 'CAN_BO';
                    $profile['hoc_ham_hoc_vi'] = $cb['Hoc_ham_hoc_vi'];
                    $profile['chuc_vu'] = $cb['Chuc_vu'];
                    $profile['email'] = $cb['Email'];
                    $profile['ma_dv'] = $cb['Ma_DV'];
                    $profile['ten_dv'] = $cb['Ten_DV'];
                    $profile['nhom_khoa'] = (int)$cb['Nhom_khoa'];
                } else {
                    $stmtSV = $pdo->prepare("
                        SELECT sv.*, n.Ten_nganh, n.Tong_tin_chi, n.Ma_DV, dv.Ten_DV, dv.Nhom_khoa
                        FROM SINH_VIEN sv
                        JOIN NGANH_DAO_TAO n ON sv.Ma_nganh = n.Ma_nganh
                        JOIN DON_VI dv ON n.Ma_DV = dv.Ma_DV
                        WHERE sv.Ma_SV = :u
                        LIMIT 1
                    ");
                    $stmtSV->execute(['u' => $account['Ten_dang_nhap']]);
                    $sv = $stmtSV->fetch();
                    if ($sv) {
                        $profile['ho_ten'] = $sv['Ho_ten'];
                        $profile['loai_tai_khoan'] = 'SINH_VIEN';
                        $profile['email'] = $sv['Email'];
                        $profile['ma_nganh'] = $sv['Ma_nganh'];
                        $profile['ten_nganh'] = $sv['Ten_nganh'];
                        $profile['ma_khoa'] = $sv['Ma_khoa'];
                        $profile['ma_lop_cn'] = $sv['Ma_lop_CN'];
                        $profile['trang_thai_hoc'] = $sv['Trang_thai_hoc'];
                        $profile['ma_dv'] = $sv['Ma_DV'];
                        $profile['ten_dv'] = $sv['Ten_DV'];
                        $profile['nhom_khoa'] = (int)$sv['Nhom_khoa'];
                    }
                }

                session_regenerate_id(true);
                $_SESSION['auth'] = $profile;

                header('Location: ' . appUrl('loading.php'));
                exit;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Đăng nhập - Hệ thống Lập KHHT &amp; Đăng ký Học phần CTU</title>
    <link rel="icon" type="image/svg+xml" href="https://upload.wikimedia.org/wikipedia/vi/6/6c/Logo_Dai_hoc_Can_Tho.svg">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <style>
        * {
            box-sizing: border-box;
        }
        body {
            min-height: 100vh;
            margin: 0;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            padding: 20px;
            position: relative;
            background-color: #16263d;
        }
        body::before {
            content: "";
            position: fixed;
            inset: 0;
            background-image: url('bg.jpg');
            background-size: cover;
            background-position: center;
            background-repeat: no-repeat;
            filter: blur(5px);
            transform: scale(1.06);
            z-index: -2;
        }
        body::after {
            content: "";
            position: fixed;
            inset: 0;
            background: rgba(12, 42, 82, 0.48);
            z-index: -1;
        }
        /* Thanh thông báo lỗi tách hoàn toàn khỏi khung đăng nhập, neo trên cùng */
        .login-error-bar {
            position: fixed;
            top: 16px;
            left: 50%;
            transform: translateX(-50%);
            width: min(560px, calc(100% - 32px));
            background-color: #ffffff;
            color: #b42318;
            border: 1px solid #f2b8b5;
            border-left: 4px solid #b42318;
            border-radius: 6px;
            padding: 11px 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            box-shadow: 0 10px 26px rgba(0, 0, 0, 0.25);
            z-index: 1050;
            font-size: 0.875rem;
            font-weight: 500;
        }
        .login-error-close {
            background: transparent;
            border: none;
            color: #7a271a;
            font-size: 1rem;
            cursor: pointer;
            padding: 2px 6px;
            line-height: 1;
        }
        .login-card {
            width: 100%;
            max-width: 430px;
            background: #ffffff;
            border-radius: 10px;
            overflow: hidden;
            box-shadow: inset 0 4px 0 0 #0c52a0, 0 18px 40px rgba(0, 0, 0, 0.34);
            border: 1px solid rgba(255, 255, 255, 0.7);
        }
        .login-header {
            text-align: center;
            padding: 26px 24px 14px;
            border-bottom: 1px solid #e9eff6;
        }
        .ctu-logo {
            width: 74px;
            height: 74px;
            object-fit: contain;
            margin-bottom: 10px;
        }
        .school-title {
            color: #0c52a0;
            font-weight: 800;
            font-size: 1.18rem;
            letter-spacing: 0.4px;
            margin-bottom: 3px;
        }
        .system-subtitle {
            color: #55667a;
            font-size: 0.84rem;
            font-weight: 500;
        }
        .login-body {
            padding: 22px 24px 24px;
        }
        .form-label {
            font-size: 0.83rem;
            font-weight: 600;
            color: #1f2d3d;
            margin-bottom: 5px;
        }
        .form-control {
            height: 40px;
            font-size: 0.9rem;
            border-color: #cfdbe8;
            border-radius: 8px;
            background-color: #ffffff !important;
        }
        .form-control:focus {
            border-color: #0c52a0;
            box-shadow: 0 0 0 2.5px rgba(12, 82, 160, 0.18);
        }
        .login-input-group {
            display: flex;
            align-items: stretch;
            flex-wrap: nowrap;
            border: 1px solid #cfdbe8;
            border-radius: 8px;
            overflow: hidden;
            background-color: #ffffff;
            transition: border-color 0.14s ease, box-shadow 0.14s ease;
        }
        .login-input-group:focus-within {
            border-color: #0c52a0;
            box-shadow: 0 0 0 2.5px rgba(12, 82, 160, 0.18);
        }
        .login-input-group .input-group-text {
            background-color: #f4f8fc;
            border: none;
            border-right: 1px solid #e2eaf3;
            border-radius: 0;
            color: #5c7089;
            width: 40px;
            justify-content: center;
            flex-shrink: 0;
        }
        .login-input-group .form-control {
            height: 38px;
            border: none !important;
            border-radius: 0 !important;
            box-shadow: none !important;
            outline: none !important;
            flex: 1 1 auto;
            min-width: 0;
        }
        .login-input-group .form-control:focus {
            border-color: transparent !important;
            box-shadow: none !important;
            outline: none !important;
        }
        .btn-toggle-pw {
            background-color: #ffffff;
            border: none;
            color: #5c7089;
            padding: 0 12px;
            cursor: pointer;
            border-radius: 0;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            outline: none;
        }
        .btn-toggle-pw:hover {
            color: #0c52a0;
        }
        .captcha-row {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .captcha-img {
            height: 40px;
            width: 126px;
            border-radius: 8px;
            flex-shrink: 0;
            display: block;
        }
        .btn-reload-captcha {
            height: 40px;
            width: 38px;
            border: 1px solid #cfdbe8;
            background-color: #f4f8fc;
            color: #0c52a0;
            border-radius: 8px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            flex-shrink: 0;
        }
        .btn-reload-captcha:hover {
            background-color: #e2edf8;
        }
        .btn-ctu {
            background-color: #0c52a0;
            border: 1px solid #0c52a0;
            color: #ffffff;
            font-weight: 700;
            height: 42px;
            font-size: 0.9rem;
            letter-spacing: 0.3px;
            border-radius: 8px;
        }
        .btn-ctu:hover {
            background-color: #083d7a;
            border-color: #083d7a;
            color: #ffffff;
        }
        .login-footer {
            margin-top: 16px;
            color: rgba(255, 255, 255, 0.92);
            font-size: 0.8rem;
            text-align: center;
            text-shadow: 0 1px 3px rgba(0, 0, 0, 0.65);
        }
        input:-webkit-autofill,
        input:-webkit-autofill:hover,
        input:-webkit-autofill:focus {
            -webkit-box-shadow: 0 0 0 30px #ffffff inset !important;
            -webkit-text-fill-color: #1f2d3d !important;
        }
    </style>
</head>
<body>

<?php if ($error !== ''): ?>
    <div class="login-error-bar" role="alert" id="loginErrorBar">
        <div class="d-flex align-items-center gap-2">
            <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
            <span><?= e($error) ?></span>
        </div>
        <button type="button" class="login-error-close" onclick="document.getElementById('loginErrorBar').remove()" aria-label="Đóng thông báo">
            <i class="fa-solid fa-xmark"></i>
        </button>
    </div>
<?php endif; ?>

<div class="login-card">
    <div class="login-header">
        <img src="https://upload.wikimedia.org/wikipedia/vi/6/6c/Logo_Dai_hoc_Can_Tho.svg"
             alt="Logo Trường Đại học Cần Thơ"
             class="ctu-logo">
        <div class="school-title">TRƯỜNG ĐẠI HỌC CẦN THƠ</div>
        <div class="system-subtitle">Hệ thống Lập Kế hoạch Học tập &amp; Đăng ký Học phần</div>
    </div>

    <div class="login-body">
        <form method="POST" action="login.php" autocomplete="off">
            <div class="mb-3">
                <label for="usernameInput" class="form-label">MSSV / MSCB</label>
                <div class="login-input-group">
                    <span class="input-group-text"><i class="fa-solid fa-user"></i></span>
                    <input type="text" id="usernameInput" name="username" class="form-control"
                           placeholder="Nhập MSSV hoặc MSCB..."
                           value="<?= e($usernameValue) ?>" required autofocus>
                </div>
            </div>

            <div class="mb-3">
                <label for="pwInput" class="form-label">Mật khẩu</label>
                <div class="login-input-group">
                    <span class="input-group-text"><i class="fa-solid fa-lock"></i></span>
                    <input type="password" id="pwInput" name="password" class="form-control"
                           placeholder="Nhập mật khẩu..." required>
                    <button type="button" class="btn-toggle-pw" tabindex="-1" onclick="togglePassword()" title="Ẩn/Hiện mật khẩu" aria-label="Ẩn/Hiện mật khẩu">
                        <i id="pwIcon" class="fa-regular fa-eye"></i>
                    </button>
                </div>
            </div>

            <div class="mb-4">
                <label for="captchaInput" class="form-label">Mã bảo vệ</label>
                <div class="captcha-row">
                    <input type="text" id="captchaInput" name="captcha" class="form-control text-uppercase"
                           placeholder="Nhập 5 ký tự..." maxlength="5" required style="letter-spacing: 2px; font-weight: 600;">
                    <img id="captchaImg" src="captcha.php?t=<?= time() ?>" alt="Mã bảo vệ" class="captcha-img">
                    <button type="button" class="btn-reload-captcha" tabindex="-1" onclick="reloadCaptcha()" title="Tạo mã mới" aria-label="Tạo mã mới">
                        <i class="fa-solid fa-rotate-right"></i>
                    </button>
                </div>
            </div>

            <button type="submit" class="btn btn-ctu w-100">
                <i class="fa-solid fa-right-to-bracket me-1"></i> ĐĂNG NHẬP HỆ THỐNG
            </button>
        </form>
    </div>
</div>

<div class="login-footer">
    &copy; 2026 Trường Công nghệ Thông tin và Truyền thông &ndash; Đại học Cần Thơ &middot; Khu II, Đường 3/2, Q. Ninh Kiều, TP. Cần Thơ
</div>

<script>
function togglePassword() {
    const pw = document.getElementById('pwInput');
    const icon = document.getElementById('pwIcon');
    if (pw.type === 'password') {
        pw.type = 'text';
        icon.className = 'fa-regular fa-eye-slash';
    } else {
        pw.type = 'password';
        icon.className = 'fa-regular fa-eye';
    }
}
function reloadCaptcha() {
    document.getElementById('captchaImg').src = 'captcha.php?t=' + Date.now();
    document.getElementById('captchaInput').value = '';
    document.getElementById('captchaInput').focus();
}
</script>
</body>
</html>
