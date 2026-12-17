<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/lich_helpers.php';

$user = requireRole(['QUAN_TRI_DAO_TAO']);

$regSem       = getActiveRegistrationSemester($pdo);
$regNH        = (string)($regSem['Ma_nam_hoc'] ?? '');
$regHK        = (string)($regSem['Ma_HK'] ?? '');
$defaultNH    = $regNH !== '' ? $regNH : 'NH2627';
$defaultHK    = $regHK !== '' ? $regHK : 'HK2';
$defaultTerm  = $defaultNH . '|' . $defaultHK;
$regTermLabel = $regSem ? ($regSem['Ma_HK'] . ' · ' . $regSem['Ten_nam_hoc']) : 'chưa thiết lập';

$activeTab = (string)($_GET['tab'] ?? 'nhu_cau');
if (!in_array($activeTab, ['nhu_cau', 'da_mo'], true)) {
    $activeTab = 'nhu_cau';
}

// Tách bộ lọc hoàn toàn độc lập giữa 2 tab (vẫn chấp nhận tham số 'term'/'q' từ liên kết ngoài như trang Tổng quan)
if ($activeTab === 'nhu_cau') {
    $termParam = (string)($_REQUEST['d_term'] ?? $_REQUEST['term'] ?? $defaultTerm);
    $selDV     = (string)($_GET['d_dv'] ?? 'ALL');
    $selStatus = (string)($_GET['d_status'] ?? 'all');
    $keyword   = trim((string)($_GET['d_q'] ?? $_GET['q'] ?? ''));
} else {
    $termParam = (string)($_REQUEST['c_term'] ?? $_REQUEST['term'] ?? $defaultTerm);
    $selDV     = (string)($_GET['c_dv'] ?? 'ALL');
    $selStatus = (string)($_GET['c_status'] ?? 'all');
    $keyword   = trim((string)($_GET['c_q'] ?? $_GET['q'] ?? ''));
}

$termParts = explode('|', $termParam);
$selNH     = trim((string)($termParts[0] ?? $defaultNH));
$selHK     = trim((string)($termParts[1] ?? $defaultHK));
if ($selNH === '' || $selHK === '') {
    $selNH = $defaultNH;
    $selHK = $defaultHK;
}
$selTerm = $selNH . '|' . $selHK;

// Chỉ cho phép duyệt mở lớp ở học kỳ đang mở đợt chuẩn bị ĐKHP hiện tại
$canOpenInSelectedTerm = ($regNH !== '' && $regHK !== '' && $selNH === $regNH && $selHK === $regHK);

$weekMeta        = getSemesterWeekMeta($selHK);
$totalWeeks      = $weekMeta['total_weeks'];       // 15 tuần (HK1/HK3) hoặc 17 tuần (HK2)
$defaultWeeksArr = $weekMeta['study_weeks_array']; // 12 tuần dạy và học chuẩn QĐ 3266
$defaultWeeksStr = $weekMeta['study_weeks'];
$tetWeeks        = $weekMeta['tet_weeks'];
$examWeeks       = $weekMeta['exam_weeks'];

/**
 * Sinh mã nhóm kế tiếp (01, 02...) và mã lớp (Ma_mon + Ma_nhom, VD CT28501).
 */
