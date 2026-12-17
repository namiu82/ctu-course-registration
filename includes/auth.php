<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/academic_helpers.php';

/**
 * Xác định đường dẫn gốc (base URL) của ứng dụng (VD: /dkhp_ctu).
 */
function appBaseUrl(): string
{
    static $base = null;
    if ($base !== null) {
        return $base;
    }

    $docRoot = str_replace('\\', '/', realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '');
    $appRoot = str_replace('\\', '/', realpath(__DIR__ . '/..') ?: '');

    if ($docRoot !== '' && $appRoot !== '' && str_starts_with(strtolower($appRoot), strtolower($docRoot))) {
        $rel = substr($appRoot, strlen($docRoot));
        $base = rtrim($rel, '/');
        return $base;
    }

    $base = '/dkhp_ctu';
    return $base;
}

/**
 * Tạo URL nội bộ từ đường dẫn tương đối tính từ gốc dự án.
 */
function appUrl(string $path = ''): string
{
    $clean = ltrim($path, '/');
    return appBaseUrl() . ($clean !== '' ? '/' . $clean : '/');
}

/**
 * Thông tin người dùng hiện đang đăng nhập trong phiên.
 */
function currentUser(): ?array
{
    return isset($_SESSION['auth']) && is_array($_SESSION['auth']) ? $_SESSION['auth'] : null;
}

function isLoggedIn(): bool
{
    return currentUser() !== null && !empty($_SESSION['auth']['username']);
}

/**
 * Kiểm tra người dùng có ít nhất một trong các vai trò chỉ định hay không.
 */
function hasRole(string|array $roles, ?array $user = null): bool
{
    $u = $user ?? currentUser();
    if (!$u || empty($u['roles']) || !is_array($u['roles'])) {
        return false;
    }
    $needed = is_array($roles) ? $roles : [$roles];
    foreach ($needed as $r) {
        if (in_array($r, $u['roles'], true)) {
            return true;
        }
    }
    return false;
}

/**
 * Trả về danh sách các cổng làm việc mà tài khoản hiện tại được phép truy cập.
 */
function getUserPortals(?array $user = null): array
{
    $u = $user ?? currentUser();
    if (!$u) {
        return [];
    }

    $portals = [];
    if (hasRole('QUAN_TRI_DAO_TAO', $u)) {
        $portals[] = [
            'key'   => 'quan_tri',
            'label' => 'Quản trị Đào tạo',
            'url'   => appUrl('quan_tri/index.php'),
        ];
    }
    if (hasRole(['GIANG_VIEN', 'CO_VAN_HOC_TAP'], $u)) {
        $portals[] = [
            'key'   => 'giang_vien',
            'label' => 'Giảng viên / Cố vấn',
            'url'   => appUrl('giang_vien/index.php'),
        ];
    }
    if (hasRole('SINH_VIEN', $u)) {
        $portals[] = [
            'key'   => 'sinh_vien',
            'label' => 'Cổng Sinh viên',
            'url'   => appUrl('sinh_vien/index.php'),
        ];
    }

    return $portals;
}

/**
 * Xác định URL cổng mặc định sau đăng nhập theo thứ tự ưu tiên vai trò.
 */
function getDefaultPortalUrl(array $roles): string
{
    if (in_array('QUAN_TRI_DAO_TAO', $roles, true)) {
        return appUrl('quan_tri/index.php');
    }
    if (in_array('GIANG_VIEN', $roles, true) || in_array('CO_VAN_HOC_TAP', $roles, true)) {
        return appUrl('giang_vien/index.php');
    }
    return appUrl('sinh_vien/index.php');
}

/**
 * Bắt buộc đã đăng nhập; nếu chưa, chuyển về login.php.
 */
function requireLogin(): array
{
    if (!isLoggedIn()) {
        header('Location: ' . appUrl('login.php'));
        exit;
    }
    return currentUser();
}

/**
 * Bảo vệ phân quyền phía máy chủ: trả về HTTP 403 kèm giao diện rõ ràng nếu trái phép.
 */
function requireRole(string|array $allowedRoles): array
{
    $user = requireLogin();
    if (!hasRole($allowedRoles, $user)) {
        http_response_code(403);
        $fallbackUrl = getDefaultPortalUrl($user['roles'] ?? []);
        $hoTen = htmlspecialchars($user['ho_ten'] ?? $user['username'], ENT_QUOTES, 'UTF-8');
        $cssUrl = htmlspecialchars(appUrl('assets/css/app.css'), ENT_QUOTES, 'UTF-8');
        $logoutUrl = htmlspecialchars(appUrl('logout.php'), ENT_QUOTES, 'UTF-8');
        echo <<<HTML
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>403 - Không có quyền truy cập | Hệ thống Đào tạo CTU</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="{$cssUrl}" rel="stylesheet">
</head>
<body style="justify-content:center;align-items:center;padding:24px;">
    <div class="ctu-sheet" style="max-width:520px;width:100%;">
        <div class="ctu-section-head">
            <h1 class="ctu-section-title" style="color:#b42318;">403 — Không có quyền truy cập</h1>
        </div>
        <p class="mb-2">Tài khoản <strong>{$hoTen}</strong> không được cấp quyền truy cập phân hệ này.</p>
        <p class="text-secondary small mb-4">Vui lòng quay lại cổng làm việc được phân quyền hoặc đăng xuất để chuyển tài khoản khác.</p>
        <div class="d-flex gap-2">
            <a href="{$fallbackUrl}" class="ctu-btn ctu-btn--primary">Về cổng của tôi</a>
            <a href="{$logoutUrl}" class="ctu-btn ctu-btn--secondary">Đăng xuất</a>
        </div>
    </div>
</body>
</html>
HTML;
        exit;
    }
    return $user;
}

/**
 * Flash message PRG (Post-Redirect-Get).
 */
function setFlash(string $type, string $message): void
{
    $_SESSION['ctu_flash'] = ['type' => $type, 'message' => $message];
}

function consumeFlash(): ?array
{
    if (!isset($_SESSION['ctu_flash'])) {
        return null;
    }
    $flash = $_SESSION['ctu_flash'];
    unset($_SESSION['ctu_flash']);
    return $flash;
}

/**
 * Escape HTML ngắn gọn.
 */
function e(mixed $val): string
{
    return htmlspecialchars((string)($val ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Định dạng chuỗi tiết học dạng dkmhfe (VD: "-----6789---" cho 12 tiết).
 */
function formatTietMask(int $tietBD, int $soTiet, int $total = 12): string
{
    if ($tietBD < 1 || $soTiet < 1) {
        return str_repeat('-', $total);
    }
    $tietKT = $tietBD + $soTiet - 1;
    $out = '';
    for ($t = 1; $t <= $total; $t++) {
        if ($t >= $tietBD && $t <= $tietKT) {
            $out .= (string)($t % 10);
        } else {
            $out .= '-';
        }
    }
    return $out;
}
