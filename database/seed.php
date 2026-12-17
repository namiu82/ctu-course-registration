<?php
declare(strict_types=1);

/**
 * Script nạp dữ liệu mẫu mô phỏng hệ thống quản lý đào tạo tín chỉ (CICT - CTU).
 * - 6 Khoa chuyên môn + Phòng Đào tạo, 8 ngành hệ Kỹ sư (mỗi ngành ĐÚNG 161 tín chỉ KHHT_MAU)
 * - 57 Giảng viên mẫu + 2 Chuyên viên Quản trị Đào tạo (mật khẩu băm bcrypt '123456')
 * - 600 Sinh viên giả lập qua 6 khóa K47..K52 với lịch sử điểm NH2122..NH2526 và lớp đang học HK1 2026-2027
 * - TUYỆT ĐỐI 0 lớp học phần ở HK2 2026-2027 (chờ Quản trị viên duyệt mở từ nhu cầu KHHT)
 */

set_time_limit(0);
ini_set('memory_limit', '512M');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/academic_helpers.php';

mt_srand(20261208);

/**
 * Helper multi-row batch INSERT tối ưu tốc độ trên XAMPP/MariaDB.
 */
function batchInsert(PDO $pdo, string $table, array $columns, array $rows, int $chunkSize = 400, bool $ignore = false): void
{
    if (empty($rows)) {
        return;
    }
    $colList = implode(', ', $columns);
    $colCount = count($columns);
    $singlePlaceholder = '(' . implode(', ', array_fill(0, $colCount, '?')) . ')';
    $prefix = $ignore ? "INSERT IGNORE INTO {$table} ({$colList}) VALUES " : "INSERT INTO {$table} ({$colList}) VALUES ";

    $total = count($rows);
    for ($offset = 0; $offset < $total; $offset += $chunkSize) {
        $chunk = array_slice($rows, $offset, $chunkSize);
        $placeholders = implode(', ', array_fill(0, count($chunk), $singlePlaceholder));
        $stmt = $pdo->prepare($prefix . $placeholders);

        $flat = [];
        foreach ($chunk as $r) {
            foreach ($r as $v) {
                $flat[] = $v;
            }
        }
        $stmt->execute($flat);
    }
}

/**
 * Chuyển Hoc_ky_thu (1..14) + năm tuyển sinh thành [Ma_nam_hoc, Ma_HK].
 */
function mapTermOffset(int $namTS, int $hkThu): array
{
    $yearOffset = intdiv($hkThu - 1, 3);
    $hkIndex = (($hkThu - 1) % 3) + 1;
    $y1 = $namTS + $yearOffset;
    $y2 = $y1 + 1;
    return [sprintf('NH%02d%02d', $y1 % 100, $y2 % 100), 'HK' . $hkIndex];
}

/**
 * So sánh thứ tự thời gian của (Ma_nam_hoc, Ma_HK) dạng số nguyên YYYY*10 + hk.
 */
function termOrderKey(string $maNH, string $maHK): int
{
    $yy = (int)substr($maNH, 2, 2);
    $hk = (int)substr($maHK, 2, 1);
    return (2000 + $yy) * 10 + $hk;
}

/**
 * Tạo email sinh viên mẫu từ họ tên & MSSV (không dấu, chuẩn @student.example.edu.vn).
 */
function makeStudentEmail(string $hoTen, string $maSV): string
{
    $map = [
        'à'=>'a','á'=>'a','ạ'=>'a','ả'=>'a','ã'=>'a','â'=>'a','ầ'=>'a','ấ'=>'a','ậ'=>'a','ẩ'=>'a','ẫ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ặ'=>'a','ẳ'=>'a','ẵ'=>'a',
        'è'=>'e','é'=>'e','ẹ'=>'e','ẻ'=>'e','ẽ'=>'e','ê'=>'e','ề'=>'e','ế'=>'e','ệ'=>'e','ể'=>'e','ễ'=>'e',
        'ì'=>'i','í'=>'i','ị'=>'i','ỉ'=>'i','ĩ'=>'i',
        'ò'=>'o','ó'=>'o','ọ'=>'o','ỏ'=>'o','õ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ộ'=>'o','ổ'=>'o','ỗ'=>'o','ơ'=>'o','ờ'=>'o','ớ'=>'o','ợ'=>'o','ở'=>'o','ỡ'=>'o',
        'ù'=>'u','ú'=>'u','ụ'=>'u','ủ'=>'u','ũ'=>'u','ư'=>'u','ừ'=>'u','ứ'=>'u','ự'=>'u','ử'=>'u','ữ'=>'u',
        'ỳ'=>'y','ý'=>'y','ỵ'=>'y','ỷ'=>'y','ỹ'=>'y',
        'đ'=>'d',
    ];
    $lower = mb_strtolower(trim($hoTen), 'UTF-8');
    $ascii = strtr($lower, $map);
    $parts = preg_split('/\s+/', $ascii) ?: ['sv'];
    $ten = preg_replace('/[^a-z]/', '', end($parts)) ?: 'sv';
    return $ten . strtolower($maSV) . '@student.example.edu.vn';
}

$startTime = microtime(true);
echo "=== BẮT ĐẦU NẠP DỮ LIỆU MẪU HỆ THỐNG ĐÀO TẠO (DKHP CTU) ===\n";

// Tính password_hash bcrypt 1 lần duy nhất cho '123456' để tối ưu tốc độ trên XAMPP
$defaultPasswordHash = password_hash('123456', PASSWORD_BCRYPT);

$pdo->beginTransaction();

