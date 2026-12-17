<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';

$user = requireRole(['QUAN_TRI_DAO_TAO']);

$studySem = getCurrentStudySemester($pdo);
$regSem   = getActiveRegistrationSemester($pdo);

$studyNH = $studySem['Ma_nam_hoc'] ?? '';
$studyHK = $studySem['Ma_HK'] ?? '';
$regNH   = $regSem['Ma_nam_hoc'] ?? '';
$regHK   = $regSem['Ma_HK'] ?? '';

// 1. Thống kê tổng quan sinh viên & cán bộ
$svSummary = $pdo->query("
    SELECT COUNT(*) AS tong,
           SUM(Trang_thai_hoc = 'Dang_hoc') AS dang_hoc,
           SUM(Trang_thai_hoc = 'Canh_bao') AS canh_bao,
           SUM(Trang_thai_hoc = 'Bao_luu') AS bao_luu,
           SUM(Trang_thai_hoc = 'Tot_nghiep') AS tot_nghiep
    FROM SINH_VIEN
")->fetch();

$cbTotal = (int)$pdo->query("SELECT COUNT(*) FROM CAN_BO")->fetchColumn();
$gvTotal = (int)$pdo->query("SELECT COUNT(*) FROM PHAN_QUYEN WHERE Ma_vai_tro = 'GIANG_VIEN'")->fetchColumn();
$cvTotal = (int)$pdo->query("SELECT COUNT(*) FROM PHAN_QUYEN WHERE Ma_vai_tro = 'CO_VAN_HOC_TAP'")->fetchColumn();
$qtTotal = (int)$pdo->query("SELECT COUNT(*) FROM PHAN_QUYEN WHERE Ma_vai_tro = 'QUAN_TRI_DAO_TAO'")->fetchColumn();

// 2. Thống kê nhu cầu KHHT & lớp đã mở của học kỳ đang mở ĐKHP
$regDemandStats = ['tong_mon' => 0, 'du_nguong' => 0, 'duoi_nguong' => 0, 'tong_luot_khht' => 0];
$regClassStats  = ['da_mo' => 0, 'da_huy' => 0, 'luot_dk' => 0, 'chua_mo_du_nguong' => 0];

if ($regNH !== '' && $regHK !== '') {
    $stmtD = $pdo->prepare("
        SELECT COUNT(*) AS tong_mon,
               COALESCE(SUM(t.so_sv >= 15), 0) AS du_nguong,
               COALESCE(SUM(t.so_sv < 15), 0) AS duoi_nguong,
               COALESCE(SUM(t.so_sv), 0) AS tong_luot_khht
        FROM (
            SELECT ct.Ma_mon, COUNT(DISTINCT kh.Ma_SV) AS so_sv
            FROM CHI_TIET_KHHT ct
            JOIN KE_HOACH_HOC_TAP kh ON ct.Ma_KH = kh.Ma_KH
            WHERE ct.Ma_nam_hoc = :nh AND ct.Ma_HK = :hk
            GROUP BY ct.Ma_mon
        ) t
    ");
    $stmtD->execute(['nh' => $regNH, 'hk' => $regHK]);
    $regDemandStats = $stmtD->fetch() ?: $regDemandStats;

    $stmtC = $pdo->prepare("
        SELECT COALESCE(SUM(Trang_thai_lop IN ('Dang_mo', 'Day', 'Da_chot_diem')), 0) AS da_mo,
               COALESCE(SUM(Trang_thai_lop = 'Da_huy'), 0) AS da_huy
        FROM LOP_HOC_PHAN
        WHERE Ma_nam_hoc = :nh AND Ma_HK = :hk
    ");
    $stmtC->execute(['nh' => $regNH, 'hk' => $regHK]);
    $cRow = $stmtC->fetch();
    if ($cRow) {
        $regClassStats['da_mo'] = (int)$cRow['da_mo'];
        $regClassStats['da_huy'] = (int)$cRow['da_huy'];
    }

    // Đếm chính xác số học phần khác nhau đủ điều kiện mở (>= 15 SV với lớp thường, >= 1 SV với hướng dẫn cá nhân không xếp TKB) nhưng chưa có lớp mở nào
    $stmtUnopened = $pdo->prepare("
        SELECT COUNT(DISTINCT d.Ma_mon)
        FROM (
            SELECT ct.Ma_mon
            FROM CHI_TIET_KHHT ct
            JOIN KE_HOACH_HOC_TAP kh ON ct.Ma_KH = kh.Ma_KH
            JOIN MON_HOC m ON ct.Ma_mon = m.Ma_mon
            WHERE ct.Ma_nam_hoc = :nh1 AND ct.Ma_HK = :hk1
              AND m.Trang_thai_mon = 'Dang_giang_day'
            GROUP BY ct.Ma_mon, m.Khong_xep_TKB, m.Ten_mon
            HAVING COUNT(DISTINCT kh.Ma_SV) >= CASE
                WHEN m.Khong_xep_TKB = 1 OR m.Ten_mon LIKE '%Niên luận%' OR m.Ten_mon LIKE '%Luận văn%' OR m.Ten_mon LIKE '%Tiểu luận%' THEN 1
                ELSE 15
            END
        ) d
        WHERE NOT EXISTS (
            SELECT 1
            FROM LOP_HOC_PHAN l
            WHERE l.Ma_nam_hoc = :nh2 AND l.Ma_HK = :hk2
              AND l.Ma_mon = d.Ma_mon
              AND l.Trang_thai_lop IN ('Dang_mo', 'Day', 'Da_chot_diem')
        )
    ");
    $stmtUnopened->execute(['nh1' => $regNH, 'hk1' => $regHK, 'nh2' => $regNH, 'hk2' => $regHK]);
    $regClassStats['chua_mo_du_nguong'] = (int)$stmtUnopened->fetchColumn();

    $stmtRegCount = $pdo->prepare("
        SELECT COUNT(*)
        FROM CHI_TIET_DANG_KY ct
        JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
        WHERE l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk AND ct.Trang_thai_DK = 'Da_dang_ky'
    ");
    $stmtRegCount->execute(['nh' => $regNH, 'hk' => $regHK]);
    $regClassStats['luot_dk'] = (int)$stmtRegCount->fetchColumn();
}

// Thống kê kỳ đang học (HK1 2026-2027)
$studyClassCount = 0;
$studyEnrollCount = 0;
if ($studyNH !== '' && $studyHK !== '') {
    $st1 = $pdo->prepare("SELECT COUNT(*) FROM LOP_HOC_PHAN WHERE Ma_nam_hoc = :nh AND Ma_HK = :hk AND Trang_thai_lop <> 'Da_huy'");
    $st1->execute(['nh' => $studyNH, 'hk' => $studyHK]);
    $studyClassCount = (int)$st1->fetchColumn();

    $st2 = $pdo->prepare("
        SELECT COUNT(*)
        FROM CHI_TIET_DANG_KY ct
        JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
        WHERE l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk AND ct.Trang_thai_DK = 'Da_dang_ky'
    ");
    $st2->execute(['nh' => $studyNH, 'hk' => $studyHK]);
    $studyEnrollCount = (int)$st2->fetchColumn();
}

// 3. Phân bố sinh viên theo 6 khóa K47..K52
$svByKhoa = $pdo->query("
    SELECT k.Ma_khoa, k.Nam_tuyen_sinh,
           COUNT(sv.Ma_SV) AS tong,
           COALESCE(SUM(sv.Trang_thai_hoc = 'Dang_hoc'), 0) AS dang_hoc,
           COALESCE(SUM(sv.Trang_thai_hoc = 'Canh_bao'), 0) AS canh_bao,
           COALESCE(SUM(sv.Trang_thai_hoc = 'Bao_luu'), 0) AS bao_luu,
           COALESCE(SUM(sv.Trang_thai_hoc = 'Tot_nghiep'), 0) AS tot_nghiep
    FROM KHOA_HOC k
    LEFT JOIN SINH_VIEN sv ON k.Ma_khoa = sv.Ma_khoa
    GROUP BY k.Ma_khoa, k.Nam_tuyen_sinh
    ORDER BY k.Nam_tuyen_sinh ASC
")->fetchAll();

// 4. Trạng thái thời gian thực các đợt học vụ
$dotList = $pdo->query("
    SELECT d.*, nh.Ten_nam_hoc, hk.Ten_HK,
           CASE
               WHEN d.Trang_thai = 'Mo' AND NOW() BETWEEN d.Thoi_gian_bat_dau AND d.Thoi_gian_ket_thuc THEN 'OPEN'
               WHEN d.Trang_thai = 'Mo' AND NOW() < d.Thoi_gian_bat_dau THEN 'UPCOMING'
               ELSE 'CLOSED'
           END AS Trang_thai_thuc_te
    FROM DOT_HOC_VU d
    JOIN NAM_HOC nh ON d.Ma_nam_hoc = nh.Ma_nam_hoc
    JOIN HOC_KY hk ON d.Ma_HK = hk.Ma_HK
    ORDER BY FIELD(Trang_thai_thuc_te, 'OPEN', 'UPCOMING', 'CLOSED'), d.Thoi_gian_bat_dau ASC
")->fetchAll();

// 5. Cảnh báo lớp đang mở có sĩ số thấp hơn ngưỡng tối thiểu (giới hạn tối đa 10 lớp ưu tiên)
$lowClassTotal = (int)$pdo->query("
    SELECT COUNT(*)
    FROM LOP_HOC_PHAN
    WHERE Trang_thai_lop = 'Dang_mo'
      AND Si_so_hien_tai < Si_so_toi_thieu
")->fetchColumn();

$lowClassAlert = $pdo->query("
    SELECT l.Ma_lop, l.Ma_nhom, l.Ma_mon, m.Ten_mon, m.So_tin_chi,
           l.Ma_nam_hoc, nh.Ten_nam_hoc, l.Ma_HK, hk.Ten_HK,
           l.Si_so_hien_tai, l.Si_so_toi_thieu, l.Si_so_toi_da, l.Trang_thai_lop,
           dv.Ten_DV
    FROM LOP_HOC_PHAN l
    JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
    JOIN NAM_HOC nh ON l.Ma_nam_hoc = nh.Ma_nam_hoc
    JOIN HOC_KY hk ON l.Ma_HK = hk.Ma_HK
    LEFT JOIN DON_VI dv ON m.Ma_DV_quan_ly = dv.Ma_DV
    WHERE l.Trang_thai_lop = 'Dang_mo'
      AND l.Si_so_hien_tai < l.Si_so_toi_thieu
    ORDER BY l.Ma_nam_hoc DESC, l.Ma_HK DESC, l.Si_so_hien_tai ASC
    LIMIT 10
")->fetchAll();

$isRegPeriodOpen = false;
if ($regNH !== '' && $regHK !== '') {
    $regCheck = isPeriodOpen($pdo, 'DANG_KY_HOC_PHAN', $regNH, $regHK);
    $isRegPeriodOpen = !empty($regCheck['is_open']);
}

$lowAlertTargetTerm = !empty($lowClassAlert)
    ? ($lowClassAlert[0]['Ma_nam_hoc'] . '|' . $lowClassAlert[0]['Ma_HK'])
    : ($regNH !== '' && $regHK !== '' ? ($regNH . '|' . $regHK) : '');
$lowAlertManageUrl = appUrl('quan_tri/mo_lop.php?tab=da_mo' . ($lowAlertTargetTerm !== '' ? '&term=' . urlencode($lowAlertTargetTerm) : ''));

$loaiDotLabels = [
    'LAP_KHHT'         => 'Lập / Điều chỉnh KHHT',
    'DANG_KY_HOC_PHAN' => 'Đăng ký học phần',
    'RUT_HOC_PHAN'     => 'Rút học phần',
    'NHAP_DIEM'        => 'Nhập điểm học phần',
];

renderLayoutHeader($pdo, 'quan_tri', 'Tổng quan Quản trị Đào tạo', 'index');
?>

<section class="ctu-section">
    <div class="ctu-section-head">
        <h1 class="ctu-section-title">Tổng quan vận hành đào tạo</h1>
        <span class="ctu-section-sub">
            Thời gian máy chủ: <strong><?= date('H:i · d/m/Y') ?></strong>
        </span>
    </div>

    <!-- Thông tin 2 học kỳ vận hành song song (động theo đồng hồ máy chủ) -->
    <table class="ctu-info-table mb-3">
        <tbody>
            <tr>
                <th>Học kỳ đang học &amp; nhập điểm</th>
                <td class="num">
                    <?php if ($studySem): ?>
                        <strong style="color: var(--ctu-primary);"><?= e($studySem['Ten_HK']) ?> &mdash; Năm học <?= e($studySem['Ten_nam_hoc']) ?></strong>
                        <span class="text-secondary ms-2">(<?= date('d/m/Y', strtotime($studySem['Ngay_bat_dau'])) ?> &ndash; <?= date('d/m/Y', strtotime($studySem['Ngay_ket_thuc'])) ?>)</span>
                        <span class="ms-2">&middot; <strong><?= $studyClassCount ?></strong> lớp đang giảng dạy &middot; <strong><?= number_format($studyEnrollCount) ?></strong> lượt học</span>
                    <?php else: ?>
                        <span class="text-secondary">Chưa xác định</span>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <th>Học kỳ đang mở đăng ký học phần</th>
                <td class="num">
                    <?php if ($regSem): ?>
                        <strong style="color: var(--ctu-primary);"><?= e($regSem['Ten_HK']) ?> &mdash; Năm học <?= e($regSem['Ten_nam_hoc']) ?></strong>
                        <span class="text-secondary ms-2">(<?= date('d/m/Y', strtotime($regSem['Ngay_bat_dau'])) ?> &ndash; <?= date('d/m/Y', strtotime($regSem['Ngay_ket_thuc'])) ?>)</span>
                        <span class="ms-2">
                            <a href="<?= e(appUrl('quan_tri/mo_lop.php')) ?>" class="ctu-btn ctu-btn--primary ctu-btn--sm ms-1">
                                Duyệt mở lớp từ KHHT
                            </a>
                        </span>
                    <?php else: ?>
                        <span class="text-secondary">Chưa có đợt ĐKHP</span>
                    <?php endif; ?>
                </td>
            </tr>
        </tbody>
    </table>

    <!-- Dải chỉ số thời gian thực -->
    <div class="ctu-metrics">
        <div class="ctu-metric">
            <div class="ctu-metric-label">Sinh viên toàn trường</div>
            <div class="ctu-metric-value ctu-metric-value--blue"><?= (int)$svSummary['tong'] ?></div>
            <div class="ctu-metric-note">
                Đang học: <?= (int)$svSummary['dang_hoc'] ?> &middot; Cảnh báo: <?= (int)$svSummary['canh_bao'] ?> &middot; Bảo lưu: <?= (int)$svSummary['bao_luu'] ?> &middot; Tốt nghiệp: <?= (int)$svSummary['tot_nghiep'] ?>
            </div>
        </div>
        <div class="ctu-metric">
            <div class="ctu-metric-label">Cán bộ &amp; Giảng viên</div>
            <div class="ctu-metric-value"><?= $cbTotal ?></div>
            <div class="ctu-metric-note">
                GV: <?= $gvTotal ?> &middot; Cố vấn HT: <?= $cvTotal ?> &middot; Quản trị: <?= $qtTotal ?>
            </div>
        </div>
        <div class="ctu-metric">
            <div class="ctu-metric-label">Nhu cầu KHHT &mdash; <?= e($regHK . ' ' . ($regSem['Ten_nam_hoc'] ?? '')) ?></div>
            <div class="ctu-metric-value ctu-metric-value--blue"><?= (int)$regDemandStats['tong_mon'] ?> môn</div>
            <div class="ctu-metric-note">
                Đủ ngưỡng &ge;15 SV: <?= (int)$regDemandStats['du_nguong'] ?> &middot; Dưới 15 SV: <?= (int)$regDemandStats['duoi_nguong'] ?>
            </div>
        </div>
        <div class="ctu-metric">
            <div class="ctu-metric-label">Lớp mở kỳ ĐKHP &mdash; <?= e($regHK . ' ' . ($regSem['Ten_nam_hoc'] ?? '')) ?></div>
            <div class="ctu-metric-value <?= $regClassStats['da_mo'] === 0 ? 'ctu-metric-value--danger' : 'ctu-metric-value--blue' ?>">
                <?= $regClassStats['da_mo'] ?> lớp
            </div>
            <div class="ctu-metric-note">
                Chưa mở: <?= (int)$regClassStats['chua_mo_du_nguong'] ?> môn đủ ngưỡng &middot; ĐK: <?= $regClassStats['luot_dk'] ?> lượt
            </div>
        </div>
    </div>
</section>

<section class="ctu-section">
    <div class="ctu-section-head">
        <h2 class="ctu-section-title">Trạng thái các đợt học vụ theo thời gian thực</h2>
        <a href="<?= e(appUrl('quan_tri/dot_hoc_vu.php')) ?>" class="ctu-btn ctu-btn--secondary ctu-btn--sm">Cấu hình đợt học vụ</a>
    </div>

    <div class="ctu-table-wrap">
        <table class="ctu-table">
            <thead>
                <tr>
                    <th style="width: 190px;">Loại đợt</th>
                    <th>Tên đợt học vụ</th>
                    <th class="text-center" style="width: 135px;">Học kỳ / Năm học</th>
                    <th class="text-center" style="width: 150px;">Khóa áp dụng</th>
                    <th class="text-center" style="width: 145px;">Bắt đầu</th>
                    <th class="text-center" style="width: 145px;">Kết thúc</th>
                    <th class="text-center" style="width: 118px;">Trạng thái thực</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($dotList as $d): ?>
                    <tr>
                        <td class="fw-semibold"><?= e($loaiDotLabels[$d['Loai_dot']] ?? $d['Loai_dot']) ?></td>
                        <td><?= e($d['Ten_dot']) ?></td>
                        <td class="text-center num"><?= e($d['Ma_HK'] . ' · ' . $d['Ten_nam_hoc']) ?></td>
                        <td class="text-center num"><?= e(formatKhoaApDung($d['Khoa_ap_dung'])) ?></td>
                        <td class="text-center num"><?= date('H:i d/m/Y', strtotime($d['Thoi_gian_bat_dau'])) ?></td>
                        <td class="text-center num"><?= date('H:i d/m/Y', strtotime($d['Thoi_gian_ket_thuc'])) ?></td>
                        <td class="text-center">
                            <?php if ($d['Trang_thai_thuc_te'] === 'OPEN'): ?>
                                <span class="ctu-tag ctu-tag--success">Đang mở</span>
                            <?php elseif ($d['Trang_thai_thuc_te'] === 'UPCOMING'): ?>
                                <span class="ctu-tag ctu-tag--warning">Chưa tới hạn</span>
                            <?php else: ?>
                                <span class="ctu-tag ctu-tag--neutral">Đã đóng</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="ctu-section">
    <div class="ctu-section-head">
        <h2 class="ctu-section-title">Thống kê sinh viên theo khóa tuyển sinh</h2>
        <a href="<?= e(appUrl('quan_tri/nguoi_dung.php')) ?>" class="ctu-btn ctu-btn--secondary ctu-btn--sm">Quản lý sinh viên</a>
    </div>

    <div class="ctu-table-wrap">
        <table class="ctu-table">
            <thead>
                <tr>
                    <th class="text-center" style="width: 90px;">Khóa</th>
                    <th class="text-center" style="width: 130px;">Năm tuyển sinh</th>
                    <th class="text-end" style="width: 120px;">Tổng SV</th>
                    <th class="text-end" style="width: 130px;">Đang học</th>
                    <th class="text-end" style="width: 130px;">Cảnh báo HV</th>
                    <th class="text-end" style="width: 130px;">Bảo lưu</th>
                    <th class="text-end" style="width: 130px;">Đã tốt nghiệp</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($svByKhoa as $row): ?>
                    <tr>
                        <td class="text-center code"><?= e($row['Ma_khoa']) ?></td>
                        <td class="text-center num"><?= (int)$row['Nam_tuyen_sinh'] ?></td>
                        <td class="text-end num fw-bold"><?= (int)$row['tong'] ?></td>
                        <td class="text-end num"><?= (int)$row['dang_hoc'] ?></td>
                        <td class="text-end num <?= (int)$row['canh_bao'] > 0 ? 'text-danger fw-semibold' : '' ?>"><?= (int)$row['canh_bao'] ?></td>
                        <td class="text-end num"><?= (int)$row['bao_luu'] ?></td>
                        <td class="text-end num"><?= (int)$row['tot_nghiep'] ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="2" class="text-end">Tổng toàn Trường CNTT&amp;TT</td>
                    <td class="text-end num"><?= (int)$svSummary['tong'] ?></td>
                    <td class="text-end num"><?= (int)$svSummary['dang_hoc'] ?></td>
                    <td class="text-end num"><?= (int)$svSummary['canh_bao'] ?></td>
                    <td class="text-end num"><?= (int)$svSummary['bao_luu'] ?></td>
                    <td class="text-end num"><?= (int)$svSummary['tot_nghiep'] ?></td>
                </tr>
            </tfoot>
        </table>
    </div>
</section>

<section class="ctu-section">
    <div class="ctu-section-head">
        <h2 class="ctu-section-title">Cảnh báo lớp học phần đang mở dưới ngưỡng sĩ số tối thiểu</h2>
        <a href="<?= e($lowAlertManageUrl) ?>" class="ctu-btn ctu-btn--secondary ctu-btn--sm">
            Xem toàn bộ tại Quản lý lớp
        </a>
    </div>

    <?php if (empty($lowClassAlert)): ?>
        <div class="ctu-alert ctu-alert--info mb-0">
            <span>Hiện không có lớp học phần đang mở nào dưới ngưỡng sĩ số tối thiểu.</span>
        </div>
    <?php else: ?>
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2 small text-secondary">
            <span>
                Đang hiển thị <strong class="num text-dark"><?= count($lowClassAlert) ?> / <?= $lowClassTotal ?></strong> lớp dưới ngưỡng tối thiểu<?php if ($isRegPeriodOpen && $regSem): ?> &mdash; lưu ý đợt ĐKHP <strong><?= e($regHK . ' ' . $regSem['Ten_nam_hoc']) ?></strong> vẫn đang mở<?php endif; ?>.
            </span>
            <?php if ($lowClassTotal > count($lowClassAlert)): ?>
                <span class="num">Còn <strong><?= $lowClassTotal - count($lowClassAlert) ?></strong> lớp khác cần theo dõi</span>
            <?php endif; ?>
        </div>

        <div class="ctu-table-wrap">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th style="width: 115px;">Mã lớp</th>
                        <th style="width: 90px;">Mã HP</th>
                        <th>Tên học phần</th>
                        <th style="width: 190px;">Khoa quản lý</th>
                        <th class="text-center" style="width: 130px;">Học kỳ</th>
                        <th class="text-center" style="width: 120px;">Sĩ số / Tối đa</th>
                        <th class="text-center" style="width: 95px;">Tối thiểu</th>
                        <th class="text-center" style="width: 110px;">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($lowClassAlert as $lc): ?>
                        <tr class="row-warning">
                            <td class="code"><?= e($lc['Ma_lop']) ?></td>
                            <td class="num fw-semibold"><?= e($lc['Ma_mon']) ?></td>
                            <td><?= e($lc['Ten_mon']) ?></td>
                            <td><?= e($lc['Ten_DV'] ?? 'Đại cương') ?></td>
                            <td class="text-center num"><?= e($lc['Ma_HK'] . ' · ' . $lc['Ten_nam_hoc']) ?></td>
                            <td class="text-center num fw-bold text-danger">
                                <?= (int)$lc['Si_so_hien_tai'] ?> / <?= (int)$lc['Si_so_toi_da'] ?>
                            </td>
                            <td class="text-center num"><?= (int)$lc['Si_so_toi_thieu'] ?></td>
                            <td class="text-center">
                                <a class="ctu-btn ctu-btn--secondary ctu-btn--sm"
                                   href="<?= e(appUrl('quan_tri/mo_lop.php?tab=da_mo&term=' . urlencode($lc['Ma_nam_hoc'] . '|' . $lc['Ma_HK']) . '&q=' . urlencode($lc['Ma_mon']))) ?>">
                                    Xử lý
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php renderLayoutFooter(); ?>
