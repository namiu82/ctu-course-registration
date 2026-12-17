<?php
declare(strict_types=1);

/**
 * Các hàm dùng chung cho kiểm tra trùng lịch, phân loại phòng/đơn vị,
 * giới hạn tải giảng dạy (tối đa 5 lớp TKB/kỳ) và gợi ý đa buổi học trong tuần.
 */

const CTU_MAX_TKB_CLASSES_PER_LECTURER = 5;
const CTU_MENTORING_MAX_STUDENTS_PER_GROUP = 5;
const CTU_GENERAL_ED_DVS = ['K_GDTC', 'TT_GDQP', 'K_DAICUONG'];

/**
 * Nhận diện nhóm học phần hướng dẫn cá nhân không xếp TKB (Niên luận cơ sở, Niên luận ngành, Luận văn / Tiểu luận tốt nghiệp).
 */
function isMentoringCourse(string $maMon, string $tenMon, int $khongXepTKB): bool
{
    if ($khongXepTKB === 1) {
        return true;
    }
    return (bool)preg_match('/(niên\s*luận|luận\s*văn|tiểu\s*luận)/iu', $tenMon);
}

/**
 * Tính sĩ số tối đa gợi ý cho mỗi nhóm hướng dẫn cá nhân (trần tối đa 5 SV/GV):
 * max_sv = min(5, max(1, ceil(nhu_cau_sv / so_gv_don_vi))).
 */
function computeMentoringGroupMaxSv(int $nhuCauSV, int $soGvDonVi): int
{
    $soGv = max(1, $soGvDonVi);
    $nc   = max(1, $nhuCauSV);
    return min(CTU_MENTORING_MAX_STUDENTS_PER_GROUP, max(1, (int)ceil($nc / $soGv)));
}

/**
 * Kiểm tra giao nhau giữa 2 chuỗi tuần học chuẩn QĐ 3266 (1..15 ở HK1/HK3, 1..17 ở HK2).
 */
function weeksOverlap(?string $w1, ?string $w2): bool
{
    $a1 = array_filter(array_map('intval', explode(',', (string)$w1)));
    $a2 = array_filter(array_map('intval', explode(',', (string)$w2)));
    if (empty($a1) || empty($a2)) {
        return true;
    }
    return count(array_intersect($a1, $a2)) > 0;
}

/**
 * Kiểm tra giao nhau giữa 2 khoảng tiết học.
 */
function periodsOverlap(int $s1, int $len1, int $s2, int $len2): bool
{
    $e1 = $s1 + $len1 - 1;
    $e2 = $s2 + $len2 - 1;
    return max($s1, $s2) <= min($e1, $e2);
}

/**
 * Kiểm tra khung ca học hợp lệ chuẩn CTU:
 * - Buổi sáng: Tiết 1–5
 * - Buổi chiều: Tiết 6–9
 * - Buổi tối: Tiết 10–12
 * Tuyệt đối KHÔNG xếp vắt ngang tiết 5->6 hoặc 9->10.
 */
function validateSessionSlot(int $tietBD, int $soTiet): ?string
{
    if ($soTiet < 1 || $soTiet > 5 || $tietBD < 1 || $tietBD > 12) {
        return 'Tiết bắt đầu hoặc số tiết học không hợp lệ.';
    }
    $tietKT = $tietBD + $soTiet - 1;
    $inMorning   = ($tietBD >= 1 && $tietKT <= 5);
    $inAfternoon = ($tietBD >= 6 && $tietKT <= 9);
    $inEvening   = ($tietBD >= 10 && $tietKT <= 12);
    if (!$inMorning && !$inAfternoon && !$inEvening) {
        return sprintf(
            'Ca học Tiết %d–%d (%d tiết) bị vắt ngang buổi học. Buổi sáng chỉ xếp trong Tiết 1–5, buổi chiều chỉ xếp trong Tiết 6–9 (buổi tối Tiết 10–12); không xếp vắt từ tiết 5 sang tiết 6 hoặc từ tiết 9 sang tiết 10.',
            $tietBD,
            $tietKT,
            $soTiet
        );
    }
    return null;
}

/**
 * Phân loại nhóm phòng/sân của học phần theo quy chuẩn Khu II & Khu Hòa An ĐHCT.
 * Trả về: 'GDTC' | 'GDQP_ONLINE' | 'GDQP_CAMP' | 'DAI_CUONG' | 'CNTT'
 */
