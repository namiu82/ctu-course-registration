<?php
declare(strict_types=1);

/**
 * Thư viện hàm lõi nghiệp vụ học vụ - Trường CNTT&TT, Đại học Cần Thơ.
 * Toàn bộ trạng thái thời gian học vụ truy vấn động theo NOW()/CURDATE() của máy chủ.
 */

/**
 * Xác định học kỳ đang diễn ra học tập & nhập điểm theo đồng hồ máy chủ (CURDATE()).
 */
function getCurrentStudySemester(PDO $pdo): ?array
{
    $sql = "
        SELECT hknh.Ma_nam_hoc, nh.Ten_nam_hoc, nh.Nam_bat_dau,
               hknh.Ma_HK, hk.Ten_HK, hk.Thu_tu,
               hknh.Ngay_bat_dau, hknh.Ngay_ket_thuc, hknh.Trang_thai
        FROM HOC_KY_NAM_HOC hknh
        JOIN NAM_HOC nh ON hknh.Ma_nam_hoc = nh.Ma_nam_hoc
        JOIN HOC_KY hk ON hknh.Ma_HK = hk.Ma_HK
        WHERE CURDATE() BETWEEN hknh.Ngay_bat_dau AND hknh.Ngay_ket_thuc
        ORDER BY hknh.Ngay_bat_dau DESC
        LIMIT 1
    ";
    $row = $pdo->query($sql)->fetch();
    if ($row) {
        return $row;
    }

    // Dự phòng khi rơi vào khoảng nghỉ giữa hai học kỳ: lấy học kỳ Dang_hoc hoặc gần nhất đã bắt đầu
    $fallback = "
        SELECT hknh.Ma_nam_hoc, nh.Ten_nam_hoc, nh.Nam_bat_dau,
               hknh.Ma_HK, hk.Ten_HK, hk.Thu_tu,
               hknh.Ngay_bat_dau, hknh.Ngay_ket_thuc, hknh.Trang_thai
        FROM HOC_KY_NAM_HOC hknh
        JOIN NAM_HOC nh ON hknh.Ma_nam_hoc = nh.Ma_nam_hoc
        JOIN HOC_KY hk ON hknh.Ma_HK = hk.Ma_HK
        WHERE hknh.Trang_thai = 'Dang_hoc' OR hknh.Ngay_bat_dau <= CURDATE()
        ORDER BY (hknh.Trang_thai = 'Dang_hoc') DESC, hknh.Ngay_bat_dau DESC
        LIMIT 1
    ";
    $row = $pdo->query($fallback)->fetch();
    return $row ?: null;
}

/**
 * Xác định học kỳ đang mở đợt đăng ký học phần theo đồng hồ máy chủ (NOW()).
 */
function getActiveRegistrationSemester(PDO $pdo): ?array
{
    // Ưu tiên đợt ĐKHP đang mở tại thời điểm NOW()
    $sql = "
        SELECT d.Ma_dot, d.Ten_dot, d.Thoi_gian_bat_dau, d.Thoi_gian_ket_thuc,
               hknh.Ma_nam_hoc, nh.Ten_nam_hoc, nh.Nam_bat_dau,
               hknh.Ma_HK, hk.Ten_HK, hk.Thu_tu,
               hknh.Ngay_bat_dau, hknh.Ngay_ket_thuc, hknh.Trang_thai
        FROM DOT_HOC_VU d
        JOIN HOC_KY_NAM_HOC hknh ON d.Ma_nam_hoc = hknh.Ma_nam_hoc AND d.Ma_HK = hknh.Ma_HK
        JOIN NAM_HOC nh ON hknh.Ma_nam_hoc = nh.Ma_nam_hoc
        JOIN HOC_KY hk ON hknh.Ma_HK = hk.Ma_HK
        WHERE d.Loai_dot = 'DANG_KY_HOC_PHAN'
          AND d.Trang_thai = 'Mo'
          AND NOW() BETWEEN d.Thoi_gian_bat_dau AND d.Thoi_gian_ket_thuc
        ORDER BY d.Thoi_gian_bat_dau ASC
        LIMIT 1
    ";
    $row = $pdo->query($sql)->fetch();
    if ($row) {
        return $row;
    }

    // Dự phòng 1: đợt ĐKHP sắp mở gần nhất
    $upcoming = "
        SELECT d.Ma_dot, d.Ten_dot, d.Thoi_gian_bat_dau, d.Thoi_gian_ket_thuc,
               hknh.Ma_nam_hoc, nh.Ten_nam_hoc, nh.Nam_bat_dau,
               hknh.Ma_HK, hk.Ten_HK, hk.Thu_tu,
               hknh.Ngay_bat_dau, hknh.Ngay_ket_thuc, hknh.Trang_thai
        FROM DOT_HOC_VU d
        JOIN HOC_KY_NAM_HOC hknh ON d.Ma_nam_hoc = hknh.Ma_nam_hoc AND d.Ma_HK = hknh.Ma_HK
        JOIN NAM_HOC nh ON hknh.Ma_nam_hoc = nh.Ma_nam_hoc
        JOIN HOC_KY hk ON hknh.Ma_HK = hk.Ma_HK
        WHERE d.Loai_dot = 'DANG_KY_HOC_PHAN'
          AND d.Trang_thai = 'Mo'
          AND d.Thoi_gian_ket_thuc >= NOW()
        ORDER BY d.Thoi_gian_bat_dau ASC
        LIMIT 1
    ";
    $row = $pdo->query($upcoming)->fetch();
    if ($row) {
        return $row;
    }

    // Dự phòng 2: học kỳ sắp tới gần nhất sau học kỳ hiện tại
    $nextSem = "
        SELECT hknh.Ma_nam_hoc, nh.Ten_nam_hoc, nh.Nam_bat_dau,
               hknh.Ma_HK, hk.Ten_HK, hk.Thu_tu,
               hknh.Ngay_bat_dau, hknh.Ngay_ket_thuc, hknh.Trang_thai
        FROM HOC_KY_NAM_HOC hknh
        JOIN NAM_HOC nh ON hknh.Ma_nam_hoc = nh.Ma_nam_hoc
        JOIN HOC_KY hk ON hknh.Ma_HK = hk.Ma_HK
        WHERE hknh.Ngay_bat_dau > CURDATE()
        ORDER BY hknh.Ngay_bat_dau ASC
        LIMIT 1
    ";
    $row = $pdo->query($nextSem)->fetch();
    return $row ?: null;
}

/**
 * Kiểm tra một đợt học vụ (LAP_KHHT, DANG_KY_HOC_PHAN, RUT_HOC_PHAN, NHAP_DIEM)
 * có đang mở tại thời điểm NOW() hay không.
 *
 * @return array{is_open: bool, status: string, dot: ?array, message: string}
 */
