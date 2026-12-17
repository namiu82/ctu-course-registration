<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';

$user = requireRole(['QUAN_TRI_DAO_TAO']);

$regSem    = getActiveRegistrationSemester($pdo);
$defaultNH = $regSem['Ma_nam_hoc'] ?? 'NH2627';
$defaultHK = $regSem['Ma_HK'] ?? 'HK2';

$activeTab = (string)($_GET['tab'] ?? 'dot');
if (!in_array($activeTab, ['dot', 'hoc_ky', 'quy_dinh'], true)) {
    $activeTab = 'dot';
}

$qdTerm = (string)($_GET['term'] ?? ($defaultNH . '|' . $defaultHK));
[$qdNH, $qdHK] = array_pad(explode('|', $qdTerm), 2, '');
if ($qdNH === '' || $qdHK === '') {
    $qdNH = $defaultNH;
    $qdHK = $defaultHK;
    $qdTerm = $qdNH . '|' . $qdHK;
}

// Danh sách Khóa học thực tế trong CSDL để dựng checkbox & kiểm tra phía máy chủ
$khoaHocList = $pdo->query("SELECT Ma_khoa, Nam_tuyen_sinh FROM KHOA_HOC ORDER BY Nam_tuyen_sinh ASC")->fetchAll();
$validKhoaCodes = array_column($khoaHocList, 'Ma_khoa');
$k49DownCodes = array_values(array_filter($validKhoaCodes, function (string $code): bool {
    return preg_match('/^K(\d+)$/', $code, $m) && (int)$m[1] <= 49;
}));

$nhomKhoaCatalog = [
    1 => 'Nhóm 1: Trường Kinh tế & Khu Hòa An',
    2 => 'Nhóm 2: Trường Bách khoa & Khoa Luật',
    3 => 'Nhóm 3: Trường Nông nghiệp & Khoa KHCT, KHXH&NV',
    4 => 'Nhóm 4: Trường Sư phạm & Viện CNSH&TP',
    5 => 'Nhóm 5: Khoa Ngoại ngữ, KHTN & Môi trường',
    6 => 'Nhóm 6: Trường CNTT&TT & Trường Thủy sản',
];

$loaiLabels = [
    'LAP_KHHT'         => 'Lập / Điều chỉnh KHHT',
    'DANG_KY_HOC_PHAN' => 'Đăng ký học phần',
    'RUT_HOC_PHAN'     => 'Rút học phần',
    'NHAP_DIEM'        => 'Nhập điểm học phần',
];

$hkTenMap = [
    'HK1' => 'Học kỳ 1',
    'HK2' => 'Học kỳ 2',
    'HK3' => 'Học kỳ 3',
];

