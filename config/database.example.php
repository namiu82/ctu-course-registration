<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Ho_Chi_Minh');

if (PHP_SAPI !== 'cli') {
    if (ob_get_level() === 0) {
        ob_start();
    }
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
}

/**
 * Tạo hoặc trả về kết nối PDO chuẩn UTF-8 (utf8mb4) cho CSDL dkhp_ctu.
 * Hướng dẫn: Sao chép file này thành `config/database.php` và điền thông tin CSDL của bạn
 * (hoặc thiết lập các biến môi trường DKHP_DB_HOST, DKHP_DB_PORT, DKHP_DB_NAME, DKHP_DB_USER, DKHP_DB_PASS).
 */
function getDBConnection(): PDO
{
    static $instance = null;

    if ($instance instanceof PDO) {
        return $instance;
    }

    $host = getenv('DKHP_DB_HOST') ?: 'YOUR_DB_HOST';       // Mặc định XAMPP: '127.0.0.1'
    $port = getenv('DKHP_DB_PORT') ?: '3306';               // Mặc định MySQL/MariaDB: '3306'
    $dbname = getenv('DKHP_DB_NAME') ?: 'YOUR_DB_NAME';     // Tên CSDL: 'dkhp_ctu'
    $username = getenv('DKHP_DB_USER') ?: 'YOUR_DB_USER';   // Mặc định XAMPP: 'root'
    $password = getenv('DKHP_DB_PASS') !== false ? (string)getenv('DKHP_DB_PASS') : 'YOUR_DB_PASSWORD'; // Mặc định XAMPP: ''

    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $dbname);

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    try {
        $instance = new PDO($dsn, $username, $password, $options);
        $instance->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
        $instance->exec("SET time_zone = '+07:00'");
    } catch (PDOException $e) {
        if (PHP_SAPI === 'cli') {
            throw $e;
        }
        http_response_code(500);
        exit('Lỗi kết nối Cơ sở dữ liệu: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
    }

    return $instance;
}

$pdo = getDBConnection();
