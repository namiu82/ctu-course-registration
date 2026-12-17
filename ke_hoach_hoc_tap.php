<?php
$page_title = "Kế hoạch học tập";
require_once 'includes/header.php';

if ($role !== 'sinhvien') {
    header("Location: index.php");
    exit;
}

$ma_sv = $_SESSION['user_id'];
$sv = $_SESSION['user_data'];

// 1. Kiểm tra hoặc tự động tạo Kế hoạch học tập (KE_HOACH_HOC_TAP) nếu sinh viên chưa có
$stmtKH = $pdo->prepare("SELECT * FROM KE_HOACH_HOC_TAP WHERE Ma_SV = :ma_sv");
$stmtKH->execute(['ma_sv' => $ma_sv]);
$kh = $stmtKH->fetch();

if (!$kh) {
    $ma_kh = 'KH_' . $ma_sv;
    $stmtInsKH = $pdo->prepare("INSERT INTO KE_HOACH_HOC_TAP (Ma_KH, Thoi_gian_lap, Ma_SV) VALUES (:makh, NOW(), :masv)");
    $stmtInsKH->execute(['makh' => $ma_kh, 'masv' => $ma_sv]);
    $kh = ['Ma_KH' => $ma_kh];
}
$ma_kh = $kh['Ma_KH'];

$success_msg = '';
$error_msg = '';