// ============================================================================
// XỬ LÝ POST ACTIONS
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_dot') {
        $maDot   = (int)($_POST['ma_dot'] ?? 0);
        $tenDot  = trim(preg_replace('/\s+/u', ' ', (string)($_POST['ten_dot'] ?? '')) ?? '');
        $loaiDot = (string)($_POST['loai_dot'] ?? 'DANG_KY_HOC_PHAN');
        [$maNH, $maHK] = array_pad(explode('|', (string)($_POST['term'] ?? '')), 2, '');

        $nhomKhoaRaw = trim((string)($_POST['nhom_khoa'] ?? ''));
        $nhomKhoa    = ($nhomKhoaRaw === '') ? null : (int)$nhomKhoaRaw;

        $tgBD = str_replace('T', ' ', trim((string)($_POST['thoi_gian_bat_dau'] ?? '')));
        $tgKT = str_replace('T', ' ', trim((string)($_POST['thoi_gian_ket_thuc'] ?? '')));
        if (strlen($tgBD) === 16) $tgBD .= ':00';
        if (strlen($tgKT) === 16) $tgKT .= ':59';

        $trangThai = ((string)($_POST['trang_thai'] ?? 'Mo') === 'Dong') ? 'Dong' : 'Mo';
        $ghiChu    = trim((string)($_POST['ghi_chu'] ?? ''));

        // Xây dựng & kiểm tra nghiêm ngặt trường Khoa_ap_dung từ các ô chọn hợp lệ (chặn chuỗi rác)
        $khoaErr = null;
        $khoaAD  = '';
        $isAllChecked = !empty($_POST['khoa_all']);
        $isK49Shortcut = !empty($_POST['khoa_k49_mode']);
        $rawList = is_array($_POST['khoa_list'] ?? null) ? $_POST['khoa_list'] : [];

        if ($isAllChecked) {
            $khoaAD = 'ALL';
        } elseif (!empty($rawList)) {
            $cleanCodes = [];
            foreach ($rawList as $rk) {
                $ck = strtoupper(trim((string)$rk));
                if (!in_array($ck, $validKhoaCodes, true)) {
                    $khoaErr = "Mã khóa [{$ck}] không tồn tại trong danh mục khóa học của trường.";
                    break;
                }
                $cleanCodes[] = $ck;
            }
            if ($khoaErr === null) {
                $cleanCodes = array_values(array_unique($cleanCodes));
                sort($cleanCodes);
                $allSorted = $validKhoaCodes;
                sort($allSorted);
                $k49Sorted = $k49DownCodes;
                sort($k49Sorted);

                if ($cleanCodes === $allSorted) {
                    $khoaAD = 'ALL';
                } elseif ($isK49Shortcut && $cleanCodes === $k49Sorted && !empty($k49Sorted)) {
                    $khoaAD = 'K49_TRO_VE_TRUOC';
                } else {
                    $khoaAD = implode(',', $cleanCodes);
                }
            }
        } else {
            $khoaErr = 'Vui lòng chọn ít nhất một khóa học áp dụng (hoặc chọn Tất cả các khóa).';
        }

        $tsBD = strtotime($tgBD);
        $tsKT = strtotime($tgKT);

        if ($tenDot === '' || mb_strlen($tenDot, 'UTF-8') < 5 || $maNH === '' || $maHK === '') {
            setFlash('danger', 'Vui lòng nhập tên đợt học vụ đầy đủ (tối thiểu 5 ký tự) và chọn học kỳ áp dụng.');
        } elseif (!isset($loaiLabels[$loaiDot])) {
            setFlash('danger', 'Loại đợt học vụ không hợp lệ.');
        } elseif ($khoaErr !== null) {
            setFlash('danger', $khoaErr);
        } elseif ($nhomKhoa !== null && ($nhomKhoa < 1 || $nhomKhoa > 6)) {
            setFlash('danger', 'Nhóm khoa áp dụng phải nằm trong khoảng từ Nhóm 1 đến Nhóm 6.');
        } elseif ($tsBD === false || $tsKT === false || $tsKT <= $tsBD) {
            setFlash('danger', 'Thời gian kết thúc phải lớn hơn thời gian bắt đầu.');
        } else {
            try {
                if ($maDot > 0) {
                    $st = $pdo->prepare("
                        UPDATE DOT_HOC_VU
                        SET Ten_dot = :ten, Loai_dot = :loai, Ma_nam_hoc = :nh, Ma_HK = :hk,
                            Khoa_ap_dung = :khoa, Nhom_khoa = :nhom,
                            Thoi_gian_bat_dau = :bd, Thoi_gian_ket_thuc = :kt,
                            Trang_thai = :tt, Ghi_chu = :gc
                        WHERE Ma_dot = :id
                    ");
                    $st->execute([
                        'ten' => $tenDot, 'loai' => $loaiDot, 'nh' => $maNH, 'hk' => $maHK,
                        'khoa' => $khoaAD, 'nhom' => $nhomKhoa,
                        'bd' => $tgBD, 'kt' => $tgKT,
                        'tt' => $trangThai, 'gc' => $ghiChu,
                        'id' => $maDot,
                    ]);
                    setFlash('success', "Đã cập nhật đợt học vụ [{$tenDot}].");
                } else {
                    $st = $pdo->prepare("
                        INSERT INTO DOT_HOC_VU
                            (Ten_dot, Loai_dot, Ma_nam_hoc, Ma_HK, Khoa_ap_dung, Nhom_khoa, Thoi_gian_bat_dau, Thoi_gian_ket_thuc, Trang_thai, Ghi_chu)
                        VALUES
                            (:ten, :loai, :nh, :hk, :khoa, :nhom, :bd, :kt, :tt, :gc)
                    ");
                    $st->execute([
                        'ten' => $tenDot, 'loai' => $loaiDot, 'nh' => $maNH, 'hk' => $maHK,
                        'khoa' => $khoaAD, 'nhom' => $nhomKhoa,
                        'bd' => $tgBD, 'kt' => $tgKT,
                        'tt' => $trangThai, 'gc' => $ghiChu,
                    ]);
                    setFlash('success', "Đã thêm đợt học vụ mới [{$tenDot}].");
                }
            } catch (Throwable $e) {
                setFlash('danger', 'Lỗi cơ sở dữ liệu khi lưu đợt học vụ: ' . $e->getMessage());
            }
        }
        header('Location: ' . appUrl('quan_tri/dot_hoc_vu.php?tab=dot'));
        exit;
    }

    if ($action === 'toggle_dot') {
        $maDot = (int)($_POST['ma_dot'] ?? 0);
        if ($maDot > 0) {
            $pdo->prepare("UPDATE DOT_HOC_VU SET Trang_thai = IF(Trang_thai = 'Mo', 'Dong', 'Mo') WHERE Ma_dot = :id")
                ->execute(['id' => $maDot]);
            setFlash('success', 'Đã thay đổi trạng thái bật/tắt đợt học vụ.');
        }
        header('Location: ' . appUrl('quan_tri/dot_hoc_vu.php?tab=dot'));
        exit;
    }

    if ($action === 'delete_dot') {
        $maDot = (int)($_POST['ma_dot'] ?? 0);
        if ($maDot > 0) {
            $pdo->prepare("DELETE FROM DOT_HOC_VU WHERE Ma_dot = :id")->execute(['id' => $maDot]);
            setFlash('warning', 'Đã xóa đợt học vụ khỏi hệ thống.');
        }
        header('Location: ' . appUrl('quan_tri/dot_hoc_vu.php?tab=dot'));
        exit;
    }

    // Tách cứng Thêm mới vs Sửa Học kỳ - Năm học (cấm âm thầm ghi đè khi thêm trùng)
    if ($action === 'create_hknh' || $action === 'update_hknh') {
        $isCreate  = ($action === 'create_hknh');
        $namBD     = (int)($_POST['nam_bat_dau'] ?? 0);
        $maHK      = trim((string)($_POST['ma_hk'] ?? ''));
        $ngayBD    = trim((string)($_POST['ngay_bat_dau'] ?? ''));
        $ngayKT    = trim((string)($_POST['ngay_ket_thuc'] ?? ''));
        $trangThai = (string)($_POST['trang_thai'] ?? 'Sap_toi');
        $trangThai = in_array($trangThai, ['Da_ket_thuc', 'Dang_hoc', 'Sap_toi'], true) ? $trangThai : 'Sap_toi';

        if ($isCreate) {
            $maNH  = ($namBD >= 2020 && $namBD <= 2035)
                ? sprintf('NH%02d%02d', $namBD % 100, ($namBD + 1) % 100)
                : '';
            $tenNH = "{$namBD}-" . ($namBD + 1);
        } else {
            $maNH  = trim((string)($_POST['ma_nam_hoc'] ?? ''));
            $tenNH = ($namBD >= 2020) ? ("{$namBD}-" . ($namBD + 1)) : $maNH;
        }

        $tenHK = $hkTenMap[$maHK] ?? $maHK;
        $tsBD  = strtotime($ngayBD);
        $tsKT  = strtotime($ngayKT);

        if ($isCreate && ($namBD < 2020 || $namBD > 2035)) {
            setFlash('danger', 'Năm bắt đầu năm học phải nằm trong khoảng từ 2020 đến 2035.');
        } elseif ($maNH === '' || !isset($hkTenMap[$maHK])) {
            setFlash('danger', 'Thông tin năm học hoặc học kỳ không hợp lệ.');
        } elseif ($tsBD === false || $tsKT === false || $tsKT <= $tsBD) {
            setFlash('danger', 'Ngày kết thúc học kỳ phải lớn hơn ngày bắt đầu.');
        } else {
            try {
                $chkExist = $pdo->prepare("SELECT 1 FROM HOC_KY_NAM_HOC WHERE Ma_nam_hoc = :nh AND Ma_HK = :hk LIMIT 1");
                $chkExist->execute(['nh' => $maNH, 'hk' => $maHK]);
                $exists = (bool)$chkExist->fetchColumn();

                if ($isCreate && $exists) {
                    setFlash('danger', "{$tenHK} — Năm học {$tenNH} ({$maNH}) đã tồn tại trong hệ thống. Vui lòng dùng nút Sửa ở bảng nếu muốn điều chỉnh ngày.");
                } elseif (!$isCreate && !$exists) {
                    setFlash('danger', "Không tìm thấy {$tenHK} — {$maNH} để cập nhật.");
                } elseif ($isCreate) {
                    $pdo->beginTransaction();
                    $pdo->prepare("INSERT IGNORE INTO NAM_HOC (Ma_nam_hoc, Ten_nam_hoc, Nam_bat_dau) VALUES (:nh, :ten, :y)")
                        ->execute(['nh' => $maNH, 'ten' => $tenNH, 'y' => $namBD]);

                    $pdo->prepare("
                        INSERT INTO HOC_KY_NAM_HOC (Ma_nam_hoc, Ma_HK, Ngay_bat_dau, Ngay_ket_thuc, Trang_thai)
                        VALUES (:nh, :hk, :bd, :kt, :tt)
                    ")->execute([
                        'nh' => $maNH, 'hk' => $maHK, 'bd' => $ngayBD, 'kt' => $ngayKT, 'tt' => $trangThai,
                    ]);

                    // Khởi tạo sẵn quy định ĐKHP và cấu hình học phí chuẩn QĐ 3266 cho học kỳ mới
                    $pdo->prepare("
                        INSERT IGNORE INTO QUY_DINH_DANG_KY
                            (Ma_nam_hoc, Ma_HK, Tin_chi_toi_da, Tin_chi_toi_da_canh_bao, Kiem_tra_tien_quyet, Kiem_tra_trung_lich, Hien_thi_hoc_phi, Noi_dong_hoc_phi, Mo_ta_nhom_khoa)
                        VALUES
                            (:nh, :hk, 20, 14, 1, 1, 1, '90 Lý Tự Trọng - TP. Cần Thơ', 'Nhóm 6: Trường Công nghệ Thông tin và Truyền thông.')
                    ")->execute(['nh' => $maNH, 'hk' => $maHK]);

                    $pdo->prepare("
                        INSERT IGNORE INTO CAU_HINH_HOC_PHI (Ma_nam_hoc, Ma_HK, Khoi_nganh, Khoi_kien_thuc, Don_gia_tin_chi, Muc_mien_giam_mac_dinh)
                        VALUES (:nh1, :hk1, 'V', 'DAI_CUONG', 695000, 0), (:nh2, :hk2, 'V', 'CHUYEN_NGANH', 832000, 0)
                    ")->execute(['nh1' => $maNH, 'hk1' => $maHK, 'nh2' => $maNH, 'hk2' => $maHK]);

                    $pdo->commit();
                    setFlash('success', "Đã thêm mới {$tenHK} — Năm học {$tenNH} ({$maNH}).");
                } else {
                    $pdo->prepare("
                        UPDATE HOC_KY_NAM_HOC
                        SET Ngay_bat_dau = :bd, Ngay_ket_thuc = :kt, Trang_thai = :tt
                        WHERE Ma_nam_hoc = :nh AND Ma_HK = :hk
                    ")->execute([
                        'bd' => $ngayBD, 'kt' => $ngayKT, 'tt' => $trangThai, 'nh' => $maNH, 'hk' => $maHK,
                    ]);
                    setFlash('success', "Đã cập nhật mốc thời gian cho {$tenHK} — Năm học {$tenNH}.");
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                setFlash('danger', 'Lỗi cơ sở dữ liệu khi lưu học kỳ – năm học: ' . $e->getMessage());
            }
        }
        header('Location: ' . appUrl('quan_tri/dot_hoc_vu.php?tab=hoc_ky'));
        exit;
    }

    if ($action === 'save_quy_dinh') {
        [$maNH, $maHK] = array_pad(explode('|', (string)($_POST['term'] ?? '')), 2, '');
        $tcMax   = (int)($_POST['tin_chi_toi_da'] ?? 0);
        $tcCB    = (int)($_POST['tin_chi_toi_da_canh_bao'] ?? 0);
        $ktTQ    = isset($_POST['kiem_tra_tien_quyet']) ? 1 : 0;
        $ktTL    = isset($_POST['kiem_tra_trung_lich']) ? 1 : 0;
        $htHP    = isset($_POST['hien_thi_hoc_phi']) ? 1 : 0;
        $noiDong = trim((string)($_POST['noi_dong_hoc_phi'] ?? '90 Lý Tự Trọng - TP. Cần Thơ'));
        $moTa    = trim((string)($_POST['mo_ta_nhom_khoa'] ?? ''));

        if ($maNH === '' || $maHK === '') {
            setFlash('danger', 'Vui lòng chọn học kỳ cần cấu hình quy định.');
        } elseif ($tcMax < 10 || $tcMax > 30) {
            setFlash('danger', 'Số tín chỉ tối đa của sinh viên bình thường phải nằm trong khoảng từ 10 đến 30 tín chỉ.');
        } elseif ($tcCB < 6 || $tcCB > 20) {
            setFlash('danger', 'Số tín chỉ tối đa của sinh viên diện cảnh báo học vụ phải nằm trong khoảng từ 6 đến 20 tín chỉ.');
        } elseif ($tcCB > $tcMax) {
            setFlash('danger', 'Số tín chỉ tối đa diện cảnh báo học vụ không được vượt quá số tín chỉ tối đa của sinh viên bình thường.');
        } elseif ($noiDong === '') {
            setFlash('danger', 'Vui lòng nhập địa điểm đóng học phí.');
        } else {
            try {
                $st = $pdo->prepare("
                    INSERT INTO QUY_DINH_DANG_KY
                        (Ma_nam_hoc, Ma_HK, Tin_chi_toi_da, Tin_chi_toi_da_canh_bao, Kiem_tra_tien_quyet, Kiem_tra_trung_lich, Hien_thi_hoc_phi, Noi_dong_hoc_phi, Mo_ta_nhom_khoa)
                    VALUES
                        (:nh, :hk, :tcmax, :tccb, :tq, :tl, :hp, :noi, :mota)
                    ON DUPLICATE KEY UPDATE
                        Tin_chi_toi_da = VALUES(Tin_chi_toi_da),
                        Tin_chi_toi_da_canh_bao = VALUES(Tin_chi_toi_da_canh_bao),
                        Kiem_tra_tien_quyet = VALUES(Kiem_tra_tien_quyet),
                        Kiem_tra_trung_lich = VALUES(Kiem_tra_trung_lich),
                        Hien_thi_hoc_phi = VALUES(Hien_thi_hoc_phi),
                        Noi_dong_hoc_phi = VALUES(Noi_dong_hoc_phi),
                        Mo_ta_nhom_khoa = VALUES(Mo_ta_nhom_khoa)
                ");
                $st->execute([
                    'nh' => $maNH, 'hk' => $maHK,
                    'tcmax' => $tcMax, 'tccb' => $tcCB,
                    'tq' => $ktTQ, 'tl' => $ktTL, 'hp' => $htHP,
                    'noi' => $noiDong, 'mota' => $moTa,
                ]);
                setFlash('success', 'Đã cập nhật quy định đăng ký học phần thành công.');
            } catch (Throwable $e) {
                setFlash('danger', 'Không thể lưu quy định cho học kỳ này: ' . $e->getMessage());
            }
        }
        header('Location: ' . appUrl('quan_tri/dot_hoc_vu.php?tab=quy_dinh&term=' . urlencode($maNH . '|' . $maHK)));
        exit;
    }
}

// ============================================================================
// TRUY VẤN DỮ LIỆU HIỂN THỊ
// ============================================================================
$allTerms = $pdo->query("
    SELECT hknh.*, nh.Ten_nam_hoc, nh.Nam_bat_dau, hk.Ten_HK, hk.Thu_tu
    FROM HOC_KY_NAM_HOC hknh
    JOIN NAM_HOC nh ON hknh.Ma_nam_hoc = nh.Ma_nam_hoc
    JOIN HOC_KY hk ON hknh.Ma_HK = hk.Ma_HK
    ORDER BY nh.Nam_bat_dau DESC, hk.Thu_tu DESC
")->fetchAll();

$qdTermFullLabel = ($hkTenMap[$qdHK] ?? $qdHK) . ' — Năm học ' . $qdNH;
$termMetaForJS = [];
foreach ($allTerms as $tm) {
    $k = $tm['Ma_nam_hoc'] . '|' . $tm['Ma_HK'];
    $tenNamClean = str_replace('-', '–', (string)$tm['Ten_nam_hoc']);
    $termMetaForJS[$k] = [
        'ten_hk'  => $tm['Ten_HK'],
        'ten_nh'  => $tenNamClean,
        'ma_hk'   => $tm['Ma_HK'],
        'nam_bd'  => (int)$tm['Nam_bat_dau'],
    ];
    if ($k === $qdTerm) {
        $qdTermFullLabel = $tm['Ten_HK'] . ' — Năm học ' . $tenNamClean;
    }
}

$dotRows = $pdo->query("
    SELECT d.*, nh.Ten_nam_hoc, hk.Ten_HK,
           CASE
               WHEN d.Trang_thai = 'Mo' AND NOW() BETWEEN d.Thoi_gian_bat_dau AND d.Thoi_gian_ket_thuc THEN 'OPEN'
               WHEN d.Trang_thai = 'Mo' AND NOW() < d.Thoi_gian_bat_dau THEN 'UPCOMING'
               ELSE 'CLOSED'
           END AS Trang_thai_thuc_te
    FROM DOT_HOC_VU d
    JOIN NAM_HOC nh ON d.Ma_nam_hoc = nh.Ma_nam_hoc
    JOIN HOC_KY hk ON d.Ma_HK = hk.Ma_HK
    ORDER BY d.Thoi_gian_bat_dau DESC, d.Ma_dot DESC
")->fetchAll();

$rules = getRegistrationRules($pdo, $qdNH, $qdHK);

$defaultDotStart = date('Y-m-d') . 'T07:30';
$defaultDotEnd   = date('Y-m-d', strtotime('+14 days')) . 'T23:59';
$currentYear     = (int)date('Y');

renderLayoutHeader($pdo, 'quan_tri', 'Đợt học vụ & Quy định', 'dot_hoc_vu');
?>

<section class="ctu-section">
    <div class="ctu-section-head">
        <h1 class="ctu-section-title">Quản lý lịch học vụ, đợt đăng ký &amp; quy định đào tạo</h1>
        <span class="ctu-section-sub">Trạng thái các đợt học vụ tự động cập nhật theo thời gian thực</span>
    </div>

    <nav class="ctu-tabs">
        <a class="ctu-tab <?= $activeTab === 'dot' ? 'active' : '' ?>" href="dot_hoc_vu.php?tab=dot">
            Đợt học vụ
        </a>
        <a class="ctu-tab <?= $activeTab === 'hoc_ky' ? 'active' : '' ?>" href="dot_hoc_vu.php?tab=hoc_ky">
            Học kỳ – Năm học
        </a>
        <a class="ctu-tab <?= $activeTab === 'quy_dinh' ? 'active' : '' ?>" href="dot_hoc_vu.php?tab=quy_dinh&term=<?= urlencode($qdTerm) ?>">
            Quy định đăng ký học phần
        </a>
    </nav>

    <?php if ($activeTab === 'dot'): ?>
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <span class="text-secondary small">Thiết lập thời gian chính xác tới phút cho từng đợt Lập KHHT, Đăng ký học phần, Rút học phần và Nhập điểm.</span>
            <button type="button" class="ctu-btn ctu-btn--primary" onclick="openDotModal(null)">
                + Thêm đợt học vụ
            </button>
        </div>

        <div class="ctu-table-wrap">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th style="width: 175px;">Loại đợt</th>
                        <th>Tên đợt &amp; Ghi chú</th>
                        <th class="text-center" style="width: 130px;">Học kỳ</th>
                        <th class="text-center" style="width: 150px;">Khóa / Nhóm khoa</th>
                        <th class="text-center" style="width: 138px;">Bắt đầu</th>
                        <th class="text-center" style="width: 138px;">Kết thúc</th>
                        <th class="text-center" style="width: 112px;">Hiệu lực thực</th>
                        <th class="text-center" style="width: 168px;">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($dotRows as $d): ?>
                        <tr>
                            <td class="fw-semibold"><?= e($loaiLabels[$d['Loai_dot']] ?? $d['Loai_dot']) ?></td>
                            <td>
                                <div class="fw-semibold"><?= e($d['Ten_dot']) ?></div>
                                <?php if (!empty($d['Ghi_chu'])): ?>
                                    <div class="small text-secondary"><?= e($d['Ghi_chu']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="text-center num"><?= e($d['Ma_HK'] . ' · ' . $d['Ten_nam_hoc']) ?></td>
                            <td class="text-center num">
                                <?= e(formatKhoaApDung($d['Khoa_ap_dung'])) ?>
                                <div class="small text-secondary">
                                    <?= $d['Nhom_khoa'] !== null ? 'Nhóm ' . (int)$d['Nhom_khoa'] : 'Nhóm 1–6' ?>
                                </div>
                            </td>
                            <td class="text-center num"><?= date('H:i d/m/Y', strtotime($d['Thoi_gian_bat_dau'])) ?></td>
                            <td class="text-center num"><?= date('H:i d/m/Y', strtotime($d['Thoi_gian_ket_thuc'])) ?></td>
                            <td class="text-center">
                                <?php if ($d['Trang_thai'] === 'Dong'): ?>
                                    <span class="ctu-tag ctu-tag--danger">Đã tắt</span>
                                <?php elseif ($d['Trang_thai_thuc_te'] === 'OPEN'): ?>
                                    <span class="ctu-tag ctu-tag--success">Đang mở</span>
                                <?php elseif ($d['Trang_thai_thuc_te'] === 'UPCOMING'): ?>
                                    <span class="ctu-tag ctu-tag--warning">Chưa tới hạn</span>
                                <?php else: ?>
                                    <span class="ctu-tag ctu-tag--neutral">Hết hạn</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center">
                                <div class="d-inline-flex gap-1">
                                    <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm"
                                            onclick='openDotModal(<?= json_encode([
                                                "ma_dot"             => (int)$d["Ma_dot"],
                                                "ten_dot"            => $d["Ten_dot"],
                                                "loai_dot"           => $d["Loai_dot"],
                                                "term"               => $d["Ma_nam_hoc"] . "|" . $d["Ma_HK"],
                                                "khoa_ap_dung"       => $d["Khoa_ap_dung"],
                                                "nhom_khoa"          => $d["Nhom_khoa"] === null ? "" : (string)$d["Nhom_khoa"],
                                                "thoi_gian_bat_dau"  => date("Y-m-d\TH:i", strtotime($d["Thoi_gian_bat_dau"])),
                                                "thoi_gian_ket_thuc" => date("Y-m-d\TH:i", strtotime($d["Thoi_gian_ket_thuc"])),
                                                "trang_thai"         => $d["Trang_thai"],
                                                "ghi_chu"            => $d["Ghi_chu"] ?? "",
                                            ], JSON_UNESCAPED_UNICODE) ?>)'>
                                        Sửa
                                    </button>
                                    <form method="POST" action="dot_hoc_vu.php?tab=dot">
                                        <input type="hidden" name="action" value="toggle_dot">
                                        <input type="hidden" name="ma_dot" value="<?= (int)$d['Ma_dot'] ?>">
                                        <button type="submit" class="ctu-btn ctu-btn--secondary ctu-btn--sm">
                                            <?= $d['Trang_thai'] === 'Mo' ? 'Tắt' : 'Bật' ?>
                                        </button>
                                    </form>
                                    <form method="POST" action="dot_hoc_vu.php?tab=dot" onsubmit="return confirm('Xác nhận xóa đợt học vụ này?');">
                                        <input type="hidden" name="action" value="delete_dot">
                                        <input type="hidden" name="ma_dot" value="<?= (int)$d['Ma_dot'] ?>">
                                        <button type="submit" class="ctu-btn ctu-btn--danger-outline ctu-btn--sm">Xóa</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

    <?php elseif ($activeTab === 'hoc_ky'): ?>
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <span class="text-secondary small">Danh mục mốc ngày bắt đầu và kết thúc của 3 học kỳ chính thức trong năm học theo Quy định QĐ 3266/QĐ-ĐHCT.</span>
            <button type="button" class="ctu-btn ctu-btn--primary" onclick="openHknhModal(null)">
                + Thêm học kỳ
            </button>
        </div>

        <div class="ctu-table-wrap">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th style="width: 110px;">Mã NH</th>
                        <th style="width: 130px;">Năm học</th>
                        <th style="width: 135px;">Học kỳ</th>
                        <th class="text-center" style="width: 140px;">Ngày bắt đầu</th>
                        <th class="text-center" style="width: 140px;">Ngày kết thúc</th>
                        <th class="text-center" style="width: 130px;">Trạng thái</th>
                        <th class="text-center" style="width: 95px;">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($allTerms as $t): ?>
                        <tr class="<?= $t['Trang_thai'] === 'Dang_hoc' ? 'row-warning' : '' ?>">
                            <td class="code"><?= e($t['Ma_nam_hoc']) ?></td>
                            <td class="num fw-semibold"><?= e($t['Ten_nam_hoc']) ?></td>
                            <td><?= e($t['Ten_HK']) ?></td>
                            <td class="text-center num"><?= date('d/m/Y', strtotime($t['Ngay_bat_dau'])) ?></td>
                            <td class="text-center num"><?= date('d/m/Y', strtotime($t['Ngay_ket_thuc'])) ?></td>
                            <td class="text-center">
                                <?php if ($t['Trang_thai'] === 'Dang_hoc'): ?>
                                    <span class="ctu-tag ctu-tag--success">Đang học</span>
                                <?php elseif ($t['Trang_thai'] === 'Sap_toi'): ?>
                                    <span class="ctu-tag ctu-tag--info">Sắp tới</span>
                                <?php else: ?>
                                    <span class="ctu-tag ctu-tag--neutral">Đã kết thúc</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center">
                                <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm"
                                        onclick='openHknhModal(<?= json_encode([
                                            "ma_nam_hoc"   => $t["Ma_nam_hoc"],
                                            "ten_nam_hoc"  => $t["Ten_nam_hoc"],
                                            "nam_bat_dau"  => (int)$t["Nam_bat_dau"],
                                            "ma_hk"        => $t["Ma_HK"],
                                            "ten_hk"       => $t["Ten_HK"],
                                            "ngay_bat_dau" => $t["Ngay_bat_dau"],
                                            "ngay_ket_thuc"=> $t["Ngay_ket_thuc"],
                                            "trang_thai"   => $t["Trang_thai"],
                                        ], JSON_UNESCAPED_UNICODE) ?>)'>
                                    Sửa
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

    <?php else: ?>
        <!-- TAB 3: QUY ĐỊNH ĐĂNG KÝ -->
        <form method="GET" action="dot_hoc_vu.php" class="ctu-filter-bar">
            <input type="hidden" name="tab" value="quy_dinh">
            <div class="ctu-filter-group">
                <div class="ctu-field">
                    <label for="qdTermSel">Chọn học kỳ cần cấu hình quy định</label>
                    <select id="qdTermSel" name="term" class="ctu-select num" style="min-width: 240px;" onchange="this.form.submit()">
                        <?php foreach ($allTerms as $t):
                            $val = $t['Ma_nam_hoc'] . '|' . $t['Ma_HK'];
                        ?>
                            <option value="<?= e($val) ?>" <?= $qdTerm === $val ? 'selected' : '' ?>>
                                <?= e($t['Ten_HK'] . ' — Năm học ' . str_replace('-', '–', (string)$t['Ten_nam_hoc'])) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </form>

        <form method="POST" action="dot_hoc_vu.php?tab=quy_dinh&term=<?= urlencode($qdTerm) ?>" style="max-width: 840px;">
            <input type="hidden" name="action" value="save_quy_dinh">
            <input type="hidden" name="term" value="<?= e($qdTerm) ?>">

            <table class="ctu-info-table mb-3">
                <tbody>
                    <tr>
                        <th>Học kỳ áp dụng</th>
                        <td class="fw-bold" style="color: var(--ctu-primary);"><?= e($qdTermFullLabel) ?></td>
                    </tr>
                    <tr>
                        <th>Tín chỉ tối đa &mdash; Sinh viên bình thường</th>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <input type="number" name="tin_chi_toi_da" class="ctu-input num" style="width: 115px;"
                                       value="<?= (int)$rules['Tin_chi_toi_da'] ?>" min="10" max="30" required>
                                <span>tín chỉ</span>
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <th>Tín chỉ tối đa &mdash; Sinh viên cảnh báo học vụ</th>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <input type="number" name="tin_chi_toi_da_canh_bao" class="ctu-input num" style="width: 115px;"
                                       value="<?= (int)$rules['Tin_chi_toi_da_canh_bao'] ?>" min="6" max="20" required>
                                <span>tín chỉ</span>
                            </div>
                            <div class="small text-secondary mt-1">
                                Chuẩn QĐ 3266: tối đa <strong>20 TC/học kỳ</strong> với sinh viên bình thường, <strong>14 TC/học kỳ</strong> với sinh viên diện cảnh báo học vụ.
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <th>Điều kiện ràng buộc đăng ký</th>
                        <td>
                            <div class="form-check mb-1">
                                <input class="form-check-input" type="checkbox" id="chkTQ" name="kiem_tra_tien_quyet" value="1" <?= !empty($rules['Kiem_tra_tien_quyet']) ? 'checked' : '' ?>>
                                <label class="form-check-label" for="chkTQ">Bắt buộc kiểm tra học phần tiên quyết</label>
                            </div>
                            <div class="form-check mb-1">
                                <input class="form-check-input" type="checkbox" id="chkTL" name="kiem_tra_trung_lich" value="1" <?= !empty($rules['Kiem_tra_trung_lich']) ? 'checked' : '' ?>>
                                <label class="form-check-label" for="chkTL">Không cho phép đăng ký trùng thời khóa biểu</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="chkHP" name="hien_thi_hoc_phi" value="1" <?= !empty($rules['Hien_thi_hoc_phi']) ? 'checked' : '' ?>>
                                <label class="form-check-label" for="chkHP">Hiển thị tạm tính học phí khi đăng ký</label>
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <th>Địa điểm đóng học phí</th>
                        <td>
                            <input type="text" name="noi_dong_hoc_phi" class="ctu-input w-100"
                                   value="<?= e($rules['Noi_dong_hoc_phi']) ?>" required>
                        </td>
                    </tr>
                    <tr>
                        <th>Mô tả 6 nhóm khoa</th>
                        <td>
                            <textarea name="mo_ta_nhom_khoa" rows="4" class="ctu-textarea w-100"><?= e($rules['Mo_ta_nhom_khoa'] ?? '') ?></textarea>
                        </td>
                    </tr>
                </tbody>
            </table>

            <button type="submit" class="ctu-btn ctu-btn--primary">Lưu quy định đăng ký</button>
        </form>
    <?php endif; ?>