function classifyCourseRoomCategory(string $maMon, string $khoiKT): string
{
    if (str_starts_with($maMon, 'TC')) {
        return 'GDTC';
    }
    if (in_array($maMon, ['QP010E', 'QP011E'], true)) {
        return 'GDQP_ONLINE';
    }
    if (str_starts_with($maMon, 'QP')) {
        return 'GDQP_CAMP';
    }
    if ($khoiKT === 'DAI_CUONG') {
        return 'DAI_CUONG';
    }
    return 'CNTT';
}

/**
 * Kiểm tra phòng học có phù hợp loại hình với học phần hay không (theo 5 loại phòng chuẩn ĐHCT).
 */
function isRoomAllowedForCourse(PDO $pdo, string $maMon, string $khoiKT, string $maPhong): ?string
{
    $st = $pdo->prepare("SELECT Ma_phong, Loai_phong, Trang_thai_phong FROM PHONG_HOC WHERE Ma_phong = :mp LIMIT 1");
    $st->execute(['mp' => $maPhong]);
    $rm = $st->fetch();
    if (!$rm) {
        return "Không tìm thấy phòng học [{$maPhong}] trong danh mục cơ sở vật chất.";
    }
    if (($rm['Trang_thai_phong'] ?? 'Dang_su_dung') === 'Tam_ngung') {
        return "Phòng học [{$maPhong}] hiện đang tạm ngưng sử dụng, vui lòng chọn phòng khác.";
    }

    $loai = (string)$rm['Loai_phong'];
    $mp   = strtoupper((string)$rm['Ma_phong']);
    $cat  = classifyCourseRoomCategory($maMon, $khoiKT);

    if ($cat === 'GDTC' && $loai !== 'San_bai_GDTC') {
        return "Học phần Giáo dục Thể chất ({$maMon}) phải xếp tại Sân bãi / Nhà thi đấu thuộc Khoa GDTC.";
    }
    if ($cat === 'GDQP_ONLINE' && $loai !== 'Hoi_truong_Ao') {
        return "Học phần lý thuyết GDQP ({$maMon}) phải xếp tại Phòng học trực tuyến (TTQP01, TTQP02...).";
    }
    if ($cat === 'GDQP_CAMP' && $loai !== 'Khu_GDQP') {
        return "Học phần thực hành GDQP tập trung ({$maMon}) phải xếp tại Khu học tập GDQP Hòa An (TTGDQP).";
    }
    if ($cat === 'DAI_CUONG' && !in_array($loai, ['Ly_thuyet', 'Hoi_truong_Ao'], true)) {
        return "Học phần khối Đại cương ({$maMon}) phải xếp tại phòng lý thuyết hoặc hội trường (C1, C2, B1, D1, MT...).";
    }
    if ($cat === 'DAI_CUONG' && str_starts_with($mp, 'TTQP')) {
        return "Phòng trực tuyến {$mp} dành riêng cho học phần GDQP lý thuyết.";
    }
    if ($cat === 'CNTT') {
        if (!in_array($loai, ['Ly_thuyet', 'Thuc_hanh', 'Hoi_truong_Ao'], true) || str_starts_with($mp, 'TTQP')) {
            return "Học phần chuyên ngành CNTT ({$maMon}) phải xếp tại giảng đường lý thuyết, hội trường hoặc phòng thực hành tin học (THxxDI).";
        }
    }
    return null;
}

/**
 * Trả về danh sách phòng hợp lệ (và sắp xếp ưu tiên theo loại buổi 'LT' hay 'TH') theo 5 loại phòng chuẩn ĐHCT.
 *
 * @param array<int, array<string, mixed>> $allRooms Danh sách dòng từ PHONG_HOC
 * @return array<int, array<string, mixed>>
 */
