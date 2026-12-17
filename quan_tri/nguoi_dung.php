<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';

$user = requireRole(['QUAN_TRI_DAO_TAO']);

/**
 * Sinh mật khẩu tạm ngẫu nhiên 8 ký tự gồm chữ hoa, chữ thường và số (tránh ký tự dễ nhầm 0/O/1/I/l).
 */
function generateTempPassword(int $length = 8): string
{
    $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower = 'abcdefghjkmnpqrstuvwxyz';
    $digit = '23456789';
    $all   = $upper . $lower . $digit;

    $chars = [
        $upper[random_int(0, strlen($upper) - 1)],
        $lower[random_int(0, strlen($lower) - 1)],
        $digit[random_int(0, strlen($digit) - 1)],
    ];
    for ($i = count($chars); $i < $length; $i++) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }
    // Fisher-Yates shuffle bằng random_int
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return implode('', $chars);
}

// ============================================================================
// AJAX ENDPOINT: LẤY DANH SÁCH SINH VIÊN CỦA 1 LỚP CHUYÊN NGÀNH
// ============================================================================
if (isset($_GET['ajax']) && $_GET['ajax'] === 'lop_students') {
    header('Content-Type: application/json; charset=UTF-8');
    $maLop = trim((string)($_GET['ma_lop'] ?? ''));
    if ($maLop === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'message' => 'Thiếu mã lớp chuyên ngành.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $stLop = $pdo->prepare("
        SELECT l.Ma_lop_CN, l.Ten_lop_CN, l.Ma_khoa, n.Ten_nganh,
               cb.Ma_CB, cb.Hoc_ham_hoc_vi, cb.Ho_ten AS Ten_CV
        FROM LOP_CHUYEN_NGANH l
        JOIN NGANH_DAO_TAO n ON l.Ma_nganh = n.Ma_nganh
        LEFT JOIN CAN_BO cb ON l.Ma_CB_co_van = cb.Ma_CB
        WHERE l.Ma_lop_CN = :lop
        LIMIT 1
    ");
    $stLop->execute(['lop' => $maLop]);
    $lopInfo = $stLop->fetch();
    if (!$lopInfo) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'message' => 'Không tìm thấy lớp chuyên ngành.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $stSVs = $pdo->prepare("
        SELECT Ma_SV, Ho_ten, Email, SDT, Trang_thai_hoc
        FROM SINH_VIEN
        WHERE Ma_lop_CN = :lop
        ORDER BY Ma_SV ASC
    ");
    $stSVs->execute(['lop' => $maLop]);
    echo json_encode([
        'ok'       => true,
        'lop'      => $lopInfo,
        'students' => $stSVs->fetchAll(),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ============================================================================
// AJAX ENDPOINT: KIỂM TRA PHÒNG TRỐNG & XUNG ĐỘT CHO LỊCH SHCVHT
// ============================================================================
if (isset($_GET['ajax']) && $_GET['ajax'] === 'check_shcvht_rooms') {
    header('Content-Type: application/json; charset=UTF-8');
    $maLop = trim((string)($_GET['ma_lop'] ?? ''));
    $maNH  = trim((string)($_GET['ma_nam_hoc'] ?? ''));
    $maHK  = trim((string)($_GET['ma_hk'] ?? ''));
    $thu   = (int)($_GET['thu'] ?? 2);
    $tiet  = (int)($_GET['tiet'] ?? 9);
    $tuan  = trim((string)($_GET['tuan'] ?? ''));

    if ($maLop === '' || $maNH === '' || $maHK === '' || $thu < 2 || $thu > 7 || !in_array($tiet, [9, 10], true)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'message' => 'Tham số kiểm tra lịch SHCVHT không hợp lệ.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $stCv = $pdo->prepare("SELECT Ma_CB_co_van FROM LOP_CHUYEN_NGANH WHERE Ma_lop_CN = :lop LIMIT 1");
    $stCv->execute(['lop' => $maLop]);
    $maCB = (string)($stCv->fetchColumn() ?: '');

    $theoryRooms = $pdo->query("
        SELECT Ma_phong, Ten_phong, Khu_nha, Suc_chua
        FROM PHONG_HOC
        WHERE Loai_phong = 'Ly_thuyet' AND Trang_thai_phong = 'Dang_su_dung'
        ORDER BY CASE WHEN Ma_phong LIKE '%/DI' THEN 0 WHEN Ma_phong LIKE '%/C1' THEN 1 WHEN Ma_phong LIKE '%/C2' THEN 2 ELSE 3 END, Ma_phong ASC
    ")->fetchAll();

    // Kiểm tra trùng lịch cố vấn & sinh viên (độc lập phòng)
    $sampleRoom = $theoryRooms[0]['Ma_phong'] ?? '';
    $baseChk = $sampleRoom !== ''
        ? checkShcvhtConflicts($pdo, $maLop, $maNH, $maHK, $thu, $tiet, $sampleRoom, $tuan, $maCB)
        : ['room_conflict' => null, 'advisor_conflict' => null, 'student_conflict' => null];

    $roomsOut = [];
    foreach ($theoryRooms as $rm) {
        $mp = (string)$rm['Ma_phong'];
        $chk = checkShcvhtConflicts($pdo, $maLop, $maNH, $maHK, $thu, $tiet, $mp, $tuan, '');
        $roomsOut[] = [
            'ma_phong' => $mp,
            'label'    => $mp . ' — ' . $rm['Ten_phong'] . ' · ' . (int)$rm['Suc_chua'] . ' chỗ',
            'busy'     => ($chk['room_conflict'] !== null),
            'reason'   => $chk['room_conflict'],
        ];
    }

    echo json_encode([
        'ok'               => true,
        'advisor_conflict' => $baseChk['advisor_conflict'],
        'student_conflict' => $baseChk['student_conflict'],
        'rooms'            => $roomsOut,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$activeTab = (string)($_GET['tab'] ?? 'sinh_vien');
if (!in_array($activeTab, ['sinh_vien', 'can_bo', 'lop_cn'], true)) {
    $activeTab = 'sinh_vien';
}

// Bộ lọc sinh viên (Tab 1)
$fKhoa   = (string)($_GET['khoa'] ?? 'ALL');
$fNganh  = (string)($_GET['nganh'] ?? 'ALL');
$fLopCN  = (string)($_GET['lop_cn'] ?? 'ALL');
$fTT     = (string)($_GET['tt'] ?? 'ALL');
$fQ      = trim((string)($_GET['q'] ?? ''));
$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;

// Bộ lọc cán bộ (Tab 2)
$fDV     = (string)($_GET['ma_dv'] ?? 'ALL');

// Bộ lọc lớp chuyên ngành (Tab 3)
$fLopKhoa  = (string)($_GET['khoa_lop'] ?? 'ALL');
$fLopNganh = (string)($_GET['nganh_lop'] ?? 'ALL');
$fLopCV    = (string)($_GET['cv_lop'] ?? 'ALL');
$fLopQ     = trim((string)($_GET['q_lop'] ?? ''));

$studySem = getCurrentStudySemester($pdo);
$regSem   = getActiveRegistrationSemester($pdo);
$studyNH  = $studySem['Ma_nam_hoc'] ?? 'NH2627';
$studyHK  = $studySem['Ma_HK'] ?? 'HK1';
$regNH    = $regSem['Ma_nam_hoc'] ?? 'NH2627';
$regHK    = $regSem['Ma_HK'] ?? 'HK2';

$shTermRows = $pdo->query("
    SELECT h.Ma_nam_hoc, nh.Ten_nam_hoc, nh.Nam_bat_dau, h.Ma_HK, hk.Ten_HK, hk.Thu_tu
    FROM HOC_KY_NAM_HOC h
    JOIN NAM_HOC nh ON h.Ma_nam_hoc = nh.Ma_nam_hoc
    JOIN HOC_KY hk ON h.Ma_HK = hk.Ma_HK
    WHERE nh.Nam_bat_dau BETWEEN 2025 AND 2028
    ORDER BY nh.Nam_bat_dau DESC, hk.Thu_tu ASC
")->fetchAll();
$shTermOptions = [];
foreach ($shTermRows as $tr) {
    $k = $tr['Ma_nam_hoc'] . '|' . $tr['Ma_HK'];
    $suffix = ($tr['Ma_nam_hoc'] === $studyNH && $tr['Ma_HK'] === $studyHK)
        ? ' — Đang học'
        : (($tr['Ma_nam_hoc'] === $regNH && $tr['Ma_HK'] === $regHK) ? ' — Đang mở ĐKHP' : '');
    $shTermOptions[$k] = $tr['Ten_HK'] . ' · ' . $tr['Ten_nam_hoc'] . $suffix;
}
$fShTerm = (string)($_GET['sh_term'] ?? ($studyNH . '|' . $studyHK));
if (!isset($shTermOptions[$fShTerm])) {
    $fShTerm = isset($shTermOptions[$studyNH . '|' . $studyHK]) ? ($studyNH . '|' . $studyHK) : (array_key_first($shTermOptions) ?: 'NH2627|HK1');
}
[$shNH, $shHK] = explode('|', $fShTerm);

// ============================================================================
// XỬ LÝ POST ACTIONS
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $retUrl = trim((string)($_POST['return_url'] ?? ''));
    if ($retUrl === '' || !str_starts_with($retUrl, '/') || str_starts_with($retUrl, '//')) {
        $retUrl = appUrl('quan_tri/nguoi_dung.php?tab=' . urlencode($activeTab));
    }

    if ($action === 'create_student') {
        $maSV     = strtoupper(trim((string)($_POST['ma_sv'] ?? '')));
        $hoTen    = trim((string)($_POST['ho_ten'] ?? ''));
        $ngaySinh = trim((string)($_POST['ngay_sinh'] ?? ''));
        $gioiTinh = ((string)($_POST['gioi_tinh'] ?? 'Nam') === 'Nữ') ? 'Nữ' : 'Nam';
        $email    = trim((string)($_POST['email'] ?? ''));
        $sdt      = trim((string)($_POST['sdt'] ?? ''));
        $maLopCN  = trim((string)($_POST['ma_lop_cn'] ?? ''));
        $inKhoa   = trim((string)($_POST['ma_khoa'] ?? ''));
        $inNganh  = trim((string)($_POST['ma_nganh'] ?? ''));
        $ttHoc    = (string)($_POST['trang_thai_hoc'] ?? 'Dang_hoc');

        if ($maSV === '' || $hoTen === '' || $ngaySinh === '' || $email === '' || $maLopCN === '') {
            setFlash('danger', 'Vui lòng nhập đầy đủ MSSV, Họ tên, Ngày sinh, Email và Lớp chuyên ngành.');
        } else {
            try {
                $stLop = $pdo->prepare("SELECT Ma_nganh, Ma_khoa FROM LOP_CHUYEN_NGANH WHERE Ma_lop_CN = :l LIMIT 1");
                $stLop->execute(['l' => $maLopCN]);
                $lopInfo = $stLop->fetch();
                if (!$lopInfo) {
                    throw new RuntimeException("Lớp chuyên ngành {$maLopCN} không tồn tại.");
                }
                if (($inKhoa !== '' && $lopInfo['Ma_khoa'] !== $inKhoa) || ($inNganh !== '' && $lopInfo['Ma_nganh'] !== $inNganh)) {
                    throw new RuntimeException("Lớp chuyên ngành [{$maLopCN}] thuộc {$lopInfo['Ma_khoa']} · ngành {$lopInfo['Ma_nganh']}, không khớp với Khóa hoặc Ngành đã chọn.");
                }

                $pdo->beginTransaction();

                $tempPwd = generateTempPassword(8);
                $hash = password_hash($tempPwd, PASSWORD_BCRYPT);
                $pdo->prepare("INSERT INTO TAI_KHOAN (Ten_dang_nhap, Mat_khau_hash, Trang_thai) VALUES (:u, :h, 'Hoat_dong')")
                    ->execute(['u' => $maSV, 'h' => $hash]);

                $pdo->prepare("INSERT INTO PHAN_QUYEN (Ten_dang_nhap, Ma_vai_tro) VALUES (:u, 'SINH_VIEN')")
                    ->execute(['u' => $maSV]);

                $pdo->prepare("
                    INSERT INTO SINH_VIEN (Ma_SV, Ho_ten, Ngay_sinh, Gioi_tinh, Email, SDT, Trang_thai_hoc, Ma_lop_CN, Ma_nganh, Ma_khoa)
                    VALUES (:sv, :ten, :ns, :gt, :em, :sdt, :tt, :lop, :ng, :kh)
                ")->execute([
                    'sv'  => $maSV,
                    'ten' => $hoTen,
                    'ns'  => $ngaySinh,
                    'gt'  => $gioiTinh,
                    'em'  => $email,
                    'sdt' => $sdt,
                    'tt'  => in_array($ttHoc, ['Dang_hoc', 'Canh_bao', 'Bao_luu', 'Tot_nghiep'], true) ? $ttHoc : 'Dang_hoc',
                    'lop' => $maLopCN,
                    'ng'  => $lopInfo['Ma_nganh'],
                    'kh'  => $lopInfo['Ma_khoa'],
                ]);

                $cloned = cloneDefaultKHHT($pdo, $maSV, $lopInfo['Ma_nganh'], $lopInfo['Ma_khoa'], false);

                $pdo->commit();
                setFlash(
                    'success',
                    "Đã thêm sinh viên [{$maSV} - {$hoTen}], khởi tạo KHHT mẫu {$cloned['total_credits']} TC ({$cloned['inserted_courses']} học phần). Mật khẩu tạm (chỉ hiển thị 1 lần): {$tempPwd}"
                );
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                setFlash('danger', 'Lỗi thêm sinh viên: ' . $e->getMessage());
            }
        }
        header('Location: ' . $retUrl);
        exit;
    }

    if ($action === 'update_student') {
        $maSV     = trim((string)($_POST['ma_sv'] ?? ''));
        $hoTen    = trim((string)($_POST['ho_ten'] ?? ''));
        $ngaySinh = trim((string)($_POST['ngay_sinh'] ?? ''));
        $gioiTinh = ((string)($_POST['gioi_tinh'] ?? 'Nam') === 'Nữ') ? 'Nữ' : 'Nam';
        $email    = trim((string)($_POST['email'] ?? ''));
        $sdt      = trim((string)($_POST['sdt'] ?? ''));
        $maLopCN  = trim((string)($_POST['ma_lop_cn'] ?? ''));
        $inKhoa   = trim((string)($_POST['ma_khoa'] ?? ''));
        $inNganh  = trim((string)($_POST['ma_nganh'] ?? ''));
        $ttHoc    = (string)($_POST['trang_thai_hoc'] ?? 'Dang_hoc');

        if ($maSV !== '' && $hoTen !== '' && $maLopCN !== '') {
            try {
                $stLop = $pdo->prepare("SELECT Ma_nganh, Ma_khoa FROM LOP_CHUYEN_NGANH WHERE Ma_lop_CN = :l LIMIT 1");
                $stLop->execute(['l' => $maLopCN]);
                $lopInfo = $stLop->fetch();
                if (!$lopInfo) {
                    setFlash('danger', "Lớp chuyên ngành [{$maLopCN}] không tồn tại.");
                } elseif (($inKhoa !== '' && $lopInfo['Ma_khoa'] !== $inKhoa) || ($inNganh !== '' && $lopInfo['Ma_nganh'] !== $inNganh)) {
                    setFlash('danger', "Lớp chuyên ngành [{$maLopCN}] thuộc {$lopInfo['Ma_khoa']} · ngành {$lopInfo['Ma_nganh']}, không khớp với Khóa hoặc Ngành đã chọn.");
                } else {
                    $pdo->prepare("
                        UPDATE SINH_VIEN
                        SET Ho_ten = :ten, Ngay_sinh = :ns, Gioi_tinh = :gt, Email = :em, SDT = :sdt,
                            Trang_thai_hoc = :tt, Ma_lop_CN = :lop, Ma_nganh = :ng, Ma_khoa = :kh
                        WHERE Ma_SV = :sv
                    ")->execute([
                        'ten' => $hoTen, 'ns' => $ngaySinh, 'gt' => $gioiTinh, 'em' => $email, 'sdt' => $sdt,
                        'tt'  => in_array($ttHoc, ['Dang_hoc', 'Canh_bao', 'Bao_luu', 'Tot_nghiep'], true) ? $ttHoc : 'Dang_hoc',
                        'lop' => $maLopCN, 'ng' => $lopInfo['Ma_nganh'], 'kh' => $lopInfo['Ma_khoa'], 'sv' => $maSV,
                    ]);
                    setFlash('success', "Đã cập nhật hồ sơ sinh viên [{$maSV}].");
                }
            } catch (Throwable $e) {
                setFlash('danger', 'Lỗi cập nhật sinh viên: ' . $e->getMessage());
            }
        }
        header('Location: ' . $retUrl);
        exit;
    }

    if ($action === 'save_can_bo') {
        $isEdit   = ((string)($_POST['is_edit'] ?? '0') === '1');
        $maCB     = strtoupper(trim((string)($_POST['ma_cb'] ?? '')));
        $hoTen    = trim((string)($_POST['ho_ten'] ?? ''));
        $hhhv     = trim((string)($_POST['hoc_ham_hoc_vi'] ?? ''));
        $chucVu   = trim((string)($_POST['chuc_vu'] ?? ''));
        $gioiTinh = ((string)($_POST['gioi_tinh'] ?? 'Nam') === 'Nữ') ? 'Nữ' : 'Nam';
        $email    = trim((string)($_POST['email'] ?? ''));
        $sdt      = trim((string)($_POST['sdt'] ?? ''));
        $maDV     = trim((string)($_POST['ma_dv'] ?? ''));
        $rolesIn  = $_POST['roles'] ?? [];
        $validRoles = array_values(array_intersect(
            is_array($rolesIn) ? $rolesIn : [],
            ['GIANG_VIEN', 'CO_VAN_HOC_TAP', 'QUAN_TRI_DAO_TAO']
        ));

        if ($maCB === '' || $hoTen === '' || $email === '' || $maDV === '' || empty($validRoles)) {
            setFlash('danger', 'Vui lòng nhập đầy đủ MSCB, Họ tên, Email, Đơn vị và chọn ít nhất 1 vai trò.');
        } else {
            // Bảo vệ toàn vẹn: Chặn bỏ vai trò Cố vấn học tập nếu cán bộ vẫn đang phụ trách lớp chuyên ngành
            $blockedByAdvising = false;
            if ($isEdit && !in_array('CO_VAN_HOC_TAP', $validRoles, true)) {
                $stAdv = $pdo->prepare("
                    SELECT Ma_lop_CN, Ten_lop_CN
                    FROM LOP_CHUYEN_NGANH
                    WHERE Ma_CB_co_van = :cb
                    ORDER BY Ma_khoa DESC, Ma_lop_CN ASC
                ");
                $stAdv->execute(['cb' => $maCB]);
                $advisingClasses = $stAdv->fetchAll();
                if (!empty($advisingClasses)) {
                    $classLabels = array_map(fn($c) => $c['Ma_lop_CN'], $advisingClasses);
                    setFlash(
                        'danger',
                        "Không thể thu hồi vai trò Cố vấn học tập của cán bộ [{$maCB} - {$hoTen}] vì đang phụ trách "
                        . count($classLabels) . ' lớp chuyên ngành: ' . implode(', ', $classLabels)
                        . '. Vui lòng chuyển sang tab "Lớp chuyên ngành & Cố vấn" để chuyển giao lớp cho giảng viên khác trước.'
                    );
                    $blockedByAdvising = true;
                }
            }

            if (!$blockedByAdvising) {
                try {
                    $pdo->beginTransaction();
                    $createdPwdMsg = '';
                    if (!$isEdit) {
                        $tempPwd = generateTempPassword(8);
                        $hash = password_hash($tempPwd, PASSWORD_BCRYPT);
                        $pdo->prepare("INSERT INTO TAI_KHOAN (Ten_dang_nhap, Mat_khau_hash, Trang_thai) VALUES (:u, :h, 'Hoat_dong')")
                            ->execute(['u' => $maCB, 'h' => $hash]);
                        $pdo->prepare("
                            INSERT INTO CAN_BO (Ma_CB, Ho_ten, Hoc_ham_hoc_vi, Chuc_vu, Gioi_tinh, Email, SDT, Ma_DV)
                            VALUES (:cb, :ten, :hh, :cv, :gt, :em, :sdt, :dv)
                        ")->execute([
                            'cb' => $maCB, 'ten' => $hoTen, 'hh' => $hhhv, 'cv' => $chucVu,
                            'gt' => $gioiTinh, 'em' => $email, 'sdt' => $sdt, 'dv' => $maDV,
                        ]);
                        $createdPwdMsg = " Mật khẩu tạm (chỉ hiển thị 1 lần): {$tempPwd}";
                    } else {
                        $pdo->prepare("
                            UPDATE CAN_BO
                            SET Ho_ten = :ten, Hoc_ham_hoc_vi = :hh, Chuc_vu = :cv, Gioi_tinh = :gt, Email = :em, SDT = :sdt, Ma_DV = :dv
                            WHERE Ma_CB = :cb
                        ")->execute([
                            'ten' => $hoTen, 'hh' => $hhhv, 'cv' => $chucVu,
                            'gt' => $gioiTinh, 'em' => $email, 'sdt' => $sdt, 'dv' => $maDV, 'cb' => $maCB,
                        ]);
                    }

                    $pdo->prepare("DELETE FROM PHAN_QUYEN WHERE Ten_dang_nhap = :u AND Ma_vai_tro IN ('GIANG_VIEN','CO_VAN_HOC_TAP','QUAN_TRI_DAO_TAO')")
                        ->execute(['u' => $maCB]);
                    $stRole = $pdo->prepare("INSERT IGNORE INTO PHAN_QUYEN (Ten_dang_nhap, Ma_vai_tro) VALUES (:u, :r)");
                    foreach ($validRoles as $r) {
                        $stRole->execute(['u' => $maCB, 'r' => $r]);
                    }

                    $pdo->commit();
                    setFlash('success', "Đã lưu hồ sơ & phân quyền cán bộ [{$maCB} - {$hoTen}].{$createdPwdMsg}");
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    setFlash('danger', 'Lỗi lưu cán bộ: ' . $e->getMessage());
                }
            }
        }
        header('Location: ' . $retUrl);
        exit;
    }

    // Thêm lớp chuyên ngành mới (bắt buộc gắn cố vấn học tập & tự động cấp quyền CO_VAN_HOC_TAP)
    if ($action === 'create_lop_cn') {
        $maLop   = strtoupper(trim((string)($_POST['ma_lop_cn'] ?? '')));
        $tenLop  = trim(preg_replace('/\s+/u', ' ', (string)($_POST['ten_lop_cn'] ?? '')) ?? '');
        $maKhoa  = trim((string)($_POST['ma_khoa'] ?? ''));
        $maNganh = trim((string)($_POST['ma_nganh'] ?? ''));
        $maCB    = trim((string)($_POST['ma_cb_co_van'] ?? ''));

        if (!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{2,8}$/', $maLop)) {
            setFlash('danger', "Mã lớp [{$maLop}] không đúng định dạng chuẩn ĐHCT (VD: DI26V7A1, DI2395A1).");
        } elseif (mb_strlen($tenLop, 'UTF-8') < 4) {
            setFlash('danger', 'Tên lớp chuyên ngành phải có ít nhất 4 ký tự.');
        } elseif ($maKhoa === '' || $maNganh === '' || $maCB === '') {
            setFlash('danger', 'Vui lòng chọn đầy đủ Khóa học, Ngành đào tạo và Cố vấn học tập phụ trách.');
        } else {
            try {
                $stDup = $pdo->prepare("SELECT 1 FROM LOP_CHUYEN_NGANH WHERE Ma_lop_CN = :lop LIMIT 1");
                $stDup->execute(['lop' => $maLop]);
                if ($stDup->fetchColumn()) {
                    setFlash('danger', "Mã lớp chuyên ngành [{$maLop}] đã tồn tại trong hệ thống.");
                } else {
                    $stCBChk = $pdo->prepare("SELECT Ho_ten, Hoc_ham_hoc_vi FROM CAN_BO WHERE Ma_CB = :cb LIMIT 1");
                    $stCBChk->execute(['cb' => $maCB]);
                    $cbInfo = $stCBChk->fetch();
                    $stCap = $pdo->prepare("SELECT COUNT(*) FROM LOP_CHUYEN_NGANH WHERE Ma_CB_co_van = :cb");
                    $stCap->execute(['cb' => $maCB]);
                    $curAdvisorClasses = (int)$stCap->fetchColumn();
                    if (!$cbInfo) {
                        setFlash('danger', 'Cố vấn học tập được chọn không tồn tại trong hệ thống.');
                    } elseif ($curAdvisorClasses >= 3) {
                        $cvFull = trim(($cbInfo['Hoc_ham_hoc_vi'] ?? '') . ' ' . $cbInfo['Ho_ten']);
                        setFlash('danger', "Cố vấn {$cvFull} đã đạt định mức tối đa 3 lớp cố vấn ({$curAdvisorClasses}/3), vui lòng chọn giảng viên khác.");
                    } else {
                        $pdo->beginTransaction();
                        $pdo->prepare("
                            INSERT INTO LOP_CHUYEN_NGANH (Ma_lop_CN, Ten_lop_CN, Ma_nganh, Ma_khoa, Ma_CB_co_van)
                            VALUES (:lop, :ten, :ng, :kh, :cb)
                        ")->execute([
                            'lop' => $maLop, 'ten' => $tenLop, 'ng' => $maNganh, 'kh' => $maKhoa, 'cb' => $maCB,
                        ]);
                        $pdo->prepare("INSERT IGNORE INTO PHAN_QUYEN (Ten_dang_nhap, Ma_vai_tro) VALUES (:cb, 'CO_VAN_HOC_TAP')")
                            ->execute(['cb' => $maCB]);
                        autoScheduleShcvhtForClass($pdo, $maLop, $studyNH, $studyHK);
                        autoScheduleShcvhtForClass($pdo, $maLop, $regNH, $regHK);
                        $pdo->commit();

                        $cvFull = trim(($cbInfo['Hoc_ham_hoc_vi'] ?? '') . ' ' . $cbInfo['Ho_ten']);
                        setFlash('success', "Đã tạo lớp chuyên ngành [{$maLop} - {$tenLop}], phân công cố vấn {$cvFull} ({$maCB}) và tự động khởi tạo lịch SHCVHT.");
                    }
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                setFlash('danger', 'Lỗi tạo lớp chuyên ngành: ' . $e->getMessage());
            }
        }
        header('Location: ' . $retUrl);
        exit;
    }

    // Chuyển giao cố vấn học tập: tự động cấp quyền cho CB mới và thu hồi ở CB cũ nếu không còn lớp nào
    if ($action === 'transfer_advisor') {
        $maLopCN = trim((string)($_POST['ma_lop_cn'] ?? ''));
        $newCB   = trim((string)($_POST['ma_cb_co_van'] ?? ''));

        if ($maLopCN === '' || $newCB === '') {
            setFlash('danger', 'Vui lòng chọn cố vấn học tập mới để chuyển giao lớp (không được bỏ trống cố vấn).');
        } else {
            try {
                $stCur = $pdo->prepare("SELECT Ma_lop_CN, Ten_lop_CN, Ma_CB_co_van FROM LOP_CHUYEN_NGANH WHERE Ma_lop_CN = :lop LIMIT 1");
                $stCur->execute(['lop' => $maLopCN]);
                $curLop = $stCur->fetch();

                $stNew = $pdo->prepare("SELECT Ma_CB, Ho_ten, Hoc_ham_hoc_vi FROM CAN_BO WHERE Ma_CB = :cb LIMIT 1");
                $stNew->execute(['cb' => $newCB]);
                $newInfo = $stNew->fetch();

                if (!$curLop) {
                    setFlash('danger', "Không tìm thấy lớp chuyên ngành [{$maLopCN}].");
                } elseif (!$newInfo) {
                    setFlash('danger', 'Cán bộ cố vấn mới không tồn tại.');
                } elseif ((string)$curLop['Ma_CB_co_van'] === $newCB) {
                    setFlash('info', "Lớp [{$maLopCN}] hiện đã do cán bộ này phụ trách, không có thay đổi.");
                } else {
                    $stCapNew = $pdo->prepare("SELECT COUNT(*) FROM LOP_CHUYEN_NGANH WHERE Ma_CB_co_van = :cb AND Ma_lop_CN <> :lop");
                    $stCapNew->execute(['cb' => $newCB, 'lop' => $maLopCN]);
                    $newAdvisorClasses = (int)$stCapNew->fetchColumn();
                    if ($newAdvisorClasses >= 3) {
                        $newName = trim(($newInfo['Hoc_ham_hoc_vi'] ?? '') . ' ' . $newInfo['Ho_ten']);
                        setFlash('danger', "Không thể chuyển giao: cố vấn {$newName} đã đạt định mức tối đa 3 lớp cố vấn ({$newAdvisorClasses}/3).");
                        header('Location: ' . $retUrl);
                        exit;
                    }
                    $oldCB = (string)($curLop['Ma_CB_co_van'] ?? '');
                    $pdo->beginTransaction();

                    $pdo->prepare("UPDATE LOP_CHUYEN_NGANH SET Ma_CB_co_van = :cb WHERE Ma_lop_CN = :lop")
                        ->execute(['cb' => $newCB, 'lop' => $maLopCN]);

                    // Tự động cấp quyền CO_VAN_HOC_TAP cho cán bộ mới nếu chưa có
                    $pdo->prepare("INSERT IGNORE INTO PHAN_QUYEN (Ten_dang_nhap, Ma_vai_tro) VALUES (:cb, 'CO_VAN_HOC_TAP')")
                        ->execute(['cb' => $newCB]);

                    $revokedNote = '';
                    if ($oldCB !== '' && $oldCB !== $newCB) {
                        $stRem = $pdo->prepare("SELECT COUNT(*) FROM LOP_CHUYEN_NGANH WHERE Ma_CB_co_van = :old_cb");
                        $stRem->execute(['old_cb' => $oldCB]);
                        if ((int)$stRem->fetchColumn() === 0) {
                            $pdo->prepare("DELETE FROM PHAN_QUYEN WHERE Ten_dang_nhap = :old_cb AND Ma_vai_tro = 'CO_VAN_HOC_TAP'")
                                ->execute(['old_cb' => $oldCB]);
                            $revokedNote = " Đồng thời đã tự động thu hồi quyền Cố vấn học tập của cán bộ cũ ({$oldCB}) do không còn phụ trách lớp nào.";
                        }
                    }

                    $pdo->commit();
                    $newName = trim(($newInfo['Hoc_ham_hoc_vi'] ?? '') . ' ' . $newInfo['Ho_ten']);
                    setFlash('success', "Đã chuyển giao lớp [{$maLopCN}] sang cố vấn {$newName} ({$newCB}).{$revokedNote}");
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                setFlash('danger', 'Lỗi chuyển giao cố vấn học tập: ' . $e->getMessage());
            }
        }
        header('Location: ' . $retUrl);
        exit;
    }

    if ($action === 'delete_lop_cn') {
        $maLopCN = trim((string)($_POST['ma_lop_cn'] ?? ''));
        if ($maLopCN !== '') {
            try {
                $stCur = $pdo->prepare("SELECT Ma_lop_CN, Ma_CB_co_van FROM LOP_CHUYEN_NGANH WHERE Ma_lop_CN = :lop LIMIT 1");
                $stCur->execute(['lop' => $maLopCN]);
                $curLop = $stCur->fetch();
                if (!$curLop) {
                    setFlash('danger', "Không tìm thấy lớp chuyên ngành [{$maLopCN}].");
                } else {
                    $stCntSV = $pdo->prepare("SELECT COUNT(*) FROM SINH_VIEN WHERE Ma_lop_CN = :lop");
                    $stCntSV->execute(['lop' => $maLopCN]);
                    $svCount = (int)$stCntSV->fetchColumn();
                    if ($svCount > 0) {
                        setFlash('danger', "Không thể xóa lớp [{$maLopCN}] vì đang có {$svCount} sinh viên thuộc lớp này.");
                    } else {
                        $oldCB = (string)($curLop['Ma_CB_co_van'] ?? '');
                        $pdo->beginTransaction();
                        $pdo->prepare("DELETE FROM LOP_CHUYEN_NGANH WHERE Ma_lop_CN = :lop")->execute(['lop' => $maLopCN]);
                        $revokedNote = '';
                        if ($oldCB !== '') {
                            $stRem = $pdo->prepare("SELECT COUNT(*) FROM LOP_CHUYEN_NGANH WHERE Ma_CB_co_van = :cb");
                            $stRem->execute(['cb' => $oldCB]);
                            if ((int)$stRem->fetchColumn() === 0) {
                                $pdo->prepare("DELETE FROM PHAN_QUYEN WHERE Ten_dang_nhap = :cb AND Ma_vai_tro = 'CO_VAN_HOC_TAP'")
                                    ->execute(['cb' => $oldCB]);
                                $revokedNote = " Đã thu hồi quyền Cố vấn học tập của cán bộ {$oldCB} do không còn phụ trách lớp nào.";
                            }
                        }
                        $pdo->commit();
                        setFlash('warning', "Đã xóa lớp chuyên ngành trống [{$maLopCN}].{$revokedNote}");
                    }
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                setFlash('danger', 'Lỗi xóa lớp chuyên ngành: ' . $e->getMessage());
            }
        }
        header('Location: ' . $retUrl);
        exit;
    }

    // Lưu / Cập nhật lịch Sinh hoạt cố vấn học tập cho 1 lớp chuyên ngành
    if ($action === 'save_lich_shcvht') {
        $maLopCN  = trim((string)($_POST['ma_lop_cn'] ?? ''));
        $tNH      = trim((string)($_POST['ma_nam_hoc'] ?? $shNH));
        $tHK      = trim((string)($_POST['ma_hk'] ?? $shHK));
        $thu      = (int)($_POST['thu'] ?? 2);
        $tiet     = (int)($_POST['tiet_bat_dau'] ?? 9);
        $maPhong  = trim((string)($_POST['ma_phong'] ?? ''));
        $tuanRaw  = trim((string)($_POST['tuan_sinh_hoat'] ?? ''));
        $ghiChu   = trim((string)($_POST['ghi_chu'] ?? ''));

        $wkMeta   = getSemesterWeekMeta($tHK);
        $wksArr   = parseShcvhtWeeks($tuanRaw, (int)$wkMeta['total_weeks']);
        $tetHit   = array_intersect($wksArr, $wkMeta['tet_weeks']);
        $tuanNorm = implode(',', $wksArr);

        $redirectSh = appUrl('quan_tri/nguoi_dung.php?tab=lop_cn&sh_term=' . urlencode($tNH . '|' . $tHK));

        if ($maLopCN === '' || $tNH === '' || $tHK === '') {
            setFlash('danger', 'Thiếu thông tin lớp chuyên ngành hoặc học kỳ.');
        } elseif ($thu < 2 || $thu > 7) {
            setFlash('danger', 'Thứ sinh hoạt phải từ Thứ 2 đến Thứ 7.');
        } elseif (!in_array($tiet, [9, 10], true)) {
            setFlash('danger', 'Lịch SHCVHT theo quy định ĐHCT chỉ xếp vào Tiết 9 (16:10–17:00) hoặc Tiết 10 (17:00–17:50).');
        } elseif ($maPhong === '') {
            setFlash('danger', 'Vui lòng chọn phòng học cho buổi SHCVHT.');
        } elseif (empty($wksArr)) {
            setFlash('danger', 'Vui lòng nhập ít nhất một tuần sinh hoạt hợp lệ (VD: 3,7,11).');
        } elseif (!empty($tetHit)) {
            setFlash('danger', 'Không thể xếp lịch SHCVHT vào tuần nghỉ Tết Nguyên đán (tuần ' . implode(', ', $tetHit) . ').');
        } else {
            $stRmOk = $pdo->prepare("SELECT Trang_thai_phong FROM PHONG_HOC WHERE Ma_phong = :mp LIMIT 1");
            $stRmOk->execute(['mp' => $maPhong]);
            $rmSt = $stRmOk->fetchColumn();
            if ($rmSt === false) {
                setFlash('danger', "Không tìm thấy phòng [{$maPhong}].");
            } elseif ($rmSt === 'Tam_ngung') {
                setFlash('danger', "Phòng [{$maPhong}] hiện đang tạm ngưng sử dụng.");
            } else {
                $chk = checkShcvhtConflicts($pdo, $maLopCN, $tNH, $tHK, $thu, $tiet, $maPhong, $tuanNorm);
                if ($chk['room_conflict'] !== null) {
                    setFlash('danger', 'Không thể lưu lịch SHCVHT: ' . $chk['room_conflict']);
                } elseif ($chk['advisor_conflict'] !== null) {
                    setFlash('danger', 'Không thể lưu lịch SHCVHT: ' . $chk['advisor_conflict']);
                } else {
                    try {
                        $pdo->prepare("
                            INSERT INTO LICH_SHCVHT (Ma_lop_CN, Ma_nam_hoc, Ma_HK, Thu, Tiet_bat_dau, So_tiet, Ma_phong, Tuan_sinh_hoat, Ghi_chu)
                            VALUES (:lop, :nh, :hk, :thu, :tiet, 1, :mp, :tuan, :gc)
                            ON DUPLICATE KEY UPDATE
                                Thu = VALUES(Thu),
                                Tiet_bat_dau = VALUES(Tiet_bat_dau),
                                Ma_phong = VALUES(Ma_phong),
                                Tuan_sinh_hoat = VALUES(Tuan_sinh_hoat),
                                Ghi_chu = VALUES(Ghi_chu)
                        ")->execute([
                            'lop'  => $maLopCN,
                            'nh'   => $tNH,
                            'hk'   => $tHK,
                            'thu'  => $thu,
                            'tiet' => $tiet,
                            'mp'   => $maPhong,
                            'tuan' => $tuanNorm,
                            'gc'   => $ghiChu !== '' ? $ghiChu : null,
                        ]);
                        if ($chk['student_conflict'] !== null) {
                            setFlash('warning', "Đã lưu lịch SHCVHT lớp [{$maLopCN}] (Thứ {$thu} · Tiết {$tiet} · Phòng {$maPhong} · Tuần {$tuanNorm}). Lưu ý: {$chk['student_conflict']}");
                        } else {
                            setFlash('success', "Đã cập nhật lịch SHCVHT lớp [{$maLopCN}]: Thứ {$thu}, Tiết {$tiet}, Phòng {$maPhong}, tuần {$tuanNorm}.");
                        }
                    } catch (Throwable $e) {
                        setFlash('danger', 'Lỗi lưu lịch SHCVHT: ' . $e->getMessage());
                    }
                }
            }
        }
        header('Location: ' . $redirectSh);
        exit;
    }

    // Cấp lại mật khẩu tạm ngẫu nhiên 8 ký tự (chỉ khi người dùng báo quên mật khẩu)
    if ($action === 'reset_password') {
        $target = trim((string)($_POST['username'] ?? ''));
        if ($target !== '') {
            $stChk = $pdo->prepare("SELECT Ten_dang_nhap FROM TAI_KHOAN WHERE Ten_dang_nhap = :u LIMIT 1");
            $stChk->execute(['u' => $target]);
            if (!$stChk->fetchColumn()) {
                setFlash('danger', "Không tìm thấy tài khoản [{$target}].");
            } else {
                $tempPwd = generateTempPassword(8);
                $hash = password_hash($tempPwd, PASSWORD_BCRYPT);
                $pdo->prepare("UPDATE TAI_KHOAN SET Mat_khau_hash = :h WHERE Ten_dang_nhap = :u")
                    ->execute(['h' => $hash, 'u' => $target]);
                setFlash(
                    'success',
                    "Đã cấp lại mật khẩu tạm cho tài khoản [{$target}]: {$tempPwd} — Vui lòng ghi nhận và bàn giao cho người dùng (chỉ hiển thị một lần, khuyến nghị đổi mật khẩu ngay sau khi đăng nhập)."
                );
            }
        }
        header('Location: ' . $retUrl);
        exit;
    }

    if ($action === 'toggle_account') {
        $target = trim((string)($_POST['username'] ?? ''));
        if ($target === $user['username']) {
            setFlash('danger', 'Không thể tự khóa tài khoản quản trị đang đăng nhập.');
        } elseif ($target !== '') {
            $pdo->prepare("UPDATE TAI_KHOAN SET Trang_thai = IF(Trang_thai = 'Hoat_dong', 'Khoa', 'Hoat_dong') WHERE Ten_dang_nhap = :u")
                ->execute(['u' => $target]);
            setFlash('warning', "Đã chuyển đổi trạng thái khóa/mở tài khoản [{$target}].");
        }
        header('Location: ' . $retUrl);
        exit;
    }
}

// ============================================================================
// TRUY VẤN DỮ LIỆU
// ============================================================================
$khoaList  = $pdo->query("SELECT Ma_khoa, Nam_tuyen_sinh FROM KHOA_HOC ORDER BY Nam_tuyen_sinh DESC")->fetchAll();
$nganhList = $pdo->query("SELECT Ma_nganh, Ten_nganh, Ma_DV FROM NGANH_DAO_TAO ORDER BY Ma_nganh ASC")->fetchAll();
$donViList = $pdo->query("SELECT Ma_DV, Ten_DV FROM DON_VI ORDER BY Loai_DV ASC, Ten_DV ASC")->fetchAll();

// Toàn bộ lớp chuyên ngành kèm sĩ số & thông tin cố vấn
$lopCNAll = $pdo->query("
    SELECT l.*, n.Ten_nganh, n.Ma_DV,
           cb.Ho_ten AS Ten_CV, cb.Hoc_ham_hoc_vi AS HH_CV, dv_cv.Ten_DV AS Ten_DV_CV,
           COALESCE(sv_cnt.si_so, 0) AS Si_so
    FROM LOP_CHUYEN_NGANH l
    JOIN NGANH_DAO_TAO n ON l.Ma_nganh = n.Ma_nganh
    LEFT JOIN CAN_BO cb ON l.Ma_CB_co_van = cb.Ma_CB
    LEFT JOIN DON_VI dv_cv ON cb.Ma_DV = dv_cv.Ma_DV
    LEFT JOIN (
        SELECT Ma_lop_CN, COUNT(*) AS si_so
        FROM SINH_VIEN
        GROUP BY Ma_lop_CN
    ) sv_cnt ON sv_cnt.Ma_lop_CN = l.Ma_lop_CN
    ORDER BY l.Ma_khoa DESC, l.Ma_lop_CN ASC
")->fetchAll();

// Đếm số lớp đang cố vấn theo từng cán bộ
$advisingCountByCB = [];
$advisingListByCB  = [];
foreach ($lopCNAll as $lc) {
    if (!empty($lc['Ma_CB_co_van'])) {
        $cbCode = (string)$lc['Ma_CB_co_van'];
        $advisingCountByCB[$cbCode] = ($advisingCountByCB[$cbCode] ?? 0) + 1;
        $advisingListByCB[$cbCode][] = $lc['Ma_lop_CN'];
    }
}

// Tab 1: Sinh viên (phân trang)
$svWhere = ['1=1'];
$svParams = [];
if ($fKhoa !== 'ALL') { $svWhere[] = 'sv.Ma_khoa = :kh'; $svParams['kh'] = $fKhoa; }
if ($fNganh !== 'ALL') { $svWhere[] = 'sv.Ma_nganh = :ng'; $svParams['ng'] = $fNganh; }
if ($fLopCN !== 'ALL') { $svWhere[] = 'sv.Ma_lop_CN = :lcn'; $svParams['lcn'] = $fLopCN; }
if ($fTT !== 'ALL') { $svWhere[] = 'sv.Trang_thai_hoc = :tt'; $svParams['tt'] = $fTT; }
if ($fQ !== '' && $activeTab === 'sinh_vien') {
    $svWhere[] = '(sv.Ma_SV LIKE :q1 OR sv.Ho_ten LIKE :q2 OR sv.Email LIKE :q3)';
    $svParams['q1'] = "%{$fQ}%";
    $svParams['q2'] = "%{$fQ}%";
    $svParams['q3'] = "%{$fQ}%";
}

$svWhereSql = implode(' AND ', $svWhere);
$stCnt = $pdo->prepare("SELECT COUNT(*) FROM SINH_VIEN sv WHERE {$svWhereSql}");
$stCnt->execute($svParams);
$totalSV = (int)$stCnt->fetchColumn();
$totalPages = max(1, (int)ceil($totalSV / $perPage));
if ($page > $totalPages) $page = $totalPages;
$offset = ($page - 1) * $perPage;

$svList = [];
if ($activeTab === 'sinh_vien') {
    $stSV = $pdo->prepare("
        SELECT sv.*, n.Ten_nganh, tk.Trang_thai AS Trang_thai_TK
        FROM SINH_VIEN sv
        JOIN NGANH_DAO_TAO n ON sv.Ma_nganh = n.Ma_nganh
        JOIN TAI_KHOAN tk ON sv.Ma_SV = tk.Ten_dang_nhap
        WHERE {$svWhereSql}
        ORDER BY sv.Ma_khoa DESC, sv.Ma_SV ASC
        LIMIT {$perPage} OFFSET {$offset}
    ");
    $stSV->execute($svParams);
    $svList = $stSV->fetchAll();
}

// Tab 2: Cán bộ & Phân quyền
$cbList = [];
if ($activeTab === 'can_bo') {
    $cbWhere = ['1=1'];
    $cbParams = [];
    if ($fDV !== 'ALL') { $cbWhere[] = 'cb.Ma_DV = :dv'; $cbParams['dv'] = $fDV; }
    if ($fQ !== '') {
        $cbWhere[] = '(cb.Ma_CB LIKE :q1 OR cb.Ho_ten LIKE :q2 OR cb.Email LIKE :q3)';
        $cbParams['q1'] = "%{$fQ}%";
        $cbParams['q2'] = "%{$fQ}%";
        $cbParams['q3'] = "%{$fQ}%";
    }
    $stCB = $pdo->prepare("
        SELECT cb.*, dv.Ten_DV, tk.Trang_thai AS Trang_thai_TK, tk.Lan_dang_nhap_cuoi,
               GROUP_CONCAT(pq.Ma_vai_tro ORDER BY pq.Ma_vai_tro SEPARATOR ',') AS Roles_csv
        FROM CAN_BO cb
        JOIN DON_VI dv ON cb.Ma_DV = dv.Ma_DV
        JOIN TAI_KHOAN tk ON cb.Ma_CB = tk.Ten_dang_nhap
        LEFT JOIN PHAN_QUYEN pq ON cb.Ma_CB = pq.Ten_dang_nhap
        WHERE " . implode(' AND ', $cbWhere) . "
        GROUP BY cb.Ma_CB
        ORDER BY cb.Ma_DV ASC, cb.Ma_CB ASC
    ");
    $stCB->execute($cbParams);
    $cbList = $stCB->fetchAll();
}

// Danh sách giảng viên tiềm năng cho cố vấn (Tab 3)
$allLecturers = $pdo->query("
    SELECT cb.Ma_CB, cb.Ho_ten, cb.Hoc_ham_hoc_vi, cb.Ma_DV, dv.Ten_DV
    FROM CAN_BO cb
    JOIN DON_VI dv ON cb.Ma_DV = dv.Ma_DV
    JOIN TAI_KHOAN tk ON cb.Ma_CB = tk.Ten_dang_nhap
    WHERE cb.Ma_DV <> 'P_DT' AND tk.Trang_thai = 'Hoat_dong'
    ORDER BY dv.Ten_DV ASC, cb.Ho_ten ASC
")->fetchAll();

$lecturersForJS = [];
foreach ($allLecturers as $lec) {
    $lecturersForJS[] = [
        'ma_cb'   => $lec['Ma_CB'],
        'ho_ten'  => $lec['Ho_ten'],
        'hhhv'    => $lec['Hoc_ham_hoc_vi'] ?? '',
        'ma_dv'   => $lec['Ma_DV'],
        'ten_dv'  => $lec['Ten_DV'],
        'so_lop'  => $advisingCountByCB[$lec['Ma_CB']] ?? 0,
    ];
}

// Danh sách cố vấn đang phụ trách lớp để dựng bộ lọc Tab 3
$currentAdvisorsFilter = [];
foreach ($lopCNAll as $lc) {
    if (!empty($lc['Ma_CB_co_van']) && !isset($currentAdvisorsFilter[$lc['Ma_CB_co_van']])) {
        $currentAdvisorsFilter[$lc['Ma_CB_co_van']] = trim(($lc['HH_CV'] ?? '') . ' ' . ($lc['Ten_CV'] ?? ''));
    }
}
asort($currentAdvisorsFilter);

// Lịch SHCVHT theo lớp chuyên ngành cho học kỳ đang chọn ở Tab 3
$shcvhtByLop = [];
if ($activeTab === 'lop_cn') {
    $stSh = $pdo->prepare("
        SELECT Ma_lop_CN, Thu, Tiet_bat_dau, So_tiet, Ma_phong, Tuan_sinh_hoat, Ghi_chu
        FROM LICH_SHCVHT
        WHERE Ma_nam_hoc = :nh AND Ma_HK = :hk
    ");
    $stSh->execute(['nh' => $shNH, 'hk' => $shHK]);
    foreach ($stSh->fetchAll() as $shr) {
        $shcvhtByLop[$shr['Ma_lop_CN']] = $shr;
    }
}

// Lọc danh sách lớp chuyên ngành cho Tab 3
$filteredLopCN = [];
if ($activeTab === 'lop_cn') {
    foreach ($lopCNAll as $lc) {
        if ($fLopKhoa !== 'ALL' && $lc['Ma_khoa'] !== $fLopKhoa) continue;
        if ($fLopNganh !== 'ALL' && $lc['Ma_nganh'] !== $fLopNganh) continue;
        if ($fLopCV !== 'ALL' && (string)$lc['Ma_CB_co_van'] !== $fLopCV) continue;
        if ($fLopQ !== '') {
            $hay = mb_strtolower($lc['Ma_lop_CN'] . ' ' . $lc['Ten_lop_CN'] . ' ' . $lc['Ten_nganh'], 'UTF-8');
            if (mb_strpos($hay, mb_strtolower($fLopQ, 'UTF-8')) === false) continue;
        }
        $filteredLopCN[] = $lc;
    }
}

$nganhDVMap = [];
foreach ($nganhList as $ng) {
    $nganhDVMap[$ng['Ma_nganh']] = $ng['Ma_DV'];
}

$currentUrl = $_SERVER['REQUEST_URI'] ?? appUrl('quan_tri/nguoi_dung.php?tab=' . $activeTab);

$ttHocMap = [
    'Dang_hoc'   => ['Đang học',    'ctu-tag--success'],
    'Canh_bao'   => ['Cảnh báo HV', 'ctu-tag--warning'],
    'Bao_luu'    => ['Bảo lưu',     'ctu-tag--neutral'],
    'Tot_nghiep' => ['Tốt nghiệp',  'ctu-tag--info'],
];

$roleTagMap = [
    'QUAN_TRI_DAO_TAO' => ['Quản trị ĐT', 'ctu-tag--danger'],
    'GIANG_VIEN'       => ['Giảng viên',  'ctu-tag--info'],
    'CO_VAN_HOC_TAP'   => ['Cố vấn HT',   'ctu-tag--success'],
];

renderLayoutHeader($pdo, 'quan_tri', 'Người dùng & Phân quyền', 'nguoi_dung');
?>

<section class="ctu-section">
    <div class="ctu-section-head">
        <h1 class="ctu-section-title">Quản lý tài khoản sinh viên, cán bộ, phân quyền &amp; lớp chuyên ngành</h1>
    </div>

    <nav class="ctu-tabs">
        <a class="ctu-tab <?= $activeTab === 'sinh_vien' ? 'active' : '' ?>" href="nguoi_dung.php?tab=sinh_vien">
            Sinh viên
        </a>
        <a class="ctu-tab <?= $activeTab === 'can_bo' ? 'active' : '' ?>" href="nguoi_dung.php?tab=can_bo">
            Cán bộ &amp; Phân quyền
        </a>
        <a class="ctu-tab <?= $activeTab === 'lop_cn' ? 'active' : '' ?>" href="nguoi_dung.php?tab=lop_cn">
            Lớp chuyên ngành &amp; Cố vấn
        </a>
    </nav>

    <?php if ($activeTab === 'sinh_vien'): ?>
        <!-- TAB 1: SINH VIÊN -->
        <form method="GET" action="nguoi_dung.php" class="ctu-filter-bar">
            <input type="hidden" name="tab" value="sinh_vien">
            <div class="ctu-filter-group">
                <div class="ctu-field">
                    <label for="svKhoa">Khóa</label>
                    <select id="svKhoa" name="khoa" class="ctu-select num" style="width: 96px;" onchange="filterStudentClassOptions('svKhoa', 'svNganh', 'svLop', true)">
                        <option value="ALL">Tất cả</option>
                        <?php foreach ($khoaList as $k): ?>
                            <option value="<?= e($k['Ma_khoa']) ?>" <?= $fKhoa === $k['Ma_khoa'] ? 'selected' : '' ?>><?= e($k['Ma_khoa']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="svNganh">Ngành</label>
                    <select id="svNganh" name="nganh" class="ctu-select" style="width: 215px;" onchange="filterStudentClassOptions('svKhoa', 'svNganh', 'svLop', true)">
                        <option value="ALL">Tất cả 8 ngành</option>
                        <?php foreach ($nganhList as $ng): ?>
                            <option value="<?= e($ng['Ma_nganh']) ?>" <?= $fNganh === $ng['Ma_nganh'] ? 'selected' : '' ?>><?= e($ng['Ten_nganh']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="svLop">Lớp CN</label>
                    <select id="svLop" name="lop_cn" class="ctu-select" style="min-width: 270px; max-width: 340px;">
                        <option value="ALL">Tất cả lớp</option>
                        <?php foreach ($lopCNAll as $lc): ?>
                            <option value="<?= e($lc['Ma_lop_CN']) ?>"
                                    data-khoa="<?= e($lc['Ma_khoa']) ?>"
                                    data-nganh="<?= e($lc['Ma_nganh']) ?>"
                                    <?= $fLopCN === $lc['Ma_lop_CN'] ? 'selected' : '' ?>>
                                <?= e($lc['Ma_lop_CN'] . ' — ' . $lc['Ten_nganh'] . ' · ' . $lc['Ma_khoa']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="svTT">Trạng thái</label>
                    <select id="svTT" name="tt" class="ctu-select" style="width: 135px;">
                        <option value="ALL">Tất cả</option>
                        <option value="Dang_hoc" <?= $fTT === 'Dang_hoc' ? 'selected' : '' ?>>Đang học</option>
                        <option value="Canh_bao" <?= $fTT === 'Canh_bao' ? 'selected' : '' ?>>Cảnh báo HV</option>
                        <option value="Bao_luu" <?= $fTT === 'Bao_luu' ? 'selected' : '' ?>>Bảo lưu</option>
                        <option value="Tot_nghiep" <?= $fTT === 'Tot_nghiep' ? 'selected' : '' ?>>Tốt nghiệp</option>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="svQ">MSSV / Họ tên</label>
                    <input id="svQ" type="text" name="q" class="ctu-input" style="width: 185px;" placeholder="B2300001, An..." value="<?= e($fQ) ?>">
                </div>
                <button type="submit" class="ctu-btn ctu-btn--primary">Lọc</button>
                <a href="nguoi_dung.php?tab=sinh_vien" class="ctu-btn ctu-btn--secondary">Đặt lại</a>
            </div>
            <button type="button" class="ctu-btn ctu-btn--primary" onclick="openSvModal(null)">+ Thêm sinh viên mới</button>
        </form>

        <div class="ctu-table-wrap">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th style="width: 96px;">MSSV</th>
                        <th>Họ và tên</th>
                        <th class="text-center" style="width: 62px;">Khóa</th>
                        <th class="text-center" style="width: 95px;">Lớp CN</th>
                        <th style="width: 210px;">Ngành đào tạo</th>
                        <th class="text-center" style="width: 95px;">Ngày sinh</th>
                        <th class="text-center" style="width: 105px;">Học vụ</th>
                        <th class="text-center" style="width: 85px;">Tài khoản</th>
                        <th class="text-center" style="width: 220px;">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($svList)): ?>
                        <tr><td colspan="9" class="text-center py-4 text-secondary">Không tìm thấy sinh viên phù hợp.</td></tr>
                    <?php else: ?>
                        <?php foreach ($svList as $sv):
                            $ttMeta = $ttHocMap[$sv['Trang_thai_hoc']] ?? [$sv['Trang_thai_hoc'], 'ctu-tag--neutral'];
                            $isLocked = ($sv['Trang_thai_TK'] === 'Khoa');
                        ?>
                            <tr class="<?= $isLocked ? 'row-muted' : '' ?>">
                                <td class="code"><?= e($sv['Ma_SV']) ?></td>
                                <td>
                                    <div class="fw-semibold"><?= e($sv['Ho_ten']) ?></div>
                                    <div class="small text-secondary"><?= e($sv['Email']) ?></div>
                                </td>
                                <td class="text-center num fw-semibold"><?= e($sv['Ma_khoa']) ?></td>
                                <td class="text-center num"><?= e($sv['Ma_lop_CN']) ?></td>
                                <td><?= e($sv['Ten_nganh']) ?></td>
                                <td class="text-center num"><?= date('d/m/Y', strtotime($sv['Ngay_sinh'])) ?></td>
                                <td class="text-center"><span class="ctu-tag <?= e($ttMeta[1]) ?>"><?= e($ttMeta[0]) ?></span></td>
                                <td class="text-center">
                                    <?= $isLocked ? '<span class="ctu-tag ctu-tag--danger">Đã khóa</span>' : '<span class="ctu-tag ctu-tag--success">Hoạt động</span>' ?>
                                </td>
                                <td class="text-center">
                                    <div class="d-inline-flex gap-1">
                                        <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm"
                                                onclick='openSvModal(<?= json_encode($sv, JSON_UNESCAPED_UNICODE) ?>)'>Sửa</button>
                                        <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm"
                                                onclick='openResetPwdModal(<?= json_encode($sv["Ma_SV"], JSON_UNESCAPED_UNICODE) ?>, <?= json_encode($sv["Ho_ten"], JSON_UNESCAPED_UNICODE) ?>, "sinh viên")'>
                                            Cấp lại MK
                                        </button>
                                        <form method="POST" action="nguoi_dung.php?tab=sinh_vien">
                                            <input type="hidden" name="action" value="toggle_account">
                                            <input type="hidden" name="username" value="<?= e($sv['Ma_SV']) ?>">
                                            <input type="hidden" name="return_url" value="<?= e($currentUrl) ?>">
                                            <button type="submit" class="ctu-btn ctu-btn--danger-outline ctu-btn--sm">
                                                <?= $isLocked ? 'Mở' : 'Khóa' ?>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="ctu-pagination">
            <span class="num">Hiển thị <?= count($svList) ?> / <?= $totalSV ?> sinh viên (Trang <?= $page ?> / <?= $totalPages ?>)</span>
            <div class="ctu-page-links">
                <?php
                $baseQuery = 'tab=sinh_vien&khoa=' . urlencode($fKhoa) . '&nganh=' . urlencode($fNganh) . '&lop_cn=' . urlencode($fLopCN) . '&tt=' . urlencode($fTT) . '&q=' . urlencode($fQ);
                $pStart = max(1, $page - 3);
                $pEnd = min($totalPages, $page + 3);
                if ($page > 1): ?>
                    <a class="ctu-page-link" href="nguoi_dung.php?<?= $baseQuery ?>&page=<?= $page - 1 ?>">&laquo;</a>
                <?php endif;
                for ($p = $pStart; $p <= $pEnd; $p++): ?>
                    <a class="ctu-page-link <?= $p === $page ? 'active' : '' ?>" href="nguoi_dung.php?<?= $baseQuery ?>&page=<?= $p ?>"><?= $p ?></a>
                <?php endfor;
                if ($page < $totalPages): ?>
                    <a class="ctu-page-link" href="nguoi_dung.php?<?= $baseQuery ?>&page=<?= $page + 1 ?>">&raquo;</a>
                <?php endif; ?>
            </div>
        </div>

    <?php elseif ($activeTab === 'can_bo'): ?>
        <!-- TAB 2: CÁN BỘ & PHÂN QUYỀN -->
        <form method="GET" action="nguoi_dung.php" class="ctu-filter-bar">
            <input type="hidden" name="tab" value="can_bo">
            <div class="ctu-filter-group">
                <div class="ctu-field">
                    <label for="cbDV">Đơn vị / Khoa</label>
                    <select id="cbDV" name="ma_dv" class="ctu-select" style="min-width: 240px;">
                        <option value="ALL">Tất cả đơn vị</option>
                        <?php foreach ($donViList as $dv): ?>
                            <option value="<?= e($dv['Ma_DV']) ?>" <?= $fDV === $dv['Ma_DV'] ? 'selected' : '' ?>><?= e($dv['Ten_DV']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="cbQ">MSCB / Họ tên / Email</label>
                    <input id="cbQ" type="text" name="q" class="ctu-input" style="width: 220px;" value="<?= e($fQ) ?>" placeholder="002625, Tuấn...">
                </div>
                <button type="submit" class="ctu-btn ctu-btn--primary">Lọc</button>
                <a href="nguoi_dung.php?tab=can_bo" class="ctu-btn ctu-btn--secondary">Đặt lại</a>
            </div>
            <button type="button" class="ctu-btn ctu-btn--primary" onclick="openCbModal(null)">+ Thêm cán bộ</button>
        </form>

        <div class="ctu-table-wrap">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th style="width: 82px;">MSCB</th>
                        <th>Học vị &amp; Họ tên</th>
                        <th style="width: 220px;">Đơn vị công tác</th>
                        <th style="width: 250px;">Vai trò được cấp</th>
                        <th class="text-center" style="width: 90px;">Tài khoản</th>
                        <th class="text-center" style="width: 245px;">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($cbList)): ?>
                        <tr><td colspan="6" class="text-center py-4 text-secondary">Không tìm thấy cán bộ phù hợp.</td></tr>
                    <?php else: ?>
                        <?php foreach ($cbList as $cb):
                            $rArr = array_filter(explode(',', (string)$cb['Roles_csv']));
                            $isLocked = ($cb['Trang_thai_TK'] === 'Khoa');
                            $advClasses = $advisingListByCB[$cb['Ma_CB']] ?? [];
                        ?>
                            <tr class="<?= $isLocked ? 'row-muted' : '' ?>">
                                <td class="code"><?= e($cb['Ma_CB']) ?></td>
                                <td>
                                    <div class="fw-semibold"><?= e(trim(($cb['Hoc_ham_hoc_vi'] ?? '') . ' ' . $cb['Ho_ten'])) ?></div>
                                    <div class="small text-secondary"><?= e($cb['Chuc_vu'] ?? '') ?> &middot; <?= e($cb['Email']) ?></div>
                                </td>
                                <td><?= e($cb['Ten_DV']) ?></td>
                                <td>
                                    <div class="d-flex flex-wrap gap-1">
                                        <?php foreach ($rArr as $rv):
                                            $rm = $roleTagMap[$rv] ?? [$rv, 'ctu-tag--neutral'];
                                        ?>
                                            <span class="ctu-tag <?= e($rm[1]) ?>"><?= e($rm[0]) ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                    <?php if (!empty($advClasses)): ?>
                                        <div class="small text-secondary mt-1 num">
                                            Cố vấn <?= count($advClasses) ?> lớp: <?= e(implode(', ', $advClasses)) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?= $isLocked ? '<span class="ctu-tag ctu-tag--danger">Đã khóa</span>' : '<span class="ctu-tag ctu-tag--success">Hoạt động</span>' ?>
                                </td>
                                <td class="text-center">
                                    <div class="d-inline-flex gap-1">
                                        <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm"
                                                onclick='openCbModal(<?= json_encode([
                                                    "ma_cb"            => $cb["Ma_CB"],
                                                    "ho_ten"           => $cb["Ho_ten"],
                                                    "hoc_ham_hoc_vi"   => $cb["Hoc_ham_hoc_vi"] ?? "",
                                                    "chuc_vu"          => $cb["Chuc_vu"] ?? "",
                                                    "gioi_tinh"        => $cb["Gioi_tinh"],
                                                    "email"            => $cb["Email"],
                                                    "sdt"              => $cb["SDT"] ?? "",
                                                    "ma_dv"            => $cb["Ma_DV"],
                                                    "roles"            => array_values($rArr),
                                                    "advising_classes" => $advClasses,
                                                ], JSON_UNESCAPED_UNICODE) ?>)'>Sửa / Quyền</button>
                                        <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm"
                                                onclick='openResetPwdModal(<?= json_encode($cb["Ma_CB"], JSON_UNESCAPED_UNICODE) ?>, <?= json_encode(trim(($cb["Hoc_ham_hoc_vi"] ?? "") . " " . $cb["Ho_ten"]), JSON_UNESCAPED_UNICODE) ?>, "cán bộ")'>
                                            Cấp lại MK
                                        </button>
                                        <?php if ($cb['Ma_CB'] !== $user['username']): ?>
                                            <form method="POST" action="nguoi_dung.php?tab=can_bo">
                                                <input type="hidden" name="action" value="toggle_account">
                                                <input type="hidden" name="username" value="<?= e($cb['Ma_CB']) ?>">
                                                <input type="hidden" name="return_url" value="<?= e($currentUrl) ?>">
                                                <button type="submit" class="ctu-btn ctu-btn--danger-outline ctu-btn--sm"><?= $isLocked ? 'Mở' : 'Khóa' ?></button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

    <?php else: ?>
        <!-- TAB 3: LỚP CHUYÊN NGÀNH & CỐ VẤN HỌC TẬP -->
        <form method="GET" action="nguoi_dung.php" class="ctu-filter-bar">
            <input type="hidden" name="tab" value="lop_cn">
            <div class="ctu-filter-group">
                <div class="ctu-field">
                    <label for="lShTerm">Học kỳ lịch SHCVHT</label>
                    <select id="lShTerm" name="sh_term" class="ctu-select num" style="min-width: 230px;" onchange="this.form.submit()">
                        <?php foreach ($shTermOptions as $tk => $tlbl): ?>
                            <option value="<?= e($tk) ?>" <?= $fShTerm === $tk ? 'selected' : '' ?>><?= e($tlbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="lKhoa">Khóa học</label>
                    <select id="lKhoa" name="khoa_lop" class="ctu-select num" style="width: 96px;">
                        <option value="ALL">Tất cả</option>
                        <?php foreach ($khoaList as $k): ?>
                            <option value="<?= e($k['Ma_khoa']) ?>" <?= $fLopKhoa === $k['Ma_khoa'] ? 'selected' : '' ?>><?= e($k['Ma_khoa']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="lNganh">Ngành đào tạo</label>
                    <select id="lNganh" name="nganh_lop" class="ctu-select" style="width: 205px;">
                        <option value="ALL">Tất cả 8 ngành</option>
                        <?php foreach ($nganhList as $ng): ?>
                            <option value="<?= e($ng['Ma_nganh']) ?>" <?= $fLopNganh === $ng['Ma_nganh'] ? 'selected' : '' ?>><?= e($ng['Ten_nganh']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="lCV">Cố vấn học tập</label>
                    <select id="lCV" name="cv_lop" class="ctu-select" style="min-width: 245px; width: 265px;">
                        <option value="ALL">Tất cả cố vấn</option>
                        <?php foreach ($currentAdvisorsFilter as $cbCode => $cbLabel): ?>
                            <option value="<?= e($cbCode) ?>" <?= $fLopCV === $cbCode ? 'selected' : '' ?>><?= e($cbLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="lQ">Mã lớp / Tên lớp</label>
                    <input id="lQ" type="text" name="q_lop" class="ctu-input" style="width: 155px;" value="<?= e($fLopQ) ?>" placeholder="DI2395A1...">
                </div>
                <button type="submit" class="ctu-btn ctu-btn--primary">Lọc</button>
                <a href="nguoi_dung.php?tab=lop_cn" class="ctu-btn ctu-btn--secondary">Đặt lại</a>
            </div>
            <button type="button" class="ctu-btn ctu-btn--primary" onclick="openCreateLopModal()">+ Thêm lớp chuyên ngành mới</button>
        </form>

        <div class="ctu-table-wrap">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th class="text-center" style="width: 44px;">STT</th>
                        <th style="width: 96px;">Mã lớp</th>
                        <th>Tên lớp chuyên ngành</th>
                        <th class="text-center" style="width: 58px;">Khóa</th>
                        <th style="width: 175px;">Ngành đào tạo</th>
                        <th class="text-center" style="width: 72px;">Sĩ số</th>
                        <th style="width: 205px;">Cố vấn học tập hiện tại</th>
                        <th style="width: 195px;">Lịch SHCVHT</th>
                        <th class="text-center" style="width: 245px;">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($filteredLopCN)): ?>
                        <tr><td colspan="9" class="text-center py-4 text-secondary">Không tìm thấy lớp chuyên ngành phù hợp.</td></tr>
                    <?php else: ?>
                        <?php foreach ($filteredLopCN as $idx => $lc):
                            $cvFullName = !empty($lc['Ten_CV']) ? trim(($lc['HH_CV'] ?? '') . ' ' . $lc['Ten_CV']) : '';
                            $shRow = $shcvhtByLop[$lc['Ma_lop_CN']] ?? null;
                        ?>
                            <tr>
                                <td class="text-center num text-secondary"><?= $idx + 1 ?></td>
                                <td class="code"><?= e($lc['Ma_lop_CN']) ?></td>
                                <td class="fw-semibold"><?= e($lc['Ten_lop_CN']) ?></td>
                                <td class="text-center num fw-semibold"><?= e($lc['Ma_khoa']) ?></td>
                                <td><?= e($lc['Ten_nganh']) ?></td>
                                <td class="text-center">
                                    <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm num"
                                            title="Xem danh sách sinh viên lớp <?= e($lc['Ma_lop_CN']) ?>"
                                            onclick='openClassStudentsModal(<?= json_encode($lc["Ma_lop_CN"], JSON_UNESCAPED_UNICODE) ?>)'>
                                        <?= (int)$lc['Si_so'] ?> SV
                                    </button>
                                </td>
                                <td>
                                    <?php if ($cvFullName !== ''): ?>
                                        <div class="fw-semibold"><?= e($cvFullName) ?></div>
                                        <div class="small text-secondary"><?= e($lc['Ten_DV_CV'] ?? '') ?> <span class="num">(<?= e($lc['Ma_CB_co_van']) ?>)</span></div>
                                    <?php else: ?>
                                        <span class="ctu-tag ctu-tag--danger">Chưa phân công</span>
                                    <?php endif; ?>
                                </td>
                                <td class="num small">
                                    <?php if ($shRow): ?>
                                        <div class="fw-semibold" style="color: #166534;">
                                            <?= e(formatThuLabel((int)$shRow['Thu'])) ?> &middot; Tiết <?= (int)$shRow['Tiet_bat_dau'] ?> &middot; <?= e($shRow['Ma_phong']) ?>
                                        </div>
                                        <div class="text-secondary">Tuần: <?= e(str_replace(',', ', ', (string)$shRow['Tuan_sinh_hoat'])) ?></div>
                                    <?php else: ?>
                                        <span class="text-secondary">Chưa xếp lịch</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <div class="d-inline-flex gap-1 flex-wrap justify-content-center">
                                        <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm"
                                                onclick='openShcvhtModal(<?= json_encode([
                                                    "ma_lop_cn"   => $lc["Ma_lop_CN"],
                                                    "ten_lop_cn"  => $lc["Ten_lop_CN"],
                                                    "cv_name"     => $cvFullName !== "" ? $cvFullName : "Chưa phân công",
                                                    "ma_nam_hoc"  => $shNH,
                                                    "ma_hk"       => $shHK,
                                                    "thu"         => $shRow ? (int)$shRow["Thu"] : 2,
                                                    "tiet"        => $shRow ? (int)$shRow["Tiet_bat_dau"] : 9,
                                                    "ma_phong"    => $shRow ? (string)$shRow["Ma_phong"] : "",
                                                    "tuan"        => $shRow ? (string)$shRow["Tuan_sinh_hoat"] : getDefaultShcvhtWeeks($shHK),
                                                    "ghi_chu"     => $shRow ? (string)($shRow["Ghi_chu"] ?? "") : "Sinh hoạt cố vấn học tập định kỳ",
                                                ], JSON_UNESCAPED_UNICODE) ?>)'>
                                            Lịch SHCVHT
                                        </button>
                                        <button type="button" class="ctu-btn ctu-btn--primary ctu-btn--sm"
                                                onclick='openTransferAdvisorModal(<?= json_encode([
                                                    "ma_lop_cn"   => $lc["Ma_lop_CN"],
                                                    "ten_lop_cn"  => $lc["Ten_lop_CN"],
                                                    "ma_khoa"     => $lc["Ma_khoa"],
                                                    "ten_nganh"   => $lc["Ten_nganh"],
                                                    "ma_dv"       => $lc["Ma_DV"],
                                                    "ma_cb_cur"   => $lc["Ma_CB_co_van"] ?? "",
                                                    "ten_cv_cur"  => $cvFullName !== "" ? ($cvFullName . " (" . $lc["Ma_CB_co_van"] . ")") : "Chưa phân công",
                                                ], JSON_UNESCAPED_UNICODE) ?>)'>
                                            Đổi cố vấn
                                        </button>
                                        <?php if ((int)$lc['Si_so'] === 0): ?>
                                            <form method="POST" action="nguoi_dung.php?tab=lop_cn" class="d-inline"
                                                  onsubmit="return confirm('Xóa lớp chuyên ngành trống [<?= e($lc['Ma_lop_CN']) ?>]?');">
                                                <input type="hidden" name="action" value="delete_lop_cn">
                                                <input type="hidden" name="ma_lop_cn" value="<?= e($lc['Ma_lop_CN']) ?>">
                                                <button type="submit" class="ctu-btn ctu-btn--danger-outline ctu-btn--sm">Xóa</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<!-- DATALIST GỢI Ý CHUẨN CHO HỒ SƠ CÁN BỘ -->
<datalist id="dlHocHamHocVi">
    <option value="Cử nhân">
    <option value="Kỹ sư">
    <option value="ThS.">
    <option value="TS.">
    <option value="PGS.TS.">
    <option value="GS.TS.">
</datalist>
<datalist id="dlChucVu">
    <option value="Giảng viên">
    <option value="Giảng viên chính">
    <option value="Trưởng bộ môn">
    <option value="Phó Trưởng bộ môn">
    <option value="Trưởng khoa">
    <option value="Phó Trưởng khoa">
    <option value="Hiệu trưởng">
    <option value="Phó Hiệu trưởng">
    <option value="Chuyên viên Phòng Đào tạo">
</datalist>

<!-- MODAL XÁC NHẬN CẤP LẠI MẬT KHẨU TẠM NGẪU NHIÊN -->
<div class="modal fade ctu-modal" id="modalResetPwd" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="nguoi_dung.php?tab=<?= e($activeTab) ?>" class="modal-content">
            <input type="hidden" name="action" value="reset_password">
            <input type="hidden" name="username" id="rpUsername" value="">
            <input type="hidden" name="return_url" value="<?= e($currentUrl) ?>">
            <div class="modal-header">
                <h5 class="modal-title">Xác nhận cấp lại mật khẩu tạm</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div class="ctu-alert ctu-alert--warning mb-3">
                    <span><strong>Lưu ý bảo mật:</strong> Chỉ thực hiện khi sinh viên/cán bộ báo quên mật khẩu.</span>
                </div>
                <p class="mb-2">
                    Tài khoản nhận cấp lại mật khẩu: <strong id="rpTargetLabel" class="num"></strong>
                </p>
                <p class="small text-secondary mb-0">
                    Hệ thống sẽ tự động sinh <strong>mật khẩu tạm ngẫu nhiên 8 ký tự</strong> (gồm chữ hoa, chữ thường và số), lưu mã hóa an toàn vào hệ thống và hiển thị một lần duy nhất sau khi xác nhận để quản trị viên bàn giao.
                </p>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Hủy</button>
                <button type="submit" class="ctu-btn ctu-btn--primary">Xác nhận cấp lại mật khẩu</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL THÊM / SỬA SINH VIÊN -->
<div class="modal fade ctu-modal" id="modalSV" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <form method="POST" action="nguoi_dung.php?tab=sinh_vien" class="modal-content">
            <input type="hidden" name="action" id="svAction" value="create_student">
            <input type="hidden" name="return_url" value="<?= e($currentUrl) ?>">
            <div class="modal-header">
                <h5 class="modal-title" id="svModalTitle">Thêm sinh viên mới</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div class="ctu-alert ctu-alert--info mb-3" id="svCreateNotice">
                    <span>Khi tạo mới, hệ thống tự động cấp tài khoản đăng nhập với mật khẩu tạm ngẫu nhiên (hiển thị một lần sau khi lưu) và khởi tạo Kế hoạch học tập mẫu đủ <strong>161 tín chỉ</strong> theo ngành.</span>
                </div>
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label small fw-bold mb-1">MSSV</label>
                        <input type="text" name="ma_sv" id="svMa" class="ctu-input w-100 num text-uppercase" placeholder="VD: B2609999" required>
                    </div>
                    <div class="col-md-8">
                        <label class="form-label small fw-bold mb-1">Họ và tên</label>
                        <input type="text" name="ho_ten" id="svTen" class="ctu-input w-100" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold mb-1">Ngày sinh</label>
                        <input type="date" name="ngay_sinh" id="svNS" class="ctu-input w-100 num" value="2008-05-15" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold mb-1">Giới tính</label>
                        <select name="gioi_tinh" id="svGT" class="ctu-select w-100">
                            <option value="Nam">Nam</option>
                            <option value="Nữ">Nữ</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold mb-1">Trạng thái học vụ</label>
                        <select name="trang_thai_hoc" id="svTTInp" class="ctu-select w-100">
                            <option value="Dang_hoc">Đang học</option>
                            <option value="Canh_bao">Cảnh báo học vụ</option>
                            <option value="Bao_luu">Bảo lưu</option>
                            <option value="Tot_nghiep">Tốt nghiệp</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold mb-1">Khóa</label>
                        <select name="ma_khoa" id="svKhoaInp" class="ctu-select w-100 num"
                                onchange="filterStudentClassOptions('svKhoaInp', 'svNganhInp', 'svLopInp', false)" required>
                            <?php foreach ($khoaList as $k): ?>
                                <option value="<?= e($k['Ma_khoa']) ?>"><?= e($k['Ma_khoa']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-9">
                        <label class="form-label small fw-bold mb-1">Ngành đào tạo</label>
                        <select name="ma_nganh" id="svNganhInp" class="ctu-select w-100"
                                onchange="filterStudentClassOptions('svKhoaInp', 'svNganhInp', 'svLopInp', false)" required>
                            <?php foreach ($nganhList as $ng): ?>
                                <option value="<?= e($ng['Ma_nganh']) ?>"><?= e($ng['Ten_nganh']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-bold mb-1">Lớp chuyên ngành</label>
                        <select name="ma_lop_cn" id="svLopInp" class="ctu-select w-100" required>
                            <?php foreach ($lopCNAll as $lc): ?>
                                <option value="<?= e($lc['Ma_lop_CN']) ?>"
                                        data-khoa="<?= e($lc['Ma_khoa']) ?>"
                                        data-nganh="<?= e($lc['Ma_nganh']) ?>">
                                    <?= e($lc['Ma_lop_CN'] . ' — ' . $lc['Ten_nganh'] . ' · ' . $lc['Ma_khoa']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold mb-1">Email sinh viên</label>
                        <input type="email" name="email" id="svEmail" class="ctu-input w-100" placeholder="tenb2609999@student.ctu.edu.vn" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold mb-1">Số điện thoại</label>
                        <input type="text" name="sdt" id="svSDT" class="ctu-input w-100 num" placeholder="09xxxxxxxx">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
                <button type="submit" class="ctu-btn ctu-btn--primary">Lưu sinh viên</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL THÊM / SỬA CÁN BỘ & PHÂN QUYỀN -->
<div class="modal fade ctu-modal" id="modalCB" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <form method="POST" action="nguoi_dung.php?tab=can_bo" class="modal-content">
            <input type="hidden" name="action" value="save_can_bo">
            <input type="hidden" name="is_edit" id="cbIsEdit" value="0">
            <input type="hidden" name="return_url" value="<?= e($currentUrl) ?>">
            <div class="modal-header">
                <h5 class="modal-title" id="cbModalTitle">Thêm cán bộ &amp; phân quyền</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-md-3">
                        <label class="form-label small fw-bold mb-1">MSCB</label>
                        <input type="text" name="ma_cb" id="cbMa" class="ctu-input w-100 num text-uppercase" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold mb-1">Học hàm / Học vị</label>
                        <input type="text" name="hoc_ham_hoc_vi" id="cbHH" list="dlHocHamHocVi" class="ctu-input w-100" placeholder="Chọn hoặc nhập...">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold mb-1">Họ và tên</label>
                        <input type="text" name="ho_ten" id="cbTen" class="ctu-input w-100" required>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label small fw-bold mb-1">Đơn vị công tác</label>
                        <select name="ma_dv" id="cbDVInp" class="ctu-select w-100" required>
                            <?php foreach ($donViList as $dv): ?>
                                <option value="<?= e($dv['Ma_DV']) ?>"><?= e($dv['Ten_DV']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold mb-1">Chức vụ</label>
                        <input type="text" name="chuc_vu" id="cbCV" list="dlChucVu" class="ctu-input w-100" placeholder="Chọn hoặc nhập...">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold mb-1">Giới tính</label>
                        <select name="gioi_tinh" id="cbGT" class="ctu-select w-100">
                            <option value="Nam">Nam</option>
                            <option value="Nữ">Nữ</option>
                        </select>
                    </div>
                    <div class="col-md-7">
                        <label class="form-label small fw-bold mb-1">Email</label>
                        <input type="email" name="email" id="cbEmail" class="ctu-input w-100" required>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label small fw-bold mb-1">Số điện thoại</label>
                        <input type="text" name="sdt" id="cbSDT" class="ctu-input w-100 num">
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-bold mb-2 d-block">Phân quyền vai trò</label>
                        <div class="d-flex flex-wrap gap-4">
                            <label class="form-check-label d-inline-flex align-items-center gap-2">
                                <input type="checkbox" class="form-check-input m-0" name="roles[]" id="rGV" value="GIANG_VIEN"> Giảng viên
                            </label>
                            <label class="form-check-label d-inline-flex align-items-center gap-2">
                                <input type="checkbox" class="form-check-input m-0" name="roles[]" id="rCV" value="CO_VAN_HOC_TAP"> Cố vấn học tập
                            </label>
                            <label class="form-check-label d-inline-flex align-items-center gap-2">
                                <input type="checkbox" class="form-check-input m-0" name="roles[]" id="rQT" value="QUAN_TRI_DAO_TAO"> Quản trị Đào tạo
                            </label>
                        </div>
                        <div id="cbAdvisingGuardHint" class="small text-warning-emphasis mt-2" style="display: none;"></div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
                <button type="submit" class="ctu-btn ctu-btn--primary">Lưu cán bộ &amp; quyền</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL THÊM LỚP CHUYÊN NGÀNH MỚI -->
<div class="modal fade ctu-modal" id="modalCreateLop" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="nguoi_dung.php?tab=lop_cn" class="modal-content">
            <input type="hidden" name="action" value="create_lop_cn">
            <input type="hidden" name="return_url" value="<?= e($currentUrl) ?>">
            <div class="modal-header">
                <h5 class="modal-title">Thêm lớp chuyên ngành mới</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-md-5">
                        <label for="nlMa" class="form-label small fw-bold mb-1">Mã lớp</label>
                        <input type="text" name="ma_lop_cn" id="nlMa" class="ctu-input w-100 num text-uppercase"
                               pattern="[A-Za-z]{2}[0-9]{2}[A-Za-z0-9]{2,8}" placeholder="VD: DI26V7A2" required>
                    </div>
                    <div class="col-md-7">
                        <label for="nlKhoa" class="form-label small fw-bold mb-1">Khóa học</label>
                        <select name="ma_khoa" id="nlKhoa" class="ctu-select w-100 num" required>
                            <?php foreach ($khoaList as $k): ?>
                                <option value="<?= e($k['Ma_khoa']) ?>"><?= e($k['Ma_khoa'] . ' — Tuyển sinh ' . $k['Nam_tuyen_sinh']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12">
                        <label for="nlTen" class="form-label small fw-bold mb-1">Tên lớp chuyên ngành</label>
                        <input type="text" name="ten_lop_cn" id="nlTen" class="ctu-input w-100"
                               minlength="4" placeholder="VD: Công nghệ thông tin K52 - Lớp A2" required>
                    </div>
                    <div class="col-12">
                        <label for="nlNganh" class="form-label small fw-bold mb-1">Ngành đào tạo</label>
                        <select name="ma_nganh" id="nlNganh" class="ctu-select w-100" onchange="populateAdvisorSelect('nlCV', NGANH_DV_MAP[this.value] || '', '')" required>
                            <?php foreach ($nganhList as $ng): ?>
                                <option value="<?= e($ng['Ma_nganh']) ?>"><?= e($ng['Ma_nganh'] . ' — ' . $ng['Ten_nganh']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12">
                        <label for="nlCV" class="form-label small fw-bold mb-1">Cố vấn học tập phụ trách</label>
                        <select name="ma_cb_co_van" id="nlCV" class="ctu-select w-100" required></select>
                        <div class="small text-secondary mt-1">
                            Hệ thống sẽ tự động cấp quyền Cố vấn học tập cho giảng viên được chọn nếu chưa có.
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
                <button type="submit" class="ctu-btn ctu-btn--primary">Tạo lớp chuyên ngành</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL ĐỔI / CHUYỂN GIAO CỐ VẤN HỌC TẬP -->
<div class="modal fade ctu-modal" id="modalTransferAdvisor" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="nguoi_dung.php?tab=lop_cn" class="modal-content">
            <input type="hidden" name="action" value="transfer_advisor">
            <input type="hidden" name="ma_lop_cn" id="taLopMa" value="">
            <input type="hidden" name="return_url" value="<?= e($currentUrl) ?>">
            <div class="modal-header">
                <h5 class="modal-title">Chuyển giao Cố vấn học tập</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <table class="ctu-info-table mb-3">
                    <tbody>
                        <tr>
                            <th>Lớp chuyên ngành</th>
                            <td id="taLopInfo" class="fw-bold"></td>
                        </tr>
                        <tr>
                            <th>Ngành / Khóa</th>
                            <td id="taNganhInfo"></td>
                        </tr>
                        <tr>
                            <th>Cố vấn hiện tại</th>
                            <td id="taCurAdvisor" class="fw-semibold"></td>
                        </tr>
                    </tbody>
                </table>
                <div class="mb-2">
                    <label for="taNewAdvisor" class="form-label small fw-bold mb-1">Chọn Cố vấn học tập mới</label>
                    <select name="ma_cb_co_van" id="taNewAdvisor" class="ctu-select w-100" required></select>
                </div>
                <div class="small text-secondary">
                    Khi lưu chuyển giao, hệ thống tự động cấp quyền <strong>Cố vấn học tập</strong> cho giảng viên mới (nếu chưa có) và chỉ thu hồi quyền ở giảng viên cũ khi không còn phụ trách lớp chuyên ngành nào khác.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Hủy</button>
                <button type="submit" class="ctu-btn ctu-btn--primary">Xác nhận chuyển giao</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL XEM DANH SÁCH SINH VIÊN CỦA LỚP CHUYÊN NGÀNH -->
<div class="modal fade ctu-modal" id="modalClassStudents" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="csModalTitle">Danh sách sinh viên lớp</h5>
                    <div class="small text-secondary" id="csModalSub"></div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div id="csBodyWrap" class="text-center py-4 text-secondary">Đang tải danh sách sinh viên...</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
            </div>
        </div>
    </div>
</div>

<script>
const ALL_LECTURERS = <?= json_encode($lecturersForJS, JSON_UNESCAPED_UNICODE) ?>;
const NGANH_DV_MAP  = <?= json_encode($nganhDVMap, JSON_UNESCAPED_UNICODE) ?>;

function escHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function openResetPwdModal(username, fullName, roleText) {
    document.getElementById('rpUsername').value = username;
    document.getElementById('rpTargetLabel').textContent = username + ' — ' + fullName + ' (' + roleText + ')';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalResetPwd')).show();
}

function filterStudentClassOptions(khoaSelId, nganhSelId, lopSelId, keepAllOption) {
    const kEl = document.getElementById(khoaSelId);
    const nEl = document.getElementById(nganhSelId);
    const lEl = document.getElementById(lopSelId);
    if (!kEl || !nEl || !lEl) return;

    const kVal = kEl.value;
    const nVal = nEl.value;
    let firstVisibleVal = null;

    Array.from(lEl.options).forEach(function (opt) {
        if (keepAllOption && opt.value === 'ALL') {
            opt.hidden = false;
            opt.disabled = false;
            return;
        }
        const okK = !kVal || kVal === 'ALL' || opt.dataset.khoa === kVal;
        const okN = !nVal || nVal === 'ALL' || opt.dataset.nganh === nVal;
        const vis = okK && okN;
        opt.hidden = !vis;
        opt.disabled = !vis;
        if (vis && firstVisibleVal === null) {
            firstVisibleVal = opt.value;
        }
    });

    const curOpt = lEl.selectedOptions[0];
    if (!curOpt || curOpt.hidden || curOpt.disabled) {
        if (keepAllOption) {
            lEl.value = 'ALL';
        } else if (firstVisibleVal !== null) {
            lEl.value = firstVisibleVal;
        } else {
            lEl.value = '';
        }
    }
}

document.addEventListener('DOMContentLoaded', function () {
    filterStudentClassOptions('svKhoa', 'svNganh', 'svLop', true);
});

function openSvModal(sv) {
    document.getElementById('svModalTitle').textContent = sv ? 'Sửa hồ sơ sinh viên ' + sv.Ma_SV : 'Thêm sinh viên mới';
    document.getElementById('svAction').value = sv ? 'update_student' : 'create_student';
    document.getElementById('svCreateNotice').style.display = sv ? 'none' : 'flex';
    document.getElementById('svMa').value = sv ? sv.Ma_SV : '';
    document.getElementById('svMa').readOnly = !!sv;
    document.getElementById('svTen').value = sv ? sv.Ho_ten : '';
    document.getElementById('svNS').value = sv ? sv.Ngay_sinh : '2008-05-15';
    document.getElementById('svGT').value = sv ? sv.Gioi_tinh : 'Nam';
    document.getElementById('svTTInp').value = sv ? sv.Trang_thai_hoc : 'Dang_hoc';

    const kInp = document.getElementById('svKhoaInp');
    const nInp = document.getElementById('svNganhInp');
    const lInp = document.getElementById('svLopInp');
    if (sv && sv.Ma_khoa) kInp.value = sv.Ma_khoa;
    if (sv && sv.Ma_nganh) nInp.value = sv.Ma_nganh;
    filterStudentClassOptions('svKhoaInp', 'svNganhInp', 'svLopInp', false);
    if (sv && sv.Ma_lop_CN) lInp.value = sv.Ma_lop_CN;

    document.getElementById('svEmail').value = sv ? sv.Email : '';
    document.getElementById('svSDT').value = sv ? (sv.SDT || '') : '';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalSV')).show();
}

function openCbModal(cb) {
    document.getElementById('cbModalTitle').textContent = cb ? 'Sửa hồ sơ & phân quyền: ' + cb.ma_cb : 'Thêm cán bộ mới';
    document.getElementById('cbIsEdit').value = cb ? '1' : '0';
    document.getElementById('cbMa').value = cb ? cb.ma_cb : '';
    document.getElementById('cbMa').readOnly = !!cb;
    document.getElementById('cbHH').value = cb ? cb.hoc_ham_hoc_vi : 'ThS.';
    document.getElementById('cbTen').value = cb ? cb.ho_ten : '';
    document.getElementById('cbCV').value = cb ? cb.chuc_vu : 'Giảng viên';
    document.getElementById('cbGT').value = cb ? cb.gioi_tinh : 'Nam';
    document.getElementById('cbEmail').value = cb ? cb.email : '';
    document.getElementById('cbSDT').value = cb ? cb.sdt : '';
    if (cb && cb.ma_dv) document.getElementById('cbDVInp').value = cb.ma_dv;
    const roles = cb ? cb.roles : ['GIANG_VIEN'];
    document.getElementById('rGV').checked = roles.includes('GIANG_VIEN');
    document.getElementById('rCV').checked = roles.includes('CO_VAN_HOC_TAP');
    document.getElementById('rQT').checked = roles.includes('QUAN_TRI_DAO_TAO');

    const hintEl = document.getElementById('cbAdvisingGuardHint');
    if (cb && cb.advising_classes && cb.advising_classes.length > 0) {
        hintEl.innerHTML = 'Đang phụ trách <strong>' + cb.advising_classes.length + ' lớp</strong> (' + escHtml(cb.advising_classes.join(', ')) + '). Cần chuyển giao lớp ở tab <strong>Lớp chuyên ngành &amp; Cố vấn</strong> trước khi bỏ vai trò Cố vấn học tập.';
        hintEl.style.display = 'block';
    } else {
        hintEl.style.display = 'none';
        hintEl.textContent = '';
    }

    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalCB')).show();
}

function populateAdvisorSelect(selectId, preferMaDV, currentMaCB) {
    const sel = document.getElementById(selectId);
    if (!sel) return;
    const sameDept = ALL_LECTURERS.filter(l => l.ma_dv === preferMaDV).sort((a, b) => a.so_lop - b.so_lop || a.ho_ten.localeCompare(b.ho_ten, 'vi'));
    const otherDept = ALL_LECTURERS.filter(l => l.ma_dv !== preferMaDV).sort((a, b) => a.so_lop - b.so_lop || a.ten_dv.localeCompare(b.ten_dv, 'vi'));

    const buildOpt = function (l) {
        const name = (l.hhhv ? l.hhhv + ' ' : '') + l.ho_ten;
        const isCur = currentMaCB && l.ma_cb === currentMaCB;
        const isFull = l.so_lop >= 3 && !isCur;
        const label = name + ' — ' + l.so_lop + '/3 lớp · ' + l.ten_dv;
        return '<option value="' + escHtml(l.ma_cb) + '"'
            + (isCur ? ' selected' : '')
            + (isFull ? ' disabled' : '')
            + '>'
            + escHtml(label)
            + '</option>';
    };

    let html = '<option value="">-- Chọn giảng viên làm cố vấn học tập --</option>';
    if (sameDept.length > 0) {
        html += '<optgroup label="Giảng viên thuộc Khoa quản lý ngành (Ưu tiên)">' + sameDept.map(buildOpt).join('') + '</optgroup>';
    }
    if (otherDept.length > 0) {
        html += '<optgroup label="Giảng viên đơn vị khác">' + otherDept.map(buildOpt).join('') + '</optgroup>';
    }
    sel.innerHTML = html;
}

function openCreateLopModal() {
    document.getElementById('nlMa').value = '';
    document.getElementById('nlTen').value = '';
    const ngSel = document.getElementById('nlNganh');
    populateAdvisorSelect('nlCV', NGANH_DV_MAP[ngSel.value] || '', '');
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalCreateLop')).show();
}

function openTransferAdvisorModal(info) {
    document.getElementById('taLopMa').value = info.ma_lop_cn;
    document.getElementById('taLopInfo').textContent = info.ma_lop_cn + ' — ' + info.ten_lop_cn;
    document.getElementById('taNganhInfo').textContent = info.ten_nganh + ' (' + info.ma_khoa + ')';
    document.getElementById('taCurAdvisor').textContent = info.ten_cv_cur;
    populateAdvisorSelect('taNewAdvisor', info.ma_dv, info.ma_cb_cur);
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalTransferAdvisor')).show();
}

async function openClassStudentsModal(maLop) {
    const titleEl = document.getElementById('csModalTitle');
    const subEl   = document.getElementById('csModalSub');
    const bodyEl  = document.getElementById('csBodyWrap');

    titleEl.textContent = 'Danh sách sinh viên lớp ' + maLop;
    subEl.textContent = '';
    bodyEl.innerHTML = '<div class="text-center py-4 text-secondary">Đang tải dữ liệu...</div>';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalClassStudents')).show();

    const ttMap = {
        Dang_hoc:   ['Đang học',    'ctu-tag--success'],
        Canh_bao:   ['Cảnh báo HV', 'ctu-tag--warning'],
        Bao_luu:    ['Bảo lưu',     'ctu-tag--neutral'],
        Tot_nghiep: ['Tốt nghiệp',  'ctu-tag--info'],
    };

    try {
        const resp = await fetch('nguoi_dung.php?ajax=lop_students&ma_lop=' + encodeURIComponent(maLop), {
            headers: { 'Accept': 'application/json' },
        });
        const data = await resp.json();
        if (!data.ok) {
            bodyEl.innerHTML = '<div class="ctu-alert ctu-alert--danger"><span>' + escHtml(data.message || 'Không tải được dữ liệu.') + '</span></div>';
            return;
        }
        const lop = data.lop;
        const cvTxt = lop.Ten_CV ? ((lop.Hoc_ham_hoc_vi ? lop.Hoc_ham_hoc_vi + ' ' : '') + lop.Ten_CV) : 'Chưa phân công';
        titleEl.textContent = 'Danh sách sinh viên lớp ' + lop.Ma_lop_CN + ' (' + data.students.length + ' SV)';
        subEl.textContent = lop.Ten_lop_CN + ' · ' + lop.Ten_nganh + ' (' + lop.Ma_khoa + ') · CVHT: ' + cvTxt;

        if (!data.students || data.students.length === 0) {
            bodyEl.innerHTML = '<div class="text-center py-4 text-secondary">Lớp chuyên ngành này hiện chưa có sinh viên nào.</div>';
            return;
        }

        let rowsHtml = '';
        data.students.forEach(function (sv, idx) {
            const tm = ttMap[sv.Trang_thai_hoc] || [sv.Trang_thai_hoc, 'ctu-tag--neutral'];
            rowsHtml += '<tr>'
                + '<td class="text-center num text-secondary">' + (idx + 1) + '</td>'
                + '<td class="code">' + escHtml(sv.Ma_SV) + '</td>'
                + '<td class="fw-semibold">' + escHtml(sv.Ho_ten) + '</td>'
                + '<td>' + escHtml(sv.Email || '') + '</td>'
                + '<td class="text-center num">' + escHtml(sv.SDT || '—') + '</td>'
                + '<td class="text-center"><span class="ctu-tag ' + tm[1] + '">' + escHtml(tm[0]) + '</span></td>'
                + '</tr>';
        });

        bodyEl.innerHTML = '<div class="ctu-table-wrap"><table class="ctu-table">'
            + '<thead><tr>'
            + '<th class="text-center" style="width: 48px;">STT</th>'
            + '<th style="width: 105px;">MSSV</th>'
            + '<th>Họ và tên</th>'
            + '<th>Email</th>'
            + '<th class="text-center" style="width: 120px;">Số điện thoại</th>'
            + '<th class="text-center" style="width: 125px;">Trạng thái học vụ</th>'
            + '</tr></thead><tbody>' + rowsHtml + '</tbody></table></div>';
    } catch (err) {
        bodyEl.innerHTML = '<div class="ctu-alert ctu-alert--danger"><span>Lỗi kết nối khi tải danh sách sinh viên.</span></div>';
    }
}

let shCurrentPreferredRoom = '';

function openShcvhtModal(info) {
    document.getElementById('shMaLop').value = info.ma_lop_cn;
    document.getElementById('shMaNH').value  = info.ma_nam_hoc;
    document.getElementById('shMaHK').value  = info.ma_hk;
    document.getElementById('shModalTitle').textContent = 'Lịch SHCVHT lớp ' + info.ma_lop_cn + ' — ' + info.ma_hk + ' · ' + info.ma_nam_hoc;
    document.getElementById('shLopSub').textContent = info.ten_lop_cn + ' · CVHT: ' + info.cv_name;
    document.getElementById('shThu').value   = String(info.thu || 2);
    document.getElementById('shTiet').value  = String(info.tiet || 9);
    document.getElementById('shTuan').value  = info.tuan || (info.ma_hk === 'HK2' ? '3,8,12' : '3,7,11');
    document.getElementById('shGhiChu').value = info.ghi_chu || '';
    shCurrentPreferredRoom = info.ma_phong || '';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalShcvht')).show();
    refreshShcvhtRooms();
}

async function refreshShcvhtRooms() {
    const maLop = document.getElementById('shMaLop').value;
    const maNH  = document.getElementById('shMaNH').value;
    const maHK  = document.getElementById('shMaHK').value;
    const thu   = document.getElementById('shThu').value;
    const tiet  = document.getElementById('shTiet').value;
    const tuan  = document.getElementById('shTuan').value.trim();
    const sel   = document.getElementById('shPhong');
    const warnEl = document.getElementById('shConflictBox');

    const prevSelected = sel.value || shCurrentPreferredRoom;
    sel.innerHTML = '<option value="">Đang kiểm tra phòng trống...</option>';
    warnEl.innerHTML = '';

    try {
        const url = 'nguoi_dung.php?ajax=check_shcvht_rooms&ma_lop=' + encodeURIComponent(maLop)
            + '&ma_nam_hoc=' + encodeURIComponent(maNH)
            + '&ma_hk=' + encodeURIComponent(maHK)
            + '&thu=' + encodeURIComponent(thu)
            + '&tiet=' + encodeURIComponent(tiet)
            + '&tuan=' + encodeURIComponent(tuan);
        const resp = await fetch(url, { headers: { 'Accept': 'application/json' } });
        const data = await resp.json();
        if (!data.ok) {
            sel.innerHTML = '<option value="">Lỗi kiểm tra phòng</option>';
            return;
        }
        let warns = [];
        if (data.advisor_conflict) {
            warns.push('<div class="ctu-alert ctu-alert--danger py-2 mb-2"><span><strong>Trùng lịch Cố vấn:</strong> ' + escHtml(data.advisor_conflict) + '</span></div>');
        }
        if (data.student_conflict) {
            warns.push('<div class="ctu-alert ctu-alert--warning py-2 mb-2"><span><strong>Lưu ý lịch sinh viên:</strong> ' + escHtml(data.student_conflict) + '</span></div>');
        }
        warnEl.innerHTML = warns.join('');

        let opts = '<option value="">-- Chọn phòng học lý thuyết --</option>';
        let firstAvail = '';
        let prevStillOk = false;
        for (const r of data.rooms) {
            const dis = r.busy ? ' disabled' : '';
            const txt = r.busy ? (r.ma_phong + ' — Bận: ' + (r.reason || 'Đã xếp lịch')) : r.label;
            opts += '<option value="' + escHtml(r.ma_phong) + '"' + dis + '>' + escHtml(txt) + '</option>';
            if (!r.busy && firstAvail === '') firstAvail = r.ma_phong;
            if (!r.busy && r.ma_phong === prevSelected) prevStillOk = true;
        }
        sel.innerHTML = opts;
        if (prevStillOk) {
            sel.value = prevSelected;
        } else if (firstAvail !== '') {
            sel.value = firstAvail;
        }
        document.getElementById('shSaveBtn').disabled = !!data.advisor_conflict;
    } catch (e) {
        sel.innerHTML = '<option value="">Không tải được danh sách phòng</option>';
    }
}
</script>

<!-- MODAL XẾP / ĐIỀU CHỈNH LỊCH SHCVHT CHO LỚP CHUYÊN NGÀNH -->
<div class="modal fade ctu-modal" id="modalShcvht" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <form method="POST" action="nguoi_dung.php?tab=lop_cn&sh_term=<?= urlencode($fShTerm) ?>" class="modal-content">
            <input type="hidden" name="action" value="save_lich_shcvht">
            <input type="hidden" name="ma_lop_cn" id="shMaLop" value="">
            <input type="hidden" name="ma_nam_hoc" id="shMaNH" value="">
            <input type="hidden" name="ma_hk" id="shMaHK" value="">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="shModalTitle">Lịch SHCVHT</h5>
                    <div class="small text-secondary" id="shLopSub"></div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div id="shConflictBox"></div>
                <div class="row g-3">
                    <div class="col-md-4">
                        <label for="shThu" class="form-label small fw-bold mb-1">Thứ sinh hoạt</label>
                        <select name="thu" id="shThu" class="ctu-select w-100" onchange="refreshShcvhtRooms()" required>
                            <option value="2">Thứ 2</option>
                            <option value="3">Thứ 3</option>
                            <option value="4">Thứ 4</option>
                            <option value="5">Thứ 5</option>
                            <option value="6">Thứ 6</option>
                            <option value="7">Thứ 7</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label for="shTiet" class="form-label small fw-bold mb-1">Tiết sinh hoạt</label>
                        <select name="tiet_bat_dau" id="shTiet" class="ctu-select w-100 num" onchange="refreshShcvhtRooms()" required>
                            <option value="9">Tiết 9 · 16:10–17:00</option>
                            <option value="10">Tiết 10 · 17:00–17:50</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label for="shTuan" class="form-label small fw-bold mb-1">Các tuần sinh hoạt</label>
                        <input type="text" name="tuan_sinh_hoat" id="shTuan" class="ctu-input w-100 num"
                               placeholder="3,7,11" oninput="refreshShcvhtRooms()" required>
                    </div>
                    <div class="col-12">
                        <label for="shPhong" class="form-label small fw-bold mb-1">Phòng học lý thuyết</label>
                        <select name="ma_phong" id="shPhong" class="ctu-select w-100" required>
                            <option value="">Đang tải phòng trống...</option>
                        </select>
                    </div>
                    <div class="col-12">
                        <label for="shGhiChu" class="form-label small fw-bold mb-1">Nội dung / Ghi chú</label>
                        <input type="text" name="ghi_chu" id="shGhiChu" class="ctu-input w-100"
                               placeholder="Sinh hoạt cố vấn học tập định kỳ">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
                <button type="submit" class="ctu-btn ctu-btn--primary" id="shSaveBtn">Lưu lịch SHCVHT</button>
            </div>
        </form>
    </div>
</div>

<?php renderLayoutFooter(); ?>