function generateNextClassCode(PDO $pdo, string $maMon, string $maNH, string $maHK): array
{
    $stmt = $pdo->prepare("
        SELECT Ma_nhom
        FROM LOP_HOC_PHAN
        WHERE Ma_nam_hoc = :nh AND Ma_HK = :hk AND Ma_mon = :mon
    ");
    $stmt->execute(['nh' => $maNH, 'hk' => $maHK, 'mon' => $maMon]);
    $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $maxN = 0;
    foreach ($existing as $nhom) {
        $n = (int)$nhom;
        if ($n > $maxN) {
            $maxN = $n;
        }
    }
    $nextNhom = sprintf('%02d', $maxN + 1);
    $maLop = $maMon . $nextNhom;

    // Đảm bảo khóa chính Ma_lop không đụng kỳ khác
    $chk = $pdo->prepare("SELECT 1 FROM LOP_HOC_PHAN WHERE Ma_lop = :ml LIMIT 1");
    $chk->execute(['ml' => $maLop]);
    if ($chk->fetchColumn()) {
        $yy = substr($maNH, 2, 2);
        $hkNum = substr($maHK, 2, 1);
        $maLop = sprintf('%s%s_%s%s', $maMon, $nextNhom, $yy, $hkNum);
    }

    return ['ma_nhom' => $nextNhom, 'ma_lop' => $maLop];
}

/**
 * Phân tích mảng các buổi học gửi từ form POST (lich_thu[], lich_tiet_bd[], lich_so_tiet[], lich_phong[]).
 *
 * @return array<int, array{thu: int, tiet_bat_dau: int, so_tiet: int, ma_phong: string}>
 */
function parsePostedSessions(array $post): array
{
    $thus    = is_array($post['lich_thu'] ?? null) ? $post['lich_thu'] : [];
    $tbds    = is_array($post['lich_tiet_bd'] ?? null) ? $post['lich_tiet_bd'] : [];
    $soTiets = is_array($post['lich_so_tiet'] ?? null) ? $post['lich_so_tiet'] : [];
    $phongs  = is_array($post['lich_phong'] ?? null) ? $post['lich_phong'] : [];

    $count = max(count($thus), count($tbds), count($soTiets), count($phongs));
    $sessions = [];
    for ($i = 0; $i < $count; $i++) {
        $thu = (int)($thus[$i] ?? 0);
        $tbd = (int)($tbds[$i] ?? 0);
        $st  = (int)($soTiets[$i] ?? 0);
        $rm  = trim((string)($phongs[$i] ?? ''));
        if ($thu === 0 && $tbd === 0 && $st === 0 && $rm === '') {
            continue;
        }
        $sessions[] = [
            'thu'          => $thu,
            'tiet_bat_dau' => $tbd,
            'so_tiet'      => $st,
            'ma_phong'     => $rm,
        ];
    }
    return $sessions;
}

/**
 * Kiểm tra xung đột in-memory nhanh cho thuật toán Mở lớp tự động.
 */
function hasInMemoryConflict(array $busyList, int $thu, int $tbd, int $soTiet, string $tuanHoc): bool
{
    foreach ($busyList as $b) {
        if (
            (int)$b['thu'] === $thu
            && periodsOverlap($tbd, $soTiet, (int)$b['tbd'], (int)$b['st'])
            && weeksOverlap($tuanHoc, (string)$b['tuan'])
        ) {
            return true;
        }
    }
    return false;
}

// ============================================================================
// XỬ LÝ CÁC THAO TÁC POST: MỞ LỚP, MỞ LỚP TỰ ĐỘNG, SỬA LỚP, HỦY LỚP
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action      = (string)($_POST['action'] ?? '');
    $redirectTab = (string)($_POST['return_tab'] ?? $activeTab);
    if (!in_array($redirectTab, ['nhu_cau', 'da_mo'], true)) {
        $redirectTab = 'nhu_cau';
    }

    $postTermRaw = (string)($_POST['term'] ?? $selTerm);
    $ptParts = explode('|', $postTermRaw);
    $postNH  = trim((string)($ptParts[0] ?? $selNH));
    $postHK  = trim((string)($ptParts[1] ?? $selHK));
    $postTerm = $postNH . '|' . $postHK;
    $postWeekMeta = getSemesterWeekMeta($postHK);
    $postTotalWeeks = $postWeekMeta['total_weeks'];
    $postDefaultWeeksStr = $postWeekMeta['study_weeks'];
    $postCanOpen = ($regNH !== '' && $regHK !== '' && $postNH === $regNH && $postHK === $regHK);

    if ($redirectTab === 'nhu_cau') {
        $redirectUrl = appUrl('quan_tri/mo_lop.php?tab=nhu_cau'
            . '&d_term=' . urlencode($postTerm)
            . '&d_dv=' . urlencode((string)($_POST['keep_dv'] ?? 'ALL'))
            . '&d_status=' . urlencode((string)($_POST['keep_status'] ?? 'all'))
            . '&d_q=' . urlencode((string)($_POST['keep_q'] ?? '')));
    } else {
        $redirectUrl = appUrl('quan_tri/mo_lop.php?tab=da_mo'
            . '&c_term=' . urlencode($postTerm)
            . '&c_dv=' . urlencode((string)($_POST['keep_dv'] ?? 'ALL'))
            . '&c_status=' . urlencode((string)($_POST['keep_status'] ?? 'all'))
            . '&c_q=' . urlencode((string)($_POST['keep_q'] ?? '')));
    }

    if ($action === 'create_class') {
        if (!$postCanOpen) {
            setFlash('danger', "Chỉ cho phép duyệt mở lớp cho học kỳ đang mở đợt chuẩn bị đăng ký học phần ({$regTermLabel}).");
            header('Location: ' . $redirectUrl);
            exit;
        }

        $maMon       = trim((string)($_POST['ma_mon'] ?? ''));
        $maCB        = trim((string)($_POST['ma_cb'] ?? ''));
        $siSoMin     = max(1, (int)($_POST['si_so_toi_thieu'] ?? 15));
        $siSoMax     = (int)($_POST['si_so_toi_da'] ?? 40);
        $khongXepTKB = isset($_POST['khong_xep_tkb']) ? 1 : 0;

        $stMonMeta = $pdo->prepare("SELECT Ten_mon, Khong_xep_TKB FROM MON_HOC WHERE Ma_mon = :mm LIMIT 1");
        $stMonMeta->execute(['mm' => $maMon]);
        $monMeta = $stMonMeta->fetch();
        $isMentoring = $monMeta
            ? isMentoringCourse($maMon, (string)$monMeta['Ten_mon'], (int)$monMeta['Khong_xep_TKB'])
            : ($khongXepTKB === 1);
        if ($isMentoring && $monMeta && (int)$monMeta['Khong_xep_TKB'] === 1) {
            $khongXepTKB = 1;
        }
        $sessions    = $khongXepTKB ? [] : parsePostedSessions($_POST);

        $weeksRaw    = $_POST['tuan_hoc'] ?? [];
        $weeksClean  = array_values(array_unique(array_filter(
            array_map('intval', is_array($weeksRaw) ? $weeksRaw : []),
            fn($w) => $w >= 1 && $w <= $postTotalWeeks
        )));
        sort($weeksClean);
        $tuanHocStr  = empty($weeksClean) ? $postDefaultWeeksStr : implode(',', $weeksClean);

        if ($maMon === '' || $maCB === '') {
            setFlash('danger', 'Vui lòng chọn đầy đủ học phần và giảng viên phụ trách.');
        } elseif ($siSoMax < $siSoMin) {
            setFlash('danger', 'Sĩ số tối đa phải lớn hơn hoặc bằng sĩ số tối thiểu.');
        } elseif ($isMentoring && $siSoMax > CTU_MENTORING_MAX_STUDENTS_PER_GROUP) {
            setFlash('danger', 'Học phần hướng dẫn cá nhân không xếp TKB (Niên luận / Luận văn) chỉ cho phép sĩ số tối đa từ 1 đến ' . CTU_MENTORING_MAX_STUDENTS_PER_GROUP . ' sinh viên/nhóm.');
        } elseif (($err = validateFullClassSchedule(
            $pdo, $postNH, $postHK, $maMon, $maCB, (bool)$khongXepTKB, $sessions, $tuanHocStr
        )) !== null) {
            setFlash('danger', 'Không thể mở lớp: ' . $err);
        } else {
            try {
                $pdo->beginTransaction();
                $gen = generateNextClassCode($pdo, $maMon, $postNH, $postHK);

                $stIns = $pdo->prepare("
                    INSERT INTO LOP_HOC_PHAN
                        (Ma_lop, Ma_nhom, Ma_mon, Ma_nam_hoc, Ma_HK, Si_so_toi_thieu, Si_so_toi_da, Si_so_hien_tai, Khong_xep_TKB, Tuan_hoc, Trang_thai_lop, Nguoi_tao, Ngay_tao)
                    VALUES
                        (:ma_lop, :ma_nhom, :ma_mon, :nh, :hk, :smin, :smax, 0, :ktkb, :tuan, 'Dang_mo', :nguoi_tao, NOW())
                ");
                $stIns->execute([
                    'ma_lop'    => $gen['ma_lop'],
                    'ma_nhom'   => $gen['ma_nhom'],
                    'ma_mon'    => $maMon,
                    'nh'        => $postNH,
                    'hk'        => $postHK,
                    'smin'      => $siSoMin,
                    'smax'      => $siSoMax,
                    'ktkb'      => $khongXepTKB,
                    'tuan'      => $khongXepTKB ? $postDefaultWeeksStr : $tuanHocStr,
                    'nguoi_tao' => $user['username'],
                ]);

                $pdo->prepare("INSERT INTO GIANG_DAY (Ma_lop, Ma_CB) VALUES (:ml, :cb)")
                    ->execute(['ml' => $gen['ma_lop'], 'cb' => $maCB]);

                if (!$khongXepTKB) {
                    $stLH = $pdo->prepare("
                        INSERT INTO LICH_HOC (Ma_lop, Thu, Tiet_bat_dau, So_tiet, Ma_phong)
                        VALUES (:ml, :thu, :tbd, :st, :phong)
                    ");
                    foreach ($sessions as $s) {
                        $stLH->execute([
                            'ml'    => $gen['ma_lop'],
                            'thu'   => $s['thu'],
                            'tbd'   => $s['tiet_bat_dau'],
                            'st'    => $s['so_tiet'],
                            'phong' => $s['ma_phong'],
                        ]);
                    }
                }

                $pdo->commit();
                $buoiNote = $khongXepTKB ? 'không xếp thời khóa biểu' : (count($sessions) . ' buổi/tuần');
                setFlash('success', "Đã mở thành công lớp học phần [{$gen['ma_lop']}] (Nhóm {$gen['ma_nhom']}, {$buoiNote}) cho môn {$maMon}.");
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                setFlash('danger', 'Lỗi cơ sở dữ liệu khi mở lớp: ' . $e->getMessage());
            }
        }
        header('Location: ' . $redirectUrl);
        exit;
    }

    if ($action === 'auto_open_classes') {
        if (!$postCanOpen) {
            setFlash('danger', "Chỉ cho phép mở lớp tự động cho học kỳ đang mở đợt chuẩn bị đăng ký học phần ({$regTermLabel}).");
            header('Location: ' . appUrl('quan_tri/mo_lop.php?tab=nhu_cau&d_term=' . urlencode($postTerm)));
            exit;
        }

        try {
            $stDemand = $pdo->prepare("
                SELECT m.Ma_mon, m.Ten_mon, m.So_tin_chi, m.So_tiet_LT, m.So_tiet_TH, m.Khoi_kien_thuc, m.Khong_xep_TKB, m.Ma_DV_quan_ly,
                       COUNT(DISTINCT kh.Ma_SV) AS nhu_cau,
                       COALESCE((
                           SELECT SUM(l.Si_so_toi_da)
                           FROM LOP_HOC_PHAN l
                           WHERE l.Ma_nam_hoc = :nh1 AND l.Ma_HK = :hk1 AND l.Ma_mon = m.Ma_mon AND l.Trang_thai_lop IN ('Dang_mo', 'Day')
                       ), 0) AS tong_suc_chua
                FROM CHI_TIET_KHHT ct
                JOIN KE_HOACH_HOC_TAP kh ON ct.Ma_KH = kh.Ma_KH
                JOIN MON_HOC m ON ct.Ma_mon = m.Ma_mon
                WHERE ct.Ma_nam_hoc = :nh2 AND ct.Ma_HK = :hk2
                  AND m.Trang_thai_mon = 'Dang_giang_day'
                GROUP BY m.Ma_mon, m.Ten_mon, m.So_tin_chi, m.So_tiet_LT, m.So_tiet_TH, m.Khoi_kien_thuc, m.Khong_xep_TKB, m.Ma_DV_quan_ly
                ORDER BY nhu_cau DESC, m.Ma_mon ASC
            ");
            $stDemand->execute(['nh1' => $postNH, 'hk1' => $postHK, 'nh2' => $postNH, 'hk2' => $postHK]);
            $rowsDemand = $stDemand->fetchAll();

            // Giảng viên theo từng đơn vị quản lý
            $gvByDV = [];
            foreach ($pdo->query("
                SELECT cb.Ma_CB, cb.Ma_DV
                FROM CAN_BO cb
                JOIN PHAN_QUYEN pq ON cb.Ma_CB = pq.Ten_dang_nhap
                WHERE pq.Ma_vai_tro = 'GIANG_VIEN'
                ORDER BY cb.Ma_CB ASC
            ")->fetchAll() as $g) {
                $gvByDV[$g['Ma_DV']][] = $g['Ma_CB'];
            }

            $allRooms = $pdo->query("SELECT Ma_phong, Ten_phong, Suc_chua, Loai_phong FROM PHONG_HOC WHERE Trang_thai_phong = 'Dang_su_dung' ORDER BY Ma_phong ASC")->fetchAll();

            // Khởi tạo tải giảng dạy thực tế từ CSDL (đếm lớp có xếp TKB chưa hủy)
            $gvLoad = getLecturerTkbLoadMap($pdo, $postNH, $postHK);
            $gvNonTkbLoad = [];
            $stNT = $pdo->prepare("
                SELECT gd.Ma_CB, COUNT(DISTINCT l.Ma_lop) AS cnt
                FROM LOP_HOC_PHAN l
                JOIN GIANG_DAY gd ON l.Ma_lop = gd.Ma_lop
                WHERE l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk AND l.Trang_thai_lop <> 'Da_huy' AND l.Khong_xep_TKB = 1
                GROUP BY gd.Ma_CB
            ");
            $stNT->execute(['nh' => $postNH, 'hk' => $postHK]);
            foreach ($stNT->fetchAll() as $nr) {
                $gvNonTkbLoad[(string)$nr['Ma_CB']] = (int)$nr['cnt'];
            }

            // Nạp lịch bận hiện có vào bộ nhớ để xếp lịch nhanh và tránh trùng tuyệt đối
            $busyByGV = [];
            $busyByRoom = [];
            $roomLoad = [];
            $stEx = $pdo->prepare("
                SELECT l.Tuan_hoc, gd.Ma_CB, lh.Thu, lh.Tiet_bat_dau, lh.So_tiet, lh.Ma_phong
                FROM LOP_HOC_PHAN l
                LEFT JOIN GIANG_DAY gd ON l.Ma_lop = gd.Ma_lop
                JOIN LICH_HOC lh ON l.Ma_lop = lh.Ma_lop
                WHERE l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk AND l.Trang_thai_lop <> 'Da_huy'
            ");
            $stEx->execute(['nh' => $postNH, 'hk' => $postHK]);
            foreach ($stEx->fetchAll() as $ex) {
                $entry = [
                    'thu'  => (int)$ex['Thu'],
                    'tbd'  => (int)$ex['Tiet_bat_dau'],
                    'st'   => (int)$ex['So_tiet'],
                    'tuan' => (string)$ex['Tuan_hoc'],
                ];
                if (!empty($ex['Ma_CB'])) {
                    $busyByGV[(string)$ex['Ma_CB']][] = $entry;
                }
                if (!empty($ex['Ma_phong'])) {
                    $mp = (string)$ex['Ma_phong'];
                    $busyByRoom[$mp][] = $entry;
                    $roomLoad[$mp] = ($roomLoad[$mp] ?? 0) + 1;
                }
            }

            // Khung ca học chuẩn CTU: Sáng (Tiết 1–5), Chiều (Tiết 6–9); không vắt 5->6 hay 9->10
            $slotsByLen = [
                5 => [[2, 1], [3, 1], [4, 1], [5, 1], [6, 1], [7, 1]],
                4 => [[2, 1], [2, 2], [2, 6], [3, 1], [3, 2], [3, 6], [4, 1], [4, 2], [4, 6], [5, 1], [5, 2], [5, 6], [6, 1], [6, 2], [6, 6], [7, 1], [7, 2], [7, 6]],
                3 => [[2, 1], [2, 3], [2, 6], [2, 7], [3, 1], [3, 3], [3, 6], [3, 7], [4, 1], [4, 3], [4, 6], [4, 7], [5, 1], [5, 3], [5, 6], [5, 7], [6, 1], [6, 3], [6, 6], [6, 7], [7, 1], [7, 3], [7, 6], [7, 7]],
                2 => [[2, 1], [2, 3], [2, 4], [2, 6], [2, 8], [3, 1], [3, 3], [3, 4], [3, 6], [3, 8], [4, 1], [4, 3], [4, 4], [4, 6], [4, 8], [5, 1], [5, 3], [5, 4], [5, 6], [5, 8], [6, 1], [6, 3], [6, 4], [6, 6], [6, 8], [7, 1], [7, 3], [7, 4], [7, 6], [7, 8]],
            ];

            $createdClasses = 0;
            $coveredCourses = 0;
            $skippedLow = 0;
            $skippedCap = 0;
            $slotSeed = 0;

            $pdo->beginTransaction();

            $stInsLop = $pdo->prepare("
                INSERT INTO LOP_HOC_PHAN
                    (Ma_lop, Ma_nhom, Ma_mon, Ma_nam_hoc, Ma_HK, Si_so_toi_thieu, Si_so_toi_da, Si_so_hien_tai, Khong_xep_TKB, Tuan_hoc, Trang_thai_lop, Nguoi_tao, Ngay_tao)
                VALUES
                    (:ma_lop, :ma_nhom, :ma_mon, :nh, :hk, :smin, :smax, 0, :ktkb, :tuan, 'Dang_mo', :nguoi_tao, NOW())
            ");
            $stInsGD = $pdo->prepare("INSERT INTO GIANG_DAY (Ma_lop, Ma_CB) VALUES (:ml, :cb)");
            $stInsLH = $pdo->prepare("INSERT INTO LICH_HOC (Ma_lop, Thu, Tiet_bat_dau, So_tiet, Ma_phong) VALUES (:ml, :thu, :tbd, :st, :phong)");

            foreach ($rowsDemand as $r) {
                $nhuCau = (int)$r['nhu_cau'];
                $isMentoring = isMentoringCourse((string)$r['Ma_mon'], (string)$r['Ten_mon'], (int)$r['Khong_xep_TKB']);
                $minThreshold = $isMentoring ? 1 : 15;
                if ($nhuCau < $minThreshold) {
                    $skippedLow++;
                    continue;
                }
                $missing = $nhuCau - (int)$r['tong_suc_chua'];
                if ($missing <= 0) {
                    continue;
                }

                $khongTKB = $isMentoring || ((int)$r['Khong_xep_TKB'] === 1);
                $dv = (string)($r['Ma_DV_quan_ly'] ?? '');
                $gvPool = ($dv !== '' && !empty($gvByDV[$dv])) ? $gvByDV[$dv] : [];
                if (empty($gvPool)) {
                    continue;
                }

                if ($isMentoring) {
                    $groupMinSv = 1;
                    $groupMaxSv = computeMentoringGroupMaxSv($nhuCau, count($gvPool));
                    $neededGroups = (int)ceil($missing / $groupMaxSv);
                } else {
                    $groupMinSv = 15;
                    $groupMaxSv = 40;
                    $neededGroups = (int)ceil($missing / 40);
                }

                $sessionPlan = $khongTKB
                    ? []
                    : buildSuggestedSessionPlan(
                        (string)$r['Ma_mon'],
                        (int)$r['So_tin_chi'],
                        (int)$r['So_tiet_LT'],
                        (int)$r['So_tiet_TH'],
                        (string)$r['Khoi_kien_thuc']
                    );

                $openedForCourse = 0;

                for ($g = 0; $g < $neededGroups; $g++) {
                    $chosenCB = null;
                    $chosenSessions = [];

                    if ($khongTKB) {
                        // Cân bằng tải hướng dẫn không xếp TKB
                        usort($gvPool, function (string $a, string $b) use ($gvNonTkbLoad, $gvLoad): int {
                            $cmp = ($gvNonTkbLoad[$a] ?? 0) <=> ($gvNonTkbLoad[$b] ?? 0);
                            return $cmp !== 0 ? $cmp : (($gvLoad[$a] ?? 0) <=> ($gvLoad[$b] ?? 0));
                        });
                        $chosenCB = $gvPool[0];
                    } else {
                        // Lọc giảng viên chưa vượt quá giới hạn 5 lớp TKB/kỳ, ưu tiên người ít lớp nhất
                        $eligibleGVs = array_values(array_filter(
                            $gvPool,
                            fn(string $cb) => ($gvLoad[$cb] ?? 0) < CTU_MAX_TKB_CLASSES_PER_LECTURER
                        ));
                        usort($eligibleGVs, fn(string $a, string $b) => ($gvLoad[$a] ?? 0) <=> ($gvLoad[$b] ?? 0));

                        if (empty($eligibleGVs)) {
                            $skippedCap++;
                            continue;
                        }

                        // Chuẩn bị danh sách phòng ứng viên cho từng buổi trong kế hoạch
                        $roomsPerSession = [];
                        foreach ($sessionPlan as $pIdx => $sp) {
                            $cands = filterRoomsForCourseSession(
                                (string)$r['Ma_mon'],
                                (string)$r['Khoi_kien_thuc'],
                                (int)$r['So_tiet_TH'],
                                $sp['kind'],
                                $allRooms
                            );
                            $codes = array_map(fn($rm) => (string)$rm['Ma_phong'], $cands);
                            usort($codes, function (string $a, string $b) use ($roomLoad, $sp): int {
                                if ($sp['kind'] === 'TH') {
                                    $tierA = preg_match('/^TH\d{2}DI$/', $a) ? 0 : 1;
                                    $tierB = preg_match('/^TH\d{2}DI$/', $b) ? 0 : 1;
                                    if ($tierA !== $tierB) {
                                        return $tierA <=> $tierB;
                                    }
                                }
                                return ($roomLoad[$a] ?? 0) <=> ($roomLoad[$b] ?? 0);
                            });
                            $roomsPerSession[$pIdx] = $codes;
                        }

                        foreach ($eligibleGVs as $candCB) {
                            $tempSessions = [];
                            $usedDays = [];
                            $allOk = true;

                            foreach ($sessionPlan as $pIdx => $sp) {
                                $st = (int)$sp['so_tiet'];
                                $slots = $slotsByLen[$st] ?? $slotsByLen[3];
                                $slotCount = count($slots);
                                $foundForThisSession = null;

                                // Ưu tiên ngày tách biệt (và cách ít nhất 2 ngày nếu có thể cho buổi thứ 2)
                                $candidateIndices = [];
                                for ($si = 0; $si < $slotCount; $si++) {
                                    $idx = ($slotSeed + $si) % $slotCount;
                                    [$thu] = $slots[$idx];
                                    if (in_array($thu, $usedDays, true)) {
                                        continue;
                                    }
                                    $distScore = 0;
                                    if (!empty($usedDays)) {
                                        $minDist = min(array_map(fn($d) => abs($thu - $d), $usedDays));
                                        $distScore = ($minDist >= 2) ? 0 : 1;
                                    }
                                    $candidateIndices[] = ['idx' => $idx, 'score' => $distScore];
                                }
                                usort($candidateIndices, fn($a, $b) => $a['score'] <=> $b['score']);

                                foreach ($candidateIndices as $ci) {
                                    [$thu, $tbd] = $slots[$ci['idx']];
                                    if (hasInMemoryConflict($busyByGV[$candCB] ?? [], $thu, $tbd, $st, $postDefaultWeeksStr)) {
                                        continue;
                                    }
                                    foreach ($roomsPerSession[$pIdx] as $candRoom) {
                                        if (!hasInMemoryConflict($busyByRoom[$candRoom] ?? [], $thu, $tbd, $st, $postDefaultWeeksStr)) {
                                            $foundForThisSession = [
                                                'thu'          => $thu,
                                                'tiet_bat_dau' => $tbd,
                                                'so_tiet'      => $st,
                                                'ma_phong'     => $candRoom,
                                            ];
                                            $slotSeed++;
                                            break 2;
                                        }
                                    }
                                }

                                if ($foundForThisSession === null) {
                                    $allOk = false;
                                    break;
                                }
                                $usedDays[] = $foundForThisSession['thu'];
                                $tempSessions[] = $foundForThisSession;
                            }

                            if ($allOk && count($tempSessions) === count($sessionPlan)) {
                                // Sắp xếp buổi theo Thứ tăng dần cho đẹp
                                usort($tempSessions, fn($a, $b) => ($a['thu'] <=> $b['thu']) ?: ($a['tiet_bat_dau'] <=> $b['tiet_bat_dau']));
                                $chosenCB = $candCB;
                                $chosenSessions = $tempSessions;
                                break;
                            }
                        }
                    }

                    if ($chosenCB === null) {
                        continue;
                    }

                    $gen = generateNextClassCode($pdo, (string)$r['Ma_mon'], $postNH, $postHK);
                    $stInsLop->execute([
                        'ma_lop'    => $gen['ma_lop'],
                        'ma_nhom'   => $gen['ma_nhom'],
                        'ma_mon'    => $r['Ma_mon'],
                        'nh'        => $postNH,
                        'hk'        => $postHK,
                        'smin'      => $groupMinSv,
                        'smax'      => $groupMaxSv,
                        'ktkb'      => $khongTKB ? 1 : 0,
                        'tuan'      => $postDefaultWeeksStr,
                        'nguoi_tao' => $user['username'],
                    ]);
                    $stInsGD->execute(['ml' => $gen['ma_lop'], 'cb' => $chosenCB]);

                    if ($khongTKB) {
                        $gvNonTkbLoad[$chosenCB] = ($gvNonTkbLoad[$chosenCB] ?? 0) + 1;
                    } else {
                        foreach ($chosenSessions as $cs) {
                            $stInsLH->execute([
                                'ml'    => $gen['ma_lop'],
                                'thu'   => $cs['thu'],
                                'tbd'   => $cs['tiet_bat_dau'],
                                'st'    => $cs['so_tiet'],
                                'phong' => $cs['ma_phong'],
                            ]);
                            $entry = [
                                'thu'  => $cs['thu'],
                                'tbd'  => $cs['tiet_bat_dau'],
                                'st'   => $cs['so_tiet'],
                                'tuan' => $postDefaultWeeksStr,
                            ];
                            $busyByGV[$chosenCB][] = $entry;
                            $busyByRoom[$cs['ma_phong']][] = $entry;
                            $roomLoad[$cs['ma_phong']] = ($roomLoad[$cs['ma_phong']] ?? 0) + 1;
                        }
                        $gvLoad[$chosenCB] = ($gvLoad[$chosenCB] ?? 0) + 1;
                    }

                    $createdClasses++;
                    $openedForCourse++;
                }

                if ($openedForCourse > 0) {
                    $coveredCourses++;
                }
            }

            $pdo->commit();
            $msg = "Đã duyệt mở tự động {$createdClasses} lớp học phần cho {$coveredCourses} học phần đủ điều kiện (lớp thường ≥ 15 SV tối đa 40 SV/nhóm; Niên luận/Luận văn ≥ 1 SV tách nhóm tối đa 5 SV/GV phân bổ đều đơn vị; tối đa " . CTU_MAX_TKB_CLASSES_PER_LECTURER . " lớp TKB/giảng viên, không trùng lịch). Giữ nguyên chưa mở {$skippedLow} học phần thường dưới 15 sinh viên.";
            if ($skippedCap > 0) {
                $msg .= " Có {$skippedCap} nhóm chưa thể xếp do giảng viên cùng đơn vị đã đạt định mức tối đa.";
            }
            setFlash('success', $msg);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            setFlash('danger', 'Lỗi khi mở lớp tự động: ' . $e->getMessage());
        }
        header('Location: ' . appUrl('quan_tri/mo_lop.php?tab=da_mo&c_term=' . urlencode($postTerm)));
        exit;
    }

    if ($action === 'update_class') {
        $maLop       = trim((string)($_POST['ma_lop'] ?? ''));
        $maCB        = trim((string)($_POST['ma_cb'] ?? ''));
        $siSoMin     = max(1, (int)($_POST['si_so_toi_thieu'] ?? 15));
        $siSoMax     = max($siSoMin, (int)($_POST['si_so_toi_da'] ?? 40));
        $trangThai   = (string)($_POST['trang_thai_lop'] ?? 'Dang_mo');
        $khongXepTKB = isset($_POST['khong_xep_tkb']) ? 1 : 0;
        $sessions    = $khongXepTKB ? [] : parsePostedSessions($_POST);

        $weeksRaw    = $_POST['tuan_hoc'] ?? [];
        $weeksClean  = array_values(array_unique(array_filter(
            array_map('intval', is_array($weeksRaw) ? $weeksRaw : []),
            fn($w) => $w >= 1 && $w <= $postTotalWeeks
        )));
        sort($weeksClean);
        $tuanHocStr  = empty($weeksClean) ? $postDefaultWeeksStr : implode(',', $weeksClean);

        $stMonOfLop = $pdo->prepare("
            SELECT l.Ma_mon, l.Ma_nam_hoc, l.Ma_HK, m.Ten_mon, m.Khong_xep_TKB AS Mon_Khong_TKB
            FROM LOP_HOC_PHAN l
            JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
            WHERE l.Ma_lop = :ml
            LIMIT 1
        ");
        $stMonOfLop->execute(['ml' => $maLop]);
        $lopInfo = $stMonOfLop->fetch();
        $isMentoringEdit = $lopInfo
            ? isMentoringCourse((string)$lopInfo['Ma_mon'], (string)$lopInfo['Ten_mon'], (int)$lopInfo['Mon_Khong_TKB'])
            : ($khongXepTKB === 1);

        if (!$lopInfo || $maCB === '') {
            setFlash('danger', 'Thiếu thông tin lớp học phần hoặc giảng viên.');
        } elseif ($siSoMax < $siSoMin) {
            setFlash('danger', 'Sĩ số tối đa phải lớn hơn hoặc bằng sĩ số tối thiểu.');
        } elseif ($isMentoringEdit && $siSoMax > CTU_MENTORING_MAX_STUDENTS_PER_GROUP) {
            setFlash('danger', 'Học phần hướng dẫn cá nhân không xếp TKB (Niên luận / Luận văn) chỉ cho phép sĩ số tối đa từ 1 đến ' . CTU_MENTORING_MAX_STUDENTS_PER_GROUP . ' sinh viên/nhóm.');
        } elseif (($err = validateFullClassSchedule(
            $pdo,
            (string)$lopInfo['Ma_nam_hoc'],
            (string)$lopInfo['Ma_HK'],
            (string)$lopInfo['Ma_mon'],
            $maCB,
            (bool)$khongXepTKB,
            $sessions,
            $tuanHocStr,
            $maLop
        )) !== null) {
            setFlash('danger', 'Không thể cập nhật lớp: ' . $err);
        } else {
            try {
                $pdo->beginTransaction();
                $safeTT = in_array($trangThai, ['Dang_mo', 'Day', 'Da_huy', 'Da_chot_diem'], true) ? $trangThai : 'Dang_mo';
                $pdo->prepare("
                    UPDATE LOP_HOC_PHAN
                    SET Si_so_toi_thieu = :smin,
                        Si_so_toi_da = :smax,
                        Khong_xep_TKB = :ktkb,
                        Tuan_hoc = :tuan,
                        Trang_thai_lop = :tt,
                        Da_chot_diem = :chot,
                        Ngay_chot_diem = CASE WHEN :chot2 = 1 THEN COALESCE(Ngay_chot_diem, NOW()) ELSE NULL END
                    WHERE Ma_lop = :ml
                ")->execute([
                    'smin'  => $siSoMin,
                    'smax'  => $siSoMax,
                    'ktkb'  => $khongXepTKB,
                    'tuan'  => $khongXepTKB ? $postDefaultWeeksStr : $tuanHocStr,
                    'tt'    => $safeTT,
                    'chot'  => ($safeTT === 'Da_chot_diem') ? 1 : 0,
                    'chot2' => ($safeTT === 'Da_chot_diem') ? 1 : 0,
                    'ml'    => $maLop,
                ]);

                $pdo->prepare("DELETE FROM GIANG_DAY WHERE Ma_lop = :ml")->execute(['ml' => $maLop]);
                $pdo->prepare("INSERT INTO GIANG_DAY (Ma_lop, Ma_CB) VALUES (:ml, :cb)")->execute(['ml' => $maLop, 'cb' => $maCB]);

                $pdo->prepare("DELETE FROM LICH_HOC WHERE Ma_lop = :ml")->execute(['ml' => $maLop]);
                if (!$khongXepTKB) {
                    $stLH = $pdo->prepare("
                        INSERT INTO LICH_HOC (Ma_lop, Thu, Tiet_bat_dau, So_tiet, Ma_phong)
                        VALUES (:ml, :thu, :tbd, :st, :phong)
                    ");
                    foreach ($sessions as $s) {
                        $stLH->execute([
                            'ml'    => $maLop,
                            'thu'   => $s['thu'],
                            'tbd'   => $s['tiet_bat_dau'],
                            'st'    => $s['so_tiet'],
                            'phong' => $s['ma_phong'],
                        ]);
                    }
                }

                $pdo->commit();
                setFlash('success', "Đã cập nhật thông tin lớp học phần [{$maLop}].");
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                setFlash('danger', 'Lỗi khi cập nhật lớp: ' . $e->getMessage());
            }
        }
        header('Location: ' . $redirectUrl);
        exit;
    }

    if ($action === 'unlock_grades') {
        $maLop = trim((string)($_POST['ma_lop'] ?? ''));
        if ($maLop !== '') {
            try {
                $pdo->prepare("
                    UPDATE LOP_HOC_PHAN
                    SET Da_chot_diem = 0,
                        Ngay_chot_diem = NULL,
                        Trang_thai_lop = CASE WHEN Si_so_hien_tai >= Si_so_toi_da THEN 'Day' ELSE 'Dang_mo' END
                    WHERE Ma_lop = :ml AND (Da_chot_diem = 1 OR Trang_thai_lop = 'Da_chot_diem')
                ")->execute(['ml' => $maLop]);
                setFlash('success', "Đã mở khóa bảng điểm cho lớp [{$maLop}] để giảng viên đính chính điểm.");
            } catch (Throwable $e) {
                setFlash('danger', 'Lỗi khi mở khóa điểm: ' . $e->getMessage());
            }
        }
        header('Location: ' . $redirectUrl);
        exit;
    }

    if ($action === 'cancel_class') {
        $maLop = trim((string)($_POST['ma_lop'] ?? ''));
        if ($maLop !== '') {
            try {
                $pdo->beginTransaction();
                $pdo->prepare("UPDATE LOP_HOC_PHAN SET Trang_thai_lop = 'Da_huy', Si_so_hien_tai = 0 WHERE Ma_lop = :ml")
                    ->execute(['ml' => $maLop]);
                $pdo->prepare("
                    UPDATE CHI_TIET_DANG_KY
                    SET Trang_thai_DK = 'Da_rut', Trang_thai_qua_mon = 'Rut_HP', Diem_chu = 'W'
                    WHERE Ma_lop = :ml AND Trang_thai_DK <> 'Da_rut'
                ")->execute(['ml' => $maLop]);
                $pdo->commit();
                setFlash('warning', "Đã hủy lớp học phần [{$maLop}] và cập nhật trạng thái các phiếu đăng ký liên quan.");
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                setFlash('danger', 'Lỗi khi hủy lớp: ' . $e->getMessage());
            }
        }
        header('Location: ' . $redirectUrl);
        exit;
    }
}

// ============================================================================
// DỮ LIỆU PHỤC VỤ BỘ LỌC, BẢNG & MODAL
// ============================================================================
$allTerms = $pdo->query("
    SELECT hknh.Ma_nam_hoc, nh.Ten_nam_hoc, hknh.Ma_HK, hk.Ten_HK, hknh.Trang_thai
    FROM HOC_KY_NAM_HOC hknh
    JOIN NAM_HOC nh ON hknh.Ma_nam_hoc = nh.Ma_nam_hoc
    JOIN HOC_KY hk ON hknh.Ma_HK = hk.Ma_HK
    ORDER BY nh.Nam_bat_dau DESC, hk.Thu_tu DESC
")->fetchAll();

$selTermDisplay = $selHK . ' · ' . $selNH;
foreach ($allTerms as $tm) {
    if ($tm['Ma_nam_hoc'] === $selNH && $tm['Ma_HK'] === $selHK) {
        $selTermDisplay = $tm['Ten_HK'] . ' · ' . $tm['Ten_nam_hoc'];
        break;
    }
}

$khoaList = $pdo->query("SELECT Ma_DV, Ten_DV FROM DON_VI WHERE Loai_DV = 'Khoa' ORDER BY Ten_DV ASC")->fetchAll();

$lecturers = $pdo->query("
    SELECT cb.Ma_CB, cb.Ho_ten, cb.Hoc_ham_hoc_vi, cb.Ma_DV, dv.Ten_DV
    FROM CAN_BO cb
    JOIN PHAN_QUYEN pq ON cb.Ma_CB = pq.Ten_dang_nhap
    JOIN DON_VI dv ON cb.Ma_DV = dv.Ma_DV
    WHERE pq.Ma_vai_tro = 'GIANG_VIEN'
    ORDER BY dv.Ten_DV ASC, cb.Ho_ten ASC
")->fetchAll();

$gvCountByDV = [];
foreach ($lecturers as $lecRow) {
    $dvCode = (string)$lecRow['Ma_DV'];
    $gvCountByDV[$dvCode] = ($gvCountByDV[$dvCode] ?? 0) + 1;
}

$rooms = $pdo->query("SELECT Ma_phong, Ten_phong, Suc_chua, Loai_phong FROM PHONG_HOC WHERE Trang_thai_phong = 'Dang_su_dung' ORDER BY Loai_phong ASC, Ma_phong ASC")->fetchAll();

// ----------------------------------------------------------------------------
// DỮ LIỆU TAB 1: THỐNG KÊ NHU CẦU TỪ KHHT
// ----------------------------------------------------------------------------
$demandRows = [];
$allDemandRows = [];
$existingGroupCounts = [];
$countDuNguong = 0;
$countDuoiNguong = 0;

if ($activeTab === 'nhu_cau') {
    $demandWhere = ["ct.Ma_nam_hoc = :nh", "ct.Ma_HK = :hk", "m.Trang_thai_mon = 'Dang_giang_day'"];
    $demandParams = ['nh' => $selNH, 'hk' => $selHK, 'nh_l1' => $selNH, 'hk_l1' => $selHK, 'nh_l2' => $selNH, 'hk_l2' => $selHK];

    if ($selDV === 'DAI_CUONG') {
        $demandWhere[] = "(m.Ma_DV_quan_ly IS NULL OR m.Ma_DV_quan_ly IN ('K_GDTC', 'TT_GDQP', 'K_DAICUONG'))";
    } elseif ($selDV !== 'ALL') {
        $demandWhere[] = "m.Ma_DV_quan_ly = :ma_dv";
        $demandParams['ma_dv'] = $selDV;
    }
    if ($keyword !== '') {
        $demandWhere[] = "(m.Ma_mon LIKE :kw1 OR m.Ten_mon LIKE :kw2)";
        $demandParams['kw1'] = "%{$keyword}%";
        $demandParams['kw2'] = "%{$keyword}%";
    }

    $sqlDemand = "
        SELECT m.Ma_mon, m.Ten_mon, m.So_tin_chi, m.So_tiet_LT, m.So_tiet_TH, m.Khoi_kien_thuc, m.Khong_xep_TKB,
               m.Ma_DV_quan_ly, dv.Ten_DV,
               COUNT(DISTINCT kh.Ma_SV) AS nhu_cau,
               COALESCE((
                   SELECT COUNT(*)
                   FROM LOP_HOC_PHAN l
                   WHERE l.Ma_nam_hoc = :nh_l1 AND l.Ma_HK = :hk_l1 AND l.Ma_mon = m.Ma_mon AND l.Trang_thai_lop <> 'Da_huy'
               ), 0) AS so_lop_mo,
               COALESCE((
                   SELECT SUM(l.Si_so_toi_da)
                   FROM LOP_HOC_PHAN l
                   WHERE l.Ma_nam_hoc = :nh_l2 AND l.Ma_HK = :hk_l2 AND l.Ma_mon = m.Ma_mon AND l.Trang_thai_lop <> 'Da_huy'
               ), 0) AS tong_suc_chua
        FROM CHI_TIET_KHHT ct
        JOIN KE_HOACH_HOC_TAP kh ON ct.Ma_KH = kh.Ma_KH
        JOIN MON_HOC m ON ct.Ma_mon = m.Ma_mon
        LEFT JOIN DON_VI dv ON m.Ma_DV_quan_ly = dv.Ma_DV
        WHERE " . implode(' AND ', $demandWhere) . "
        GROUP BY m.Ma_mon, m.Ten_mon, m.So_tin_chi, m.So_tiet_LT, m.So_tiet_TH, m.Khoi_kien_thuc, m.Khong_xep_TKB, m.Ma_DV_quan_ly, dv.Ten_DV
        ORDER BY nhu_cau DESC, m.Ma_mon ASC
    ";
    $stDem = $pdo->prepare($sqlDemand);
    $stDem->execute($demandParams);
    $allDemandRows = $stDem->fetchAll();

    $demandRows = array_values(array_filter($allDemandRows, function (array $row) use ($selStatus): bool {
        $nc = (int)$row['nhu_cau'];
        $opened = (int)$row['so_lop_mo'];
        $isMent = isMentoringCourse((string)$row['Ma_mon'], (string)$row['Ten_mon'], (int)$row['Khong_xep_TKB']);
        $eligible = $isMent ? ($nc >= 1) : ($nc >= 15);
        return match ($selStatus) {
            'chua_mo'     => $opened === 0,
            'du_dk'       => $eligible,
            'duoi_nguong' => !$eligible,
            default       => true,
        };
    }));

    $stGrp = $pdo->prepare("
        SELECT Ma_mon, MAX(CAST(Ma_nhom AS UNSIGNED)) AS max_n
        FROM LOP_HOC_PHAN
        WHERE Ma_nam_hoc = :nh AND Ma_HK = :hk
        GROUP BY Ma_mon
    ");
    $stGrp->execute(['nh' => $selNH, 'hk' => $selHK]);
    foreach ($stGrp->fetchAll() as $gr) {
        $existingGroupCounts[$gr['Ma_mon']] = (int)$gr['max_n'];
    }

    $countDuNguong = count(array_filter($allDemandRows, function (array $r): bool {
        $isMent = isMentoringCourse((string)$r['Ma_mon'], (string)$r['Ten_mon'], (int)$r['Khong_xep_TKB']);
        return $isMent ? ((int)$r['nhu_cau'] >= 1) : ((int)$r['nhu_cau'] >= 15);
    }));
    $countDuoiNguong = count($allDemandRows) - $countDuNguong;
}

// ----------------------------------------------------------------------------
// DỮ LIỆU TAB 2: DANH SÁCH LỚP HỌC PHẦN ĐÃ MỞ (HỖ TRỢ NHIỀU BUỔI / LỚP)
// ----------------------------------------------------------------------------
$openedClasses = [];
$sessionsByLop = [];
$countActiveClasses = 0;

if ($activeTab === 'da_mo') {
    $classWhere = ["l.Ma_nam_hoc = :nh", "l.Ma_HK = :hk"];
    $classParams = ['nh' => $selNH, 'hk' => $selHK];

    if ($selDV === 'DAI_CUONG') {
        $classWhere[] = "(m.Ma_DV_quan_ly IS NULL OR m.Ma_DV_quan_ly IN ('K_GDTC', 'TT_GDQP', 'K_DAICUONG'))";
    } elseif ($selDV !== 'ALL') {
        $classWhere[] = "m.Ma_DV_quan_ly = :ma_dv";
        $classParams['ma_dv'] = $selDV;
    }
    if ($selStatus === 'duoi_nguong') {
        $classWhere[] = "l.Trang_thai_lop = 'Dang_mo' AND l.Si_so_hien_tai < l.Si_so_toi_thieu";
    } elseif (in_array($selStatus, ['Dang_mo', 'Day', 'Da_huy', 'Da_chot_diem'], true)) {
        $classWhere[] = "l.Trang_thai_lop = :stt";
        $classParams['stt'] = $selStatus;
    }
    if ($keyword !== '') {
        $classWhere[] = "(l.Ma_lop LIKE :kw1 OR m.Ma_mon LIKE :kw2 OR m.Ten_mon LIKE :kw3 OR cb.Ho_ten LIKE :kw4)";
        $classParams['kw1'] = "%{$keyword}%";
        $classParams['kw2'] = "%{$keyword}%";
        $classParams['kw3'] = "%{$keyword}%";
        $classParams['kw4'] = "%{$keyword}%";
    }

    $stOpened = $pdo->prepare("
        SELECT l.*, m.Ten_mon, m.So_tin_chi, m.So_tiet_LT, m.So_tiet_TH, m.Khoi_kien_thuc, m.Ma_DV_quan_ly, dv.Ten_DV,
               gd.Ma_CB, cb.Ho_ten AS Ten_GV, cb.Hoc_ham_hoc_vi
        FROM LOP_HOC_PHAN l
        JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
        LEFT JOIN DON_VI dv ON m.Ma_DV_quan_ly = dv.Ma_DV
        LEFT JOIN GIANG_DAY gd ON l.Ma_lop = gd.Ma_lop
        LEFT JOIN CAN_BO cb ON gd.Ma_CB = cb.Ma_CB
        WHERE " . implode(' AND ', $classWhere) . "
        ORDER BY l.Ma_mon ASC, l.Ma_nhom ASC
    ");
    $stOpened->execute($classParams);
    $openedClasses = $stOpened->fetchAll();

    // Nạp toàn bộ danh sách buổi học (1 lớp có thể có 1 hoặc 2+ buổi trong tuần)
    if (!empty($openedClasses)) {
        $lopCodes = array_column($openedClasses, 'Ma_lop');
        $ph = implode(',', array_fill(0, count($lopCodes), '?'));
        $stS = $pdo->prepare("
            SELECT Ma_lop, Thu, Tiet_bat_dau, So_tiet, Ma_phong
            FROM LICH_HOC
            WHERE Ma_lop IN ({$ph})
            ORDER BY Thu ASC, Tiet_bat_dau ASC
        ");
        $stS->execute($lopCodes);
        foreach ($stS->fetchAll() as $sr) {
            $sessionsByLop[$sr['Ma_lop']][] = [
                'thu'          => (int)$sr['Thu'],
                'tiet_bat_dau' => (int)$sr['Tiet_bat_dau'],
                'so_tiet'      => (int)$sr['So_tiet'],
                'ma_phong'     => (string)$sr['Ma_phong'],
            ];
        }
    }

    $countActiveClasses = count(array_filter($openedClasses, fn($c) => $c['Trang_thai_lop'] !== 'Da_huy'));
}

$statusClassLabels = [
    'Dang_mo'      => ['Đang mở',      'ctu-tag--success'],
    'Day'          => ['Đã đầy',       'ctu-tag--warning'],
    'Da_huy'       => ['Đã hủy',       'ctu-tag--danger'],
    'Da_chot_diem' => ['Đã chốt điểm', 'ctu-tag--neutral'],
];

renderLayoutHeader($pdo, 'quan_tri', 'Mở lớp động từ KHHT', 'mo_lop');
?>

<section class="ctu-section">
    <div class="ctu-section-head">
        <div>
            <h1 class="ctu-section-title">Quản lý mở lớp học phần động từ Kế hoạch học tập</h1>
            <div class="text-secondary small mt-1">
                Cơ cấu tuần QĐ 3266 &middot; <strong><?= e($selTermDisplay) ?></strong> &middot; <?= e($weekMeta['label']) ?>
            </div>
        </div>
        <span class="ctu-section-sub">
            <?php if ($activeTab === 'nhu_cau'): ?>
                Nhu cầu kỳ chọn: <strong><?= count($allDemandRows) ?></strong> môn &middot; <strong><?= $countDuNguong ?></strong> đạt &ge;15 SV &middot; <strong><?= $countDuoiNguong ?></strong> dưới 15 SV
            <?php else: ?>
                Tổng số lớp hiển thị: <strong><?= count($openedClasses) ?></strong> &middot; <strong><?= $countActiveClasses ?></strong> đang hoạt động
            <?php endif; ?>
        </span>
    </div>

    <!-- Thanh chuyển Tab cố định ngay dưới tiêu đề trang (không bị nhảy khung khi chuyển tab) -->
    <nav class="ctu-tabs">
        <a class="ctu-tab <?= $activeTab === 'nhu_cau' ? 'active' : '' ?>"
           href="<?= e(appUrl('quan_tri/mo_lop.php?tab=nhu_cau')) ?>">
            Thống kê nhu cầu từ KHHT
        </a>
        <a class="ctu-tab <?= $activeTab === 'da_mo' ? 'active' : '' ?>"
           href="<?= e(appUrl('quan_tri/mo_lop.php?tab=da_mo')) ?>">
            Danh sách lớp học phần đã mở
        </a>
    </nav>

    <?php if ($activeTab === 'nhu_cau'): ?>
        <!-- BỘ LỌC ĐỘC LẬP CỦA TAB: THỐNG KÊ NHU CẦU TỪ KHHT -->
        <form method="GET" action="mo_lop.php" class="ctu-filter-bar">
            <input type="hidden" name="tab" value="nhu_cau">
            <div class="ctu-filter-group">
                <div class="ctu-field">
                    <label for="dTerm">Năm học – Học kỳ</label>
                    <select id="dTerm" name="d_term" class="ctu-select num" style="min-width: 190px;">
                        <?php foreach ($allTerms as $t):
                            $val = $t['Ma_nam_hoc'] . '|' . $t['Ma_HK'];
                        ?>
                            <option value="<?= e($val) ?>" <?= $selTerm === $val ? 'selected' : '' ?>>
                                <?= e($t['Ten_HK'] . ' · ' . $t['Ten_nam_hoc']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="ctu-field">
                    <label for="dDV">Đơn vị quản lý</label>
                    <select id="dDV" name="d_dv" class="ctu-select" style="min-width: 210px;">
                        <option value="ALL" <?= $selDV === 'ALL' ? 'selected' : '' ?>>Tất cả đơn vị</option>
                        <option value="DAI_CUONG" <?= $selDV === 'DAI_CUONG' ? 'selected' : '' ?>>Khối Đại cương / Chung</option>
                        <?php foreach ($khoaList as $k): ?>
                            <option value="<?= e($k['Ma_DV']) ?>" <?= $selDV === $k['Ma_DV'] ? 'selected' : '' ?>>
                                <?= e($k['Ten_DV']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="ctu-field">
                    <label for="dStatus">Trạng thái nhu cầu</label>
                    <select id="dStatus" name="d_status" class="ctu-select" style="min-width: 175px;">
                        <option value="all" <?= $selStatus === 'all' ? 'selected' : '' ?>>Tất cả</option>
                        <option value="chua_mo" <?= $selStatus === 'chua_mo' ? 'selected' : '' ?>>Chưa mở lớp</option>
                        <option value="du_dk" <?= $selStatus === 'du_dk' ? 'selected' : '' ?>>Đủ điều kiện mở lớp</option>
                        <option value="duoi_nguong" <?= $selStatus === 'duoi_nguong' ? 'selected' : '' ?>>Dưới ngưỡng mở lớp</option>
                    </select>
                </div>

                <div class="ctu-field">
                    <label for="dKeyword">Tìm Mã / Tên học phần</label>
                    <input id="dKeyword" type="text" name="d_q" class="ctu-input" style="width: 200px;"
                           placeholder="VD: CT177, Cơ sở dữ liệu..." value="<?= e($keyword) ?>">
                </div>

                <button type="submit" class="ctu-btn ctu-btn--primary">Lọc dữ liệu</button>
                <a href="<?= e(appUrl('quan_tri/mo_lop.php?tab=nhu_cau')) ?>" class="ctu-btn ctu-btn--secondary">Đặt lại</a>
            </div>

            <?php if ($canOpenInSelectedTerm): ?>
                <div>
                    <button type="button" class="ctu-btn ctu-btn--success" data-bs-toggle="modal" data-bs-target="#modalAutoOpen">
                        <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>
                        Mở lớp tự động theo nhu cầu
                    </button>
                </div>
            <?php endif; ?>
        </form>

        <?php if (!$canOpenInSelectedTerm): ?>
            <div class="ctu-alert ctu-alert--warning">
                <span>
                    <i class="fa-solid fa-lock me-1" aria-hidden="true"></i>
                    Chỉ cho phép duyệt mở lớp cho học kỳ đang mở đợt chuẩn bị ĐKHP: <strong><?= e($regTermLabel) ?></strong>.
                    Các học kỳ đã qua hoặc học kỳ tương lai chỉ hiển thị số liệu nhu cầu tham khảo vì sinh viên vẫn có thể điều chỉnh KHHT.
                </span>
                <?php if ($regNH !== '' && $regHK !== ''): ?>
                    <a href="<?= e(appUrl('quan_tri/mo_lop.php?tab=nhu_cau&d_term=' . urlencode($defaultTerm))) ?>"
                       class="ctu-btn ctu-btn--secondary ctu-btn--sm flex-shrink-0">
                        Chuyển về <?= e($regTermLabel) ?>
                    </a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- BẢNG THỐNG KÊ NHU CẦU KHHT -->
        <div class="ctu-table-wrap">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th class="text-center" style="width: 46px;">STT</th>
                        <th style="width: 88px;">Mã HP</th>
                        <th>Tên học phần</th>
                        <th class="text-center" style="width: 48px;">TC</th>
                        <th style="width: 215px;">Đơn vị quản lý</th>
                        <th class="text-end" style="width: 100px;">Nhu cầu</th>
                        <th class="text-center" style="width: 86px;">Lớp đã mở</th>
                        <th class="text-end" style="width: 100px;">Tổng sức chứa</th>
                        <th class="text-center" style="width: 150px;">Trạng thái xét mở</th>
                        <th class="text-center" style="width: 98px;">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($demandRows)): ?>
                        <tr>
                            <td colspan="10" class="text-center py-4 text-secondary">
                                Không có dữ liệu nhu cầu KHHT phù hợp với bộ lọc trong học kỳ này.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($demandRows as $idx => $row):
                            $nc = (int)$row['nhu_cau'];
                            $soLop = (int)$row['so_lop_mo'];
                            $sucChua = (int)$row['tong_suc_chua'];
                            $nextN = ($existingGroupCounts[$row['Ma_mon']] ?? 0) + 1;
                            $nextNhom = sprintf('%02d', $nextN);
                            $nextMaLop = $row['Ma_mon'] . $nextNhom;
                            $isMentoring = isMentoringCourse((string)$row['Ma_mon'], (string)$row['Ten_mon'], (int)$row['Khong_xep_TKB']);
                            $isLow = $isMentoring ? ($nc < 1) : ($nc < 15);
                            $isEnoughCap = ($soLop > 0 && $sucChua >= $nc);
                            $dvCode = (string)($row['Ma_DV_quan_ly'] ?? '');
                            $soGvDV = $gvCountByDV[$dvCode] ?? 1;
                            $suggestMin = $isMentoring ? 1 : 15;
                            $suggestMax = $isMentoring ? computeMentoringGroupMaxSv($nc, $soGvDV) : 40;
                            $maxCapLimit = $isMentoring ? CTU_MENTORING_MAX_STUDENTS_PER_GROUP : 200;
                            $suggestedPlan = ($isMentoring || (int)$row['Khong_xep_TKB'] === 1)
                                ? []
                                : buildSuggestedSessionPlan(
                                    (string)$row['Ma_mon'],
                                    (int)$row['So_tin_chi'],
                                    (int)$row['So_tiet_LT'],
                                    (int)$row['So_tiet_TH'],
                                    (string)$row['Khoi_kien_thuc']
                                );
                        ?>
                            <tr class="<?= $isLow ? 'row-warning' : '' ?>">
                                <td class="text-center num text-secondary"><?= $idx + 1 ?></td>
                                <td class="code"><?= e($row['Ma_mon']) ?></td>
                                <td>
                                    <?= e($row['Ten_mon']) ?>
                                    <?php if ((int)$row['Khong_xep_TKB'] === 1): ?>
                                        <span class="ctu-tag ctu-tag--neutral ms-1">Không xếp TKB</span>
                                    <?php elseif (count($suggestedPlan) >= 2): ?>
                                        <span class="ctu-tag ctu-tag--info ms-1">2 buổi/tuần</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center num"><?= (int)$row['So_tin_chi'] ?></td>
                                <td><?= e($row['Ten_DV'] ?? 'Khối Đại cương') ?></td>
                                <td class="text-end num fw-bold <?= $isLow ? 'text-danger' : '' ?>"><?= $nc ?></td>
                                <td class="text-center num fw-semibold"><?= $soLop ?></td>
                                <td class="text-end num"><?= $sucChua ?></td>
                                <td class="text-center">
                                    <?php if ($isLow): ?>
                                        <span class="ctu-tag ctu-tag--warning">Dưới ngưỡng &lt; 15 SV</span>
                                    <?php elseif ($isEnoughCap): ?>
                                        <span class="ctu-tag ctu-tag--success">Đã mở đủ chỗ</span>
                                    <?php elseif ($soLop > 0): ?>
                                        <span class="ctu-tag ctu-tag--info">Cần mở thêm nhóm</span>
                                    <?php else: ?>
                                        <span class="ctu-tag ctu-tag--info">Đủ ĐK · Chưa mở</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if ($canOpenInSelectedTerm): ?>
                                        <button type="button"
                                                class="ctu-btn ctu-btn--primary ctu-btn--sm"
                                                onclick='openCreateModal(<?= json_encode([
                                                    "ma_mon"        => $row["Ma_mon"],
                                                    "ten_mon"       => $row["Ten_mon"],
                                                    "so_tc"         => (int)$row["So_tin_chi"],
                                                    "so_tiet_lt"    => (int)$row["So_tiet_LT"],
                                                    "so_tiet_th"    => (int)$row["So_tiet_TH"],
                                                    "khoi_kt"       => (string)$row["Khoi_kien_thuc"],
                                                    "ma_dv"         => $row["Ma_DV_quan_ly"] ?? "",
                                                    "khong_xep_tkb" => ($isMentoring || (int)$row["Khong_xep_TKB"] === 1) ? 1 : 0,
                                                    "is_mentoring"  => $isMentoring ? 1 : 0,
                                                    "suggest_min"   => $suggestMin,
                                                    "suggest_max"   => $suggestMax,
                                                    "max_cap_limit" => $maxCapLimit,
                                                    "so_gv_dv"      => $soGvDV,
                                                    "nhu_cau"       => $nc,
                                                    "next_nhom"     => $nextNhom,
                                                    "next_malop"    => $nextMaLop,
                                                    "plan"          => $suggestedPlan,
                                                ], JSON_UNESCAPED_UNICODE) ?>)'>
                                            + Mở lớp
                                        </button>
                                    <?php else: ?>
                                        <span class="text-secondary small">Chỉ xem</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

    <?php else: ?>
        <!-- BỘ LỌC ĐỘC LẬP CỦA TAB: DANH SÁCH LỚP HỌC PHẦN ĐÃ MỞ -->
        <form method="GET" action="mo_lop.php" class="ctu-filter-bar">
            <input type="hidden" name="tab" value="da_mo">
            <div class="ctu-filter-group">
                <div class="ctu-field">
                    <label for="cTerm">Năm học – Học kỳ</label>
                    <select id="cTerm" name="c_term" class="ctu-select num" style="min-width: 190px;">
                        <?php foreach ($allTerms as $t):
                            $val = $t['Ma_nam_hoc'] . '|' . $t['Ma_HK'];
                        ?>
                            <option value="<?= e($val) ?>" <?= $selTerm === $val ? 'selected' : '' ?>>
                                <?= e($t['Ten_HK'] . ' · ' . $t['Ten_nam_hoc']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="ctu-field">
                    <label for="cDV">Đơn vị quản lý</label>
                    <select id="cDV" name="c_dv" class="ctu-select" style="min-width: 210px;">
                        <option value="ALL" <?= $selDV === 'ALL' ? 'selected' : '' ?>>Tất cả đơn vị</option>
                        <option value="DAI_CUONG" <?= $selDV === 'DAI_CUONG' ? 'selected' : '' ?>>Khối Đại cương / Chung</option>
                        <?php foreach ($khoaList as $k): ?>
                            <option value="<?= e($k['Ma_DV']) ?>" <?= $selDV === $k['Ma_DV'] ? 'selected' : '' ?>>
                                <?= e($k['Ten_DV']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="ctu-field">
                    <label for="cStatus">Trạng thái lớp</label>
                    <select id="cStatus" name="c_status" class="ctu-select" style="min-width: 165px;">
                        <option value="all" <?= $selStatus === 'all' ? 'selected' : '' ?>>Tất cả trạng thái</option>
                        <option value="Dang_mo" <?= $selStatus === 'Dang_mo' ? 'selected' : '' ?>>Đang mở</option>
                        <option value="duoi_nguong" <?= $selStatus === 'duoi_nguong' ? 'selected' : '' ?>>Dưới ngưỡng tối thiểu</option>
                        <option value="Day" <?= $selStatus === 'Day' ? 'selected' : '' ?>>Đã đầy</option>
                        <option value="Da_huy" <?= $selStatus === 'Da_huy' ? 'selected' : '' ?>>Đã hủy</option>
                        <option value="Da_chot_diem" <?= $selStatus === 'Da_chot_diem' ? 'selected' : '' ?>>Đã chốt điểm</option>
                    </select>
                </div>

                <div class="ctu-field">
                    <label for="cKeyword">Tìm Mã lớp / HP / Giảng viên</label>
                    <input id="cKeyword" type="text" name="c_q" class="ctu-input" style="width: 215px;"
                           placeholder="VD: CT17701, Lâm Thanh Sang..." value="<?= e($keyword) ?>">
                </div>

                <button type="submit" class="ctu-btn ctu-btn--primary">Lọc lớp</button>
                <a href="<?= e(appUrl('quan_tri/mo_lop.php?tab=da_mo')) ?>" class="ctu-btn ctu-btn--secondary">Đặt lại</a>
            </div>
        </form>

        <!-- BẢNG DANH SÁCH LỚP ĐÃ MỞ (KHÔNG TRÀN NGANG TRÊN 1366px–1920px) -->
        <div class="ctu-table-wrap">
            <table class="ctu-table ctu-table--opened-classes">
                <thead>
                    <tr>
                        <th class="text-center col-tight" style="width: 40px;">Nhóm</th>
                        <th class="col-tight" style="width: 84px;">Mã lớp</th>
                        <th class="col-course">Học phần</th>
                        <th class="col-gv">Giảng viên</th>
                        <th class="text-center col-tight" style="width: 44px;">Thứ</th>
                        <th class="text-center col-tight" style="width: 94px;">Tiết</th>
                        <th class="text-center col-tight" style="width: 94px;">Phòng</th>
                        <th class="col-weeks">Tuần học 1–<?= $totalWeeks ?></th>
                        <th class="text-center col-tight" style="width: 62px;">Sĩ số</th>
                        <th class="text-center col-tight" style="width: 44px;" title="Sĩ số tối thiểu">T.thiểu</th>
                        <th class="text-center col-tight" style="width: 76px;">Trạng thái</th>
                        <th class="text-center col-tight" style="width: 88px;">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($openedClasses)): ?>
                        <tr>
                            <td colspan="12" class="text-center py-4 text-secondary">
                                Chưa có lớp học phần nào được mở trong <strong><?= e($selTermDisplay) ?></strong>. Chuyển sang mục <em>Thống kê nhu cầu từ KHHT</em> để duyệt mở lớp.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($openedClasses as $c):
                            $ttMeta = $statusClassLabels[$c['Trang_thai_lop']] ?? [$c['Trang_thai_lop'], 'ctu-tag--neutral'];
                            $isCancelled = ($c['Trang_thai_lop'] === 'Da_huy');
                            $isLocked    = ($c['Trang_thai_lop'] === 'Da_chot_diem');
                            $isUnderMin  = (!$isCancelled && !$isLocked && (int)$c['Si_so_hien_tai'] < (int)$c['Si_so_toi_thieu']);
                            $isNoTkb     = ((int)$c['Khong_xep_TKB'] === 1);
                            $clsSessions = $sessionsByLop[$c['Ma_lop']] ?? [];
                            $clsWeeks    = array_values(array_filter(array_map('intval', explode(',', (string)($c['Tuan_hoc'] ?? '')))));
                        ?>
                            <tr class="<?= $isCancelled ? 'row-muted' : ($isUnderMin ? 'row-warning' : '') ?>">
                                <td class="text-center num fw-semibold col-tight"><?= e($c['Ma_nhom']) ?></td>
                                <td class="code col-tight"><?= e($c['Ma_lop']) ?></td>
                                <td class="col-course">
                                    <span class="num fw-semibold"><?= e($c['Ma_mon']) ?></span> &ndash; <?= e($c['Ten_mon']) ?>
                                    <span class="text-secondary num">(<?= (int)$c['So_tin_chi'] ?> TC)</span>
                                </td>
                                <td class="col-gv">
                                    <?= $c['Ten_GV'] ? e(trim(($c['Hoc_ham_hoc_vi'] ?? '') . ' ' . $c['Ten_GV'])) : '<span class="text-secondary">Chưa phân công</span>' ?>
                                </td>
                                <td class="text-center num col-tight">
                                    <?php if ($isNoTkb || empty($clsSessions)): ?>
                                        &mdash;
                                    <?php else: ?>
                                        <div class="ctu-session-stack">
                                            <?php foreach ($clsSessions as $ss): ?>
                                                <div class="ctu-session-line" title="<?= e(formatThuLabel($ss['thu'])) ?>">
                                                    <?= $ss['thu'] === 8 ? 'CN' : ('T' . $ss['thu']) ?>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center col-tight">
                                    <?php if ($isNoTkb): ?>
                                        <span class="ctu-tag ctu-tag--neutral">Không TKB</span>
                                    <?php elseif (empty($clsSessions)): ?>
                                        &mdash;
                                    <?php else: ?>
                                        <div class="ctu-session-stack">
                                            <?php foreach ($clsSessions as $ss):
                                                $mask = formatTietMask($ss['tiet_bat_dau'], $ss['so_tiet'], 12);
                                                $tip  = formatTietHoc($ss['tiet_bat_dau'], $ss['so_tiet']);
                                            ?>
                                                <div class="ctu-session-line" title="<?= e($tip) ?>">
                                                    <span class="tiet-mask"><?= e($mask) ?></span>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center num col-tight">
                                    <?php if ($isNoTkb || empty($clsSessions)): ?>
                                        &mdash;
                                    <?php else: ?>
                                        <div class="ctu-session-stack">
                                            <?php foreach ($clsSessions as $ss): ?>
                                                <div class="ctu-session-line"><?= e($ss['ma_phong']) ?></div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="col-weeks" title="Tuần học: <?= e($c['Tuan_hoc'] ?: $defaultWeeksStr) ?>">
                                    <div class="ctu-week-strip">
                                        <?php for ($w = 1; $w <= $totalWeeks; $w++):
                                            $isOn   = in_array($w, $clsWeeks, true);
                                            $isTet  = in_array($w, $tetWeeks, true);
                                            $isExam = in_array($w, $examWeeks, true);
                                            $wkCls  = $isOn ? 'ctu-wk--on' : ($isTet ? 'ctu-wk--tet' : ($isExam ? 'ctu-wk--exam' : ''));
                                            $wkTip  = $isOn
                                                ? "Tuần {$w}: Dạy và học"
                                                : ($isTet ? "Tuần {$w}: Nghỉ Tết Nguyên đán" : ($isExam ? "Tuần {$w}: Ôn tập & Thi" : "Tuần {$w}"));
                                        ?>
                                            <span class="ctu-wk <?= $wkCls ?>" title="<?= e($wkTip) ?>"><?= $w ?></span>
                                        <?php endfor; ?>
                                    </div>
                                </td>
                                <td class="text-center num fw-bold col-tight <?= $isUnderMin ? 'text-danger' : '' ?>">
                                    <?= (int)$c['Si_so_hien_tai'] ?>/<?= (int)$c['Si_so_toi_da'] ?>
                                </td>
                                <td class="text-center num col-tight"><?= (int)$c['Si_so_toi_thieu'] ?></td>
                                <td class="text-center col-tight">
                                    <span class="ctu-tag <?= e($ttMeta[1]) ?>"><?= e($ttMeta[0]) ?></span>
                                </td>
                                <td class="text-center col-tight">
                                    <?php if ($isLocked): ?>
                                        <form method="POST" action="mo_lop.php?tab=da_mo&c_term=<?= urlencode($selTerm) ?>"
                                              onsubmit="return confirm('Xác nhận mở khóa bảng điểm lớp [<?= e($c['Ma_lop']) ?>] để giảng viên đính chính điểm theo đơn đề nghị?');">
                                            <input type="hidden" name="action" value="unlock_grades">
                                            <input type="hidden" name="return_tab" value="da_mo">
                                            <input type="hidden" name="term" value="<?= e($selTerm) ?>">
                                            <input type="hidden" name="keep_dv" value="<?= e($selDV) ?>">
                                            <input type="hidden" name="keep_status" value="<?= e($selStatus) ?>">
                                            <input type="hidden" name="keep_q" value="<?= e($keyword) ?>">
                                            <input type="hidden" name="ma_lop" value="<?= e($c['Ma_lop']) ?>">
                                            <button type="submit" class="ctu-btn ctu-btn--secondary ctu-btn--sm" title="Mở khóa bảng điểm đã chốt để đính chính">Mở khóa điểm</button>
                                        </form>
                                    <?php else: ?>
                                        <div class="d-inline-flex gap-1">
                                            <button type="button"
                                                    class="ctu-btn ctu-btn--secondary ctu-btn--sm"
                                                    onclick='openEditModal(<?= json_encode([
                                                        "ma_lop"          => $c["Ma_lop"],
                                                        "ma_mon"          => $c["Ma_mon"],
                                                        "ten_mon"         => $c["Ten_mon"],
                                                        "so_tc"           => (int)$c["So_tin_chi"],
                                                        "so_tiet_lt"      => (int)$c["So_tiet_LT"],
                                                        "so_tiet_th"      => (int)$c["So_tiet_TH"],
                                                        "khoi_kt"         => (string)$c["Khoi_kien_thuc"],
                                                        "ma_dv"           => $c["Ma_DV_quan_ly"] ?? "",
                                                        "ma_cb"           => $c["Ma_CB"] ?? "",
                                                        "si_so_toi_thieu" => (int)$c["Si_so_toi_thieu"],
                                                        "si_so_toi_da"    => (int)$c["Si_so_toi_da"],
                                                        "khong_xep_tkb"   => (int)$c["Khong_xep_TKB"],
                                                        "is_mentoring"    => isMentoringCourse((string)$c["Ma_mon"], (string)$c["Ten_mon"], (int)$c["Khong_xep_TKB"]) ? 1 : 0,
                                                        "sessions"        => $clsSessions,
                                                        "tuan_hoc"        => $c["Tuan_hoc"] ?? $defaultWeeksStr,
                                                        "trang_thai_lop"  => $c["Trang_thai_lop"],
                                                    ], JSON_UNESCAPED_UNICODE) ?>)'>
                                                Sửa
                                            </button>
                                            <?php if (!$isCancelled): ?>
                                                <form method="POST" action="mo_lop.php?tab=da_mo&c_term=<?= urlencode($selTerm) ?>"
                                                      onsubmit="return confirm('Xác nhận hủy lớp học phần [<?= e($c['Ma_lop']) ?>]?');">
                                                    <input type="hidden" name="action" value="cancel_class">
                                                    <input type="hidden" name="return_tab" value="da_mo">
                                                    <input type="hidden" name="term" value="<?= e($selTerm) ?>">
                                                    <input type="hidden" name="keep_dv" value="<?= e($selDV) ?>">
                                                    <input type="hidden" name="keep_status" value="<?= e($selStatus) ?>">
                                                    <input type="hidden" name="keep_q" value="<?= e($keyword) ?>">
                                                    <input type="hidden" name="ma_lop" value="<?= e($c['Ma_lop']) ?>">
                                                    <button type="submit" class="ctu-btn ctu-btn--danger-outline ctu-btn--sm">Hủy</button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<!-- MODAL MỞ LỚP HỌC PHẦN MỚI -->
<div class="modal fade ctu-modal" id="modalCreateClass" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <form method="POST" action="mo_lop.php?tab=nhu_cau&d_term=<?= urlencode($selTerm) ?>" class="modal-content" id="formCreateClass">
            <input type="hidden" name="action" value="create_class">
            <input type="hidden" name="return_tab" value="nhu_cau">
            <input type="hidden" name="term" value="<?= e($selTerm) ?>">
            <input type="hidden" name="keep_dv" value="<?= e($selDV) ?>">
            <input type="hidden" name="keep_status" value="<?= e($selStatus) ?>">
            <input type="hidden" name="keep_q" value="<?= e($keyword) ?>">
            <input type="hidden" name="ma_mon" id="cMaMon">

            <div class="modal-header">
                <h5 class="modal-title" id="cModalTitle">Mở lớp học phần mới</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <label class="form-label small fw-bold mb-1">Mã lớp dự kiến</label>
                        <input type="text" id="cPreviewMaLop" class="ctu-input w-100 num fw-bold" readonly style="background:#f4f7fb;">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold mb-1">Nhóm</label>
                        <input type="text" id="cPreviewNhom" class="ctu-input w-100 num text-center" readonly style="background:#f4f7fb;">
                    </div>
                    <div class="col-md-3">
                        <label for="cMin" class="form-label small fw-bold mb-1">Sĩ số tối thiểu</label>
                        <input type="number" id="cMin" name="si_so_toi_thieu" class="ctu-input w-100 num" value="15" min="1" max="200" required>
                    </div>
                    <div class="col-md-3">
                        <label for="cMax" class="form-label small fw-bold mb-1">Sĩ số tối đa</label>
                        <input type="number" id="cMax" name="si_so_toi_da" class="ctu-input w-100 num" value="40" min="1" max="200" required>
                    </div>
                </div>
                <div id="cCapHint" class="small text-primary mb-3" style="display:none;"></div>

                <div class="mb-3">
                    <label for="cMaCB" class="form-label small fw-bold mb-1">
                        Giảng viên phụ trách
                    </label>
                    <select id="cMaCB" name="ma_cb" class="ctu-select w-100" required></select>
                </div>

                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="cKhongTKB" name="khong_xep_tkb" value="1" onchange="toggleTkbFields('c')">
                    <label class="form-check-label fw-semibold" for="cKhongTKB">
                        Học phần không xếp thời khóa biểu
                    </label>
                </div>

                <div id="cNoTkbStatus" class="small text-success fw-semibold mb-3" style="display:none;"></div>

                <div id="cTkbBox">
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <label class="form-label small fw-bold mb-0">Lịch học theo buổi trong tuần</label>
                        <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm" onclick="addSessionRow('c')">
                            + Thêm buổi học
                        </button>
                    </div>

                    <div id="cSessionsList" class="ctu-session-editor mb-2"></div>

                    <div id="cAjaxStatus" class="small text-secondary mb-3">
                        Khung ca hợp lệ: <strong>Sáng</strong> Tiết 1–5 &middot; <strong>Chiều</strong> Tiết 6–9 &middot; <strong>Tối</strong> Tiết 10–12 &mdash; không xếp vắt ngang tiết 5&rarr;6 hoặc 9&rarr;10.
                    </div>

                    <div>
                        <label class="form-label small fw-bold mb-1">
                            Tuần học
                        </label>
                        <div class="ctu-week-legend">
                            <span><i class="ctu-week-dot ctu-week-dot--study"></i>12 tuần dạy &amp; học</span>
                            <?php if (!empty($tetWeeks)): ?>
                                <span><i class="ctu-week-dot ctu-week-dot--tet"></i>Nghỉ Tết Nguyên đán: tuần 5–6</span>
                            <?php endif; ?>
                            <span><i class="ctu-week-dot ctu-week-dot--exam"></i>Ôn tập &amp; thi: tuần <?= min($examWeeks) ?>–<?= max($examWeeks) ?></span>
                        </div>
                        <div class="ctu-week-grid" id="cWeekGrid">
                            <?php for ($w = 1; $w <= $totalWeeks; $w++):
                                $isTet  = in_array($w, $tetWeeks, true);
                                $isExam = in_array($w, $examWeeks, true);
                                $boxCls = $isTet ? 'ctu-week-box--tet' : ($isExam ? 'ctu-week-box--exam' : '');
                            ?>
                                <label class="ctu-week-box <?= $boxCls ?>">
                                    <span class="ctu-week-box-top">
                                        <input type="checkbox" name="tuan_hoc[]" value="<?= $w ?>"
                                               onchange="scheduleAjaxCheck('c')"
                                               <?= in_array($w, $defaultWeeksArr, true) ? 'checked' : '' ?>>
                                        <span>T<?= $w ?></span>
                                    </span>
                                    <?php if ($isTet): ?>
                                        <span class="ctu-week-badge">Tết</span>
                                    <?php elseif ($isExam): ?>
                                        <span class="ctu-week-badge">Thi</span>
                                    <?php endif; ?>
                                </label>
                            <?php endfor; ?>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
                <button type="submit" class="ctu-btn ctu-btn--primary" id="cSubmitBtn">Xác nhận mở lớp</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL SỬA LỚP HỌC PHẦN -->
<div class="modal fade ctu-modal" id="modalEditClass" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <form method="POST" action="mo_lop.php?tab=da_mo&c_term=<?= urlencode($selTerm) ?>" class="modal-content" id="formEditClass">
            <input type="hidden" name="action" value="update_class">
            <input type="hidden" name="return_tab" value="da_mo">
            <input type="hidden" name="term" value="<?= e($selTerm) ?>">
            <input type="hidden" name="keep_dv" value="<?= e($selDV) ?>">
            <input type="hidden" name="keep_status" value="<?= e($selStatus) ?>">
            <input type="hidden" name="keep_q" value="<?= e($keyword) ?>">
            <input type="hidden" name="ma_lop" id="eMaLop">

            <div class="modal-header">
                <h5 class="modal-title" id="eModalTitle">Chỉnh sửa lớp học phần</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <label for="eTrangThai" class="form-label small fw-bold mb-1">Trạng thái lớp</label>
                        <select id="eTrangThai" name="trang_thai_lop" class="ctu-select w-100">
                            <option value="Dang_mo">Đang mở</option>
                            <option value="Day">Đã đầy</option>
                            <option value="Da_huy">Đã hủy</option>
                            <option value="Da_chot_diem">Đã chốt điểm</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label for="eMin" class="form-label small fw-bold mb-1">Sĩ số tối thiểu</label>
                        <input type="number" id="eMin" name="si_so_toi_thieu" class="ctu-input w-100 num" min="1" max="200" required>
                    </div>
                    <div class="col-md-4">
                        <label for="eMax" class="form-label small fw-bold mb-1">Sĩ số tối đa</label>
                        <input type="number" id="eMax" name="si_so_toi_da" class="ctu-input w-100 num" min="1" max="200" required>
                    </div>
                </div>
                <div id="eCapHint" class="small text-primary mb-3" style="display:none;"></div>

                <div class="mb-3">
                    <label for="eMaCB" class="form-label small fw-bold mb-1">
                        Giảng viên phụ trách
                    </label>
                    <select id="eMaCB" name="ma_cb" class="ctu-select w-100" required></select>
                </div>

                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="eKhongTKB" name="khong_xep_tkb" value="1" onchange="toggleTkbFields('e')">
                    <label class="form-check-label fw-semibold" for="eKhongTKB">Học phần không xếp thời khóa biểu</label>
                </div>

                <div id="eNoTkbStatus" class="small text-success fw-semibold mb-3" style="display:none;"></div>

                <div id="eTkbBox">
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <label class="form-label small fw-bold mb-0">Lịch học theo buổi trong tuần</label>
                        <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm" onclick="addSessionRow('e')">
                            + Thêm buổi học
                        </button>
                    </div>

                    <div id="eSessionsList" class="ctu-session-editor mb-2"></div>

                    <div id="eAjaxStatus" class="small text-secondary mb-3">
                        Khung ca hợp lệ: <strong>Sáng</strong> Tiết 1–5 &middot; <strong>Chiều</strong> Tiết 6–9 &middot; <strong>Tối</strong> Tiết 10–12 &mdash; không xếp vắt ngang tiết 5&rarr;6 hoặc 9&rarr;10.
                    </div>

                    <div>
                        <label class="form-label small fw-bold mb-1">
                            Tuần học
                        </label>
                        <div class="ctu-week-legend">
                            <span><i class="ctu-week-dot ctu-week-dot--study"></i>12 tuần dạy &amp; học</span>
                            <?php if (!empty($tetWeeks)): ?>
                                <span><i class="ctu-week-dot ctu-week-dot--tet"></i>Nghỉ Tết Nguyên đán: tuần 5–6</span>
                            <?php endif; ?>
                            <span><i class="ctu-week-dot ctu-week-dot--exam"></i>Ôn tập &amp; thi: tuần <?= min($examWeeks) ?>–<?= max($examWeeks) ?></span>
                        </div>
                        <div class="ctu-week-grid" id="eWeekGrid">
                            <?php for ($w = 1; $w <= $totalWeeks; $w++):
                                $isTet  = in_array($w, $tetWeeks, true);
                                $isExam = in_array($w, $examWeeks, true);
                                $boxCls = $isTet ? 'ctu-week-box--tet' : ($isExam ? 'ctu-week-box--exam' : '');
                            ?>
                                <label class="ctu-week-box <?= $boxCls ?>">
                                    <span class="ctu-week-box-top">
                                        <input type="checkbox" name="tuan_hoc[]" value="<?= $w ?>" onchange="scheduleAjaxCheck('e')">
                                        <span>T<?= $w ?></span>
                                    </span>
                                    <?php if ($isTet): ?>
                                        <span class="ctu-week-badge">Tết</span>
                                    <?php elseif ($isExam): ?>
                                        <span class="ctu-week-badge">Thi</span>
                                    <?php endif; ?>
                                </label>
                            <?php endfor; ?>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
                <button type="submit" class="ctu-btn ctu-btn--primary" id="eSubmitBtn">Lưu thay đổi</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL XÁC NHẬN MỞ LỚP TỰ ĐỘNG (>= 15 SV) -->
<?php if ($canOpenInSelectedTerm): ?>
<div class="modal fade ctu-modal" id="modalAutoOpen" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="mo_lop.php?tab=nhu_cau&d_term=<?= urlencode($selTerm) ?>" class="modal-content">
            <input type="hidden" name="action" value="auto_open_classes">
            <input type="hidden" name="term" value="<?= e($selTerm) ?>">
            <div class="modal-header">
                <h5 class="modal-title">Duyệt mở lớp tự động theo nhu cầu KHHT</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <p class="mb-2">Hệ thống sẽ tự động duyệt mở lớp học phần cho <strong><?= e($selTermDisplay) ?></strong> theo các nguyên tắc nghiệp vụ sau:</p>
                <ul class="small mb-2 ps-3">
                    <li class="mb-1"><strong>Học phần lớp thường:</strong> mở khi nhu cầu từ <strong>15 sinh viên trở lên</strong> và chưa đủ sức chứa, định mức tối đa <strong>40 sinh viên mỗi nhóm</strong>.</li>
                    <li class="mb-1"><strong>Học phần hướng dẫn cá nhân không xếp TKB</strong> (Niên luận, Luận văn tốt nghiệp): mở từ <strong>1 sinh viên trở lên</strong>, tự động tách thành nhiều nhóm nhỏ với sĩ số tối thiểu <strong>1</strong> và tối đa <strong>1–5 sinh viên/nhóm</strong> phân bổ đều cho các giảng viên cùng đơn vị quản lý.</li>
                    <li class="mb-1">Phân công giảng viên thuộc đúng đơn vị chuyên môn phụ trách học phần (Giáo dục Thể chất, GDQP &amp; An ninh, Khối Khoa học Cơ bản &amp; Ngoại ngữ và các Khoa chuyên môn CNTT&amp;TT), ưu tiên giảng viên có số lớp ít nhất và <strong>không vượt quá <?= CTU_MAX_TKB_CLASSES_PER_LECTURER ?> lớp có xếp thời khóa biểu trong học kỳ</strong>.</li>
                    <li class="mb-1">Bố trí phòng học, sân tập đúng loại hình; tự động chia <strong>2 buổi học tách ngày trong tuần</strong> (lý thuyết tại giảng đường, thực hành tại phòng máy) cho học phần có thực hành hoặc từ 4 tín chỉ trở lên; xếp ca học gọn trong buổi sáng (Tiết 1–5) hoặc buổi chiều (Tiết 6–9), không trùng lịch giảng viên và phòng học theo nhịp 12 tuần thực học chuẩn QĐ 3266/QĐ-ĐHCT.</li>
                    <li><strong>Giữ nguyên chưa mở</strong> các học phần có nhu cầu dưới 15 sinh viên (hiện có <strong><?= $countDuoiNguong ?></strong> học phần) để quản trị viên tự xem xét.</li>
                </ul>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Hủy</button>
                <button type="submit" class="ctu-btn ctu-btn--success">Thực hiện mở lớp tự động</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
const TERM_NH = <?= json_encode($selNH) ?>;
const TERM_HK = <?= json_encode($selHK) ?>;
const DEFAULT_WEEKS_FOR_TERM = <?= json_encode($defaultWeeksArr) ?>;
const API_CHECK_LICH_URL = <?= json_encode(appUrl('quan_tri/api_check_lich.php')) ?>;

const MODAL_STATE = {
    c: { ma_mon: '', exclude_ma_lop: '', preferred_cb: '', is_mentoring: false, timer: null },
    e: { ma_mon: '', exclude_ma_lop: '', preferred_cb: '', is_mentoring: false, timer: null },
};

function getValidStartPeriods(soTiet) {
    const valid = [];
    for (let t = 1; t <= 12; t++) {
        const end = t + soTiet - 1;
        if ((t >= 1 && end <= 5) || (t >= 6 && end <= 9) || (t >= 10 && end <= 12)) {
            valid.push(t);
        }
    }
    return valid;
}

function populateStartPeriodSelect(selectEl, soTiet, preferredStart) {
    const validStarts = getValidStartPeriods(soTiet);
    const target = validStarts.includes(preferredStart) ? preferredStart : validStarts[0];
    selectEl.innerHTML = '';
    validStarts.forEach(t => {
        const end = t + soTiet - 1;
        const buoi = t <= 5 ? 'Sáng' : (t <= 9 ? 'Chiều' : 'Tối');
        const opt = document.createElement('option');
        opt.value = String(t);
        opt.textContent = 'Tiết ' + t + '–' + end + ' (' + buoi + ')';
        if (t === target) opt.selected = true;
        selectEl.appendChild(opt);
    });
}

function buildSessionRowElement(prefix, index, sessionData) {
    const thu = parseInt(sessionData.thu || 2, 10);
    const soTiet = parseInt(sessionData.so_tiet || 3, 10);
    const tietBD = parseInt(sessionData.tiet_bat_dau || 1, 10);
    const kind = sessionData.kind || 'ANY';
    const label = sessionData.label || ('Buổi học ' + (index + 1));
    const preferredRoom = sessionData.ma_phong || '';

    const row = document.createElement('div');
    row.className = 'ctu-session-row';
    row.dataset.kind = kind;
    row.dataset.preferredRoom = preferredRoom;

    row.innerHTML = `
        <div class="ctu-session-row-head">
            <span class="js-session-title"></span>
            <button type="button" class="ctu-btn ctu-btn--danger-outline ctu-btn--sm js-remove-session" title="Xóa buổi học này">Xóa buổi</button>
        </div>
        <div class="row g-2">
            <div class="col-md-2">
                <label class="form-label small fw-semibold mb-1">Thứ</label>
                <select name="lich_thu[]" class="ctu-select w-100 js-thu">
                    ${[2,3,4,5,6,7].map(d => `<option value="${d}" ${d === thu ? 'selected' : ''}>Thứ ${d}</option>`).join('')}
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold mb-1">Số tiết</label>
                <select name="lich_so_tiet[]" class="ctu-select w-100 num js-so-tiet">
                    ${[2,3,4,5].map(st => `<option value="${st}" ${st === soTiet ? 'selected' : ''}>${st} tiết</option>`).join('')}
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold mb-1">Ca / Tiết học</label>
                <select name="lich_tiet_bd[]" class="ctu-select w-100 num js-tiet-bd"></select>
            </div>
            <div class="col-md-5">
                <label class="form-label small fw-semibold mb-1">Phòng học / Sân tập</label>
                <select name="lich_phong[]" class="ctu-select w-100 js-phong" required></select>
            </div>
        </div>
    `;

    row.querySelector('.js-session-title').textContent = 'Buổi ' + (index + 1) + (label ? ' · ' + label : '');
    const tietEl = row.querySelector('.js-tiet-bd');
    const soTietEl = row.querySelector('.js-so-tiet');
    const thuEl = row.querySelector('.js-thu');
    const phongEl = row.querySelector('.js-phong');
    const removeBtn = row.querySelector('.js-remove-session');

    populateStartPeriodSelect(tietEl, soTiet, tietBD);

    soTietEl.addEventListener('change', () => {
        const curT = parseInt(tietEl.value, 10) || 1;
        populateStartPeriodSelect(tietEl, parseInt(soTietEl.value, 10) || 3, curT);
        scheduleAjaxCheck(prefix);
    });
    thuEl.addEventListener('change', () => scheduleAjaxCheck(prefix));
    tietEl.addEventListener('change', () => scheduleAjaxCheck(prefix));
    phongEl.addEventListener('change', () => {
        row.dataset.preferredRoom = phongEl.value;
    });
    removeBtn.addEventListener('click', () => {
        const container = document.getElementById(prefix + 'SessionsList');
        if (container.querySelectorAll('.ctu-session-row').length > 1) {
            row.remove();
            refreshSessionHeadings(prefix);
            scheduleAjaxCheck(prefix);
        }
    });

    return row;
}

function refreshSessionHeadings(prefix) {
    const container = document.getElementById(prefix + 'SessionsList');
    const rows = container.querySelectorAll('.ctu-session-row');
    rows.forEach((row, idx) => {
        const titleEl = row.querySelector('.js-session-title');
        const oldText = titleEl.textContent || '';
        const suffix = oldText.includes('·') ? ' · ' + oldText.split('·').slice(1).join('·').trim() : '';
        titleEl.textContent = 'Buổi ' + (idx + 1) + suffix;
        const rmBtn = row.querySelector('.js-remove-session');
        rmBtn.style.display = rows.length > 1 ? 'inline-flex' : 'none';
    });
}

function renderSessionsList(prefix, sessionsArr) {
    const container = document.getElementById(prefix + 'SessionsList');
    container.innerHTML = '';
    const list = (sessionsArr && sessionsArr.length > 0)
        ? sessionsArr
        : [{ thu: 2, tiet_bat_dau: 1, so_tiet: 3, kind: 'ANY', label: 'Lý thuyết', ma_phong: '' }];

    list.forEach((s, idx) => {
        container.appendChild(buildSessionRowElement(prefix, idx, s));
    });
    refreshSessionHeadings(prefix);
}

function addSessionRow(prefix) {
    const container = document.getElementById(prefix + 'SessionsList');
    const rows = container.querySelectorAll('.ctu-session-row');
    if (rows.length >= 4) {
        return;
    }
    const usedDays = Array.from(rows).map(r => parseInt(r.querySelector('.js-thu').value, 10));
    let nextThu = 2;
    for (const cand of [4, 5, 6, 3, 7, 2]) {
        if (!usedDays.includes(cand)) {
            nextThu = cand;
            break;
        }
    }
    const nextKind = rows.length === 1 ? 'TH' : 'ANY';
    const nextLabel = rows.length === 1 ? 'Buổi thực hành / bổ sung' : 'Buổi bổ sung';
    container.appendChild(buildSessionRowElement(prefix, rows.length, {
        thu: nextThu,
        tiet_bat_dau: 6,
        so_tiet: 2,
        kind: nextKind,
        label: nextLabel,
        ma_phong: '',
    }));
    refreshSessionHeadings(prefix);
    scheduleAjaxCheck(prefix);
}

function syncTkbBoxControls(prefix) {
    const chk = document.getElementById(prefix + 'KhongTKB');
    const box = document.getElementById(prefix + 'TkbBox');
    const noTkbStatus = document.getElementById(prefix + 'NoTkbStatus');
    const hide = !!(chk && chk.checked);

    if (box) {
        box.style.display = hide ? 'none' : 'block';
        box.querySelectorAll('input, select, textarea, button').forEach(el => {
            if (hide) {
                if (el.hasAttribute('required')) {
                    el.dataset.wasRequired = '1';
                    el.removeAttribute('required');
                }
                el.disabled = true;
            } else {
                el.disabled = false;
                if (el.dataset.wasRequired === '1' || el.classList.contains('js-phong')) {
                    el.setAttribute('required', 'required');
                }
            }
        });
    }
    if (noTkbStatus) {
        noTkbStatus.style.display = hide ? 'block' : 'none';
    }
}

function toggleTkbFields(prefix) {
    syncTkbBoxControls(prefix);
    scheduleAjaxCheck(prefix);
}

function collectModalPayload(prefix) {
    const st = MODAL_STATE[prefix];
    const khongTKB = document.getElementById(prefix + 'KhongTKB').checked;
    const weeks = Array.from(document.querySelectorAll('#' + prefix + 'WeekGrid input[type="checkbox"]:checked'))
        .map(cb => parseInt(cb.value, 10))
        .sort((a, b) => a - b);

    const sessions = [];
    if (!khongTKB) {
        document.querySelectorAll('#' + prefix + 'SessionsList .ctu-session-row').forEach(row => {
            sessions.push({
                thu: parseInt(row.querySelector('.js-thu').value, 10) || 2,
                tiet_bat_dau: parseInt(row.querySelector('.js-tiet-bd').value, 10) || 1,
                so_tiet: parseInt(row.querySelector('.js-so-tiet').value, 10) || 3,
                kind: row.dataset.kind || 'ANY',
            });
        });
    }

    return {
        ma_nam_hoc: TERM_NH,
        ma_hk: TERM_HK,
        ma_mon: st.ma_mon,
        exclude_ma_lop: st.exclude_ma_lop || '',
        khong_xep_tkb: khongTKB ? 1 : 0,
        tuan_hoc: weeks.join(','),
        sessions: sessions,
    };
}

function scheduleAjaxCheck(prefix) {
    const st = MODAL_STATE[prefix];
    if (!st.ma_mon) return;
    if (st.timer) clearTimeout(st.timer);
    st.timer = setTimeout(() => runAjaxScheduleCheck(prefix), 120);
}

async function runAjaxScheduleCheck(prefix) {
    const st = MODAL_STATE[prefix];
    const statusEl = document.getElementById(prefix + 'AjaxStatus');
    const submitBtn = document.getElementById(prefix + 'SubmitBtn');
    const cbSelect = document.getElementById(prefix + 'MaCB');
    const currentSelectedCB = cbSelect.value || st.preferred_cb || '';

    statusEl.className = 'small text-secondary mb-3';
    statusEl.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1"></i>Đang kiểm tra lịch trống phòng học &amp; giảng viên...';

    try {
        const res = await fetch(API_CHECK_LICH_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(collectModalPayload(prefix)),
        });
        const data = await res.json();
        if (!data.ok) {
            statusEl.className = 'small text-danger fw-semibold mb-3';
            statusEl.textContent = data.message || 'Không thể kiểm tra lịch học.';
            return;
        }

        // 1. Cập nhật dropdown Giảng viên (hiển thị tải X/5 lớp, disabled nếu bận hoặc đủ 5/5)
        cbSelect.innerHTML = '';
        let availableGVCount = 0;
        let firstAvailableCB = '';
        let keptCurrentValid = false;

        if (data.lecturers && data.lecturers.length > 0) {
            const grp = document.createElement('optgroup');
            grp.label = 'Giảng viên thuộc ' + (data.course.ten_dv || 'đơn vị quản lý');
            data.lecturers.forEach(g => {
                const opt = document.createElement('option');
                opt.value = g.ma_cb;
                opt.textContent = g.display_text;
                if (g.disabled) {
                    opt.disabled = true;
                } else {
                    availableGVCount++;
                    if (!firstAvailableCB) firstAvailableCB = g.ma_cb;
                }
                if (currentSelectedCB && currentSelectedCB === g.ma_cb && !g.disabled) {
                    opt.selected = true;
                    keptCurrentValid = true;
                }
                grp.appendChild(opt);
            });
            cbSelect.appendChild(grp);

            if (!keptCurrentValid && firstAvailableCB) {
                cbSelect.value = firstAvailableCB;
                st.preferred_cb = firstAvailableCB;
            }
        } else {
            const opt = document.createElement('option');
            opt.value = '';
            opt.textContent = '-- Chưa có giảng viên thuộc đơn vị quản lý --';
            cbSelect.appendChild(opt);
        }

        // 2. Cập nhật dropdown Phòng học của từng buổi (chỉ khi có xếp TKB)
        const khongTKB = document.getElementById(prefix + 'KhongTKB').checked;
        const noTkbStatus = document.getElementById(prefix + 'NoTkbStatus');
        let anyRowWithoutRoom = false;

        if (!khongTKB) {
            const rows = document.querySelectorAll('#' + prefix + 'SessionsList .ctu-session-row');
            rows.forEach((row, idx) => {
                const phongEl = row.querySelector('.js-phong');
                const prevRoom = row.dataset.preferredRoom || phongEl.value || '';
                const roomList = (data.sessions_rooms && data.sessions_rooms[idx]) ? data.sessions_rooms[idx] : [];
                phongEl.innerHTML = '';

                let firstAvailRoom = '';
                let keptRoom = false;
                roomList.forEach(rm => {
                    const opt = document.createElement('option');
                    opt.value = rm.ma_phong;
                    opt.textContent = rm.display_text;
                    if (rm.disabled) {
                        opt.disabled = true;
                    } else if (!firstAvailRoom) {
                        firstAvailRoom = rm.ma_phong;
                    }
                    if (prevRoom && prevRoom === rm.ma_phong && !rm.disabled) {
                        opt.selected = true;
                        keptRoom = true;
                    }
                    phongEl.appendChild(opt);
                });

                if (!keptRoom && firstAvailRoom) {
                    phongEl.value = firstAvailRoom;
                    row.dataset.preferredRoom = firstAvailRoom;
                } else if (!firstAvailRoom) {
                    anyRowWithoutRoom = true;
                }
            });
        }
        syncTkbBoxControls(prefix);

        // 3. Hiển thị trạng thái tổng hợp
        if (khongTKB) {
            if (availableGVCount === 0) {
                if (noTkbStatus) {
                    noTkbStatus.className = 'small text-danger fw-semibold mb-3';
                    noTkbStatus.innerHTML = '<i class="fa-solid fa-triangle-exclamation me-1"></i>Chưa có giảng viên thuộc đơn vị quản lý để phân công hướng dẫn.';
                }
                submitBtn.disabled = true;
            } else {
                if (noTkbStatus) {
                    noTkbStatus.className = 'small text-success fw-semibold mb-3';
                    noTkbStatus.innerHTML = '<i class="fa-solid fa-circle-check me-1"></i>Học phần không xếp thời khóa biểu · ' + availableGVCount + ' giảng viên thuộc đơn vị sẵn sàng phân công.';
                }
                submitBtn.disabled = false;
            }
        } else if (data.internal_conflicts && data.internal_conflicts.length > 0) {
            statusEl.className = 'small text-danger fw-semibold mb-3';
            statusEl.innerHTML = '<i class="fa-solid fa-triangle-exclamation me-1"></i>' + data.internal_conflicts.join(' ');
            submitBtn.disabled = true;
        } else if (availableGVCount === 0) {
            statusEl.className = 'small text-danger fw-semibold mb-3';
            statusEl.innerHTML = '<i class="fa-solid fa-triangle-exclamation me-1"></i>Không còn giảng viên khả dụng vào khung giờ này (đều bận hoặc đã đủ định mức ' + data.max_classes + ' lớp/kỳ). Hãy đổi Thứ/Tiết học.';
            submitBtn.disabled = true;
        } else if (anyRowWithoutRoom) {
            statusEl.className = 'small text-danger fw-semibold mb-3';
            statusEl.innerHTML = '<i class="fa-solid fa-triangle-exclamation me-1"></i>Hết phòng học trống phù hợp ở ít nhất một buổi học. Vui lòng đổi Thứ hoặc Tiết học.';
            submitBtn.disabled = true;
        } else {
            statusEl.className = 'small text-success fw-semibold mb-3';
            statusEl.innerHTML = '<i class="fa-solid fa-circle-check me-1"></i>Lịch hợp lệ (' + availableGVCount + ' giảng viên khả dụng). Buổi sáng: Tiết 1–5 · Buổi chiều: Tiết 6–9 · Không vắt ngang buổi.';
            submitBtn.disabled = false;
        }
    } catch (err) {
        statusEl.className = 'small text-warning mb-3';
        statusEl.textContent = 'Không kết nối được dịch vụ kiểm tra lịch trực tiếp; hệ thống vẫn kiểm tra đầy đủ khi lưu.';
        submitBtn.disabled = false;
    }
}

function openCreateModal(info) {
    const isMent = info.is_mentoring === 1;
    MODAL_STATE.c.ma_mon = info.ma_mon;
    MODAL_STATE.c.exclude_ma_lop = '';
    MODAL_STATE.c.preferred_cb = '';
    MODAL_STATE.c.is_mentoring = isMent;

    document.getElementById('cModalTitle').textContent = 'Mở lớp: ' + info.ma_mon + ' - ' + info.ten_mon + ' · Nhu cầu: ' + info.nhu_cau + ' SV';
    document.getElementById('cMaMon').value = info.ma_mon;
    document.getElementById('cPreviewMaLop').value = info.next_malop;
    document.getElementById('cPreviewNhom').value = info.next_nhom;

    const cMin = document.getElementById('cMin');
    const cMax = document.getElementById('cMax');
    const maxCap = info.max_cap_limit || (isMent ? 5 : 200);
    cMin.min = '1';
    cMin.max = String(maxCap);
    cMin.value = String(info.suggest_min || (isMent ? 1 : 15));
    cMax.min = '1';
    cMax.max = String(maxCap);
    cMax.value = String(info.suggest_max || (isMent ? 5 : 40));

    const capHint = document.getElementById('cCapHint');
    if (capHint) {
        if (isMent) {
            capHint.style.display = 'block';
            capHint.innerHTML = '<i class="fa-solid fa-circle-info me-1"></i>Học phần hướng dẫn cá nhân không xếp TKB: sĩ số tối thiểu <strong>1</strong>, tối đa <strong>5 SV/nhóm</strong> · Gợi ý <strong>' + cMax.value + ' SV/nhóm</strong> (' + info.nhu_cau + ' SV / ' + (info.so_gv_dv || 1) + ' GV đơn vị).';
        } else {
            capHint.style.display = 'none';
            capHint.textContent = '';
        }
    }

    document.getElementById('cKhongTKB').checked = (info.khong_xep_tkb === 1 || isMent);

    document.querySelectorAll('#cWeekGrid input[type="checkbox"]').forEach(cb => {
        cb.checked = DEFAULT_WEEKS_FOR_TERM.includes(parseInt(cb.value, 10));
    });

    // Dựng sẵn 1 hoặc 2 buổi học gợi ý tách ngày theo đặc thù CTU
    const plan = Array.isArray(info.plan) && info.plan.length > 0
        ? info.plan
        : [{ kind: 'LT', label: 'Lý thuyết', so_tiet: (info.so_tc <= 1 ? 2 : (info.so_tc === 2 ? 3 : 4)) }];

    const defaultDays = [2, 5, 3, 6];
    const defaultStarts = [1, 6, 1, 6];
    const initSessions = plan.map((p, idx) => ({
        thu: defaultDays[idx % defaultDays.length],
        tiet_bat_dau: defaultStarts[idx % defaultStarts.length],
        so_tiet: p.so_tiet || 3,
        kind: p.kind || 'ANY',
        label: p.label || ('Buổi ' + (idx + 1)),
        ma_phong: '',
    }));

    renderSessionsList('c', initSessions);
    toggleTkbFields('c');
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalCreateClass')).show();
}

function openEditModal(info) {
    const isMent = info.is_mentoring === 1;
    MODAL_STATE.e.ma_mon = info.ma_mon;
    MODAL_STATE.e.exclude_ma_lop = info.ma_lop;
    MODAL_STATE.e.preferred_cb = info.ma_cb || '';
    MODAL_STATE.e.is_mentoring = isMent;

    document.getElementById('eModalTitle').textContent = 'Chỉnh sửa lớp [' + info.ma_lop + '] - ' + info.ten_mon;
    document.getElementById('eMaLop').value = info.ma_lop;
    document.getElementById('eTrangThai').value = info.trang_thai_lop;

    const eMin = document.getElementById('eMin');
    const eMax = document.getElementById('eMax');
    const maxCap = isMent ? 5 : 200;
    eMin.min = '1';
    eMin.max = String(maxCap);
    eMin.value = String(info.si_so_toi_thieu);
    eMax.min = '1';
    eMax.max = String(maxCap);
    eMax.value = String(info.si_so_toi_da);

    const eCapHint = document.getElementById('eCapHint');
    if (eCapHint) {
        if (isMent) {
            eCapHint.style.display = 'block';
            eCapHint.innerHTML = '<i class="fa-solid fa-circle-info me-1"></i>Học phần hướng dẫn cá nhân không xếp TKB: giới hạn sĩ số tối đa <strong>5 SV/nhóm</strong>.';
        } else {
            eCapHint.style.display = 'none';
            eCapHint.textContent = '';
        }
    }

    document.getElementById('eKhongTKB').checked = (info.khong_xep_tkb === 1);

    const activeWeeks = (info.tuan_hoc || '').split(',').map(s => parseInt(s.trim(), 10));
    document.querySelectorAll('#eWeekGrid input[type="checkbox"]').forEach(cb => {
        cb.checked = activeWeeks.includes(parseInt(cb.value, 10));
    });

    const existingSessions = Array.isArray(info.sessions) && info.sessions.length > 0
        ? info.sessions.map((s, idx) => ({
            thu: s.thu,
            tiet_bat_dau: s.tiet_bat_dau,
            so_tiet: s.so_tiet,
            ma_phong: s.ma_phong,
            kind: (s.ma_phong && (/^TH\d{2}DI$/i.test(s.ma_phong) || s.ma_phong.endsWith('/GDTC'))) ? 'TH' : 'LT',
            label: (s.ma_phong && /^TH\d{2}DI$/i.test(s.ma_phong)) ? 'Thực hành tin học (Phòng máy DI)' : ('Buổi học ' + (idx + 1)),
        }))
        : [{ thu: 2, tiet_bat_dau: 1, so_tiet: 3, kind: 'LT', label: 'Buổi học 1', ma_phong: '' }];

    renderSessionsList('e', existingSessions);
    toggleTkbFields('e');
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalEditClass')).show();
}

['c', 'e'].forEach(prefix => {
    const form = document.getElementById(prefix === 'c' ? 'formCreateClass' : 'formEditClass');
    if (!form) return;
    form.addEventListener('submit', function (evt) {
        syncTkbBoxControls(prefix);
        const minVal = parseInt(document.getElementById(prefix + 'Min').value, 10) || 1;
        const maxVal = parseInt(document.getElementById(prefix + 'Max').value, 10) || 1;
        if (maxVal < minVal) {
            evt.preventDefault();
            alert('Sĩ số tối đa phải lớn hơn hoặc bằng sĩ số tối thiểu.');
            return;
        }
        if (MODAL_STATE[prefix].is_mentoring && maxVal > 5) {
            evt.preventDefault();
            alert('Học phần hướng dẫn cá nhân không xếp TKB (Niên luận / Luận văn) chỉ cho phép sĩ số tối đa 5 sinh viên/nhóm.');
        }
    });
});
</script>

<?php renderLayoutFooter(); ?>
