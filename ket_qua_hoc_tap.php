<?php
$page_title = "Kết quả học tập";
require_once 'includes/header.php';

if ($role !== 'sinhvien') {
    header("Location: index.php");
    exit;
}

$ma_sv = $_SESSION['user_id'];
$sv = $_SESSION['user_data'];

// 1. Lấy đầy đủ 4 Năm học theo khóa tuyển sinh của sinh viên (VD K52: 2026-2027 -> 2029-2030; K49: 2023-2024 -> 2026-2027)
$ds_nam_hoc = getNamHocTheoKhoa($sv['Nam_tuyen_sinh']);

// Mặc định hiển thị Năm học & Học kỳ hiện tại (2026 - 2027, Học kỳ 1) giống hệ thống CTU
$selected_nh = $_GET['nam_hoc'] ?? CURRENT_NAM_HOC;
$selected_hk = $_GET['hoc_ky'] ?? CURRENT_HOC_KY;

// 2. Truy vấn toàn bộ kết quả học tập của sinh viên
$stmtAll = $pdo->prepare("
    SELECT l.Ma_nam_hoc, l.Ma_HK, l.Ma_lop, m.Ma_mon, m.Ten_mon, m.So_tin_chi,
           ct.Diem_tong_ket, ct.Trang_thai_qua_mon,
           COALESCE(ctdt.Bat_buoc, 1) AS Bat_buoc
    FROM CHI_TIET_DANG_KY ct
    JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
    JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
    JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
    LEFT JOIN CHI_TIET_CTDT ctdt 
           ON ctdt.Ma_khoa = :ma_khoa AND ctdt.Ma_nganh = :ma_nganh AND ctdt.Ma_mon = m.Ma_mon
    WHERE dk.Ma_SV = :ma_sv
    ORDER BY l.Ma_nam_hoc ASC, l.Ma_HK ASC, m.Ma_mon ASC
");
$stmtAll->execute([
    'ma_sv' => $ma_sv,
    'ma_khoa' => $sv['Ma_khoa'],
    'ma_nganh' => $sv['Ma_nganh']
]);
$all_rows = $stmtAll->fetchAll();

// Gom nhóm dữ liệu theo từng Học kỳ và tính toán GPA học kỳ + CPA tích lũy lũy tiến
$hoc_ky_groups = [];
$tich_luy_tracker = [];

foreach ($all_rows as $r) {
    $key = $r['Ma_nam_hoc'] . '_' . $r['Ma_HK'];
    if (!isset($hoc_ky_groups[$key])) {
        $hoc_ky_groups[$key] = [
            'Ma_nam_hoc' => $r['Ma_nam_hoc'],
            'Ma_HK' => $r['Ma_HK'],
            'mon_hoc' => [],
            'tc_dang_ky' => 0,
            'tc_tich_luy_hk' => 0,
            'gpa_hk' => null,
            'tc_tich_luy_luy_tien' => 0,
            'cpa_luy_tien' => null
        ];
    }
    $hoc_ky_groups[$key]['mon_hoc'][] = $r;
}

foreach ($hoc_ky_groups as $key => &$group) {
    $tc_dk = 0;
    $tc_tl_hk = 0;
    $tong_diem4_hk = 0;
    $tong_tc_tinh_gpa_hk = 0;

    foreach ($group['mon_hoc'] as $m) {
        $tc = (int)$m['So_tin_chi'];
        $tc_dk += $tc;
        $qd = quyDoiDiemCTU($m['Diem_tong_ket']);

        if ($qd['he4'] !== null) {
            $tong_diem4_hk += $qd['he4'] * $tc;
            $tong_tc_tinh_gpa_hk += $tc;
            if ($qd['tich_luy']) {
                $tc_tl_hk += $tc;
            }
            $mm = $m['Ma_mon'];
            if (!isset($tich_luy_tracker[$mm]) || $m['Diem_tong_ket'] > $tich_luy_tracker[$mm]['Diem_tong_ket']) {
                $tich_luy_tracker[$mm] = [
                    'So_tin_chi' => $tc,
                    'Diem_tong_ket' => $m['Diem_tong_ket'],
                    'he4' => $qd['he4'],
                    'tich_luy' => $qd['tich_luy']
                ];
            }
        }
    }

    $group['tc_dang_ky'] = $tc_dk;
    $group['tc_tich_luy_hk'] = $tc_tl_hk;
    $group['gpa_hk'] = $tong_tc_tinh_gpa_hk > 0 ? round($tong_diem4_hk / $tong_tc_tinh_gpa_hk, 2) : null;

    $tong_tc_tl = 0;
    $tong_diem4_cpa = 0;
    $tong_tc_cpa = 0;
    foreach ($tich_luy_tracker as $item) {
        $tong_diem4_cpa += $item['he4'] * $item['So_tin_chi'];
        $tong_tc_cpa += $item['So_tin_chi'];
        if ($item['tich_luy']) {
            $tong_tc_tl += $item['So_tin_chi'];
        }
    }
    $group['tc_tich_luy_luy_tien'] = $tong_tc_tl;
    $group['cpa_luy_tien'] = $tong_tc_cpa > 0 ? round($tong_diem4_cpa / $tong_tc_cpa, 2) : null;
}
unset($group);

// Lọc các nhóm học kỳ sẽ hiển thị theo lựa chọn của người dùng
$filtered_groups = [];
foreach ($hoc_ky_groups as $key => $g) {
    $match_nh = ($selected_nh === 'ALL' || $g['Ma_nam_hoc'] === $selected_nh);
    $match_hk = ($selected_hk === 'ALL' || $g['Ma_HK'] === $selected_hk);
    if ($match_nh && $match_hk) {
        $filtered_groups[$key] = $g;
    }
}
?>

<!-- Tiêu đề khi in bảng điểm -->
<div class="d-none d-print-block text-center mb-4">
    <h4 class="fw-bold mb-1">TRƯỜNG ĐẠI HỌC CẦN THƠ</h4>
    <h5 class="fw-bold mb-2">BẢNG ĐIỂM HỌC TẬP CÁ NHÂN</h5>
    <p class="mb-0">
        Họ và tên: <strong><?= htmlspecialchars($sv['Ho_ten']) ?></strong> | 
        MSSV: <strong><?= htmlspecialchars($sv['Ma_SV']) ?></strong> | 
        Khóa: <strong><?= htmlspecialchars($sv['Ma_khoa']) ?></strong> | 
        Ngành: <strong><?= htmlspecialchars($sv['Ten_nganh']) ?></strong>
    </p>
    <hr>
</div>

<!-- Bộ lọc Năm học & Học kỳ theo chuẩn CTU -->
<div class="card card-ctu mb-4 no-print">
    <div class="card-header-ctu d-flex justify-content-between align-items-center">
        <span><i class="fa-solid fa-filter me-2"></i> XEM ĐIỂM HỌC KỲ</span>
        <button onclick="window.print()" class="btn btn-sm btn-light text-primary fw-bold">
            <i class="fa-solid fa-print me-1"></i> In bảng điểm cá nhân
        </button>
    </div>
    <div class="card-body p-3 bg-white">
        <form method="GET" action="ket_qua_hoc_tap.php" class="row g-3 align-items-center justify-content-center">
            <div class="col-auto">
                <label class="col-form-label fw-semibold">Năm học:</label>
            </div>
            <div class="col-auto">
                <select name="nam_hoc" class="form-select form-select-sm" style="min-width: 155px;">
                    <?php foreach ($ds_nam_hoc as $nh): ?>
                        <option value="<?= htmlspecialchars($nh) ?>" <?= $selected_nh === $nh ? 'selected' : '' ?>>
                            <?= formatNamHoc($nh) ?>
                        </option>
                    <?php endforeach; ?>
                    <option value="ALL" <?= $selected_nh === 'ALL' ? 'selected' : '' ?>>Tất cả</option>
                </select>
            </div>

            <div class="col-auto">
                <label class="col-form-label fw-semibold">Học kỳ:</label>
            </div>
            <div class="col-auto">
                <select name="hoc_ky" class="form-select form-select-sm" style="min-width: 110px;">
                    <option value="HK1" <?= $selected_hk === 'HK1' ? 'selected' : '' ?>>1</option>
                    <option value="HK2" <?= $selected_hk === 'HK2' ? 'selected' : '' ?>>2</option>
                    <option value="HK3" <?= $selected_hk === 'HK3' ? 'selected' : '' ?>>3</option>
                    <option value="ALL" <?= $selected_hk === 'ALL' ? 'selected' : '' ?>>Tất cả</option>
                </select>
            </div>

            <div class="col-auto">
                <button type="submit" class="btn btn-sm btn-primary px-3 fw-semibold">
                    <i class="fa-solid fa-magnifying-glass me-1"></i> Liệt kê
                </button>
                <a href="ket_qua_hoc_tap.php?nam_hoc=ALL&hoc_ky=ALL" class="btn btn-sm btn-outline-secondary px-3 ms-1">
                    Xem toàn khóa
                </a>
            </div>
        </form>
    </div>
</div>

<?php if (empty($filtered_groups)): ?>
    <div class="alert alert-info shadow-sm border-0">
        <i class="fa-solid fa-circle-info me-2"></i> Chưa có dữ liệu điểm hoặc học phần đăng ký trong <strong>Học kỳ <?= $selected_hk === 'ALL' ? 'Tất cả' : formatHocKy($selected_hk) ?> - Năm học <?= $selected_nh === 'ALL' ? 'Tất cả' : formatNamHoc($selected_nh) ?></strong>.
    </div>
<?php else: ?>
    <?php foreach ($filtered_groups as $group): ?>
        <div class="card card-ctu mb-4">
            <div class="card-header-ctu text-center">
                Xem Điểm Học Kỳ <?= formatHocKy($group['Ma_HK']) ?> - Năm Học <?= formatNamHoc($group['Ma_nam_hoc']) ?>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-bordered table-hover table-ctu mb-0 align-middle">
                        <thead>
                            <tr class="text-center">
                                <th style="width: 55px;">STT</th>
                                <th style="width: 100px;">Mã HP</th>
                                <th class="text-start">Tên học phần</th>
                                <th style="width: 95px;" title="Học phần điều kiện / tự chọn">Điều kiện</th>
                                <th style="width: 120px;">Nhóm / Lớp</th>
                                <th style="width: 85px;">Tín chỉ</th>
                                <th style="width: 95px;">Điểm chữ</th>
                                <th style="width: 105px;">Điểm số</th>
                                <th style="width: 90px;">Tích lũy</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($group['mon_hoc'] as $idx => $m): 
                                $qd = quyDoiDiemCTU($m['Diem_tong_ket']);
                                $is_failed = ($qd['chu'] === 'F');
                            ?>
                                <tr class="text-center <?= $is_failed ? 'table-danger' : '' ?>">
                                    <td class="fw-bold"><?= $idx + 1 ?></td>
                                    <td class="fw-semibold text-primary"><?= htmlspecialchars($m['Ma_mon']) ?></td>
                                    <td class="text-start fw-medium"><?= htmlspecialchars($m['Ten_mon']) ?></td>
                                    <td class="text-secondary"><?= $m['Bat_buoc'] ? '' : 'Tự chọn' ?></td>
                                    <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($m['Ma_lop']) ?></span></td>
                                    <td><?= $m['So_tin_chi'] ?></td>
                                    <td class="fw-bold <?= $is_failed ? 'text-danger' : 'text-dark' ?>">
                                        <?= $qd['chu'] ?>
                                    </td>
                                    <td>
                                        <?php if ($m['Diem_tong_ket'] !== null): ?>
                                            <span class="fw-bold <?= $is_failed ? 'text-danger' : 'text-primary' ?>">
                                                <?= number_format($m['Diem_tong_ket'], 1) ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="badge bg-info text-dark">Đang học</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="fw-bold text-success fs-5">
                                        <?= $qd['tich_luy'] ? '*' : '' ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Khung tổng kết học kỳ chuẩn CTU -->
                <div class="p-3 bg-light border-top">
                    <div class="row g-2 small">
                        <div class="col-md-6">
                            <div class="d-flex justify-content-between py-1 border-bottom">
                                <span class="text-secondary">Tổng số tín chỉ đăng ký học kỳ:</span>
                                <strong class="text-dark"><?= $group['tc_dang_ky'] ?></strong>
                            </div>
                            <div class="d-flex justify-content-between py-1 border-bottom">
                                <span class="text-secondary">Tổng số tín chỉ tích lũy học kỳ:</span>
                                <strong class="text-success"><?= $group['tc_tich_luy_hk'] ?></strong>
                            </div>
                            <div class="d-flex justify-content-between py-1">
                                <span class="text-secondary">Tổng số tín chỉ tích lũy (tính đến kỳ này):</span>
                                <strong class="text-primary"><?= $group['tc_tich_luy_luy_tien'] ?> / <?= $sv['Tong_tin_chi'] ?></strong>
                            </div>
                        </div>
                        <div class="col-md-6 ps-md-4">
                            <div class="d-flex justify-content-between py-1 border-bottom">
                                <span class="text-secondary">Điểm trung bình học kỳ (Hệ 4):</span>
                                <strong class="text-primary">
                                    <?= $group['gpa_hk'] !== null ? number_format($group['gpa_hk'], 2) : 'Chưa tổng kết' ?>
                                </strong>
                            </div>
                            <div class="d-flex justify-content-between py-1 border-bottom">
                                <span class="text-secondary">Điểm trung bình tích lũy (Hệ 4):</span>
                                <strong class="text-success">
                                    <?= $group['cpa_luy_tien'] !== null ? number_format($group['cpa_luy_tien'], 2) : 'Chưa tổng kết' ?>
                                </strong>
                            </div>
                            <div class="d-flex justify-content-between py-1">
                                <span class="text-secondary">Ghi chú ký hiệu:</span>
                                <span class="text-muted">Dấu (<strong>*</strong>) là học phần được tính vào Tín chỉ tích lũy</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php require_once 'includes/footer.php'; ?>