function filterRoomsForCourseSession(string $maMon, string $khoiKT, int $soTietTH, string $sessionKind, array $allRooms): array
{
    $cat = classifyCourseRoomCategory($maMon, $khoiKT);

    if ($cat === 'GDTC') {
        $courts = array_values(array_filter($allRooms, fn($r) => (string)$r['Loai_phong'] === 'San_bai_GDTC'));
        if (in_array($maMon, ['TC003', 'TC004'], true)) {
            usort($courts, fn($a, $b) => (int)str_starts_with((string)$b['Ma_phong'], 'SAN_CL') <=> (int)str_starts_with((string)$a['Ma_phong'], 'SAN_CL'));
        } else {
            usort($courts, fn($a, $b) => (int)(str_starts_with((string)$b['Ma_phong'], 'SAN_BONG') || str_starts_with((string)$b['Ma_phong'], 'NTD'))
                <=> (int)(str_starts_with((string)$a['Ma_phong'], 'SAN_BONG') || str_starts_with((string)$a['Ma_phong'], 'NTD')));
        }
        return $courts;
    }

    if ($cat === 'GDQP_ONLINE') {
        $ttqp = array_values(array_filter(
            $allRooms,
            fn($r) => (string)$r['Loai_phong'] === 'Hoi_truong_Ao' && str_starts_with(strtoupper((string)$r['Ma_phong']), 'TTQP')
        ));
        return !empty($ttqp)
            ? $ttqp
            : array_values(array_filter($allRooms, fn($r) => (string)$r['Loai_phong'] === 'Hoi_truong_Ao'));
    }

    if ($cat === 'GDQP_CAMP') {
        return array_values(array_filter($allRooms, fn($r) => (string)$r['Loai_phong'] === 'Khu_GDQP'));
    }

    if ($cat === 'DAI_CUONG') {
        $theory = array_values(array_filter($allRooms, fn($r) => (string)$r['Loai_phong'] === 'Ly_thuyet'));
        // Ưu tiên giảng đường C1, C2, B1, D1, MT, MTN trước
        usort($theory, function ($a, $b) {
            $pri = fn($mp) => preg_match('#/(C1|C2|B1|D1|MT|MTN)$#', (string)$mp) ? 0 : 1;
            $c = $pri($a['Ma_phong']) <=> $pri($b['Ma_phong']);
            return $c !== 0 ? $c : strcmp((string)$a['Ma_phong'], (string)$b['Ma_phong']);
        });
        return $theory;
    }

    // Chuyên ngành CNTT:
    // - Buổi Thực hành ('TH'): phòng thực hành tin học (TH01DI..TH08DI)
    // - Buổi Lý thuyết ('LT'): giảng đường lý thuyết + Hội trường 101/DI (ưu tiên khu DI, ATL, C1, C2, B1, D1)
    $labs = array_values(array_filter($allRooms, fn($r) => (string)$r['Loai_phong'] === 'Thuc_hanh'));
    $diHalls = array_values(array_filter($allRooms, function ($r) {
        $mp = strtoupper((string)$r['Ma_phong']);
        return !str_starts_with($mp, 'TTQP')
            && in_array((string)$r['Loai_phong'], ['Ly_thuyet', 'Hoi_truong_Ao'], true)
            && (str_ends_with($mp, '/DI') || str_ends_with($mp, '/ATL'));
    }));
    $otherHalls = array_values(array_filter($allRooms, function ($r) {
        $mp = strtoupper((string)$r['Ma_phong']);
        return (string)$r['Loai_phong'] === 'Ly_thuyet'
            && !str_ends_with($mp, '/DI')
            && !str_ends_with($mp, '/ATL');
    }));
    $allTheoryForIT = array_merge($diHalls, $otherHalls);

    if ($sessionKind === 'TH') {
        return !empty($labs) ? $labs : $allTheoryForIT;
    }
    if ($sessionKind === 'LT') {
        return $allTheoryForIT;
    }
    return ($soTietTH > 0) ? array_merge($labs, $allTheoryForIT) : array_merge($allTheoryForIT, $labs);
}

/**
 * Gợi ý cấu trúc số buổi học trong tuần theo đặc thù CTU (nhịp 12 tuần thực học):
 * - Môn có thực hành (So_tiet_TH > 0 và So_tiet_LT > 0) hoặc So_tin_chi >= 4 (không thuộc TC/QP):
 *   2 buổi/tuần tách ngày (Buổi 1 Lý thuyết ở giảng đường + Buổi 2 Thực hành ở phòng thực hành tin học THxxDI).
 * - Môn 1–2 TC, GDTC, GDQP, hoặc 3 TC thuần lý thuyết:
 *   1 buổi/tuần (2–4 tiết).
 *
 * @return array<int, array{kind: string, label: string, so_tiet: int}>
 */
