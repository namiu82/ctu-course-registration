<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

/**
 * Khung giao diện dùng chung (Header + Menu ngang + Main Sheet + Footer) cho cả 3 cổng:
 * /quan_tri/, /giang_vien/, /sinh_vien/.
 */
function renderLayoutHeader(PDO $pdo, string $portal, string $pageTitle, string $activeNav = ''): void
{
    $user = currentUser();
    $studySem = getCurrentStudySemester($pdo);
    $regSem   = getActiveRegistrationSemester($pdo);
    $portals  = getUserPortals($user);
    $flash    = consumeFlash();

    $menus = [
        'quan_tri' => [
            ['key' => 'index',      'label' => 'Tổng quan',                'url' => appUrl('quan_tri/index.php')],
            ['key' => 'mo_lop',     'label' => 'Mở lớp từ KHHT',           'url' => appUrl('quan_tri/mo_lop.php')],
            ['key' => 'dot_hoc_vu', 'label' => 'Đợt học vụ & Quy định',    'url' => appUrl('quan_tri/dot_hoc_vu.php')],
            ['key' => 'dao_tao',    'label' => 'Danh mục đào tạo',         'url' => appUrl('quan_tri/dao_tao.php')],
            ['key' => 'nguoi_dung', 'label' => 'Người dùng & Phân quyền',  'url' => appUrl('quan_tri/nguoi_dung.php')],
            ['key' => 'hoc_phi',    'label' => 'Học phí',                  'url' => appUrl('quan_tri/hoc_phi.php')],
        ],
        'giang_vien' => [
            ['key' => 'index',      'label' => 'Tổng quan & Lịch dạy',      'url' => appUrl('giang_vien/index.php')],
            ['key' => 'lop_day',    'label' => 'Lớp giảng dạy & Nhập điểm', 'url' => appUrl('giang_vien/lop_day.php')],
            ['key' => 'co_van',     'label' => 'Lớp cố vấn học tập',        'url' => appUrl('giang_vien/co_van.php')],
        ],
        'sinh_vien' => [
            ['key' => 'index',      'label' => 'Thông tin cá nhân',       'url' => appUrl('sinh_vien/index.php')],
            ['key' => 'ket_qua',    'label' => 'Kết quả học tập',         'url' => appUrl('sinh_vien/ket_qua.php')],
            ['key' => 'khht',       'label' => 'Kế hoạch học tập',        'url' => appUrl('sinh_vien/khht.php')],
            ['key' => 'dang_ky',    'label' => 'Đăng ký học phần',        'url' => appUrl('sinh_vien/dang_ky.php')],
        ],
    ];

    $portalTitles = [
        'quan_tri'   => 'Phân hệ Quản trị Đào tạo',
        'giang_vien' => 'Phân hệ Giảng viên & Cố vấn học tập',
        'sinh_vien'  => 'Hệ thống Lập Kế hoạch Học tập & Đăng ký Học phần',
    ];

    $navItems = $menus[$portal] ?? [];
    $portalSub = $portalTitles[$portal] ?? 'Hệ thống Quản lý Đào tạo';
    $homeUrl = $navItems[0]['url'] ?? appUrl('index.php');

    $avatarChar = getAvatarInitial($user['ho_ten'] ?? $user['username'] ?? '?');
    $codePrefix = (($user['loai_tai_khoan'] ?? '') === 'SINH_VIEN') ? 'MSSV: ' : 'MSCB: ';

    // Nhãn học kỳ động từ CSDL
    $termLabel = 'Chưa thiết lập học kỳ';
    if ($studySem) {
        $termLabel = $studySem['Ten_HK'] . ' · ' . $studySem['Ten_nam_hoc'];
        if ($regSem && ($regSem['Ma_nam_hoc'] !== $studySem['Ma_nam_hoc'] || $regSem['Ma_HK'] !== $studySem['Ma_HK'])) {
            $termLabel .= ' | ĐKHP: ' . $regSem['Ma_HK'] . ' ' . $regSem['Ten_nam_hoc'];
        }
    }
    ?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?> - Hệ thống Đào tạo CTU</title>
    <link rel="icon" type="image/svg+xml" href="https://upload.wikimedia.org/wikipedia/vi/6/6c/Logo_Dai_hoc_Can_Tho.svg">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="<?= e(appUrl('assets/css/app.css')) ?>?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/app.css') ?>" rel="stylesheet">
</head>
<body>

<header class="ctu-topbar no-print">
    <div class="ctu-shell ctu-topbar-inner">
        <a href="<?= e($homeUrl) ?>" class="ctu-brand">
            <img src="https://upload.wikimedia.org/wikipedia/vi/6/6c/Logo_Dai_hoc_Can_Tho.svg" alt="CTU" class="ctu-brand-logo">
            <div>
                <div class="ctu-brand-title">TRƯỜNG ĐẠI HỌC CẦN THƠ</div>
                <div class="ctu-brand-sub"><?= e($portalSub) ?></div>
            </div>
        </a>

        <div class="ctu-topbar-right">
            <span class="ctu-term-pill" title="Học kỳ học vụ truy vấn động theo đồng hồ máy chủ">
                <i class="fa-regular fa-calendar" aria-hidden="true"></i>
                <?= e($termLabel) ?>
            </span>

            <?php if (count($portals) > 1): ?>
                <div class="dropdown ctu-portal-switch">
                    <button class="btn dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="fa-solid fa-repeat me-1" aria-hidden="true"></i> Chuyển cổng
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <?php foreach ($portals as $p): ?>
                            <li>
                                <a class="dropdown-item <?= $p['key'] === $portal ? 'active' : '' ?>"
                                   href="<?= e(appUrl('loading.php?portal=' . $p['key'])) ?>">
                                    <?= e($p['label']) ?>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <div class="ctu-user-box">
                <span class="ctu-avatar" aria-hidden="true"><?= e($avatarChar) ?></span>
                <div class="ctu-user-info">
                    <div class="ctu-user-name"><?= e($user['ho_ten'] ?? $user['username']) ?></div>
                    <div class="ctu-user-code"><?= e($codePrefix . ($user['username'] ?? '')) ?></div>
                </div>
            </div>

            <button type="button" class="ctu-pwd-btn" data-bs-toggle="modal" data-bs-target="#ctuModalChangePwd" title="Đổi mật khẩu tài khoản">
                <i class="fa-solid fa-key" aria-hidden="true"></i> Đổi mật khẩu
            </button>

            <a href="<?= e(appUrl('logout.php')) ?>" class="ctu-logout-btn">
                <i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i> Đăng xuất
            </a>
        </div>
    </div>
</header>

<nav class="ctu-subnav no-print" aria-label="Điều hướng phân hệ">
    <div class="ctu-shell">
        <ul class="ctu-nav-list">
            <?php foreach ($navItems as $item): ?>
                <li>
                    <a class="ctu-nav-link <?= $activeNav === $item['key'] ? 'active' : '' ?>"
                       href="<?= e($item['url']) ?>">
                        <?= e($item['label']) ?>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
</nav>

<main class="ctu-main">
    <div class="ctu-shell">
        <div class="ctu-sheet">
            <?php if ($flash): ?>
                <?php
                    $fType = in_array($flash['type'], ['success', 'danger', 'warning', 'info'], true) ? $flash['type'] : 'info';
                ?>
                <div class="alert ctu-alert ctu-alert--<?= e($fType) ?> alert-dismissible fade show" role="alert">
                    <span><?= e($flash['message']) ?></span>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Đóng"></button>
                </div>
            <?php endif; ?>
    <?php
}

