<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

$user = requireLogin();

$isAjax = (
    strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
    || stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false
);

$sendResult = function (bool $ok, string $message, string $fallbackUrl) use ($isAjax): void {
    if ($isAjax) {
        header('Content-Type: application/json; charset=UTF-8');
        http_response_code($ok ? 200 : 400);
        echo json_encode(['ok' => $ok, 'message' => $message], JSON_UNESCAPED_UNICODE);
        exit;
    }
    setFlash($ok ? 'success' : 'danger', $message);
    header('Location: ' . $fallbackUrl);
    exit;
};

$defaultPortalUrl = getDefaultPortalUrl($user['roles'] ?? []);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if ($isAjax) {
        header('Content-Type: application/json; charset=UTF-8');
        http_response_code(405);
        echo json_encode(['ok' => false, 'message' => 'Phương thức không hợp lệ.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Location: ' . $defaultPortalUrl);
    exit;
}

$returnUrl = trim((string)($_POST['return_url'] ?? ''));
if ($returnUrl === '' || !str_starts_with($returnUrl, '/') || str_starts_with($returnUrl, '//')) {
    $returnUrl = $defaultPortalUrl;
}

$currentPwd = (string)($_POST['current_password'] ?? '');
$newPwd     = (string)($_POST['new_password'] ?? '');
$confirmPwd = (string)($_POST['confirm_password'] ?? '');

if ($currentPwd === '' || $newPwd === '' || $confirmPwd === '') {
    $sendResult(false, 'Vui lòng nhập đầy đủ mật khẩu hiện tại, mật khẩu mới và xác nhận mật khẩu mới.', $returnUrl);
}

if (mb_strlen($newPwd, 'UTF-8') < 6) {
    $sendResult(false, 'Mật khẩu mới phải có ít nhất 6 ký tự.', $returnUrl);
}

if (mb_strlen($newPwd, 'UTF-8') > 72) {
    $sendResult(false, 'Mật khẩu mới không được vượt quá 72 ký tự.', $returnUrl);
}

if ($newPwd !== $confirmPwd) {
    $sendResult(false, 'Xác nhận mật khẩu mới không khớp.', $returnUrl);
}

if ($newPwd === $currentPwd) {
    $sendResult(false, 'Mật khẩu mới phải khác mật khẩu hiện tại.', $returnUrl);
}

try {
    $stmt = $pdo->prepare("SELECT Mat_khau_hash, Trang_thai FROM TAI_KHOAN WHERE Ten_dang_nhap = :u LIMIT 1");
    $stmt->execute(['u' => $user['username']]);
    $acc = $stmt->fetch();

    if (!$acc || $acc['Trang_thai'] !== 'Hoat_dong') {
        $sendResult(false, 'Tài khoản không hợp lệ hoặc đã bị khóa.', $returnUrl);
    }

    if (!password_verify($currentPwd, (string)$acc['Mat_khau_hash'])) {
        $sendResult(false, 'Mật khẩu hiện tại không chính xác.', $returnUrl);
    }

    $newHash = password_hash($newPwd, PASSWORD_BCRYPT);
    $pdo->prepare("UPDATE TAI_KHOAN SET Mat_khau_hash = :h WHERE Ten_dang_nhap = :u")
        ->execute(['h' => $newHash, 'u' => $user['username']]);

    $sendResult(true, 'Đổi mật khẩu thành công. Vui lòng ghi nhớ mật khẩu mới cho lần đăng nhập tiếp theo.', $returnUrl);
} catch (Throwable $e) {
    $sendResult(false, 'Không thể cập nhật mật khẩu lúc này: ' . $e->getMessage(), $returnUrl);
}