</section>

<!-- MODAL THÊM / SỬA ĐỢT HỌC VỤ (CHỌN KHÓA BẰNG CHECKBOX, TỰ GỢI Ý TÊN & NGÀY) -->
<div class="modal fade ctu-modal" id="modalDot" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <form method="POST" action="dot_hoc_vu.php?tab=dot" class="modal-content">
            <input type="hidden" name="action" value="save_dot">
            <input type="hidden" name="ma_dot" id="dId" value="0">
            <input type="hidden" name="khoa_k49_mode" id="dK49Mode" value="0">
            <div class="modal-header">
                <h5 class="modal-title" id="dTitle">Thêm đợt học vụ mới</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-md-5">
                        <label for="dLoai" class="form-label small fw-bold mb-1">Loại đợt học vụ</label>
                        <select name="loai_dot" id="dLoai" class="ctu-select w-100" onchange="autoSuggestDotTitle()">
                            <option value="DANG_KY_HOC_PHAN">Đăng ký học phần</option>
                            <option value="LAP_KHHT">Lập / Điều chỉnh KHHT</option>
                            <option value="RUT_HOC_PHAN">Rút học phần</option>
                            <option value="NHAP_DIEM">Nhập điểm học phần</option>
                        </select>
                    </div>
                    <div class="col-md-7">
                        <label for="dTerm" class="form-label small fw-bold mb-1">Học kỳ – Năm học</label>
                        <select name="term" id="dTerm" class="ctu-select w-100 num" onchange="autoSuggestDotTitle()">
                            <?php foreach ($allTerms as $t): ?>
                                <option value="<?= e($t['Ma_nam_hoc'] . '|' . $t['Ma_HK']) ?>">
                                    <?= e($t['Ten_HK'] . ' — Năm học ' . str_replace('-', '–', (string)$t['Ten_nam_hoc'])) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-12">
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-1">
                            <label class="form-label small fw-bold mb-0">Khóa áp dụng</label>
                            <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm" onclick="selectK49DownShortcut()">
                                Chọn nhanh: Khóa 49 trở về trước
                            </button>
                        </div>
                        <div class="p-2 border rounded-2" style="background: var(--ctu-surface-alt); border-color: var(--ctu-border-light) !important;">
                            <div class="d-flex flex-wrap align-items-center gap-3">
                                <label class="form-check-label d-inline-flex align-items-center gap-2 fw-semibold">
                                    <input type="checkbox" class="form-check-input m-0" id="dKhoaAll" name="khoa_all" value="1" onchange="onToggleKhoaAll()">
                                    <span>Tất cả các khóa</span>
                                </label>
                                <span class="text-secondary">|</span>
                                <?php foreach ($khoaHocList as $kh): ?>
                                    <label class="form-check-label d-inline-flex align-items-center gap-1 num">
                                        <input type="checkbox" class="form-check-input m-0 js-khoa-item" name="khoa_list[]"
                                               value="<?= e($kh['Ma_khoa']) ?>"
                                               onchange="onToggleKhoaSingle()">
                                        <span><?= e($kh['Ma_khoa']) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                    <div class="col-md-7">
                        <label for="dNhom" class="form-label small fw-bold mb-1">Nhóm khoa áp dụng</label>
                        <select name="nhom_khoa" id="dNhom" class="ctu-select w-100" onchange="autoSuggestDotTitle()">
                            <option value="">Tất cả nhóm khoa</option>
                            <?php foreach ($nhomKhoaCatalog as $nkId => $nkLabel): ?>
                                <option value="<?= $nkId ?>"><?= e($nkLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-5">
                        <label for="dTT" class="form-label small fw-bold mb-1">Trạng thái cấu hình</label>
                        <select name="trang_thai" id="dTT" class="ctu-select w-100">
                            <option value="Mo">Đang bật</option>
                            <option value="Dong">Đã tắt</option>
                        </select>
                    </div>

                    <div class="col-12">
                        <label for="dTen" class="form-label small fw-bold mb-1">Tên đợt học vụ</label>
                        <input type="text" name="ten_dot" id="dTen" class="ctu-input w-100" minlength="5" placeholder="Tự động gợi ý theo học kỳ và khóa áp dụng" required oninput="dotTitleTouched = true">
                    </div>

                    <div class="col-md-6">
                        <label for="dBD" class="form-label small fw-bold mb-1">Thời gian bắt đầu</label>
                        <input type="datetime-local" name="thoi_gian_bat_dau" id="dBD" class="ctu-input w-100 num" required>
                    </div>
                    <div class="col-md-6">
                        <label for="dKT" class="form-label small fw-bold mb-1">Thời gian kết thúc</label>
                        <input type="datetime-local" name="thoi_gian_ket_thuc" id="dKT" class="ctu-input w-100 num" required>
                    </div>

                    <div class="col-12">
                        <label for="dGC" class="form-label small fw-bold mb-1">Ghi chú</label>
                        <textarea name="ghi_chu" id="dGC" rows="2" class="ctu-textarea w-100" placeholder="Nhập ghi chú nếu có..."></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
                <button type="submit" class="ctu-btn ctu-btn--primary" id="dSubmitBtn">Lưu đợt học vụ</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL THÊM / SỬA HỌC KỲ - NĂM HỌC (TÁCH CỨNG CREATE VS UPDATE, TỰ GỢI Ý MỐC QĐ 3266) -->
<div class="modal fade ctu-modal" id="modalHknh" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="dot_hoc_vu.php?tab=hoc_ky" class="modal-content">
            <input type="hidden" name="action" id="hAction" value="create_hknh">
            <input type="hidden" name="ma_nam_hoc" id="hNHHidden" value="">
            <input type="hidden" name="ma_hk" id="hHKHidden" value="" disabled>
            <div class="modal-header">
                <h5 class="modal-title" id="hTitle">Thêm học kỳ mới</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label for="hNamBD" class="form-label small fw-bold mb-1">Năm bắt đầu năm học</label>
                        <input type="number" name="nam_bat_dau" id="hNamBD" class="ctu-input w-100 num"
                               min="2020" max="2035" value="<?= $currentYear ?>" required
                               oninput="hkDatesTouched = false; onHknhKeyChanged()">
                    </div>
                    <div class="col-md-6">
                        <label for="hHKSelect" class="form-label small fw-bold mb-1">Học kỳ</label>
                        <select name="ma_hk" id="hHKSelect" class="ctu-select w-100" onchange="hkDatesTouched = false; onHknhKeyChanged()">
                            <option value="HK1">Học kỳ 1</option>
                            <option value="HK2">Học kỳ 2</option>
                            <option value="HK3">Học kỳ 3</option>
                        </select>
                    </div>
                    <div class="col-12">
                        <div class="p-2 rounded-2 small num" style="background: var(--ctu-primary-tint); border: 1px solid #c9dcef; color: var(--ctu-primary-dark);" id="hPreviewBox">
                            Năm học: <strong><?= $currentYear ?>–<?= $currentYear + 1 ?></strong> &middot; Mã: <strong>NH<?= sprintf('%02d%02d', $currentYear % 100, ($currentYear + 1) % 100) ?></strong>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <label for="hBD" class="form-label small fw-bold mb-1">Ngày bắt đầu</label>
                        <input type="date" name="ngay_bat_dau" id="hBD" class="ctu-input w-100 num" required oninput="hkDatesTouched = true">
                    </div>
                    <div class="col-md-6">
                        <label for="hKT" class="form-label small fw-bold mb-1">Ngày kết thúc</label>
                        <input type="date" name="ngay_ket_thuc" id="hKT" class="ctu-input w-100 num" required oninput="hkDatesTouched = true">
                    </div>
                    <div class="col-12 small text-secondary" id="hDateHint">
                        Gợi ý chuẩn QĐ 3266: Học kỳ 1 kéo dài 15 tuần (12 tuần dạy và học + 3 tuần ôn tập và thi).
                    </div>
                    <div class="col-12">
                        <label for="hTT" class="form-label small fw-bold mb-1">Trạng thái học kỳ</label>
                        <select name="trang_thai" id="hTT" class="ctu-select w-100">
                            <option value="Sap_toi">Sắp tới</option>
                            <option value="Dang_hoc">Đang học</option>
                            <option value="Da_ket_thuc">Đã kết thúc</option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
                <button type="submit" class="ctu-btn ctu-btn--primary" id="hSubmitBtn">Thêm học kỳ</button>
            </div>
        </form>
    </div>
</div>

<script>
const DEFAULT_TERM_KEY = <?= json_encode($defaultNH . '|' . $defaultHK) ?>;
const DEFAULT_DOT_START = <?= json_encode($defaultDotStart) ?>;
const DEFAULT_DOT_END = <?= json_encode($defaultDotEnd) ?>;
const CURRENT_YEAR = <?= (int)$currentYear ?>;
const TERM_META = <?= json_encode($termMetaForJS, JSON_UNESCAPED_UNICODE) ?>;
const K49_DOWN_CODES = <?= json_encode($k49DownCodes) ?>;

let dotTitleTouched = false;
let hkIsEditMode = false;
let hkDatesTouched = false;

function getSelectedKhoaSummary() {
    if (document.getElementById('dKhoaAll').checked) {
        return 'Tất cả khóa';
    }
    if (document.getElementById('dK49Mode').value === '1') {
        return 'Khóa 49 trở về trước';
    }
    const checked = Array.from(document.querySelectorAll('.js-khoa-item:checked')).map(cb => cb.value);
    if (checked.length === 0) return 'Tất cả khóa';
    const nums = checked.map(c => parseInt(c.replace(/^K/i, ''), 10)).filter(n => !isNaN(n)).sort((a, b) => a - b);
    if (nums.length === 1) return 'Khóa ' + nums[0];
    if (nums.length >= 3 && (nums[nums.length - 1] - nums[0] === nums.length - 1)) {
        return 'Khóa ' + nums[0] + ' – ' + nums[nums.length - 1];
    }
    return 'Khóa ' + nums.join(', ');
}

function autoSuggestDotTitle() {
    if (dotTitleTouched) return;
    const loai = document.getElementById('dLoai').value;
    const termKey = document.getElementById('dTerm').value;
    const tm = TERM_META[termKey] || { ten_hk: 'Học kỳ', ten_nh: '' };
    const nhom = document.getElementById('dNhom').value;
    const khoaLbl = getSelectedKhoaSummary();

    const prefixMap = {
        DANG_KY_HOC_PHAN: 'Đợt 1 ĐKHP',
        LAP_KHHT: 'Đợt Lập / Điều chỉnh KHHT',
        RUT_HOC_PHAN: 'Đợt Rút học phần',
        NHAP_DIEM: 'Đợt Nhập điểm học phần',
    };
    const prefix = prefixMap[loai] || 'Đợt học vụ';
    let scope = khoaLbl;
    if (nhom) {
        scope += ' — Nhóm ' + nhom;
    }
    document.getElementById('dTen').value = prefix + ' ' + tm.ten_hk + ' năm học ' + tm.ten_nh + ' (' + scope + ')';
}

function onToggleKhoaAll() {
    const allChk = document.getElementById('dKhoaAll');
    document.getElementById('dK49Mode').value = '0';
    if (allChk.checked) {
        document.querySelectorAll('.js-khoa-item').forEach(cb => { cb.checked = false; });
    } else {
        const anyChecked = document.querySelectorAll('.js-khoa-item:checked').length > 0;
        if (!anyChecked) allChk.checked = true;
    }
    autoSuggestDotTitle();
}

function onToggleKhoaSingle() {
    document.getElementById('dK49Mode').value = '0';
    const checked = document.querySelectorAll('.js-khoa-item:checked');
    const allItems = document.querySelectorAll('.js-khoa-item');
    const allChk = document.getElementById('dKhoaAll');
    if (checked.length === 0 || checked.length === allItems.length) {
        allChk.checked = true;
        if (checked.length === allItems.length) {
            allItems.forEach(cb => { cb.checked = false; });
        }
    } else {
        allChk.checked = false;
    }
    autoSuggestDotTitle();
}

function selectK49DownShortcut() {
    document.getElementById('dKhoaAll').checked = false;
    document.getElementById('dK49Mode').value = '1';
    document.querySelectorAll('.js-khoa-item').forEach(cb => {
        cb.checked = K49_DOWN_CODES.includes(cb.value);
    });
    autoSuggestDotTitle();
}

function setKhoaCheckboxesFromCode(codeStr) {
    const raw = (codeStr || 'ALL').trim().toUpperCase();
    const allChk = document.getElementById('dKhoaAll');
    const k49Mode = document.getElementById('dK49Mode');
    const items = document.querySelectorAll('.js-khoa-item');

    items.forEach(cb => { cb.checked = false; });
    k49Mode.value = '0';

    if (!raw || raw === 'ALL' || raw === 'TAT_CA') {
        allChk.checked = true;
        return;
    }
    if (raw === 'K49_TRO_VE_TRUOC') {
        allChk.checked = false;
        k49Mode.value = '1';
        items.forEach(cb => { cb.checked = K49_DOWN_CODES.includes(cb.value); });
        return;
    }
    const parts = raw.split(',').map(s => s.trim()).filter(Boolean);
    let matched = 0;
    items.forEach(cb => {
        if (parts.includes(cb.value.toUpperCase())) {
            cb.checked = true;
            matched++;
        }
    });
    allChk.checked = (matched === 0);
}

function openDotModal(d) {
    const isEdit = !!d;
    dotTitleTouched = isEdit;
    document.getElementById('dTitle').textContent = isEdit ? 'Chỉnh sửa đợt học vụ' : 'Thêm đợt học vụ mới';
    document.getElementById('dSubmitBtn').textContent = isEdit ? 'Lưu thay đổi' : 'Thêm đợt học vụ';
    document.getElementById('dId').value = isEdit ? d.ma_dot : 0;
    document.getElementById('dLoai').value = isEdit ? d.loai_dot : 'DANG_KY_HOC_PHAN';
    document.getElementById('dTerm').value = isEdit ? d.term : DEFAULT_TERM_KEY;
    document.getElementById('dNhom').value = isEdit ? d.nhom_khoa : '';
    document.getElementById('dBD').value = isEdit ? d.thoi_gian_bat_dau : DEFAULT_DOT_START;
    document.getElementById('dKT').value = isEdit ? d.thoi_gian_ket_thuc : DEFAULT_DOT_END;
    document.getElementById('dTT').value = isEdit ? d.trang_thai : 'Mo';
    document.getElementById('dGC').value = isEdit ? d.ghi_chu : '';

    setKhoaCheckboxesFromCode(isEdit ? d.khoa_ap_dung : 'ALL');
    if (isEdit) {
        document.getElementById('dTen').value = d.ten_dot;
    } else {
        autoSuggestDotTitle();
    }
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalDot')).show();
}

// Tính thứ Hai của tuần ISO (theo chuẩn QĐ 3266: HK1 tuần 37, HK2 tuần 1 năm sau, HK3 tuần 20 năm sau)
function getIsoWeekMonday(isoYear, isoWeek) {
    const jan4 = new Date(Date.UTC(isoYear, 0, 4));
    const dayOfWeek = jan4.getUTCDay() || 7; // 1..7 (Thứ 2 = 1)
    const week1Mon = new Date(jan4.getTime() - (dayOfWeek - 1) * 86400000);
    return new Date(week1Mon.getTime() + (isoWeek - 1) * 7 * 86400000);
}

function fmtDateUTC(dt) {
    const y = dt.getUTCFullYear();
    const m = String(dt.getUTCMonth() + 1).padStart(2, '0');
    const d = String(dt.getUTCDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
}

function suggestSemesterDatesQD3266(namBD, maHK) {
    let start, days, hint;
    if (maHK === 'HK2') {
        start = getIsoWeekMonday(namBD + 1, 1);
        days = 118; // 17 tuần
        hint = 'Gợi ý chuẩn QĐ 3266: Học kỳ 2 dài 17 tuần (tuần 01–17 năm ' + (namBD + 1) + ', 12 tuần học, nghỉ Tết tuần 5–6, 3 tuần ôn/thi).';
    } else if (maHK === 'HK3') {
        start = getIsoWeekMonday(namBD + 1, 20);
        days = 104; // 15 tuần
        hint = 'Gợi ý chuẩn QĐ 3266: Học kỳ 3 dài 15 tuần (tuần 20–34 năm ' + (namBD + 1) + ', 12 tuần dạy và học + 3 tuần ôn/thi).';
    } else {
        start = getIsoWeekMonday(namBD, 37);
        days = 104; // 15 tuần
        hint = 'Gợi ý chuẩn QĐ 3266: Học kỳ 1 dài 15 tuần (tuần 37–51 năm ' + namBD + ', 12 tuần dạy và học + 3 tuần ôn/thi).';
    }
    const end = new Date(start.getTime() + days * 86400000);
    return { start: fmtDateUTC(start), end: fmtDateUTC(end), hint };
}

function onHknhKeyChanged() {
    const namEl = document.getElementById('hNamBD');
    const hkEl = document.getElementById('hHKSelect');
    const y = parseInt(namEl.value, 10) || CURRENT_YEAR;
    const hk = hkEl.value || 'HK1';
    const yy1 = String(y % 100).padStart(2, '0');
    const yy2 = String((y + 1) % 100).padStart(2, '0');
    const maNH = 'NH' + yy1 + yy2;

    document.getElementById('hPreviewBox').innerHTML =
        'Năm học: <strong>' + y + '–' + (y + 1) + '</strong> &middot; Mã năm học tự động: <strong>' + maNH + '</strong>';

    const sug = suggestSemesterDatesQD3266(y, hk);
    document.getElementById('hDateHint').textContent = sug.hint;

    if (!hkIsEditMode && !hkDatesTouched && y >= 2020 && y <= 2035) {
        document.getElementById('hBD').value = sug.start;
        document.getElementById('hKT').value = sug.end;
    }
}

function openHknhModal(h) {
    hkIsEditMode = !!h;
    hkDatesTouched = hkIsEditMode;

    const namEl = document.getElementById('hNamBD');
    const hkSelect = document.getElementById('hHKSelect');
    const nhHidden = document.getElementById('hNHHidden');
    const hkHidden = document.getElementById('hHKHidden');

    document.getElementById('hAction').value = hkIsEditMode ? 'update_hknh' : 'create_hknh';
    document.getElementById('hSubmitBtn').textContent = hkIsEditMode ? 'Lưu thay đổi' : 'Thêm học kỳ';

    if (hkIsEditMode) {
        document.getElementById('hTitle').textContent = 'Chỉnh sửa ' + h.ten_hk + ' — Năm học ' + h.ten_nam_hoc.replace('-', '–');
        namEl.value = h.nam_bat_dau;
        namEl.readOnly = true;
        namEl.style.background = '#f4f7fb';
        hkSelect.value = h.ma_hk;
        hkSelect.disabled = true;
        nhHidden.value = h.ma_nam_hoc;
        hkHidden.value = h.ma_hk;
        hkHidden.disabled = false;
        document.getElementById('hBD').value = h.ngay_bat_dau;
        document.getElementById('hKT').value = h.ngay_ket_thuc;
        document.getElementById('hTT').value = h.trang_thai;
    } else {
        document.getElementById('hTitle').textContent = 'Thêm học kỳ mới';
        namEl.value = CURRENT_YEAR;
        namEl.readOnly = false;
        namEl.style.background = '#ffffff';
        hkSelect.value = 'HK1';
        hkSelect.disabled = false;
        nhHidden.value = '';
        hkHidden.value = '';
        hkHidden.disabled = true;
        document.getElementById('hTT').value = 'Sap_toi';
    }

    onHknhKeyChanged();
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalHknh')).show();
}
</script>

<?php renderLayoutFooter(); ?>