function renderLayoutFooter(): void
{
    ?>
        </div>
    </div>
</main>

<footer class="ctu-footer no-print">
    <div class="ctu-shell ctu-footer-inner">
        <div>
            <strong>Trường Công nghệ Thông tin và Truyền thông — Đại học Cần Thơ</strong> &middot; Khu II, đường 3/2, P. Xuân Khánh, Q. Ninh Kiều, TP. Cần Thơ
        </div>
        <div class="num">
            Điện thoại: (84-292) 3832663 &middot; Email: dhct@ctu.edu.vn
        </div>
    </div>
</footer>

<!-- MODAL ĐỔI MẬT KHẨU CÁ NHÂN DÙNG CHUNG CHO TẤT CẢ CÁC CỔNG -->
<div class="modal fade ctu-modal no-print" id="ctuModalChangePwd" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="<?= e(appUrl('doi_mat_khau.php')) ?>" class="modal-content" id="ctuChangePwdForm">
            <input type="hidden" name="return_url" value="<?= e($_SERVER['REQUEST_URI'] ?? appUrl('index.php')) ?>">
            <div class="modal-header">
                <h5 class="modal-title"><i class="fa-solid fa-key me-2 text-primary" aria-hidden="true"></i>Đổi mật khẩu tài khoản</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div id="ctuChangePwdAlert" class="ctu-alert mb-3" style="display: none;"></div>
                <div class="mb-3">
                    <label for="ctuCurPwd" class="form-label small fw-bold mb-1">Mật khẩu hiện tại</label>
                    <div class="ctu-pwd-field">
                        <input type="password" name="current_password" id="ctuCurPwd" class="ctu-input w-100" autocomplete="current-password" required>
                        <button type="button" class="ctu-pwd-toggle" tabindex="-1" onclick="ctuTogglePwd('ctuCurPwd', this)" aria-label="Ẩn/hiện mật khẩu">
                            <i class="fa-regular fa-eye"></i>
                        </button>
                    </div>
                </div>
                <div class="mb-3">
                    <label for="ctuNewPwd" class="form-label small fw-bold mb-1">Mật khẩu mới</label>
                    <div class="ctu-pwd-field">
                        <input type="password" name="new_password" id="ctuNewPwd" class="ctu-input w-100" minlength="6" placeholder="Nhập tối thiểu 6 ký tự" autocomplete="new-password" required>
                        <button type="button" class="ctu-pwd-toggle" tabindex="-1" onclick="ctuTogglePwd('ctuNewPwd', this)" aria-label="Ẩn/hiện mật khẩu">
                            <i class="fa-regular fa-eye"></i>
                        </button>
                    </div>
                </div>
                <div>
                    <label for="ctuConfirmPwd" class="form-label small fw-bold mb-1">Xác nhận mật khẩu mới</label>
                    <div class="ctu-pwd-field">
                        <input type="password" name="confirm_password" id="ctuConfirmPwd" class="ctu-input w-100" minlength="6" autocomplete="new-password" required>
                        <button type="button" class="ctu-pwd-toggle" tabindex="-1" onclick="ctuTogglePwd('ctuConfirmPwd', this)" aria-label="Ẩn/hiện mật khẩu">
                            <i class="fa-regular fa-eye"></i>
                        </button>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
                <button type="submit" class="ctu-btn ctu-btn--primary" id="ctuChangePwdSubmit">Cập nhật mật khẩu</button>
            </div>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Chặn Bootstrap Modal thêm padding-right / khóa overflow trên body gây nhảy tab và hở khe sát thanh cuộn
(function () {
    const clearModalViewportOffsets = function (evt) {
        document.body.style.removeProperty('overflow');
        document.body.style.removeProperty('padding-right');
        document.body.style.removeProperty('padding-left');
        document.documentElement.style.removeProperty('overflow');
        document.documentElement.style.removeProperty('padding-right');
        if (evt && evt.target && evt.target.style) {
            evt.target.style.removeProperty('padding-right');
            evt.target.style.removeProperty('padding-left');
        }
    };
    ['show.bs.modal', 'shown.bs.modal', 'hide.bs.modal', 'hidden.bs.modal'].forEach(function (evName) {
        document.addEventListener(evName, function (evt) {
            clearModalViewportOffsets(evt);
            requestAnimationFrame(function () { clearModalViewportOffsets(evt); });
        });
    });
})();

function ctuTogglePwd(inputId, btn) {
    const inp = document.getElementById(inputId);
    if (!inp) return;
    const isPwd = inp.type === 'password';
    inp.type = isPwd ? 'text' : 'password';
    const icon = btn.querySelector('i');
    if (icon) icon.className = isPwd ? 'fa-regular fa-eye-slash' : 'fa-regular fa-eye';
}

(function () {
    const modalEl = document.getElementById('ctuModalChangePwd');
    const form = document.getElementById('ctuChangePwdForm');
    const alertBox = document.getElementById('ctuChangePwdAlert');
    const submitBtn = document.getElementById('ctuChangePwdSubmit');
    if (!modalEl || !form) return;

    modalEl.addEventListener('show.bs.modal', function () {
        form.reset();
        alertBox.style.display = 'none';
        alertBox.className = 'ctu-alert mb-3';
        alertBox.textContent = '';
        ['ctuCurPwd', 'ctuNewPwd', 'ctuConfirmPwd'].forEach(function (id) {
            const el = document.getElementById(id);
            if (el) el.type = 'password';
        });
        modalEl.querySelectorAll('.ctu-pwd-toggle i').forEach(function (i) {
            i.className = 'fa-regular fa-eye';
        });
    });

    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        const cur = document.getElementById('ctuCurPwd').value;
        const nw  = document.getElementById('ctuNewPwd').value;
        const cf  = document.getElementById('ctuConfirmPwd').value;

        const showMsg = function (ok, msg) {
            alertBox.className = 'ctu-alert mb-3 ' + (ok ? 'ctu-alert--success' : 'ctu-alert--danger');
            alertBox.textContent = msg;
            alertBox.style.display = 'flex';
        };

        if (nw.length < 6) {
            showMsg(false, 'Mật khẩu mới phải có ít nhất 6 ký tự.');
            return;
        }
        if (nw !== cf) {
            showMsg(false, 'Xác nhận mật khẩu mới không khớp.');
            return;
        }
        if (nw === cur) {
            showMsg(false, 'Mật khẩu mới phải khác mật khẩu hiện tại.');
            return;
        }

        submitBtn.disabled = true;
        submitBtn.textContent = 'Đang xử lý...';
        try {
            const resp = await fetch(form.action, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                body: new FormData(form),
            });
            const data = await resp.json();
            showMsg(!!data.ok, data.message || (data.ok ? 'Đổi mật khẩu thành công.' : 'Không thể đổi mật khẩu.'));
            if (data.ok) {
                form.reset();
            }
        } catch (err) {
            showMsg(false, 'Lỗi kết nối máy chủ, vui lòng thử lại.');
        } finally {
            submitBtn.disabled = false;
            submitBtn.textContent = 'Cập nhật mật khẩu';
        }
    });
})();
</script>
</body>
</html>
    <?php
}
