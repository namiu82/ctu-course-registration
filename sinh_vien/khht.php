<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';

$user = requireRole(['SINH_VIEN']);
$maSV = $user['username'];

// Hồ sơ SV + Cố vấn học tập + Mốc năm tuyển sinh (quy chế tối đa 9 năm)
$stSV = $pdo->prepare("
    SELECT sv.*, n.Ten_nganh, n.Tong_tin_chi, dv.Nhom_khoa,
           kh.Nam_tuyen_sinh,
           lcn.Ma_CB_co_van, cb.Ho_ten AS CV_Ho_ten, cb.Hoc_ham_hoc_vi AS CV_Hoc_ham,
           cb.Email AS CV_Email, cb.SDT AS CV_SDT
    FROM SINH_VIEN sv
    JOIN NGANH_DAO_TAO n ON sv.Ma_nganh = n.Ma_nganh
    JOIN DON_VI dv ON n.Ma_DV = dv.Ma_DV
    JOIN KHOA_HOC kh ON sv.Ma_khoa = kh.Ma_khoa
    JOIN LOP_CHUYEN_NGANH lcn ON sv.Ma_lop_CN = lcn.Ma_lop_CN
    LEFT JOIN CAN_BO cb ON lcn.Ma_CB_co_van = cb.Ma_CB
    WHERE sv.Ma_SV = :sv
    LIMIT 1
");
$stSV->execute(['sv' => $maSV]);
$sv = $stSV->fetch();

if (!$sv) {
    renderLayoutHeader($pdo, 'sinh_vien', 'Kế hoạch học tập', 'khht');
    echo '<div class="ctu-alert ctu-alert--danger">Không tìm thấy thông tin sinh viên.</div>';
    renderLayoutFooter();
    exit;
}

// Đảm bảo sinh viên luôn có bản ghi KE_HOACH_HOC_TAP
$stKH = $pdo->prepare("SELECT Ma_KH FROM KE_HOACH_HOC_TAP WHERE Ma_SV = :sv LIMIT 1");
$stKH->execute(['sv' => $maSV]);
$maKH = $stKH->fetchColumn();
if (!$maKH) {
    $maKH = 'KH_' . $maSV;
    $pdo->prepare("INSERT INTO KE_HOACH_HOC_TAP (Ma_KH, Ma_SV, Ngay_tao, Lan_cap_nhat_cuoi) VALUES (:kh, :sv, NOW(), NOW())")
        ->execute(['kh' => $maKH, 'sv' => $maSV]);
}
$maKH = (string)$maKH;

// Học kỳ đang học (khóa toàn bộ từ kỳ này trở về trước) & học kỳ mặc định mở KHHT/ĐKHP
$studySem = getCurrentStudySemester($pdo);
$regSem   = getActiveRegistrationSemester($pdo);

$studyOrder = $studySem ? ((int)$studySem['Nam_bat_dau'] * 10 + (int)$studySem['Thu_tu']) : 0;

// Trạng thái đợt LAP_KHHT động qua isPeriodOpen()
$khhtPeriod = isPeriodOpen($pdo, 'LAP_KHHT', null, null, $sv['Ma_khoa'], (int)$sv['Nhom_khoa']);
$canEditPeriod = (bool)$khhtPeriod['is_open'];

$minAllowYearStart = (int)$sv['Nam_tuyen_sinh'];
$maxAllowYearStart = $minAllowYearStart + 8; // Thời gian đào tạo tối đa 9 năm theo QĐ 3266

// Danh sách Năm học & Học kỳ trong phạm vi tối đa 9 năm của khóa (mới nhất lên đầu)
$allYears = $pdo->query("SELECT Ma_nam_hoc, Ten_nam_hoc, Nam_bat_dau FROM NAM_HOC ORDER BY Nam_bat_dau DESC")->fetchAll();
$allowedYears = array_values(array_filter(
    $allYears,
    fn(array $y): bool => (int)$y['Nam_bat_dau'] >= $minAllowYearStart && (int)$y['Nam_bat_dau'] <= $maxAllowYearStart
));
$yearByCode = [];
foreach ($allYears as $y) {
    $yearByCode[$y['Ma_nam_hoc']] = $y;
}

$allHKNH = $pdo->query("
    SELECT h.Ma_nam_hoc, nh.Ten_nam_hoc, nh.Nam_bat_dau, h.Ma_HK, hk.Ten_HK, hk.Thu_tu, h.Trang_thai
    FROM HOC_KY_NAM_HOC h
    JOIN NAM_HOC nh ON h.Ma_nam_hoc = nh.Ma_nam_hoc
    JOIN HOC_KY hk ON h.Ma_HK = hk.Ma_HK
    ORDER BY nh.Nam_bat_dau DESC, hk.Thu_tu ASC
")->fetchAll();

$hknhMap = [];
foreach ($allHKNH as $t) {
    $ord = (int)$t['Nam_bat_dau'] * 10 + (int)$t['Thu_tu'];
    $t['order_val'] = $ord;
    $hknhMap[$t['Ma_nam_hoc'] . '|' . $t['Ma_HK']] = $t;
}

$isCanhBao = ($sv['Trang_thai_hoc'] === 'Canh_bao');

// Hàm tiện ích lấy trần tín chỉ kỳ chọn từ QUY_DINH_DANG_KY
function getKhhtTermCreditCap(PDO $pdo, string $maNH, string $maHK, bool $isCanhBao): int
{
    $rules = getRegistrationRules($pdo, $maNH, $maHK);
    return $isCanhBao ? (int)$rules['Tin_chi_toi_da_canh_bao'] : (int)$rules['Tin_chi_toi_da'];
}

// Tập môn đã Đạt/Miễn, môn có điểm lịch sử (phục vụ Học lại/Cải thiện), và môn đang có lớp đăng ký theo kỳ
$stHist = $pdo->prepare("
    SELECT l.Ma_mon, l.Ma_nam_hoc, l.Ma_HK,
           ct.Trang_thai_DK, ct.Trang_thai_qua_mon, ct.Diem_so, ct.Diem_chu, ct.Diem_he_4, ct.La_diem_mien
    FROM CHI_TIET_DANG_KY ct
    JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
    JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
    WHERE dk.Ma_SV = :sv
      AND ct.Trang_thai_DK IN ('Da_dang_ky', 'Cho_dang_ky')
");
$stHist->execute(['sv' => $maSV]);
$passedCourses = [];      // Ma_mon => 'Dat' | 'Mien'
$studyingCourses = [];    // Ma_mon => true
$enrolledByTerm = [];     // "NH|HK|Ma_mon" => true
$gradedHistory = [];      // Ma_mon => thông tin điểm cao nhất (kể cả M và A để khóa cải thiện đúng quy chế)

foreach ($stHist->fetchAll() as $hr) {
    $mon = $hr['Ma_mon'];
    $tk  = $hr['Ma_nam_hoc'] . '|' . $hr['Ma_HK'] . '|' . $mon;
    $enrolledByTerm[$tk] = true;

    $isMien = ((int)$hr['La_diem_mien'] === 1 || $hr['Trang_thai_qua_mon'] === 'Mien' || $hr['Diem_chu'] === 'M');
    if ($isMien) {
        $passedCourses[$mon] = 'Mien';
        $gradedHistory[$mon] = [
            'Diem_so'            => null,
            'Diem_chu'           => 'M',
            'Diem_he_4'          => null,
            'Trang_thai_qua_mon' => 'Mien',
            'is_exempt'          => true,
            'is_grade_a'         => false,
        ];
        continue;
    }

    if ($hr['Trang_thai_qua_mon'] === 'Dat') {
        $passedCourses[$mon] = 'Dat';
    } elseif ($hr['Trang_thai_qua_mon'] === 'Dang_hoc') {
        $studyingCourses[$mon] = true;
    }

    if (in_array($hr['Trang_thai_qua_mon'], ['Dat', 'Khong_dat'], true) && $hr['Diem_so'] !== null) {
        $dSo = (float)$hr['Diem_so'];
        $dChu = (string)($hr['Diem_chu'] ?? convertScoreToCTU($dSo, false)['diem_chu']);
        $d4   = $hr['Diem_he_4'] !== null ? (float)$hr['Diem_he_4'] : (float)convertScoreToCTU($dSo, false)['diem_he_4'];
        $prevExempt = !empty($gradedHistory[$mon]['is_exempt']);
        if (!$prevExempt && (!isset($gradedHistory[$mon]) || $d4 > (float)($gradedHistory[$mon]['Diem_he_4'] ?? -1) || ($d4 === (float)($gradedHistory[$mon]['Diem_he_4'] ?? -1) && $dSo > (float)($gradedHistory[$mon]['Diem_so'] ?? -1)))) {
            $gradedHistory[$mon] = [
                'Diem_so'            => $dSo,
                'Diem_chu'           => $dChu,
                'Diem_he_4'          => $d4,
                'Trang_thai_qua_mon' => $hr['Trang_thai_qua_mon'],
                'is_exempt'          => false,
                'is_grade_a'         => ($dChu === 'A' || $d4 >= 4.0),
            ];
        }
    }
}

// Tham số điều hướng
$activeTab = (string)($_REQUEST['tab'] ?? 'toan_khoa');
if (!in_array($activeTab, ['toan_khoa', 'cap_nhat'], true)) {
    $activeTab = 'toan_khoa';
}

$defaultNH = $regSem['Ma_nam_hoc'] ?? 'NH2627';
$defaultHK = $regSem['Ma_HK'] ?? 'HK2';

$selNH = (string)($_REQUEST['nam_hoc'] ?? $defaultNH);
$selHK = (string)($_REQUEST['hoc_ky'] ?? $defaultHK);
if (!isset($hknhMap[$selNH . '|' . $selHK])) {
    $selNH = $defaultNH;
    $selHK = $defaultHK;
}

$curYearCode  = $studySem['Ma_nam_hoc'] ?? 'NH2627';
$curYearLabel = $studySem['Ten_nam_hoc'] ?? '2026-2027';

// Mặc định tự động lọc Năm học hiện tại (2026-2027) khi mở trang khht.php không truyền filter_nh
$filterAllNH = array_key_exists('filter_nh', $_GET) ? (string)$_GET['filter_nh'] : $curYearCode;
$searchAllQ  = trim((string)($_GET['q'] ?? ''));

// ============================================================================
// XỬ LÝ CÁC THAO TÁC POST: CHUYỂN KỲ, XÓA MÔN, THÊM MÔN VÀO KHHT
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $redirectUrl = appUrl('sinh_vien/khht.php?tab=cap_nhat&nam_hoc=' . urlencode($selNH) . '&hoc_ky=' . urlencode($selHK));

    if (!$canEditPeriod) {
        setFlash('danger', 'Đợt lập/điều chỉnh KHHT hiện đang đóng: ' . $khhtPeriod['message']);
        header('Location: ' . $redirectUrl);
        exit;
    }

    if ($action === 'move_course') {
        $maMon    = trim((string)($_POST['ma_mon'] ?? ''));
        $oldNH    = trim((string)($_POST['old_nam_hoc'] ?? ''));
        $oldHK    = trim((string)($_POST['old_hoc_ky'] ?? ''));
        $newNH    = trim((string)($_POST['new_nam_hoc'] ?? ''));
        $newHK    = trim((string)($_POST['new_hoc_ky'] ?? ''));

        $oldMeta = $hknhMap[$oldNH . '|' . $oldHK] ?? null;
        $newMeta = $hknhMap[$newNH . '|' . $newHK] ?? null;

        if (!$oldMeta || !$newMeta || $maMon === '') {
            setFlash('danger', 'Thông tin năm học / học kỳ chuyển không hợp lệ.');
        } elseif ((int)$newMeta['Nam_bat_dau'] < $minAllowYearStart || (int)$newMeta['Nam_bat_dau'] > $maxAllowYearStart) {
            setFlash('danger', "Theo quy chế QĐ 3266/QĐ-ĐHCT (tối đa 9 năm), khóa {$sv['Ma_khoa']} chỉ được lập KHHT từ năm học {$minAllowYearStart}-" . ($minAllowYearStart + 1) . " đến năm học {$maxAllowYearStart}-" . ($maxAllowYearStart + 1) . ".");
        } elseif ($oldNH === $newNH && $oldHK === $newHK) {
            setFlash('info', "Học phần {$maMon} đã nằm trong {$newMeta['Ten_HK']} · {$newMeta['Ten_nam_hoc']}.");
        } else {
            // Chỉ tác động bảng CHI_TIET_KHHT, tuyệt đối không ảnh hưởng bảng điểm CHI_TIET_DANG_KY
            $stCurRow = $pdo->prepare("
                SELECT ct.La_cai_thien, m.Ten_mon, m.So_tin_chi
                FROM CHI_TIET_KHHT ct
                JOIN MON_HOC m ON ct.Ma_mon = m.Ma_mon
                WHERE ct.Ma_KH = :kh AND ct.Ma_nam_hoc = :nh AND ct.Ma_HK = :hk AND ct.Ma_mon = :mon
                LIMIT 1
            ");
            $stCurRow->execute(['kh' => $maKH, 'nh' => $oldNH, 'hk' => $oldHK, 'mon' => $maMon]);
            $rowCur = $stCurRow->fetch();

            if (!$rowCur) {
                setFlash('danger', 'Không tìm thấy học phần trong KHHT kỳ nguồn.');
            } else {
                // Kiểm tra trùng môn trong cùng 1 cặp Năm học - Học kỳ đích
                $stDup = $pdo->prepare("
                    SELECT 1 FROM CHI_TIET_KHHT
                    WHERE Ma_KH = :kh AND Ma_nam_hoc = :nh AND Ma_HK = :hk AND Ma_mon = :mon
                    LIMIT 1
                ");
                $stDup->execute(['kh' => $maKH, 'nh' => $newNH, 'hk' => $newHK, 'mon' => $maMon]);
                if ($stDup->fetchColumn()) {
                    setFlash('danger', "Học phần {$maMon} đã tồn tại trong {$newMeta['Ten_HK']} · {$newMeta['Ten_nam_hoc']}.");
                } else {
                    // Kiểm tra trần tín chỉ kỳ đích
                    $stTC = $pdo->prepare("
                        SELECT COALESCE(SUM(m.So_tin_chi), 0)
                        FROM CHI_TIET_KHHT ct
                        JOIN MON_HOC m ON ct.Ma_mon = m.Ma_mon
                        WHERE ct.Ma_KH = :kh AND ct.Ma_nam_hoc = :nh AND ct.Ma_HK = :hk
                    ");
                    $stTC->execute(['kh' => $maKH, 'nh' => $newNH, 'hk' => $newHK]);
                    $destTC = (int)$stTC->fetchColumn();
                    $capDest = getKhhtTermCreditCap($pdo, $newNH, $newHK, $isCanhBao);

                    if ($destTC + (int)$rowCur['So_tin_chi'] > $capDest) {
                        setFlash(
                            'danger',
                            "Không thể chuyển {$maMon} ({$rowCur['So_tin_chi']} TC): {$newMeta['Ten_HK']} · {$newMeta['Ten_nam_hoc']} hiện có {$destTC} TC, sẽ vượt trần cho phép {$capDest} TC/học kỳ."
                        );
                    } else {
                        $pdo->prepare("
                            UPDATE CHI_TIET_KHHT
                            SET Ma_nam_hoc = :n_nh, Ma_HK = :n_hk
                            WHERE Ma_KH = :kh AND Ma_nam_hoc = :o_nh AND Ma_HK = :o_hk AND Ma_mon = :mon
                        ")->execute([
                            'n_nh' => $newNH,
                            'n_hk' => $newHK,
                            'kh'   => $maKH,
                            'o_nh' => $oldNH,
                            'o_hk' => $oldHK,
                            'mon'  => $maMon,
                        ]);
                        $pdo->prepare("UPDATE KE_HOACH_HOC_TAP SET Lan_cap_nhat_cuoi = NOW() WHERE Ma_KH = :kh")
                            ->execute(['kh' => $maKH]);
                        setFlash('success', "Đã chuyển học phần [{$maMon} – {$rowCur['Ten_mon']}] sang {$newMeta['Ten_HK']} · {$newMeta['Ten_nam_hoc']}.");
                    }
                }
            }
        }
        header('Location: ' . $redirectUrl);
        exit;
    }

    if ($action === 'delete_course') {
        $maMon = trim((string)($_POST['ma_mon'] ?? ''));
        $oldNH = trim((string)($_POST['old_nam_hoc'] ?? $selNH));
        $oldHK = trim((string)($_POST['old_hoc_ky'] ?? $selHK));
        $oldMeta = $hknhMap[$oldNH . '|' . $oldHK] ?? null;

        if (!$oldMeta || $maMon === '') {
            setFlash('danger', 'Thông tin kỳ cần xóa học phần không hợp lệ.');
        } else {
            // Chỉ xóa trên CHI_TIET_KHHT, tuyệt đối không đụng đến bảng điểm CHI_TIET_DANG_KY
            $stCur = $pdo->prepare("
                SELECT m.Ten_mon
                FROM CHI_TIET_KHHT ct
                JOIN MON_HOC m ON ct.Ma_mon = m.Ma_mon
                WHERE ct.Ma_KH = :kh AND ct.Ma_nam_hoc = :nh AND ct.Ma_HK = :hk AND ct.Ma_mon = :mon
                LIMIT 1
            ");
            $stCur->execute(['kh' => $maKH, 'nh' => $oldNH, 'hk' => $oldHK, 'mon' => $maMon]);
            $curRow = $stCur->fetch();

            if (!$curRow) {
                setFlash('warning', 'Học phần không còn tồn tại trong kỳ đã chọn.');
            } else {
                $pdo->prepare("
                    DELETE FROM CHI_TIET_KHHT
                    WHERE Ma_KH = :kh AND Ma_nam_hoc = :nh AND Ma_HK = :hk AND Ma_mon = :mon
                ")->execute(['kh' => $maKH, 'nh' => $oldNH, 'hk' => $oldHK, 'mon' => $maMon]);
                $pdo->prepare("UPDATE KE_HOACH_HOC_TAP SET Lan_cap_nhat_cuoi = NOW() WHERE Ma_KH = :kh")
                    ->execute(['kh' => $maKH]);
                setFlash('success', "Đã xóa học phần [{$maMon} – {$curRow['Ten_mon']}] khỏi KHHT {$oldMeta['Ten_HK']} · {$oldMeta['Ten_nam_hoc']}.");
            }
        }
        header('Location: ' . $redirectUrl);
        exit;
    }

    if ($action === 'add_course') {
        $maMon      = trim((string)($_POST['ma_mon'] ?? ''));
        $targetNH   = trim((string)($_POST['target_nam_hoc'] ?? $selNH));
        $targetHK   = trim((string)($_POST['target_hoc_ky'] ?? $selHK));
        $laCaiThien = ((int)($_POST['la_cai_thien'] ?? 0) === 1) ? 1 : 0;

        $targetMeta = $hknhMap[$targetNH . '|' . $targetHK] ?? null;
        $redirectUrl = appUrl('sinh_vien/khht.php?tab=cap_nhat&nam_hoc=' . urlencode($targetNH) . '&hoc_ky=' . urlencode($targetHK));

        if (!$targetMeta) {
            setFlash('danger', 'Năm học / học kỳ thêm học phần không hợp lệ.');
        } elseif ((int)$targetMeta['Nam_bat_dau'] < $minAllowYearStart || (int)$targetMeta['Nam_bat_dau'] > $maxAllowYearStart) {
            setFlash('danger', "Theo quy chế QĐ 3266/QĐ-ĐHCT (tối đa 9 năm), khóa {$sv['Ma_khoa']} chỉ được lập KHHT từ năm học {$minAllowYearStart}-" . ($minAllowYearStart + 1) . " đến năm học {$maxAllowYearStart}-" . ($maxAllowYearStart + 1) . ".");
        } elseif ($maMon === '') {
            setFlash('danger', 'Vui lòng chọn học phần cần thêm.');
        } elseif ($laCaiThien === 1 && !isset($gradedHistory[$maMon])) {
            setFlash('danger', "Học phần {$maMon} chưa có điểm lịch sử nên không thể thêm ở chế độ Học lại / Cải thiện.");
        } elseif ($laCaiThien === 1 && (!empty($gradedHistory[$maMon]['is_grade_a']) || !empty($gradedHistory[$maMon]['is_exempt']))) {
            $lyDo = !empty($gradedHistory[$maMon]['is_exempt']) ? 'được Miễn (M)' : 'đạt điểm A';
            setFlash('danger', "Học phần {$maMon} đã {$lyDo}, theo quy chế ĐHCT không được phép đăng ký học cải thiện (chỉ cho cải thiện từ B+ trở xuống và học lại điểm F).");
        } else {
            $stMon = $pdo->prepare("SELECT Ma_mon, Ten_mon, So_tin_chi, Trang_thai_mon FROM MON_HOC WHERE Ma_mon = :mon LIMIT 1");
            $stMon->execute(['mon' => $maMon]);
            $monRow = $stMon->fetch();

            if (!$monRow) {
                setFlash('danger', "Không tìm thấy mã học phần {$maMon} trong danh mục đào tạo.");
            } elseif (($monRow['Trang_thai_mon'] ?? 'Dang_giang_day') === 'Ngung_giang_day') {
                setFlash('danger', "Học phần {$maMon} ({$monRow['Ten_mon']}) hiện đã ngưng giảng dạy, không thể thêm mới vào kế hoạch học tập.");
            } else {
                // Chỉ chặn trùng lặp cùng một Ma_mon trong cùng một cặp Ma_nam_hoc - Ma_HK
                $stDup = $pdo->prepare("
                    SELECT 1 FROM CHI_TIET_KHHT
                    WHERE Ma_KH = :kh AND Ma_nam_hoc = :nh AND Ma_HK = :hk AND Ma_mon = :mon
                    LIMIT 1
                ");
                $stDup->execute(['kh' => $maKH, 'nh' => $targetNH, 'hk' => $targetHK, 'mon' => $maMon]);

                // Nếu thêm mới thông thường (không phải học lại/cải thiện), kiểm tra đã tồn tại ở kỳ khác chưa
                $stExistsAny = $pdo->prepare("
                    SELECT Ma_nam_hoc, Ma_HK FROM CHI_TIET_KHHT
                    WHERE Ma_KH = :kh AND Ma_mon = :mon
                    LIMIT 1
                ");
                $stExistsAny->execute(['kh' => $maKH, 'mon' => $maMon]);
                $anyTerm = $stExistsAny->fetch();

                if ($stDup->fetchColumn()) {
                    setFlash('danger', "Học phần {$maMon} đã có trong {$targetMeta['Ten_HK']} · {$targetMeta['Ten_nam_hoc']}.");
                } elseif ($laCaiThien === 0 && $anyTerm) {
                    $exLabel = ($hknhMap[$anyTerm['Ma_nam_hoc'] . '|' . $anyTerm['Ma_HK']]['Ten_HK'] ?? $anyTerm['Ma_HK'])
                        . ' · ' . ($yearByCode[$anyTerm['Ma_nam_hoc']]['Ten_nam_hoc'] ?? $anyTerm['Ma_nam_hoc']);
                    setFlash('danger', "Học phần {$maMon} đã có trong KHHT ({$exLabel}). Hãy chuyển kỳ trực tiếp hoặc dùng chế độ Học lại / Cải thiện.");
                } else {
                    $stTC = $pdo->prepare("
                        SELECT COALESCE(SUM(m.So_tin_chi), 0)
                        FROM CHI_TIET_KHHT ct
                        JOIN MON_HOC m ON ct.Ma_mon = m.Ma_mon
                        WHERE ct.Ma_KH = :kh AND ct.Ma_nam_hoc = :nh AND ct.Ma_HK = :hk
                    ");
                    $stTC->execute(['kh' => $maKH, 'nh' => $targetNH, 'hk' => $targetHK]);
                    $curTermTC = (int)$stTC->fetchColumn();
                    $capTC = getKhhtTermCreditCap($pdo, $targetNH, $targetHK, $isCanhBao);

                    if ($curTermTC + (int)$monRow['So_tin_chi'] > $capTC) {
                        setFlash(
                            'danger',
                            "Không thể thêm {$maMon} ({$monRow['So_tin_chi']} TC): tổng tín chỉ kỳ {$targetMeta['Ten_HK']} · {$targetMeta['Ten_nam_hoc']} sẽ là "
                            . ($curTermTC + (int)$monRow['So_tin_chi']) . " TC, vượt giới hạn tối đa {$capTC} TC/học kỳ."
                        );
                    } else {
                        $pdo->prepare("
                            INSERT INTO CHI_TIET_KHHT (Ma_KH, Ma_nam_hoc, Ma_HK, Ma_mon, La_cai_thien, Ngay_them)
                            VALUES (:kh, :nh, :hk, :mon, :ct, NOW())
                        ")->execute([
                            'kh'  => $maKH,
                            'nh'  => $targetNH,
                            'hk'  => $targetHK,
                            'mon' => $maMon,
                            'ct'  => $laCaiThien,
                        ]);
                        $pdo->prepare("UPDATE KE_HOACH_HOC_TAP SET Lan_cap_nhat_cuoi = NOW() WHERE Ma_KH = :kh")
                            ->execute(['kh' => $maKH]);
                        $tagTxt = $laCaiThien === 1 ? ' (Học lại / Cải thiện)' : '';
                        setFlash('success', "Đã thêm học phần [{$maMon} – {$monRow['Ten_mon']}]{$tagTxt} vào {$targetMeta['Ten_HK']} · {$targetMeta['Ten_nam_hoc']}.");
                    }
                }
            }
        }
        header('Location: ' . $redirectUrl);
        exit;
    }
}

// ============================================================================
// TRUY VẤN DỮ LIỆU HIỂN THỊ CHO TAB 1, TAB 2 & MODAL 3 CHẾ ĐỘ
// ============================================================================

// Toàn bộ KHHT cá nhân của sinh viên
$stAllKhht = $pdo->prepare("
    SELECT ct.Ma_nam_hoc, nh.Ten_nam_hoc, nh.Nam_bat_dau,
           ct.Ma_HK, hk.Ten_HK, hk.Thu_tu,
           ct.Ma_mon, ct.La_cai_thien,
           m.Ten_mon, m.So_tin_chi, m.Khoi_kien_thuc, m.Khong_xep_TKB,
           ctdt.Bat_buoc AS CTDT_Bat_buoc,
           CASE WHEN ctdt.Ma_mon IS NOT NULL THEN 1 ELSE 0 END AS Trong_CTDT
    FROM CHI_TIET_KHHT ct
    JOIN NAM_HOC nh ON ct.Ma_nam_hoc = nh.Ma_nam_hoc
    JOIN HOC_KY hk ON ct.Ma_HK = hk.Ma_HK
    JOIN MON_HOC m ON ct.Ma_mon = m.Ma_mon
    LEFT JOIN CHI_TIET_CTDT ctdt ON ctdt.Ma_nganh = :nganh AND ctdt.Ma_mon = ct.Ma_mon
    WHERE ct.Ma_KH = :kh
    ORDER BY nh.Nam_bat_dau ASC, hk.Thu_tu ASC, ct.Ma_mon ASC
");
$stAllKhht->execute(['nganh' => $sv['Ma_nganh'], 'kh' => $maKH]);
$allKhhtRows = $stAllKhht->fetchAll();

$totalKhhtCreditsAll = 0;
$khhtYearsFilter = [];
$khhtCourseTerms = []; // Ma_mon => "NH2324 - HK1" (first occurrence for locking in CTĐT modal)
$termExistingMon = []; // Ma_mon => true (in selected $selNH/$selHK)
$termRows = [];
$termCredits = 0;

foreach ($allKhhtRows as $r) {
    $totalKhhtCreditsAll += (int)$r['So_tin_chi'];
    $khhtYearsFilter[$r['Ma_nam_hoc']] = $r['Ten_nam_hoc'];
    if (!isset($khhtCourseTerms[$r['Ma_mon']])) {
        $khhtCourseTerms[$r['Ma_mon']] = $r['Ten_nam_hoc'] . ' · ' . $r['Ma_HK'];
    }
    if ($r['Ma_nam_hoc'] === $selNH && $r['Ma_HK'] === $selHK) {
        $termRows[] = $r;
        $termCredits += (int)$r['So_tin_chi'];
        $termExistingMon[$r['Ma_mon']] = true;
    }
}

// Sắp xếp danh sách năm học trong bộ lọc: mới nhất lên đầu
krsort($khhtYearsFilter);
if (!isset($khhtYearsFilter[$curYearCode])) {
    $khhtYearsFilter = [$curYearCode => $curYearLabel] + $khhtYearsFilter;
    krsort($khhtYearsFilter);
}

// Lọc cho Tab Xem KHHT
$filteredAllRows = array_values(array_filter($allKhhtRows, function (array $r) use ($filterAllNH, $searchAllQ): bool {
    if ($filterAllNH !== 'ALL' && $r['Ma_nam_hoc'] !== $filterAllNH) {
        return false;
    }
    if ($searchAllQ !== '') {
        $needle = mb_strtolower($searchAllQ, 'UTF-8');
        $hay = mb_strtolower($r['Ma_mon'] . ' ' . $r['Ten_mon'], 'UTF-8');
        if (!str_contains($hay, $needle)) {
            return false;
        }
    }
    return true;
}));
$filteredAllCredits = array_sum(array_map(fn($r) => (int)$r['So_tin_chi'], $filteredAllRows));

// Thông tin kỳ đang chọn ở tab Cập nhật KHHT
$selTermMeta       = $hknhMap[$selNH . '|' . $selHK];
$selTermCreditCap  = getKhhtTermCreditCap($pdo, $selNH, $selHK, $isCanhBao);
$selWeekMeta       = getSemesterWeekMeta($selHK);

// Dữ liệu cho Modal "+ Thêm học phần" (3 chế độ: Trong CTĐT / Học lại-Cải thiện / Ngoài CTĐT)
$stCtdt = $pdo->prepare("
    SELECT m.Ma_mon, m.Ten_mon, m.So_tin_chi, m.Khoi_kien_thuc,
           c.Bat_buoc, c.Nhom_tu_chon
    FROM CHI_TIET_CTDT c
    JOIN MON_HOC m ON c.Ma_mon = m.Ma_mon
    WHERE c.Ma_nganh = :nganh
      AND m.Trang_thai_mon = 'Dang_giang_day'
    ORDER BY c.Bat_buoc DESC, m.Ma_mon ASC
");
$stCtdt->execute(['nganh' => $sv['Ma_nganh']]);
$ctdtCourses = [];
$ctdtCodeSet = [];
foreach ($stCtdt->fetchAll() as $c) {
    $ctdtCodeSet[$c['Ma_mon']] = true;
    $ctdtCourses[] = [
        'ma_mon'      => $c['Ma_mon'],
        'ten_mon'     => $c['Ten_mon'],
        'tc'          => (int)$c['So_tin_chi'],
        'bat_buoc'    => (int)$c['Bat_buoc'],
        'in_khht'     => isset($khhtCourseTerms[$c['Ma_mon']]),
        'khht_term'   => $khhtCourseTerms[$c['Ma_mon']] ?? '',
    ];
}

// Chế độ 2: Học lại / Cải thiện (hiển thị rõ môn đã có điểm; khóa môn đạt A hoặc Miễn M theo quy chế)
$retakeCourses = [];
if (!empty($gradedHistory)) {
    $codes = array_keys($gradedHistory);
    $ph = implode(',', array_fill(0, count($codes), '?'));
    $stRet = $pdo->prepare("SELECT Ma_mon, Ten_mon, So_tin_chi FROM MON_HOC WHERE Ma_mon IN ({$ph}) AND Trang_thai_mon = 'Dang_giang_day' ORDER BY Ma_mon ASC");
    $stRet->execute($codes);
    foreach ($stRet->fetchAll() as $rm) {
        $g = $gradedHistory[$rm['Ma_mon']];
        $retakeCourses[] = [
            'ma_mon'      => $rm['Ma_mon'],
            'ten_mon'     => $rm['Ten_mon'],
            'tc'          => (int)$rm['So_tin_chi'],
            'diem_chu'    => (string)($g['Diem_chu'] ?? ''),
            'diem_so'     => !empty($g['is_exempt']) ? '*(BL)' : ($g['Diem_so'] !== null ? number_format((float)$g['Diem_so'], 1) : ''),
            'trang_thai'  => $g['Trang_thai_qua_mon'],
            'is_exempt'   => !empty($g['is_exempt']),
            'is_grade_a'  => !empty($g['is_grade_a']),
            'in_sel_term' => isset($termExistingMon[$rm['Ma_mon']]),
        ];
    }
}

// Chế độ 3: Toàn bộ danh mục MON_HOC (ngoài CTĐT hoặc tìm bất kỳ)
$allCatalogRows = $pdo->query("SELECT Ma_mon, Ten_mon, So_tin_chi, Khoi_kien_thuc FROM MON_HOC WHERE Trang_thai_mon = 'Dang_giang_day' ORDER BY Ma_mon ASC")->fetchAll();
$outsideCourses = [];
foreach ($allCatalogRows as $am) {
    $outsideCourses[] = [
        'ma_mon'     => $am['Ma_mon'],
        'ten_mon'    => $am['Ten_mon'],
        'tc'         => (int)$am['So_tin_chi'],
        'in_ctdt'    => isset($ctdtCodeSet[$am['Ma_mon']]),
        'in_khht'    => isset($khhtCourseTerms[$am['Ma_mon']]),
        'khht_term'  => $khhtCourseTerms[$am['Ma_mon']] ?? '',
    ];
}

renderLayoutHeader($pdo, 'sinh_vien', 'Kế hoạch học tập (KHHT)', 'khht');
?>

<section class="ctu-section">
    <div class="ctu-section-head">
        <div>
            <h1 class="ctu-section-title">Kế hoạch học tập cá nhân</h1>
            <div class="text-secondary small mt-1">
                Ngành <strong><?= e($sv['Ten_nganh']) ?></strong> &middot; Định mức <?= (int)$sv['Tong_tin_chi'] ?> TC &middot;
                Tổng KHHT hiện lập: <strong class="num text-primary"><?= $totalKhhtCreditsAll ?> TC</strong> &middot; <?= count($allKhhtRows) ?> lượt môn
                <?php if (!empty($sv['CV_Ho_ten'])): ?>
                    &middot; Cố vấn học tập: <strong><?= e(trim(($sv['CV_Hoc_ham'] ?? '') . ' ' . $sv['CV_Ho_ten'])) ?></strong>
                    &middot; <?= e($sv['CV_Email']) ?>
                <?php endif; ?>
            </div>
        </div>
        <div class="d-flex align-items-center gap-2 no-print">
            <?php if ($canEditPeriod): ?>
                <span class="ctu-tag ctu-tag--success">Đợt lập KHHT đang mở</span>
            <?php else: ?>
                <span class="ctu-tag ctu-tag--danger">Đợt lập KHHT đang đóng</span>
            <?php endif; ?>
        </div>
    </div>

    <!-- Thanh 2 Tab ngang gọn gàng -->
    <nav class="ctu-tabs no-print">
        <a class="ctu-tab <?= $activeTab === 'toan_khoa' ? 'active' : '' ?>"
           href="<?= e(appUrl('sinh_vien/khht.php?tab=toan_khoa')) ?>">
            Xem KHHT
        </a>
        <a class="ctu-tab <?= $activeTab === 'cap_nhat' ? 'active' : '' ?>"
           href="<?= e(appUrl('sinh_vien/khht.php?tab=cap_nhat&nam_hoc=' . urlencode($selNH) . '&hoc_ky=' . urlencode($selHK))) ?>">
            Cập nhật KHHT
        </a>
    </nav>

    <?php if ($activeTab === 'toan_khoa'): ?>
        <!-- XEM KHHT (MẶC ĐỊNH NĂM HỌC HIỆN TẠI 2026-2027) -->
        <form method="GET" action="khht.php" class="ctu-filter-bar no-print">
            <input type="hidden" name="tab" value="toan_khoa">
            <div class="ctu-filter-group">
                <div class="ctu-field">
                    <label for="fAllNH">Lọc theo Năm học</label>
                    <select id="fAllNH" name="filter_nh" class="ctu-select num" style="min-width: 175px;">
                        <?php foreach ($khhtYearsFilter as $nhCode => $nhLabel): ?>
                            <option value="<?= e($nhCode) ?>" <?= $filterAllNH === $nhCode ? 'selected' : '' ?>>
                                Năm học <?= e($nhLabel) ?>
                            </option>
                        <?php endforeach; ?>
                        <option value="ALL" <?= $filterAllNH === 'ALL' ? 'selected' : '' ?>>Tất cả năm học</option>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="fAllQ">Tìm nhanh Mã / Tên học phần</label>
                    <input id="fAllQ" type="text" name="q" class="ctu-input" style="width: 235px;"
                           placeholder="VD: CT285, Cơ sở dữ liệu..." value="<?= e($searchAllQ) ?>">
                </div>
                <button type="submit" class="ctu-btn ctu-btn--primary">Lọc</button>
                <?php if ($filterAllNH === 'ALL'): ?>
                    <a href="<?= e(appUrl('sinh_vien/khht.php?tab=toan_khoa')) ?>" class="ctu-btn ctu-btn--secondary">Năm học hiện tại</a>
                <?php else: ?>
                    <a href="<?= e(appUrl('sinh_vien/khht.php?tab=toan_khoa&filter_nh=ALL')) ?>" class="ctu-btn ctu-btn--secondary">Xem toàn khóa</a>
                <?php endif; ?>
            </div>
            <div>
                <button type="button" class="ctu-btn ctu-btn--secondary" onclick="window.print()">
                    <i class="fa-solid fa-print" aria-hidden="true"></i> In / Xuất KHHT
                </button>
            </div>
        </form>

        <div class="ctu-table-wrap">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th class="text-center" style="width: 48px;">STT</th>
                        <th class="text-center" style="width: 105px;">Năm học</th>
                        <th class="text-center" style="width: 96px;">Học kỳ</th>
                        <th style="width: 92px;">Mã HP</th>
                        <th>Tên học phần</th>
                        <th class="text-center" style="width: 64px;">Tín chỉ</th>
                        <th class="text-center" style="width: 112px;">Phân loại</th>
                        <th class="text-center" style="width: 120px;">Tiến độ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($filteredAllRows)): ?>
                        <tr>
                            <td colspan="8" class="text-center py-4 text-secondary">Không tìm thấy học phần nào trong KHHT phù hợp với bộ lọc.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($filteredAllRows as $i => $r):
                            $mon = $r['Ma_mon'];
                            $isCurYearRow = ($r['Ma_nam_hoc'] === $curYearCode);
                            $isEnrThis = isset($enrolledByTerm[$r['Ma_nam_hoc'] . '|' . $r['Ma_HK'] . '|' . $mon]);
                            if (isset($passedCourses[$mon])) {
                                $progBadge = ($passedCourses[$mon] === 'Mien')
                                    ? ['Miễn (M)', 'ctu-tag--info']
                                    : ['Đã đạt', 'ctu-tag--success'];
                            } elseif (isset($studyingCourses[$mon]) || $isEnrThis) {
                                $progBadge = ['Đang học / ĐK', 'ctu-tag--warning'];
                            } else {
                                $progBadge = ['Dự kiến học', 'ctu-tag--neutral'];
                            }
                        ?>
                            <tr class="<?= $isCurYearRow ? 'row-current-year' : '' ?>">
                                <td class="text-center num text-secondary"><?= $i + 1 ?></td>
                                <td class="text-center num"><?= e($r['Ten_nam_hoc']) ?></td>
                                <td class="text-center"><?= e($r['Ten_HK']) ?></td>
                                <td class="code"><?= e($mon) ?></td>
                                <td>
                                    <?= e($r['Ten_mon']) ?>
                                    <?php if ((int)$r['La_cai_thien'] === 1): ?>
                                        <span class="ctu-tag ctu-tag--warning ms-1">Học lại / Cải thiện</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center num fw-semibold"><?= (int)$r['So_tin_chi'] ?></td>
                                <td class="text-center">
                                    <?php if ((int)$r['Trong_CTDT'] === 0): ?>
                                        <span class="ctu-tag ctu-tag--info">Ngoài CTĐT</span>
                                    <?php elseif ((int)$r['CTDT_Bat_buoc'] === 1): ?>
                                        <span class="ctu-tag ctu-tag--neutral">Bắt buộc</span>
                                    <?php else: ?>
                                        <span class="ctu-tag ctu-tag--neutral">Tự chọn</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <span class="ctu-tag <?= e($progBadge[1]) ?>"><?= e($progBadge[0]) ?></span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="5" class="text-end">
                            Tổng số tín chỉ<?= ($filterAllNH !== 'ALL' || $searchAllQ !== '') ? ' (theo bộ lọc / toàn khóa: ' . $totalKhhtCreditsAll . ' TC)' : ' toàn khóa' ?>:
                        </td>
                        <td class="text-center num text-primary"><?= $filteredAllCredits ?> TC</td>
                        <td colspan="2" class="text-secondary small fw-normal num"><?= count($filteredAllRows) ?> học phần</td>
                    </tr>
                </tfoot>
            </table>
        </div>

    <?php else: ?>
        <!-- TAB 2: CẬP NHẬT KHHT (CHUYỂN KỲ / XÓA / THÊM MÔN) -->
        <form method="GET" action="khht.php" class="ctu-filter-bar">
            <input type="hidden" name="tab" value="cap_nhat">
            <div class="ctu-filter-group">
                <div class="ctu-field">
                    <label for="fUpNH">Năm học</label>
                    <select id="fUpNH" name="nam_hoc" class="ctu-select num" style="min-width: 170px;">
                        <?php foreach ($allowedYears as $y): ?>
                            <option value="<?= e($y['Ma_nam_hoc']) ?>" <?= $selNH === $y['Ma_nam_hoc'] ? 'selected' : '' ?>>
                                Năm học <?= e($y['Ten_nam_hoc']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="fUpHK">Học kỳ</label>
                    <select id="fUpHK" name="hoc_ky" class="ctu-select" style="min-width: 145px;">
                        <option value="HK1" <?= $selHK === 'HK1' ? 'selected' : '' ?>>Học kỳ 1</option>
                        <option value="HK2" <?= $selHK === 'HK2' ? 'selected' : '' ?>>Học kỳ 2</option>
                        <option value="HK3" <?= $selHK === 'HK3' ? 'selected' : '' ?>>Học kỳ 3</option>
                    </select>
                </div>
                <button type="submit" class="ctu-btn ctu-btn--primary">Liệt kê</button>
            </div>

            <div class="d-flex align-items-center gap-3 flex-wrap">
                <div class="small num">
                    Tổng số học phần: <strong><?= count($termRows) ?></strong> &middot;
                    Tổng số tín chỉ: <strong class="<?= $termCredits > $selTermCreditCap ? 'text-danger' : 'text-primary' ?>"><?= $termCredits ?> / <?= $selTermCreditCap ?> TC</strong>
                </div>
                <?php if ($canEditPeriod): ?>
                    <button type="button" class="ctu-btn ctu-btn--success" data-bs-toggle="modal" data-bs-target="#modalAddCourse">
                        <i class="fa-solid fa-plus" aria-hidden="true"></i> Thêm học phần
                    </button>
                <?php endif; ?>
            </div>
        </form>

        <div class="small text-secondary mb-2">
            Lịch học kỳ <?= e($selHK) ?> &middot; <?= e($selWeekMeta['label']) ?>.
            Thao tác cập nhật chỉ điều chỉnh trên Kế hoạch học tập, không ảnh hưởng dữ liệu bảng điểm đã học.
        </div>

        <div class="ctu-table-wrap">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th class="text-center" style="width: 46px;">STT</th>
                        <th style="width: 90px;">Mã HP</th>
                        <th>Tên học phần</th>
                        <th class="text-center" style="width: 60px;">Tín chỉ</th>
                        <th class="text-center" style="width: 105px;">Loại</th>
                        <th style="width: 315px;">Chuyển sang kỳ khác</th>
                        <th class="text-center" style="width: 82px;">Xóa</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($termRows)): ?>
                        <tr>
                            <td colspan="7" class="text-center py-4 text-secondary">
                                Chưa có học phần nào trong KHHT của <strong><?= e($selTermMeta['Ten_HK'] . ' · ' . $selTermMeta['Ten_nam_hoc']) ?></strong>.
                                <?php if ($canEditPeriod): ?>
                                    Nhấn <strong>+ Thêm học phần</strong> để bổ sung môn vào kế hoạch.
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($termRows as $idx => $r):
                            $mon = $r['Ma_mon'];
                            $rowLocked = !$canEditPeriod;
                        ?>
                            <tr>
                                <td class="text-center num text-secondary"><?= $idx + 1 ?></td>
                                <td class="code"><?= e($mon) ?></td>
                                <td>
                                    <?= e($r['Ten_mon']) ?>
                                    <?php if ((int)$r['La_cai_thien'] === 1): ?>
                                        <span class="ctu-tag ctu-tag--warning ms-1">Học lại / Cải thiện</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center num fw-semibold"><?= (int)$r['So_tin_chi'] ?></td>
                                <td class="text-center">
                                    <?php if ((int)$r['Trong_CTDT'] === 0): ?>
                                        <span class="ctu-tag ctu-tag--info">Ngoài CTĐT</span>
                                    <?php elseif ((int)$r['CTDT_Bat_buoc'] === 1): ?>
                                        <span class="ctu-tag ctu-tag--neutral">Bắt buộc</span>
                                    <?php else: ?>
                                        <span class="ctu-tag ctu-tag--neutral">Tự chọn</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($rowLocked): ?>
                                        <span class="ctu-tag ctu-tag--neutral">
                                            <i class="fa-solid fa-lock me-1" aria-hidden="true"></i> Ngoài đợt lập KHHT
                                        </span>
                                    <?php else: ?>
                                        <form method="POST"
                                              action="khht.php?tab=cap_nhat&nam_hoc=<?= urlencode($selNH) ?>&hoc_ky=<?= urlencode($selHK) ?>"
                                              onsubmit="return confirm('Xác nhận chuyển học phần [<?= e($mon . ' – ' . $r['Ten_mon']) ?>] sang kỳ mới trong KHHT?');"
                                              class="d-flex align-items-center gap-1 flex-nowrap">
                                            <input type="hidden" name="action" value="move_course">
                                            <input type="hidden" name="ma_mon" value="<?= e($mon) ?>">
                                            <input type="hidden" name="old_nam_hoc" value="<?= e($selNH) ?>">
                                            <input type="hidden" name="old_hoc_ky" value="<?= e($selHK) ?>">
                                            <select name="new_nam_hoc" class="ctu-select num" style="height:29px;font-size:0.79rem;padding:0 6px;min-width:108px;">
                                                <?php foreach ($allowedYears as $ay): ?>
                                                    <option value="<?= e($ay['Ma_nam_hoc']) ?>" <?= $selNH === $ay['Ma_nam_hoc'] ? 'selected' : '' ?>><?= e($ay['Ten_nam_hoc']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <select name="new_hoc_ky" class="ctu-select" style="height:29px;font-size:0.79rem;padding:0 6px;min-width:86px;">
                                                <option value="HK1" <?= $selHK === 'HK1' ? 'selected' : '' ?>>HK 1</option>
                                                <option value="HK2" <?= $selHK === 'HK2' ? 'selected' : '' ?>>HK 2</option>
                                                <option value="HK3" <?= $selHK === 'HK3' ? 'selected' : '' ?>>HK 3</option>
                                            </select>
                                            <button type="submit" class="ctu-btn ctu-btn--primary ctu-btn--sm">Lưu</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if ($rowLocked): ?>
                                        <span class="text-secondary">&mdash;</span>
                                    <?php else: ?>
                                        <form method="POST"
                                              action="khht.php?tab=cap_nhat&nam_hoc=<?= urlencode($selNH) ?>&hoc_ky=<?= urlencode($selHK) ?>"
                                              onsubmit="return confirm('Xác nhận xóa học phần [<?= e($mon . ' – ' . $r['Ten_mon']) ?>] khỏi KHHT <?= e($selTermMeta['Ten_HK'] . ' ' . $selTermMeta['Ten_nam_hoc']) ?>? (Không ảnh hưởng bảng điểm đã học)');">
                                            <input type="hidden" name="action" value="delete_course">
                                            <input type="hidden" name="ma_mon" value="<?= e($mon) ?>">
                                            <input type="hidden" name="old_nam_hoc" value="<?= e($selNH) ?>">
                                            <input type="hidden" name="old_hoc_ky" value="<?= e($selHK) ?>">
                                            <button type="submit" class="ctu-btn ctu-btn--danger-outline ctu-btn--sm">Xóa</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="3" class="text-end">Tổng cộng <?= e($selTermMeta['Ten_HK'] . ' · ' . $selTermMeta['Ten_nam_hoc']) ?>:</td>
                        <td class="text-center num text-primary"><?= $termCredits ?> TC</td>
                        <td colspan="3" class="small fw-normal text-secondary num">
                            Giới hạn tối đa: <?= $selTermCreditCap ?> TC/học kỳ &middot; Còn lại: <?= max(0, $selTermCreditCap - $termCredits) ?> TC
                        </td>
                    </tr>
                </tfoot>
            </table>
        </div>
    <?php endif; ?>
</section>

<!-- MODAL THỐNG NHẤT "+ THÊM HỌC PHẦN" GỒM 3 CHẾ ĐỘ LỌC NHANH -->
<?php if ($canEditPeriod): ?>
<div class="modal fade ctu-modal" id="modalAddCourse" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">
                    Thêm học phần vào KHHT &mdash; <?= e($selTermMeta['Ten_HK'] . ' · ' . $selTermMeta['Ten_nam_hoc']) ?> &middot; <?= $termCredits ?> / <?= $selTermCreditCap ?> TC
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap mb-3">
                    <div class="d-flex gap-2 flex-wrap" id="addModeBtns">
                        <button type="button" class="ctu-btn ctu-btn--primary ctu-btn--sm" data-mode="ctdt" onclick="switchAddMode('ctdt')">
                            Trong CTĐT ngành
                        </button>
                        <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm" data-mode="retake" onclick="switchAddMode('retake')">
                            Học lại / Cải thiện
                        </button>
                        <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm" data-mode="outside" onclick="switchAddMode('outside')">
                            Ngoài CTĐT / Toàn trường
                        </button>
                    </div>
                    <input type="text" id="addCourseSearch" class="ctu-input" style="width: 260px;"
                           placeholder="Tìm theo mã hoặc tên học phần..." oninput="renderAddCourseTable()">
                </div>

                <div class="ctu-table-wrap" style="max-height: 410px; overflow-y: auto;">
                    <table class="ctu-table">
                        <thead>
                            <tr>
                                <th style="width: 96px;">Mã HP</th>
                                <th>Tên học phần</th>
                                <th class="text-center" style="width: 64px;">Tín chỉ</th>
                                <th class="text-center" style="width: 175px;" id="addModeCol4">Phân loại / Thông tin</th>
                                <th class="text-center" style="width: 140px;">Thao tác</th>
                            </tr>
                        </thead>
                        <tbody id="addCourseTbody"></tbody>
                    </table>
                </div>

                <!-- Form ẩn dùng chung để submit thêm môn -->
                <form id="addCourseHiddenForm" method="POST" action="khht.php?tab=cap_nhat&nam_hoc=<?= urlencode($selNH) ?>&hoc_ky=<?= urlencode($selHK) ?>" style="display:none;">
                    <input type="hidden" name="action" value="add_course">
                    <input type="hidden" name="target_nam_hoc" value="<?= e($selNH) ?>">
                    <input type="hidden" name="target_hoc_ky" value="<?= e($selHK) ?>">
                    <input type="hidden" name="ma_mon" id="addHiddenMaMon">
                    <input type="hidden" name="la_cai_thien" id="addHiddenCaiThien" value="0">
                </form>
            </div>
            <div class="modal-footer">
                <span class="me-auto small text-secondary num">
                    Còn có thể thêm tối đa <strong><?= max(0, $selTermCreditCap - $termCredits) ?> TC</strong> trong kỳ này.
                </span>
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
            </div>
        </div>
    </div>
</div>

<script>
const ADD_DATA = {
    ctdt: <?= json_encode($ctdtCourses, JSON_UNESCAPED_UNICODE) ?>,
    retake: <?= json_encode($retakeCourses, JSON_UNESCAPED_UNICODE) ?>,
    outside: <?= json_encode($outsideCourses, JSON_UNESCAPED_UNICODE) ?>
};
let currentAddMode = 'ctdt';

function escHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
}

function switchAddMode(mode) {
    currentAddMode = mode;
    document.querySelectorAll('#addModeBtns button').forEach(btn => {
        const isActive = btn.dataset.mode === mode;
        btn.classList.toggle('ctu-btn--primary', isActive);
        btn.classList.toggle('ctu-btn--secondary', !isActive);
    });
    const col4 = document.getElementById('addModeCol4');
    if (mode === 'ctdt') col4.textContent = 'Bắt buộc / Tự chọn';
    else if (mode === 'retake') col4.textContent = 'Điểm hiện có';
    else col4.textContent = 'Thuộc CTĐT';
    renderAddCourseTable();
}

function submitAddCourse(maMon, laCaiThien) {
    document.getElementById('addHiddenMaMon').value = maMon;
    document.getElementById('addHiddenCaiThien').value = laCaiThien ? '1' : '0';
    document.getElementById('addCourseHiddenForm').submit();
}

function renderAddCourseTable() {
    const kw = (document.getElementById('addCourseSearch').value || '').trim().toLowerCase();
    const tbody = document.getElementById('addCourseTbody');
    let list = ADD_DATA[currentAddMode] || [];

    if (currentAddMode === 'outside') {
        // Ưu tiên hiển thị các môn ngoài CTĐT trước, vẫn cho tìm toàn bộ danh mục
        list = list.filter(x => !x.in_ctdt || kw.length > 0);
    }

    const filtered = list.filter(item => {
        if (!kw) return true;
        return (item.ma_mon + ' ' + item.ten_mon).toLowerCase().includes(kw);
    });

    if (filtered.length === 0) {
        tbody.innerHTML = '<tr><td colspan="5" class="text-center text-secondary py-3">Không có học phần nào phù hợp.</td></tr>';
        return;
    }

    let html = '';
    for (const item of filtered) {
        let col4Html = '';
        let actionHtml = '';

        if (currentAddMode === 'ctdt') {
            col4Html = item.bat_buoc === 1
                ? '<span class="ctu-tag ctu-tag--info">Bắt buộc</span>'
                : '<span class="ctu-tag ctu-tag--neutral">Tự chọn</span>';
            if (item.in_khht) {
                actionHtml = '<span class="ctu-tag ctu-tag--success">Đã thêm (' + escHtml(item.khht_term) + ')</span>';
            } else {
                actionHtml = '<button type="button" class="ctu-btn ctu-btn--primary ctu-btn--sm" onclick="submitAddCourse(\'' + escHtml(item.ma_mon) + '\', false)">+ Thêm</button>';
            }
        } else if (currentAddMode === 'retake') {
            const cls = item.is_exempt
                ? 'ctu-tag--info'
                : (item.is_grade_a ? 'ctu-tag--success' : (item.trang_thai === 'Khong_dat' ? 'ctu-tag--danger' : 'ctu-tag--warning'));
            col4Html = '<span class="ctu-tag ' + cls + ' num">' + escHtml(item.diem_chu) + ' (' + escHtml(item.diem_so) + ')</span>';
            if (item.is_exempt) {
                actionHtml = '<span class="ctu-tag ctu-tag--neutral" title="Môn được miễn (M) không được học cải thiện">Đã miễn (M) · Khóa</span>';
            } else if (item.is_grade_a) {
                actionHtml = '<span class="ctu-tag ctu-tag--neutral" title="Môn đã đạt điểm A không được học cải thiện theo quy chế">Đạt A · Khóa CT</span>';
            } else if (item.in_sel_term) {
                actionHtml = '<span class="ctu-tag ctu-tag--success">Đã có ở kỳ này</span>';
            } else {
                actionHtml = '<button type="button" class="ctu-btn ctu-btn--primary ctu-btn--sm" onclick="submitAddCourse(\'' + escHtml(item.ma_mon) + '\', true)">+ Học lại/CT</button>';
            }
        } else {
            col4Html = item.in_ctdt
                ? '<span class="ctu-tag ctu-tag--neutral">Thuộc CTĐT</span>'
                : '<span class="ctu-tag ctu-tag--info">Ngoài CTĐT</span>';
            if (item.in_khht) {
                actionHtml = '<span class="ctu-tag ctu-tag--success">Đã thêm (' + escHtml(item.khht_term) + ')</span>';
            } else {
                actionHtml = '<button type="button" class="ctu-btn ctu-btn--primary ctu-btn--sm" onclick="submitAddCourse(\'' + escHtml(item.ma_mon) + '\', false)">+ Thêm</button>';
            }
        }

        html += '<tr>'
            + '<td class="code">' + escHtml(item.ma_mon) + '</td>'
            + '<td>' + escHtml(item.ten_mon) + '</td>'
            + '<td class="text-center num fw-semibold">' + item.tc + '</td>'
            + '<td class="text-center">' + col4Html + '</td>'
            + '<td class="text-center">' + actionHtml + '</td>'
            + '</tr>';
    }
    tbody.innerHTML = html;
}

document.getElementById('modalAddCourse').addEventListener('shown.bs.modal', function () {
    renderAddCourseTable();
    document.getElementById('addCourseSearch').focus();
});
</script>
<?php endif; ?>

<?php renderLayoutFooter(); ?>