function isPeriodOpen(
    PDO $pdo,
    string $loaiDot,
    ?string $maNamHoc = null,
    ?string $maHK = null,
    ?string $maKhoa = null,
    ?int $nhomKhoa = null
): array {
    $conditions = ['d.Loai_dot = :loai_dot'];
    $params = ['loai_dot' => $loaiDot];

    if ($maNamHoc !== null && $maNamHoc !== '') {
        $conditions[] = 'd.Ma_nam_hoc = :ma_nh';
        $params['ma_nh'] = $maNamHoc;
    }
    if ($maHK !== null && $maHK !== '') {
        $conditions[] = 'd.Ma_HK = :ma_hk';
        $params['ma_hk'] = $maHK;
    }
    if ($maKhoa !== null && $maKhoa !== '') {
        $khoaNum = (preg_match('/^K(\d+)$/i', $maKhoa, $km)) ? (int)$km[1] : 999;
        if ($khoaNum <= 49) {
            $conditions[] = "(d.Khoa_ap_dung = 'ALL' OR FIND_IN_SET(:ma_khoa, REPLACE(d.Khoa_ap_dung, ' ', '')) > 0 OR FIND_IN_SET('K49_TRO_VE_TRUOC', REPLACE(d.Khoa_ap_dung, ' ', '')) > 0)";
        } else {
            $conditions[] = "(d.Khoa_ap_dung = 'ALL' OR FIND_IN_SET(:ma_khoa, REPLACE(d.Khoa_ap_dung, ' ', '')) > 0)";
        }
        $params['ma_khoa'] = $maKhoa;
    }
    if ($nhomKhoa !== null) {
        $conditions[] = '(d.Nhom_khoa IS NULL OR d.Nhom_khoa = :nhom_khoa)';
        $params['nhom_khoa'] = $nhomKhoa;
    }

    $whereSql = implode(' AND ', $conditions);

    $sql = "
        SELECT d.*, nh.Ten_nam_hoc, hk.Ten_HK,
               CASE
                   WHEN d.Trang_thai = 'Mo' AND NOW() BETWEEN d.Thoi_gian_bat_dau AND d.Thoi_gian_ket_thuc THEN 'OPEN'
                   WHEN d.Trang_thai = 'Mo' AND NOW() < d.Thoi_gian_bat_dau THEN 'UPCOMING'
                   ELSE 'CLOSED'
               END AS Trang_thai_thuc_te
        FROM DOT_HOC_VU d
        JOIN NAM_HOC nh ON d.Ma_nam_hoc = nh.Ma_nam_hoc
        JOIN HOC_KY hk ON d.Ma_HK = hk.Ma_HK
        WHERE {$whereSql}
        ORDER BY FIELD(Trang_thai_thuc_te, 'OPEN', 'UPCOMING', 'CLOSED'),
                 (d.Nhom_khoa IS NOT NULL) DESC,
                 (d.Khoa_ap_dung <> 'ALL') DESC,
                 d.Thoi_gian_bat_dau ASC
        LIMIT 1
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $dot = $stmt->fetch();

    if (!$dot) {
        return [
            'is_open' => false,
            'status'  => 'NOT_CONFIGURED',
            'dot'     => null,
            'message' => 'Chưa có lịch mở đợt học vụ phù hợp trong hệ thống.',
        ];
    }

    $startFmt = date('H:i d/m/Y', strtotime($dot['Thoi_gian_bat_dau']));
    $endFmt   = date('H:i d/m/Y', strtotime($dot['Thoi_gian_ket_thuc']));

    if ($dot['Trang_thai_thuc_te'] === 'OPEN') {
        return [
            'is_open' => true,
            'status'  => 'OPEN',
            'dot'     => $dot,
            'message' => sprintf('%s đang mở (từ %s đến %s).', $dot['Ten_dot'], $startFmt, $endFmt),
        ];
    }

    if ($dot['Trang_thai_thuc_te'] === 'UPCOMING') {
        return [
            'is_open' => false,
            'status'  => 'UPCOMING',
            'dot'     => $dot,
            'message' => sprintf('%s chưa tới hạn mở (dự kiến từ %s đến %s).', $dot['Ten_dot'], $startFmt, $endFmt),
        ];
    }

    return [
        'is_open' => false,
        'status'  => 'CLOSED',
        'dot'     => $dot,
        'message' => sprintf('%s đã đóng (thời gian áp dụng: %s đến %s).', $dot['Ten_dot'], $startFmt, $endFmt),
    ];
}

/**
 * Lấy cấu hình quy định đăng ký học phần cho một học kỳ.
 */
