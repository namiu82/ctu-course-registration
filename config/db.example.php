<?php
/**
 * File cấu hình kết nối CSDL phụ (dùng cho các trang legacy sử dụng includes/header.php).
 * Hướng dẫn: Sao chép file này thành `config/db.php` và điền thông tin CSDL của bạn.
 */
ob_start();
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$host = 'YOUR_DB_HOST';         // Mặc định XAMPP: 'localhost'
$dbname = 'YOUR_DB_NAME';       // Tên CSDL: 'dkhp_ctu'
$username = 'YOUR_DB_USER';     // Mặc định XAMPP: 'root'
$password = 'YOUR_DB_PASSWORD'; // Mặc định XAMPP: ''

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    die("Lỗi kết nối Cơ sở dữ liệu: " . $e->getMessage());
}

define('CURRENT_NAM_HOC', 'NH2627');
define('CURRENT_HOC_KY', 'HK1');
define('MAX_TIN_CHI_HK', 20);

function formatNamHoc($ma_nh) {
    if (preg_match('/^NH(\d{2})(\d{2})$/', $ma_nh, $m)) {
        return "20" . $m[1] . " - 20" . $m[2];
    }
    return $ma_nh;
}

function formatHocKy($ma_hk) {
    if ($ma_hk === 'HK1') return '1';
    if ($ma_hk === 'HK2') return '2';
    if ($ma_hk === 'HK3') return '3';
    return $ma_hk;
}

function getNamHocTheoKhoa($nam_tuyen_sinh) {
    $nam_bd = intval($nam_tuyen_sinh);
    $ds = [];
    for ($i = 0; $i < 4; $i++) {
        $y1 = substr((string)($nam_bd + $i), -2);
        $y2 = substr((string)($nam_bd + $i + 1), -2);
        $ds[] = "NH{$y1}{$y2}";
    }
    return $ds;
}

function quyDoiDiemCTU($diem10) {
    if ($diem10 === null || $diem10 === '') {
        return ['chu' => '-', 'he4' => null, 'tich_luy' => false];
    }
    $d = floatval($diem10);
    if ($d >= 9.0) return ['chu' => 'A',  'he4' => 4.0, 'tich_luy' => true];
    if ($d >= 8.0) return ['chu' => 'B+', 'he4' => 3.5, 'tich_luy' => true];
    if ($d >= 7.0) return ['chu' => 'B',  'he4' => 3.0, 'tich_luy' => true];
    if ($d >= 6.5) return ['chu' => 'C+', 'he4' => 2.5, 'tich_luy' => true];
    if ($d >= 5.5) return ['chu' => 'C',  'he4' => 2.0, 'tich_luy' => true];
    if ($d >= 5.0) return ['chu' => 'D+', 'he4' => 1.5, 'tich_luy' => true];
    if ($d >= 4.0) return ['chu' => 'D',  'he4' => 1.0, 'tich_luy' => true];
    return ['chu' => 'F', 'he4' => 0.0, 'tich_luy' => false];
}
?>
