<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/qr_svg.php';

$user = requireRole(['SINH_VIEN']);
$maSV = $user['username'];

// ============================================================================
// 1. NẠP HỒ SƠ SINH VIÊN, HỌC KỲ ĐỘNG & QUY ĐỊNH ĐĂNG KÝ
// ============================================================================
$stSV = $pdo->prepare("
    SELECT sv.*, n.Ten_nganh, n.Khoi_nganh, n.Tong_tin_chi, dv.Ten_DV, dv.Nhom_khoa
    FROM SINH_VIEN sv
    JOIN NGANH_DAO_TAO n ON sv.Ma_nganh = n.Ma_nganh
    JOIN DON_VI dv ON n.Ma_DV = dv.Ma_DV
    WHERE sv.Ma_SV = :sv
    LIMIT 1
");
$stSV->execute(['sv' => $maSV]);
$sv = $stSV->fetch();

if (!$sv) {
    renderLayoutHeader($pdo, 'sinh_vien', 'Đăng ký học phần', 'dang_ky');
    echo '<div class="ctu-alert ctu-alert--danger">Không tìm thấy hồ sơ sinh viên.</div>';
    renderLayoutFooter();
    exit;
}

$studySem = getCurrentStudySemester($pdo);
$regSem   = getActiveRegistrationSemester($pdo);

if (!$regSem) {
    renderLayoutHeader($pdo, 'sinh_vien', 'Đăng ký học phần', 'dang_ky');
    echo '<div class="ctu-alert ctu-alert--warning">Hệ thống chưa thiết lập học kỳ đăng ký học phần.</div>';
    renderLayoutFooter();
    exit;
}

$regNH    = $regSem['Ma_nam_hoc'];
$regHK    = $regSem['Ma_HK'];
$regTenNH = $regSem['Ten_nam_hoc'];
$regTenHK = $regSem['Ten_HK'];
$regKey   = $regNH . '|' . $regHK;

$regWeekMeta = getSemesterWeekMeta($regHK);
$rules       = getRegistrationRules($pdo, $regNH, $regHK);
$isCanhBao   = ($sv['Trang_thai_hoc'] === 'Canh_bao');
$creditCap   = $isCanhBao ? (int)$rules['Tin_chi_toi_da_canh_bao'] : (int)$rules['Tin_chi_toi_da'];

$dkhpPeriod = isPeriodOpen($pdo, 'DANG_KY_HOC_PHAN', $regNH, $regHK, $sv['Ma_khoa'], (int)$sv['Nhom_khoa']);
$rutPeriod  = isPeriodOpen($pdo, 'RUT_HOC_PHAN', $regNH, $regHK, $sv['Ma_khoa'], (int)$sv['Nhom_khoa']);

$isDkhpOpen = (bool)$dkhpPeriod['is_open'];
$isRutOpen  = (bool)$rutPeriod['is_open'];

// Mã KHHT cá nhân
$stKH = $pdo->prepare("SELECT Ma_KH FROM KE_HOACH_HOC_TAP WHERE Ma_SV = :sv LIMIT 1");
$stKH->execute(['sv' => $maSV]);
$maKH = (string)($stKH->fetchColumn() ?: '');

// Danh sách Năm học & Học kỳ dùng chung cho các bộ lọc
$allYears = $pdo->query("SELECT Ma_nam_hoc, Ten_nam_hoc, Nam_bat_dau FROM NAM_HOC ORDER BY Nam_bat_dau DESC")->fetchAll();
$allHKNHRows = $pdo->query("
    SELECT h.Ma_nam_hoc, nh.Ten_nam_hoc, nh.Nam_bat_dau, h.Ma_HK, hk.Ten_HK, hk.Thu_tu,
           h.Ngay_bat_dau, h.Ngay_ket_thuc, h.Trang_thai
    FROM HOC_KY_NAM_HOC h
    JOIN NAM_HOC nh ON h.Ma_nam_hoc = nh.Ma_nam_hoc
    JOIN HOC_KY hk ON h.Ma_HK = hk.Ma_HK
    ORDER BY nh.Nam_bat_dau DESC, hk.Thu_tu DESC
")->fetchAll();
$hknhMap = [];
foreach ($allHKNHRows as $row) {
    $hknhMap[$row['Ma_nam_hoc'] . '|' . $row['Ma_HK']] = $row;
}

// Khởi tạo mảng lưu môn ngoài KHHT tạm thêm trong phiên
if (!isset($_SESSION['dkhp_extra_courses'][$regKey]) || !is_array($_SESSION['dkhp_extra_courses'][$regKey])) {
    $_SESSION['dkhp_extra_courses'][$regKey] = [];
}

// Tab hiện hành (6 tab chuẩn dkmhfe)
$validTabs = ['quy_dinh', 'danh_muc', 'dang_ky', 'tkb', 'hoc_phi', 'rut_hp'];
$activeTab = (string)($_REQUEST['tab'] ?? 'quy_dinh');
if (!in_array($activeTab, $validTabs, true)) {
    $activeTab = 'quy_dinh';
}

// ============================================================================
// 2. HÀM TIỆN ÍCH NỘI BỘ (CHỐNG TRÙNG TKB, HIỂN THỊ MA TRẬN TUẦN ĐỘNG 15/17)
// ============================================================================
function dkhpWeeksOverlap(?string $w1, ?string $w2): bool
{
    $a1 = array_filter(array_map('intval', explode(',', (string)$w1)));
    $a2 = array_filter(array_map('intval', explode(',', (string)$w2)));
    if (empty($a1) || empty($a2)) {
        return true;
    }
    return count(array_intersect($a1, $a2)) > 0;
}

function dkhpPeriodsOverlap(int $s1, int $len1, int $s2, int $len2): bool
{
    return max($s1, $s2) <= min($s1 + $len1 - 1, $s2 + $len2 - 1);
}

/**
 * Render tiêu đề lưới tuần động (1..15 cho HK1/HK3, 1..17 cho HK2).
 */
function renderWeekMatrixHeader(array $weekMeta): string
{
    $total = (int)$weekMeta['total_weeks'];
    $tet   = $weekMeta['tet_weeks'];
    $exam  = $weekMeta['exam_weeks'];
    $html  = '<div class="ctu-wk-matrix" title="' . e($weekMeta['label']) . '">';
    for ($w = 1; $w <= $total; $w++) {
        $cls = in_array($w, $tet, true)
            ? 'ctu-wk-cell--tet'
            : (in_array($w, $exam, true) ? 'ctu-wk-cell--exam' : 'ctu-wk-cell--hdr');
        $html .= '<span class="ctu-wk-cell ' . $cls . '">' . $w . '</span>';
    }
    $html .= '</div>';
    return $html;
}

/**
 * Render dòng lưới tuần động đánh dấu 'x' vào các tuần học, làm mờ tuần nghỉ Tết và ôn/thi.
 */
function renderWeekMatrixRow(?string $tuanHoc, array $weekMeta): string
{
    $total   = (int)$weekMeta['total_weeks'];
    $tet     = $weekMeta['tet_weeks'];
    $exam    = $weekMeta['exam_weeks'];
    $active  = array_filter(array_map('intval', explode(',', (string)$tuanHoc)));
    $html    = '<div class="ctu-wk-matrix" title="Tuần học: ' . e($tuanHoc ?: $weekMeta['study_weeks']) . '">';
    for ($w = 1; $w <= $total; $w++) {
        $isOn   = in_array($w, $active, true);
        $isTet  = in_array($w, $tet, true);
        $isExam = in_array($w, $exam, true);
        if ($isOn) {
            $cls = 'ctu-wk-cell--on';
            $txt = 'x';
            $tip = "Tuần {$w}: Dạy và học";
        } elseif ($isTet) {
            $cls = 'ctu-wk-cell--tet';
            $txt = '–';
            $tip = "Tuần {$w}: Nghỉ Tết Nguyên đán";
        } elseif ($isExam) {
            $cls = 'ctu-wk-cell--exam';
            $txt = '';
            $tip = "Tuần {$w}: Ôn tập & Thi";
        } else {
            $cls = '';
            $txt = '';
            $tip = "Tuần {$w}";
        }
        $html .= '<span class="ctu-wk-cell ' . $cls . '" title="' . e($tip) . '">' . $txt . '</span>';
    }
    $html .= '</div>';
    return $html;
}

/**
 * Lấy hoặc tạo phiếu DANG_KY_HOC_PHAN cho sinh viên ở kỳ mở ĐKHP.
 */
function ensureRegistrationSlip(PDO $pdo, string $maSV, string $maNH, string $maHK): string
{
    $st = $pdo->prepare("SELECT Ma_phieu FROM DANG_KY_HOC_PHAN WHERE Ma_SV = :sv AND Ma_nam_hoc = :nh AND Ma_HK = :hk LIMIT 1");
    $st->execute(['sv' => $maSV, 'nh' => $maNH, 'hk' => $maHK]);
    $existing = $st->fetchColumn();
    if ($existing) {
        return (string)$existing;
    }

    $yy = substr($maNH, 2, 2);
    $hkNum = substr($maHK, 2, 1);
    $maPhieu = sprintf('PH%s%s_%s', $yy, $hkNum, $maSV);
    $pdo->prepare("
        INSERT INTO DANG_KY_HOC_PHAN (Ma_phieu, Ma_SV, Ma_nam_hoc, Ma_HK, Thoi_gian_cap_nhat)
        VALUES (:mp, :sv, :nh, :hk, NOW())
    ")->execute(['mp' => $maPhieu, 'sv' => $maSV, 'nh' => $maNH, 'hk' => $maHK]);

    return $maPhieu;
}

// ============================================================================
// 3. XỬ LÝ CÁC THAO TÁC POST (CHỌN NHÓM, THÊM MÔN NGOÀI KHHT, ĐĂNG KÝ, HỦY, RÚT HP)
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    // --- 3a. Thêm mã học phần ngoài KHHT vào danh sách chọn đăng ký ---
    if ($action === 'add_outside_course') {
        $maMon = strtoupper(trim((string)($_POST['ma_mon'] ?? '')));
        if (!$isDkhpOpen) {
            setFlash('danger', 'Ngoài thời gian đăng ký học phần: ' . $dkhpPeriod['message']);
        } elseif ($maMon === '') {
            setFlash('warning', 'Vui lòng nhập mã học phần cần thêm.');
        } else {
            $stM = $pdo->prepare("SELECT Ma_mon, Ten_mon FROM MON_HOC WHERE Ma_mon = :m LIMIT 1");
            $stM->execute(['m' => $maMon]);
            $mRow = $stM->fetch();
            if (!$mRow) {
                setFlash('danger', "Không tìm thấy mã học phần [{$maMon}] trong hệ thống.");
            } else {
                $stHasOpen = $pdo->prepare("
                    SELECT COUNT(*) FROM LOP_HOC_PHAN
                    WHERE Ma_nam_hoc = :nh AND Ma_HK = :hk AND Ma_mon = :m AND Trang_thai_lop <> 'Da_huy'
                ");
                $stHasOpen->execute(['nh' => $regNH, 'hk' => $regHK, 'm' => $maMon]);
                if ((int)$stHasOpen->fetchColumn() === 0) {
                    setFlash('warning', "Học phần [{$maMon} – {$mRow['Ten_mon']}] hiện chưa có lớp mở trong {$regTenHK} · {$regTenNH}.");
                } else {
                    if (!in_array($maMon, $_SESSION['dkhp_extra_courses'][$regKey], true)) {
                        $_SESSION['dkhp_extra_courses'][$regKey][] = $maMon;
                    }
                    setFlash('info', "Đã đưa học phần ngoài KHHT [{$maMon} – {$mRow['Ten_mon']}] vào danh sách. Hãy chọn nhóm lớp rồi nhấn Đăng ký.");
                }
            }
        }
        header('Location: ' . appUrl('sinh_vien/dang_ky.php?tab=dang_ky'));
        exit;
    }

    // --- 3b. Chọn / đổi nhóm lớp học phần (lưu trạng thái Cho_dang_ky) ---
    if ($action === 'select_group') {
        $maMon = strtoupper(trim((string)($_POST['ma_mon'] ?? '')));
        $maLop = trim((string)($_POST['ma_lop'] ?? ''));

        if (!$isDkhpOpen) {
            setFlash('danger', 'Ngoài thời gian đăng ký học phần: ' . $dkhpPeriod['message']);
            header('Location: ' . appUrl('sinh_vien/dang_ky.php?tab=dang_ky'));
            exit;
        }

        try {
            $pdo->beginTransaction();
            $maPhieu = ensureRegistrationSlip($pdo, $maSV, $regNH, $regHK);

            // Xóa các lựa chọn Cho_dang_ky cũ của môn này (giữ nguyên Da_dang_ky nếu đang đổi nhóm)
            $pdo->prepare("
                DELETE ct FROM CHI_TIET_DANG_KY ct
                JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
                WHERE ct.Ma_phieu = :mp AND l.Ma_mon = :mon AND ct.Trang_thai_DK = 'Cho_dang_ky'
            ")->execute(['mp' => $maPhieu, 'mon' => $maMon]);

            if ($maLop !== '') {
                // Kiểm tra chặn đăng ký học cải thiện môn đã đạt điểm A hoặc Miễn (M)
                $stBlockAM = $pdo->prepare("
                    SELECT ct.Diem_chu, ct.Diem_he_4, ct.La_diem_mien, ct.Trang_thai_qua_mon
                    FROM CHI_TIET_DANG_KY ct
                    JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
                    JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
                    WHERE dk.Ma_SV = :sv AND l.Ma_mon = :mon
                      AND ct.Trang_thai_DK = 'Da_dang_ky'
                      AND (
                          ct.La_diem_mien = 1
                          OR ct.Trang_thai_qua_mon = 'Mien'
                          OR ct.Diem_chu IN ('A', 'M')
                          OR ct.Diem_he_4 >= 4.0
                      )
                    LIMIT 1
                ");
                $stBlockAM->execute(['sv' => $maSV, 'mon' => $maMon]);
                if ($blk = $stBlockAM->fetch()) {
                    $lyDo = ((int)$blk['La_diem_mien'] === 1 || $blk['Diem_chu'] === 'M' || $blk['Trang_thai_qua_mon'] === 'Mien')
                        ? 'đã được Miễn (M)'
                        : 'đã đạt điểm A';
                    throw new RuntimeException("Không thể đăng ký học cải thiện môn [{$maMon}] vì bạn {$lyDo} (theo quy chế ĐHCT chỉ được cải thiện từ B+ trở xuống hoặc học lại điểm F).");
                }

                $stLop = $pdo->prepare("
                    SELECT l.Ma_lop, l.Ma_nhom, l.Ma_mon, l.Si_so_hien_tai, l.Si_so_toi_da, l.Trang_thai_lop, m.Ten_mon
                    FROM LOP_HOC_PHAN l
                    JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
                    WHERE l.Ma_lop = :ml AND l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk AND l.Ma_mon = :mon
                    LIMIT 1
                ");
                $stLop->execute(['ml' => $maLop, 'nh' => $regNH, 'hk' => $regHK, 'mon' => $maMon]);
                $lop = $stLop->fetch();

                if (!$lop || $lop['Trang_thai_lop'] === 'Da_huy') {
                    throw new RuntimeException("Lớp học phần [{$maLop}] không tồn tại hoặc đã bị hủy.");
                }

                // Kiểm tra sinh viên đã đăng ký chính thức đúng lớp này chưa
                $stSame = $pdo->prepare("
                    SELECT Trang_thai_DK FROM CHI_TIET_DANG_KY
                    WHERE Ma_phieu = :mp AND Ma_lop = :ml
                    LIMIT 1
                ");
                $stSame->execute(['mp' => $maPhieu, 'ml' => $maLop]);
                $existingState = $stSame->fetchColumn();

                if ($existingState === 'Da_dang_ky') {
                    // Đã đăng ký đúng nhóm này rồi — chỉ xóa chờ đổi nhóm nếu có
                    setFlash('info', "Bạn đã đăng ký chính thức nhóm {$lop['Ma_nhom']} ({$maLop}).");
                } else {
                    if ((int)$lop['Si_so_hien_tai'] >= (int)$lop['Si_so_toi_da']) {
                        throw new RuntimeException("Lớp [{$maLop}] (Nhóm {$lop['Ma_nhom']}) đã hết chỗ ({$lop['Si_so_hien_tai']}/{$lop['Si_so_toi_da']}).");
                    }
                    $pdo->prepare("
                        INSERT INTO CHI_TIET_DANG_KY (Ma_phieu, Ma_lop, Trang_thai_DK, Trang_thai_qua_mon, Thoi_gian_DK)
                        VALUES (:mp, :ml, 'Cho_dang_ky', 'Dang_hoc', NOW())
                        ON DUPLICATE KEY UPDATE Trang_thai_DK = 'Cho_dang_ky', Trang_thai_qua_mon = 'Dang_hoc', Thoi_gian_DK = NOW()
                    ")->execute(['mp' => $maPhieu, 'ml' => $maLop]);
                    setFlash('info', "Đã chọn nhóm {$lop['Ma_nhom']} [{$maLop} – {$lop['Ten_mon']}] (chờ xác nhận). Nhấn nút Đăng ký để lưu chính thức.");
                }
            } else {
                setFlash('info', "Đã bỏ chọn tạm nhóm lớp cho môn {$maMon}.");
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            setFlash('danger', $e->getMessage());
        }
        header('Location: ' . appUrl('sinh_vien/dang_ky.php?tab=dang_ky'));
        exit;
    }

    // --- 3c. Xóa lựa chọn / hủy đăng ký 1 môn trong thời gian mở đợt ĐKHP ---
    if ($action === 'remove_course_reg') {
        $maMon = strtoupper(trim((string)($_POST['ma_mon'] ?? '')));

        if (!$isDkhpOpen) {
            setFlash('danger', 'Đã ngoài thời gian đăng ký học phần nên không thể hủy đăng ký tại đây.');
            header('Location: ' . appUrl('sinh_vien/dang_ky.php?tab=dang_ky'));
            exit;
        }

        // Xóa khỏi danh sách ngoài KHHT của session (nếu có)
        $_SESSION['dkhp_extra_courses'][$regKey] = array_values(array_filter(
            $_SESSION['dkhp_extra_courses'][$regKey],
            fn($c) => $c !== $maMon
        ));

        try {
            $pdo->beginTransaction();
            $stSlip = $pdo->prepare("SELECT Ma_phieu FROM DANG_KY_HOC_PHAN WHERE Ma_SV = :sv AND Ma_nam_hoc = :nh AND Ma_HK = :hk LIMIT 1");
            $stSlip->execute(['sv' => $maSV, 'nh' => $regNH, 'hk' => $regHK]);
            $maPhieu = $stSlip->fetchColumn();

            if ($maPhieu) {
                $stItems = $pdo->prepare("
                    SELECT ct.Ma_lop, ct.Trang_thai_DK
                    FROM CHI_TIET_DANG_KY ct
                    JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
                    WHERE ct.Ma_phieu = :mp AND l.Ma_mon = :mon AND ct.Trang_thai_DK IN ('Cho_dang_ky', 'Da_dang_ky')
                ");
                $stItems->execute(['mp' => $maPhieu, 'mon' => $maMon]);
                $items = $stItems->fetchAll();

                foreach ($items as $it) {
                    if ($it['Trang_thai_DK'] === 'Da_dang_ky') {
                        // Khóa dòng LOP_HOC_PHAN và giảm sĩ số chính xác
                        $stLock = $pdo->prepare("SELECT Si_so_hien_tai, Si_so_toi_da, Trang_thai_lop FROM LOP_HOC_PHAN WHERE Ma_lop = :ml FOR UPDATE");
                        $stLock->execute(['ml' => $it['Ma_lop']]);
                        $lRow = $stLock->fetch();
                        if ($lRow) {
                            $newSiSo = max(0, (int)$lRow['Si_so_hien_tai'] - 1);
                            $newTT = ($lRow['Trang_thai_lop'] === 'Day' && $newSiSo < (int)$lRow['Si_so_toi_da'])
                                ? 'Dang_mo'
                                : $lRow['Trang_thai_lop'];
                            $pdo->prepare("UPDATE LOP_HOC_PHAN SET Si_so_hien_tai = :ss, Trang_thai_lop = :tt WHERE Ma_lop = :ml")
                                ->execute(['ss' => $newSiSo, 'tt' => $newTT, 'ml' => $it['Ma_lop']]);
                        }
                    }
                    $pdo->prepare("DELETE FROM CHI_TIET_DANG_KY WHERE Ma_phieu = :mp AND Ma_lop = :ml")
                        ->execute(['mp' => $maPhieu, 'ml' => $it['Ma_lop']]);
                }

                $pdo->prepare("UPDATE DANG_KY_HOC_PHAN SET Thoi_gian_cap_nhat = NOW() WHERE Ma_phieu = :mp")
                    ->execute(['mp' => $maPhieu]);
            }

            $pdo->commit();
            setFlash('success', "Đã hủy chọn / hủy đăng ký học phần [{$maMon}] trong {$regTenHK} · {$regTenNH}.");
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            setFlash('danger', 'Lỗi khi hủy học phần: ' . $e->getMessage());
        }
        header('Location: ' . appUrl('sinh_vien/dang_ky.php?tab=dang_ky'));
        exit;
    }

    // --- 3d. XÁC NHẬN ĐĂNG KÝ ĐỒNG LOẠT (PDO TRANSACTION + SELECT ... FOR UPDATE) ---
    if ($action === 'confirm_register') {
        if (!$isDkhpOpen) {
            setFlash('danger', 'Ngoài thời gian đăng ký học phần: ' . $dkhpPeriod['message']);
            header('Location: ' . appUrl('sinh_vien/dang_ky.php?tab=dang_ky'));
            exit;
        }

        try {
            $pdo->beginTransaction();

            $stSlip = $pdo->prepare("SELECT Ma_phieu FROM DANG_KY_HOC_PHAN WHERE Ma_SV = :sv AND Ma_nam_hoc = :nh AND Ma_HK = :hk LIMIT 1");
            $stSlip->execute(['sv' => $maSV, 'nh' => $regNH, 'hk' => $regHK]);
            $maPhieu = $stSlip->fetchColumn();
            if (!$maPhieu) {
                throw new RuntimeException('Chưa có học phần nào đang ở trạng thái chờ đăng ký.');
            }
            $maPhieu = (string)$maPhieu;

            // Lấy toàn bộ bản ghi Cho_dang_ky & Da_dang_ky của phiếu hiện tại
            $stCur = $pdo->prepare("
                SELECT ct.Ma_lop, ct.Trang_thai_DK,
                       l.Ma_mon, l.Ma_nhom, l.Khong_xep_TKB, l.Tuan_hoc,
                       m.Ten_mon, m.So_tin_chi
                FROM CHI_TIET_DANG_KY ct
                JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
                JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
                WHERE ct.Ma_phieu = :mp AND ct.Trang_thai_DK IN ('Cho_dang_ky', 'Da_dang_ky')
                ORDER BY ct.Ma_lop ASC
            ");
            $stCur->execute(['mp' => $maPhieu]);
            $curRows = $stCur->fetchAll();

            $pendingRows    = [];
            $registeredRows = [];
            foreach ($curRows as $cr) {
                if ($cr['Trang_thai_DK'] === 'Cho_dang_ky') {
                    $pendingRows[] = $cr;
                } else {
                    $registeredRows[] = $cr;
                }
            }

            if (empty($pendingRows)) {
                throw new RuntimeException('Không có học phần nào ở trạng thái "Chờ đăng ký" để xác nhận.');
            }

            // Các môn đang đổi nhóm (có cả Da_dang_ky cũ và Cho_dang_ky mới)
            $pendingCoursesSet = [];
            foreach ($pendingRows as $pr) {
                $pendingCoursesSet[$pr['Ma_mon']] = true;
            }
            $replacedOldRows  = [];
            $survivingRegRows = [];
            foreach ($registeredRows as $rr) {
                if (isset($pendingCoursesSet[$rr['Ma_mon']])) {
                    $replacedOldRows[] = $rr;
                } else {
                    $survivingRegRows[] = $rr;
                }
            }

            // Khóa tất cả dòng LOP_HOC_PHAN liên quan theo thứ tự Ma_lop ASC để tránh deadlock
            $lockLopIds = array_values(array_unique(array_merge(
                array_column($pendingRows, 'Ma_lop'),
                array_column($replacedOldRows, 'Ma_lop')
            )));
            sort($lockLopIds);

            $lockedClasses = [];
            $stLock = $pdo->prepare("
                SELECT Ma_lop, Ma_mon, Ma_nhom, Si_so_hien_tai, Si_so_toi_da, Khong_xep_TKB, Tuan_hoc, Trang_thai_lop
                FROM LOP_HOC_PHAN
                WHERE Ma_lop = :ml
                FOR UPDATE
            ");
            foreach ($lockLopIds as $lid) {
                $stLock->execute(['ml' => $lid]);
                $lockedClasses[$lid] = $stLock->fetch();
            }

            $errors = [];

            // Bước kiểm tra 1: Còn chỗ & chưa bị hủy
            foreach ($pendingRows as $pr) {
                $lc = $lockedClasses[$pr['Ma_lop']] ?? null;
                if (!$lc || $lc['Trang_thai_lop'] === 'Da_huy') {
                    $errors[] = "Lớp [{$pr['Ma_lop']}] ({$pr['Ma_mon']}) không tồn tại hoặc đã bị hủy.";
                } elseif ((int)$lc['Si_so_hien_tai'] >= (int)$lc['Si_so_toi_da']) {
                    $errors[] = "Lớp [{$pr['Ma_lop']}] ({$pr['Ma_mon']} - Nhóm {$pr['Ma_nhom']}) đã hết chỗ ({$lc['Si_so_hien_tai']}/{$lc['Si_so_toi_da']}).";
                }
            }

            // Bước kiểm tra 2: Tổng tín chỉ không vượt trần (20 TC / 14 TC cảnh báo)
            $totalEffectiveTC = 0;
            foreach ($survivingRegRows as $sr) {
                $totalEffectiveTC += (int)$sr['So_tin_chi'];
            }
            foreach ($pendingRows as $pr) {
                $totalEffectiveTC += (int)$pr['So_tin_chi'];
            }
            if ($totalEffectiveTC > $creditCap) {
                $errors[] = "Tổng số tín chỉ đăng ký ({$totalEffectiveTC} TC) vượt quá định mức tối đa cho phép ({$creditCap} TC/học kỳ).";
            }

            // Bước kiểm tra 2b: Chặn học cải thiện môn đã đạt A hoặc đã Miễn (M)
            $stHistAll = $pdo->prepare("
                SELECT l.Ma_mon, l.Ma_nam_hoc, l.Ma_HK,
                       ct.Trang_thai_qua_mon, ct.Diem_chu, ct.Diem_he_4, ct.La_diem_mien
                FROM CHI_TIET_DANG_KY ct
                JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
                JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
                WHERE dk.Ma_SV = :sv
                  AND ct.Trang_thai_DK = 'Da_dang_ky'
                  AND ct.Trang_thai_qua_mon <> 'Rut_HP'
            ");
            $stHistAll->execute(['sv' => $maSV]);
            $studyNHCur = $studySem['Ma_nam_hoc'] ?? '';
            $studyHKCur = $studySem['Ma_HK'] ?? '';

            $blockedAM = [];             // Ma_mon => 'A' | 'M'
            $tienQuyetValidSet = [];     // Dat, Mien, HOẶC đang học ở kỳ hiện hành (chưa rút)
            $hocTruocValidSet  = [];     // Đã học ở kỳ trước hoặc đang học kỳ hiện hành (chưa rút)

            foreach ($stHistAll->fetchAll() as $p) {
                $mCode = $p['Ma_mon'];
                $isInRegTerm = ($p['Ma_nam_hoc'] === $regNH && $p['Ma_HK'] === $regHK);
                $isInStudyTerm = ($p['Ma_nam_hoc'] === $studyNHCur && $p['Ma_HK'] === $studyHKCur);
                $isMien = ((int)$p['La_diem_mien'] === 1 || $p['Trang_thai_qua_mon'] === 'Mien' || $p['Diem_chu'] === 'M');
                $isGradeA = (!$isMien && ($p['Diem_chu'] === 'A' || ($p['Diem_he_4'] !== null && (float)$p['Diem_he_4'] >= 4.0)));

                if ($isMien) {
                    $blockedAM[$mCode] = 'M';
                    $tienQuyetValidSet[$mCode] = true;
                    $hocTruocValidSet[$mCode]  = true;
                } elseif ($isGradeA) {
                    $blockedAM[$mCode] = 'A';
                    $tienQuyetValidSet[$mCode] = true;
                    $hocTruocValidSet[$mCode]  = true;
                } elseif ($p['Trang_thai_qua_mon'] === 'Dat') {
                    $tienQuyetValidSet[$mCode] = true;
                    $hocTruocValidSet[$mCode]  = true;
                } elseif ($p['Trang_thai_qua_mon'] === 'Dang_hoc' && $isInStudyTerm) {
                    // Đang theo học ở học kỳ hiện hành (VD HK1 2026-2027) -> đủ điều kiện nối tiếp Tiên quyết & Học trước
                    $tienQuyetValidSet[$mCode] = true;
                    $hocTruocValidSet[$mCode]  = true;
                } elseif (!$isInRegTerm && $p['Trang_thai_qua_mon'] === 'Khong_dat') {
                    // Đã từng học ở kỳ trước (dù chưa đạt) -> đạt điều kiện Học trước
                    $hocTruocValidSet[$mCode] = true;
                }
            }

            foreach ($pendingRows as $pr) {
                if (isset($blockedAM[$pr['Ma_mon']])) {
                    $lyDo = $blockedAM[$pr['Ma_mon']] === 'M' ? 'đã được Miễn (M)' : 'đã đạt điểm A';
                    $errors[] = "Học phần {$pr['Ma_mon']} ({$pr['Ten_mon']}) {$lyDo}, không được phép đăng ký học cải thiện.";
                }
            }

            // Bước kiểm tra 3: Hoàn thiện 3 loại ràng buộc học phần (Tien_quyet, Hoc_truoc, Song_hanh)
            if ((int)$rules['Kiem_tra_tien_quyet'] === 1) {
                $coEnrolledSet = [];
                foreach (array_merge($survivingRegRows, $pendingRows) as $er) {
                    $coEnrolledSet[$er['Ma_mon']] = true;
                }

                $stPrereq = $pdo->prepare("
                    SELECT y.Ma_mon_tien_quyet, y.Loai_rang_buoc, m.Ten_mon AS Ten_mon_TQ
                    FROM YEU_CAU_TIEN_QUYET y
                    JOIN MON_HOC m ON y.Ma_mon_tien_quyet = m.Ma_mon
                    WHERE y.Ma_mon = :mon
                ");
                foreach ($pendingRows as $pr) {
                    $stPrereq->execute(['mon' => $pr['Ma_mon']]);
                    foreach ($stPrereq->fetchAll() as $rq) {
                        $tqCode = $rq['Ma_mon_tien_quyet'];
                        if ($rq['Loai_rang_buoc'] === 'Tien_quyet' && !isset($tienQuyetValidSet[$tqCode])) {
                            $errors[] = "Học phần {$pr['Ma_mon']} ({$pr['Ten_mon']}) yêu cầu đã ĐẠT/MIỄN hoặc đang học ở kỳ hiện hành môn tiên quyết {$tqCode} ({$rq['Ten_mon_TQ']}).";
                        } elseif ($rq['Loai_rang_buoc'] === 'Hoc_truoc' && !isset($hocTruocValidSet[$tqCode])) {
                            $errors[] = "Học phần {$pr['Ma_mon']} yêu cầu phải học trước môn {$tqCode} ({$rq['Ten_mon_TQ']}).";
                        } elseif ($rq['Loai_rang_buoc'] === 'Song_hanh' && !isset($hocTruocValidSet[$tqCode]) && !isset($coEnrolledSet[$tqCode])) {
                            $errors[] = "Học phần {$pr['Ma_mon']} yêu cầu đã học, đang học hoặc cùng đăng ký song hành môn {$tqCode} ({$rq['Ten_mon_TQ']}).";
                        }
                    }
                }
            }

            // Bước kiểm tra 4: Chống trùng thời khóa biểu (chỉ xét Khong_xep_TKB = 0)
            if ((int)$rules['Kiem_tra_trung_lich'] === 1) {
                $finalCandidateRows = array_merge($survivingRegRows, $pendingRows);
                $candIds = array_column($finalCandidateRows, 'Ma_lop');
                if (!empty($candIds)) {
                    $ph = implode(',', array_fill(0, count($candIds), '?'));
                    $stSched = $pdo->prepare("
                        SELECT lh.Ma_lop, lh.Thu, lh.Tiet_bat_dau, lh.So_tiet, lh.Ma_phong,
                               l.Ma_mon, l.Ma_nhom, l.Khong_xep_TKB, l.Tuan_hoc
                        FROM LICH_HOC lh
                        JOIN LOP_HOC_PHAN l ON lh.Ma_lop = l.Ma_lop
                        WHERE lh.Ma_lop IN ({$ph}) AND l.Khong_xep_TKB = 0
                    ");
                    $stSched->execute($candIds);
                    $scheds = $stSched->fetchAll();

                    $nS = count($scheds);
                    for ($i = 0; $i < $nS; $i++) {
                        for ($j = $i + 1; $j < $nS; $j++) {
                            $a = $scheds[$i];
                            $b = $scheds[$j];
                            if ($a['Ma_lop'] === $b['Ma_lop']) {
                                continue;
                            }
                            if (
                                (int)$a['Thu'] === (int)$b['Thu']
                                && dkhpPeriodsOverlap((int)$a['Tiet_bat_dau'], (int)$a['So_tiet'], (int)$b['Tiet_bat_dau'], (int)$b['So_tiet'])
                                && dkhpWeeksOverlap($a['Tuan_hoc'], $b['Tuan_hoc'])
                            ) {
                                $errors[] = sprintf(
                                    'Trùng thời khóa biểu giữa %s (Nhóm %s, %s %s) và %s (Nhóm %s, %s %s).',
                                    $a['Ma_mon'], $a['Ma_nhom'], formatThuLabel((int)$a['Thu']), formatTietHoc((int)$a['Tiet_bat_dau'], (int)$a['So_tiet'], false),
                                    $b['Ma_mon'], $b['Ma_nhom'], formatThuLabel((int)$b['Thu']), formatTietHoc((int)$b['Tiet_bat_dau'], (int)$b['So_tiet'], false)
                                );
                            }
                        }
                    }
                }
            }

            if (!empty($errors)) {
                $pdo->rollBack();
                setFlash('danger', 'Đăng ký không thành công: ' . implode(' | ', array_unique($errors)));
                header('Location: ' . appUrl('sinh_vien/dang_ky.php?tab=dang_ky'));
                exit;
            }

            // Thực thi cập nhật sĩ số & trạng thái (giải phóng nhóm cũ nếu đổi nhóm, chốt nhóm mới)
            foreach ($replacedOldRows as $old) {
                $lcOld = $lockedClasses[$old['Ma_lop']];
                $newSS = max(0, (int)$lcOld['Si_so_hien_tai'] - 1);
                $newTT = ($lcOld['Trang_thai_lop'] === 'Day' && $newSS < (int)$lcOld['Si_so_toi_da'])
                    ? 'Dang_mo'
                    : $lcOld['Trang_thai_lop'];
                $pdo->prepare("UPDATE LOP_HOC_PHAN SET Si_so_hien_tai = :ss, Trang_thai_lop = :tt WHERE Ma_lop = :ml")
                    ->execute(['ss' => $newSS, 'tt' => $newTT, 'ml' => $old['Ma_lop']]);
                $pdo->prepare("DELETE FROM CHI_TIET_DANG_KY WHERE Ma_phieu = :mp AND Ma_lop = :ml")
                    ->execute(['mp' => $maPhieu, 'ml' => $old['Ma_lop']]);
            }

            foreach ($pendingRows as $pr) {
                $lcNew = $lockedClasses[$pr['Ma_lop']];
                $newSS = (int)$lcNew['Si_so_hien_tai'] + 1;
                $newTT = ($newSS >= (int)$lcNew['Si_so_toi_da']) ? 'Day' : 'Dang_mo';
                $pdo->prepare("UPDATE LOP_HOC_PHAN SET Si_so_hien_tai = :ss, Trang_thai_lop = :tt WHERE Ma_lop = :ml")
                    ->execute(['ss' => $newSS, 'tt' => $newTT, 'ml' => $pr['Ma_lop']]);
                $pdo->prepare("
                    UPDATE CHI_TIET_DANG_KY
                    SET Trang_thai_DK = 'Da_dang_ky', Trang_thai_qua_mon = 'Dang_hoc', Thoi_gian_DK = NOW()
                    WHERE Ma_phieu = :mp AND Ma_lop = :ml
                ")->execute(['mp' => $maPhieu, 'ml' => $pr['Ma_lop']]);
            }

            $pdo->prepare("UPDATE DANG_KY_HOC_PHAN SET Thoi_gian_cap_nhat = NOW() WHERE Ma_phieu = :mp")
                ->execute(['mp' => $maPhieu]);

            $pdo->commit();
            setFlash('success', "Đăng ký học phần thành công! Đã xác nhận " . count($pendingRows) . " học phần (Tổng chính thức: {$totalEffectiveTC} / {$creditCap} TC).");
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            setFlash('danger', $e->getMessage());
        }
        header('Location: ' . appUrl('sinh_vien/dang_ky.php?tab=dang_ky'));
        exit;
    }

    // --- 3e. RÚT HỌC PHẦN (CHỈ KHI ĐỢT RUT_HOC_PHAN ĐANG MỞ) ---
    if ($action === 'withdraw_course') {
        $maLop = trim((string)($_POST['ma_lop'] ?? ''));
        if (!$isRutOpen) {
            setFlash('danger', 'Hiện không trong thời gian rút học phần: ' . $rutPeriod['message']);
            header('Location: ' . appUrl('sinh_vien/dang_ky.php?tab=rut_hp'));
            exit;
        }

        try {
            $pdo->beginTransaction();
            $stSlip = $pdo->prepare("SELECT Ma_phieu FROM DANG_KY_HOC_PHAN WHERE Ma_SV = :sv AND Ma_nam_hoc = :nh AND Ma_HK = :hk LIMIT 1");
            $stSlip->execute(['sv' => $maSV, 'nh' => $regNH, 'hk' => $regHK]);
            $maPhieu = $stSlip->fetchColumn();
            if (!$maPhieu) {
                throw new RuntimeException('Không tìm thấy phiếu đăng ký học phần kỳ này.');
            }

            $stRow = $pdo->prepare("
                SELECT ct.Trang_thai_DK, l.Ma_mon, m.Ten_mon
                FROM CHI_TIET_DANG_KY ct
                JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
                JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
                WHERE ct.Ma_phieu = :mp AND ct.Ma_lop = :ml
                LIMIT 1
            ");
            $stRow->execute(['mp' => $maPhieu, 'ml' => $maLop]);
            $row = $stRow->fetch();
            if (!$row || $row['Trang_thai_DK'] !== 'Da_dang_ky') {
                throw new RuntimeException('Học phần không ở trạng thái Đã đăng ký nên không thể rút.');
            }

            $stLock = $pdo->prepare("SELECT Si_so_hien_tai, Si_so_toi_da, Trang_thai_lop FROM LOP_HOC_PHAN WHERE Ma_lop = :ml FOR UPDATE");
            $stLock->execute(['ml' => $maLop]);
            $lc = $stLock->fetch();
            if ($lc) {
                $newSS = max(0, (int)$lc['Si_so_hien_tai'] - 1);
                $newTT = ($lc['Trang_thai_lop'] === 'Day' && $newSS < (int)$lc['Si_so_toi_da'])
                    ? 'Dang_mo'
                    : $lc['Trang_thai_lop'];
                $pdo->prepare("UPDATE LOP_HOC_PHAN SET Si_so_hien_tai = :ss, Trang_thai_lop = :tt WHERE Ma_lop = :ml")
                    ->execute(['ss' => $newSS, 'tt' => $newTT, 'ml' => $maLop]);
            }

            $pdo->prepare("
                UPDATE CHI_TIET_DANG_KY
                SET Trang_thai_DK = 'Da_rut',
                    Trang_thai_qua_mon = 'Rut_HP',
                    Diem_chu = 'W',
                    Diem_so = NULL,
                    Diem_he_4 = NULL
                WHERE Ma_phieu = :mp AND Ma_lop = :ml
            ")->execute(['mp' => $maPhieu, 'ml' => $maLop]);

            $pdo->commit();
            setFlash('warning', "Đã rút học phần [{$row['Ma_mon']} – {$row['Ten_mon']}] (Lớp {$maLop}, ghi nhận điểm W — vẫn tính đủ học phí theo quy chế ĐHCT).");
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            setFlash('danger', 'Lỗi khi rút học phần: ' . $e->getMessage());
        }
        header('Location: ' . appUrl('sinh_vien/dang_ky.php?tab=rut_hp'));
        exit;
    }

    // --- 3f. THANH TOÁN HỌC PHÍ TRỰC TUYẾN QUA MÃ QR (TỰ ĐỘNG GẠCH NỢ SANG QUẢN TRỊ) ---
    if ($action === 'pay_tuition_qr') {
        $payTerm = (string)($_POST['hp_term'] ?? $regKey);
        if (!isset($hknhMap[$payTerm])) {
            setFlash('danger', 'Học kỳ thanh toán không hợp lệ.');
            header('Location: ' . appUrl('sinh_vien/dang_ky.php?tab=hoc_phi'));
            exit;
        }
        [$payNH, $payHK] = explode('|', $payTerm);

        try {
            $pdo->beginTransaction();

            // Tính lại chính xác số tiền học phí phải đóng từ CSDL (không tin giá trị từ trình duyệt)
            $stRatePay = $pdo->prepare("
                SELECT Khoi_kien_thuc, Don_gia_tin_chi, Muc_mien_giam_mac_dinh
                FROM CAU_HINH_HOC_PHI
                WHERE Ma_nam_hoc = :nh AND Ma_HK = :hk AND Khoi_nganh = :kn
            ");
            $stRatePay->execute(['nh' => $payNH, 'hk' => $payHK, 'kn' => $sv['Khoi_nganh']]);
            $payRates = [
                'DAI_CUONG'    => ['dg' => 695000, 'mg' => 0],
                'CHUYEN_NGANH' => ['dg' => 832000, 'mg' => 0],
            ];
            foreach ($stRatePay->fetchAll() as $rt) {
                $payRates[$rt['Khoi_kien_thuc']] = [
                    'dg' => (int)$rt['Don_gia_tin_chi'],
                    'mg' => (int)$rt['Muc_mien_giam_mac_dinh'],
                ];
            }

            $stItemsPay = $pdo->prepare("
                SELECT m.So_tin_chi, m.Khoi_kien_thuc
                FROM CHI_TIET_DANG_KY ct
                JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
                JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
                JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
                WHERE dk.Ma_SV = :sv AND dk.Ma_nam_hoc = :nh AND dk.Ma_HK = :hk
                  AND ct.Trang_thai_DK IN ('Da_dang_ky', 'Da_rut')
                  AND ct.La_diem_mien = 0
            ");
            $stItemsPay->execute(['sv' => $maSV, 'nh' => $payNH, 'hk' => $payHK]);
            $tongPhaiDong = 0;
            foreach ($stItemsPay->fetchAll() as $it) {
                $r = $payRates[$it['Khoi_kien_thuc']] ?? ['dg' => 832000, 'mg' => 0];
                $tongPhaiDong += max(0, (int)$it['So_tin_chi'] * ($r['dg'] - $r['mg']));
            }

            if ($tongPhaiDong <= 0) {
                throw new RuntimeException('Học kỳ này chưa phát sinh khoản học phí cần thanh toán.');
            }

            $stPaidLock = $pdo->prepare("
                SELECT So_tien_da_dong
                FROM THANH_TOAN_HOC_PHI
                WHERE Ma_SV = :sv AND Ma_nam_hoc = :nh AND Ma_HK = :hk
                FOR UPDATE
            ");
            $stPaidLock->execute(['sv' => $maSV, 'nh' => $payNH, 'hk' => $payHK]);
            $daDong = (int)($stPaidLock->fetchColumn() ?: 0);

            if ($daDong >= $tongPhaiDong) {
                throw new RuntimeException('Học phí học kỳ này đã được thanh toán đủ trước đó.');
            }

            $soTienChuyen = $tongPhaiDong - $daDong;
            $maGD = 'CTU' . date('YmdHis') . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
            $ghiChu = "Thanh toán trực tuyến qua QR Ngân hàng - Mã GD: {$maGD}";

            $pdo->prepare("
                INSERT INTO THANH_TOAN_HOC_PHI (Ma_SV, Ma_nam_hoc, Ma_HK, So_tien_da_dong, Ngay_dong, Ghi_chu)
                VALUES (:sv, :nh, :hk, :st, NOW(), :gc)
                ON DUPLICATE KEY UPDATE
                    So_tien_da_dong = VALUES(So_tien_da_dong),
                    Ngay_dong = NOW(),
                    Ghi_chu = VALUES(Ghi_chu)
            ")->execute([
                'sv' => $maSV,
                'nh' => $payNH,
                'hk' => $payHK,
                'st' => $tongPhaiDong,
                'gc' => $ghiChu,
            ]);

            $pdo->commit();
            setFlash(
                'success',
                'Thanh toán học phí trực tuyến thành công (' . number_format($soTienChuyen, 0, ',', '.')
                . " đ). Mã giao dịch: {$maGD} — Hệ thống đã tự động gạch nợ công nợ học kỳ này."
            );
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            setFlash('danger', 'Không thể hoàn tất giao dịch thanh toán: ' . $e->getMessage());
        }

        header('Location: ' . appUrl('sinh_vien/dang_ky.php?tab=hoc_phi&hp_term=' . urlencode($payTerm)));
        exit;
    }
}

// ============================================================================
// 4. NẠP DỮ LIỆU THEO TỪNG TAB
// ============================================================================

// --- Dữ liệu Tab 1: Quy định & lịch đợt học vụ ---
$dotRegList = [];
if ($activeTab === 'quy_dinh') {
    $stDot = $pdo->prepare("
        SELECT d.*,
               CASE
                   WHEN d.Trang_thai = 'Mo' AND NOW() BETWEEN d.Thoi_gian_bat_dau AND d.Thoi_gian_ket_thuc THEN 'OPEN'
                   WHEN d.Trang_thai = 'Mo' AND NOW() < d.Thoi_gian_bat_dau THEN 'UPCOMING'
                   ELSE 'CLOSED'
               END AS Trang_thai_thuc_te
        FROM DOT_HOC_VU d
        WHERE d.Ma_nam_hoc = :nh AND d.Ma_HK = :hk
        ORDER BY d.Thoi_gian_bat_dau ASC
    ");
    $stDot->execute(['nh' => $regNH, 'hk' => $regHK]);
    $dotRegList = $stDot->fetchAll();
}

/**
 * Nạp danh sách các buổi học (LICH_HOC) gom theo Ma_lop (hỗ trợ lớp học 1 hoặc 2+ buổi/tuần).
 */
function attachSessionsToClassRows(PDO $pdo, array &$rows): void
{
    if (empty($rows)) {
        return;
    }
    $codes = array_values(array_unique(array_filter(array_column($rows, 'Ma_lop'))));
    $map = [];
    if (!empty($codes)) {
        $ph = implode(',', array_fill(0, count($codes), '?'));
        $st = $pdo->prepare("
            SELECT Ma_lop, Thu, Tiet_bat_dau, So_tiet, Ma_phong
            FROM LICH_HOC
            WHERE Ma_lop IN ({$ph})
            ORDER BY Thu ASC, Tiet_bat_dau ASC
        ");
        $st->execute($codes);
        foreach ($st->fetchAll() as $sr) {
            $map[$sr['Ma_lop']][] = [
                'Thu'          => (int)$sr['Thu'],
                'Tiet_bat_dau' => (int)$sr['Tiet_bat_dau'],
                'So_tiet'      => (int)$sr['So_tiet'],
                'Ma_phong'     => (string)$sr['Ma_phong'],
            ];
        }
    }
    foreach ($rows as &$r) {
        $r['sessions'] = $map[$r['Ma_lop']] ?? [];
        $first = $r['sessions'][0] ?? null;
        $r['Thu']          = $first['Thu'] ?? null;
        $r['Tiet_bat_dau'] = $first['Tiet_bat_dau'] ?? null;
        $r['So_tiet']      = $first['So_tiet'] ?? null;
        $r['Ma_phong']     = $first['Ma_phong'] ?? null;
    }
    unset($r);
}

// --- Dữ liệu Tab 2: Danh mục học phần (MẶC ĐỊNH TRỐNG TRƠN KHI CHƯA NHẬP MÃ HP) ---
$dmNH       = (string)($_GET['dm_nh'] ?? $regNH);
$dmHK       = (string)($_GET['dm_hk'] ?? $regHK);
if (!in_array($dmHK, ['HK1', 'HK2', 'HK3'], true)) {
    $dmHK = $regHK;
}
$dmMaMon    = strtoupper(trim((string)($_GET['dm_ma_mon'] ?? '')));
$dmWeekMeta = getSemesterWeekMeta($dmHK);
$dmClasses  = [];
if ($activeTab === 'danh_muc' && $dmMaMon !== '') {
    $stDM = $pdo->prepare("
        SELECT l.Ma_lop, l.Ma_nhom, l.Ma_mon, l.Si_so_toi_da, l.Si_so_hien_tai,
               l.Khong_xep_TKB, l.Tuan_hoc, l.Trang_thai_lop,
               m.Ten_mon, m.So_tin_chi,
               cb.Ho_ten AS Ten_GV, cb.Hoc_ham_hoc_vi, cb.Email AS Email_GV
        FROM LOP_HOC_PHAN l
        JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
        LEFT JOIN GIANG_DAY gd ON l.Ma_lop = gd.Ma_lop
        LEFT JOIN CAN_BO cb ON gd.Ma_CB = cb.Ma_CB
        WHERE l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk
          AND l.Trang_thai_lop <> 'Da_huy'
          AND (UPPER(m.Ma_mon) LIKE :kw1 OR UPPER(l.Ma_lop) LIKE :kw2)
        ORDER BY m.Ma_mon ASC, l.Ma_nhom ASC
    ");
    $stDM->execute(['nh' => $dmNH, 'hk' => $dmHK, 'kw1' => "%{$dmMaMon}%", 'kw2' => "%{$dmMaMon}%"]);
    $dmClasses = $stDM->fetchAll();
    attachSessionsToClassRows($pdo, $dmClasses);
}

// --- Dữ liệu Tab 3 (Đăng ký học phần) & Tab 6 (Rút học phần) ---
$khhtRegCourses = [];
$regSlipItems   = []; // All Da_dang_ky / Cho_dang_ky / Da_rut for $regNH/$regHK
$openClassesByMon = [];
$dkRows = [];
$tcConfirmed = 0;
$tcPendingNew = 0;
$hasPendingChanges = false;
$tkbChosenRows = [];
$noTkbChosenRows = [];
$totalOpenClassesInRegTerm = 0;

if ($activeTab === 'dang_ky' || $activeTab === 'rut_hp') {
    $stCntOpen = $pdo->prepare("
        SELECT COUNT(*) FROM LOP_HOC_PHAN
        WHERE Ma_nam_hoc = :nh AND Ma_HK = :hk AND Trang_thai_lop <> 'Da_huy'
    ");
    $stCntOpen->execute(['nh' => $regNH, 'hk' => $regHK]);
    $totalOpenClassesInRegTerm = (int)$stCntOpen->fetchColumn();

    // Các bản ghi đã có trong phiếu ĐKHP của sinh viên kỳ này (1 dòng / Ma_lop)
    $stSlipRows = $pdo->prepare("
        SELECT ct.Ma_lop, ct.Trang_thai_DK, ct.Trang_thai_qua_mon, ct.Thoi_gian_DK,
               l.Ma_mon, l.Ma_nhom, l.Khong_xep_TKB, l.Tuan_hoc, l.Si_so_hien_tai, l.Si_so_toi_da,
               m.Ten_mon, m.So_tin_chi,
               cb.Ho_ten AS Ten_GV, cb.Hoc_ham_hoc_vi, cb.Email AS Email_GV
        FROM CHI_TIET_DANG_KY ct
        JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
        JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
        JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
        LEFT JOIN GIANG_DAY gd ON l.Ma_lop = gd.Ma_lop
        LEFT JOIN CAN_BO cb ON gd.Ma_CB = cb.Ma_CB
        WHERE dk.Ma_SV = :sv AND dk.Ma_nam_hoc = :nh AND dk.Ma_HK = :hk
        ORDER BY m.Ma_mon ASC, ct.Trang_thai_DK ASC
    ");
    $stSlipRows->execute(['sv' => $maSV, 'nh' => $regNH, 'hk' => $regHK]);
    $regSlipItems = $stSlipRows->fetchAll();
    attachSessionsToClassRows($pdo, $regSlipItems);
}

if ($activeTab === 'dang_ky') {
    // 1. Học phần trong KHHT kỳ mở ĐKHP
    $khhtSet = [];
    if ($maKH !== '') {
        $stK = $pdo->prepare("
            SELECT ct.Ma_mon, ct.La_cai_thien, m.Ten_mon, m.So_tin_chi, m.Khong_xep_TKB
            FROM CHI_TIET_KHHT ct
            JOIN MON_HOC m ON ct.Ma_mon = m.Ma_mon
            WHERE ct.Ma_KH = :kh AND ct.Ma_nam_hoc = :nh AND ct.Ma_HK = :hk
            ORDER BY ct.Ma_mon ASC
        ");
        $stK->execute(['kh' => $maKH, 'nh' => $regNH, 'hk' => $regHK]);
        foreach ($stK->fetchAll() as $kr) {
            $khhtSet[$kr['Ma_mon']] = $kr;
        }
    }

    // Map các lớp Da_dang_ky và Cho_dang_ky theo Ma_mon
    $regByMon  = [];
    $pendByMon = [];
    foreach ($regSlipItems as $si) {
        if ($si['Trang_thai_DK'] === 'Da_dang_ky') {
            $regByMon[$si['Ma_mon']] = $si;
            $tcConfirmed += (int)$si['So_tin_chi'];
        } elseif ($si['Trang_thai_DK'] === 'Cho_dang_ky') {
            $pendByMon[$si['Ma_mon']] = $si;
            $hasPendingChanges = true;
        }
    }

    // Gộp danh sách môn: KHHT trước, môn ngoài KHHT (đã chọn/đăng ký/thêm vào session) sau
    $orderedCourseCodes = array_keys($khhtSet);
    foreach (array_keys($regByMon) as $c) {
        if (!in_array($c, $orderedCourseCodes, true)) {
            $orderedCourseCodes[] = $c;
        }
    }
    foreach (array_keys($pendByMon) as $c) {
        if (!in_array($c, $orderedCourseCodes, true)) {
            $orderedCourseCodes[] = $c;
        }
    }
    foreach ($_SESSION['dkhp_extra_courses'][$regKey] as $c) {
        if (!in_array($c, $orderedCourseCodes, true)) {
            $orderedCourseCodes[] = $c;
        }
    }

    // Nạp thông tin MON_HOC & danh sách LOP_HOC_PHAN mở của toàn bộ môn trong danh sách
    $courseInfoMap = [];
    if (!empty($orderedCourseCodes)) {
        $ph = implode(',', array_fill(0, count($orderedCourseCodes), '?'));
        $stM = $pdo->prepare("SELECT Ma_mon, Ten_mon, So_tin_chi, Khong_xep_TKB FROM MON_HOC WHERE Ma_mon IN ({$ph})");
        $stM->execute($orderedCourseCodes);
        foreach ($stM->fetchAll() as $mi) {
            $courseInfoMap[$mi['Ma_mon']] = $mi;
        }

        $stOpen = $pdo->prepare("
            SELECT l.Ma_lop, l.Ma_nhom, l.Ma_mon, l.Si_so_toi_da, l.Si_so_hien_tai,
                   l.Khong_xep_TKB, l.Tuan_hoc, l.Trang_thai_lop,
                   cb.Ho_ten AS Ten_GV, cb.Hoc_ham_hoc_vi, cb.Email AS Email_GV
            FROM LOP_HOC_PHAN l
            LEFT JOIN GIANG_DAY gd ON l.Ma_lop = gd.Ma_lop
            LEFT JOIN CAN_BO cb ON gd.Ma_CB = cb.Ma_CB
            WHERE l.Ma_nam_hoc = ? AND l.Ma_HK = ? AND l.Trang_thai_lop <> 'Da_huy'
              AND l.Ma_mon IN ({$ph})
            ORDER BY l.Ma_mon ASC, l.Ma_nhom ASC
        ");
        $stOpen->execute(array_merge([$regNH, $regHK], $orderedCourseCodes));
        $openRowsRaw = $stOpen->fetchAll();
        attachSessionsToClassRows($pdo, $openRowsRaw);
        foreach ($openRowsRaw as $cl) {
            $openClassesByMon[$cl['Ma_mon']][] = $cl;
        }
    }

    // Xây dựng dòng hiển thị cho Mục 1, Mục 2 và Mục 3
    foreach ($orderedCourseCodes as $code) {
        if (!isset($courseInfoMap[$code])) {
            continue;
        }
        $cInfo = $courseInfoMap[$code];
        $isOutside = !isset($khhtSet[$code]);
        $regItem   = $regByMon[$code] ?? null;
        $pendItem  = $pendByMon[$code] ?? null;
        $activeItem = $pendItem ?? $regItem;

        if ($pendItem && !$regItem) {
            $tcPendingNew += (int)$cInfo['So_tin_chi'];
        }

        $dkRows[] = [
            'ma_mon'        => $code,
            'ten_mon'       => $cInfo['Ten_mon'],
            'so_tc'         => (int)$cInfo['So_tin_chi'],
            'khong_xep_tkb' => (int)$cInfo['Khong_xep_TKB'],
            'is_outside'    => $isOutside,
            'la_cai_thien'  => isset($khhtSet[$code]) ? (int)$khhtSet[$code]['La_cai_thien'] : 0,
            'reg_item'      => $regItem,
            'pend_item'     => $pendItem,
            'active_item'   => $activeItem,
            'open_classes'  => $openClassesByMon[$code] ?? [],
        ];

        if ($activeItem) {
            if ((int)$activeItem['Khong_xep_TKB'] === 1) {
                $noTkbChosenRows[] = $activeItem;
            } else {
                $tkbChosenRows[] = $activeItem;
            }
        }
    }
}

// --- Dữ liệu Tab 4: Thời khóa biểu trực quan theo tuần (Thứ 2 - Chủ nhật) ---
$tkbTermOptions = [];
$tkbTermKey = (string)($_GET['tkb_term'] ?? '');
$tkbWeek    = isset($_GET['tkb_week']) ? (int)$_GET['tkb_week'] : 0;
$tkbClasses = [];
$tkbWeekMeta = $regWeekMeta;
$tkbTermInfo = $hknhMap[$regKey] ?? null;
$tkbTodayTermKey = $regKey;
$tkbTodayWeek = 1;

if ($activeTab === 'tkb') {
    // Lấy các học kỳ SV có dữ liệu đăng ký + luôn đưa $regKey và $studySem vào đầu
    $stMyTerms = $pdo->prepare("
        SELECT DISTINCT dk.Ma_nam_hoc, dk.Ma_HK, nh.Ten_nam_hoc, nh.Nam_bat_dau, hk.Ten_HK, hk.Thu_tu
        FROM DANG_KY_HOC_PHAN dk
        JOIN NAM_HOC nh ON dk.Ma_nam_hoc = nh.Ma_nam_hoc
        JOIN HOC_KY hk ON dk.Ma_HK = hk.Ma_HK
        WHERE dk.Ma_SV = :sv
        ORDER BY nh.Nam_bat_dau DESC, hk.Thu_tu DESC
    ");
    $stMyTerms->execute(['sv' => $maSV]);
    foreach ($stMyTerms->fetchAll() as $mt) {
        $tkbTermOptions[$mt['Ma_nam_hoc'] . '|' . $mt['Ma_HK']] = $mt['Ten_HK'] . ' · ' . $mt['Ten_nam_hoc'];
    }
    if (!isset($tkbTermOptions[$regKey])) {
        $tkbTermOptions = [$regKey => $regTenHK . ' · ' . $regTenNH . ' — Đang mở ĐKHP'] + $tkbTermOptions;
    } else {
        $tkbTermOptions[$regKey] .= ' — Đang mở ĐKHP';
    }
    $studyKey = $studySem ? ($studySem['Ma_nam_hoc'] . '|' . $studySem['Ma_HK']) : '';
    if ($studyKey !== '' && isset($tkbTermOptions[$studyKey])) {
        $tkbTermOptions[$studyKey] .= ' — Đang học';
    }

    // Chọn mặc định: luôn ưu tiên học kỳ đang học hiện tại (HK1 2026-2027) khi mở Tab Thời khóa biểu
    if ($tkbTermKey === '' || !isset($hknhMap[$tkbTermKey])) {
        $tkbTermKey = ($studyKey !== '' && isset($hknhMap[$studyKey])) ? $studyKey : $regKey;
    }

    [$tkbNH, $tkbHK] = explode('|', $tkbTermKey);
    $tkbTermInfo = $hknhMap[$tkbTermKey];
    $tkbWeekMeta = getSemesterWeekMeta($tkbHK);
    $tkbTotalWeeks = (int)$tkbWeekMeta['total_weeks'];

    // Tính tuần ứng với ngày hôm nay theo đồng hồ máy chủ (ưu tiên trong kỳ đang học)
    $todayDT = new DateTimeImmutable('today');
    $studyStartDT = ($studySem && !empty($studySem['Ngay_bat_dau']))
        ? new DateTimeImmutable($studySem['Ngay_bat_dau'])
        : new DateTimeImmutable($tkbTermInfo['Ngay_bat_dau']);
    $studyTotalWks = (int)getSemesterWeekMeta($studySem['Ma_HK'] ?? $tkbHK)['total_weeks'];
    $diffStudyDays = (int)$studyStartDT->diff($todayDT)->format('%r%a');
    $calcStudyWk   = (int)floor($diffStudyDays / 7) + 1;
    $tkbTodayTermKey = ($studyKey !== '' && isset($hknhMap[$studyKey])) ? $studyKey : $tkbTermKey;
    $tkbTodayWeek  = ($calcStudyWk >= 1 && $calcStudyWk <= $studyTotalWks) ? $calcStudyWk : 1;

    $startDT = new DateTimeImmutable($tkbTermInfo['Ngay_bat_dau']);
    $diffDays = (int)$startDT->diff($todayDT)->format('%r%a');
    $calcTermWk = (int)floor($diffDays / 7) + 1;

    if ($tkbWeek < 1 || $tkbWeek > $tkbTotalWeeks) {
        // Nếu ngày hiện tại nằm trong học kỳ đang chọn, nhảy đúng tuần thực tế (kể cả tuần ôn thi/Tết); ngược lại chọn Tuần 1
        $tkbWeek = ($calcTermWk >= 1 && $calcTermWk <= $tkbTotalWeeks) ? $calcTermWk : 1;
    }

    $stTkb = $pdo->prepare("
        SELECT ct.Trang_thai_DK,
               l.Ma_lop, l.Ma_nhom, l.Ma_mon, l.Khong_xep_TKB, l.Tuan_hoc,
               m.Ten_mon, m.So_tin_chi,
               lh.Thu, lh.Tiet_bat_dau, lh.So_tiet, lh.Ma_phong,
               cb.Ho_ten AS Ten_GV, cb.Hoc_ham_hoc_vi
        FROM CHI_TIET_DANG_KY ct
        JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
        JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
        JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
        LEFT JOIN LICH_HOC lh ON l.Ma_lop = lh.Ma_lop
        LEFT JOIN GIANG_DAY gd ON l.Ma_lop = gd.Ma_lop
        LEFT JOIN CAN_BO cb ON gd.Ma_CB = cb.Ma_CB
        WHERE dk.Ma_SV = :sv AND dk.Ma_nam_hoc = :nh AND dk.Ma_HK = :hk
          AND ct.Trang_thai_DK IN ('Da_dang_ky', 'Cho_dang_ky')
        ORDER BY lh.Thu ASC, lh.Tiet_bat_dau ASC
    ");
    $stTkb->execute(['sv' => $maSV, 'nh' => $tkbNH, 'hk' => $tkbHK]);
    $tkbClasses = $stTkb->fetchAll();

    // Truy vấn lịch Sinh hoạt cố vấn học tập theo Lớp chuyên ngành của sinh viên
    $stShTkb = $pdo->prepare("
        SELECT sh.Ma_lop_CN, sh.Thu, sh.Tiet_bat_dau, sh.So_tiet, sh.Ma_phong, sh.Tuan_sinh_hoat, sh.Ghi_chu,
               cb.Hoc_ham_hoc_vi AS CV_Hoc_ham, cb.Ho_ten AS CV_Ho_ten
        FROM LICH_SHCVHT sh
        JOIN LOP_CHUYEN_NGANH lcn ON sh.Ma_lop_CN = lcn.Ma_lop_CN
        LEFT JOIN CAN_BO cb ON lcn.Ma_CB_co_van = cb.Ma_CB
        WHERE sh.Ma_lop_CN = :lop AND sh.Ma_nam_hoc = :nh AND sh.Ma_HK = :hk
        LIMIT 1
    ");
    $stShTkb->execute(['lop' => $sv['Ma_lop_CN'], 'nh' => $tkbNH, 'hk' => $tkbHK]);
    $tkbShcvht = $stShTkb->fetch() ?: null;
}

// --- Dữ liệu Tab 5: Thông tin học phí tạm tính ---
$hpTermKey   = (string)($_GET['hp_term'] ?? $regKey);
$hpRows      = [];
$hpRates     = ['DAI_CUONG' => ['dg' => 695000, 'mg' => 0], 'CHUYEN_NGANH' => ['dg' => 832000, 'mg' => 0]];
$hpTotalTC   = 0;
$hpTotalRaw  = 0;
$hpTotalPay  = 0;
$hpPaid      = 0;
$hpPaidDate  = null;
$hpTermOpts  = [];

if ($activeTab === 'hoc_phi') {
    $stHpTerms = $pdo->prepare("
        SELECT DISTINCT dk.Ma_nam_hoc, dk.Ma_HK, nh.Ten_nam_hoc, nh.Nam_bat_dau, hk.Ten_HK, hk.Thu_tu
        FROM DANG_KY_HOC_PHAN dk
        JOIN NAM_HOC nh ON dk.Ma_nam_hoc = nh.Ma_nam_hoc
        JOIN HOC_KY hk ON dk.Ma_HK = hk.Ma_HK
        WHERE dk.Ma_SV = :sv
        ORDER BY nh.Nam_bat_dau DESC, hk.Thu_tu DESC
    ");
    $stHpTerms->execute(['sv' => $maSV]);
    $hpTermOpts[$regKey] = $regTenHK . ' · ' . $regTenNH . ' — Đang mở ĐKHP';
    foreach ($stHpTerms->fetchAll() as $ht) {
        $k = $ht['Ma_nam_hoc'] . '|' . $ht['Ma_HK'];
        if (!isset($hpTermOpts[$k])) {
            $hpTermOpts[$k] = $ht['Ten_HK'] . ' · ' . $ht['Ten_nam_hoc'];
        }
    }
    if (!isset($hknhMap[$hpTermKey])) {
        $hpTermKey = $regKey;
    }
    [$hpNH, $hpHK] = explode('|', $hpTermKey);

    // Đơn giá theo CAU_HINH_HOC_PHI
    $stRate = $pdo->prepare("
        SELECT Khoi_kien_thuc, Don_gia_tin_chi, Muc_mien_giam_mac_dinh
        FROM CAU_HINH_HOC_PHI
        WHERE Ma_nam_hoc = :nh AND Ma_HK = :hk AND Khoi_nganh = :kn
    ");
    $stRate->execute(['nh' => $hpNH, 'hk' => $hpHK, 'kn' => $sv['Khoi_nganh']]);
    foreach ($stRate->fetchAll() as $rt) {
        $hpRates[$rt['Khoi_kien_thuc']] = [
            'dg' => (int)$rt['Don_gia_tin_chi'],
            'mg' => (int)$rt['Muc_mien_giam_mac_dinh'],
        ];
    }

    // Học phần tính học phí: bao gồm cả học phần Đã đăng ký VÀ học phần Đã rút (điểm W), loại trừ môn miễn (M)
    $stHpItems = $pdo->prepare("
        SELECT m.Ma_mon, m.Ten_mon, m.So_tin_chi, m.Khoi_kien_thuc, l.Ma_nhom,
               ct.Trang_thai_DK, ct.Trang_thai_qua_mon, ct.Diem_chu
        FROM CHI_TIET_DANG_KY ct
        JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
        JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
        JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
        WHERE dk.Ma_SV = :sv AND dk.Ma_nam_hoc = :nh AND dk.Ma_HK = :hk
          AND ct.Trang_thai_DK IN ('Da_dang_ky', 'Da_rut')
          AND ct.La_diem_mien = 0
        ORDER BY m.Ma_mon ASC
    ");
    $stHpItems->execute(['sv' => $maSV, 'nh' => $hpNH, 'hk' => $hpHK]);
    foreach ($stHpItems->fetchAll() as $it) {
        $rate = $hpRates[$it['Khoi_kien_thuc']] ?? ['dg' => 832000, 'mg' => 0];
        $tc   = (int)$it['So_tin_chi'];
        $raw  = $tc * $rate['dg'];
        $pay  = max(0, $tc * ($rate['dg'] - $rate['mg']));
        $hpTotalTC  += $tc;
        $hpTotalRaw += $raw;
        $hpTotalPay += $pay;
        $hpRows[] = [
            'ma_mon'       => $it['Ma_mon'],
            'ten_mon'      => $it['Ten_mon'],
            'khoi'         => $it['Khoi_kien_thuc'],
            'tc'           => $tc,
            'don_gia'      => $rate['dg'],
            'mien_giam'    => $rate['mg'],
            'thanh_tien'   => $pay,
            'is_withdrawn' => ($it['Trang_thai_DK'] === 'Da_rut' || $it['Trang_thai_qua_mon'] === 'Rut_HP' || $it['Diem_chu'] === 'W'),
        ];
    }

    // Số tiền đã đóng từ THANH_TOAN_HOC_PHI
    $hpPaidNote = '';
    $stPaid = $pdo->prepare("
        SELECT So_tien_da_dong, Ngay_dong, Ghi_chu
        FROM THANH_TOAN_HOC_PHI
        WHERE Ma_SV = :sv AND Ma_nam_hoc = :nh AND Ma_HK = :hk
        LIMIT 1
    ");
    $stPaid->execute(['sv' => $maSV, 'nh' => $hpNH, 'hk' => $hpHK]);
    $paidRow = $stPaid->fetch();
    if ($paidRow) {
        $hpPaid = (int)$paidRow['So_tien_da_dong'];
        $hpPaidDate = $paidRow['Ngay_dong'];
        $hpPaidNote = (string)($paidRow['Ghi_chu'] ?? '');
    }
}

renderLayoutHeader($pdo, 'sinh_vien', 'Đăng ký học phần', 'dang_ky');
?>

<section class="ctu-section">
    <div class="ctu-section-head">
        <div>
            <h1 class="ctu-section-title">
                Đăng ký học phần — <?= e($regTenHK . ' · Năm học ' . $regTenNH) ?>
            </h1>
            <div class="text-secondary small mt-1">
                Cơ cấu tuần QĐ 3266 &middot; <?= e($regWeekMeta['label']) ?> &middot;
                Định mức: <strong class="num"><?= $creditCap ?> TC/học kỳ</strong><?= $isCanhBao ? ' &middot; Cảnh báo học vụ' : '' ?>
            </div>
        </div>
        <div class="d-flex align-items-center gap-2">
            <?php if ($isDkhpOpen): ?>
                <span class="ctu-tag ctu-tag--success">Đợt ĐKHP đang mở</span>
            <?php else: ?>
                <span class="ctu-tag ctu-tag--danger">Đợt ĐKHP đang đóng</span>
            <?php endif; ?>
        </div>
    </div>

    <!-- 6 Tab ngang chuẩn dkmhfe (không xuất hiện thanh cuộn dọc nhỏ) -->
    <nav class="ctu-tabs" aria-label="Chức năng đăng ký học phần">
        <a class="ctu-tab <?= $activeTab === 'quy_dinh' ? 'active' : '' ?>" href="<?= e(appUrl('sinh_vien/dang_ky.php?tab=quy_dinh')) ?>">
            Quy định đăng ký
        </a>
        <a class="ctu-tab <?= $activeTab === 'danh_muc' ? 'active' : '' ?>" href="<?= e(appUrl('sinh_vien/dang_ky.php?tab=danh_muc')) ?>">
            Danh mục học phần
        </a>
        <a class="ctu-tab <?= $activeTab === 'dang_ky' ? 'active' : '' ?>" href="<?= e(appUrl('sinh_vien/dang_ky.php?tab=dang_ky')) ?>">
            Đăng ký học phần
        </a>
        <a class="ctu-tab <?= $activeTab === 'tkb' ? 'active' : '' ?>" href="<?= e(appUrl('sinh_vien/dang_ky.php?tab=tkb')) ?>">
            Thời khóa biểu
        </a>
        <a class="ctu-tab <?= $activeTab === 'hoc_phi' ? 'active' : '' ?>" href="<?= e(appUrl('sinh_vien/dang_ky.php?tab=hoc_phi')) ?>">
            Thông tin học phí tạm tính
        </a>
        <a class="ctu-tab <?= $activeTab === 'rut_hp' ? 'active' : '' ?>" href="<?= e(appUrl('sinh_vien/dang_ky.php?tab=rut_hp')) ?>">
            Rút học phần
        </a>
    </nav>

    <?php if ($activeTab === 'quy_dinh'): ?>
        <!-- ==================================================================
             TAB 1: QUY ĐỊNH ĐĂNG KÝ (CHUẨN DKMHFE)
             ================================================================== -->
        <h2 class="ctu-subhead-title mb-3">Các quy định đăng ký <?= e($regTenHK . ' — Năm học ' . $regTenNH) ?></h2>

        <div class="ctu-box mb-4">
            <table class="ctu-info-table">
                <tbody>
                    <tr>
                        <th>Điều kiện đăng ký</th>
                        <td>
                            <?php if ((int)$rules['Kiem_tra_tien_quyet'] === 1): ?>
                                <div class="fw-semibold">Kiểm tra điều kiện tiên quyết</div>
                            <?php endif; ?>
                            <?php if ((int)$rules['Kiem_tra_trung_lich'] === 1): ?>
                                <div>Không cho phép đăng ký trùng thời khóa biểu</div>
                            <?php endif; ?>
                            <div class="small text-secondary mt-1">
                                Thời gian học kỳ theo QĐ 3266/QĐ-ĐHCT: <strong><?= e($regWeekMeta['label']) ?></strong>.
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <th>Số tín chỉ đăng ký tối đa</th>
                        <td class="num">
                            <strong><?= (int)$rules['Tin_chi_toi_da'] ?></strong> tín chỉ, bao gồm tín chỉ đăng ký chính thức và tín chỉ chờ đăng ký.<br>
                            <span class="small text-secondary">
                                Sinh viên diện Cảnh báo học vụ được đăng ký tối đa <strong><?= (int)$rules['Tin_chi_toi_da_canh_bao'] ?></strong> tín chỉ/học kỳ, áp dụng ngang nhau cho cả 3 học kỳ chính thức.
                            </span>
                        </td>
                    </tr>
                    <tr>
                        <th>Tiền học phí</th>
                        <td>
                            <strong><?= (int)$rules['Hien_thi_hoc_phi'] === 1 ? 'Hiển thị' : 'Không hiển thị' ?></strong>
                            <span class="small text-secondary ms-1">&middot; Khối ngành V: Đại cương 695.000đ/TC &middot; Chuyên ngành 832.000đ/TC</span>
                        </td>
                    </tr>
                    <tr>
                        <th>Sinh viên đóng học phí tại</th>
                        <td class="fw-semibold"><?= e($rules['Noi_dong_hoc_phi']) ?></td>
                    </tr>
                    <tr>
                        <th>Phân nhóm khoa đăng ký</th>
                        <td>
                            <div class="small lh-base">
                                <div>Nhóm 1: Các chuyên ngành thuộc Trường Kinh tế và Cơ sở Hậu Giang.</div>
                                <div>Nhóm 2: Các chuyên ngành thuộc Trường Bách khoa, Khoa Luật.</div>
                                <div>Nhóm 3: Các chuyên ngành thuộc Trường Nông nghiệp và Khoa Khoa học Chính trị, Xã hội &amp; Nhân văn.</div>
                                <div>Nhóm 4: Các chuyên ngành thuộc Trường Sư phạm và Viện Công nghệ Sinh học &amp; Thực phẩm.</div>
                                <div>Nhóm 5: Các chuyên ngành thuộc Khoa Ngoại ngữ, Trường Khoa học Tự nhiên và Khoa Môi trường &amp; Tài nguyên thiên nhiên.</div>
                                <div class="fw-semibold text-primary">
                                    <?= e($rules['Mo_ta_nhom_khoa'] ?: 'Nhóm 6: Các chuyên ngành thuộc Trường Công nghệ Thông tin và Truyền thông và Trường Thủy sản.') ?>
                                </div>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <h3 class="ctu-subhead-title mb-2">Lịch các đợt học vụ <?= e($regTenHK . ' · ' . $regTenNH) ?></h3>
        <div class="ctu-table-wrap">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th class="text-center" style="width: 52px;">STT</th>
                        <th>Tên đợt học vụ</th>
                        <th class="text-center" style="width: 145px;">Khóa áp dụng</th>
                        <th class="text-center" style="width: 160px;">Giờ/ngày bắt đầu</th>
                        <th class="text-center" style="width: 160px;">Giờ/ngày kết thúc</th>
                        <th class="text-center" style="width: 92px;">Nhóm khoa</th>
                        <th class="text-center" style="width: 112px;">Trạng thái</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($dotRegList)): ?>
                        <tr>
                            <td colspan="7" class="text-center py-3 text-secondary">Chưa có lịch đợt học vụ cho học kỳ này.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($dotRegList as $i => $d):
                            $ttTag = match ($d['Trang_thai_thuc_te']) {
                                'OPEN'     => ['Đang mở',  'ctu-tag--success'],
                                'UPCOMING' => ['Sắp mở',   'ctu-tag--warning'],
                                default    => ['Đã đóng',  'ctu-tag--neutral'],
                            };
                            $khoaLabel = formatKhoaApDung($d['Khoa_ap_dung']);
                            $isMyGroup = ($d['Nhom_khoa'] !== null && (int)$d['Nhom_khoa'] === (int)$sv['Nhom_khoa']);
                        ?>
                            <tr class="<?= $isMyGroup ? 'row-current-year' : '' ?>">
                                <td class="text-center num text-secondary"><?= $i + 1 ?></td>
                                <td>
                                    <div class="fw-semibold"><?= e($d['Ten_dot']) ?></div>
                                    <?php if (!empty($d['Ghi_chu'])): ?>
                                        <div class="small text-secondary"><?= e($d['Ghi_chu']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center num"><?= e($khoaLabel) ?></td>
                                <td class="text-center num"><?= e(date('H:i \n\g\à\y d/m/Y', strtotime($d['Thoi_gian_bat_dau']))) ?></td>
                                <td class="text-center num"><?= e(date('H:i \n\g\à\y d/m/Y', strtotime($d['Thoi_gian_ket_thuc']))) ?></td>
                                <td class="text-center num fw-semibold"><?= $d['Nhom_khoa'] !== null ? 'Nhóm ' . e($d['Nhom_khoa']) : 'Tất cả' ?></td>
                                <td class="text-center"><span class="ctu-tag <?= e($ttTag[1]) ?>"><?= e($ttTag[0]) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

    <?php elseif ($activeTab === 'danh_muc'): ?>
        <!-- ==================================================================
             TAB 2: DANH MỤC HỌC PHẦN (MẶC ĐỊNH TRỐNG TRƠN KHI CHƯA NHẬP MÃ HP)
             ================================================================== -->
        <form method="GET" action="dang_ky.php" class="ctu-filter-bar">
            <input type="hidden" name="tab" value="danh_muc">
            <div class="ctu-filter-group">
                <div class="ctu-field">
                    <label for="fDmNH">Năm học</label>
                    <select id="fDmNH" name="dm_nh" class="ctu-select num" style="min-width: 165px;">
                        <?php foreach ($allYears as $y): ?>
                            <option value="<?= e($y['Ma_nam_hoc']) ?>" <?= $dmNH === $y['Ma_nam_hoc'] ? 'selected' : '' ?>>
                                <?= e($y['Ten_nam_hoc']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="fDmHK">Học kỳ</label>
                    <select id="fDmHK" name="dm_hk" class="ctu-select" style="min-width: 135px;">
                        <option value="HK1" <?= $dmHK === 'HK1' ? 'selected' : '' ?>>Học kỳ 1</option>
                        <option value="HK2" <?= $dmHK === 'HK2' ? 'selected' : '' ?>>Học kỳ 2</option>
                        <option value="HK3" <?= $dmHK === 'HK3' ? 'selected' : '' ?>>Học kỳ 3</option>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="fDmMon">Mã học phần</label>
                    <input id="fDmMon" type="text" name="dm_ma_mon" class="ctu-input text-uppercase" style="width: 210px;"
                           placeholder="Nhập mã HP (VD: CT180, CT285...)" value="<?= e($dmMaMon) ?>">
                </div>
                <button type="submit" class="ctu-btn ctu-btn--primary">
                    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Tìm kiếm
                </button>
                <?php if ($dmMaMon !== ''): ?>
                    <a href="<?= e(appUrl('sinh_vien/dang_ky.php?tab=danh_muc&dm_nh=' . urlencode($dmNH) . '&dm_hk=' . urlencode($dmHK))) ?>" class="ctu-btn ctu-btn--secondary">
                        Xóa bộ lọc
                    </a>
                <?php endif; ?>
            </div>
            <div class="ctu-week-legend mb-0">
                <span><i class="ctu-week-dot ctu-week-dot--study"></i>x: Tuần học</span>
                <?php if (!empty($dmWeekMeta['tet_weeks'])): ?>
                    <span><i class="ctu-week-dot ctu-week-dot--tet"></i>Nghỉ Tết: tuần 5–6</span>
                <?php endif; ?>
                <span><i class="ctu-week-dot ctu-week-dot--exam"></i>Ôn &amp; thi: tuần <?= min($dmWeekMeta['exam_weeks']) ?>–<?= max($dmWeekMeta['exam_weeks']) ?></span>
            </div>
        </form>

        <?php if ($dmMaMon === ''): ?>
            <div class="ctu-box ctu-box--alt text-center py-4">
                <div class="fw-semibold text-primary mb-1">Tra cứu danh mục lớp học phần mở theo mã học phần</div>
                <div class="small text-secondary">
                    Nhập <strong>Mã học phần</strong> rồi nhấn <strong>Tìm kiếm</strong> để xem danh sách nhóm lớp, phòng học, lịch tuần và giảng viên phụ trách.
                </div>
            </div>
        <?php elseif (empty($dmClasses)): ?>
            <div class="ctu-alert ctu-alert--warning mb-0">
                <span>
                    Không tìm thấy lớp học phần nào đang mở cho mã <strong><?= e($dmMaMon) ?></strong> trong <strong><?= e($dmHK . ' · ' . ($hknhMap[$dmNH . '|' . $dmHK]['Ten_nam_hoc'] ?? $dmNH)) ?></strong>.
                    <?php if ($dmNH === $regNH && $dmHK === $regHK): ?>
                        Phòng Đào tạo có thể chưa duyệt mở lớp cho học phần này.
                    <?php endif; ?>
                </span>
            </div>
        <?php else: ?>
            <div class="ctu-table-wrap">
                <table class="ctu-table">
                    <thead>
                        <tr>
                            <th class="text-center" style="width: 54px;">Nhóm</th>
                            <th style="width: 112px;">Lớp học phần</th>
                            <th>Tên học phần</th>
                            <th class="text-center" style="width: 56px;">Tín chỉ</th>
                            <th class="text-center" style="width: 60px;">Sĩ số</th>
                            <th class="text-center" style="width: 82px;">Còn lại</th>
                            <th class="text-center" style="width: 66px;">Thứ</th>
                            <th class="text-center" style="width: 116px;">Tiết học</th>
                            <th class="text-center" style="width: 84px;">Phòng</th>
                            <th class="text-center">
                                <div class="mb-1">Tuần học 1–<?= (int)$dmWeekMeta['total_weeks'] ?></div>
                                <?= renderWeekMatrixHeader($dmWeekMeta) ?>
                            </th>
                            <th style="width: 185px;">Cán bộ giảng dạy</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($dmClasses as $c):
                            $conLai = max(0, (int)$c['Si_so_toi_da'] - (int)$c['Si_so_hien_tai']);
                            $cSess  = $c['sessions'] ?? [];
                            $isNoTkb = ((int)$c['Khong_xep_TKB'] === 1 || empty($cSess));
                        ?>
                            <tr>
                                <td class="text-center num fw-semibold"><?= e($c['Ma_nhom']) ?></td>
                                <td class="code"><?= e($c['Ma_lop']) ?></td>
                                <td><span class="num fw-semibold"><?= e($c['Ma_mon']) ?></span> &ndash; <?= e($c['Ten_mon']) ?></td>
                                <td class="text-center num"><?= (int)$c['So_tin_chi'] ?></td>
                                <td class="text-center num"><?= (int)$c['Si_so_toi_da'] ?></td>
                                <td class="text-center num fw-bold <?= $conLai === 0 ? 'text-danger' : 'text-success' ?>"><?= $conLai ?></td>
                                <td class="text-center num">
                                    <?php if ($isNoTkb): ?>
                                        &mdash;
                                    <?php else: ?>
                                        <div class="ctu-session-stack">
                                            <?php foreach ($cSess as $ss): ?>
                                                <div class="ctu-session-line"><?= e(formatThuLabel((int)$ss['Thu'])) ?></div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if ($isNoTkb): ?>
                                        <span class="ctu-tag ctu-tag--neutral">Không TKB</span>
                                    <?php else: ?>
                                        <div class="ctu-session-stack">
                                            <?php foreach ($cSess as $ss): ?>
                                                <div class="ctu-session-line" title="<?= e(formatTietHoc((int)$ss['Tiet_bat_dau'], (int)$ss['So_tiet'])) ?>">
                                                    <span class="tiet-mask"><?= e(formatTietMask((int)$ss['Tiet_bat_dau'], (int)$ss['So_tiet'], 12)) ?></span>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center num">
                                    <?php if ($isNoTkb): ?>
                                        &mdash;
                                    <?php else: ?>
                                        <div class="ctu-session-stack">
                                            <?php foreach ($cSess as $ss): ?>
                                                <div class="ctu-session-line"><?= e($ss['Ma_phong']) ?></div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center"><?= renderWeekMatrixRow($c['Tuan_hoc'], $dmWeekMeta) ?></td>
                                <td>
                                    <?php if (!empty($c['Ten_GV'])): ?>
                                        <span><?= e(trim(($c['Hoc_ham_hoc_vi'] ?? '') . ' ' . $c['Ten_GV'])) ?></span>
                                        <?php if (!empty($c['Email_GV'])): ?>
                                            <a href="mailto:<?= e($c['Email_GV']) ?>" class="ms-1 text-primary" title="<?= e($c['Email_GV']) ?>">
                                                <i class="fa-regular fa-envelope" aria-hidden="true"></i>
                                            </a>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-secondary">Chưa phân công</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

    <?php elseif ($activeTab === 'dang_ky'): ?>
        <!-- ==================================================================
             TAB 3: ĐĂNG KÝ HỌC PHẦN (TRỌNG TÂM — 3 MỤC CHUẨN DKMHFE)
             ================================================================== -->
        <?php if (!$isDkhpOpen): ?>
            <div class="ctu-alert ctu-alert--danger">
                <span><strong>Chức năng đăng ký đang khóa:</strong> <?= e($dkhpPeriod['message']) ?></span>
            </div>
        <?php elseif ($totalOpenClassesInRegTerm === 0): ?>
            <div class="ctu-alert ctu-alert--info">
                <span>
                    <strong>Thông báo mở lớp:</strong> Hiện tại Phòng Đào tạo chưa duyệt mở lớp học phần nào cho <strong><?= e($regTenHK . ' · ' . $regTenNH) ?></strong> (hệ thống đang tổng hợp nhu cầu từ KHHT). Khi Quản trị viên mở lớp tại phân hệ Quản trị, danh sách nhóm lớp sẽ xuất hiện tự động ngay bên dưới để sinh viên chọn và đăng ký.
                </span>
            </div>
        <?php endif; ?>

        <!-- MỤC 1: DANH SÁCH HỌC PHẦN THEO KHHT -->
        <div class="ctu-subhead mt-0">
            <h2 class="ctu-subhead-title">1. Danh sách học phần theo Kế hoạch học tập &mdash; <?= e($regTenHK . ' · ' . $regTenNH) ?></h2>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <?php if ($isDkhpOpen): ?>
                    <form method="POST" action="dang_ky.php?tab=dang_ky" class="d-inline-flex align-items-center gap-1">
                        <input type="hidden" name="action" value="add_outside_course">
                        <input type="text" name="ma_mon" class="ctu-input text-uppercase" style="width: 170px; height: 30px; font-size: 0.8rem;"
                               placeholder="Thêm mã ngoài KHHT..." required>
                        <button type="submit" class="ctu-btn ctu-btn--secondary ctu-btn--sm">+ Thêm mã HP</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <div class="ctu-table-wrap mb-3">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th class="text-center" style="width: 46px;">STT</th>
                        <th style="width: 92px;">Mã học phần</th>
                        <th>Tên học phần</th>
                        <th style="width: 225px;">Nhóm lớp</th>
                        <th class="text-center" style="width: 60px;">Tín chỉ</th>
                        <th style="width: 195px;">Cán bộ giảng dạy</th>
                        <th class="text-center" style="width: 165px;">Trạng thái</th>
                        <th class="text-center" style="width: 64px;">Xóa</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($dkRows)): ?>
                        <tr>
                            <td colspan="8" class="text-center py-4 text-secondary">
                                Bạn chưa có học phần nào trong KHHT của <strong><?= e($regTenHK . ' · ' . $regTenNH) ?></strong>. Hãy cập nhật KHHT hoặc nhập mã học phần ngoài KHHT ở ô phía trên.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($dkRows as $i => $row):
                            $mon = $row['ma_mon'];
                            $openList = $row['open_classes'];
                            $regItem  = $row['reg_item'];
                            $pendItem = $row['pend_item'];
                            $activeItem = $row['active_item'];
                            $selectedLop = $activeItem['Ma_lop'] ?? '';

                            if ($pendItem) {
                                $stHtml = '<span class="ctu-dk-status ctu-dk-status--pending"><i class="fa-solid fa-clock" aria-hidden="true"></i> Đã chọn, chờ đăng ký</span>';
                            } elseif ($regItem) {
                                $stHtml = '<span class="ctu-dk-status ctu-dk-status--done"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Đã đăng ký</span>';
                            } elseif (empty($openList)) {
                                $stHtml = '<span class="ctu-dk-status ctu-dk-status--none"><i class="fa-regular fa-circle" aria-hidden="true"></i> Chưa mở lớp</span>';
                            } else {
                                $stHtml = '<span class="ctu-dk-status ctu-dk-status--none"><i class="fa-regular fa-circle" aria-hidden="true"></i> Chưa chọn nhóm</span>';
                            }
                        ?>
                            <tr>
                                <td class="text-center num text-secondary"><?= $i + 1 ?></td>
                                <td class="code <?= $row['is_outside'] ? 'ctu-outside-khht' : '' ?>"><?= e($mon) ?></td>
                                <td class="<?= $row['is_outside'] ? 'ctu-outside-khht' : '' ?>">
                                    <?= e($row['ten_mon']) ?>
                                    <?php if ($row['is_outside']): ?>
                                        <span class="ctu-tag ctu-tag--info ms-1">Ngoài KHHT</span>
                                    <?php elseif ($row['la_cai_thien'] === 1): ?>
                                        <span class="ctu-tag ctu-tag--warning ms-1">Học lại/CT</span>
                                    <?php endif; ?>
                                    <?php if ($row['khong_xep_tkb'] === 1): ?>
                                        <span class="ctu-tag ctu-tag--neutral ms-1">Không TKB</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (empty($openList)): ?>
                                        <span class="small text-secondary fst-italic">Chưa có lớp mở</span>
                                    <?php else: ?>
                                        <div class="d-flex align-items-center gap-1">
                                            <form method="POST" action="dang_ky.php?tab=dang_ky" class="flex-grow-1">
                                                <input type="hidden" name="action" value="select_group">
                                                <input type="hidden" name="ma_mon" value="<?= e($mon) ?>">
                                                <select name="ma_lop" class="ctu-select w-100 num" style="height:29px;font-size:0.79rem;padding:0 6px;"
                                                        onchange="this.form.submit()" <?= !$isDkhpOpen ? 'disabled' : '' ?>>
                                                    <option value="">-- Chọn nhóm --</option>
                                                    <?php foreach ($openList as $cl):
                                                        $rem = max(0, (int)$cl['Si_so_toi_da'] - (int)$cl['Si_so_hien_tai']);
                                                        $isFull = ($rem <= 0 && $cl['Ma_lop'] !== ($regItem['Ma_lop'] ?? ''));
                                                    ?>
                                                        <option value="<?= e($cl['Ma_lop']) ?>"
                                                                <?= $selectedLop === $cl['Ma_lop'] ? 'selected' : '' ?>
                                                                <?= $isFull ? 'disabled' : '' ?>>
                                                            Nhóm <?= e($cl['Ma_nhom']) ?> (Còn <?= $rem ?>/<?= (int)$cl['Si_so_toi_da'] ?>)<?= $isFull ? ' - Hết chỗ' : '' ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </form>
                                            <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm px-2"
                                                    title="Xem chi tiết danh sách nhóm lớp"
                                                    onclick="openGroupModal('<?= e($mon) ?>')">
                                                <i class="fa-solid fa-list-ul" aria-hidden="true"></i>
                                            </button>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center num fw-semibold"><?= $row['so_tc'] ?></td>
                                <td>
                                    <?php if ($activeItem && !empty($activeItem['Ten_GV'])): ?>
                                        <?= e(trim(($activeItem['Hoc_ham_hoc_vi'] ?? '') . ' ' . $activeItem['Ten_GV'])) ?>
                                        <?php if (!empty($activeItem['Email_GV'])): ?>
                                            <a href="mailto:<?= e($activeItem['Email_GV']) ?>" class="ms-1 text-primary" title="<?= e($activeItem['Email_GV']) ?>">
                                                <i class="fa-regular fa-envelope" aria-hidden="true"></i>
                                            </a>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-secondary">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center"><?= $stHtml ?></td>
                                <td class="text-center">
                                    <?php if ($isDkhpOpen && ($activeItem || $row['is_outside'])): ?>
                                        <form method="POST" action="dang_ky.php?tab=dang_ky"
                                              onsubmit="return confirm('Xác nhận hủy chọn / hủy đăng ký học phần [<?= e($mon) ?>]?');">
                                            <input type="hidden" name="action" value="remove_course_reg">
                                            <input type="hidden" name="ma_mon" value="<?= e($mon) ?>">
                                            <button type="submit" class="ctu-btn ctu-btn--danger-outline ctu-btn--sm px-2" title="Hủy chọn / Hủy đăng ký">
                                                <i class="fa-solid fa-trash-can" aria-hidden="true"></i>
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <span class="text-secondary">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Thanh bộ đếm tín chỉ & Nút Đăng ký nổi bật -->
        <div class="ctu-filter-bar mb-4">
            <div class="d-flex align-items-center gap-3 flex-wrap num">
                <div>
                    Đã đăng ký được:
                    <strong class="fs-6 <?= $tcConfirmed > $creditCap ? 'text-danger' : 'text-primary' ?>">
                        <?= $tcConfirmed ?> / <?= $creditCap ?> tín chỉ
                    </strong>
                </div>
                <?php if ($hasPendingChanges): ?>
                    <span class="ctu-tag ctu-tag--warning">
                        Đang chờ xác nhận &middot; Dự kiến sau lưu: <?= $tcConfirmed + $tcPendingNew ?> / <?= $creditCap ?> TC
                    </span>
                <?php endif; ?>
                <span class="small text-secondary">
                    Chữ màu <span class="ctu-outside-khht">xanh dương đậm</span>: học phần đăng ký ngoài KHHT
                </span>
            </div>

            <form method="POST" action="dang_ky.php?tab=dang_ky">
                <input type="hidden" name="action" value="confirm_register">
                <button type="submit" class="ctu-btn ctu-btn--primary" <?= (!$isDkhpOpen || !$hasPendingChanges) ? 'disabled style="opacity:0.55;cursor:not-allowed;"' : '' ?>>
                    <i class="fa-solid fa-check-double" aria-hidden="true"></i>
                    Lưu đăng ký
                </button>
            </form>
        </div>

        <?php
        // Cảnh báo mềm ngưỡng tín chỉ tối thiểu (< 10 TC/học kỳ chính), tự động bỏ qua với sinh viên cuối khóa còn < 10 TC
        $svMinSum = calculateStudentAcademicSummary($pdo, $maSV);
        $remainingGradTC = max(0, (int)$svMinSum['tong_tc_chuong_trinh'] - (int)$svMinSum['tong_tc_tich_luy']);
        if ($tcConfirmed > 0 && $tcConfirmed < 10 && $remainingGradTC >= 10):
        ?>
            <div class="ctu-alert ctu-alert--warning mb-4">
                <span>
                    <i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>
                    <strong>Lưu ý ngưỡng tín chỉ tối thiểu:</strong> Tổng số tín chỉ bạn đã đăng ký chính thức trong <?= e($regTenHK . ' · ' . $regTenNH) ?> hiện là <strong class="num"><?= $tcConfirmed ?> TC</strong> (thấp hơn mức khuyến nghị tối thiểu <strong>10 tín chỉ/học kỳ</strong> theo quy chế đào tạo; bạn còn <strong class="num"><?= $remainingGradTC ?> TC</strong> cần tích lũy). Cảnh báo này mang tính nhắc nhở và không chặn việc lưu đăng ký.
                </span>
            </div>
        <?php endif; ?>

        <!-- MỤC 2: THỜI KHÓA BIỂU HỌC PHẦN CHỌN ĐĂNG KÝ -->
        <div class="ctu-subhead">
            <h2 class="ctu-subhead-title">2. Thời khóa biểu học phần chọn đăng ký</h2>
            <span class="small text-secondary num"><?= count($tkbChosenRows) ?> lớp có xếp thời khóa biểu</span>
        </div>

        <div class="ctu-table-wrap mb-4">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th style="width: 84px;">Mã HP</th>
                        <th>Tên học phần</th>
                        <th class="text-center" style="width: 56px;">Nhóm</th>
                        <th class="text-center" style="width: 54px;">Tín chỉ</th>
                        <th class="text-center" style="width: 66px;">Thứ</th>
                        <th class="text-center" style="width: 114px;">Tiết học</th>
                        <th class="text-center" style="width: 84px;">Phòng</th>
                        <th class="text-center">
                            <div class="mb-1">Tuần học 1–<?= (int)$regWeekMeta['total_weeks'] ?></div>
                            <?= renderWeekMatrixHeader($regWeekMeta) ?>
                        </th>
                        <th style="width: 175px;">Cán bộ giảng dạy</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($tkbChosenRows)): ?>
                        <tr>
                            <td colspan="9" class="text-center py-3 text-secondary">Chưa có học phần xếp thời khóa biểu nào được chọn hoặc đăng ký.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($tkbChosenRows as $tr):
                            $isPend = ($tr['Trang_thai_DK'] === 'Cho_dang_ky');
                            $trSess = $tr['sessions'] ?? [];
                        ?>
                            <tr class="<?= $isPend ? 'row-warning' : '' ?>">
                                <td class="code"><?= e($tr['Ma_mon']) ?></td>
                                <td>
                                    <?= e($tr['Ten_mon']) ?>
                                    <?php if ($isPend): ?>
                                        <span class="ctu-tag ctu-tag--warning ms-1">Chờ ĐK</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center num fw-semibold"><?= e($tr['Ma_nhom']) ?></td>
                                <td class="text-center num"><?= (int)$tr['So_tin_chi'] ?></td>
                                <td class="text-center num">
                                    <?php if (empty($trSess)): ?>&mdash;<?php else: ?>
                                        <div class="ctu-session-stack">
                                            <?php foreach ($trSess as $ss): ?>
                                                <div class="ctu-session-line"><?= e(formatThuLabel((int)$ss['Thu'])) ?></div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if (empty($trSess)): ?>&mdash;<?php else: ?>
                                        <div class="ctu-session-stack">
                                            <?php foreach ($trSess as $ss): ?>
                                                <div class="ctu-session-line" title="<?= e(formatTietHoc((int)$ss['Tiet_bat_dau'], (int)$ss['So_tiet'])) ?>">
                                                    <span class="tiet-mask"><?= e(formatTietMask((int)$ss['Tiet_bat_dau'], (int)$ss['So_tiet'], 12)) ?></span>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center num">
                                    <?php if (empty($trSess)): ?>&mdash;<?php else: ?>
                                        <div class="ctu-session-stack">
                                            <?php foreach ($trSess as $ss): ?>
                                                <div class="ctu-session-line"><?= e($ss['Ma_phong']) ?></div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center"><?= renderWeekMatrixRow($tr['Tuan_hoc'], $regWeekMeta) ?></td>
                                <td><?= !empty($tr['Ten_GV']) ? e(trim(($tr['Hoc_ham_hoc_vi'] ?? '') . ' ' . $tr['Ten_GV'])) : '&mdash;' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- MỤC 3: HỌC PHẦN KHÔNG XẾP THỜI KHÓA BIỂU -->
        <div class="ctu-subhead">
            <h2 class="ctu-subhead-title">3. Học phần không xếp thời khóa biểu</h2>
            <span class="small text-secondary num"><?= count($noTkbChosenRows) ?> học phần</span>
        </div>

        <div class="ctu-table-wrap">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th style="width: 92px;">Mã HP</th>
                        <th class="text-center" style="width: 64px;">Nhóm</th>
                        <th>Tên học phần</th>
                        <th class="text-center" style="width: 60px;">Tín chỉ</th>
                        <th style="width: 205px;">Cán bộ hướng dẫn / giảng dạy</th>
                        <th class="text-center">
                            <div class="mb-1">Tuần học 1–<?= (int)$regWeekMeta['total_weeks'] ?></div>
                            <?= renderWeekMatrixHeader($regWeekMeta) ?>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($noTkbChosenRows)): ?>
                        <tr>
                            <td colspan="6" class="text-center py-3 text-secondary">Không có học phần không xếp thời khóa biểu nào được chọn hoặc đăng ký.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($noTkbChosenRows as $nr):
                            $isPend = ($nr['Trang_thai_DK'] === 'Cho_dang_ky');
                        ?>
                            <tr class="<?= $isPend ? 'row-warning' : '' ?>">
                                <td class="code"><?= e($nr['Ma_mon']) ?></td>
                                <td class="text-center num fw-semibold"><?= e($nr['Ma_nhom']) ?></td>
                                <td>
                                    <?= e($nr['Ten_mon']) ?>
                                    <?php if ($isPend): ?>
                                        <span class="ctu-tag ctu-tag--warning ms-1">Chờ ĐK</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center num"><?= (int)$nr['So_tin_chi'] ?></td>
                                <td><?= !empty($nr['Ten_GV']) ? e(trim(($nr['Hoc_ham_hoc_vi'] ?? '') . ' ' . $nr['Ten_GV'])) : '&mdash;' ?></td>
                                <td class="text-center"><?= renderWeekMatrixRow($nr['Tuan_hoc'], $regWeekMeta) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- MODAL XEM DANH SÁCH NHÓM LỚP CỦA MỘT HỌC PHẦN -->
        <div class="modal fade ctu-modal" id="modalGroupList" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="grpModalTitle">Danh sách nhóm lớp học phần</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
                    </div>
                    <div class="modal-body">
                        <div class="ctu-week-legend mb-2">
                            <span><i class="ctu-week-dot ctu-week-dot--study"></i>x: 12 tuần học</span>
                            <?php if (!empty($regWeekMeta['tet_weeks'])): ?>
                                <span><i class="ctu-week-dot ctu-week-dot--tet"></i>Nghỉ Tết: tuần 5–6</span>
                            <?php endif; ?>
                            <span><i class="ctu-week-dot ctu-week-dot--exam"></i>Ôn &amp; thi: tuần <?= min($regWeekMeta['exam_weeks']) ?>–<?= max($regWeekMeta['exam_weeks']) ?></span>
                        </div>

                        <div class="ctu-table-wrap">
                            <table class="ctu-table">
                                <thead>
                                    <tr>
                                        <th class="text-center" style="width: 52px;">Nhóm</th>
                                        <th style="width: 106px;">Lớp học phần</th>
                                        <th class="text-center" style="width: 64px;">Thứ</th>
                                        <th class="text-center" style="width: 112px;">Tiết học</th>
                                        <th class="text-center" style="width: 82px;">Phòng</th>
                                        <th class="text-center">
                                            <div class="mb-1">Tuần học 1–<?= (int)$regWeekMeta['total_weeks'] ?></div>
                                            <?= renderWeekMatrixHeader($regWeekMeta) ?>
                                        </th>
                                        <th style="width: 165px;">Cán bộ giảng dạy</th>
                                        <th class="text-center" style="width: 78px;">Còn lại</th>
                                        <th class="text-center" style="width: 108px;">Thao tác</th>
                                    </tr>
                                </thead>
                                <tbody id="grpModalTbody"></tbody>
                            </table>
                        </div>

                        <form id="grpSelectForm" method="POST" action="dang_ky.php?tab=dang_ky" style="display:none;">
                            <input type="hidden" name="action" value="select_group">
                            <input type="hidden" name="ma_mon" id="grpFormMaMon">
                            <input type="hidden" name="ma_lop" id="grpFormMaLop">
                        </form>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
                    </div>
                </div>
            </div>
        </div>

        <?php
        // Chuẩn bị JSON an toàn cho Modal chọn nhóm
        $jsGroupCatalog = [];
        foreach ($dkRows as $row) {
            $mCode = $row['ma_mon'];
            $items = [];
            foreach ($row['open_classes'] as $cl) {
                $clSess = $cl['sessions'] ?? [];
                $isNoTkb = ((int)$cl['Khong_xep_TKB'] === 1 || empty($clSess));
                $sessArr = [];
                if (!$isNoTkb) {
                    foreach ($clSess as $ss) {
                        $sessArr[] = [
                            'thu'       => formatThuLabel((int)$ss['Thu']),
                            'tiet_mask' => formatTietMask((int)$ss['Tiet_bat_dau'], (int)$ss['So_tiet'], 12),
                            'tiet_tip'  => formatTietHoc((int)$ss['Tiet_bat_dau'], (int)$ss['So_tiet']),
                            'phong'     => $ss['Ma_phong'],
                        ];
                    }
                }
                $items[] = [
                    'ma_lop'       => $cl['Ma_lop'],
                    'ma_nhom'      => $cl['Ma_nhom'],
                    'no_tkb'       => $isNoTkb,
                    'sessions'     => $sessArr,
                    'week_html'    => renderWeekMatrixRow($cl['Tuan_hoc'], $regWeekMeta),
                    'gv'           => !empty($cl['Ten_GV']) ? trim(($cl['Hoc_ham_hoc_vi'] ?? '') . ' ' . $cl['Ten_GV']) : 'Chưa phân công',
                    'si_so_max'    => (int)$cl['Si_so_toi_da'],
                    'con_lai'      => max(0, (int)$cl['Si_so_toi_da'] - (int)$cl['Si_so_hien_tai']),
                ];
            }
            $jsGroupCatalog[$mCode] = [
                'ten_mon'  => $row['ten_mon'],
                'so_tc'    => $row['so_tc'],
                'reg_lop'  => $row['reg_item']['Ma_lop'] ?? '',
                'pend_lop' => $row['pend_item']['Ma_lop'] ?? '',
                'classes'  => $items,
            ];
        }
        ?>
        <script>
        const GROUP_CATALOG = <?= json_encode($jsGroupCatalog, JSON_UNESCAPED_UNICODE) ?>;
        const IS_DKHP_OPEN = <?= $isDkhpOpen ? 'true' : 'false' ?>;

        function escH(s) {
            return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
        }

        function chooseGroupFromModal(maMon, maLop) {
            document.getElementById('grpFormMaMon').value = maMon;
            document.getElementById('grpFormMaLop').value = maLop;
            document.getElementById('grpSelectForm').submit();
        }

        function openGroupModal(maMon) {
            const info = GROUP_CATALOG[maMon];
            if (!info) return;
            document.getElementById('grpModalTitle').textContent = 'Danh sách nhóm lớp: ' + maMon + ' – ' + info.ten_mon + ' (' + info.so_tc + ' TC)';
            const tbody = document.getElementById('grpModalTbody');
            if (!info.classes || info.classes.length === 0) {
                tbody.innerHTML = '<tr><td colspan="9" class="text-center py-3 text-secondary">Chưa có lớp học phần nào được mở cho môn này.</td></tr>';
            } else {
                let html = '';
                for (const c of info.classes) {
                    const isReg = (info.reg_lop === c.ma_lop);
                    const isPend = (info.pend_lop === c.ma_lop);
                    let actHtml = '';
                    if (isReg && !info.pend_lop) {
                        actHtml = '<span class="ctu-tag ctu-tag--success">Đã đăng ký</span>';
                    } else if (isPend) {
                        actHtml = '<span class="ctu-tag ctu-tag--warning">Đang chọn</span>';
                    } else if (c.con_lai <= 0) {
                        actHtml = '<button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm" disabled style="opacity:0.6;cursor:not-allowed;">Hết chỗ</button>';
                    } else if (!IS_DKHP_OPEN) {
                        actHtml = '<span class="small text-secondary">Đang đóng</span>';
                    } else {
                        const btnLabel = info.reg_lop ? 'Đổi nhóm' : 'Chọn nhóm';
                        actHtml = '<button type="button" class="ctu-btn ctu-btn--primary ctu-btn--sm" onclick="chooseGroupFromModal(\'' + escH(maMon) + '\',\'' + escH(c.ma_lop) + '\')">' + btnLabel + '</button>';
                    }

                    const thuHtml = c.no_tkb
                        ? '&mdash;'
                        : '<div class="ctu-session-stack">' + c.sessions.map(s => '<div class="ctu-session-line">' + escH(s.thu) + '</div>').join('') + '</div>';
                    const tietHtml = c.no_tkb
                        ? '<span class="ctu-tag ctu-tag--neutral">Không TKB</span>'
                        : '<div class="ctu-session-stack">' + c.sessions.map(s => '<div class="ctu-session-line" title="' + escH(s.tiet_tip) + '"><span class="tiet-mask">' + escH(s.tiet_mask) + '</span></div>').join('') + '</div>';
                    const phongHtml = c.no_tkb
                        ? '&mdash;'
                        : '<div class="ctu-session-stack">' + c.sessions.map(s => '<div class="ctu-session-line">' + escH(s.phong) + '</div>').join('') + '</div>';

                    html += '<tr>'
                        + '<td class="text-center num fw-semibold">' + escH(c.ma_nhom) + '</td>'
                        + '<td class="code">' + escH(c.ma_lop) + '</td>'
                        + '<td class="text-center num">' + thuHtml + '</td>'
                        + '<td class="text-center">' + tietHtml + '</td>'
                        + '<td class="text-center num">' + phongHtml + '</td>'
                        + '<td class="text-center">' + c.week_html + '</td>'
                        + '<td>' + escH(c.gv) + '</td>'
                        + '<td class="text-center num fw-bold ' + (c.con_lai <= 0 ? 'text-danger' : 'text-success') + '">' + c.con_lai + ' / ' + c.si_so_max + '</td>'
                        + '<td class="text-center">' + actHtml + '</td>'
                        + '</tr>';
                }
                tbody.innerHTML = html;
            }
            bootstrap.Modal.getOrCreateInstance(document.getElementById('modalGroupList')).show();
        }
        </script>

    <?php elseif ($activeTab === 'tkb'): ?>
        <!-- ==================================================================
             TAB 4: THỜI KHÓA BIỂU TRỰC QUAN THEO TUẦN (THỨ 2 - CHỦ NHẬT)
             ================================================================== -->
        <?php
        $tkbTotalWks = (int)$tkbWeekMeta['total_weeks'];
        $termStartDT = new DateTimeImmutable($tkbTermInfo['Ngay_bat_dau']);
        $wkStartDT   = $termStartDT->modify('+' . (($tkbWeek - 1) * 7) . ' days');
        $wkEndDT     = $wkStartDT->modify('+6 days');
        $isCurWkTet  = in_array($tkbWeek, $tkbWeekMeta['tet_weeks'], true);
        $isCurWkExam = in_array($tkbWeek, $tkbWeekMeta['exam_weeks'], true);
        $pastStudyWks = array_filter($tkbWeekMeta['study_weeks_array'], fn($w) => $w <= $tkbWeek);
        $nearestStudyWk = !empty($pastStudyWks) ? max($pastStudyWks) : 1;
        $todayIsoDate = (new DateTimeImmutable('today'))->format('Y-m-d');

        // Xác định các lớp diễn ra trong tuần $tkbWeek
        $gridCells = []; // [thu][tiet_bd] => classRow
        $coveredSlots = []; // [thu][tiet] => true
        $shCells = []; // [thu][tiet] => shcvhtRow
        $maxPeriodUsed = 10;
        $noTkbInWeek = [];
        $activeInWeekCount = 0;

        foreach ($tkbClasses as $cl) {
            $clsWks = array_filter(array_map('intval', explode(',', (string)$cl['Tuan_hoc'])));
            if (!empty($clsWks) && !in_array($tkbWeek, $clsWks, true)) {
                continue;
            }
            if ((int)$cl['Khong_xep_TKB'] === 1 || empty($cl['Thu']) || empty($cl['Tiet_bat_dau'])) {
                $noTkbInWeek[] = $cl;
                continue;
            }
            $thu = (int)$cl['Thu'];
            $tbd = (int)$cl['Tiet_bat_dau'];
            $len = max(1, (int)$cl['So_tiet']);
            if ($tbd + $len - 1 > $maxPeriodUsed) {
                $maxPeriodUsed = min(12, $tbd + $len - 1);
            }
            $gridCells[$thu][$tbd] = $cl;
            for ($p = $tbd + 1; $p < $tbd + $len; $p++) {
                $coveredSlots[$thu][$p] = true;
            }
            $activeInWeekCount++;
        }

        // Gắn lịch SHCVHT vào đúng các tuần trong Tuan_sinh_hoat
        if (!empty($tkbShcvht)) {
            $shWks = parseShcvhtWeeks((string)$tkbShcvht['Tuan_sinh_hoat'], $tkbTotalWks);
            if (in_array($tkbWeek, $shWks, true)) {
                $shThu  = (int)$tkbShcvht['Thu'];
                $shTiet = (int)$tkbShcvht['Tiet_bat_dau'];
                $shCells[$shThu][$shTiet] = $tkbShcvht;
                if ($shTiet > $maxPeriodUsed) {
                    $maxPeriodUsed = min(12, $shTiet);
                }
            }
        }

        $periodTimes = [];
        foreach (getCtuPeriodTimes() as $pNum => $pPair) {
            $periodTimes[$pNum] = $pPair[0] . '–' . $pPair[1];
        }
        $dayNames = [2 => 'Thứ 2', 3 => 'Thứ 3', 4 => 'Thứ 4', 5 => 'Thứ 5', 6 => 'Thứ 6', 7 => 'Thứ 7', 8 => 'Chủ nhật'];
        ?>

        <form method="GET" action="dang_ky.php" class="ctu-filter-bar">
            <input type="hidden" name="tab" value="tkb">
            <div class="ctu-filter-group">
                <div class="ctu-field">
                    <label for="fTkbTerm">Học kỳ xem TKB</label>
                    <select id="fTkbTerm" name="tkb_term" class="ctu-select num" style="min-width: 245px;" onchange="this.form.submit()">
                        <?php foreach ($tkbTermOptions as $k => $lbl): ?>
                            <option value="<?= e($k) ?>" <?= $tkbTermKey === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="ctu-field">
                    <label for="fTkbWeek">Tuần học</label>
                    <select id="fTkbWeek" name="tkb_week" class="ctu-select num" style="min-width: 310px;" onchange="this.form.submit()">
                        <?php for ($w = 1; $w <= $tkbTotalWks; $w++):
                            $ws = $termStartDT->modify('+' . (($w - 1) * 7) . ' days');
                            $we = $ws->modify('+6 days');
                            $tag = in_array($w, $tkbWeekMeta['tet_weeks'], true)
                                ? ' — Nghỉ Tết Nguyên đán'
                                : (in_array($w, $tkbWeekMeta['exam_weeks'], true) ? ' — Ôn tập & Thi' : '');
                        ?>
                            <option value="<?= $w ?>" <?= $tkbWeek === $w ? 'selected' : '' ?>>
                                Tuần <?= $w ?>: <?= $ws->format('d/m/Y') ?> – <?= $we->format('d/m/Y') ?><?= $tag ?>
                            </option>
                        <?php endfor; ?>
                    </select>
                </div>
            </div>

            <div class="d-flex align-items-center gap-1">
                <a class="ctu-btn ctu-btn--secondary ctu-btn--sm <?= $tkbWeek <= 1 ? 'disabled' : '' ?>"
                   href="<?= e(appUrl('sinh_vien/dang_ky.php?tab=tkb&tkb_term=' . urlencode($tkbTermKey) . '&tkb_week=' . max(1, $tkbWeek - 1))) ?>">
                    &lsaquo; Tuần trước
                </a>
                <a class="ctu-btn ctu-btn--primary ctu-btn--sm"
                   href="<?= e(appUrl('sinh_vien/dang_ky.php?tab=tkb&tkb_term=' . urlencode($tkbTodayTermKey) . '&tkb_week=' . $tkbTodayWeek)) ?>">
                    Hôm nay
                </a>
                <a class="ctu-btn ctu-btn--secondary ctu-btn--sm <?= $tkbWeek >= $tkbTotalWks ? 'disabled' : '' ?>"
                   href="<?= e(appUrl('sinh_vien/dang_ky.php?tab=tkb&tkb_term=' . urlencode($tkbTermKey) . '&tkb_week=' . min($tkbTotalWks, $tkbWeek + 1))) ?>">
                    Tuần sau &rsaquo;
                </a>
            </div>
        </form>

        <?php if ($isCurWkTet): ?>
            <div class="ctu-alert ctu-alert--warning d-flex align-items-center justify-content-between flex-wrap gap-2">
                <span><strong>Tuần <?= $tkbWeek ?> (<?= $wkStartDT->format('d/m') ?> – <?= $wkEndDT->format('d/m/Y') ?>)</strong> thuộc giai đoạn Nghỉ Tết Nguyên đán &mdash; không có lịch học trên lớp.</span>
                <a href="<?= e(appUrl('sinh_vien/dang_ky.php?tab=tkb&tkb_term=' . urlencode($tkbTermKey) . '&tkb_week=' . $nearestStudyWk)) ?>"
                   class="ctu-btn ctu-btn--secondary ctu-btn--sm">
                    Xem tuần học gần nhất (Tuần <?= $nearestStudyWk ?>)
                </a>
            </div>
        <?php elseif ($isCurWkExam): ?>
            <div class="ctu-alert ctu-alert--info d-flex align-items-center justify-content-between flex-wrap gap-2">
                <span><strong>Tuần <?= $tkbWeek ?> (<?= $wkStartDT->format('d/m') ?> – <?= $wkEndDT->format('d/m/Y') ?>)</strong> thuộc giai đoạn Ôn tập &amp; Thi kết thúc học phần &mdash; không có lịch học trên lớp.</span>
                <a href="<?= e(appUrl('sinh_vien/dang_ky.php?tab=tkb&tkb_term=' . urlencode($tkbTermKey) . '&tkb_week=' . $nearestStudyWk)) ?>"
                   class="ctu-btn ctu-btn--primary ctu-btn--sm">
                    Xem tuần học gần nhất (Tuần <?= $nearestStudyWk ?>)
                </a>
            </div>
        <?php endif; ?>

        <div class="ctu-table-wrap">
            <table class="ctu-tkb-table">
                <thead>
                    <tr>
                        <th style="width: 96px;">Tiết / Giờ</th>
                        <?php for ($d = 2; $d <= 8; $d++):
                            $dayDT = $wkStartDT->modify('+' . ($d - 2) . ' days');
                            $isTodayCol = ($dayDT->format('Y-m-d') === $todayIsoDate);
                        ?>
                            <th class="<?= $isTodayCol ? 'ctu-tkb-today-col' : '' ?>">
                                <div><?= $dayNames[$d] ?></div>
                                <div class="small fw-normal num" style="font-size:0.72rem;color:<?= $isTodayCol ? 'var(--ctu-primary)' : 'var(--ctu-text-secondary)' ?>;">
                                    <?= $dayDT->format('d/m') ?>
                                </div>
                            </th>
                        <?php endfor; ?>
                    </tr>
                </thead>
                <tbody>
                    <tr class="ctu-tkb-divider">
                        <td colspan="8">Buổi sáng &mdash; Tiết 1–5 &middot; 07:00 – 11:30</td>
                    </tr>
                    <?php for ($p = 1; $p <= $maxPeriodUsed; $p++): ?>
                        <?php if ($p === 6): ?>
                            <tr class="ctu-tkb-divider">
                                <td colspan="8">Buổi chiều &mdash; Tiết 6–10 &middot; 13:30 – 17:50</td>
                            </tr>
                        <?php elseif ($p === 11): ?>
                            <tr class="ctu-tkb-divider">
                                <td colspan="8">Buổi tối &mdash; Tiết 11–12 &middot; 18:00 – 19:40</td>
                            </tr>
                        <?php endif; ?>
                        <tr>
                            <td class="ctu-tkb-period <?= $p === 10 ? 'ctu-tkb-period--sh' : '' ?>">
                                <div class="ctu-tkb-period-num">Tiết <?= $p ?></div>
                                <div class="ctu-tkb-period-time"><?= $periodTimes[$p] ?></div>
                                <?php if ($p === 10): ?>
                                    <div class="small" style="font-size:0.65rem;color:#166534;">SH lớp</div>
                                <?php endif; ?>
                            </td>
                            <?php for ($d = 2; $d <= 8; $d++):
                                $cellDayDT = $wkStartDT->modify('+' . ($d - 2) . ' days');
                                $isTodayCell = ($cellDayDT->format('Y-m-d') === $todayIsoDate);
                                if (isset($coveredSlots[$d][$p])) {
                                    continue;
                                }
                                if (isset($gridCells[$d][$p])):
                                    $cl = $gridCells[$d][$p];
                                    $span = max(1, min($maxPeriodUsed - $p + 1, (int)$cl['So_tiet']));
                                    $isPend = ($cl['Trang_thai_DK'] === 'Cho_dang_ky');
                                    $ovSh = null;
                                    for ($sp = $p; $sp < $p + $span; $sp++) {
                                        if (isset($shCells[$d][$sp])) {
                                            $ovSh = $shCells[$d][$sp];
                                            break;
                                        }
                                    }
                            ?>
                                    <td rowspan="<?= $span ?>" class="<?= $isTodayCell ? 'ctu-tkb-today-cell' : '' ?>">
                                        <div class="ctu-tkb-card <?= $isPend ? 'ctu-tkb-card--pending' : '' ?>">
                                            <div class="ctu-tkb-card-code">
                                                <?= e($cl['Ma_mon']) ?> &middot; Nhóm <?= e($cl['Ma_nhom']) ?>
                                                <?php if ($isPend): ?><span class="ms-1 small">[Chờ ĐK]</span><?php endif; ?>
                                            </div>
                                            <div class="ctu-tkb-card-name"><?= e($cl['Ten_mon']) ?></div>
                                            <div class="ctu-tkb-card-meta">
                                                <div><strong>Phòng:</strong> <?= e($cl['Ma_phong']) ?></div>
                                                <?php if (!empty($cl['Ten_GV'])): ?>
                                                    <div>GV: <?= e($cl['Ten_GV']) ?></div>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <?php if ($ovSh):
                                            $cvTen = trim(($ovSh['CV_Hoc_ham'] ?? '') . ' ' . ($ovSh['CV_Ho_ten'] ?? ''));
                                        ?>
                                            <div class="ctu-tkb-card ctu-tkb-card--shcvht mt-1">
                                                <div class="ctu-tkb-card-code">Sinh hoạt cố vấn học tập</div>
                                                <div class="ctu-tkb-card-meta">
                                                    <div><strong>Phòng:</strong> <?= e($ovSh['Ma_phong']) ?> &middot; Tiết <?= (int)$ovSh['Tiet_bat_dau'] ?></div>
                                                    <?php if ($cvTen !== ''): ?><div>CVHT: <?= e($cvTen) ?></div><?php endif; ?>
                                                </div>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                <?php elseif (isset($shCells[$d][$p])):
                                    $sh = $shCells[$d][$p];
                                    $cvTen = trim(($sh['CV_Hoc_ham'] ?? '') . ' ' . ($sh['CV_Ho_ten'] ?? ''));
                                ?>
                                    <td class="<?= $isTodayCell ? 'ctu-tkb-today-cell' : '' ?>">
                                        <div class="ctu-tkb-card ctu-tkb-card--shcvht">
                                            <div class="ctu-tkb-card-code">Sinh hoạt cố vấn học tập</div>
                                            <div class="ctu-tkb-card-name">Lớp <?= e($sh['Ma_lop_CN']) ?></div>
                                            <div class="ctu-tkb-card-meta">
                                                <div><strong>Phòng:</strong> <?= e($sh['Ma_phong']) ?></div>
                                                <?php if ($cvTen !== ''): ?><div>CVHT: <?= e($cvTen) ?></div><?php endif; ?>
                                            </div>
                                        </div>
                                    </td>
                                <?php else: ?>
                                    <td class="<?= $isTodayCell ? 'ctu-tkb-today-cell' : '' ?>"></td>
                                <?php endif; ?>
                            <?php endfor; ?>
                        </tr>
                    <?php endfor; ?>
                </tbody>
            </table>
        </div>

        <?php if (!empty($noTkbInWeek)): ?>
            <div class="ctu-box ctu-box--alt mt-3">
                <div class="fw-bold small text-primary mb-1">Học phần không xếp lịch cố định trong học kỳ này:</div>
                <ul class="small mb-0 ps-3">
                    <?php foreach ($noTkbInWeek as $nt): ?>
                        <li>
                            <strong class="num"><?= e($nt['Ma_mon']) ?></strong> &ndash; <?= e($nt['Ten_mon']) ?>
                            (Nhóm <?= e($nt['Ma_nhom']) ?>, <?= (int)$nt['So_tin_chi'] ?> TC
                            <?= !empty($nt['Ten_GV']) ? ' · GV: ' . e(trim(($nt['Hoc_ham_hoc_vi'] ?? '') . ' ' . $nt['Ten_GV'])) : '' ?>)
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

    <?php elseif ($activeTab === 'hoc_phi'): ?>
        <!-- ==================================================================
             TAB 5: THÔNG TIN HỌC PHÍ TẠM TÍNH
             ================================================================== -->
        <form method="GET" action="dang_ky.php" class="ctu-filter-bar">
            <input type="hidden" name="tab" value="hoc_phi">
            <div class="ctu-filter-group">
                <div class="ctu-field">
                    <label for="fHpTerm">Học kỳ xem học phí</label>
                    <select id="fHpTerm" name="hp_term" class="ctu-select num" style="min-width: 245px;" onchange="this.form.submit()">
                        <?php foreach ($hpTermOpts as $k => $lbl): ?>
                            <option value="<?= e($k) ?>" <?= $hpTermKey === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="ctu-btn ctu-btn--primary">Xem học phí</button>
            </div>
            <div class="small text-secondary num">
                Khối ngành <strong><?= e($sv['Khoi_nganh']) ?></strong> &middot;
                Đại cương: <strong><?= number_format($hpRates['DAI_CUONG']['dg'], 0, ',', '.') ?>đ/TC</strong> &middot;
                Chuyên ngành: <strong><?= number_format($hpRates['CHUYEN_NGANH']['dg'], 0, ',', '.') ?>đ/TC</strong>
            </div>
        </form>

        <div class="ctu-table-wrap mb-3">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th class="text-center" style="width: 50px;">STT</th>
                        <th style="width: 105px;">Mã học phần</th>
                        <th>Tên học phần</th>
                        <th class="text-center" style="width: 96px;">TC học phí</th>
                        <th class="text-end" style="width: 125px;">Mức phí/TC</th>
                        <th class="text-end" style="width: 138px;">Mức miễn giảm/TC</th>
                        <th class="text-end" style="width: 145px;">Thành tiền</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($hpRows)): ?>
                        <tr>
                            <td colspan="7" class="text-center py-4 text-secondary">
                                Chưa có học phần đăng ký chính thức tính học phí trong học kỳ này.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($hpRows as $i => $hr): ?>
                            <tr>
                                <td class="text-center num text-secondary"><?= $i + 1 ?></td>
                                <td class="code"><?= e($hr['ma_mon']) ?></td>
                                <td>
                                    <?= e($hr['ten_mon']) ?>
                                    <span class="ctu-tag ctu-tag--neutral ms-1">
                                        <?= $hr['khoi'] === 'DAI_CUONG' ? 'Đại cương' : 'Chuyên ngành' ?>
                                    </span>
                                    <?php if (!empty($hr['is_withdrawn'])): ?>
                                        <span class="ctu-tag ctu-tag--warning ms-1" title="Học phần đã rút (điểm W) vẫn đóng đủ học phí">Đã rút (W)</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center num"><?= $hr['tc'] ?></td>
                                <td class="text-end num"><?= number_format($hr['don_gia'], 0, ',', '.') ?> đ</td>
                                <td class="text-end num"><?= number_format($hr['mien_giam'], 0, ',', '.') ?> đ</td>
                                <td class="text-end num fw-semibold"><?= number_format($hr['thanh_tien'], 0, ',', '.') ?> đ</td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="3" class="text-end">Tổng số tín chỉ:</td>
                        <td class="text-center num text-primary"><?= $hpTotalTC ?></td>
                        <td colspan="2" class="text-end">Tổng cộng:</td>
                        <td class="text-end num"><?= number_format($hpTotalRaw, 0, ',', '.') ?> đ</td>
                    </tr>
                    <tr>
                        <td colspan="6" class="text-end">Phải đóng:</td>
                        <td class="text-end num text-primary fs-6"><?= number_format($hpTotalPay, 0, ',', '.') ?> đ</td>
                    </tr>
                    <tr>
                        <td colspan="6" class="text-end">
                            Tổng cộng đã đóng<?= $hpPaidDate ? ' &middot; ' . e(date('d/m/Y', strtotime($hpPaidDate))) : '' ?>:
                        </td>
                        <td class="text-end num text-success"><?= number_format($hpPaid, 0, ',', '.') ?> đ</td>
                    </tr>
                    <tr>
                        <td colspan="6" class="text-end">Còn phải đóng:</td>
                        <?php $remainFee = max(0, $hpTotalPay - $hpPaid); ?>
                        <td class="text-end num <?= $remainFee > 0 ? 'text-danger' : 'text-success' ?>">
                            <?= number_format($remainFee, 0, ',', '.') ?> đ
                        </td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <?php if ($remainFee > 0): ?>
            <?php
            $qrMemo    = "HP {$hpNH} {$hpHK} {$maSV}";
            $qrPayload = "VCB 101928374650 | CTU | {$remainFee} VND | {$qrMemo}";
            $qrSvgHtml = CtuOfflineQrSvg::renderSvg($qrPayload, 212);
            $hpTermDisplay = ($hknhMap[$hpTermKey]['Ten_HK'] ?? $hpHK) . ' — Năm học ' . str_replace('-', '–', (string)($hknhMap[$hpTermKey]['Ten_nam_hoc'] ?? $hpNH));
            ?>
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 p-3 mb-3 rounded-3"
                 style="background: var(--ctu-primary-tint); border: 1px solid #c5daf0;">
                <div>
                    <div class="fw-bold" style="color: var(--ctu-primary-dark);">
                        Cổng thanh toán học phí trực tuyến — Đại học Cần Thơ
                    </div>
                    <div class="small text-secondary">
                        Số tiền còn phải đóng kỳ <strong><?= e($hpTermDisplay) ?></strong>:
                        <strong class="num text-danger"><?= number_format($remainFee, 0, ',', '.') ?> đ</strong>
                        &middot; Tự động gạch nợ công nợ ngay sau khi giao dịch thành công.
                    </div>
                </div>
                <button type="button" class="ctu-btn ctu-btn--primary" data-bs-toggle="modal" data-bs-target="#modalQrTuition">
                    <i class="fa-solid fa-qrcode me-1" aria-hidden="true"></i>
                    Thanh toán học phí trực tuyến
                </button>
            </div>

            <!-- MODAL CỔNG THANH TOÁN HỌC PHÍ TRỰC TUYẾN ĐHCT -->
            <div class="modal fade ctu-modal" id="modalQrTuition" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-lg modal-dialog-centered">
                    <form method="POST" action="dang_ky.php?tab=hoc_phi&hp_term=<?= urlencode($hpTermKey) ?>" class="modal-content">
                        <input type="hidden" name="action" value="pay_tuition_qr">
                        <input type="hidden" name="hp_term" value="<?= e($hpTermKey) ?>">
                        <div class="modal-header">
                            <h5 class="modal-title">
                                <i class="fa-solid fa-qrcode me-2 text-primary" aria-hidden="true"></i>
                                Cổng thanh toán học phí trực tuyến ĐHCT
                            </h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
                        </div>
                        <div class="modal-body">
                            <div class="row g-3 align-items-center">
                                <div class="col-md-5 text-center">
                                    <div class="p-3 bg-white rounded-3 d-inline-block" style="border: 1px solid var(--ctu-border);">
                                        <div class="small fw-bold mb-2" style="color: var(--ctu-primary);">
                                            QUÉT MÃ QR CHUYỂN KHOẢN
                                        </div>
                                        <div class="d-inline-block p-1 bg-white rounded-2">
                                            <?= $qrSvgHtml ?>
                                        </div>
                                        <div class="small text-secondary mt-2 num">
                                            Vietcombank &middot; <strong>101928374650</strong>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-7">
                                    <div class="small fw-bold text-uppercase text-secondary mb-2">
                                        Thông tin chuyển khoản định danh
                                    </div>
                                    <table class="ctu-info-table mb-3">
                                        <tbody>
                                            <tr>
                                                <th style="width: 145px;">Ngân hàng</th>
                                                <td class="fw-semibold">Ngân hàng TMCP Ngoại thương Việt Nam (Vietcombank) — Trường Đại học Cần Thơ</td>
                                            </tr>
                                            <tr>
                                                <th>Số tài khoản</th>
                                                <td>
                                                    <div class="d-flex align-items-center justify-content-between gap-2">
                                                        <span class="code fw-bold fs-6" id="qrAccNum">101928374650</span>
                                                        <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm" onclick="copyQrText('qrAccNum', this)">Sao chép</button>
                                                    </div>
                                                </td>
                                            </tr>
                                            <tr>
                                                <th>Học kỳ</th>
                                                <td class="num fw-semibold"><?= e($hpTermDisplay) ?></td>
                                            </tr>
                                            <tr>
                                                <th>Số tiền đóng</th>
                                                <td class="num fw-bold text-danger fs-5"><?= number_format($remainFee, 0, ',', '.') ?> đ</td>
                                            </tr>
                                            <tr>
                                                <th>Nội dung CK</th>
                                                <td>
                                                    <div class="d-flex align-items-center justify-content-between gap-2">
                                                        <span class="code fw-bold" style="color: var(--ctu-primary);" id="qrMemoTxt"><?= e($qrMemo) ?></span>
                                                        <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm" onclick="copyQrText('qrMemoTxt', this)">Sao chép</button>
                                                    </div>
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                    <div class="small text-secondary">
                                        Vui lòng giữ nguyên <strong>Nội dung chuyển khoản</strong> và <strong>Số tiền chính xác</strong> để hệ thống tự động đối chiếu và gạch nợ học phí tức thì.
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer justify-content-between flex-wrap gap-2">
                            <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
                            <button type="submit" class="ctu-btn ctu-btn--primary">
                                <i class="fa-solid fa-circle-check me-1" aria-hidden="true"></i>
                                Xác nhận đã chuyển khoản
                            </button>
                        </div>
                    </form>
                </div>
            </div>
            <script>
            function copyQrText(elId, btn) {
                const el = document.getElementById(elId);
                if (!el) return;
                const txt = el.textContent.trim();
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(txt).then(function () {
                        const old = btn.textContent;
                        btn.textContent = 'Đã chép';
                        setTimeout(function () { btn.textContent = old; }, 1400);
                    });
                }
            }
            </script>
        <?php elseif ($hpTotalPay > 0): ?>
            <div class="ctu-alert ctu-alert--success mb-3">
                <span>
                    <i class="fa-solid fa-circle-check me-1" aria-hidden="true"></i>
                    <strong>Đã hoàn tất thanh toán học phí học kỳ này</strong>
                    <?php if ($hpPaidDate): ?>
                        (vào lúc <span class="num"><?= e(date('H:i d/m/Y', strtotime((string)$hpPaidDate))) ?></span>)
                    <?php endif; ?>
                    <?php if (!empty($hpPaidNote)): ?>
                        &middot; <?= e($hpPaidNote) ?>
                    <?php endif; ?>
                </span>
            </div>
        <?php endif; ?>

        <div class="ctu-box ctu-box--alt small text-secondary">
            <div class="fw-bold text-dark mb-1">Ghi chú quy định học phí — Trường Đại học Cần Thơ:</div>
            <ul class="mb-0 ps-3">
                <li>Học phí tạm tính được cập nhật tự động theo kết quả đăng ký học phần chính thức và bảng cấu hình đơn giá khối ngành V áp dụng đồng nhất cho cả 3 học kỳ chính thức.</li>
                <li>Các học phần được xét miễn điểm <code>M</code> không thu học phí; học phần đã rút điểm <code>W</code> trong thời gian rút học phần vẫn phải đóng đủ học phí theo quy định của trường.</li>
                <li>Địa điểm đối chiếu và nộp học phí trực tiếp: <strong><?= e($rules['Noi_dong_hoc_phi']) ?></strong> hoặc qua tài khoản ngân hàng liên kết Đại học Cần Thơ.</li>
            </ul>
        </div>

    <?php elseif ($activeTab === 'rut_hp'): ?>
        <!-- ==================================================================
             TAB 6: RÚT HỌC PHẦN
             ================================================================== -->
        <?php if (!$isRutOpen): ?>
            <?php
            $rutStartText = !empty($rutPeriod['dot']['Thoi_gian_bat_dau'])
                ? date('d/m/Y', strtotime($rutPeriod['dot']['Thoi_gian_bat_dau']))
                : 'chưa thiết lập';
            $rutEndText = !empty($rutPeriod['dot']['Thoi_gian_ket_thuc'])
                ? date('d/m/Y', strtotime($rutPeriod['dot']['Thoi_gian_ket_thuc']))
                : 'chưa thiết lập';
            ?>
            <div class="ctu-alert ctu-alert--danger">
                <span>
                    <i class="fa-solid fa-circle-exclamation me-1" aria-hidden="true"></i>
                    <strong>Thời gian rút học phần từ ngày <?= e($rutStartText) ?> đến ngày <?= e($rutEndText) ?>.</strong>
                    Hiện tại hệ thống đang khóa chức năng rút học phần cho <?= e($regTenHK . ' · ' . $regTenNH) ?>.
                </span>
            </div>
        <?php else: ?>
            <div class="ctu-alert ctu-alert--warning">
                <span>
                    <strong>Đợt rút học phần đang mở:</strong> <?= e($rutPeriod['message']) ?>. Lưu ý: sau khi xác nhận rút, học phần sẽ chuyển sang trạng thái <code>Đã rút (điểm W)</code>, không tính vào GPA/tích lũy nhưng <strong>vẫn phải đóng đủ 100% học phí</strong> theo quy chế và không thể tự khôi phục.
                </span>
            </div>
        <?php endif; ?>

        <?php
        $rutList = array_values(array_filter(
            $regSlipItems,
            fn($r) => in_array($r['Trang_thai_DK'], ['Da_dang_ky', 'Da_rut'], true)
        ));
        ?>
        <div class="ctu-table-wrap">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th class="text-center" style="width: 48px;">STT</th>
                        <th style="width: 96px;">Mã HP</th>
                        <th style="width: 112px;">Mã lớp</th>
                        <th>Tên học phần</th>
                        <th class="text-center" style="width: 60px;">Nhóm</th>
                        <th class="text-center" style="width: 64px;">Tín chỉ</th>
                        <th style="width: 190px;">Cán bộ giảng dạy</th>
                        <th class="text-center" style="width: 120px;">Trạng thái</th>
                        <th class="text-center" style="width: 128px;">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rutList)): ?>
                        <tr>
                            <td colspan="9" class="text-center py-4 text-secondary">
                                Bạn chưa có học phần đăng ký chính thức nào trong <strong><?= e($regTenHK . ' · ' . $regTenNH) ?></strong>.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rutList as $i => $rl):
                            $isWithdrawn = ($rl['Trang_thai_DK'] === 'Da_rut');
                        ?>
                            <tr class="<?= $isWithdrawn ? 'row-muted' : '' ?>">
                                <td class="text-center num text-secondary"><?= $i + 1 ?></td>
                                <td class="code"><?= e($rl['Ma_mon']) ?></td>
                                <td class="num fw-semibold"><?= e($rl['Ma_lop']) ?></td>
                                <td><?= e($rl['Ten_mon']) ?></td>
                                <td class="text-center num"><?= e($rl['Ma_nhom']) ?></td>
                                <td class="text-center num"><?= (int)$rl['So_tin_chi'] ?></td>
                                <td><?= !empty($rl['Ten_GV']) ? e(trim(($rl['Hoc_ham_hoc_vi'] ?? '') . ' ' . $rl['Ten_GV'])) : '&mdash;' ?></td>
                                <td class="text-center">
                                    <?php if ($isWithdrawn): ?>
                                        <span class="ctu-tag ctu-tag--neutral">Đã rút HP</span>
                                    <?php else: ?>
                                        <span class="ctu-tag ctu-tag--success">Đã đăng ký</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if (!$isWithdrawn && $isRutOpen): ?>
                                        <form method="POST" action="dang_ky.php?tab=rut_hp"
                                              onsubmit="return confirm('Xác nhận RÚT học phần [<?= e($rl['Ma_mon'] . ' – ' . $rl['Ten_mon']) ?>] (Lớp <?= e($rl['Ma_lop']) ?>)?');">
                                            <input type="hidden" name="action" value="withdraw_course">
                                            <input type="hidden" name="ma_lop" value="<?= e($rl['Ma_lop']) ?>">
                                            <button type="submit" class="ctu-btn ctu-btn--danger-outline ctu-btn--sm">Rút học phần</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="small text-secondary"><?= $isWithdrawn ? 'Đã rút' : 'Đang khóa' ?></span>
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

<?php renderLayoutFooter(); ?>