try {
    // ------------------------------------------------------------------------
    // 1. ĐƠN VỊ (6 KHOA CHUYÊN MÔN CNTT + 3 ĐƠN VỊ KHỐI ĐẠI CƯƠNG + PHÒNG ĐÀO TẠO)
    // ------------------------------------------------------------------------
    $donViRows = [
        ['K_CNTT',     'Khoa Công nghệ thông tin',               'Khoa',      6, 'kcntt@example.edu.vn',      '02920001301'],
        ['K_CNPM',     'Khoa Công nghệ phần mềm',                'Khoa',      6, 'kcnpm@example.edu.vn',      '02920001302'],
        ['K_HTTT',     'Khoa Hệ thống thông tin',                'Khoa',      6, 'khttt@example.edu.vn',      '02920001303'],
        ['K_KHMT',     'Khoa Khoa học máy tính',                 'Khoa',      6, 'kkhmt@example.edu.vn',      '02920001304'],
        ['K_MMT',      'Khoa Mạng máy tính và truyền thông',     'Khoa',      6, 'kmmt@example.edu.vn',       '02920001305'],
        ['K_TTDPT',    'Khoa Truyền thông đa phương tiện',       'Khoa',      6, 'kttdpt@example.edu.vn',     '02920001306'],
        ['K_GDTC',     'Khoa Giáo dục Thể chất',                 'Khoa',      4, 'kgdtc@example.edu.vn',      '02920001401'],
        ['TT_GDQP',    'Trung tâm GDQP & An ninh',               'Khoa',      3, 'ttgdqp@example.edu.vn',     '02920001402'],
        ['K_DAICUONG', 'Khối Khoa học Cơ bản & Ngoại ngữ',       'Khoa',      5, 'kdaicuong@example.edu.vn',  '02920001403'],
        ['P_DT',       'Phòng Đào tạo',                          'Phong_ban', 1, 'daotao@example.edu.vn',     '02920002663'],
    ];
    batchInsert($pdo, 'DON_VI', ['Ma_DV', 'Ten_DV', 'Loai_DV', 'Nhom_khoa', 'Email', 'SDT'], $donViRows);

    // ------------------------------------------------------------------------
    // 2. 8 NGÀNH ĐÀO TẠO CHUẨN (KỸ SƯ 161 TÍN CHỈ, 4.5 NĂM, KHỐI V)
    // ------------------------------------------------------------------------
    $nganhRows = [
        ['7480201', 'Công nghệ thông tin',                    'K_CNTT',  'V', 161, 'Kỹ sư', 4.5],
        ['7480103', 'Kỹ thuật phần mềm',                      'K_CNPM',  'V', 161, 'Kỹ sư', 4.5],
        ['7480104', 'Hệ thống thông tin',                     'K_HTTT',  'V', 161, 'Kỹ sư', 4.5],
        ['7480101', 'Khoa học máy tính',                      'K_KHMT',  'V', 161, 'Kỹ sư', 4.5],
        ['7480107', 'Trí tuệ nhân tạo',                       'K_KHMT',  'V', 161, 'Kỹ sư', 4.5],
        ['7480102', 'Mạng máy tính và truyền thông dữ liệu',  'K_MMT',   'V', 161, 'Kỹ sư', 4.5],
        ['7480202', 'An toàn thông tin',                      'K_MMT',   'V', 161, 'Kỹ sư', 4.5],
        ['7320104', 'Truyền thông đa phương tiện',            'K_TTDPT', 'V', 161, 'Kỹ sư', 4.5],
    ];
    batchInsert(
        $pdo,
        'NGANH_DAO_TAO',
        ['Ma_nganh', 'Ten_nganh', 'Ma_DV', 'Khoi_nganh', 'Tong_tin_chi', 'Trinh_do', 'Thoi_gian_dao_tao'],
        $nganhRows
    );

    $majorToDV = [];
    $majorName = [];
    foreach ($nganhRows as $n) {
        $majorToDV[$n[0]] = $n[2];
        $majorName[$n[0]] = $n[1];
    }

    // ------------------------------------------------------------------------
    // 3. KHÓA HỌC (K47..K52)
    // ------------------------------------------------------------------------
    $khoaRows = [
        ['K47', 2021, 2026],
        ['K48', 2022, 2027],
        ['K49', 2023, 2028],
        ['K50', 2024, 2029],
        ['K51', 2025, 2030],
        ['K52', 2026, 2031],
    ];
    batchInsert($pdo, 'KHOA_HOC', ['Ma_khoa', 'Nam_tuyen_sinh', 'Nam_ket_thuc_du_kien'], $khoaRows);

    // ------------------------------------------------------------------------
    // 4. VAI TRÒ HỆ THỐNG (RBAC)
    // ------------------------------------------------------------------------
    $vaiTroRows = [
        ['SINH_VIEN',        'Sinh viên',              'Tra cứu CTĐT, lập KHHT, đăng ký học phần, xem TKB và kết quả học tập'],
        ['GIANG_VIEN',       'Giảng viên',             'Quản lý lớp học phần giảng dạy, xem danh sách lớp và nhập điểm'],
        ['CO_VAN_HOC_TAP',   'Cố vấn học tập',         'Theo dõi tiến độ học tập, cảnh báo học vụ và tư vấn KHHT lớp phụ trách'],
        ['QUAN_TRI_DAO_TAO', 'Quản trị Đào tạo',       'Quản trị lịch học vụ, thống kê nhu cầu KHHT và duyệt mở lớp học phần'],
    ];
    batchInsert($pdo, 'VAI_TRO', ['Ma_vai_tro', 'Ten_vai_tro', 'Mo_ta'], $vaiTroRows);

    // ------------------------------------------------------------------------
    // 5. ĐỘI NGŨ GIẢNG VIÊN & QUẢN TRỊ ĐÀO TẠO (DỮ LIỆU MẪU GIẢ LẬP)
    // ------------------------------------------------------------------------
    // [Ma_CB, Ho_ten, Hoc_ham_hoc_vi, Chuc_vu, Gioi_tinh, Email, SDT, Ma_DV, roles[]]
    $canBoSpec = [
        // Phòng Đào tạo
        ['QT001',  'Nguyễn Minh Quân',       'ThS.',    'Chuyên viên Quản trị Đào tạo',   'Nam', 'qt01@example.edu.vn', '0900000001', 'P_DT',    ['QUAN_TRI_DAO_TAO']],
        ['QT002',  'Trần Thị Thu Trang',     'ThS.',    'Chuyên viên Kế hoạch – Học vụ',  'Nữ',  'qt02@example.edu.vn', '0900000002', 'P_DT',    ['QUAN_TRI_DAO_TAO']],

        // Khoa Hệ thống thông tin (12 GV mẫu)
        ['002625', 'Phạm Minh Tuấn',         'ThS.',    'Giảng viên',                     'Nam', 'gv01@example.edu.vn', '0900110001', 'K_HTTT',  ['GIANG_VIEN', 'CO_VAN_HOC_TAP']],
        ['001101', 'Nguyễn Quốc Bảo',        'PGS.TS.', 'Giảng viên cao cấp',             'Nam', 'gv02@example.edu.vn', '0900110002', 'K_HTTT',  ['GIANG_VIEN', 'CO_VAN_HOC_TAP']],
        ['001102', 'Lê Thị Minh Châu',       'TS.',     'Giảng viên chính',               'Nữ',  'gv03@example.edu.vn', '0900110003', 'K_HTTT',  ['GIANG_VIEN']],
        ['001103', 'Trần Hoàng Dũng',        'TS.',     'Giảng viên chính',               'Nam', 'gv04@example.edu.vn', '0900110004', 'K_HTTT',  ['GIANG_VIEN', 'QUAN_TRI_DAO_TAO']],
        ['001104', 'Võ Thành Đạt',           'PGS.TS.', 'Giảng viên cao cấp',             'Nam', 'gv05@example.edu.vn', '0900110005', 'K_HTTT',  ['GIANG_VIEN']],
        ['001105', 'Đặng Quang Huy',         'TS.',     'Giảng viên chính',               'Nam', 'gv06@example.edu.vn', '0900110006', 'K_HTTT',  ['GIANG_VIEN']],
        ['001106', 'Bùi Tuấn Kiệt',          'ThS.',    'Giảng viên',                     'Nam', 'gv07@example.edu.vn', '0900110007', 'K_HTTT',  ['GIANG_VIEN']],
        ['001107', 'Huỳnh Ngọc Lan',         'ThS.',    'Giảng viên',                     'Nữ',  'gv08@example.edu.vn', '0900110008', 'K_HTTT',  ['GIANG_VIEN']],
        ['001108', 'Ngô Thị Phương Linh',    'ThS.',    'Giảng viên',                     'Nữ',  'gv09@example.edu.vn', '0900110009', 'K_HTTT',  ['GIANG_VIEN']],
        ['001109', 'Phan Thị Hồng Mai',      'ThS.',    'Giảng viên',                     'Nữ',  'gv10@example.edu.vn', '0900110010', 'K_HTTT',  ['GIANG_VIEN']],
        ['001110', 'Đỗ Thị Kim Ngân',        'ThS.',    'Giảng viên',                     'Nữ',  'gv11@example.edu.vn', '0900110011', 'K_HTTT',  ['GIANG_VIEN']],
        ['001111', 'Lý Hoàng Phúc',          'ThS.',    'Giảng viên',                     'Nam', 'gv12@example.edu.vn', '0900110012', 'K_HTTT',  ['GIANG_VIEN']],

        // Khoa Công nghệ thông tin (7 GV mẫu)
        ['001533', 'Nguyễn Văn Bình',        'PGS.TS.', 'Trưởng khoa',                    'Nam', 'gv13@example.edu.vn', '0900120013', 'K_CNTT',  ['GIANG_VIEN']],
        ['001943', 'Trần Đức Cường',         'TS.',     'Phó trưởng khoa',                'Nam', 'gv14@example.edu.vn', '0900120014', 'K_CNTT',  ['GIANG_VIEN', 'QUAN_TRI_DAO_TAO']],
        ['001944', 'Lê Minh Hải',            'TS.',     'Phó trưởng khoa',                'Nam', 'gv15@example.edu.vn', '0900120015', 'K_CNTT',  ['GIANG_VIEN']],
        ['002626', 'Phạm Gia Hưng',          'TS.',     'Giảng viên',                     'Nam', 'gv16@example.edu.vn', '0900120016', 'K_CNTT',  ['GIANG_VIEN']],
        ['001043', 'Võ Nhật Khang',          'TS.',     'Giảng viên chính',               'Nam', 'gv17@example.edu.vn', '0900120017', 'K_CNTT',  ['GIANG_VIEN']],
        ['001044', 'Đặng Thanh Long',        'TS.',     'Phó Hiệu trưởng',                'Nam', 'gv18@example.edu.vn', '0900120018', 'K_CNTT',  ['GIANG_VIEN']],
        ['001945', 'Bùi Thị Thanh Nhàn',     'TS.',     'Giảng viên',                     'Nữ',  'gv19@example.edu.vn', '0900120019', 'K_CNTT',  ['GIANG_VIEN']],

        // Khoa Công nghệ phần mềm (7 GV mẫu)
        ['001201', 'Huỳnh Quốc Nam',         'TS.',     'Trưởng khoa',                    'Nam', 'gv20@example.edu.vn', '0900130020', 'K_CNPM',  ['GIANG_VIEN']],
        ['001202', 'Nguyễn Thị Ngọc Oanh',   'TS.',     'Giảng viên chính',               'Nữ',  'gv21@example.edu.vn', '0900130021', 'K_CNPM',  ['GIANG_VIEN']],
        ['001203', 'Trần Thị Quỳnh Phương',  'TS.',     'Giảng viên chính',               'Nữ',  'gv22@example.edu.vn', '0900130022', 'K_CNPM',  ['GIANG_VIEN']],
        ['001204', 'Lê Anh Quân',            'TS.',     'Giảng viên',                     'Nam', 'gv23@example.edu.vn', '0900130023', 'K_CNPM',  ['GIANG_VIEN']],
        ['001205', 'Phạm Hữu Sơn',           'TS.',     'Giảng viên',                     'Nam', 'gv24@example.edu.vn', '0900130024', 'K_CNPM',  ['GIANG_VIEN']],
        ['001206', 'Võ Minh Tâm',            'TS.',     'Giảng viên',                     'Nam', 'gv25@example.edu.vn', '0900130025', 'K_CNPM',  ['GIANG_VIEN']],
        ['001207', 'Đặng Công Thành',        'TS.',     'Giảng viên',                     'Nam', 'gv26@example.edu.vn', '0900130026', 'K_CNPM',  ['GIANG_VIEN']],

        // Khoa Mạng máy tính và truyền thông (7 GV mẫu)
        ['001301', 'Bùi Tiến Thịnh',         'TS.',     'Trưởng khoa',                    'Nam', 'gv27@example.edu.vn', '0900140027', 'K_MMT',   ['GIANG_VIEN']],
        ['001302', 'Huỳnh Văn Toàn',         'PGS.TS.', 'Giảng viên cao cấp',             'Nam', 'gv28@example.edu.vn', '0900140028', 'K_MMT',   ['GIANG_VIEN']],
        ['001303', 'Ngô Minh Trí',           'TS.',     'Phó Hiệu trưởng',                'Nam', 'gv29@example.edu.vn', '0900140029', 'K_MMT',   ['GIANG_VIEN']],
        ['001304', 'Phan Thị Mỹ Tiên',       'TS.',     'Giảng viên',                     'Nữ',  'gv30@example.edu.vn', '0900140030', 'K_MMT',   ['GIANG_VIEN']],
        ['001305', 'Đỗ Hoàng Trung',         'TS.',     'Giảng viên',                     'Nam', 'gv31@example.edu.vn', '0900140031', 'K_MMT',   ['GIANG_VIEN']],
        ['001306', 'Lý Quang Vinh',          'ThS.',    'Giảng viên',                     'Nam', 'gv32@example.edu.vn', '0900140032', 'K_MMT',   ['GIANG_VIEN']],
        ['001307', 'Nguyễn Anh Vũ',          'ThS.',    'Giảng viên',                     'Nam', 'gv33@example.edu.vn', '0900140033', 'K_MMT',   ['GIANG_VIEN']],

        // Khoa Khoa học máy tính (5 GV mẫu)
        ['001401', 'Trần Thị Khánh Vy',      'TS.',     'Trưởng khoa',                    'Nữ',  'gv34@example.edu.vn', '0900150034', 'K_KHMT',  ['GIANG_VIEN']],
        ['001402', 'Lê Quốc Thắng',          'PGS.TS.', 'Giảng viên cao cấp',             'Nam', 'gv35@example.edu.vn', '0900150035', 'K_KHMT',  ['GIANG_VIEN']],
        ['002870', 'Phạm Thị Thu Yên',       'ThS.',    'Giảng viên',                     'Nữ',  'gv36@example.edu.vn', '0900150036', 'K_KHMT',  ['GIANG_VIEN']],
        ['001404', 'Võ Thanh Nhân',          'TS.',     'Giảng viên',                     'Nam', 'gv37@example.edu.vn', '0900150037', 'K_KHMT',  ['GIANG_VIEN']],
        ['001405', 'Đặng Minh Triết',        'ThS.',    'Giảng viên',                     'Nam', 'gv38@example.edu.vn', '0900150038', 'K_KHMT',  ['GIANG_VIEN']],

        // Khoa Truyền thông đa phương tiện (5 GV mẫu)
        ['001501', 'Bùi Quốc Việt',          'TS.',     'Hiệu trưởng',                    'Nam', 'gv39@example.edu.vn', '0900160039', 'K_TTDPT', ['GIANG_VIEN']],
        ['001502', 'Huỳnh Nhật Minh',        'TS.',     'Trưởng khoa',                    'Nam', 'gv40@example.edu.vn', '0900160040', 'K_TTDPT', ['GIANG_VIEN']],
        ['002454', 'Ngô Thị Bảo Trâm',       'TS.',     'Giảng viên',                     'Nữ',  'gv41@example.edu.vn', '0900160041', 'K_TTDPT', ['GIANG_VIEN']],
        ['001504', 'Phan Đức Anh',           'ThS.',    'Giảng viên',                     'Nam', 'gv42@example.edu.vn', '0900160042', 'K_TTDPT', ['GIANG_VIEN']],
        ['001505', 'Đỗ Thị Thảo Nguyên',     'ThS.',    'Giảng viên',                     'Nữ',  'gv43@example.edu.vn', '0900160043', 'K_TTDPT', ['GIANG_VIEN']],

        // Khoa Giáo dục Thể chất (4 GV phụ trách các học phần TC*)
        ['GDTC01', 'Nguyễn Thanh Tùng',      'ThS.',    'Giảng viên Giáo dục Thể chất',   'Nam', 'gv44@example.edu.vn', '0900210044', 'K_GDTC',     ['GIANG_VIEN']],
        ['GDTC02', 'Trần Minh Quang',        'ThS.',    'Giảng viên Giáo dục Thể chất',   'Nam', 'gv45@example.edu.vn', '0900210045', 'K_GDTC',     ['GIANG_VIEN']],
        ['GDTC03', 'Lê Thị Hồng Nhung',      'ThS.',    'Giảng viên Giáo dục Thể chất',   'Nữ',  'gv46@example.edu.vn', '0900210046', 'K_GDTC',     ['GIANG_VIEN']],
        ['GDTC04', 'Phạm Quốc Khánh',        'CN.',     'Giảng viên Giáo dục Thể chất',   'Nam', 'gv47@example.edu.vn', '0900210047', 'K_GDTC',     ['GIANG_VIEN']],

        // Trung tâm GDQP & An ninh (4 GV phụ trách các học phần QP*)
        ['GDQP01', 'Võ Văn Hùng',            'ThS.',    'Giảng viên GDQP & An ninh',      'Nam', 'gv48@example.edu.vn', '0900220048', 'TT_GDQP',    ['GIANG_VIEN']],
        ['GDQP02', 'Đặng Hữu Phước',         'ThS.',    'Giảng viên GDQP & An ninh',      'Nam', 'gv49@example.edu.vn', '0900220049', 'TT_GDQP',    ['GIANG_VIEN']],
        ['GDQP03', 'Huỳnh Tấn Lợi',          'ThS.',    'Giảng viên GDQP & An ninh',      'Nam', 'gv50@example.edu.vn', '0900220050', 'TT_GDQP',    ['GIANG_VIEN']],
        ['GDQP04', 'Bùi Văn Dũng',           'CN.',     'Giảng viên GDQP & An ninh',      'Nam', 'gv51@example.edu.vn', '0900220051', 'TT_GDQP',    ['GIANG_VIEN']],

        // Khối Khoa học Cơ bản & Ngoại ngữ (6 GV phụ trách Toán, Ngoại ngữ, LLCT, Pháp luật, Kỹ năng)
        ['DC0001', 'Nguyễn Thị Kim Loan',    'TS.',     'Giảng viên Toán ứng dụng',       'Nữ',  'gv52@example.edu.vn', '0900230052', 'K_DAICUONG', ['GIANG_VIEN']],
        ['DC0002', 'Lê Hoàng Nam',           'TS.',     'Giảng viên Toán – Thống kê',     'Nam', 'gv53@example.edu.vn', '0900230053', 'K_DAICUONG', ['GIANG_VIEN']],
        ['DC0003', 'Trần Thị Bích Ngọc',     'ThS.',    'Giảng viên Tiếng Anh',           'Nữ',  'gv54@example.edu.vn', '0900230054', 'K_DAICUONG', ['GIANG_VIEN']],
        ['DC0004', 'Phạm Thị Mỹ Duyên',      'ThS.',    'Giảng viên Ngoại ngữ',           'Nữ',  'gv55@example.edu.vn', '0900230055', 'K_DAICUONG', ['GIANG_VIEN']],
        ['DC0005', 'Đoàn Văn Hậu',           'TS.',     'Giảng viên Lý luận chính trị',   'Nam', 'gv56@example.edu.vn', '0900230056', 'K_DAICUONG', ['GIANG_VIEN']],
        ['DC0006', 'Ngô Thị Phương Thảo',    'ThS.',    'Giảng viên Pháp luật & Kỹ năng', 'Nữ',  'gv57@example.edu.vn', '0900230057', 'K_DAICUONG', ['GIANG_VIEN']],
    ];

    $taiKhoanRows = [];
    $canBoRows = [];
    $phanQuyenMap = []; // "user|role" => true
    $lecturersByDV = [];
    $itLecturers = [];
    $generalEdDVs = ['K_GDTC', 'TT_GDQP', 'K_DAICUONG'];

    foreach ($canBoSpec as $cb) {
        $taiKhoanRows[] = [$cb[0], $defaultPasswordHash, 'Hoat_dong', null];
        $canBoRows[] = [$cb[0], $cb[1], $cb[2], $cb[3], $cb[4], $cb[5], $cb[6], $cb[7]];
        foreach ($cb[8] as $r) {
            $phanQuyenMap[$cb[0] . '|' . $r] = [$cb[0], $r];
        }
        if ($cb[7] !== 'P_DT') {
            $lecturersByDV[$cb[7]][] = $cb[0];
            if (!in_array($cb[7], $generalEdDVs, true)) {
                $itLecturers[] = $cb[0];
            }
        }
    }

    batchInsert($pdo, 'TAI_KHOAN', ['Ten_dang_nhap', 'Mat_khau_hash', 'Trang_thai', 'Lan_dang_nhap_cuoi'], $taiKhoanRows);
    batchInsert($pdo, 'CAN_BO', ['Ma_CB', 'Ho_ten', 'Hoc_ham_hoc_vi', 'Chuc_vu', 'Gioi_tinh', 'Email', 'SDT', 'Ma_DV'], $canBoRows);

    // ------------------------------------------------------------------------
    // 6. LỚP CHUYÊN NGÀNH (K47..K52 x các ngành tương ứng, cố vấn đúng khoa)
    // ------------------------------------------------------------------------
    $majorClassCode = [
        '7480201' => 'V7',
        '7480103' => '96',
        '7480104' => '95', // DI2395A1 = HTTT K49
        '7480101' => '97',
        '7480107' => 'A9',
        '7480102' => 'T9',
        '7480202' => 'Z6',
        '7320104' => 'M5',
    ];

    $lopCNRows = [];
    $lopCNLookup = []; // [Ma_khoa][Ma_nganh] => Ma_lop_CN
    $advisorCursor = [];

    foreach ($khoaRows as $k) {
        $maKhoa = $k[0];
        $yy = substr((string)$k[1], -2);
        foreach ($nganhRows as $n) {
            $maNganh = $n[0];
            // Ngành Trí tuệ nhân tạo (7480107) mở tuyển sinh từ K51 (2025)
            if ($maNganh === '7480107' && $k[1] < 2025) {
                continue;
            }
            $maDV = $n[2];
            $maLopCN = 'DI' . $yy . $majorClassCode[$maNganh] . 'A1';
            $tenLopCN = $n[1] . ' ' . $maKhoa . ' - Lớp A1';

            // Gán cố định 002625 (ThS. Phạm Minh Tuấn) làm cố vấn lớp DI2395A1
            if ($maLopCN === 'DI2395A1') {
                $maCoVan = '002625';
            } else {
                $pool = $lecturersByDV[$maDV];
                $idx = $advisorCursor[$maDV] ?? 0;
                $maCoVan = $pool[$idx % count($pool)];
                $advisorCursor[$maDV] = $idx + 1;
            }

            $phanQuyenMap[$maCoVan . '|CO_VAN_HOC_TAP'] = [$maCoVan, 'CO_VAN_HOC_TAP'];
            $lopCNRows[] = [$maLopCN, $tenLopCN, $maNganh, $maKhoa, $maCoVan];
            $lopCNLookup[$maKhoa][$maNganh] = $maLopCN;
        }
    }

    batchInsert($pdo, 'PHAN_QUYEN', ['Ten_dang_nhap', 'Ma_vai_tro'], array_values($phanQuyenMap));
    batchInsert($pdo, 'LOP_CHUYEN_NGANH', ['Ma_lop_CN', 'Ten_lop_CN', 'Ma_nganh', 'Ma_khoa', 'Ma_CB_co_van'], $lopCNRows);

    // ------------------------------------------------------------------------
    // 7, 8, 9. NẠP 100% DỮ LIỆU GỐC CHÍNH THỨC TỪ 8 FILE PDF "KHHT MẪU KHÓA 52"
    //          (docs/khht_mau_k52/parsed_khht_k52.json — Trường CNTT&TT, ĐHCT)
    // ------------------------------------------------------------------------
    $k52JsonPath = __DIR__ . '/../docs/khht_mau_k52/parsed_khht_k52.json';
    if (!is_file($k52JsonPath)) {
        throw new RuntimeException("Không tìm thấy tệp dữ liệu chuẩn K52: {$k52JsonPath}");
    }
    $k52Data = json_decode((string)file_get_contents($k52JsonPath), true);
    if (!is_array($k52Data) || empty($k52Data['courses']) || empty($k52Data['majors'])) {
        throw new RuntimeException("Dữ liệu parsed_khht_k52.json không hợp lệ.");
    }

    $monHocRows = [];
    $monMap = [];
    foreach ($k52Data['courses'] as $code => $c) {
        $khoi = ($c['khoi_kien_thuc'] === 'DAI_CUONG') ? 'DAI_CUONG' : 'CHUYEN_NGANH';
        $dktc = isset($c['dieu_kien_tin_chi']) && $c['dieu_kien_tin_chi'] !== null ? (int)$c['dieu_kien_tin_chi'] : null;
        $monHocRows[] = [
            $code,
            $c['ten_mon'],
            (int)$c['so_tin_chi'],
            (int)$c['so_tiet_lt'],
            (int)$c['so_tiet_th'],
            $khoi,
            (int)$c['la_dieu_kien'],
            (int)$c['khong_tinh_gpa'],
            (int)$c['khong_xep_tkb'],
            $c['ma_dv_quan_ly'] ?? null,
            $dktc,
        ];
        $monMap[$code] = [
            'tc'        => (int)$c['so_tin_chi'],
            'lt'        => (int)$c['so_tiet_lt'],
            'th'        => (int)$c['so_tiet_th'],
            'khoi'      => $khoi,
            'la_dk'     => (int)$c['la_dieu_kien'],
            'khong_gpa' => (int)$c['khong_tinh_gpa'],
            'khong_tkb' => (int)$c['khong_xep_tkb'],
            'ma_dv'     => $c['ma_dv_quan_ly'] ?? null,
        ];
    }

    batchInsert(
        $pdo,
        'MON_HOC',
        ['Ma_mon', 'Ten_mon', 'So_tin_chi', 'So_tiet_LT', 'So_tiet_TH', 'Khoi_kien_thuc', 'La_dieu_kien', 'Khong_tinh_GPA', 'Khong_xep_TKB', 'Ma_DV_quan_ly', 'Dieu_kien_tin_chi'],
        $monHocRows
    );

    // 8. YÊU CẦU TIÊN QUYẾT / SONG HÀNH TỪ 8 PDF GỐC K52
    $resolveK52Code = static function (string $c) use ($monMap): ?string {
        if (isset($monMap[$c])) return $c;
        if (isset($monMap[$c . 'E'])) return $c . 'E';
        if (str_ends_with($c, 'E') && isset($monMap[substr($c, 0, -1)])) return substr($c, 0, -1);
        return null;
    };
    $tienQuyetMap = [];
    foreach ($k52Data['courses'] as $code => $c) {
        foreach (($c['tien_quyet'] ?? []) as $tqRaw) {
            $tq = $resolveK52Code((string)$tqRaw);
            if ($tq !== null && $tq !== $code) {
                $tienQuyetMap[$code . '|' . $tq] = [$code, $tq, 'Tien_quyet'];
            }
        }
        foreach (($c['song_hanh'] ?? []) as $shRaw) {
            $sh = $resolveK52Code((string)$shRaw);
            if ($sh !== null && $sh !== $code && !isset($tienQuyetMap[$code . '|' . $sh])) {
                $tienQuyetMap[$code . '|' . $sh] = [$code, $sh, 'Song_hanh'];
            }
        }
    }
    batchInsert($pdo, 'YEU_CAU_TIEN_QUYET', ['Ma_mon', 'Ma_mon_tien_quyet', 'Loai_rang_buoc'], array_values($tienQuyetMap));

    // 9. KHHT_MAU (13 HỌC KỲ · 161 TÍN CHỈ / NGÀNH) & CHI_TIET_CTDT TỪ 8 PDF GỐC K52
    $khhtMauByMajor = [];
    $khhtMauRows = [];
    $ctdtRows = [];
    $nicheElectivesByMajor = [];

    foreach ($k52Data['majors'] as $m) {
        $maNganh = $m['ma_nganh'];
        $khhtMauByMajor[$maNganh] = [];
        $inMauSet = [];
        foreach ($m['khht_mau'] as $kItem) {
            $hkThu = (int)$kItem['hoc_ky_thu'];
            $mm    = (string)$kItem['ma_mon'];
            $khhtMauByMajor[$maNganh][$hkThu][] = $mm;
            $khhtMauRows[] = [$maNganh, $hkThu, $mm];
            $inMauSet[$mm] = true;
        }

        $ctdtSeen = [];
        $gdtcAdded = false;
        $altPool = [];
        foreach ($m['semesters'] as $sem) {
            foreach ($sem['courses'] as $c) {
                $mm = (string)$c['ma_mon'];
                if ($mm === 'TC100') {
                    if (!$gdtcAdded) {
                        foreach (['TC003', 'TC004', 'TC019'] as $gc) {
                            $ctdtSeen[$gc] = [$maNganh, $gc, 0, 'GDTC'];
                        }
                        $gdtcAdded = true;
                    }
                    continue;
                }
                if (!isset($ctdtSeen[$mm])) {
                    $ctdtSeen[$mm] = [$maNganh, $mm, (int)$c['bat_buoc'], $c['nhom_tu_chon']];
                } elseif ((int)$c['bat_buoc'] === 1) {
                    $ctdtSeen[$mm][2] = 1;
                }
                if ((int)$c['bat_buoc'] === 0 && (int)$c['so_tin_chi'] === 3 && !isset($inMauSet[$mm]) && !in_array($mm, $altPool, true)) {
                    $altPool[] = $mm;
                }
            }
        }
        foreach ($ctdtSeen as $row) {
            $ctdtRows[] = $row;
        }
        $nicheElectivesByMajor[$maNganh] = array_slice($altPool, 0, 4);
    }

    batchInsert($pdo, 'KHHT_MAU', ['Ma_nganh', 'Hoc_ky_thu', 'Ma_mon'], $khhtMauRows);
    batchInsert($pdo, 'CHI_TIET_CTDT', ['Ma_nganh', 'Ma_mon', 'Bat_buoc', 'Nhom_tu_chon'], $ctdtRows);

    // *** KIỂM TOÁN CỨNG 161 TÍN CHỈ CHO TẤT CẢ 8 NGÀNH ***
    $auditCredits = $pdo->query("
        SELECT n.Ma_nganh, n.Ten_nganh, COALESCE(SUM(m.So_tin_chi), 0) AS tong_tc
        FROM NGANH_DAO_TAO n
        LEFT JOIN KHHT_MAU km ON n.Ma_nganh = km.Ma_nganh
        LEFT JOIN MON_HOC m ON km.Ma_mon = m.Ma_mon
        GROUP BY n.Ma_nganh, n.Ten_nganh
        ORDER BY n.Ma_nganh
    ")->fetchAll();

    foreach ($auditCredits as $ac) {
        if ((int)$ac['tong_tc'] !== 161) {
            throw new RuntimeException(sprintf(
                "LỖI KIỂM TOÁN KHHT_MAU: Ngành %s (%s) có %d tín chỉ, yêu cầu BẮT BUỘC ĐÚNG 161 tín chỉ!",
                $ac['Ma_nganh'],
                $ac['Ten_nganh'],
                $ac['tong_tc']
            ));
        }
    }

    // ------------------------------------------------------------------------
    // 10. LỊCH HỌC VỤ ĐỘNG (NH2122..NH3435 — tối đa 9 năm theo QĐ 3266), ĐỢT HỌC VỤ, QUY ĐỊNH, HỌC PHÍ
    // ------------------------------------------------------------------------
    $namHocRows = [];
    $hknhRows = [];
    $quyDinhRows = [];
    $hocPhiCfgRows = [];

    for ($y = 2021; $y <= 2034; $y++) {
        $maNH = sprintf('NH%02d%02d', $y % 100, ($y + 1) % 100);
        $tenNH = sprintf('%d-%d', $y, $y + 1);
        $namHocRows[] = [$maNH, $tenNH, $y];

        // 3 học kỳ chính thức ngang hàng theo QĐ 3266/QĐ-ĐHCT (Điều 6):
        // - HK1 (tuần 37–51): 15 tuần (12 tuần dạy & học + 3 tuần ôn & thi)
        // - HK2 (tuần 01–17): 17 tuần (12 tuần dạy & học + 2 tuần nghỉ Tết + 3 tuần ôn & thi)
        // - HK3 (tuần 20–34): 15 tuần (12 tuần dạy & học + 3 tuần ôn & thi)
        // Các tuần nghỉ giữa học kỳ: tuần 18–19, 35–36, 52–53.
        $hk1Start = (new DateTimeImmutable())->setISODate($y, 37, 1);
        $hk1End   = $hk1Start->modify('+104 days'); // đúng 15 tuần (105 ngày)
        $hk2Start = (new DateTimeImmutable())->setISODate($y + 1, 1, 1);
        $hk2End   = $hk2Start->modify('+118 days'); // đúng 17 tuần (119 ngày, gồm 2 tuần Tết)
        $hk3Start = (new DateTimeImmutable())->setISODate($y + 1, 20, 1);
        $hk3End   = $hk3Start->modify('+104 days'); // đúng 15 tuần (105 ngày)

        $termsMeta = [
            ['HK1', $hk1Start->format('Y-m-d'), $hk1End->format('Y-m-d')],
            ['HK2', $hk2Start->format('Y-m-d'), $hk2End->format('Y-m-d')],
            ['HK3', $hk3Start->format('Y-m-d'), $hk3End->format('Y-m-d')],
        ];

        foreach ($termsMeta as [$maHK, $bd, $kt]) {
            if ($y < 2026) {
                $tt = 'Da_ket_thuc';
            } elseif ($y === 2026 && $maHK === 'HK1') {
                $tt = 'Dang_hoc';
            } else {
                $tt = 'Sap_toi';
            }
            $hknhRows[] = [$maNH, $maHK, $bd, $kt, $tt];

            // Cả 3 học kỳ HK1, HK2, HK3 đều ngang hàng: 20 TC tối đa, 14 TC cảnh báo
            $quyDinhRows[] = [
                $maNH,
                $maHK,
                20,
                14,
                1,
                1,
                1,
                '90 Lý Tự Trọng - TP. Cần Thơ',
                'Nhóm 6: Trường Công nghệ Thông tin và Truyền thông (các khoa chuyên môn CNTT, CNPM, HTTT, KHMT, MMT&TT, TTĐPT).',
            ];

            $hocPhiCfgRows[] = [$maNH, $maHK, 'V', 'DAI_CUONG',    695000, 0];
            $hocPhiCfgRows[] = [$maNH, $maHK, 'V', 'CHUYEN_NGANH', 832000, 0];
        }
    }

    batchInsert($pdo, 'NAM_HOC', ['Ma_nam_hoc', 'Ten_nam_hoc', 'Nam_bat_dau'], $namHocRows);
    batchInsert($pdo, 'HOC_KY', ['Ma_HK', 'Ten_HK', 'Thu_tu'], [
        ['HK1', 'Học kỳ 1', 1],
        ['HK2', 'Học kỳ 2', 2],
        ['HK3', 'Học kỳ 3', 3],
    ]);
    batchInsert($pdo, 'HOC_KY_NAM_HOC', ['Ma_nam_hoc', 'Ma_HK', 'Ngay_bat_dau', 'Ngay_ket_thuc', 'Trang_thai'], $hknhRows);
    batchInsert(
        $pdo,
        'QUY_DINH_DANG_KY',
        ['Ma_nam_hoc', 'Ma_HK', 'Tin_chi_toi_da', 'Tin_chi_toi_da_canh_bao', 'Kiem_tra_tien_quyet', 'Kiem_tra_trung_lich', 'Hien_thi_hoc_phi', 'Noi_dong_hoc_phi', 'Mo_ta_nhom_khoa'],
        $quyDinhRows
    );
    batchInsert(
        $pdo,
        'CAU_HINH_HOC_PHI',
        ['Ma_nam_hoc', 'Ma_HK', 'Khoi_nganh', 'Khoi_kien_thuc', 'Don_gia_tin_chi', 'Muc_mien_giam_mac_dinh'],
        $hocPhiCfgRows
    );

    // Đợt học vụ khớp tháng 12/2026 — chi tiết hóa ĐKHP HK2 2026–2027 theo Khóa & 6 Nhóm khoa chuẩn ĐHCT
    $dotHocVuRows = [];
    $dkhpSchedules = [
        ['K49_TRO_VE_TRUOC', 'Khóa 49 trở về trước', '2026-11-30', ['07:30:00', '08:30:00', '09:30:00', '13:30:00', '14:30:00', '15:30:00']],
        ['K50',              'Khóa 50',              '2026-12-01', ['07:30:00', '08:30:00', '09:30:00', '13:30:00', '14:30:00', '15:30:00']],
        ['K51',              'Khóa 51',              '2026-12-02', ['07:30:00', '08:30:00', '09:30:00', '13:30:00', '14:30:00', '15:30:00']],
        ['K52',              'Khóa 52',              '2026-12-02', ['16:30:00', '17:00:00', '17:30:00', '18:00:00', '18:30:00', '19:00:00']],
    ];
    $nhomOrder = [3, 5, 4, 2, 1, 6]; // Thứ tự lệch giờ chuẩn cổng dkmhfe (Nhóm 6: Trường CNTT&TT & Thủy sản)
    foreach ($dkhpSchedules as [$khoaCode, $khoaLbl, $startDate, $times]) {
        foreach ($nhomOrder as $idx => $nhomKhoa) {
            $dotHocVuRows[] = [
                "Đợt 1 ĐKHP HK2 2026–2027 ({$khoaLbl} — Nhóm khoa {$nhomKhoa})",
                'DANG_KY_HOC_PHAN', 'NH2627', 'HK2', $khoaCode, $nhomKhoa,
                "{$startDate} {$times[$idx]}", '2026-12-20 23:59:59', 'Mo',
                $nhomKhoa === 6
                    ? "Áp dụng cho {$khoaLbl}, Nhóm 6 (Trường Công nghệ Thông tin và Truyền thông, Trường Thủy sản)."
                    : "Áp dụng cho {$khoaLbl}, Nhóm khoa {$nhomKhoa} theo phân nhóm Đại học Cần Thơ.",
            ];
        }
    }
    $dotHocVuRows[] = [
        'Đợt Rút học phần Học kỳ 2 năm học 2026–2027',
        'RUT_HOC_PHAN', 'NH2627', 'HK2', 'ALL', null,
        '2027-01-18 00:00:00', '2027-02-15 23:59:59', 'Mo',
        'Áp dụng trong giai đoạn đầu HK2 2026–2027 theo Quy chế học vụ Đại học Cần Thơ (môn rút ghi điểm W, vẫn đóng đủ học phí).',
    ];
    $dotHocVuRows[] = [
        'Đợt Nhập điểm kết thúc học phần Học kỳ 1 năm học 2026–2027',
        'NHAP_DIEM', 'NH2627', 'HK1', 'ALL', null,
        '2026-12-01 00:00:00', '2026-12-31 23:59:59', 'Mo',
        'Giảng viên nhập điểm đánh giá học phần HK1 2026–2027 trước ngày 31/12/2026.',
    ];
    $dotHocVuRows[] = [
        'Đợt Lập và điều chỉnh Kế hoạch học tập (KHHT) Học kỳ 2 năm học 2026–2027',
        'LAP_KHHT', 'NH2627', 'HK2', 'ALL', null,
        '2026-11-01 00:00:00', '2026-12-31 23:59:59', 'Mo',
        'Sinh viên rà soát và điều chỉnh danh sách học phần dự kiến học trong HK2 2026–2027 để Trường tổng hợp nhu cầu mở lớp.',
    ];
    batchInsert(
        $pdo,
        'DOT_HOC_VU',
        ['Ten_dot', 'Loai_dot', 'Ma_nam_hoc', 'Ma_HK', 'Khoa_ap_dung', 'Nhom_khoa', 'Thoi_gian_bat_dau', 'Thoi_gian_ket_thuc', 'Trang_thai', 'Ghi_chu'],
        $dotHocVuRows
    );

    // 10 Thông báo học vụ thực tế
    $thongBaoRows = [
        [
            'Thông báo lịch đăng ký học phần Học kỳ 2 năm học 2026–2027 (Đợt 1)',
            'Phòng Đào tạo thông báo mở đợt 1 đăng ký học phần HK2 năm học 2026–2027 từ 07:30 ngày 30/11/2026 đến 23:59 ngày 20/12/2026 cho sinh viên các khóa K47 đến K52 (Nhóm 1–6). Sinh viên cần hoàn tất KHHT trước khi đăng ký lớp.',
            1, '2026-11-28 08:00:00', 'QT001', 1
        ],
        [
            'Triển khai tổng hợp nhu cầu mở lớp học phần HK2 2026–2027 từ KHHT',
            'Trường Công nghệ Thông tin và Truyền thông tiến hành thống kê nhu cầu học phần từ KHHT của sinh viên K47–K52 để phê duyệt mở lớp. Các học phần có số lượng đăng ký nhu cầu dưới 15 sinh viên sẽ được xem xét ghép lớp hoặc chuyển kỳ.',
            1, '2026-11-25 09:30:00', '001943', 1
        ],
        [
            'Nhắc nhở giảng viên nhập điểm kết thúc học phần HK1 năm học 2026–2027',
            'Hệ thống nhập điểm HK1 năm học 2026–2027 mở từ ngày 01/12/2026 đến hết ngày 31/12/2026. Đề nghị quý Thầy/Cô hoàn tất nhập điểm đúng tiến độ để kịp xét học phần tiên quyết cho HK2.',
            1, '2026-12-01 08:15:00', 'QT001', 1
        ],
        [
            'Quy định mức thu học phí khối ngành V năm học 2026–2027',
            'Đơn giá tín chỉ áp dụng cho các ngành Kỹ sư Trường CNTT&TT (Khối V) năm học 2026–2027: Khối kiến thức đại cương 695.000đ/tín chỉ; Khối kiến thức chuyên ngành 832.000đ/tín chỉ. Địa điểm đối chiếu/nộp trực tiếp: 90 Lý Tự Trọng - TP. Cần Thơ.',
            0, '2026-11-20 10:00:00', 'QT002', 1
        ],
        [
            'Thông báo thời gian rút học phần HK2 năm học 2026–2027',
            'Sinh viên có nhu cầu rút bớt học phần đã đăng ký ở HK2 năm học 2026–2027 thực hiện trực tuyến từ 00:00 ngày 18/01/2027 đến 23:59 ngày 15/02/2027. Sau thời hạn này hệ thống tự động khóa chức năng rút học phần.',
            0, '2026-12-02 14:00:00', 'QT002', 1
        ],
        [
            'Hướng dẫn đăng ký Niên luận ngành và Thực tập doanh nghiệp cho sinh viên K49',
            'Sinh viên Khóa 49 dự kiến thực hiện Niên luận ngành và Thực tập doanh nghiệp (5 TC) trong HK2 2026–2027 cần kiểm tra điều kiện đạt Niên luận cơ sở và cập nhật đầy đủ vào KHHT trước ngày 15/12/2026.',
            0, '2026-12-03 08:45:00', '001103', 1
        ],
        [
            'Lưu ý về định mức tín chỉ đăng ký đối với sinh viên diện cảnh báo học vụ',
            'Theo Quy chế đào tạo trình độ đại học của Trường Đại học Cần Thơ, sinh viên bình thường được đăng ký tối đa 20 tín chỉ/học kỳ chính; sinh viên đang ở trạng thái Cảnh báo học vụ chỉ được đăng ký tối đa 14 tín chỉ/học kỳ.',
            0, '2026-11-18 15:20:00', 'QT001', 1
        ],
        [
            'Lịch tiếp sinh viên và tư vấn KHHT của Cố vấn học tập Trường CNTT&TT',
            'Cố vấn học tập các lớp chuyên ngành K47–K52 tổ chức buổi sinh hoạt cố vấn và rà soát KHHT HK2 2026–2027 từ ngày 05/12/2026 đến 12/12/2026 tại Văn phòng các Khoa chuyên môn.',
            0, '2026-12-04 09:00:00', '001103', 1
        ],
        [
            'Thông báo xét miễn học phần Ngoại ngữ căn bản (điểm M) đợt tháng 12/2026',
            'Sinh viên đã có chứng chỉ tiếng Anh tương đương B1/IELTS theo quy định nộp hồ sơ xét miễn học phần XH023–XH025 tại Phòng Đào tạo. Các học phần được miễn ghi nhận điểm M, tính vào tín chỉ tích lũy và không tính vào GPA.',
            0, '2026-11-15 11:10:00', 'QT002', 1
        ],
        [
            'Hướng dẫn bảo mật tài khoản cổng thông tin Quản lý Đào tạo CTU',
            'Sinh viên và cán bộ giảng viên vui lòng thay đổi mật khẩu mặc định sau lần đăng nhập đầu tiên và không chia sẻ thông tin tài khoản trong thời gian cao điểm đăng ký học phần.',
            0, '2026-11-10 07:45:00', '001943', 1
        ],
    ];
    batchInsert(
        $pdo,
        'THONG_BAO',
        ['Tieu_de', 'Noi_dung', 'Noi_bat', 'Ngay_dang', 'Nguoi_dang', 'Hien_thi'],
        $thongBaoRows
    );

    // ------------------------------------------------------------------------
    // 11. PHÒNG HỌC & CƠ SỞ VẬT CHẤT CHUẨN SƠ ĐỒ KHU II & HÒA AN CTU (35 PHÒNG / SÂN)
    // ------------------------------------------------------------------------
    $phongHocRows = [
        ['101/C1',        'Phòng học 101 - Nhà học C1',                              'Nhà học C1',                                   60,  'Ly_thuyet'],
        ['102/C1',        'Phòng học 102 - Nhà học C1',                              'Nhà học C1',                                   60,  'Ly_thuyet'],
        ['201/C1',        'Phòng học 201 - Nhà học C1',                              'Nhà học C1',                                   50,  'Ly_thuyet'],
        ['202/C1',        'Phòng học 202 - Nhà học C1',                              'Nhà học C1',                                   50,  'Ly_thuyet'],
        ['203/C1',        'Phòng học 203 - Nhà học C1',                              'Nhà học C1',                                   50,  'Ly_thuyet'],
        ['301/C1',        'Phòng học 301 - Nhà học C1',                              'Nhà học C1',                                   45,  'Ly_thuyet'],
        ['302/C1',        'Phòng học 302 - Nhà học C1',                              'Nhà học C1',                                   45,  'Ly_thuyet'],
        ['304/C1',        'Phòng học 304 - Nhà học C1',                              'Nhà học C1',                                   45,  'Ly_thuyet'],
        ['301/C2',        'Phòng học 301 - Nhà học C2',                              'Nhà học C2',                                   60,  'Ly_thuyet'],
        ['201/B1',        'Phòng học 201 - Nhà học B1',                              'Nhà học B1',                                   60,  'Ly_thuyet'],
        ['202/B1',        'Phòng học 202 - Nhà học B1',                              'Nhà học B1',                                   60,  'Ly_thuyet'],
        ['404/D1',        'Phòng học 404 - Nhà học D1 (Nhà Điều hành)',              'Nhà học D1 - Nhà Điều hành',                   60,  'Ly_thuyet'],
        ['201/ATL',       'Phòng học 201 - Tòa nhà Công nghệ cao',                   'Tòa nhà Công nghệ cao',                        60,  'Ly_thuyet'],
        ['201/MT',        'Phòng học 201 - Khoa Khoa học Chính trị',                 'Khoa Khoa học Chính trị',                      60,  'Ly_thuyet'],
        ['202/MT',        'Phòng học 202 - Khoa Khoa học Chính trị',                 'Khoa Khoa học Chính trị',                      60,  'Ly_thuyet'],
        ['203/MT',        'Phòng học 203 - Khoa Khoa học Chính trị',                 'Khoa Khoa học Chính trị',                      50,  'Ly_thuyet'],
        ['301/MT',        'Phòng học 301 - Khoa Khoa học Chính trị',                 'Khoa Khoa học Chính trị',                      50,  'Ly_thuyet'],
        ['101/MTN',       'Phòng học 101 - Khoa Môi trường và Tài nguyên Thiên nhiên','Khoa Môi trường và Tài nguyên Thiên nhiên',    60,  'Ly_thuyet'],
        ['101/DI',        'Hội trường 101 - Trường CNTT&TT',                         'Trường Công nghệ Thông tin và Truyền thông',  120,  'Hoi_truong_Ao'],
        ['201/DI',        'Phòng học 201 - Trường CNTT&TT',                          'Trường Công nghệ Thông tin và Truyền thông',   60,  'Ly_thuyet'],
        ['TH01DI',        'Phòng thực hành tin học 01 - Trường CNTT&TT',             'Trường Công nghệ Thông tin và Truyền thông',   40,  'Thuc_hanh'],
        ['TH02DI',        'Phòng thực hành tin học 02 - Trường CNTT&TT',             'Trường Công nghệ Thông tin và Truyền thông',   40,  'Thuc_hanh'],
        ['TH03DI',        'Phòng thực hành tin học 03 - Trường CNTT&TT',             'Trường Công nghệ Thông tin và Truyền thông',   40,  'Thuc_hanh'],
        ['TH04DI',        'Phòng thực hành tin học 04 - Trường CNTT&TT',             'Trường Công nghệ Thông tin và Truyền thông',   40,  'Thuc_hanh'],
        ['TH05DI',        'Phòng thực hành tin học 05 - Trường CNTT&TT',             'Trường Công nghệ Thông tin và Truyền thông',   40,  'Thuc_hanh'],
        ['TH06DI',        'Phòng thực hành tin học 06 - Trường CNTT&TT',             'Trường Công nghệ Thông tin và Truyền thông',   40,  'Thuc_hanh'],
        ['TH07DI',        'Phòng thực hành tin học 07 - Trường CNTT&TT',             'Trường Công nghệ Thông tin và Truyền thông',   40,  'Thuc_hanh'],
        ['TH08DI',        'Phòng thực hành tin học 08 - Trường CNTT&TT',             'Trường Công nghệ Thông tin và Truyền thông',   40,  'Thuc_hanh'],
        ['SAN_CL1/GDTC',  'Sân Cầu lông 1 - Khoa Giáo dục Thể chất',                 'Khoa Giáo dục Thể chất / Nhà thi đấu mới',     45,  'San_bai_GDTC'],
        ['SAN_CL2/GDTC',  'Sân Cầu lông 2 - Khoa Giáo dục Thể chất',                 'Khoa Giáo dục Thể chất / Nhà thi đấu mới',     45,  'San_bai_GDTC'],
        ['SAN_BONG/GDTC', 'Sân Bóng chuyền / Bóng đá - Khoa GDTC',                   'Khoa Giáo dục Thể chất / Nhà thi đấu mới',     50,  'San_bai_GDTC'],
        ['NTD/GDTC',      'Nhà thi đấu mới - Khoa Giáo dục Thể chất',                'Khoa Giáo dục Thể chất / Nhà thi đấu mới',     60,  'San_bai_GDTC'],
        ['TTGDQP',        'Khu huấn luyện GDQP & An ninh - Khu Hòa An',              'Trung tâm GDQP và An ninh (Khu Hòa An)',      120,  'Khu_GDQP'],
        ['TTQP01',        'Phòng học trực tuyến GDQP 01',                            'Phòng học trực tuyến',                        100,  'Hoi_truong_Ao'],
        ['TTQP02',        'Phòng học trực tuyến GDQP 02',                            'Phòng học trực tuyến',                        100,  'Hoi_truong_Ao'],
    ];
    batchInsert($pdo, 'PHONG_HOC', ['Ma_phong', 'Ten_phong', 'Khu_nha', 'Suc_chua', 'Loai_phong'], $phongHocRows);

    $daiCuongRooms = ['101/C1','102/C1','201/C1','202/C1','203/C1','301/C1','302/C1','304/C1','301/C2','201/B1','202/B1','404/D1','201/MT','202/MT','203/MT','301/MT','101/MTN'];
    $itTheoryRooms = ['201/DI','101/DI','201/ATL','101/C1','102/C1','201/C1','202/C1','301/C2','201/B1','404/D1'];
    $labRooms      = ['TH01DI','TH02DI','TH03DI','TH04DI','TH05DI','TH06DI','TH07DI','TH08DI'];
    $gdtcRooms     = ['SAN_CL1/GDTC','SAN_CL2/GDTC','SAN_BONG/GDTC','NTD/GDTC'];
    $gdqpOnline    = ['TTQP01','TTQP02'];
    $gdqpCamp      = ['TTGDQP'];

    // ------------------------------------------------------------------------
    // 12. SINH 600 SINH VIÊN THỰC TẾ QUA 6 KHÓA (K47..K52)
    // ------------------------------------------------------------------------
    $hoList = ['Nguyễn', 'Trần', 'Lê', 'Phạm', 'Huỳnh', 'Hoàng', 'Phan', 'Vũ', 'Võ', 'Đặng', 'Bùi', 'Đỗ', 'Hồ', 'Ngô', 'Dương', 'Lý', 'Trương', 'Đoàn', 'Lâm', 'Mai'];
    $demNam = ['Văn', 'Minh', 'Quốc', 'Hoàng', 'Gia', 'Thanh', 'Đức', 'Anh', 'Hữu', 'Công', 'Trung', 'Nhật', 'Bảo', 'Phúc', 'Tấn', 'Trường', 'Hải', 'Thái'];
    $tenNam = ['An', 'Bình', 'Cường', 'Dũng', 'Duy', 'Đạt', 'Giang', 'Hải', 'Hào', 'Hiếu', 'Hòa', 'Huy', 'Hưng', 'Khang', 'Khánh', 'Khoa', 'Khôi', 'Kiên', 'Lâm', 'Long', 'Minh', 'Nam', 'Nghĩa', 'Nhân', 'Phát', 'Phong', 'Phúc', 'Quân', 'Quang', 'Sơn', 'Tài', 'Tâm', 'Thái', 'Thành', 'Thịnh', 'Toàn', 'Trí', 'Trung', 'Tuấn', 'Tùng', 'Vinh', 'Vũ'];
    $demNu  = ['Thị', 'Ngọc', 'Thanh', 'Minh', 'Thu', 'Kim', 'Hoài', 'Phương', 'Mỹ', 'Bảo', 'Khánh', 'Thùy', 'Yến', 'Anh', 'Tuyết', 'Kiều', 'Nhật'];
    $tenNu  = ['An', 'Anh', 'Châu', 'Chi', 'Diệp', 'Dung', 'Duyên', 'Giang', 'Hà', 'Hân', 'Hằng', 'Hiền', 'Hoa', 'Hồng', 'Huyền', 'Lan', 'Linh', 'Loan', 'Ly', 'Mai', 'My', 'Nga', 'Ngân', 'Ngọc', 'Nhi', 'Nhung', 'Oanh', 'Phương', 'Quỳnh', 'Tâm', 'Thảo', 'Thư', 'Thủy', 'Tiên', 'Trang', 'Trinh', 'Trúc', 'Tuyết', 'Uyên', 'Vân', 'Vy', 'Yến'];

    // Phân bổ số lượng SV chính xác 600 SV across K47..K52
    $cohortMajorCounts = [
        'K47' => [ // 30 SV (7 ngành, chưa có AI)
            '7480201' => 5, '7480103' => 5, '7480104' => 5, '7480101' => 4,
            '7480102' => 4, '7480202' => 4, '7320104' => 3,
        ],
        'K48' => [ // 50 SV (7 ngành)
            '7480201' => 8, '7480103' => 8, '7480104' => 8, '7480101' => 7,
            '7480102' => 7, '7480202' => 6, '7320104' => 6,
        ],
        'K49' => [ // 130 SV (7 ngành, HTTT có 24 SV bao gồm B2300001 & B2305001)
            '7480201' => 22, '7480103' => 22, '7480104' => 24, '7480101' => 16,
            '7480102' => 16, '7480202' => 15, '7320104' => 15,
        ],
        'K50' => [ // 130 SV (7 ngành)
            '7480201' => 22, '7480103' => 22, '7480104' => 22, '7480101' => 16,
            '7480102' => 16, '7480202' => 16, '7320104' => 16,
        ],
        'K51' => [ // 130 SV (đủ 8 ngành, bắt đầu có AI 7480107)
            '7480201' => 20, '7480103' => 20, '7480104' => 18, '7480101' => 14,
            '7480107' => 16, '7480102' => 14, '7480202' => 14, '7320104' => 14,
        ],
        'K52' => [ // 130 SV (đủ 8 ngành)
            '7480201' => 20, '7480103' => 20, '7480104' => 18, '7480101' => 14,
            '7480107' => 16, '7480102' => 14, '7480202' => 14, '7320104' => 14,
        ],
    ];

    $khoaNamTS = ['K47' => 2021, 'K48' => 2022, 'K49' => 2023, 'K50' => 2024, 'K51' => 2025, 'K52' => 2026];
    $svAccounts = [];
    $svRoles = [];
    $svRows = [];
    $students = []; // Danh sách chi tiết phục vụ sinh KHHT & lịch sử học tập

    $usedEmails = [];
    foreach ($canBoSpec as $cb) {
        $usedEmails[$cb[5]] = true;
    }

    foreach ($cohortMajorCounts as $maKhoa => $majorMap) {
        $namTS = $khoaNamTS[$maKhoa];
        $yy = substr((string)$namTS, -2);
        $seqInCohort = 1;

        // Xác định chỉ số trạng thái cho từng khóa
        $cohortIndex = 0;

        foreach ($majorMap as $maNganhKey => $count) {
            $maNganh = (string)$maNganhKey;
            $maLopCN = $lopCNLookup[$maKhoa][$maNganh];

            for ($i = 0; $i < $count; $i++) {
                $cohortIndex++;

                // Xác định MSSV & thông tin mẫu cố định cho K49 HTTT
                if ($maKhoa === 'K49' && $maNganh === '7480104' && $i === 0) {
                    $maSV = 'B2300001';
                    $hoTen = 'Nguyễn Văn An';
                    $ngaySinh = '2005-05-12';
                    $gioiTinh = 'Nam';
                    $trangThai = 'Dang_hoc';
                } elseif ($maKhoa === 'K49' && $maNganh === '7480104' && $i === 1) {
                    $maSV = 'B2305001';
                    $hoTen = 'Nguyễn Minh Khôi';
                    $ngaySinh = '2005-08-21';
                    $gioiTinh = 'Nam';
                    $trangThai = 'Dang_hoc';
                } else {
                    do {
                        $maSV = sprintf('B%s%05d', $yy, 1000 + $seqInCohort);
                        $seqInCohort++;
                    } while ($maSV === 'B2300001' || $maSV === 'B2305001');

                    $isFemale = (mt_rand(1, 100) <= 32);
                    $gioiTinh = $isFemale ? 'Nữ' : 'Nam';
                    $ho = $hoList[mt_rand(0, count($hoList) - 1)];
                    if ($isFemale) {
                        $hoTen = $ho . ' ' . $demNu[mt_rand(0, count($demNu) - 1)] . ' ' . $tenNu[mt_rand(0, count($tenNu) - 1)];
                    } else {
                        $hoTen = $ho . ' ' . $demNam[mt_rand(0, count($demNam) - 1)] . ' ' . $tenNam[mt_rand(0, count($tenNam) - 1)];
                    }

                    $birthYear = $namTS - 18;
                    $birthMonth = mt_rand(1, 12);
                    $birthDay = mt_rand(1, 28);
                    $ngaySinh = sprintf('%04d-%02d-%02d', $birthYear, $birthMonth, $birthDay);

                    // Phân bổ trạng thái học đúng yêu cầu từng khóa
                    if ($maKhoa === 'K47') {
                        // 30 SV: 22 Tot_nghiep, 4 Dang_hoc, 4 Canh_bao
                        if ($cohortIndex <= 22) {
                            $trangThai = 'Tot_nghiep';
                        } elseif ($cohortIndex <= 26) {
                            $trangThai = 'Dang_hoc';
                        } else {
                            $trangThai = 'Canh_bao';
                        }
                    } elseif ($maKhoa === 'K48') {
                        // 50 SV: 30 Tot_nghiep, 20 Dang_hoc
                        $trangThai = ($cohortIndex <= 30) ? 'Tot_nghiep' : 'Dang_hoc';
                    } elseif ($maKhoa === 'K49') {
                        // 130 SV: 122 Dang_hoc, 6 Canh_bao, 2 Bao_luu
                        if ($cohortIndex > 128) {
                            $trangThai = 'Bao_luu';
                        } elseif ($cohortIndex > 122) {
                            $trangThai = 'Canh_bao';
                        } else {
                            $trangThai = 'Dang_hoc';
                        }
                    } elseif ($maKhoa === 'K50') {
                        // 130 SV: 124 Dang_hoc, 6 Canh_bao
                        $trangThai = ($cohortIndex > 124) ? 'Canh_bao' : 'Dang_hoc';
                    } elseif ($maKhoa === 'K51') {
                        // 130 SV: 126 Dang_hoc, 4 Canh_bao
                        $trangThai = ($cohortIndex > 126) ? 'Canh_bao' : 'Dang_hoc';
                    } else {
                        // K52: 130 SV Dang_hoc
                        $trangThai = 'Dang_hoc';
                    }
                }

                $email = makeStudentEmail($hoTen, $maSV);
                $suffix = 1;
                while (isset($usedEmails[$email])) {
                    $email = str_replace('@', $suffix . '@', makeStudentEmail($hoTen, $maSV));
                    $suffix++;
                }
                $usedEmails[$email] = true;

                $sdt = sprintf('09%08d', 30000000 + count($svRows));

                $svAccounts[] = [$maSV, $defaultPasswordHash, 'Hoat_dong', null];
                $svRoles[]    = [$maSV, 'SINH_VIEN'];
                $svRows[]     = [$maSV, $hoTen, $ngaySinh, $gioiTinh, $email, $sdt, $trangThai, $maLopCN, $maNganh, $maKhoa];

                $students[] = [
                    'ma_sv'      => $maSV,
                    'ma_nganh'   => $maNganh,
                    'ma_khoa'    => $maKhoa,
                    'nam_ts'     => $namTS,
                    'trang_thai' => $trangThai,
                    'cohort_idx' => $cohortIndex,
                ];
            }
        }
    }

    batchInsert($pdo, 'TAI_KHOAN', ['Ten_dang_nhap', 'Mat_khau_hash', 'Trang_thai', 'Lan_dang_nhap_cuoi'], $svAccounts);
    batchInsert($pdo, 'PHAN_QUYEN', ['Ten_dang_nhap', 'Ma_vai_tro'], $svRoles);
    batchInsert(
        $pdo,
        'SINH_VIEN',
        ['Ma_SV', 'Ho_ten', 'Ngay_sinh', 'Gioi_tinh', 'Email', 'SDT', 'Trang_thai_hoc', 'Ma_lop_CN', 'Ma_nganh', 'Ma_khoa'],
        $svRows
    );

    // ------------------------------------------------------------------------
    // 13. LẬP KHHT CÁ NHÂN & KẾ HOẠCH LỊCH SỬ HỌC TẬP CHO TOÀN BỘ 600 SINH VIÊN
    // ------------------------------------------------------------------------
    $khhtHeaderRows = [];
    $khhtDetailRows = [];

    // Gom nhu cầu mở lớp lịch sử (NH2122..NH2526) & đang học (NH2627 HK1)
    // $termEnrollments["NHxx|HKy|Ma_mon"][] = ['ma_sv'=>..., 'mode'=>'PASS'|'FAIL'|'MIEN'|'STUDYING', 'score'=>...]
    $termEnrollments = [];

    $cutoffStudyKey = termOrderKey('NH2627', 'HK1'); // 20261 = đang học (điểm NULL)
    $regTermKey     = termOrderKey('NH2627', 'HK2'); // 20262 = đang mở ĐKHP (0 lớp!)

    // $nicheElectivesByMajor đã được sinh tự động từ nhóm tự chọn 3 TC chính thức trong parsed_khht_k52.json

    foreach ($students as $st) {
        $maSV = $st['ma_sv'];
        $maKH = 'KH_' . $maSV;
        $maNganh = $st['ma_nganh'];
        $maKhoa = $st['ma_khoa'];
        $namTS = $st['nam_ts'];
        $tt = $st['trang_thai'];

        $khhtHeaderRows[] = [$maKH, $maSV, '2026-08-15 08:00:00', '2026-12-05 10:00:00'];

        // Bắt đầu từ KHHT mẫu 161 TC của ngành
        $template = $khhtMauByMajor[$maNganh];

        // Tạo bản sao lịch kế hoạch học phần của sinh viên: [hkThu => [maMon, ...]]
        $svPlan = [];
        foreach ($template as $hkThu => $monList) {
            $svPlan[$hkThu] = $monList;
        }

        // Biến thể tự chọn hợp lý cho K49, K50, K51 để tạo nhu cầu phong phú ở HK2 2026-2027
        // (K52 giữ nguyên 100% KHHT_MAU chuẩn 161 TC theo đúng yêu cầu)
        if ($maKhoa === 'K49' || $maKhoa === 'K50') {
            $targetHkThu = ($maKhoa === 'K49') ? 11 : 8; // Đều rơi vào NH2627 - HK2!
            $niche = $nicheElectivesByMajor[$maNganh];

            // ~30% sinh viên K49/K50 đổi 1 môn tự chọn cuối kỳ ở HK2 2026-2027 sang môn tự chọn khác trong CTĐT K52
            if ($maSV === 'B2300001') {
                $svPlan[11] = ['CT263E', 'CT568T', 'CT258E', 'CT569T'];
            } elseif ($maSV === 'B2305001') {
                $svPlan[11] = ['CT263E', 'CT568T', 'CT258E', 'CT080ET'];
            } elseif (!empty($niche) && mt_rand(1, 100) <= 32) {
                $pick = $niche[mt_rand(0, count($niche) - 1)];
                // Tránh trùng với môn đã có trong toàn bộ kế hoạch của SV
                $alreadyInPlan = false;
                foreach ($svPlan as $ml) {
                    if (in_array($pick, $ml, true)) {
                        $alreadyInPlan = true;
                        break;
                    }
                }
                if (!$alreadyInPlan) {
                    $lastIdx = count($svPlan[$targetHkThu]) - 1;
                    $svPlan[$targetHkThu][$lastIdx] = $pick;
                }
            }
        } elseif ($maKhoa === 'K51') {
            // Một số ít SV K51 chọn thêm học phần tự chọn để tạo nhóm nhỏ < 15 SV ở HK2 2026-2027
            if ($st['cohort_idx'] <= 8 && isset($monMap['CT190E']) && !in_array('CT190E', $svPlan[5] ?? [], true)) {
                $svPlan[5][] = 'CT190E';
                $svPlan[5] = array_values(array_unique($svPlan[5]));
            }
        }

        // Lưu KHHT cá nhân vào CHI_TIET_KHHT & đồng thời xác định lịch sử học tập từng học kỳ
        $khhtUniqueCheck = []; // "NH|HK|Mon" => true
        $svOwedForHK2_2627 = []; // Các môn K47/K48 còn nợ hoặc luận văn đẩy sang HK2 2026-2027

        // Với K47 (8 SV chưa tốt nghiệp): giữ lại 2-4 môn từ HK10/HK11 chuyển sang HK2 2026-2027
        if ($maKhoa === 'K47' && $tt !== 'Tot_nghiep') {
            $owedCandidates = array_slice($svPlan[10], 0, 3);
            $svOwedForHK2_2627 = $owedCandidates;
        }
        // Với K48 (20 SV chưa tốt nghiệp): 12 SV làm Luận văn (HK14) ở HK2 2026-2027, 8 SV trả nợ 2-3 môn ở HK2 2026-2027
        if ($maKhoa === 'K48' && $tt !== 'Tot_nghiep') {
            if ($st['cohort_idx'] <= 42) {
                $svOwedForHK2_2627 = $svPlan[14]; // Luận văn tốt nghiệp 15 TC
            } else {
                $svOwedForHK2_2627 = array_merge(array_slice($svPlan[10], 0, 2), array_slice($svPlan[11], 2, 1));
            }
        }

        // Xác định SV có được miễn XH023 (điểm M) hay không
        $hasExemptXH023 = ($maSV === 'B2300001' || $maSV === 'B2305001' || (in_array($maKhoa, ['K49', 'K50', 'K51'], true) && mt_rand(1, 100) <= 30));

        foreach ($svPlan as $hkThu => $monList) {
            [$maNH, $maHK] = mapTermOffset($namTS, $hkThu);
            $ord = termOrderKey($maNH, $maHK);

            foreach ($monList as $maMon) {
                // Nếu là môn K47/K48 chuyển sang trả nợ/làm LV ở HK2 2026-2027
                $isDeferredToRegTerm = in_array($maMon, $svOwedForHK2_2627, true);

                if ($isDeferredToRegTerm) {
                    $kKey = "NH2627|HK2|{$maMon}";
                    if (!isset($khhtUniqueCheck[$kKey])) {
                        $khhtUniqueCheck[$kKey] = true;
                        $laCaiThien = ($maKhoa === 'K47' || ($maKhoa === 'K48' && $st['cohort_idx'] > 42)) ? 1 : 0;
                        $khhtDetailRows[] = [$maKH, 'NH2627', 'HK2', $maMon, $laCaiThien, '2026-11-20 09:00:00'];
                    }
                    // Nếu là môn nợ (rớt trước đó) thì ghi nhận 1 lần rớt (F) ở kỳ gốc lịch sử!
                    if ($maKhoa === 'K47' || ($maKhoa === 'K48' && $st['cohort_idx'] > 42)) {
                        $failScore = round(mt_rand(15, 36) / 10, 1);
                        $termEnrollments["{$maNH}|{$maHK}|{$maMon}"][] = [
                            'ma_sv' => $maSV,
                            'mode'  => 'FAIL',
                            'score' => $failScore,
                        ];
                    }
                    continue;
                }

                // Thêm vào KHHT cá nhân bình thường
                $kKey = "{$maNH}|{$maHK}|{$maMon}";
                if (!isset($khhtUniqueCheck[$kKey])) {
                    $khhtUniqueCheck[$kKey] = true;
                    $khhtDetailRows[] = [$maKH, $maNH, $maHK, $maMon, 0, '2026-08-20 08:30:00'];
                }

                // Không tạo đăng ký lớp học phần cho HK2 2026-2027 trở đi!
                if ($ord >= $regTermKey) {
                    continue;
                }

                // Sinh viên Bảo lưu K49 không đăng ký học ở HK1 2026-2027
                if ($ord === $cutoffStudyKey && $tt === 'Bao_luu') {
                    continue;
                }

                // HK1 2026-2027: Đang học, điểm NULL chờ giảng viên nhập
                if ($ord === $cutoffStudyKey) {
                    $termEnrollments["{$maNH}|{$maHK}|{$maMon}"][] = [
                        'ma_sv' => $maSV,
                        'mode'  => 'STUDYING',
                        'score' => null,
                    ];
                    continue;
                }

                // Các học kỳ quá khứ (NH2122..NH2526): Đã có điểm
                if ($maMon === 'XH023' && $hasExemptXH023) {
                    $termEnrollments["{$maNH}|{$maHK}|{$maMon}"][] = [
                        'ma_sv' => $maSV,
                        'mode'  => 'MIEN',
                        'score' => null,
                    ];
                    continue;
                }

                // Điểm thực tế: K49 mẫu học khá/giỏi, SV Cảnh báo có một vài môn F, SV Tốt nghiệp đạt 100%
                $shouldFail = false;
                if ($tt === 'Canh_bao' && $monMap[$maMon]['khong_gpa'] === 0 && mt_rand(1, 100) <= 18) {
                    $shouldFail = true;
                } elseif ($tt === 'Dang_hoc' && $maSV !== 'B2300001' && $maSV !== 'B2305001' && $monMap[$maMon]['khong_gpa'] === 0 && mt_rand(1, 100) <= 3) {
                    $shouldFail = true;
                }

                if ($shouldFail) {
                    $score = round(mt_rand(18, 38) / 10, 1);
                    $termEnrollments["{$maNH}|{$maHK}|{$maMon}"][] = [
                        'ma_sv' => $maSV,
                        'mode'  => 'FAIL',
                        'score' => $score,
                    ];
                    // Đưa môn rớt vào KHHT HK2 2026-2027 để học lại (nếu chưa có)
                    if ($tt !== 'Bao_luu' && $maKhoa !== 'K52') {
                        $retryKey = "NH2627|HK2|{$maMon}";
                        if (!isset($khhtUniqueCheck[$retryKey])) {
                            $khhtUniqueCheck[$retryKey] = true;
                            $khhtDetailRows[] = [$maKH, 'NH2627', 'HK2', $maMon, 1, '2026-11-22 10:00:00'];
                        }
                    }
                } else {
                    if ($maSV === 'B2300001' || $maSV === 'B2305001') {
                        $score = round(mt_rand(74, 96) / 10, 1);
                    } elseif ($tt === 'Canh_bao') {
                        $score = round(mt_rand(45, 68) / 10, 1);
                    } else {
                        $score = round(mt_rand(56, 95) / 10, 1);
                    }
                    $termEnrollments["{$maNH}|{$maHK}|{$maMon}"][] = [
                        'ma_sv' => $maSV,
                        'mode'  => 'PASS',
                        'score' => $score,
                    ];
                }
            }
        }
    }

    batchInsert($pdo, 'KE_HOACH_HOC_TAP', ['Ma_KH', 'Ma_SV', 'Ngay_tao', 'Lan_cap_nhat_cuoi'], $khhtHeaderRows);
    batchInsert($pdo, 'CHI_TIET_KHHT', ['Ma_KH', 'Ma_nam_hoc', 'Ma_HK', 'Ma_mon', 'La_cai_thien', 'Ngay_them'], $khhtDetailRows, 500, true);

    // ------------------------------------------------------------------------
    // 14. TẠO LỚP HỌC PHẦN, LỊCH HỌC, PHÂN CÔNG GIẢNG DẠY & ĐĂNG KÝ LỊCH SỬ + HK1 26-27
    //     (TUYỆT ĐỐI 0 LỚP HỌC PHẦN CHO HK2 2026-2027!)
    // ------------------------------------------------------------------------
    $lopHocPhanRows = [];
    $lichHocRows = [];
    $giangDayRows = [];
    $phieuDKMap = [];     // "Ma_SV|Ma_NH|Ma_HK" => Ma_phieu
    $phieuDKRows = [];
    $ctdkRows = [];
    $tuitionTotals = [];  // "Ma_SV|Ma_NH|Ma_HK" => amount

    $lecturerCursorByDV = [];
    $globalLecCursor = 0;
    $slotCursor = 0;
    // Khung ca học chuẩn CTU: Sáng (tiết 1–5), Chiều (tiết 6–9); tuyệt đối không vắt ngang tiết 5->6 hoặc 9->10
    $slotsByLen = [
        5 => [[2, 1], [3, 1], [4, 1], [5, 1], [6, 1], [7, 1]],
        4 => [[2, 1], [2, 2], [2, 6], [3, 1], [3, 2], [3, 6], [4, 1], [4, 2], [4, 6], [5, 1], [5, 2], [5, 6], [6, 1], [6, 2], [6, 6], [7, 1], [7, 2], [7, 6]],
        3 => [[2, 1], [2, 3], [2, 6], [2, 7], [3, 1], [3, 3], [3, 6], [3, 7], [4, 1], [4, 3], [4, 6], [4, 7], [5, 1], [5, 3], [5, 6], [5, 7], [6, 1], [6, 3], [6, 6], [6, 7], [7, 1], [7, 3], [7, 6], [7, 7]],
        2 => [[2, 1], [2, 3], [2, 4], [2, 6], [2, 8], [3, 1], [3, 3], [3, 4], [3, 6], [3, 8], [4, 1], [4, 3], [4, 4], [4, 6], [4, 8], [5, 1], [5, 3], [5, 4], [5, 6], [5, 8], [6, 1], [6, 3], [6, 4], [6, 6], [6, 8], [7, 1], [7, 3], [7, 4], [7, 6], [7, 8]],
    ];

    $busyStudentSlots = []; // "[NH|HK][Ma_SV][Thu][Tiet] => true"
    $busyRoomSlots    = []; // "[NH|HK][Ma_phong][Thu][Tiet] => true"
    $busyLecSlots     = []; // "[NH|HK][Ma_CB][Thu][Tiet] => true"

    ksort($termEnrollments);

    foreach ($termEnrollments as $bucketKey => $enrolls) {
        [$maNH, $maHK, $maMon] = explode('|', $bucketKey);

        // Chốt chặn an toàn tuyệt đối: KHÔNG BAO GIỜ tạo lớp cho NH2627 - HK2 trở đi
        if (termOrderKey($maNH, $maHK) >= $regTermKey) {
            continue;
        }

        $mInfo = $monMap[$maMon];
        $isCurrentStudy = ($maNH === 'NH2627' && $maHK === 'HK1');
        $yy = substr($maNH, 2, 2);
        $hkNum = substr($maHK, 2, 1);

        // Sức chứa nhóm lớp thực tế
        $maxCap = ($mInfo['khoi'] === 'DAI_CUONG') ? 55 : (($mInfo['khong_tkb'] === 1) ? 45 : 40);
        if ($mInfo['th'] > 0 && $mInfo['khoi'] === 'CHUYEN_NGANH') {
            $maxCap = 40;
        }

        $chunks = array_chunk($enrolls, $maxCap);
        $khongTKB = ($mInfo['khong_tkb'] === 1);
        $tuanHoc = getSemesterWeekMeta($maHK)['study_weeks'];

        foreach ($chunks as $gIdx => $groupStudents) {
            $maNhom = sprintf('%02d', $gIdx + 1);
            $maLop = sprintf('%s%s%s%s', $yy, $hkNum, $maMon, $maNhom);
            $siSoHienTai = count($groupStudents);
            $siSoToiDa = max($maxCap, $siSoHienTai);
            $trangThaiLop = $isCurrentStudy
                ? ($siSoHienTai >= $siSoToiDa ? 'Day' : 'Dang_mo')
                : 'Da_chot_diem';

            $ngayTao = sprintf('20%s-%s-01 08:00:00', $yy, $hkNum === '1' ? '07' : ($hkNum === '2' ? '12' : '04'));
            $daChotDiem = ($trangThaiLop === 'Da_chot_diem') ? 1 : 0;
            $ngayChotDiem = $daChotDiem ? sprintf('20%s-%s-25 17:00:00', $hkNum === '1' ? $yy : sprintf('%02d', ((int)$yy) + 1), $hkNum === '1' ? '12' : ($hkNum === '2' ? '05' : '08')) : null;
            $lopHocPhanRows[] = [
                $maLop,
                $maNhom,
                $maMon,
                $maNH,
                $maHK,
                15,
                $siSoToiDa,
                $siSoHienTai,
                $mInfo['khong_tkb'],
                $tuanHoc,
                $trangThaiLop,
                40,
                $daChotDiem,
                $ngayChotDiem,
                'QT001',
                $ngayTao,
            ];

            // Phân công giảng viên thật đúng đơn vị quản lý học phần (không ghép GV CNTT dạy khối Đại cương)
            $dv = $mInfo['ma_dv'];
            if ($dv !== null && !empty($lecturersByDV[$dv])) {
                $pool = $lecturersByDV[$dv];
                $cIdx = $lecturerCursorByDV[$dv] ?? 0;
                $maCB = $pool[$cIdx % count($pool)];
                $lecturerCursorByDV[$dv] = $cIdx + 1;
            } else {
                $maCB = $itLecturers[$globalLecCursor % count($itLecturers)];
                $globalLecCursor++;
            }
            $giangDayRows[] = [$maLop, $maCB];

            // Xếp lịch học theo đúng nhịp 12 tuần học/kỳ chuẩn QĐ 3266, tránh trùng TKB sinh viên/giảng viên/phòng
            if (!$khongTKB) {
                $soTiet = suggestPeriodsPerWeek((int)$mInfo['tc']);
                $poolSlots = $slotsByLen[$soTiet] ?? $slotsByLen[4];
                if (str_starts_with($maMon, 'TC')) {
                    $roomPool = $gdtcRooms;
                } elseif (in_array($maMon, ['QP010E', 'QP011E'], true)) {
                    $roomPool = $gdqpOnline;
                } elseif (str_starts_with($maMon, 'QP')) {
                    $roomPool = $gdqpCamp;
                } elseif ($mInfo['khoi'] === 'DAI_CUONG') {
                    $roomPool = $daiCuongRooms;
                } elseif ($mInfo['th'] > 0) {
                    $roomPool = $labRooms;
                } else {
                    $roomPool = $itTheoryRooms;
                }

                $termBucket = "{$maNH}|{$maHK}";
                $pickedThu = $poolSlots[$slotCursor % count($poolSlots)][0];
                $pickedTBD = $poolSlots[$slotCursor % count($poolSlots)][1];
                $pickedRoom = $roomPool[$slotCursor % count($roomPool)];
                $foundClean = false;

                $nSlots = count($poolSlots);
                for ($si = 0; $si < $nSlots && !$foundClean; $si++) {
                    [$candThu, $candTBD] = $poolSlots[($slotCursor + $si) % $nSlots];
                    // Kiểm tra trùng giảng viên
                    $lecClash = false;
                    for ($t = $candTBD; $t < $candTBD + $soTiet; $t++) {
                        if (isset($busyLecSlots[$termBucket][$maCB][$candThu][$t])) {
                            $lecClash = true;
                            break;
                        }
                    }
                    if ($lecClash) {
                        continue;
                    }
                    // Kiểm tra trùng TKB với bất kỳ sinh viên nào trong nhóm lớp
                    $stuClash = false;
                    foreach ($groupStudents as $gs) {
                        $svCode = $gs['ma_sv'];
                        for ($t = $candTBD; $t < $candTBD + $soTiet; $t++) {
                            if (isset($busyStudentSlots[$termBucket][$svCode][$candThu][$t])) {
                                $stuClash = true;
                                break 2;
                            }
                        }
                    }
                    if ($stuClash) {
                        continue;
                    }
                    // Tìm phòng trống trong ca này
                    $nRooms = count($roomPool);
                    for ($ri = 0; $ri < $nRooms; $ri++) {
                        $candRoom = $roomPool[($slotCursor + $ri) % $nRooms];
                        $roomClash = false;
                        for ($t = $candTBD; $t < $candTBD + $soTiet; $t++) {
                            if (isset($busyRoomSlots[$termBucket][$candRoom][$candThu][$t])) {
                                $roomClash = true;
                                break;
                            }
                        }
                        if (!$roomClash) {
                            $pickedThu = $candThu;
                            $pickedTBD = $candTBD;
                            $pickedRoom = $candRoom;
                            $foundClean = true;
                            break;
                        }
                    }
                }
                $slotCursor++;

                for ($t = $pickedTBD; $t < $pickedTBD + $soTiet; $t++) {
                    $busyLecSlots[$termBucket][$maCB][$pickedThu][$t] = true;
                    $busyRoomSlots[$termBucket][$pickedRoom][$pickedThu][$t] = true;
                    foreach ($groupStudents as $gs) {
                        $busyStudentSlots[$termBucket][$gs['ma_sv']][$pickedThu][$t] = true;
                    }
                }

                $lichHocRows[] = [$maLop, $pickedThu, $pickedTBD, $soTiet, $pickedRoom];
            }

            // Chi tiết đăng ký & điểm số
            $donGia = ($mInfo['khoi'] === 'DAI_CUONG') ? 695000 : 832000;
            $courseFee = $mInfo['tc'] * $donGia;

            foreach ($groupStudents as $gs) {
                $maSV = $gs['ma_sv'];
                $pKey = "{$maSV}|{$maNH}|{$maHK}";
                if (!isset($phieuDKMap[$pKey])) {
                    $maPhieu = sprintf('PH%s%s_%s', $yy, $hkNum, $maSV);
                    $phieuDKMap[$pKey] = $maPhieu;
                    $phieuDKRows[] = [$maPhieu, $maSV, $maNH, $maHK, $ngayTao];
                } else {
                    $maPhieu = $phieuDKMap[$pKey];
                }

                if ($gs['mode'] === 'STUDYING') {
                    $ctdkRows[] = [$maPhieu, $maLop, 'Da_dang_ky', null, null, null, 0, 'Dang_hoc', $ngayTao];
                } elseif ($gs['mode'] === 'MIEN') {
                    $ctdkRows[] = [$maPhieu, $maLop, 'Da_dang_ky', null, 'M', null, 1, 'Mien', $ngayTao];
                } else {
                    $score = (float)$gs['score'];
                    $qd = convertScoreToCTU($score, false);
                    $ctdkRows[] = [
                        $maPhieu,
                        $maLop,
                        'Da_dang_ky',
                        $score,
                        $qd['diem_chu'],
                        $qd['diem_he_4'],
                        0,
                        $qd['trang_thai'],
                        $ngayTao,
                    ];
                }

                if ($gs['mode'] !== 'MIEN') {
                    $tuitionTotals[$pKey] = ($tuitionTotals[$pKey] ?? 0) + $courseFee;
                }
            }
        }
    }

    batchInsert(
        $pdo,
        'LOP_HOC_PHAN',
        ['Ma_lop', 'Ma_nhom', 'Ma_mon', 'Ma_nam_hoc', 'Ma_HK', 'Si_so_toi_thieu', 'Si_so_toi_da', 'Si_so_hien_tai', 'Khong_xep_TKB', 'Tuan_hoc', 'Trang_thai_lop', 'Ty_le_qua_trinh', 'Da_chot_diem', 'Ngay_chot_diem', 'Nguoi_tao', 'Ngay_tao'],
        $lopHocPhanRows
    );
    batchInsert($pdo, 'GIANG_DAY', ['Ma_lop', 'Ma_CB'], $giangDayRows);
    batchInsert($pdo, 'LICH_HOC', ['Ma_lop', 'Thu', 'Tiet_bat_dau', 'So_tiet', 'Ma_phong'], $lichHocRows);
    batchInsert($pdo, 'DANG_KY_HOC_PHAN', ['Ma_phieu', 'Ma_SV', 'Ma_nam_hoc', 'Ma_HK', 'Thoi_gian_cap_nhat'], $phieuDKRows);
    batchInsert(
        $pdo,
        'CHI_TIET_DANG_KY',
        ['Ma_phieu', 'Ma_lop', 'Trang_thai_DK', 'Diem_so', 'Diem_chu', 'Diem_he_4', 'La_diem_mien', 'Trang_thai_qua_mon', 'Thoi_gian_DK'],
        $ctdkRows,
        500
    );

    // ------------------------------------------------------------------------
    // 15. THANH TOÁN HỌC PHÍ LỊCH SỬ & HK1 2026-2027
    // ------------------------------------------------------------------------
    $ttHocPhiRows = [];
    foreach ($tuitionTotals as $pKey => $amount) {
        [$maSV, $maNH, $maHK] = explode('|', $pKey);
        $yy = substr($maNH, 2, 2);
        $isCurrentStudy = ($maNH === 'NH2627' && $maHK === 'HK1');

        if (!$isCurrentStudy) {
            $ngayDong = sprintf('20%s-%s-15 10:00:00', $yy, $maHK === 'HK1' ? '09' : ($maHK === 'HK2' ? '02' : '06'));
            $ttHocPhiRows[] = [$maSV, $maNH, $maHK, $amount, $ngayDong, 'Đã hoàn tất học phí học kỳ'];
        } else {
            // HK1 2026-2027: ~85% đã đóng đủ, ~15% còn nợ một phần hoặc chưa đóng
            if (mt_rand(1, 100) <= 85 || $maSV === 'B2300001') {
                $ttHocPhiRows[] = [$maSV, $maNH, $maHK, $amount, '2026-09-20 09:30:00', 'Đã thanh toán qua cổng ngân hàng CTU'];
            } else {
                $paid = (mt_rand(0, 1) === 1) ? (int)floor($amount / 2) : 0;
                $ttHocPhiRows[] = [$maSV, $maNH, $maHK, $paid, $paid > 0 ? '2026-10-05 14:15:00' : null, $paid > 0 ? 'Thanh toán đợt 1' : 'Chưa thanh toán'];
            }
        }
    }
    batchInsert(
        $pdo,
        'THANH_TOAN_HOC_PHI',
        ['Ma_SV', 'Ma_nam_hoc', 'Ma_HK', 'So_tien_da_dong', 'Ngay_dong', 'Ghi_chu'],
        $ttHocPhiRows,
        500
    );

    // ------------------------------------------------------------------------
    // 16. TỰ ĐỘNG XẾP LỊCH SHCVHT CHO TOÀN BỘ LỚP CHUYÊN NGÀNH (HK1 & HK2 2026-2027)
    // ------------------------------------------------------------------------
    $activeLopCNs = $pdo->query("
        SELECT DISTINCT lcn.Ma_lop_CN
        FROM LOP_CHUYEN_NGANH lcn
        JOIN SINH_VIEN sv ON sv.Ma_lop_CN = lcn.Ma_lop_CN
        WHERE sv.Trang_thai_hoc <> 'Tot_nghiep'
        ORDER BY lcn.Ma_khoa DESC, lcn.Ma_lop_CN ASC
    ")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($activeLopCNs as $maLopCNItem) {
        autoScheduleShcvhtForClass($pdo, (string)$maLopCNItem, 'NH2627', 'HK1');
        autoScheduleShcvhtForClass($pdo, (string)$maLopCNItem, 'NH2627', 'HK2');
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "LỖI KHI NẠP DỮ LIỆU: " . $e->getMessage() . "\n");
    exit(1);
}

$elapsed = round(microtime(true) - $startTime, 2);
echo "Hoàn tất nạp dữ liệu trong {$elapsed} giây!\n\n";

// ============================================================================
// BẢNG KIỂM TOÁN DỮ LIỆU TỔNG THỂ
// ============================================================================
echo "==================== BÁO CÁO KIỂM TOÁN CSDL dkhp_ctu ====================\n";

$cntKhoa = (int)$pdo->query("SELECT COUNT(*) FROM DON_VI WHERE Loai_DV = 'Khoa'")->fetchColumn();
$cntPhong = (int)$pdo->query("SELECT COUNT(*) FROM DON_VI WHERE Loai_DV = 'Phong_ban'")->fetchColumn();
$cntNganh = (int)$pdo->query("SELECT COUNT(*) FROM NGANH_DAO_TAO")->fetchColumn();
$cntMon = (int)$pdo->query("SELECT COUNT(*) FROM MON_HOC")->fetchColumn();
$cntCB = (int)$pdo->query("SELECT COUNT(*) FROM CAN_BO")->fetchColumn();
$cntGV = (int)$pdo->query("SELECT COUNT(*) FROM PHAN_QUYEN WHERE Ma_vai_tro = 'GIANG_VIEN'")->fetchColumn();
$cntCV = (int)$pdo->query("SELECT COUNT(*) FROM PHAN_QUYEN WHERE Ma_vai_tro = 'CO_VAN_HOC_TAP'")->fetchColumn();
$cntQT = (int)$pdo->query("SELECT COUNT(*) FROM PHAN_QUYEN WHERE Ma_vai_tro = 'QUAN_TRI_DAO_TAO'")->fetchColumn();
$cntSV = (int)$pdo->query("SELECT COUNT(*) FROM SINH_VIEN")->fetchColumn();
$cntTK = (int)$pdo->query("SELECT COUNT(*) FROM TAI_KHOAN")->fetchColumn();

echo sprintf("1. Đơn vị: %d Khoa chuyên môn + %d Phòng ban\n", $cntKhoa, $cntPhong);
echo sprintf("2. Ngành đào tạo: %d ngành | Danh mục học phần: %d học phần\n", $cntNganh, $cntMon);
echo sprintf("3. Cán bộ: %d tài khoản (Giảng viên: %d | Cố vấn HT: %d | Quản trị ĐT: %d)\n", $cntCB, $cntGV, $cntCV, $cntQT);
echo sprintf("4. Sinh viên: %d sinh viên | Tổng tài khoản TAI_KHOAN: %d\n\n", $cntSV, $cntTK);

echo "5. Kiểm toán tổng tín chỉ KHHT_MAU theo từng ngành (BẮT BUỘC = 161 TC):\n";
$khhtAudit = $pdo->query("
    SELECT n.Ma_nganh, n.Ten_nganh, COUNT(km.Ma_mon) AS so_mon, SUM(m.So_tin_chi) AS tong_tc
    FROM NGANH_DAO_TAO n
    JOIN KHHT_MAU km ON n.Ma_nganh = km.Ma_nganh
    JOIN MON_HOC m ON km.Ma_mon = m.Ma_mon
    GROUP BY n.Ma_nganh, n.Ten_nganh
    ORDER BY n.Ma_nganh
")->fetchAll();
foreach ($khhtAudit as $row) {
    $status = ((int)$row['tong_tc'] === 161) ? 'OK' : 'FAIL';
    echo sprintf("   - [%s] %-40s | %2d môn | %3d TC (%s)\n", $row['Ma_nganh'], $row['Ten_nganh'], $row['so_mon'], $row['tong_tc'], $status);
}

echo "\n5b. Kiểm toán phân bổ tín chỉ KHHT_MAU theo 3 học kỳ chính thức (HK1 / HK2 / HK3):\n";
$termBalance = $pdo->query("
    SELECT
        CONCAT('HK', ((km.Hoc_ky_thu - 1) % 3) + 1) AS loai_hk,
        COUNT(DISTINCT km.Ma_nganh) AS so_nganh,
        ROUND(SUM(m.So_tin_chi) / COUNT(DISTINCT km.Ma_nganh), 2) AS tong_tc_4nam_moi_nganh,
        ROUND(SUM(m.So_tin_chi) / (COUNT(DISTINCT km.Ma_nganh) * 4), 2) AS tb_tc_moi_ky
    FROM KHHT_MAU km
    JOIN MON_HOC m ON km.Ma_mon = m.Ma_mon
    GROUP BY loai_hk
    ORDER BY loai_hk
")->fetchAll();
foreach ($termBalance as $tb) {
    echo sprintf("   - %s: Tổng 4 năm = %5.2f TC/ngành | Trung bình = %5.2f TC/học kỳ\n", $tb['loai_hk'], $tb['tong_tc_4nam_moi_nganh'], $tb['tb_tc_moi_ky']);
}

echo "\n5c. Bảng HOC_KY & Mốc thời gian năm học NH2627 (HOC_KY_NAM_HOC):\n";
foreach ($pdo->query("SELECT * FROM HOC_KY ORDER BY Thu_tu")->fetchAll() as $hkRow) {
    echo sprintf("   - HOC_KY: %s | %s | Thu_tu=%d\n", $hkRow['Ma_HK'], $hkRow['Ten_HK'], $hkRow['Thu_tu']);
}
foreach ($pdo->query("
    SELECT h.Ma_nam_hoc, h.Ma_HK, hk.Ten_HK, h.Ngay_bat_dau, h.Ngay_ket_thuc, h.Trang_thai,
           ROUND((DATEDIFF(h.Ngay_ket_thuc, h.Ngay_bat_dau) + 1) / 7) AS so_tuan,
           q.Tin_chi_toi_da, q.Tin_chi_toi_da_canh_bao
    FROM HOC_KY_NAM_HOC h
    JOIN HOC_KY hk ON h.Ma_HK = hk.Ma_HK
    JOIN QUY_DINH_DANG_KY q ON h.Ma_nam_hoc = q.Ma_nam_hoc AND h.Ma_HK = q.Ma_HK
    WHERE h.Ma_nam_hoc = 'NH2627'
    ORDER BY hk.Thu_tu
")->fetchAll() as $r2627) {
    echo sprintf(
        "   - %s | %s (%s): %s -> %s (%d tuần) | %s | Max=%d TC, CB=%d TC\n",
        $r2627['Ma_nam_hoc'], $r2627['Ma_HK'], $r2627['Ten_HK'],
        $r2627['Ngay_bat_dau'], $r2627['Ngay_ket_thuc'], $r2627['so_tuan'], $r2627['Trang_thai'],
        $r2627['Tin_chi_toi_da'], $r2627['Tin_chi_toi_da_canh_bao']
    );
}

echo "\n6. Phân bố sinh viên theo khóa K47..K52:\n";
$svByKhoa = $pdo->query("
    SELECT Ma_khoa,
           COUNT(*) AS tong,
           SUM(Trang_thai_hoc = 'Dang_hoc') AS dang_hoc,
           SUM(Trang_thai_hoc = 'Canh_bao') AS canh_bao,
           SUM(Trang_thai_hoc = 'Bao_luu') AS bao_luu,
           SUM(Trang_thai_hoc = 'Tot_nghiep') AS tot_nghiep
    FROM SINH_VIEN
    GROUP BY Ma_khoa
    ORDER BY Ma_khoa
")->fetchAll();
foreach ($svByKhoa as $row) {
    echo sprintf(
        "   - %s: %3d SV (Đang học: %3d | Cảnh báo: %2d | Bảo lưu: %2d | Tốt nghiệp: %2d)\n",
        $row['Ma_khoa'], $row['tong'], $row['dang_hoc'], $row['canh_bao'], $row['bao_luu'], $row['tot_nghiep']
    );
}

$cntLopHistory = (int)$pdo->query("SELECT COUNT(*) FROM LOP_HOC_PHAN WHERE NOT (Ma_nam_hoc = 'NH2627' AND Ma_HK IN ('HK1', 'HK2', 'HK3'))")->fetchColumn();
$cntLopHK1_2627 = (int)$pdo->query("SELECT COUNT(*) FROM LOP_HOC_PHAN WHERE Ma_nam_hoc = 'NH2627' AND Ma_HK = 'HK1'")->fetchColumn();
$cntLopHK2_2627 = (int)$pdo->query("SELECT COUNT(*) FROM LOP_HOC_PHAN WHERE Ma_nam_hoc = 'NH2627' AND Ma_HK = 'HK2'")->fetchColumn();
$cntCTDK = (int)$pdo->query("SELECT COUNT(*) FROM CHI_TIET_DANG_KY")->fetchColumn();

echo "\n7. Kiểm toán Lớp học phần & Đăng ký:\n";
echo sprintf("   - Lớp lịch sử (NH2122..NH2526, đã chốt điểm): %d lớp\n", $cntLopHistory);
echo sprintf("   - Lớp đang học (NH2627 - HK1, chờ nhập điểm): %d lớp\n", $cntLopHK1_2627);
echo sprintf("   - Lớp HK2 2026-2027 (BẮT BUỘC = 0):           %d lớp %s\n", $cntLopHK2_2627, $cntLopHK2_2627 === 0 ? '[ĐẠT]' : '[VI PHẠM]');
echo sprintf("   - Tổng dòng CHI_TIET_DANG_KY:                 %d lượt đăng ký\n", $cntCTDK);

echo "\n8. Top 15 học phần có nhu cầu KHHT cao nhất ở HK2 2026-2027:\n";
$top15 = $pdo->query("
    SELECT ct.Ma_mon, m.Ten_mon, m.So_tin_chi, COUNT(DISTINCT kh.Ma_SV) AS so_sv
    FROM CHI_TIET_KHHT ct
    JOIN KE_HOACH_HOC_TAP kh ON ct.Ma_KH = kh.Ma_KH
    JOIN MON_HOC m ON ct.Ma_mon = m.Ma_mon
    WHERE ct.Ma_nam_hoc = 'NH2627' AND ct.Ma_HK = 'HK2'
    GROUP BY ct.Ma_mon, m.Ten_mon, m.So_tin_chi
    ORDER BY so_sv DESC, ct.Ma_mon ASC
    LIMIT 15
")->fetchAll();
foreach ($top15 as $idx => $row) {
    echo sprintf("   %2d. %-7s | %-44s | %2d TC | %3d SV\n", $idx + 1, $row['Ma_mon'], $row['Ten_mon'], $row['So_tin_chi'], $row['so_sv']);
}

echo "\n9. Thống kê các môn tự chọn/ít SV (< 15 SV) ở HK2 2026-2027 (để test duyệt mở lớp):\n";
$lowDemand = $pdo->query("
    SELECT ct.Ma_mon, m.Ten_mon, COUNT(DISTINCT kh.Ma_SV) AS so_sv
    FROM CHI_TIET_KHHT ct
    JOIN KE_HOACH_HOC_TAP kh ON ct.Ma_KH = kh.Ma_KH
    JOIN MON_HOC m ON ct.Ma_mon = m.Ma_mon
    WHERE ct.Ma_nam_hoc = 'NH2627' AND ct.Ma_HK = 'HK2'
    GROUP BY ct.Ma_mon, m.Ten_mon
    HAVING so_sv < 15
    ORDER BY so_sv DESC, ct.Ma_mon ASC
    LIMIT 15
")->fetchAll();
foreach ($lowDemand as $row) {
    echo sprintf("   - %-7s | %-44s | %2d SV\n", $row['Ma_mon'], $row['Ten_mon'], $row['so_sv']);
}

echo "\n10. Kiểm thử nhanh các hàm lõi PHP động theo NOW()/CURDATE():\n";
$studySem = getCurrentStudySemester($pdo);
$regSem   = getActiveRegistrationSemester($pdo);
$pDKHP    = isPeriodOpen($pdo, 'DANG_KY_HOC_PHAN', 'NH2627', 'HK2', 'K49', 6);
$pRutHP   = isPeriodOpen($pdo, 'RUT_HOC_PHAN', 'NH2627', 'HK2', 'K49', 6);
$pNhap    = isPeriodOpen($pdo, 'NHAP_DIEM', 'NH2627', 'HK1');
$pKHHT    = isPeriodOpen($pdo, 'LAP_KHHT', 'NH2627', 'HK2');
$sumDemoSV = calculateStudentAcademicSummary($pdo, 'B2300001');

echo sprintf("   - getCurrentStudySemester():       %s - %s (%s -> %s)\n", $studySem['Ma_HK'], $studySem['Ten_nam_hoc'], $studySem['Ngay_bat_dau'], $studySem['Ngay_ket_thuc']);
echo sprintf("   - getActiveRegistrationSemester(): %s - %s\n", $regSem['Ma_HK'], $regSem['Ten_nam_hoc']);
echo sprintf("   - isPeriodOpen(DANG_KY_HOC_PHAN):  %s (%s)\n", $pDKHP['is_open'] ? 'MỞ' : 'ĐÓNG', $pDKHP['status']);
echo sprintf("   - isPeriodOpen(RUT_HOC_PHAN):      %s (%s) -> %s\n", $pRutHP['is_open'] ? 'MỞ' : 'ĐÓNG', $pRutHP['status'], $pRutHP['message']);
echo sprintf("   - isPeriodOpen(NHAP_DIEM):         %s (%s)\n", $pNhap['is_open'] ? 'MỞ' : 'ĐÓNG', $pNhap['status']);
echo sprintf("   - isPeriodOpen(LAP_KHHT):          %s (%s)\n", $pKHHT['is_open'] ? 'MỞ' : 'ĐÓNG', $pKHHT['status']);
echo sprintf(
    "   - B2300001 (Nguyễn Văn An):        Avatar='%s' | TC tích lũy=%d/%d (%d%%) | TC tính GPA=%d | CPA=%.2f (%s)\n",
    getAvatarInitial('Nguyễn Văn An'),
    $sumDemoSV['tong_tc_tich_luy'],
    $sumDemoSV['tong_tc_chuong_trinh'],
    $sumDemoSV['phan_tram_hoan_thanh'],
    $sumDemoSV['tong_tc_tinh_gpa'],
    $sumDemoSV['cpa_tich_luy'] ?? 0.0,
    $sumDemoSV['xep_loai']
);
echo sprintf("   - formatTietHoc(1, 3):             %s\n", formatTietHoc(1, 3));
echo "=========================================================================\n";