// 2. Xử lý thêm học phần vào KHHT với ràng buộc chống trùng lặp môn học
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'cap_nhat_khht') {
    $chon_mon = $_POST['chon_mon'] ?? [];
    $nam_hoc_chon = $_POST['nam_hoc_chon'] ?? '';
    $hoc_ky_chon = $_POST['hoc_ky_chon'] ?? '';

    if (empty($chon_mon)) {
        $error_msg = "Vui lòng chọn ít nhất một học phần để thêm vào kế hoạch!";
    } elseif ($nam_hoc_chon === '' || $hoc_ky_chon === '') {
        $error_msg = "Vui lòng chọn đầy đủ Năm học và Học kỳ cần đưa môn học vào!";
    } else {
        try {
            $pdo->beginTransaction();
            
            $stmtCheck = $pdo->prepare("SELECT Ma_mon FROM CHI_TIET_KHHT WHERE Ma_KH = :makh AND Ma_mon = :mamon");
            $stmtAdd = $pdo->prepare("
                INSERT INTO CHI_TIET_KHHT (Ma_KH, Ma_nam_hoc, Ma_HK, Ma_mon) 
                VALUES (:makh, :manh, :mahk, :mamon)
            ");

            $trung_mon = [];
            foreach ($chon_mon as $mamon) {
                $stmtCheck->execute(['makh' => $ma_kh, 'mamon' => $mamon]);
                if ($stmtCheck->fetch()) {
                    $trung_mon[] = $mamon;
                } else {
                    $stmtAdd->execute([
                        'makh' => $ma_kh,
                        'manh' => $nam_hoc_chon,
                        'mahk' => $hoc_ky_chon,
                        'mamon' => $mamon
                    ]);
                }
            }
            
            $pdo->commit();
            
            if (!empty($trung_mon)) {
                $success_msg = "Cập nhật thành công! Lưu ý các học phần sau đã có trong KHHT trước đó nên không thêm trùng: " . implode(', ', $trung_mon);
            } else {
                $success_msg = "Cập nhật kế hoạch học tập thành công!";
            }
        } catch (Exception $e) {
            $pdo->rollBack();
            $error_msg = "Lỗi cập nhật: " . $e->getMessage();
        }
    }
}

// 3. Xử lý xóa môn khỏi KHHT
if (isset($_GET['action']) && $_GET['action'] === 'xoa_mon') {
    $x_nh = $_GET['nh'] ?? '';
    $x_hk = $_GET['hk'] ?? '';
    $x_mm = $_GET['mm'] ?? '';
    if ($x_nh && $x_hk && $x_mm) {
        $stmtDel = $pdo->prepare("DELETE FROM CHI_TIET_KHHT WHERE Ma_KH = :makh AND Ma_nam_hoc = :manh AND Ma_HK = :mahk AND Ma_mon = :mamon");
        $stmtDel->execute(['makh' => $ma_kh, 'manh' => $x_nh, 'mahk' => $x_hk, 'mamon' => $x_mm]);
        header("Location: ke_hoach_hoc_tap.php?tab=chitiet");
        exit;
    }
}

$active_tab = $_GET['tab'] ?? 'tongquan';

// 4. Lấy danh sách 4 năm học theo khóa tuyển sinh của sinh viên
$ds_nam_hoc = getNamHocTheoKhoa($sv['Nam_tuyen_sinh']);

// 5. Thống kê tổng hợp tín chỉ cho 12 học kỳ (4 năm x 3 học kỳ chính thức)
$danh_sach_12_ky = [];
foreach ($ds_nam_hoc as $nh) {
    foreach (['HK1', 'HK2', 'HK3'] as $hk) {
        $stmtTC = $pdo->prepare("
            SELECT COALESCE(SUM(m.So_tin_chi), 0) AS tc_nhap
            FROM CHI_TIET_KHHT ct
            JOIN MON_HOC m ON ct.Ma_mon = m.Ma_mon
            WHERE ct.Ma_KH = :makh AND ct.Ma_nam_hoc = :manh AND ct.Ma_HK = :mahk
        ");
        $stmtTC->execute(['makh' => $ma_kh, 'manh' => $nh, 'mahk' => $hk]);
        $tc_nhap = $stmtTC->fetch()['tc_nhap'];

        $danh_sach_12_ky[] = [
            'Ma_nam_hoc' => $nh,
            'Ma_HK' => $hk,
            'tc_cho_phep' => MAX_TIN_CHI_HK,
            'tc_da_nhap' => $tc_nhap
        ];
    }
}

// Tính tổng tín chỉ đã tích lũy từ bảng điểm chính thức
$stmtTichLuy = $pdo->prepare("
    SELECT COALESCE(SUM(m.So_tin_chi), 0) AS tc_tl
    FROM CHI_TIET_DANG_KY ct
    JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
    JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
    JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
    WHERE dk.Ma_SV = :ma_sv AND ct.Trang_thai_qua_mon = 'Đạt'
");
$stmtTichLuy->execute(['ma_sv' => $ma_sv]);
$tong_tc_tich_luy = $stmtTichLuy->fetch()['tc_tl'];

// 6. Lấy danh sách học phần trong Chương trình đào tạo (CHI_TIET_CTDT)
$search_keyword = trim($_GET['keyword'] ?? '');
$sqlCTDT = "
    SELECT m.Ma_mon, m.Ten_mon, m.So_tin_chi, m.So_tiet_LT, m.So_tiet_TH, ctdt.Bat_buoc
    FROM CHI_TIET_CTDT ctdt
    JOIN MON_HOC m ON ctdt.Ma_mon = m.Ma_mon
    WHERE ctdt.Ma_khoa = :makhoa AND ctdt.Ma_nganh = :manganh
";
$paramsCTDT = ['makhoa' => $sv['Ma_khoa'], 'manganh' => $sv['Ma_nganh']];

if ($search_keyword !== '') {
    $sqlCTDT .= " AND (m.Ma_mon LIKE :kw OR m.Ten_mon LIKE :kw)";
    $paramsCTDT['kw'] = "%$search_keyword%";
}
$sqlCTDT .= " ORDER BY m.Ma_mon ASC";
$stmtCTDT = $pdo->prepare($sqlCTDT);
$stmtCTDT->execute($paramsCTDT);
$ds_ctdt = $stmtCTDT->fetchAll();
?>

<!-- Thanh Menu Tabs phụ cho Kế hoạch học tập -->
<ul class="nav nav-tabs mb-4">
    <li class="nav-item">
        <a class="nav-link fw-semibold <?= $active_tab === 'tongquan' ? 'active' : '' ?>" href="ke_hoach_hoc_tap.php?tab=tongquan">
            <i class="fa-solid fa-table-cells me-1"></i> Xem KHHT toàn khóa
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link fw-semibold <?= $active_tab === 'capnhat' ? 'active' : '' ?>" href="ke_hoach_hoc_tap.php?tab=capnhat">
            <i class="fa-solid fa-circle-plus me-1"></i> Cập nhật học phần phải học
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link fw-semibold <?= $active_tab === 'chitiet' ? 'active' : '' ?>" href="ke_hoach_hoc_tap.php?tab=chitiet">
            <i class="fa-solid fa-list-check me-1"></i> Chi tiết KHHT từng học kỳ
        </a>
    </li>
</ul>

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

<!-- THÔNG TIN TỔNG QUAN HỌC TẬP -->
<div class="card card-ctu mb-4">
    <div class="card-body p-3 bg-white d-flex flex-wrap justify-content-between align-items-center">
        <div>
            <span class="text-secondary small d-block">Thông tin kế hoạch học tập</span>
            <span class="fw-bold text-primary">Tính đến hiện tại: Đã tích lũy <?= $tong_tc_tich_luy ?> tín chỉ / Tổng số <?= $sv['Tong_tin_chi'] ?> tín chỉ</span>
        </div>
        <div class="text-end">
            <div class="fw-bold text-dark"><?= htmlspecialchars($sv['Ho_ten']) ?> (<?= htmlspecialchars($sv['Ma_SV']) ?>)</div>
            <div class="small text-secondary">Ngành: <?= htmlspecialchars($sv['Ten_nganh']) ?> - Khóa: <?= htmlspecialchars($sv['Ma_khoa']) ?></div>
        </div>
    </div>
</div>

<?php if ($active_tab === 'tongquan'): ?>
    <!-- TAB 1: XEM KHHT TOÀN KHÓA -->
    <div class="card card-ctu">
        <div class="card-header-ctu">
            BẢNG TỔNG HỢP KẾ HOẠCH HỌC TẬP TOÀN KHÓA (12 HỌC KỲ)
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-bordered table-hover table-ctu mb-0 align-middle text-center">
                    <thead>
                        <tr>
                            <th style="width: 70px;">Stt</th>
                            <th>Năm học</th>
                            <th style="width: 100px;">Học kỳ</th>
                            <th style="width: 180px;">Số tín chỉ cho phép</th>
                            <th style="width: 180px;">Số tín chỉ đã nhập</th>
                            <th style="width: 150px;">Cải thiện</th>
                            <th>Ghi chú</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($danh_sach_12_ky as $idx => $ky): ?>
                            <tr>
                                <td class="fw-bold"><?= $idx + 1 ?></td>
                                <td class="fw-semibold"><?= formatNamHoc($ky['Ma_nam_hoc']) ?></td>
                                <td><span class="badge bg-secondary">Học kỳ <?= formatHocKy($ky['Ma_HK']) ?></span></td>
                                <td><?= $ky['tc_cho_phep'] ?></td>
                                <td>
                                    <strong class="<?= $ky['tc_da_nhap'] > 0 ? 'text-primary' : 'text-muted' ?>">
                                        <?= $ky['tc_da_nhap'] ?>
                                    </strong>
                                </td>
                                <td>0</td>
                                <td class="text-start text-secondary small">
                                    <?= $ky['tc_da_nhap'] > 0 ? 'Đã phân bổ học phần' : 'Chưa có học phần' ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="p-3 bg-light border-top small text-secondary">
                <em>Chú ý: Số tín chỉ đã nhập đã bao gồm số tín chỉ cải thiện. Sinh viên có thể đăng ký học phần theo kế hoạch mà không cần cố vấn học tập duyệt.</em>
            </div>
        </div>
    </div>

<?php elseif ($active_tab === 'capnhat'): ?>
    <!-- TAB 2: CẬP NHẬT HỌC PHẦN PHẢI HỌC TỪ CTĐT -->
    <div class="card card-ctu">
        <div class="card-header-ctu d-flex justify-content-between align-items-center">
            <span>HỌC PHẦN TRONG CHƯƠNG TRÌNH ĐÀO TẠO NGÀNH <?= mb_strtoupper($sv['Ten_nganh']) ?></span>
            <form method="GET" action="ke_hoach_hoc_tap.php" class="d-flex gap-2">
                <input type="hidden" name="tab" value="capnhat">
                <input type="text" name="keyword" class="form-control form-control-sm" placeholder="Tìm mã hoặc tên HP..." value="<?= htmlspecialchars($search_keyword) ?>">
                <button type="submit" class="btn btn-sm btn-light text-primary fw-bold">Tìm</button>
            </form>
        </div>
        <div class="card-body p-0">
            <form method="POST" action="ke_hoach_hoc_tap.php?tab=capnhat">
                <input type="hidden" name="action" value="cap_nhat_khht">
                
                <div class="p-3 bg-light border-bottom d-flex flex-wrap align-items-center gap-3">
                    <span class="fw-semibold small text-secondary"><i class="fa-solid fa-arrow-right-to-bracket text-primary me-1"></i> Đưa các môn được chọn vào:</span>
                    
                    <div class="d-flex align-items-center gap-2">
                        <label class="small fw-semibold">Năm học:</label>
                        <select name="nam_hoc_chon" class="form-select form-select-sm" style="width: 150px;" required>
                            <option value="">-- Chọn năm --</option>
                            <?php foreach ($ds_nam_hoc as $nh): ?>
                                <option value="<?= $nh ?>"><?= formatNamHoc($nh) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="d-flex align-items-center gap-2">
                        <label class="small fw-semibold">Học kỳ:</label>
                        <select name="hoc_ky_chon" class="form-select form-select-sm" style="width: 110px;" required>
                            <option value="">-- Chọn kỳ --</option>
                            <option value="HK1">Học kỳ 1</option>
                            <option value="HK2">Học kỳ 2</option>
                            <option value="HK3">Học kỳ 3</option>
                        </select>
                    </div>

                    <button type="submit" class="btn btn-sm btn-primary fw-semibold px-4 ms-auto">
                        <i class="fa-solid fa-floppy-disk me-1"></i> Lưu vào KHHT
                    </button>
                </div>

                <div class="table-responsive">
                    <table class="table table-bordered table-hover table-ctu mb-0 align-middle">
                        <thead>
                            <tr class="text-center">
                                <th style="width: 60px;">STT</th>
                                <th style="width: 110px;">Mã HP</th>
                                <th class="text-start">Tên học phần</th>
                                <th style="width: 90px;">Số TC</th>
                                <th style="width: 100px;">Bắt buộc</th>
                                <th style="width: 80px;" title="Chọn đưa vào KHHT">Chọn</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($ds_ctdt)): ?>
                                <tr>
                                    <td colspan="6" class="text-center py-4 text-secondary">Không tìm thấy học phần nào trong chương trình đào tạo.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($ds_ctdt as $idx => $m): ?>
                                    <tr class="text-center">
                                        <td class="fw-bold"><?= $idx + 1 ?></td>
                                        <td class="fw-semibold text-primary"><?= htmlspecialchars($m['Ma_mon']) ?></td>
                                        <td class="text-start fw-medium"><?= htmlspecialchars($m['Ten_mon']) ?></td>
                                        <td><?= $m['So_tin_chi'] ?></td>
                                        <td><?= $m['Bat_buoc'] ? '<i class="fa-solid fa-check text-success"></i>' : '' ?></td>
                                        <td>
                                            <input class="form-check-input" type="checkbox" name="chon_mon[]" value="<?= htmlspecialchars($m['Ma_mon']) ?>" style="transform: scale(1.2);">
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </form>
        </div>
    </div>

<?php else: ?>
    <!-- TAB 3: CHI TIẾT CÁC MÔN ĐÃ LẬP TRONG KHHT THEO TỪNG KỲ -->
    <div class="card card-ctu">
        <div class="card-header-ctu">
            CHI TIẾT DANH SÁCH MÔN HỌC TRONG KẾ HOẠCH HỌC TẬP CÁ NHÂN
        </div>
        <div class="card-body p-4">
            <?php
            $stmtChiTiet = $pdo->prepare("
                SELECT ct.Ma_nam_hoc, ct.Ma_HK, m.Ma_mon, m.Ten_mon, m.So_tin_chi
                FROM CHI_TIET_KHHT ct
                JOIN MON_HOC m ON ct.Ma_mon = m.Ma_mon
                WHERE ct.Ma_KH = :makh
                ORDER BY ct.Ma_nam_hoc ASC, ct.Ma_HK ASC, m.Ma_mon ASC
            ");
            $stmtChiTiet->execute(['makh' => $ma_kh]);
            $ds_chi_tiet = $stmtChiTiet->fetchAll();

            $nhom_khht = [];
            foreach ($ds_chi_tiet as $row) {
                $k = $row['Ma_nam_hoc'] . '|' . $row['Ma_HK'];
                $nhom_khht[$k][] = $row;
            }
            ?>

            <?php if (empty($ds_chi_tiet)): ?>
                <div class="text-center py-5 text-secondary">
                    <i class="fa-regular fa-folder-open fs-1 mb-3 text-muted"></i>
                    <p class="mb-2">Bạn chưa thêm học phần nào vào Kế hoạch học tập.</p>
                    <a href="ke_hoach_hoc_tap.php?tab=capnhat" class="btn btn-sm btn-primary fw-semibold">
                        <i class="fa-solid fa-circle-plus me-1"></i> Cập nhật học phần phải học ngay
                    </a>
                </div>
            <?php else: ?>
                <?php foreach ($nhom_khht as $k => $ds_mon): 
                    list($nh, $hk) = explode('|', $k);
                    $tong_tc_ky = array_sum(array_column($ds_mon, 'So_tin_chi'));
                ?>
                    <div class="card mb-4 border shadow-sm">
                        <div class="card-header bg-light d-flex justify-content-between align-items-center py-2">
                            <span class="fw-bold text-primary">
                                Học kỳ <?= formatHocKy($hk) ?> - Năm học <?= formatNamHoc($nh) ?>
                            </span>
                            <span class="badge bg-primary">Tổng: <?= $tong_tc_ky ?> tín chỉ</span>
                        </div>
                        <div class="card-body p-0">
                            <table class="table table-sm table-hover mb-0 align-middle text-center">
                                <thead>
                                    <tr class="table-secondary small">
                                        <th style="width: 60px;">STT</th>
                                        <th style="width: 110px;">Mã HP</th>
                                        <th class="text-start">Tên học phần</th>
                                        <th style="width: 90px;">Số TC</th>
                                        <th style="width: 90px;">Thao tác</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($ds_mon as $i => $m): ?>
                                        <tr>
                                            <td class="fw-bold"><?= $i + 1 ?></td>
                                            <td class="fw-semibold text-primary"><?= htmlspecialchars($m['Ma_mon']) ?></td>
                                            <td class="text-start"><?= htmlspecialchars($m['Ten_mon']) ?></td>
                                            <td><?= $m['So_tin_chi'] ?></td>
                                            <td>
                                                <a href="ke_hoach_hoc_tap.php?action=xoa_mon&nh=<?= $nh ?>&hk=<?= $hk ?>&mm=<?= $m['Ma_mon'] ?>" 
                                                   class="btn btn-sm btn-outline-danger py-0 px-2" 
                                                   onclick="return confirm('Bạn có chắc muốn xóa môn này khỏi KHHT?');" 
                                                   title="Xóa môn">
                                                    <i class="fa-solid fa-trash-can"></i>
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?php require_once 'includes/footer.php'; ?>