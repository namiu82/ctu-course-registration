<?php
$page_title = "Đăng ký học phần";
require_once 'includes/header.php';

if ($role !== 'sinhvien') {
    header("Location: index.php");
    exit;
}

$ma_sv = $_SESSION['user_id'];
$sv = $_SESSION['user_data'];

$success_msg = '';
$error_msg = '';

// 1. Đảm bảo sinh viên đã có Phiếu đăng ký trong học kỳ hiện tại
$ma_phieu = 'PH261_' . $ma_sv;
$stmtPhieu = $pdo->prepare("SELECT * FROM DANG_KY_HOC_PHAN WHERE Ma_phieu = :maphieu");
$stmtPhieu->execute(['maphieu' => $ma_phieu]);
$phieu = $stmtPhieu->fetch();

if (!$phieu) {
    $stmtInsPhieu = $pdo->prepare("
        INSERT INTO DANG_KY_HOC_PHAN (Ma_phieu, Thoi_gian_DK, Trang_thai_DK, Ma_SV) 
        VALUES (:maphieu, NOW(), 'Thành công', :masv)
    ");
    $stmtInsPhieu->execute(['maphieu' => $ma_phieu, 'masv' => $ma_sv]);
}

// 2. Xử lý nghiệp vụ ĐĂNG KÝ LỚP HỌC PHẦN
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'dang_ky') {
    $ma_lop_dk = trim($_POST['ma_lop'] ?? '');

    if ($ma_lop_dk === '') {
        $error_msg = "Vui lòng chọn lớp học phần cần đăng ký!";
    } else {
        $stmtLop = $pdo->prepare("
            SELECT l.*, m.Ten_mon, m.So_tin_chi, m.Ma_mon 
            FROM LOP_HOC_PHAN l
            JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
            WHERE l.Ma_lop = :malop AND l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk
        ");
        $stmtLop->execute(['malop' => $ma_lop_dk, 'nh' => CURRENT_NAM_HOC, 'hk' => CURRENT_HOC_KY]);
        $lop = $stmtLop->fetch();

        if (!$lop) {
            $error_msg = "Lớp học phần không tồn tại hoặc không mở trong học kỳ này!";
        } else {
            if (intval($lop['Si_so_hien_tai']) >= intval($lop['Si_so_toi_da']) || $lop['Trang_thai_lop'] === 'Đầy') {
                $error_msg = "Lớp học phần [{$ma_lop_dk}] đã hết chỗ (Sĩ số: {$lop['Si_so_hien_tai']}/{$lop['Si_so_toi_da']})!";
            } else {
                // Kiểm tra xem đã đăng ký học phần này chưa (tránh đăng ký 2 nhóm của cùng 1 môn)
                $stmtCheckDaDK = $pdo->prepare("
                    SELECT ct.Ma_lop, l.Ma_mon 
                    FROM CHI_TIET_DANG_KY ct
                    JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
                    JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
                    WHERE dk.Ma_SV = :masv AND l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk
                ");
                $stmtCheckDaDK->execute(['masv' => $ma_sv, 'nh' => CURRENT_NAM_HOC, 'hk' => CURRENT_HOC_KY]);
                $ds_da_dk_kiemtra = $stmtCheckDaDK->fetchAll();

                $da_dk_mon_nay = false;
                foreach ($ds_da_dk_kiemtra as $ddk) {
                    if ($ddk['Ma_mon'] === $lop['Ma_mon']) {
                        $da_dk_mon_nay = true;
                        break;
                    }
                }

                if ($da_dk_mon_nay) {
                    $error_msg = "Bạn đã đăng ký một lớp khác của học phần [{$lop['Ma_mon']} - {$lop['Ten_mon']}] trong học kỳ này rồi!";
                } else {
                    // Kiểm tra môn tiên quyết
                    $stmtTQ = $pdo->prepare("SELECT Ma_mon_tien_quyet FROM YEU_CAU_TIEN_QUYET WHERE Ma_mon = :mamon");
                    $stmtTQ->execute(['mamon' => $lop['Ma_mon']]);
                    $ds_tq = $stmtTQ->fetchAll();

                    $thieu_tien_quyet = [];
                    foreach ($ds_tq as $tq) {
                        $mmtq = $tq['Ma_mon_tien_quyet'];
                        $stmtDiemTQ = $pdo->prepare("
                            SELECT ct.Diem_tong_ket
                            FROM CHI_TIET_DANG_KY ct
                            JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
                            JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
                            WHERE dk.Ma_SV = :masv AND l.Ma_mon = :mmtq AND ct.Trang_thai_qua_mon = 'Đạt'
                        ");
                        $stmtDiemTQ->execute(['masv' => $ma_sv, 'mmtq' => $mmtq]);
                        if (!$stmtDiemTQ->fetch()) {
                            $thieu_tien_quyet[] = $mmtq;
                        }
                    }

                    if (!empty($thieu_tien_quyet)) {
                        $error_msg = "Không thể đăng ký! Bạn chưa đạt học phần tiên quyết: " . implode(', ', $thieu_tien_quyet);
                    } else {
                        // Kiểm tra trùng lịch học
                        $stmtLichMoi = $pdo->prepare("SELECT Ma_thu, Ma_tiet, So_tiet FROM HOC WHERE Ma_lop = :malop");
                        $stmtLichMoi->execute(['malop' => $ma_lop_dk]);
                        $lich_moi = $stmtLichMoi->fetchAll();

                        $trung_lich = false;
                        foreach ($ds_da_dk_kiemtra as $ddk) {
                            $malop_cu = $ddk['Ma_lop'];
                            $stmtLichCu = $pdo->prepare("SELECT Ma_thu, Ma_tiet, So_tiet FROM HOC WHERE Ma_lop = :malopcu");
                            $stmtLichCu->execute(['malopcu' => $malop_cu]);
                            $lich_cu = $stmtLichCu->fetchAll();

                            foreach ($lich_moi as $lm) {
                                foreach ($lich_cu as $lc) {
                                    if ($lm['Ma_thu'] === $lc['Ma_thu']) {
                                        $s1 = intval($lm['Ma_tiet']);
                                        $e1 = $s1 + intval($lm['So_tiet']) - 1;
                                        $s2 = intval($lc['Ma_tiet']);
                                        $e2 = $s2 + intval($lc['So_tiet']) - 1;

                                        if (max($s1, $s2) <= min($e1, $e2)) {
                                            $trung_lich = true;
                                            break 3;
                                        }
                                    }
                                }
                            }
                        }

                        if ($trung_lich) {
                            $error_msg = "Trùng lịch học với lớp đã đăng ký trong học kỳ này!";
                        } else {
                            try {
                                $pdo->beginTransaction();
                                $stmtInsCT = $pdo->prepare("
                                    INSERT INTO CHI_TIET_DANG_KY (Ma_phieu, Ma_lop, Trang_thai_qua_mon) 
                                    VALUES (:maphieu, :malop, 'Đang học')
                                ");
                                $stmtInsCT->execute(['maphieu' => $ma_phieu, 'malop' => $ma_lop_dk]);

                                $stmtUpLop = $pdo->prepare("
                                    UPDATE LOP_HOC_PHAN 
                                    SET Si_so_hien_tai = Si_so_hien_tai + 1,
                                        Trang_thai_lop = CASE WHEN (Si_so_hien_tai + 1) >= Si_so_toi_da THEN 'Đầy' ELSE Trang_thai_lop END
                                    WHERE Ma_lop = :malop
                                ");
                                $stmtUpLop->execute(['malop' => $ma_lop_dk]);

                                $pdo->commit();
                                $success_msg = "Đăng ký thành công lớp [{$ma_lop_dk}]!";
                            } catch (Exception $e) {
                                $pdo->rollBack();
                                $error_msg = "Lỗi CSDL: " . $e->getMessage();
                            }
                        }
                    }
                }
            }
        }
    }
}

// 3. Xử lý HỦY ĐĂNG KÝ HỌC PHẦN
if (isset($_GET['action']) && $_GET['action'] === 'huy_dk') {
    $ma_lop_huy = $_GET['malop'] ?? '';
    if ($ma_lop_huy) {
        try {
            $pdo->beginTransaction();
            $stmtDel = $pdo->prepare("DELETE FROM CHI_TIET_DANG_KY WHERE Ma_phieu = :maphieu AND Ma_lop = :malop");
            $stmtDel->execute(['maphieu' => $ma_phieu, 'malop' => $ma_lop_huy]);

            $stmtDownLop = $pdo->prepare("
                UPDATE LOP_HOC_PHAN 
                SET Si_so_hien_tai = GREATEST(0, Si_so_hien_tai - 1),
                    Trang_thai_lop = 'Đang mở'
                WHERE Ma_lop = :malop
            ");
            $stmtDownLop->execute(['malop' => $ma_lop_huy]);

            $pdo->commit();
            header("Location: dang_ky_hoc_phan.php");
            exit;
        } catch (Exception $e) {
            $pdo->rollBack();
            $error_msg = "Lỗi hủy lớp: " . $e->getMessage();
        }
    }
}

// 4. Lấy danh sách các lớp học phần đang mở cho các môn có trong KHHT học kỳ hiện tại
$ma_kh = 'KH_' . $ma_sv;
$stmtLopMo = $pdo->prepare("
    SELECT l.*, m.Ma_mon, m.Ten_mon, m.So_tin_chi, 
           p.Ma_phong, h.Ma_thu, h.Ma_tiet, h.So_tiet, gv.Ho_ten_GV
    FROM CHI_TIET_KHHT ct
    JOIN MON_HOC m ON ct.Ma_mon = m.Ma_mon
    JOIN LOP_HOC_PHAN l ON m.Ma_mon = l.Ma_mon
    LEFT JOIN HOC h ON l.Ma_lop = h.Ma_lop
    LEFT JOIN PHONG_HOC p ON h.Ma_phong = p.Ma_phong
    LEFT JOIN GIANG_DAY gd ON l.Ma_lop = gd.Ma_lop
    LEFT JOIN GIANG_VIEN gv ON gd.Ma_GV = gv.Ma_GV
    WHERE ct.Ma_KH = :makh AND ct.Ma_nam_hoc = :nh AND ct.Ma_HK = :hk
      AND l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk
    ORDER BY m.Ma_mon ASC, l.Ma_lop ASC
");
$stmtLopMo->execute(['makh' => $ma_kh, 'nh' => CURRENT_NAM_HOC, 'hk' => CURRENT_HOC_KY]);
$ds_lop_mo = $stmtLopMo->fetchAll();

// 5. Lấy danh sách các lớp đã đăng ký thành công
$stmtDaDK = $pdo->prepare("
    SELECT l.Ma_lop, m.Ma_mon, m.Ten_mon, m.So_tin_chi, gv.Ho_ten_GV, h.Ma_thu, h.Ma_tiet, h.So_tiet, p.Ma_phong
    FROM CHI_TIET_DANG_KY ct
    JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
    JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
    JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
    LEFT JOIN HOC h ON l.Ma_lop = h.Ma_lop
    LEFT JOIN PHONG_HOC p ON h.Ma_phong = p.Ma_phong
    LEFT JOIN GIANG_DAY gd ON l.Ma_lop = gd.Ma_lop
    LEFT JOIN GIANG_VIEN gv ON gd.Ma_GV = gv.Ma_GV
    WHERE dk.Ma_SV = :masv AND l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk
");
$stmtDaDK->execute(['masv' => $ma_sv, 'nh' => CURRENT_NAM_HOC, 'hk' => CURRENT_HOC_KY]);
$ds_da_dang_ky = $stmtDaDK->fetchAll();

$tong_tc_dang_ky = 0;
$danh_sach_lop_da_dk_unique = [];
foreach ($ds_da_dang_ky as $ddk) {
    $mal = $ddk['Ma_lop'];
    if (!isset($danh_sach_lop_da_dk_unique[$mal])) {
        $danh_sach_lop_da_dk_unique[$mal] = $ddk;
        $tong_tc_dang_ky += intval($ddk['So_tin_chi']);
    }
}
?>

<!-- Thông báo -->
<?php if ($success_msg): ?>
    <div class="alert alert-success alert-dismissible fade show border-0 shadow-sm" role="alert">
        <i class="fa-solid fa-circle-check me-2"></i> <?= htmlspecialchars($success_msg) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<?php if ($error_msg): ?>
    <div class="alert alert-danger alert-dismissible fade show border-0 shadow-sm" role="alert">
        <i class="fa-solid fa-triangle-exclamation me-2"></i> <?= htmlspecialchars($error_msg) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<!-- PHẦN 1: DANH SÁCH LỚP HỌC PHẦN MỞ ĐĂNG KÝ (Giao diện phẳng chuẩn CTU) -->
<div class="card card-ctu mb-4">
    <div class="card-header-ctu d-flex justify-content-between align-items-center">
        <span><i class="fa-solid fa-pen-to-square me-2"></i> 1. DANH SÁCH LỚP HỌC PHẦN MỞ ĐĂNG KÝ (HỌC KỲ <?= formatHocKy(CURRENT_HOC_KY) ?> - NĂM HỌC <?= formatNamHoc(CURRENT_NAM_HOC) ?>)</span>
        <span class="badge bg-warning text-dark px-3 py-1 fw-semibold">Tổng tín chỉ đã đăng ký: <?= $tong_tc_dang_ky ?> TC</span>
    </div>
    <div class="card-body p-0">
        <?php if (empty($ds_lop_mo)): ?>
            <div class="p-4 text-center text-secondary">
                Không có lớp học phần nào mở cho các môn trong Kế hoạch học tập học kỳ này. Vui lòng kiểm tra lại Kế hoạch học tập.
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-bordered table-hover table-ctu mb-0 align-middle text-center">
                    <thead>
                        <tr>
                            <th style="width: 110px;">Mã lớp</th>
                            <th style="width: 100px;">Mã HP</th>
                            <th class="text-start">Tên học phần</th>
                            <th style="width: 60px;">TC</th>
                            <th style="width: 110px;">Tiên quyết</th>
                            <th class="text-start" style="width: 180px;">Lịch học</th>
                            <th class="text-start">Giảng viên</th>
                            <th style="width: 90px;">Sĩ số</th>
                            <th style="width: 110px;">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ds_lop_mo as $lm): 
                            // Kiểm tra xem sinh viên đã đăng ký lớp này chưa
                            $is_registered = false;
                            $is_registered_other_class = false;
                            foreach ($ds_da_dang_ky as $ddk) {
                                if ($ddk['Ma_lop'] === $lm['Ma_lop']) {
                                    $is_registered = true;
                                }
                                if ($ddk['Ma_mon'] === $lm['Ma_mon'] && $ddk['Ma_lop'] !== $lm['Ma_lop']) {
                                    $is_registered_other_class = true;
                                }
                            }

                            $is_full = (intval($lm['Si_so_hien_tai']) >= intval($lm['Si_so_toi_da']) || $lm['Trang_thai_lop'] === 'Đầy');

                            // Lấy danh sách môn tiên quyết của môn này
                            $stmtTQ = $pdo->prepare("SELECT Ma_mon_tien_quyet FROM YEU_CAU_TIEN_QUYET WHERE Ma_mon = :mamon");
                            $stmtTQ->execute(['mamon' => $lm['Ma_mon']]);
                            $tq_list = $stmtTQ->fetchAll(PDO::FETCH_COLUMN);
                            $tq_str = empty($tq_list) ? '-' : implode(', ', $tq_list);
                        ?>
                            <tr>
                                <td class="fw-bold text-primary"><?= htmlspecialchars($lm['Ma_lop']) ?></td>
                                <td class="fw-semibold"><?= htmlspecialchars($lm['Ma_mon']) ?></td>
                                <td class="text-start fw-medium"><?= htmlspecialchars($lm['Ten_mon']) ?></td>
                                <td><?= intval($lm['So_tin_chi']) ?></td>
                                <td class="text-danger fw-semibold"><?= htmlspecialchars($tq_str) ?></td>
                                <td class="text-start small">
                                    <?php if (!empty($lm['Ma_thu'])): ?>
                                        <strong><?= $lm['Ma_thu'] ?></strong>, Tiết <?= intval($lm['Ma_tiet']) ?> (<?= intval($lm['So_tiet']) ?> tiết)<br>
                                        <span class="text-muted">Phòng: <?= htmlspecialchars($lm['Ma_phong']) ?></span>
                                    <?php else: ?>
                                        Chưa xếp lịch
                                    <?php endif; ?>
                                </td>
                                <td class="text-start"><?= htmlspecialchars($lm['Ho_ten_GV'] ?? 'Chưa phân công') ?></td>
                                <td>
                                    <span class="<?= $is_full ? 'text-danger fw-bold' : 'text-success fw-bold' ?>">
                                        <?= intval($lm['Si_so_hien_tai']) ?> / <?= intval($lm['Si_so_toi_da']) ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($is_registered): ?>
                                        <span class="badge bg-success px-3 py-1">Đã ĐK</span>
                                    <?php elseif ($is_registered_other_class): ?>
                                        <button type="button" class="badge bg-secondary border-0 px-2 py-1" disabled>Đã ĐK nhóm khác</button>
                                    <?php elseif ($is_full): ?>
                                        <span class="badge bg-danger px-3 py-1">Hết chỗ</span>
                                    <?php else: ?>
                                        <form method="POST" action="dang_ky_hoc_phan.php" class="d-inline">
                                            <input type="hidden" name="action" value="dang_ky">
                                            <input type="hidden" name="ma_lop" value="<?= htmlspecialchars($lm['Ma_lop']) ?>">
                                            <button type="submit" class="btn btn-sm btn-primary px-3 py-1 fw-semibold">
                                                + Đăng ký
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- PHẦN 2: KẾT QUẢ ĐĂNG KÝ HỌC PHẦN CỦA BẠN & LƯỚI TKB -->
<div class="row g-4">
    <!-- Cột trái: Danh sách lớp đã đăng ký thành công -->
    <div class="col-lg-6">
        <div class="card card-ctu h-100">
            <div class="card-header-ctu">
                <i class="fa-solid fa-clipboard-check me-2"></i> 2. KẾT QUẢ ĐĂNG KÝ HỌC PHẦN CỦA BẠN
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-bordered table-hover table-ctu mb-0 align-middle text-center">
                        <thead>
                            <tr>
                                <th style="width: 85px;">Mã lớp</th>
                                <th class="text-start">Tên học phần</th>
                                <th style="width: 50px;">TC</th>
                                <th class="text-start">Lịch học</th>
                                <th style="width: 75px;">Rút HP</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($danh_sach_lop_da_dk_unique)): ?>
                                <tr>
                                    <td colspan="5" class="text-center py-4 text-secondary">Bạn chưa đăng ký lớp học phần nào trong học kỳ này.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($danh_sach_lop_da_dk_unique as $ddk): 
                                    // Lấy lịch của lớp này
                                    $stmtL = $pdo->prepare("SELECT h.Ma_thu, h.Ma_tiet, h.So_tiet, p.Ma_phong FROM HOC h JOIN PHONG_HOC p ON h.Ma_phong = p.Ma_phong WHERE h.Ma_lop = :malop");
                                    $stmtL->execute(['malop' => $ddk['Ma_lop']]);
                                    $lich_lop = $stmtLopInfo = $stmtL->fetchAll();
                                ?>
                                    <tr>
                                        <td class="fw-bold text-primary"><?= htmlspecialchars($ddk['Ma_lop']) ?></td>
                                        <td class="text-start fw-medium"><?= htmlspecialchars($ddk['Ten_mon']) ?></td>
                                        <td><?= intval($ddk['So_tin_chi']) ?></td>
                                        <td class="text-start small">
                                            <?php foreach ($lich_lop as $ll): ?>
                                                <strong><?= $ll['Ma_thu'] ?></strong> (Tiết <?= $ll['Ma_tiet'] ?>, <?= $ll['So_tiet'] ?> tiết, P.<?= $ll['Ma_phong'] ?>)<br>
                                            <?php endforeach; ?>
                                        </td>
                                        <td>
                                            <a href="dang_ky_hoc_phan.php?action=huy_dk&malop=<?= htmlspecialchars($ddk['Ma_lop']) ?>" 
                                               class="badge bg-danger text-decoration-none px-2 py-1"
                                               onclick="return confirm('Bạn có chắc muốn rút lớp [<?= htmlspecialchars($ddk['Ma_lop']) ?>]?');">
                                                <i class="fa-solid fa-xmark me-1"></i> Rút HP
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Cột phải: Lưới Thời khóa biểu tuần trực quan -->
    <div class="col-lg-6">
        <div class="card card-ctu h-100">
            <div class="card-header-ctu text-center">
                <i class="fa-solid fa-calendar-week me-2"></i> LƯỚI THỜI KHÓA BIỂU TUẦN
            </div>
            <div class="card-body p-3 bg-white">
                <div class="table-responsive">
                    <table class="table table-bordered table-sm text-center align-middle mb-0" style="font-size: 0.8rem;">
                        <thead>
                            <tr class="table-primary">
                                <th style="width: 40px;">Tiết</th>
                                <th>T2</th>
                                <th>T3</th>
                                <th>T4</th>
                                <th>T5</th>
                                <th>T6</th>
                                <th>T7</th>
                                <th>CN</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php 
                            // Lấy lại toàn bộ lịch học của các lớp đã đăng ký
                            $stmtLichTKB = $pdo->prepare("
                                SELECT h.Ma_thu, h.Ma_tiet, h.So_tiet, p.Ma_phong, m.Ma_mon
                                FROM CHI_TIET_DANG_KY ct
                                JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
                                JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
                                JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
                                JOIN HOC h ON l.Ma_lop = h.Ma_lop
                                JOIN PHONG_HOC p ON h.Ma_phong = p.Ma_phong
                                WHERE dk.Ma_SV = :masv AND l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk
                            ");
                            $stmtLichTKB->execute(['masv' => $ma_sv, 'nh' => CURRENT_NAM_HOC, 'hk' => CURRENT_HOC_KY]);
                            $ds_lich_tkb = $stmtLichTKB->fetchAll();

                            $tks_matrix = [];
                            foreach ($ds_lich_tkb as $lich) {
                                if (!empty($lich['Ma_thu']) && isset($lich['Ma_tiet']) && isset($lich['So_tiet'])) {
                                    $thu = trim($lich['Ma_thu']);
                                    $tiet_bd = intval($lich['Ma_tiet']);
                                    $so_tiet = intval($lich['So_tiet']);
                                    if ($tiet_bd > 0 && $so_tiet > 0) {
                                        for ($t = $tiet_bd; $t < ($tiet_bd + $so_tiet); $t++) {
                                            $tks_matrix[$thu][$t] = [
                                                'ma_mon' => $lich['Ma_mon'],
                                                'phong' => $lich['Ma_phong']
                                            ];
                                        }
                                    }
                                }
                            }

                            $danh_sach_thu = ['T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'CN'];
                            for ($tiet = 1; $tiet <= 9; $tiet++):
                            ?>
                                <tr>
                                    <td class="fw-bold bg-light"><?= $tiet ?></td>
                                    <?php foreach ($danh_sach_thu as $thu): ?>
                                        <td style="height: 42px; vertical-align: middle;">
                                            <?php if (isset($tks_matrix[$thu][$tiet])): ?>
                                                <div class="bg-primary bg-opacity-10 text-primary fw-bold rounded p-1 border border-primary border-opacity-25 shadow-sm" 
                                                     title="<?= $tks_matrix[$thu][$tiet]['ma_mon'] ?> (Phòng: <?= $tks_matrix[$thu][$tiet]['phong'] ?>)"
                                                     style="font-size: 0.72rem; line-height: 1.1;">
                                                    <?= $tks_matrix[$thu][$tiet]['ma_mon'] ?><br>
                                                    <span class="text-secondary" style="font-size: 0.65rem;"><?= $tks_matrix[$thu][$tiet]['phong'] ?></span>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endfor; ?>
                        </tbody>
                    </table>
                </div>
                <div class="small text-secondary mt-3 text-center">
                    <em>Hệ thống cập nhật thời khóa biểu và lưới lịch tự động theo các lớp đã đăng ký thành công.</em>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>