function buildSuggestedSessionPlan(string $maMon, int $soTC, int $soTietLT, int $soTietTH, string $khoiKT): array
{
    $cat = classifyCourseRoomCategory($maMon, $khoiKT);
    if ($cat === 'GDTC') {
        return [['kind' => 'TH', 'label' => 'Thực hành sân bãi / Nhà thi đấu', 'so_tiet' => 2]];
    }
    if ($cat === 'GDQP_ONLINE') {
        return [['kind' => 'LT', 'label' => 'Lý thuyết trực tuyến GDQP', 'so_tiet' => 3]];
    }
    if ($cat === 'GDQP_CAMP') {
        return [['kind' => 'LT', 'label' => 'Thực hành tập trung Khu Hòa An', 'so_tiet' => 3]];
    }

    // Môn có cả Lý thuyết & Thực hành (VD CT101, CT176, CT177, CT180, CT243...)
    if ($soTietTH > 0 && $soTietLT > 0) {
        $ltPeriods = ($soTC >= 4 || $soTietLT >= 45) ? 3 : 2;
        $thPeriods = ($soTietTH >= 45) ? 3 : 2;
        return [
            ['kind' => 'LT', 'label' => 'Lý thuyết (Giảng đường)',         'so_tiet' => $ltPeriods],
            ['kind' => 'TH', 'label' => 'Thực hành tin học (Phòng máy DI)', 'so_tiet' => $thPeriods],
        ];
    }

    // Môn >= 4 tín chỉ thuần lý thuyết (VD TN002, TN012, XH023, CT172) -> tách 2 buổi (3 + 2 tiết)
    if ($soTC >= 4) {
        return [
            ['kind' => 'LT', 'label' => 'Lý thuyết buổi 1', 'so_tiet' => 3],
            ['kind' => 'LT', 'label' => 'Lý thuyết buổi 2', 'so_tiet' => 2],
        ];
    }

    // Môn 1–2 TC hoặc 3 TC thuần lý thuyết -> 1 buổi/tuần
    return [
        ['kind' => 'LT', 'label' => 'Lý thuyết', 'so_tiet' => suggestPeriodsPerWeek($soTC)],
    ];
}

/**
 * Đếm số lớp học phần có xếp TKB (Khong_xep_TKB = 0, chưa hủy) của từng giảng viên trong một học kỳ.
 *
 * @return array<string, int> Map [Ma_CB => so_lop_tkb]
 */
function getLecturerTkbLoadMap(PDO $pdo, string $maNH, string $maHK, ?string $excludeMaLop = null): array
{
    $sql = "
        SELECT gd.Ma_CB, COUNT(DISTINCT l.Ma_lop) AS cnt
        FROM LOP_HOC_PHAN l
        JOIN GIANG_DAY gd ON l.Ma_lop = gd.Ma_lop
        WHERE l.Ma_nam_hoc = :nh
          AND l.Ma_HK = :hk
          AND l.Trang_thai_lop <> 'Da_huy'
          AND l.Khong_xep_TKB = 0
    ";
    $params = ['nh' => $maNH, 'hk' => $maHK];
    if ($excludeMaLop !== null && $excludeMaLop !== '') {
        $sql .= " AND l.Ma_lop <> :ex";
        $params['ex'] = $excludeMaLop;
    }
    $sql .= " GROUP BY gd.Ma_CB";

    $st = $pdo->prepare($sql);
    $st->execute($params);
    $map = [];
    foreach ($st->fetchAll() as $row) {
        $map[(string)$row['Ma_CB']] = (int)$row['cnt'];
    }
    return $map;
}

/**
 * Chuỗi mô tả ngắn gọn 1 xung đột lịch học (VD: "T2, tiết 1–4").
 */
function formatShortSlotConflict(int $thu, int $tietBD, int $soTiet): string
{
    $tietKT = $tietBD + $soTiet - 1;
    $thuShort = ($thu === 8) ? 'CN' : ('T' . $thu);
    return $soTiet === 1
        ? sprintf('%s, tiết %d', $thuShort, $tietBD)
        : sprintf('%s, tiết %d–%d', $thuShort, $tietBD, $tietKT);
}

/**
 * Kiểm tra danh sách nhiều buổi học (sessions) của một lớp:
 * 1. Hợp lệ ca học (không vắt 5->6, 9->10) & không tự trùng giữa các buổi trong cùng lớp.
 * 2. Không trùng lịch dạy giảng viên, không vượt quá 5 lớp TKB/kỳ của giảng viên.
 * 3. Không trùng phòng học cùng Thứ / Tiết / Tuần học và phòng đúng loại hình học phần.
 *
 * @param array<int, array{thu: int, tiet_bat_dau: int, so_tiet: int, ma_phong: string}> $sessions
 */
