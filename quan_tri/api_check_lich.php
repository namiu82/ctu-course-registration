<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/lich_helpers.php';

// Bảo vệ endpoint bằng phân quyền Quản trị Đào tạo
requireRole(['QUAN_TRI_DAO_TAO']);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

// Nhận payload JSON (POST) hoặc form/GET
$raw = file_get_contents('php://input');
$payload = [];
if (is_string($raw) && trim($raw) !== '') {
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $payload = $decoded;
    }
}
if (empty($payload)) {
    $payload = $_POST ?: $_GET;
}

$maNH         = trim((string)($payload['ma_nam_hoc'] ?? ''));
$maHK         = trim((string)($payload['ma_hk'] ?? ''));
$maMon        = trim((string)($payload['ma_mon'] ?? ''));
$tuanHoc      = trim((string)($payload['tuan_hoc'] ?? ''));
$excludeMaLop = trim((string)($payload['exclude_ma_lop'] ?? ''));
$khongXepTKB  = !empty($payload['khong_xep_tkb']);
$sessionsIn   = is_array($payload['sessions'] ?? null) ? $payload['sessions'] : [];

if ($maNH === '' || $maHK === '' || $maMon === '') {
    http_response_code(400);
    echo json_encode([
        'ok'      => false,
        'message' => 'Thiếu tham số năm học, học kỳ hoặc mã học phần.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($tuanHoc === '') {
    $tuanHoc = getSemesterWeekMeta($maHK)['study_weeks'];
}

$stMon = $pdo->prepare("
    SELECT m.Ma_mon, m.Ten_mon, m.So_tin_chi, m.So_tiet_LT, m.So_tiet_TH, m.Khoi_kien_thuc, m.Ma_DV_quan_ly, dv.Ten_DV
    FROM MON_HOC m
    LEFT JOIN DON_VI dv ON m.Ma_DV_quan_ly = dv.Ma_DV
    WHERE m.Ma_mon = :mm
    LIMIT 1
");
$stMon->execute(['mm' => $maMon]);
$mon = $stMon->fetch();
if (!$mon) {
    http_response_code(404);
    echo json_encode([
        'ok'      => false,
        'message' => 'Không tìm thấy học phần yêu cầu.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Chuẩn hóa danh sách buổi học gửi lên
$sessions = [];
foreach ($sessionsIn as $s) {
    if (!is_array($s)) {
        continue;
    }
    $sessions[] = [
        'thu'          => (int)($s['thu'] ?? 2),
        'tiet_bat_dau' => (int)($s['tiet_bat_dau'] ?? 1),
        'so_tiet'      => (int)($s['so_tiet'] ?? 2),
        'kind'         => (string)($s['kind'] ?? 'ANY'),
    ];
}

// Kiểm tra xung đột nội bộ giữa các buổi của cùng lớp đang soạn
$internalConflicts = [];
if (!$khongXepTKB) {
    $cntS = count($sessions);
    for ($i = 0; $i < $cntS; $i++) {
        $sErr = validateSessionSlot($sessions[$i]['tiet_bat_dau'], $sessions[$i]['so_tiet']);
        if ($sErr !== null) {
            $internalConflicts[] = 'Buổi ' . ($i + 1) . ': ' . $sErr;
        }
        for ($j = $i + 1; $j < $cntS; $j++) {
            if (
                $sessions[$i]['thu'] === $sessions[$j]['thu']
                && periodsOverlap(
                    $sessions[$i]['tiet_bat_dau'],
                    $sessions[$i]['so_tiet'],
                    $sessions[$j]['tiet_bat_dau'],
                    $sessions[$j]['so_tiet']
                )
            ) {
                $internalConflicts[] = sprintf(
                    'Buổi %d và buổi %d đang trùng giờ (%s).',
                    $i + 1,
                    $j + 1,
                    formatThuLabel($sessions[$i]['thu'])
                );
            }
        }
    }
}

// Nạp toàn bộ lịch học đang hoạt động trong kỳ (1 truy vấn duy nhất để kiểm tra cực nhanh)
$sqlBusy = "
    SELECT l.Ma_lop, l.Ma_mon, l.Tuan_hoc, l.Khong_xep_TKB,
           gd.Ma_CB,
           lh.Thu, lh.Tiet_bat_dau, lh.So_tiet, lh.Ma_phong
    FROM LOP_HOC_PHAN l
    LEFT JOIN GIANG_DAY gd ON l.Ma_lop = gd.Ma_lop
    JOIN LICH_HOC lh ON l.Ma_lop = lh.Ma_lop
    WHERE l.Ma_nam_hoc = :nh
      AND l.Ma_HK = :hk
      AND l.Trang_thai_lop <> 'Da_huy'
";
$paramsBusy = ['nh' => $maNH, 'hk' => $maHK];
if ($excludeMaLop !== '') {
    $sqlBusy .= " AND l.Ma_lop <> :ex";
    $paramsBusy['ex'] = $excludeMaLop;
}
$stBusy = $pdo->prepare($sqlBusy);
$stBusy->execute($paramsBusy);
$busyRows = $stBusy->fetchAll();

// Nạp tải lớp TKB hiện tại của giảng viên trong kỳ
$loadMap = getLecturerTkbLoadMap($pdo, $maNH, $maHK, $excludeMaLop !== '' ? $excludeMaLop : null);

// Lấy danh sách giảng viên đúng đơn vị quản lý của học phần
$maDV = (string)($mon['Ma_DV_quan_ly'] ?? '');
$sqlGV = "
    SELECT cb.Ma_CB, cb.Ho_ten, cb.Hoc_ham_hoc_vi, cb.Ma_DV, dv.Ten_DV
    FROM CAN_BO cb
    JOIN PHAN_QUYEN pq ON cb.Ma_CB = pq.Ten_dang_nhap
    JOIN DON_VI dv ON cb.Ma_DV = dv.Ma_DV
    WHERE pq.Ma_vai_tro = 'GIANG_VIEN'
";
$paramsGV = [];
if ($maDV !== '') {
    $sqlGV .= " AND cb.Ma_DV = :dv";
    $paramsGV['dv'] = $maDV;
}
$sqlGV .= " ORDER BY cb.Ho_ten ASC";
$stGV = $pdo->prepare($sqlGV);
$stGV->execute($paramsGV);
$gvRows = $stGV->fetchAll();

// Gom lịch bận theo từng giảng viên & theo từng phòng
$busyByGV = [];
$busyByRoom = [];
foreach ($busyRows as $br) {
    if (!empty($br['Ma_CB'])) {
        $busyByGV[(string)$br['Ma_CB']][] = $br;
    }
    if (!empty($br['Ma_phong'])) {
        $busyByRoom[(string)$br['Ma_phong']][] = $br;
    }
}

$lecturersOut = [];
foreach ($gvRows as $g) {
    $maCB = (string)$g['Ma_CB'];
    $curLoad = $loadMap[$maCB] ?? 0;
    $atLimit = (!$khongXepTKB && $curLoad >= CTU_MAX_TKB_CLASSES_PER_LECTURER);

    $conflictText = null;
    if (!$khongXepTKB && !empty($busyByGV[$maCB])) {
        foreach ($sessions as $s) {
            foreach ($busyByGV[$maCB] as $br) {
                if (
                    (int)$br['Thu'] === $s['thu']
                    && periodsOverlap($s['tiet_bat_dau'], $s['so_tiet'], (int)$br['Tiet_bat_dau'], (int)$br['So_tiet'])
                    && weeksOverlap($tuanHoc, $br['Tuan_hoc'])
                ) {
                    $conflictText = sprintf(
                        'Bận dạy %s (%s)',
                        $br['Ma_lop'],
                        formatShortSlotConflict((int)$br['Thu'], (int)$br['Tiet_bat_dau'], (int)$br['So_tiet'])
                    );
                    break 2;
                }
            }
        }
    }

    $fullName = trim(($g['Hoc_ham_hoc_vi'] ? $g['Hoc_ham_hoc_vi'] . ' ' : '') . $g['Ho_ten']);
    $loadTag = sprintf('(%d/%d lớp)', $curLoad, CTU_MAX_TKB_CLASSES_PER_LECTURER);
    $disabled = ($atLimit || $conflictText !== null);

    $display = "{$maCB} - {$fullName} {$loadTag}";
    if ($conflictText !== null) {
        $display .= " — {$conflictText}";
    } elseif ($atLimit) {
        $display .= ' — Đã đủ định mức tối đa';
    }

    $lecturersOut[] = [
        'ma_cb'        => $maCB,
        'label'        => $fullName,
        'ma_dv'        => $g['Ma_DV'],
        'ten_dv'       => $g['Ten_DV'],
        'current_load' => $curLoad,
        'max_load'     => CTU_MAX_TKB_CLASSES_PER_LECTURER,
        'at_limit'     => $atLimit,
        'conflict'     => $conflictText,
        'disabled'     => $disabled,
        'display_text' => $display,
    ];
}

// Sắp xếp giảng viên khả dụng lên trước, ưu tiên người có số lớp ít nhất
usort($lecturersOut, function (array $a, array $b): int {
    if ($a['disabled'] !== $b['disabled']) {
        return $a['disabled'] <=> $b['disabled'];
    }
    if ($a['current_load'] !== $b['current_load']) {
        return $a['current_load'] <=> $b['current_load'];
    }
    return strcmp($a['ma_cb'], $b['ma_cb']);
});

// Tính trạng thái phòng học cho từng buổi học trong modal
$allRooms = $pdo->query("SELECT Ma_phong, Ten_phong, Suc_chua, Loai_phong FROM PHONG_HOC WHERE Trang_thai_phong = 'Dang_su_dung' ORDER BY Loai_phong ASC, Ma_phong ASC")->fetchAll();
$sessionsRoomsOut = [];

if (!$khongXepTKB) {
    foreach ($sessions as $s) {
        $allowedRooms = filterRoomsForCourseSession(
            (string)$mon['Ma_mon'],
            (string)$mon['Khoi_kien_thuc'],
            (int)$mon['So_tiet_TH'],
            $s['kind'],
            $allRooms
        );

        $roomOpts = [];
        foreach ($allowedRooms as $rm) {
            $mp = (string)$rm['Ma_phong'];
            $conflictText = null;
            if (!empty($busyByRoom[$mp])) {
                foreach ($busyByRoom[$mp] as $br) {
                    if (
                        (int)$br['Thu'] === $s['thu']
                        && periodsOverlap($s['tiet_bat_dau'], $s['so_tiet'], (int)$br['Tiet_bat_dau'], (int)$br['So_tiet'])
                        && weeksOverlap($tuanHoc, $br['Tuan_hoc'])
                    ) {
                        $conflictText = sprintf(
                            'Đã xếp %s (%s)',
                            $br['Ma_lop'],
                            formatShortSlotConflict((int)$br['Thu'], (int)$br['Tiet_bat_dau'], (int)$br['So_tiet'])
                        );
                        break;
                    }
                }
            }

            $typeShort = match ((string)$rm['Loai_phong']) {
                'Thuc_hanh'     => 'TH tin học',
                'San_bai_GDTC'  => 'Sân/Nhà TĐ GDTC',
                'Khu_GDQP'      => 'GDQP Hòa An',
                'Hoi_truong_Ao' => 'HT / Trực tuyến',
                default         => 'Lý thuyết',
            };
            $display = $conflictText !== null
                ? "{$mp} — {$conflictText}"
                : "{$mp} ({$typeShort}, {$rm['Suc_chua']} chỗ)";

            $roomOpts[] = [
                'ma_phong'     => $mp,
                'loai_phong'   => $rm['Loai_phong'],
                'suc_chua'     => (int)$rm['Suc_chua'],
                'conflict'     => $conflictText,
                'disabled'     => ($conflictText !== null),
                'display_text' => $display,
            ];
        }
        $sessionsRoomsOut[] = $roomOpts;
    }
}

echo json_encode([
    'ok'                 => true,
    'max_classes'        => CTU_MAX_TKB_CLASSES_PER_LECTURER,
    'course'             => [
        'ma_mon'         => $mon['Ma_mon'],
        'ten_mon'        => $mon['Ten_mon'],
        'ma_dv'          => $mon['Ma_DV_quan_ly'] ?? '',
        'ten_dv'         => $mon['Ten_DV'] ?? 'Khối Đại cương',
        'so_tin_chi'     => (int)$mon['So_tin_chi'],
        'so_tiet_lt'     => (int)$mon['So_tiet_LT'],
        'so_tiet_th'     => (int)$mon['So_tiet_TH'],
        'khoi_kien_thuc' => $mon['Khoi_kien_thuc'],
    ],
    'lecturers'          => $lecturersOut,
    'sessions_rooms'     => $sessionsRoomsOut,
    'internal_conflicts' => $internalConflicts,
], JSON_UNESCAPED_UNICODE);