function getRegistrationRules(PDO $pdo, string $maNamHoc, string $maHK): array
{
    $stmt = $pdo->prepare("
        SELECT *
        FROM QUY_DINH_DANG_KY
        WHERE Ma_nam_hoc = :ma_nh AND Ma_HK = :ma_hk
        LIMIT 1
    ");
    $stmt->execute(['ma_nh' => $maNamHoc, 'ma_hk' => $maHK]);
    $row = $stmt->fetch();

    if ($row) {
        return $row;
    }

    return [
        'Ma_nam_hoc'              => $maNamHoc,
        'Ma_HK'                   => $maHK,
        'Tin_chi_toi_da'          => 20,
        'Tin_chi_toi_da_canh_bao' => 14,
        'Kiem_tra_tien_quyet'     => 1,
        'Kiem_tra_trung_lich'     => 1,
        'Hien_thi_hoc_phi'        => 1,
        'Noi_dong_hoc_phi'        => '90 Lý Tự Trọng - TP. Cần Thơ',
        'Mo_ta_nhom_khoa'         => null,
    ];
}

/**
 * Quy đổi điểm thang 10 sang điểm chữ, thang 4 và trạng thái đạt chuẩn Đại học Cần Thơ.
 *
 * @return array{diem_chu: ?string, diem_he_4: ?float, dat: bool, trang_thai: string}
 */
function convertScoreToCTU(?float $diemSo, bool $laDiemMien = false): array
{
    if ($laDiemMien) {
        return [
            'diem_chu'   => 'M',
            'diem_he_4'  => null,
            'dat'        => true,
            'trang_thai' => 'Mien',
        ];
    }

    if ($diemSo === null) {
        return [
            'diem_chu'   => null,
            'diem_he_4'  => null,
            'dat'        => false,
            'trang_thai' => 'Dang_hoc',
        ];
    }

    $d = round($diemSo, 2);

    if ($d >= 9.0) {
        return ['diem_chu' => 'A',  'diem_he_4' => 4.0, 'dat' => true,  'trang_thai' => 'Dat'];
    }
    if ($d >= 8.0) {
        return ['diem_chu' => 'B+', 'diem_he_4' => 3.5, 'dat' => true,  'trang_thai' => 'Dat'];
    }
    if ($d >= 7.0) {
        return ['diem_chu' => 'B',  'diem_he_4' => 3.0, 'dat' => true,  'trang_thai' => 'Dat'];
    }
    if ($d >= 6.5) {
        return ['diem_chu' => 'C+', 'diem_he_4' => 2.5, 'dat' => true,  'trang_thai' => 'Dat'];
    }
    if ($d >= 5.5) {
        return ['diem_chu' => 'C',  'diem_he_4' => 2.0, 'dat' => true,  'trang_thai' => 'Dat'];
    }
    if ($d >= 5.0) {
        return ['diem_chu' => 'D+', 'diem_he_4' => 1.5, 'dat' => true,  'trang_thai' => 'Dat'];
    }
    if ($d >= 4.0) {
        return ['diem_chu' => 'D',  'diem_he_4' => 1.0, 'dat' => true,  'trang_thai' => 'Dat'];
    }

    return ['diem_chu' => 'F', 'diem_he_4' => 0.0, 'dat' => false, 'trang_thai' => 'Khong_dat'];
}

/**
 * Xếp loại học lực theo thang điểm 4 CTU.
 */
function classifyCTUGPA(?float $gpa): string
{
    if ($gpa === null) {
        return 'Chưa xếp loại';
    }
    if ($gpa >= 3.60) {
        return 'Xuất sắc';
    }
    if ($gpa >= 3.20) {
        return 'Giỏi';
    }
    if ($gpa >= 2.50) {
        return 'Khá';
    }
    if ($gpa >= 2.00) {
        return 'Trung bình';
    }
    return 'Yếu';
}

/**
 * Tổng hợp kết quả học tập đầy đủ của một sinh viên theo quy chế tín chỉ CTU:
 * - Tín chỉ đăng ký: tổng tín chỉ các lớp đã đăng ký (không tính lớp đã rút).
 * - Tín chỉ tích lũy: cộng các học phần Đạt (kể cả GDQP/GDTC) và học phần được Miễn (M), lấy lần cao nhất mỗi môn.
 * - GPA học kỳ & GPA tích lũy (hệ 4): LOẠI TRỪ các học phần có Khong_tinh_GPA = 1, môn Miễn (La_diem_mien = 1) và môn đang học.
 */
function calculateStudentAcademicSummary(PDO $pdo, string $maSV): array
{
    $stmtSV = $pdo->prepare("
        SELECT sv.Ma_SV, sv.Ma_nganh, sv.Ma_khoa, n.Tong_tin_chi
        FROM SINH_VIEN sv
        JOIN NGANH_DAO_TAO n ON sv.Ma_nganh = n.Ma_nganh
        WHERE sv.Ma_SV = :ma_sv
        LIMIT 1
    ");
    $stmtSV->execute(['ma_sv' => $maSV]);
    $svInfo = $stmtSV->fetch();
    $tongTCChuongTrinh = $svInfo ? (int)$svInfo['Tong_tin_chi'] : 161;

    $stmt = $pdo->prepare("
        SELECT l.Ma_nam_hoc, nh.Ten_nam_hoc, nh.Nam_bat_dau,
               l.Ma_HK, hk.Ten_HK, hk.Thu_tu,
               l.Ma_lop, l.Ma_nhom,
               m.Ma_mon, m.Ten_mon, m.So_tin_chi, m.La_dieu_kien, m.Khong_tinh_GPA,
               ct.Trang_thai_DK, ct.Diem_so, ct.Diem_chu, ct.Diem_he_4,
               ct.La_diem_mien, ct.Trang_thai_qua_mon
        FROM CHI_TIET_DANG_KY ct
        JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
        JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
        JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
        JOIN NAM_HOC nh ON l.Ma_nam_hoc = nh.Ma_nam_hoc
        JOIN HOC_KY hk ON l.Ma_HK = hk.Ma_HK
        WHERE dk.Ma_SV = :ma_sv
          AND ct.Trang_thai_DK IN ('Da_dang_ky', 'Da_rut')
        ORDER BY nh.Nam_bat_dau ASC, hk.Thu_tu ASC, m.Ma_mon ASC
    ");
    $stmt->execute(['ma_sv' => $maSV]);
    $rows = $stmt->fetchAll();

    $semesters = [];
    foreach ($rows as $r) {
        $key = $r['Ma_nam_hoc'] . '_' . $r['Ma_HK'];
        if (!isset($semesters[$key])) {
            $semesters[$key] = [
                'Ma_nam_hoc'           => $r['Ma_nam_hoc'],
                'Ten_nam_hoc'          => $r['Ten_nam_hoc'],
                'Ma_HK'                => $r['Ma_HK'],
                'Ten_HK'               => $r['Ten_HK'],
                'mon_hoc'              => [],
                'tc_dang_ky'           => 0,
                'tc_tich_luy_hk'       => 0,
                'tc_tinh_gpa_hk'       => 0,
                'gpa_hk'               => null,
                'tc_tich_luy_luy_tien' => 0,
                'cpa_luy_tien'         => null,
            ];
        }
        $semesters[$key]['mon_hoc'][] = $r;
    }

    // Theo dõi kết quả tốt nhất theo từng học phần để tính tích lũy lũy tiến
    $bestAccumulated = []; // Ma_mon => ['tc' => int, 'tich_luy' => bool]
    $bestGpaCourse   = []; // Ma_mon => ['tc' => int, 'he4' => float]
    $tongTCDangKyAll = 0;

    foreach ($semesters as &$sem) {
        $tcDK = 0;
        $tcTichLuyHK = 0;
        $tongDiem4HK = 0.0;
        $tongTCGpaHK = 0;

        foreach ($sem['mon_hoc'] as $m) {
            $tc = (int)$m['So_tin_chi'];
            $maMon = $m['Ma_mon'];
            $khongTinhGPA = ((int)$m['Khong_tinh_GPA'] === 1);
            $laRutHP = ($m['Trang_thai_DK'] === 'Da_rut' || $m['Trang_thai_qua_mon'] === 'Rut_HP' || $m['Diem_chu'] === 'W');
            $laMien = (!$laRutHP && ((int)$m['La_diem_mien'] === 1 || $m['Trang_thai_qua_mon'] === 'Mien' || $m['Diem_chu'] === 'M'));

            // Học phần rút (điểm W): hiển thị trên bảng điểm nhưng không cộng tích lũy và không tính vào GPA/CPA
            if ($laRutHP) {
                continue;
            }

            $tcDK += $tc;
            $tongTCDangKyAll += $tc;

            if ($laMien) {
                $tcTichLuyHK += $tc;
                $bestAccumulated[$maMon] = ['tc' => $tc, 'tich_luy' => true];
                unset($bestGpaCourse[$maMon]);
                continue;
            }

            if ($m['Diem_so'] === null && $m['Diem_he_4'] === null) {
                // Đang học, chưa có điểm
                continue;
            }

            if ($m['Diem_he_4'] !== null) {
                $he4 = (float)$m['Diem_he_4'];
                $dat = ($m['Trang_thai_qua_mon'] === 'Dat') || ($he4 >= 1.0);
            } else {
                $qd = convertScoreToCTU((float)$m['Diem_so'], false);
                $he4 = (float)$qd['diem_he_4'];
                $dat = $qd['dat'];
            }

            if ($dat) {
                $tcTichLuyHK += $tc;
                $bestAccumulated[$maMon] = ['tc' => $tc, 'tich_luy' => true];
            } elseif (!isset($bestAccumulated[$maMon])) {
                $bestAccumulated[$maMon] = ['tc' => $tc, 'tich_luy' => false];
            }

            // Chỉ đưa vào mẫu số/tử số GPA khi không bị gắn cờ Khong_tinh_GPA
            if (!$khongTinhGPA) {
                $tongDiem4HK += $he4 * $tc;
                $tongTCGpaHK += $tc;

                if (!isset($bestGpaCourse[$maMon]) || $he4 > $bestGpaCourse[$maMon]['he4']) {
                    $bestGpaCourse[$maMon] = ['tc' => $tc, 'he4' => $he4];
                }
            }
        }

        $sem['tc_dang_ky']     = $tcDK;
        $sem['tc_tich_luy_hk'] = $tcTichLuyHK;
        $sem['tc_tinh_gpa_hk'] = $tongTCGpaHK;
        $sem['gpa_hk']         = $tongTCGpaHK > 0 ? round($tongDiem4HK / $tongTCGpaHK, 2) : null;

        // Tính lũy tiến đến cuối học kỳ này
        $tcTLLuyTien = 0;
        foreach ($bestAccumulated as $acc) {
            if ($acc['tich_luy']) {
                $tcTLLuyTien += $acc['tc'];
            }
        }
        $sumGpaAll = 0.0;
        $sumTCGpaAll = 0;
        foreach ($bestGpaCourse as $gItem) {
            $sumGpaAll += $gItem['he4'] * $gItem['tc'];
            $sumTCGpaAll += $gItem['tc'];
        }

        $sem['tc_tich_luy_luy_tien'] = $tcTLLuyTien;
        $sem['cpa_luy_tien']         = $sumTCGpaAll > 0 ? round($sumGpaAll / $sumTCGpaAll, 2) : null;
    }
    unset($sem);

    $tongTCTichLuy = 0;
    foreach ($bestAccumulated as $acc) {
        if ($acc['tich_luy']) {
            $tongTCTichLuy += $acc['tc'];
        }
    }

    $tongDiem4TichLuy = 0.0;
    $tongTCTinhGPA = 0;
    foreach ($bestGpaCourse as $gItem) {
        $tongDiem4TichLuy += $gItem['he4'] * $gItem['tc'];
        $tongTCTinhGPA += $gItem['tc'];
    }

    $cpaTichLuy = $tongTCTinhGPA > 0 ? round($tongDiem4TichLuy / $tongTCTinhGPA, 2) : null;
    $phanTram = $tongTCChuongTrinh > 0
        ? min(100, (int)round(($tongTCTichLuy / $tongTCChuongTrinh) * 100))
        : 0;

    return [
        'ma_sv'                 => $maSV,
        'tong_tc_dang_ky'       => $tongTCDangKyAll,
        'tong_tc_tich_luy'      => $tongTCTichLuy,
        'tong_tc_tinh_gpa'      => $tongTCTinhGPA,
        'tong_tc_chuong_trinh'  => $tongTCChuongTrinh,
        'cpa_tich_luy'          => $cpaTichLuy,
        'phan_tram_hoan_thanh'  => $phanTram,
        'xep_loai'              => classifyCTUGPA($cpaTichLuy),
        'theo_hoc_ky'           => $semesters,
    ];
}

/**
 * Bảng phân bố thời gian các tiết học chuẩn Trường Đại học Cần Thơ:
 * - Buổi sáng: Tiết 1 (07:00–07:50), Tiết 2 (07:50–08:40), Tiết 3 (08:50–09:40),
 *              Tiết 4 (09:50–10:40), Tiết 5 (10:40–11:30).
 * - Buổi chiều: Tiết 6 (13:30–14:20), Tiết 7 (14:20–15:10), Tiết 8 (15:20–16:10),
 *               Tiết 9 (16:10–17:00), Tiết 10 (17:00–17:50 — Tiết nghỉ chung / SHCVHT).
 *
 * @return array<int, array{0: string, 1: string}>
 */
function getCtuPeriodTimes(): array
{
    return [
        1  => ['07:00', '07:50'],
        2  => ['07:50', '08:40'],
        3  => ['08:50', '09:40'],
        4  => ['09:50', '10:40'],
        5  => ['10:40', '11:30'],
        6  => ['13:30', '14:20'],
        7  => ['14:20', '15:10'],
        8  => ['15:20', '16:10'],
        9  => ['16:10', '17:00'],
        10 => ['17:00', '17:50'],
        11 => ['18:00', '18:50'],
        12 => ['18:50', '19:40'],
    ];
}

/**
 * Định dạng tiết học theo khung giờ chuẩn Đại học Cần Thơ (Tiết 1..12).
 */
function formatTietHoc(?int $tietBD, ?int $soTiet, bool $includeTime = true): string
{
    if ($tietBD === null || $soTiet === null || $tietBD < 1 || $soTiet < 1) {
        return 'Chưa xếp tiết';
    }

    $tietKT = $tietBD + $soTiet - 1;
    $label = ($soTiet === 1)
        ? sprintf('Tiết %d', $tietBD)
        : sprintf('Tiết %d–%d', $tietBD, $tietKT);

    if (!$includeTime) {
        return $label;
    }

    $khungGio = getCtuPeriodTimes();

    if (isset($khungGio[$tietBD], $khungGio[$tietKT])) {
        return sprintf('%s (%s–%s)', $label, $khungGio[$tietBD][0], $khungGio[$tietKT][1]);
    }

    return $label;
}

/**
 * Lấy chữ cái đầu của Tên tiếng Việt chuẩn UTF-8 (VD: "Nguyễn Văn An" -> "A").
 */
function getAvatarInitial(string $hoTen): string
{
    $cleaned = trim(preg_replace('/\s+/u', ' ', $hoTen) ?? '');
    if ($cleaned === '') {
        return '?';
    }
    $parts = explode(' ', $cleaned);
    $ten = end($parts);
    return mb_strtoupper(mb_substr($ten, 0, 1, 'UTF-8'), 'UTF-8');
}

/**
 * Định dạng nhãn học kỳ thứ (1..13) theo Kế hoạch học tập mẫu Khóa 52 chính thức của Trường CNTT&TT – ĐHCT:
 * - Đầy đủ: "Năm 1 — Học kỳ 1" ... "Năm 5 — Học kỳ 1"
 * - Rút gọn: "N1 · HK1" ... "N5 · HK1"
 */
function formatHocKyThuLabel(int $hkThu, bool $short = false): string
{
    $hkThu = max(1, min(14, $hkThu));
    $namThu = intdiv($hkThu - 1, 3) + 1;
    $kyTrongNam = (($hkThu - 1) % 3) + 1;
    return $short
        ? "N{$namThu} · HK{$kyTrongNam}"
        : "Năm {$namThu} — Học kỳ {$kyTrongNam}";
}

/**
 * Nhân bản tự động 161 tín chỉ từ KHHT_MAU (13 học kỳ theo KHHT mẫu K52 chính thức ĐHCT) vào KHHT cá nhân cho sinh viên mới.
 *
 * @return array{ma_kh: string, inserted_courses: int, total_credits: int}
 */
function cloneDefaultKHHT(
    PDO $pdo,
    string $maSV,
    string $maNganh,
    string $maKhoa,
    bool $resetExisting = false
): array {
    $stmtKhoa = $pdo->prepare("SELECT Nam_tuyen_sinh FROM KHOA_HOC WHERE Ma_khoa = :ma_khoa LIMIT 1");
    $stmtKhoa->execute(['ma_khoa' => $maKhoa]);
    $khoa = $stmtKhoa->fetch();

    if (!$khoa) {
        throw new InvalidArgumentException("Không tìm thấy khóa học: {$maKhoa}");
    }
    $namTS = (int)$khoa['Nam_tuyen_sinh'];

    $stmtMau = $pdo->prepare("
        SELECT km.Hoc_ky_thu, km.Ma_mon, m.So_tin_chi
        FROM KHHT_MAU km
        JOIN MON_HOC m ON km.Ma_mon = m.Ma_mon
        WHERE km.Ma_nganh = :ma_nganh
        ORDER BY km.Hoc_ky_thu ASC, km.Ma_mon ASC
    ");
    $stmtMau->execute(['ma_nganh' => $maNganh]);
    $mauRows = $stmtMau->fetchAll();

    if (empty($mauRows)) {
        throw new RuntimeException("Ngành {$maNganh} chưa có dữ liệu KHHT_MAU.");
    }

    $maKH = 'KH_' . $maSV;
    $manageTx = !$pdo->inTransaction();
    if ($manageTx) {
        $pdo->beginTransaction();
    }

    try {
        $stmtUpsertKH = $pdo->prepare("
            INSERT INTO KE_HOACH_HOC_TAP (Ma_KH, Ma_SV, Ngay_tao, Lan_cap_nhat_cuoi)
            VALUES (:ma_kh, :ma_sv, NOW(), NOW())
            ON DUPLICATE KEY UPDATE Lan_cap_nhat_cuoi = NOW()
        ");
        $stmtUpsertKH->execute(['ma_kh' => $maKH, 'ma_sv' => $maSV]);

        if ($resetExisting) {
            $stmtDel = $pdo->prepare("DELETE FROM CHI_TIET_KHHT WHERE Ma_KH = :ma_kh");
            $stmtDel->execute(['ma_kh' => $maKH]);
        }

        $stmtInsertCT = $pdo->prepare("
            INSERT IGNORE INTO CHI_TIET_KHHT (Ma_KH, Ma_nam_hoc, Ma_HK, Ma_mon, La_cai_thien, Ngay_them)
            VALUES (:ma_kh, :ma_nh, :ma_hk, :ma_mon, 0, NOW())
        ");

        $inserted = 0;
        $totalCredits = 0;

        foreach ($mauRows as $row) {
            $hkThu = max(1, min(14, (int)$row['Hoc_ky_thu']));
            $yearOffset = intdiv($hkThu - 1, 3);
            $hkIndex = (($hkThu - 1) % 3) + 1;

            $y1 = $namTS + $yearOffset;
            $y2 = $y1 + 1;
            $maNamHoc = sprintf('NH%02d%02d', $y1 % 100, $y2 % 100);
            $maHK = 'HK' . $hkIndex;

            $stmtInsertCT->execute([
                'ma_kh'  => $maKH,
                'ma_nh'  => $maNamHoc,
                'ma_hk'  => $maHK,
                'ma_mon' => $row['Ma_mon'],
            ]);
            $inserted += $stmtInsertCT->rowCount();
            $totalCredits += (int)$row['So_tin_chi'];
        }

        if ($manageTx) {
            $pdo->commit();
        }

        return [
            'ma_kh'            => $maKH,
            'inserted_courses' => $inserted,
            'total_credits'    => $totalCredits,
        ];
    } catch (Throwable $e) {
        if ($manageTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Trả về thông số tuần học chuẩn theo QĐ 3266/QĐ-ĐHCT (Điều 6):
 * - HK1 (tuần 37–51): 15 tuần (12 tuần dạy & học: 1..12; 3 tuần ôn & thi: 13..15; không nghỉ Tết).
 * - HK2 (tuần 01–17): 17 tuần (12 tuần dạy & học: 1..4, 7..14; nghỉ Tết tuần 5–6; 3 tuần ôn & thi: 15..17).
 * - HK3 (tuần 20–34): 15 tuần (12 tuần dạy & học: 1..12; 3 tuần ôn & thi: 13..15; không nghỉ Tết).
 *
 * @return array{
 *     ma_hk: string,
 *     total_weeks: int,
 *     study_weeks: string,
 *     study_weeks_array: int[],
 *     tet_weeks: int[],
 *     exam_weeks: int[],
 *     iso_week_range: string,
 *     label: string
 * }
 */
function getSemesterWeekMeta(string $maHK): array
{
    if ($maHK === 'HK2') {
        $studyArr = [1, 2, 3, 4, 7, 8, 9, 10, 11, 12, 13, 14];
        return [
            'ma_hk'             => 'HK2',
            'total_weeks'       => 17,
            'study_weeks'       => implode(',', $studyArr),
            'study_weeks_array' => $studyArr,
            'tet_weeks'         => [5, 6],
            'exam_weeks'        => [15, 16, 17],
            'iso_week_range'    => 'Tuần 01–17',
            'label'             => '17 tuần · 12 tuần học 1–4 & 7–14 · nghỉ Tết tuần 5–6 · 3 tuần ôn/thi 15–17',
        ];
    }

    $studyArr = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12];
    $normHK = ($maHK === 'HK3') ? 'HK3' : 'HK1';
    return [
        'ma_hk'             => $normHK,
        'total_weeks'       => 15,
        'study_weeks'       => implode(',', $studyArr),
        'study_weeks_array' => $studyArr,
        'tet_weeks'         => [],
        'exam_weeks'        => [13, 14, 15],
        'iso_week_range'    => $normHK === 'HK3' ? 'Tuần 20–34' : 'Tuần 37–51',
        'label'             => '15 tuần · 12 tuần học 1–12 · 3 tuần ôn/thi 13–15',
    ];
}

/**
 * Danh sách 12 tuần dạy và học mặc định theo học kỳ (QĐ 3266/QĐ-ĐHCT).
 *
 * @return int[]
 */
function getDefaultStudyWeeks(string $maHK): array
{
    return getSemesterWeekMeta($maHK)['study_weeks_array'];
}

/**
 * Rút gọn chuỗi tuần học dạng "1,2,3,4,5,6,7,8,9,10,11,12" -> "1–12"
 * hoặc "1,2,3,4,7,8,9,10,11,12,13,14" -> "1–4, 7–14".
 */
function formatStudyWeeksRange(?string $tuanHoc, string $maHK = 'HK1'): string
{
    $raw = trim((string)$tuanHoc);
    if ($raw === '') {
        $raw = (string)getSemesterWeekMeta($maHK)['study_weeks'];
    }
    $nums = [];
    foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $part) {
        if ($part !== '' && ctype_digit($part)) {
            $n = (int)$part;
            if ($n >= 1 && $n <= 25) {
                $nums[$n] = $n;
            }
        }
    }
    if (empty($nums)) {
        return $raw;
    }
    ksort($nums);
    $vals = array_values($nums);
    $ranges = [];
    $start = $vals[0];
    $prev  = $vals[0];
    $cnt   = count($vals);
    for ($i = 1; $i < $cnt; $i++) {
        if ($vals[$i] === $prev + 1) {
            $prev = $vals[$i];
        } else {
            $ranges[] = ($start === $prev) ? (string)$start : "{$start}–{$prev}";
            $start = $prev = $vals[$i];
        }
    }
    $ranges[] = ($start === $prev) ? (string)$start : "{$start}–{$prev}";
    return implode(', ', $ranges);
}

/**
 * Gợi ý số tiết/tuần theo đúng nhịp 12 tuần học của Đại học Cần Thơ (QĐ 3266):
 * - 1 TC -> 2 tiết/tuần
 * - 2 TC -> 3 tiết/tuần
 * - 3 TC -> 4 tiết/tuần (VD: -----6789---)
 * - >= 4 TC -> 5 tiết/tuần (VD: 12345-------)
 */
function suggestPeriodsPerWeek(int $soTinChi): int
{
    if ($soTinChi <= 1) {
        return 2;
    }
    if ($soTinChi === 2) {
        return 3;
    }
    if ($soTinChi === 3) {
        return 4;
    }
    return 5;
}

/**
 * Định dạng thứ trong tuần (2..8 -> Thứ 2..Chủ nhật).
 */
function formatThuLabel(int $thu): string
{
    if ($thu === 8) {
        return 'Chủ nhật';
    }
    if ($thu >= 2 && $thu <= 7) {
        return 'Thứ ' . $thu;
    }
    return 'Thứ ?';
}

/**
 * Định dạng mã Khóa áp dụng trong DOT_HOC_VU sang tiếng Việt sạch, không in mã thô.
 * VD: 'ALL' -> 'Tất cả khóa', 'K49_TRO_VE_TRUOC' -> 'Khóa 49 trở về trước',
 *     'K47,K48,K49,K50,K51,K52' -> 'Khóa 47 – 52', 'K50' -> 'Khóa 50'.
 */
function formatKhoaApDung(?string $code): string
{
    $raw = strtoupper(trim((string)$code));
    if ($raw === '' || $raw === 'ALL' || $raw === 'TAT_CA') {
        return 'Tất cả khóa';
    }
    if (preg_match('/^K(\d+)_TRO_VE_TRUOC$/', $raw, $m)) {
        return 'Khóa ' . (int)$m[1] . ' trở về trước';
    }

    $parts = array_values(array_filter(array_map('trim', explode(',', $raw)), fn($s) => $s !== ''));
    if (empty($parts)) {
        return 'Tất cả khóa';
    }

    // Nếu toàn bộ phần tử đều dạng K47, K48...
    $nums = [];
    $allSimpleK = true;
    foreach ($parts as $p) {
        if (preg_match('/^K(\d+)$/', $p, $m)) {
            $nums[] = (int)$m[1];
        } else {
            $allSimpleK = false;
            break;
        }
    }

    if ($allSimpleK && !empty($nums)) {
        $nums = array_values(array_unique($nums));
        sort($nums);
        $cnt = count($nums);
        if ($cnt === 1) {
            return 'Khóa ' . $nums[0];
        }
        $isRange = ($cnt >= 3 && ($nums[$cnt - 1] - $nums[0]) === ($cnt - 1));
        if ($isRange) {
            return 'Khóa ' . $nums[0] . ' – ' . $nums[$cnt - 1];
        }
        return 'Khóa ' . implode(', ', $nums);
    }

    $labels = [];
    foreach ($parts as $p) {
        if ($p === 'ALL' || $p === 'TAT_CA') {
            $labels[] = 'Tất cả khóa';
        } elseif (preg_match('/^K(\d+)_TRO_VE_TRUOC$/', $p, $m)) {
            $labels[] = 'Khóa ' . (int)$m[1] . ' trở về trước';
        } elseif (preg_match('/^K(\d+)$/', $p, $m)) {
            $labels[] = 'Khóa ' . (int)$m[1];
        } else {
            $labels[] = $p;
        }
    }
    return implode(', ', $labels);
}

/**
 * Danh mục cố định các Khu nhà / Trường / Khoa theo Sơ đồ Khu II & Khu Hòa An - Đại học Cần Thơ.
 *
 * @return array<string, array{ten: string, mau: string}>
 */
function getCtuBuildingCatalog(): array
{
    return [
        'DI'     => ['ten' => 'Trường Công nghệ Thông tin và Truyền thông', 'mau' => '101/DI, 201/DI, TH01DI'],
        'C1'     => ['ten' => 'Nhà học C1',                                 'mau' => '101/C1'],
        'C2'     => ['ten' => 'Nhà học C2',                                 'mau' => '301/C2'],
        'B1'     => ['ten' => 'Nhà học B1',                                 'mau' => '201/B1'],
        'A3'     => ['ten' => 'Nhà học A3',                                 'mau' => '101/A3'],
        'D1'     => ['ten' => 'Nhà học D1 - Nhà Điều hành',                 'mau' => '404/D1'],
        'D2'     => ['ten' => 'Nhà học D2 - Nhà Điều hành',                 'mau' => '201/D2'],
        'ATL'    => ['ten' => 'Tòa nhà Công nghệ cao',                      'mau' => '201/ATL'],
        'RLC'    => ['ten' => 'Tòa nhà Khu phức hợp Phòng thí nghiệm',      'mau' => '101/RLC'],
        'CN'     => ['ten' => 'Trường Bách khoa',                           'mau' => '101/CN'],
        'KT'     => ['ten' => 'Trường Kinh tế',                             'mau' => '101/KT'],
        'NN'     => ['ten' => 'Trường Nông nghiệp',                         'mau' => '101/NN'],
        'TS'     => ['ten' => 'Trường Thủy sản',                            'mau' => '101/TS'],
        'KH'     => ['ten' => 'Khoa Khoa học Tự nhiên',                     'mau' => '101/KH'],
        'XH'     => ['ten' => 'Khoa Khoa học Xã hội và Nhân văn',           'mau' => '101/XH'],
        'MT'     => ['ten' => 'Khoa Khoa học Chính trị',                    'mau' => '201/MT'],
        'MTN'    => ['ten' => 'Khoa Môi trường và Tài nguyên Thiên nhiên',  'mau' => '101/MTN'],
        'KL'     => ['ten' => 'Khoa Luật',                                  'mau' => '101/KL'],
        'K1'     => ['ten' => 'Khoa Ngoại ngữ',                             'mau' => '101/K1'],
        'DB'     => ['ten' => 'Khoa Dự bị Dân tộc',                         'mau' => '101/DB'],
        'HA'     => ['ten' => 'Khoa Phát triển Nông thôn - Khu Hòa An',     'mau' => '101/HA'],
        'GDTC'   => ['ten' => 'Khoa Giáo dục Thể chất / Nhà thi đấu mới',   'mau' => 'SAN_CL1/GDTC, NTD/GDTC'],
        'TTGDQP' => ['ten' => 'Trung tâm GDQP và An ninh (Khu Hòa An)',     'mau' => 'TTGDQP'],
        'TT'     => ['ten' => 'Phòng học trực tuyến',                       'mau' => 'TTQP01, TT01KH'],
    ];
}

/**
 * Danh mục 5 loại phòng học / cơ sở vật chất chuẩn ĐHCT.
 *
 * @return array<string, array{0: string, 1: string}> [label, badgeClass]
 */
function getCtuRoomTypeLabels(): array
{
    return [
        'Ly_thuyet'     => ['Phòng lý thuyết',               'ctu-tag--neutral'],
        'Thuc_hanh'     => ['Phòng thực hành tin học',       'ctu-tag--info'],
        'San_bai_GDTC'  => ['Sân bãi / Nhà thi đấu (GDTC)',  'ctu-tag--success'],
        'Khu_GDQP'      => ['Khu học tập GDQP (Hòa An)',     'ctu-tag--warning'],
        'Hoi_truong_Ao' => ['Hội trường / Phòng trực tuyến', 'ctu-tag--info'],
    ];
}

/**
 * Tìm mã khu nhà (DI, C1, MT, GDTC, TTGDQP, TT...) từ tên Khu_nha hoặc Ma_phong.
 */
function resolveCtuBuildingCode(?string $khuNha, ?string $maPhong = null): string
{
    $catalog = getCtuBuildingCatalog();
    $khu = trim((string)$khuNha);
    if ($khu !== '') {
        if (isset($catalog[$khu])) {
            return $khu;
        }
        foreach ($catalog as $code => $info) {
            if (mb_strtolower($info['ten'], 'UTF-8') === mb_strtolower($khu, 'UTF-8')) {
                return $code;
            }
        }
    }

    $mp = strtoupper(trim((string)$maPhong));
    if ($mp !== '') {
        if ($mp === 'TTGDQP' || str_starts_with($mp, 'TTGDQP')) {
            return 'TTGDQP';
        }
        if (preg_match('/^TT([A-Z]{2}\d+|\d+[A-Z]{2})$/', $mp)) {
            return 'TT';
        }
        if (preg_match('/^TH\d{2}DI$/', $mp)) {
            return 'DI';
        }
        if (str_contains($mp, '/')) {
            $suffix = substr($mp, (int)strrpos($mp, '/') + 1);
            if (isset($catalog[$suffix])) {
                return $suffix;
            }
        }
    }
    return 'C1';
}

/**
 * Kiểm tra mã phòng học có khớp quy chuẩn ký hiệu theo Khu nhà đã chọn hay không.
 */
function validateCtuRoomCode(string $maPhong, string $buildingCode): ?string
{
    $mp = strtoupper(trim($maPhong));
    $catalog = getCtuBuildingCatalog();
    if (!isset($catalog[$buildingCode])) {
        return 'Khu nhà được chọn không nằm trong danh mục chuẩn của Đại học Cần Thơ.';
    }
    if ($mp === '' || !preg_match('/^[A-Z0-9_\/.-]{3,30}$/', $mp)) {
        return 'Mã phòng chỉ được chứa chữ in hoa, chữ số và ký tự /, _, - (độ dài 3–30 ký tự).';
    }

    $mau = $catalog[$buildingCode]['mau'];
    if ($buildingCode === 'DI') {
        if (!preg_match('/^(\d{2,4}[A-Z]?\/DI|TH\d{2}[A-Z]?DI)$/', $mp)) {
            return "Mã phòng thuộc Trường CNTT&TT (DI) phải có dạng <Số phòng>/DI hoặc THxxDI (VD: {$mau}).";
        }
        return null;
    }
    if ($buildingCode === 'GDTC') {
        if (!preg_match('/^[A-Z0-9_]+\/GDTC$/', $mp)) {
            return "Mã phòng/sân thuộc Khoa GDTC phải kết thúc bằng /GDTC (VD: {$mau}).";
        }
        return null;
    }
    if ($buildingCode === 'TTGDQP') {
        if (!preg_match('/^TTGDQP([0-9A-Z_-]*|\/[A-Z0-9]+)$/', $mp)) {
            return "Mã cơ sở thuộc Trung tâm GDQP & An ninh phải bắt đầu bằng TTGDQP (VD: {$mau}).";
        }
        return null;
    }
    if ($buildingCode === 'TT') {
        if (!preg_match('/^TT[A-Z0-9]{2,10}$/', $mp)) {
            return "Mã phòng học trực tuyến phải bắt đầu bằng TT (VD: {$mau}).";
        }
        return null;
    }

    // Các nhà học / Trường / Khoa tiêu chuẩn: <Số phòng>/<Mã khu nhà> (VD 404/D1, 101/C1, 201/MT, 101/MTN)
    if (!preg_match('/^[A-Z0-9_-]+\/' . preg_quote($buildingCode, '/') . '$/', $mp)) {
        return "Mã phòng thuộc {$catalog[$buildingCode]['ten']} phải kết thúc bằng /{$buildingCode} (VD: {$mau}).";
    }
    return null;
}

/**
 * Kiểm tra mã học phần chuẩn Đại học Cần Thơ (VD: CT101, CT263E, CT080ET, ML014, QP010E, TN001, TC003).
 */
function isValidCtuCourseCode(string $maMon): bool
{
    return (bool)preg_match('/^[A-Z]{2}[0-9]{3}[A-Z]{0,2}$/', strtoupper(trim($maMon)));
}

/**
 * Kiểm tra tên học phần hợp lệ (>= 5 ký tự có nghĩa, không toàn số, không vô nghĩa).
 */
function isValidCtuCourseName(string $tenMon): bool
{
    $clean = trim(preg_replace('/\s+/u', ' ', $tenMon) ?? '');
    if (mb_strlen($clean, 'UTF-8') < 5) {
        return false;
    }
    // Phải chứa ít nhất 3 ký tự chữ (tiếng Việt / Anh)
    if (preg_match_all('/\p{L}/u', $clean) < 3) {
        return false;
    }
    // Chặn chuỗi lặp vô nghĩa kiểu "aaaaa" hoặc chỉ 1 từ ngắn không dấu dưới 5 chữ cái khác nhau
    $lettersOnly = mb_strtolower(preg_replace('/[^\p{L}]/u', '', $clean) ?? '', 'UTF-8');
    $uniqueChars = count(array_unique(preg_split('//u', $lettersOnly, -1, PREG_SPLIT_NO_EMPTY) ?: []));
    if ($uniqueChars < 3) {
        return false;
    }
    return true;
}

/**
 * Định dạng tiền tệ VNĐ.
 */
function formatCurrencyVND(float|int $amount): string
{
    return number_format((float)$amount, 0, ',', '.') . ' đ';
}

/**
 * Chuỗi tuần sinh hoạt cố vấn học tập mặc định theo học kỳ (QĐ 3266/QĐ-ĐHCT):
 * - HK1 / HK3: tuần 3, 7, 11 (đầu, giữa và cuối giai đoạn 12 tuần dạy học).
 * - HK2: tuần 3, 8, 12 (tránh 2 tuần nghỉ Tết Nguyên đán tuần 5–6).
 */
function getDefaultShcvhtWeeks(string $maHK): string
{
    return ($maHK === 'HK2') ? '3,8,12' : '3,7,11';
}

/**
 * Phân tích và chuẩn hóa chuỗi tuần sinh hoạt (VD '3, 7, 11' -> [3, 7, 11]).
 *
 * @return int[]
 */
function parseShcvhtWeeks(?string $tuanStr, int $maxWeek = 17): array
{
    $parts = preg_split('/[\s,;]+/', trim((string)$tuanStr)) ?: [];
    $wks = [];
    foreach ($parts as $p) {
        if ($p === '' || !ctype_digit($p)) {
            continue;
        }
        $n = (int)$p;
        if ($n >= 1 && $n <= $maxWeek) {
            $wks[$n] = $n;
        }
    }
    ksort($wks);
    return array_values($wks);
}

/**
 * Kiểm tra hai chuỗi tuần có tuần giao nhau hay không.
 */
function shcvhtWeeksOverlap(?string $w1, ?string $w2): bool
{
    $a = parseShcvhtWeeks($w1, 20);
    $b = parseShcvhtWeeks($w2, 20);
    if (empty($a) || empty($b)) {
        return true;
    }
    return !empty(array_intersect($a, $b));
}

/**
 * Kiểm tra xung đột phòng học, cố vấn học tập và sinh viên cho một lịch SHCVHT.
 *
 * @return array{room_conflict: ?string, advisor_conflict: ?string, student_conflict: ?string}
 */
function checkShcvhtConflicts(
    PDO $pdo,
    string $maLopCN,
    string $maNH,
    string $maHK,
    int $thu,
    int $tiet,
    string $maPhong,
    string $tuanStr,
    ?string $maCBCoVan = null
): array {
    $res = [
        'room_conflict'    => null,
        'advisor_conflict' => null,
        'student_conflict' => null,
    ];

    if ($maCBCoVan === null) {
        $stCv = $pdo->prepare("SELECT Ma_CB_co_van FROM LOP_CHUYEN_NGANH WHERE Ma_lop_CN = :lop LIMIT 1");
        $stCv->execute(['lop' => $maLopCN]);
        $maCBCoVan = (string)($stCv->fetchColumn() ?: '');
    }

    // 1. Trùng phòng với lớp học phần chính khóa (LICH_HOC)
    $stRmClass = $pdo->prepare("
        SELECT l.Ma_lop, l.Ma_mon, l.Tuan_hoc, lh.Tiet_bat_dau, lh.So_tiet
        FROM LICH_HOC lh
        JOIN LOP_HOC_PHAN l ON lh.Ma_lop = l.Ma_lop
        WHERE l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk
          AND l.Trang_thai_lop <> 'Da_huy'
          AND lh.Ma_phong = :mp AND lh.Thu = :thu
          AND lh.Tiet_bat_dau <= :t1 AND (lh.Tiet_bat_dau + lh.So_tiet - 1) >= :t2
    ");
    $stRmClass->execute(['nh' => $maNH, 'hk' => $maHK, 'mp' => $maPhong, 'thu' => $thu, 't1' => $tiet, 't2' => $tiet]);
    foreach ($stRmClass->fetchAll() as $r) {
        if (shcvhtWeeksOverlap($tuanStr, (string)($r['Tuan_hoc'] ?? ''))) {
            $res['room_conflict'] = "Phòng [{$maPhong}] đã xếp lớp {$r['Ma_lop']} ({$r['Ma_mon']}) vào Thứ {$thu} tiết {$r['Tiet_bat_dau']}–" . ((int)$r['Tiet_bat_dau'] + (int)$r['So_tiet'] - 1) . ".";
            break;
        }
    }

    // 2. Trùng phòng với lịch SHCVHT của lớp chuyên ngành khác
    if ($res['room_conflict'] === null) {
        $stRmSh = $pdo->prepare("
            SELECT Ma_lop_CN, Tuan_sinh_hoat
            FROM LICH_SHCVHT
            WHERE Ma_nam_hoc = :nh AND Ma_HK = :hk
              AND Ma_lop_CN <> :lop
              AND Ma_phong = :mp AND Thu = :thu AND Tiet_bat_dau = :tiet
        ");
        $stRmSh->execute(['nh' => $maNH, 'hk' => $maHK, 'lop' => $maLopCN, 'mp' => $maPhong, 'thu' => $thu, 'tiet' => $tiet]);
        foreach ($stRmSh->fetchAll() as $r) {
            if (shcvhtWeeksOverlap($tuanStr, (string)$r['Tuan_sinh_hoat'])) {
                $res['room_conflict'] = "Phòng [{$maPhong}] đã xếp SHCVHT cho lớp {$r['Ma_lop_CN']} vào Thứ {$thu} tiết {$tiet} (tuần {$r['Tuan_sinh_hoat']}).";
                break;
            }
        }
    }

    // 3. Trùng lịch của Cố vấn học tập (lịch dạy GIANG_DAY hoặc lịch SHCVHT lớp khác)
    if ($maCBCoVan !== '') {
        $stAdvTeach = $pdo->prepare("
            SELECT l.Ma_lop, l.Ma_mon, l.Tuan_hoc, lh.Tiet_bat_dau, lh.So_tiet
            FROM GIANG_DAY gd
            JOIN LOP_HOC_PHAN l ON gd.Ma_lop = l.Ma_lop
            JOIN LICH_HOC lh ON l.Ma_lop = lh.Ma_lop
            WHERE gd.Ma_CB = :cb
              AND l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk
              AND l.Trang_thai_lop <> 'Da_huy'
              AND lh.Thu = :thu
              AND lh.Tiet_bat_dau <= :t1 AND (lh.Tiet_bat_dau + lh.So_tiet - 1) >= :t2
        ");
        $stAdvTeach->execute(['cb' => $maCBCoVan, 'nh' => $maNH, 'hk' => $maHK, 'thu' => $thu, 't1' => $tiet, 't2' => $tiet]);
        foreach ($stAdvTeach->fetchAll() as $r) {
            if (shcvhtWeeksOverlap($tuanStr, (string)($r['Tuan_hoc'] ?? ''))) {
                $res['advisor_conflict'] = "Cố vấn học tập đang có lịch dạy lớp {$r['Ma_lop']} ({$r['Ma_mon']}) vào Thứ {$thu} tiết {$r['Tiet_bat_dau']}–" . ((int)$r['Tiet_bat_dau'] + (int)$r['So_tiet'] - 1) . ".";
                break;
            }
        }

        if ($res['advisor_conflict'] === null) {
            $stAdvSh = $pdo->prepare("
                SELECT sh.Ma_lop_CN, sh.Ma_phong, sh.Tuan_sinh_hoat
                FROM LICH_SHCVHT sh
                JOIN LOP_CHUYEN_NGANH lcn ON sh.Ma_lop_CN = lcn.Ma_lop_CN
                WHERE lcn.Ma_CB_co_van = :cb
                  AND sh.Ma_nam_hoc = :nh AND sh.Ma_HK = :hk
                  AND sh.Ma_lop_CN <> :lop
                  AND sh.Thu = :thu AND sh.Tiet_bat_dau = :tiet
            ");
            $stAdvSh->execute(['cb' => $maCBCoVan, 'nh' => $maNH, 'hk' => $maHK, 'lop' => $maLopCN, 'thu' => $thu, 'tiet' => $tiet]);
            foreach ($stAdvSh->fetchAll() as $r) {
                if (shcvhtWeeksOverlap($tuanStr, (string)$r['Tuan_sinh_hoat'])) {
                    $res['advisor_conflict'] = "Cố vấn học tập đã có lịch SHCVHT lớp {$r['Ma_lop_CN']} (phòng {$r['Ma_phong']}) cùng Thứ {$thu} tiết {$tiet}.";
                    break;
                }
            }
        }
    }

    // 4. Trùng lịch học của sinh viên thuộc lớp chuyên ngành (ưu tiên kiểm tra để không chồng ô TKB)
    $stStu = $pdo->prepare("
        SELECT l.Ma_lop, l.Ma_mon, l.Tuan_hoc, COUNT(DISTINCT dk.Ma_SV) AS so_sv
        FROM SINH_VIEN sv
        JOIN DANG_KY_HOC_PHAN dk ON sv.Ma_SV = dk.Ma_SV
        JOIN CHI_TIET_DANG_KY ct ON dk.Ma_phieu = ct.Ma_phieu
        JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
        JOIN LICH_HOC lh ON l.Ma_lop = lh.Ma_lop
        WHERE sv.Ma_lop_CN = :lop
          AND dk.Ma_nam_hoc = :nh AND dk.Ma_HK = :hk
          AND ct.Trang_thai_DK IN ('Da_dang_ky', 'Cho_dang_ky')
          AND l.Trang_thai_lop <> 'Da_huy' AND l.Khong_xep_TKB = 0
          AND lh.Thu = :thu
          AND lh.Tiet_bat_dau <= :t1 AND (lh.Tiet_bat_dau + lh.So_tiet - 1) >= :t2
        GROUP BY l.Ma_lop, l.Ma_mon, l.Tuan_hoc
        LIMIT 3
    ");
    $stStu->execute(['lop' => $maLopCN, 'nh' => $maNH, 'hk' => $maHK, 'thu' => $thu, 't1' => $tiet, 't2' => $tiet]);
    foreach ($stStu->fetchAll() as $r) {
        if (shcvhtWeeksOverlap($tuanStr, (string)($r['Tuan_hoc'] ?? ''))) {
            $res['student_conflict'] = "Có {$r['so_sv']} sinh viên lớp {$maLopCN} đang học {$r['Ma_mon']} ({$r['Ma_lop']}) trùng Thứ {$thu} tiết {$tiet}.";
            break;
        }
    }

    return $res;
}

/**
 * Tự động xếp lịch SHCVHT cho 1 lớp chuyên ngành trong (Ma_nam_hoc, Ma_HK),
 * phân bổ vào Tiết 9 (16:10–17:00) hoặc Tiết 10 (17:00–17:50) từ Thứ 2 đến Thứ 6,
 * không trùng phòng, không trùng cố vấn học tập và tránh trùng lịch học của sinh viên lớp đó.
 *
 * @return ?array{Ma_lop_CN: string, Thu: int, Tiet_bat_dau: int, Ma_phong: string, Tuan_sinh_hoat: string}
 */
function autoScheduleShcvhtForClass(
    PDO $pdo,
    string $maLopCN,
    string $maNH,
    string $maHK,
    ?string $ghiChu = null
): ?array {
    $stChk = $pdo->prepare("SELECT Ma_lop_CN, Thu, Tiet_bat_dau, Ma_phong, Tuan_sinh_hoat FROM LICH_SHCVHT WHERE Ma_lop_CN = :lop AND Ma_nam_hoc = :nh AND Ma_HK = :hk LIMIT 1");
    $stChk->execute(['lop' => $maLopCN, 'nh' => $maNH, 'hk' => $maHK]);
    $existing = $stChk->fetch();
    if ($existing) {
        return [
            'Ma_lop_CN'      => $existing['Ma_lop_CN'],
            'Thu'            => (int)$existing['Thu'],
            'Tiet_bat_dau'   => (int)$existing['Tiet_bat_dau'],
            'Ma_phong'       => $existing['Ma_phong'],
            'Tuan_sinh_hoat' => $existing['Tuan_sinh_hoat'],
        ];
    }

    $stCv = $pdo->prepare("SELECT Ma_CB_co_van FROM LOP_CHUYEN_NGANH WHERE Ma_lop_CN = :lop LIMIT 1");
    $stCv->execute(['lop' => $maLopCN]);
    $maCB = (string)($stCv->fetchColumn() ?: '');

    $tuanStr = getDefaultShcvhtWeeks($maHK);
    $rooms = $pdo->query("
        SELECT Ma_phong
        FROM PHONG_HOC
        WHERE Loai_phong = 'Ly_thuyet' AND Trang_thai_phong = 'Dang_su_dung'
        ORDER BY CASE WHEN Ma_phong LIKE '%/DI' THEN 0 WHEN Ma_phong LIKE '%/C1' THEN 1 WHEN Ma_phong LIKE '%/C2' THEN 2 ELSE 3 END, Ma_phong ASC
    ")->fetchAll(PDO::FETCH_COLUMN);

    if (empty($rooms)) {
        return null;
    }

    $days = [2, 3, 4, 5, 6];
    $dayOffset = abs(crc32($maLopCN . '|' . $maNH . '|' . $maHK)) % count($days);
    $rotDays = array_merge(array_slice($days, $dayOffset), array_slice($days, 0, $dayOffset));

    $roomOffset = abs(crc32($maLopCN . '|room|' . $maHK)) % count($rooms);
    $rotRooms = array_merge(array_slice($rooms, $roomOffset), array_slice($rooms, 0, $roomOffset));

    // Ưu tiên: (1) Tiết 9 không trùng phòng + CVHT + SV; (2) Tiết 10 không trùng phòng + CVHT + SV; (3) Tiết 9/10 không trùng phòng + CVHT
    $passes = [
        ['tiets' => [9, 10], 'strict_student' => true],
        ['tiets' => [10, 9], 'strict_student' => false],
    ];

    $picked = null;
    foreach ($passes as $pass) {
        foreach ($pass['tiets'] as $tiet) {
            foreach ($rotDays as $thu) {
                foreach ($rotRooms as $mp) {
                    $chk = checkShcvhtConflicts($pdo, $maLopCN, $maNH, $maHK, $thu, $tiet, (string)$mp, $tuanStr, $maCB);
                    if ($chk['room_conflict'] !== null || $chk['advisor_conflict'] !== null) {
                        continue;
                    }
                    if ($pass['strict_student'] && $chk['student_conflict'] !== null) {
                        continue;
                    }
                    $picked = ['thu' => $thu, 'tiet' => $tiet, 'phong' => (string)$mp];
                    break 4;
                }
            }
        }
    }

    if ($picked === null) {
        return null;
    }

    $noteVal = $ghiChu ?? 'Sinh hoạt cố vấn học tập định kỳ theo lịch Phòng Đào tạo';
    $pdo->prepare("
        INSERT IGNORE INTO LICH_SHCVHT (Ma_lop_CN, Ma_nam_hoc, Ma_HK, Thu, Tiet_bat_dau, So_tiet, Ma_phong, Tuan_sinh_hoat, Ghi_chu)
        VALUES (:lop, :nh, :hk, :thu, :tiet, 1, :mp, :tuan, :gc)
    ")->execute([
        'lop'  => $maLopCN,
        'nh'   => $maNH,
        'hk'   => $maHK,
        'thu'  => $picked['thu'],
        'tiet' => $picked['tiet'],
        'mp'   => $picked['phong'],
        'tuan' => $tuanStr,
        'gc'   => $noteVal,
    ]);

    return [
        'Ma_lop_CN'      => $maLopCN,
        'Thu'            => $picked['thu'],
        'Tiet_bat_dau'   => $picked['tiet'],
        'Ma_phong'       => $picked['phong'],
        'Tuan_sinh_hoat' => $tuanStr,
    ];
}