function validateFullClassSchedule(
    PDO $pdo,
    string $maNH,
    string $maHK,
    string $maMon,
    string $maCB,
    bool $khongXepTKB,
    array $sessions,
    string $tuanHoc,
    ?string $excludeMaLop = null
): ?string {
    // 1. Kiểm tra học phần & giảng viên đúng đơn vị quản lý
    $stMon = $pdo->prepare("
        SELECT m.Ma_mon, m.Ten_mon, m.Khoi_kien_thuc, m.Ma_DV_quan_ly, m.Trang_thai_mon, dv.Ten_DV
        FROM MON_HOC m
        LEFT JOIN DON_VI dv ON m.Ma_DV_quan_ly = dv.Ma_DV
        WHERE m.Ma_mon = :mm
        LIMIT 1
    ");
    $stMon->execute(['mm' => $maMon]);
    $mon = $stMon->fetch();
    if (!$mon) {
        return "Không tìm thấy học phần [{$maMon}].";
    }
    if ($excludeMaLop === null && ($mon['Trang_thai_mon'] ?? 'Dang_giang_day') === 'Ngung_giang_day') {
        return "Học phần [{$maMon}] hiện đang ở trạng thái Ngưng giảng dạy, không thể mở lớp mới.";
    }

    $stCB = $pdo->prepare("
        SELECT cb.Ma_CB, cb.Ho_ten, cb.Hoc_ham_hoc_vi, cb.Ma_DV, dv.Ten_DV
        FROM CAN_BO cb
        JOIN DON_VI dv ON cb.Ma_DV = dv.Ma_DV
        WHERE cb.Ma_CB = :cb
        LIMIT 1
    ");
    $stCB->execute(['cb' => $maCB]);
    $cb = $stCB->fetch();
    if (!$cb) {
        return "Không tìm thấy giảng viên [{$maCB}].";
    }

    $courseDV = $mon['Ma_DV_quan_ly'];
    if ($courseDV !== null && $courseDV !== '' && $cb['Ma_DV'] !== $courseDV) {
        $expectedDVName = $mon['Ten_DV'] ?: $courseDV;
        return sprintf(
            'Học phần %s thuộc %s — bắt buộc chọn giảng viên đúng đơn vị quản lý (không phân công giảng viên thuộc %s).',
            $maMon,
            $expectedDVName,
            $cb['Ten_DV']
        );
    }

    if ($khongXepTKB) {
        return null;
    }

    // 2. Kiểm tra định mức tối đa 5 lớp TKB / giảng viên / học kỳ
    $loadMap = getLecturerTkbLoadMap($pdo, $maNH, $maHK, $excludeMaLop);
    $curLoad = $loadMap[$maCB] ?? 0;
    if ($curLoad >= CTU_MAX_TKB_CLASSES_PER_LECTURER) {
        $gvTitle = trim(($cb['Hoc_ham_hoc_vi'] ?? '') . ' ' . $cb['Ho_ten']);
        return sprintf(
            'Giảng viên %s đã đạt giới hạn tối đa %d/%d lớp có xếp thời khóa biểu trong học kỳ này.',
            $gvTitle,
            $curLoad,
            CTU_MAX_TKB_CLASSES_PER_LECTURER
        );
    }

    if (empty($sessions)) {
        return 'Vui lòng khai báo ít nhất 1 buổi học trong tuần.';
    }

    // 3. Kiểm tra hợp lệ từng buổi, loại phòng và chống tự trùng giữa các buổi của cùng lớp
    $n = count($sessions);
    for ($i = 0; $i < $n; $i++) {
        $s = $sessions[$i];
        $thu = (int)($s['thu'] ?? 0);
        $tbd = (int)($s['tiet_bat_dau'] ?? 0);
        $st  = (int)($s['so_tiet'] ?? 0);
        $rm  = trim((string)($s['ma_phong'] ?? ''));

        if ($thu < 2 || $thu > 7 || $rm === '') {
            return 'Buổi học thứ ' . ($i + 1) . ' thiếu Thứ (2–7) hoặc Phòng học / Sân tập.';
        }
        $slotErr = validateSessionSlot($tbd, $st);
        if ($slotErr !== null) {
            return 'Buổi học thứ ' . ($i + 1) . ': ' . $slotErr;
        }
        $rmErr = isRoomAllowedForCourse($pdo, $maMon, (string)$mon['Khoi_kien_thuc'], $rm);
        if ($rmErr !== null) {
            return 'Buổi học thứ ' . ($i + 1) . ': ' . $rmErr;
        }

        for ($j = $i + 1; $j < $n; $j++) {
            $s2 = $sessions[$j];
            if ((int)$s2['thu'] === $thu && periodsOverlap($tbd, $st, (int)$s2['tiet_bat_dau'], (int)$s2['so_tiet'])) {
                return sprintf(
                    'Buổi học thứ %d và buổi học thứ %d bị trùng thời gian (%s).',
                    $i + 1,
                    $j + 1,
                    formatThuLabel($thu)
                );
            }
        }
    }

    // 4. Kiểm tra trùng lịch giảng viên & trùng phòng học với các lớp khác trong kỳ
    $sqlGV = "
        SELECT l.Ma_lop, l.Tuan_hoc, lh.Thu, lh.Tiet_bat_dau, lh.So_tiet, lh.Ma_phong
        FROM LOP_HOC_PHAN l
        JOIN GIANG_DAY gd ON l.Ma_lop = gd.Ma_lop
        JOIN LICH_HOC lh ON l.Ma_lop = lh.Ma_lop
        WHERE l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk
          AND l.Trang_thai_lop <> 'Da_huy'
          AND gd.Ma_CB = :cb
    ";
    $paramsGV = ['nh' => $maNH, 'hk' => $maHK, 'cb' => $maCB];
    if ($excludeMaLop !== null && $excludeMaLop !== '') {
        $sqlGV .= " AND l.Ma_lop <> :ex";
        $paramsGV['ex'] = $excludeMaLop;
    }
    $stGV = $pdo->prepare($sqlGV);
    $stGV->execute($paramsGV);
    $gvBusyRows = $stGV->fetchAll();

    $sqlRoom = "
        SELECT l.Ma_lop, l.Tuan_hoc, lh.Thu, lh.Tiet_bat_dau, lh.So_tiet
        FROM LOP_HOC_PHAN l
        JOIN LICH_HOC lh ON l.Ma_lop = lh.Ma_lop
        WHERE l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk
          AND l.Trang_thai_lop <> 'Da_huy'
          AND lh.Ma_phong = :phong
          AND lh.Thu = :thu
    ";
    if ($excludeMaLop !== null && $excludeMaLop !== '') {
        $sqlRoom .= " AND l.Ma_lop <> :ex";
    }
    $stRoom = $pdo->prepare($sqlRoom);

    foreach ($sessions as $idx => $s) {
        $thu = (int)$s['thu'];
        $tbd = (int)$s['tiet_bat_dau'];
        $st  = (int)$s['so_tiet'];
        $rm  = trim((string)$s['ma_phong']);

        foreach ($gvBusyRows as $row) {
            if (
                (int)$row['Thu'] === $thu
                && periodsOverlap($tbd, $st, (int)$row['Tiet_bat_dau'], (int)$row['So_tiet'])
                && weeksOverlap($tuanHoc, $row['Tuan_hoc'])
            ) {
                $gvTitle = trim(($cb['Hoc_ham_hoc_vi'] ?? '') . ' ' . $cb['Ho_ten']);
                return sprintf(
                    'Buổi %d trùng lịch dạy của %s với lớp %s (%s, phòng %s).',
                    $idx + 1,
                    $gvTitle,
                    $row['Ma_lop'],
                    formatShortSlotConflict($thu, (int)$row['Tiet_bat_dau'], (int)$row['So_tiet']),
                    $row['Ma_phong']
                );
            }
        }

        $pRoom = ['nh' => $maNH, 'hk' => $maHK, 'phong' => $rm, 'thu' => $thu];
        if ($excludeMaLop !== null && $excludeMaLop !== '') {
            $pRoom['ex'] = $excludeMaLop;
        }
        $stRoom->execute($pRoom);
        foreach ($stRoom->fetchAll() as $row) {
            if (
                periodsOverlap($tbd, $st, (int)$row['Tiet_bat_dau'], (int)$row['So_tiet'])
                && weeksOverlap($tuanHoc, $row['Tuan_hoc'])
            ) {
                return sprintf(
                    'Buổi %d trùng phòng %s với lớp %s (%s).',
                    $idx + 1,
                    $rm,
                    $row['Ma_lop'],
                    formatShortSlotConflict($thu, (int)$row['Tiet_bat_dau'], (int)$row['So_tiet'])
                );
            }
        }
    }

    return null;
}
