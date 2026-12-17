<?php
$page_title = "Quản lý Lớp dạy & Cố vấn";
require_once 'includes/header.php';

if ($role !== 'giangvien') {
    header("Location: index.php");
    exit;
}

$ma_gv = $_SESSION['user_id'];
$gv = $_SESSION['user_data'];

$success_msg = '';
$error_msg = '';

// Xử lý cập nhật điểm cho sinh viên trong lớp dạy
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'cap_nhat_diem') {
    $ma_lop = trim($_POST['ma_lop'] ?? '');
    $ma_sv = trim($_POST['ma_sv'] ?? '');
    $diem_tk = trim($_POST['diem_tong_ket'] ?? '');

    if ($ma_lop === '' || $ma_sv === '') {
        $error_msg = "Dữ liệu mã lớp hoặc mã sinh viên không hợp lệ!";
    } else {
        try {
            $diem_val = ($diem_tk === '') ? null : floatval($diem_tk);
            
            // Xác định trạng thái qua môn dựa trên điểm 10 (>= 4.0 là Đạt, < 4.0 là Không đạt, null là Đang học)
            $trang_thai = 'Đang học';
            if ($diem_val !== null) {
                $trang_thai = ($diem_val >= 4.0) ? 'Đạt' : 'Không đạt';
            }

            // Tìm mã phiếu đăng ký của sinh viên này trong lớp
            $stmtP = $pdo->prepare("
                SELECT ct.Ma_phieu 
                FROM CHI_TIET_DANG_KY ct
                JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
                WHERE dk.Ma_SV = :masv AND ct.Ma_lop = :malop
            ");
            $stmtP->execute(['masv' => $ma_sv, 'malop' => $ma_lop]);
            $phieu = $stmtP->fetch();

            if ($phieu) {
                $stmtUp = $pdo->prepare("
                    UPDATE CHI_TIET_DANG_KY 
                    SET Diem_tong_ket = :diem, Trang_thai_qua_mon = :tt 
                    WHERE Ma_phieu = :maphieu AND Ma_lop = :malop
                ");
                $stmtUp->execute([
                    'diem' => $diem_val,
                    'tt' => $trang_thai,
                    'maphieu' => $phieu['Ma_phieu'],
                    'malop' => $ma_lop
                ]);
                $success_msg = "Cập nhật điểm thành công cho sinh viên [{$ma_sv}]!";
            } else {
                $error_msg = "Không tìm thấy phiếu đăng ký của sinh viên [{$ma_sv}] trong lớp [{$ma_lop}]!";
            }
        } catch (Exception $e) {
            $error_msg = "Lỗi CSDL khi cập nhật điểm: " . $e->getMessage();
        }
    }
}

// 1. Lấy danh sách các lớp học phần mà giảng viên này giảng dạy trong học kỳ hiện tại (NH2627 - HK1)
$stmtLopDay = $pdo->prepare("
    SELECT l.*, m.Ten_mon, m.So_tin_chi, p.Ma_phong, h.Ma_thu, h.Ma_tiet, h.So_tiet
    FROM GIANG_DAY gd
    JOIN LOP_HOC_PHAN l ON gd.Ma_lop = l.Ma_lop
    JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
    LEFT JOIN HOC h ON l.Ma_lop = h.Ma_lop
    LEFT JOIN PHONG_HOC p ON h.Ma_phong = p.Ma_phong
    WHERE gd.Ma_GV = :magv AND l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk
    ORDER BY l.Ma_lop ASC
");
$stmtLopDay->execute(['magv' => $ma_gv, 'nh' => CURRENT_NAM_HOC, 'hk' => CURRENT_HOC_KY]);
$ds_lop_day = $stmtLopDay->fetchAll();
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

<!-- THÔNG TIN HỒ SƠ GIẢNG VIÊN -->
<div class="card card-ctu mb-4">
    <div class="card-header-ctu">
        <i class="fa-solid fa-chalkboard-user me-2"></i> HỒ SƠ GIẢNG VIÊN / CỐ VẤN HỌC TẬP
    </div>
    <div class="card-body p-4">
        <div class="row align-items-center">
            <div class="col-md-9">
                <h4 class="fw-bold text-primary mb-2">
                    <?= htmlspecialchars($gv['Hoc_ham_hoc_vi']) ?>. <?= htmlspecialchars($gv['Ho_ten_GV']) ?>
                </h4>
                <p class="mb-1 text-secondary"><strong>Mã số cán bộ (MSCB):</strong> <?= htmlspecialchars($gv['Ma_GV']) ?></p>
                <p class="mb-1 text-secondary"><strong>Bộ môn quản lý:</strong> <?= htmlspecialchars($gv['Ten_BM']) ?></p>
                <p class="mb-0 text-secondary"><strong>Email liên hệ:</strong> <?= htmlspecialchars($gv['Email']) ?> | <strong>SĐT:</strong> <?= htmlspecialchars($gv['SDT']) ?></p>
            </div>
            <div class="col-md-3 text-md-end mt-3 mt-md-0">
                <span class="badge bg-primary px-3 py-2 fs-6">Học kỳ <?= formatHocKy(CURRENT_HOC_KY) ?> • <?= formatNamHoc(CURRENT_NAM_HOC) ?></span>
            </div>
        </div>
    </div>
</div>

<!-- DANH SÁCH LỚP HỌC PHẦN GIẢNG DẠY TRONG KỲ -->
<div class="card card-ctu mb-4">
    <div class="card-header-ctu">
        <i class="fa-solid fa-list-check me-2"></i> DANH SÁCH LỚP HỌC PHẦN PHỤ TRÁCH GIẢNG DẠY TRONG KỲ
    </div>
    <div class="card-body p-0">
        <?php if (empty($ds_lop_day)): ?>
            <div class="p-4 text-center text-secondary">
                Trong học kỳ hiện tại (Học kỳ <?= formatHocKy(CURRENT_HOC_KY) ?> - Năm học <?= formatNamHoc(CURRENT_NAM_HOC) ?>), bạn chưa được phân công giảng dạy lớp học phần nào.
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-bordered table-hover table-ctu mb-0 align-middle text-center">
                    <thead>
                        <tr>
                            <th style="width: 50px;">STT</th>
                            <th style="width: 110px;">Mã lớp</th>
                            <th style="width: 100px;">Mã HP</th>
                            <th class="text-start">Tên học phần</th>
                            <th style="width: 60px;">TC</th>
                            <th class="text-start" style="width: 200px;">Lịch học & Phòng</th>
                            <th style="width: 110px;">Sĩ số lớp</th>
                            <th style="width: 140px;">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ds_lop_day as $idx => $ld): ?>
                            <tr>
                                <td class="fw-bold"><?= $idx + 1 ?></td>
                                <td class="fw-bold text-primary"><?= htmlspecialchars($ld['Ma_lop']) ?></td>
                                <td class="fw-semibold"><?= htmlspecialchars($ld['Ma_mon']) ?></td>
                                <td class="text-start fw-medium"><?= htmlspecialchars($ld['Ten_mon']) ?></td>
                                <td><?= intval($ld['So_tin_chi']) ?></td>
                                <td class="text-start small">
                                    <?php if (!empty($ld['Ma_thu'])): ?>
                                        <strong><?= $ld['Ma_thu'] ?></strong>, Tiết <?= intval($ld['Ma_tiet']) ?> (<?= intval($ld['So_tiet']) ?> tiết)<br>
                                        <span class="text-muted">Phòng: <?= htmlspecialchars($ld['Ma_phong']) ?></span>
                                    <?php else: ?>
                                        Chưa xếp lịch
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge bg-info text-dark px-2 py-1">
                                        <?= intval($ld['Si_so_hien_tai']) ?> / <?= intval($ld['Si_so_toi_da']) ?>
                                    </span>
                                </td>
                                <td>
                                    <button type="button" class="btn btn-sm btn-primary px-3 py-1 fw-semibold" 
                                            data-bs-toggle="modal" data-bs-target="#modalDanhSachSV_<?= $ld['Ma_lop'] ?>">
                                        <i class="fa-solid fa-users me-1"></i> Xem danh sách
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- ĐẶT TOÀN BỘ MODAL RA NGOÀI BẢNG ĐỂ ĐẢM BẢO HOẠT ĐỘNG CHUẨN XÁC 100% -->
<?php foreach ($ds_lop_day as $ld): 
    $stmtSVLop = $pdo->prepare("
        SELECT sv.Ma_SV, sv.Ho_ten, sv.Gioi_tinh, sv.Email, sv.SDT, ct.Diem_tong_ket, ct.Trang_thai_qua_mon
        FROM CHI_TIET_DANG_KY ct
        JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
        JOIN SINH_VIEN sv ON dk.Ma_SV = sv.Ma_SV
        WHERE ct.Ma_lop = :malop
        ORDER BY sv.Ma_SV ASC
    ");
    $stmtSVLop->execute(['malop' => $ld['Ma_lop']]);
    $ds_sv_lop = $stmtSVLop->fetchAll();
?>
    <div class="modal fade" id="modalDanhSachSV_<?= $ld['Ma_lop'] ?>" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg">
                <div class="modal-header bg-primary text-white py-3">
                    <h5 class="modal-title fw-bold fs-6 mb-0 text-white">
                        <i class="fa-solid fa-users-rectangle me-2"></i> Danh sách sinh viên lớp [<?= htmlspecialchars($ld['Ma_lop']) ?>] - <?= htmlspecialchars($ld['Ten_mon']) ?>
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <?php if (empty($ds_sv_lop)): ?>
                        <div class="alert alert-info mb-0 text-center">Chưa có sinh viên nào đăng ký vào lớp học phần này.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-bordered table-hover align-middle text-center mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width: 50px;">STT</th>
                                        <th style="width: 100px;">MSSV</th>
                                        <th class="text-start">Họ và tên</th>
                                        <th style="width: 80px;">Giới tính</th>
                                        <th class="text-start">Email sinh viên</th>
                                        <th style="width: 110px;">Điểm tổng kết</th>
                                        <th style="width: 100px;">Kết quả</th>
                                        <th style="width: 110px;">Thao tác</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($ds_sv_lop as $s_idx => $sv_lop): ?>
                                        <tr>
                                            <td class="fw-bold"><?= $s_idx + 1 ?></td>
                                            <td class="fw-semibold text-primary"><?= htmlspecialchars($sv_lop['Ma_SV']) ?></td>
                                            <td class="text-start fw-medium"><?= htmlspecialchars($sv_lop['Ho_ten']) ?></td>
                                            <td><?= htmlspecialchars($sv_lop['Gioi_tinh']) ?></td>
                                            <td class="text-start small"><?= htmlspecialchars($sv_lop['Email']) ?></td>
                                            
                                            <!-- Form cập nhật điểm trực tiếp -->
                                            <form method="POST" action="giang_vien.php">
                                                <input type="hidden" name="action" value="cap_nhat_diem">
                                                <input type="hidden" name="ma_lop" value="<?= htmlspecialchars($ld['Ma_lop']) ?>">
                                                <input type="hidden" name="ma_sv" value="<?= htmlspecialchars($sv_lop['Ma_SV']) ?>">
                                                <td>
                                                    <input type="number" step="0.1" min="0" max="10" name="diem_tong_ket" 
                                                           class="form-control form-control-sm text-center fw-bold" 
                                                           value="<?= $sv_lop['Diem_tong_ket'] !== null ? htmlspecialchars($sv_lop['Diem_tong_ket']) : '' ?>" 
                                                           placeholder="--">
                                                </td>
                                                <td>
                                                    <?php if ($sv_lop['Trang_thai_qua_mon'] === 'Đạt'): ?>
                                                        <span class="badge bg-success">Đạt</span>
                                                    <?php elseif ($sv_lop['Trang_thai_qua_mon'] === 'Không đạt'): ?>
                                                        <span class="badge bg-danger">Không đạt</span>
                                                    <?php else: ?>
                                                        <span class="badge bg-secondary">Đang học</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <button type="submit" class="btn btn-sm btn-primary px-3 py-1 fw-semibold">
                                                        Lưu điểm
                                                    </button>
                                                </td>
                                            </form>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
<?php endforeach; ?>

<?php require_once 'includes/footer.php'; ?>