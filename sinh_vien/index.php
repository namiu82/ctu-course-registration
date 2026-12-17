<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';

$user = requireRole(['SINH_VIEN']);
$maSV = $user['username'];

// Hồ sơ sinh viên + lớp chuyên ngành + ngành + khoa + khóa học + cố vấn học tập
$stProfile = $pdo->prepare("
    SELECT sv.*,
           lcn.Ten_lop_CN, lcn.Ma_CB_co_van,
           n.Ten_nganh, n.Khoi_nganh, n.Tong_tin_chi, n.Trinh_do, n.Thoi_gian_dao_tao,
           dv.Ten_DV, dv.Nhom_khoa,
           kh.Nam_tuyen_sinh, kh.Nam_ket_thuc_du_kien,
           cb.Ma_CB AS CV_Ma_CB, cb.Ho_ten AS CV_Ho_ten, cb.Hoc_ham_hoc_vi AS CV_Hoc_ham,
           cb.Email AS CV_Email, cb.SDT AS CV_SDT
    FROM SINH_VIEN sv
    JOIN LOP_CHUYEN_NGANH lcn ON sv.Ma_lop_CN = lcn.Ma_lop_CN
    JOIN NGANH_DAO_TAO n ON sv.Ma_nganh = n.Ma_nganh
    JOIN DON_VI dv ON n.Ma_DV = dv.Ma_DV
    JOIN KHOA_HOC kh ON sv.Ma_khoa = kh.Ma_khoa
    LEFT JOIN CAN_BO cb ON lcn.Ma_CB_co_van = cb.Ma_CB
    WHERE sv.Ma_SV = :ma_sv
    LIMIT 1
");
$stProfile->execute(['ma_sv' => $maSV]);
$sv = $stProfile->fetch();

if (!$sv) {
    renderLayoutHeader($pdo, 'sinh_vien', 'Thông tin cá nhân', 'index');
    echo '<div class="ctu-alert ctu-alert--danger">Không tìm thấy hồ sơ sinh viên trong CSDL.</div>';
    renderLayoutFooter();
    exit;
}

// Tiến độ học tập động từ CSDL
$summary = calculateStudentAcademicSummary($pdo, $maSV);

// Học kỳ đang học (HK1 2026-2027) & học kỳ đang mở ĐKHP (HK2 2026-2027)
$studySem = getCurrentStudySemester($pdo);
$regSem   = getActiveRegistrationSemester($pdo);

$tcDangHoc = 0;
$soMonDangHoc = 0;
if ($studySem) {
    $stCur = $pdo->prepare("
        SELECT COUNT(*) AS so_mon, COALESCE(SUM(m.So_tin_chi), 0) AS tong_tc
        FROM CHI_TIET_DANG_KY ct
        JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
        JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
        JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
        WHERE dk.Ma_SV = :sv
          AND dk.Ma_nam_hoc = :nh AND dk.Ma_HK = :hk
          AND ct.Trang_thai_DK = 'Da_dang_ky'
          AND ct.Trang_thai_qua_mon <> 'Rut_HP'
    ");
    $stCur->execute([
        'sv' => $maSV,
        'nh' => $studySem['Ma_nam_hoc'],
        'hk' => $studySem['Ma_HK'],
    ]);
    $curRow = $stCur->fetch();
    $soMonDangHoc = (int)($curRow['so_mon'] ?? 0);
    $tcDangHoc    = (int)($curRow['tong_tc'] ?? 0);
}

$tcDaDKReg = 0;
$tcChoDKReg = 0;
$soMonDaDKReg = 0;
$regCreditCap = 20;
$dkhpPeriod = ['is_open' => false, 'status' => 'NOT_CONFIGURED', 'message' => ''];
if ($regSem) {
    $rulesReg = getRegistrationRules($pdo, $regSem['Ma_nam_hoc'], $regSem['Ma_HK']);
    $regCreditCap = ($sv['Trang_thai_hoc'] === 'Canh_bao')
        ? (int)$rulesReg['Tin_chi_toi_da_canh_bao']
        : (int)$rulesReg['Tin_chi_toi_da'];

    $dkhpPeriod = isPeriodOpen(
        $pdo,
        'DANG_KY_HOC_PHAN',
        $regSem['Ma_nam_hoc'],
        $regSem['Ma_HK'],
        $sv['Ma_khoa'],
        (int)$sv['Nhom_khoa']
    );

    $stReg = $pdo->prepare("
        SELECT
            SUM(CASE WHEN ct.Trang_thai_DK = 'Da_dang_ky' THEN 1 ELSE 0 END) AS so_mon_dk,
            COALESCE(SUM(CASE WHEN ct.Trang_thai_DK = 'Da_dang_ky' THEN m.So_tin_chi ELSE 0 END), 0) AS tc_dk,
            COALESCE(SUM(CASE WHEN ct.Trang_thai_DK = 'Cho_dang_ky' THEN m.So_tin_chi ELSE 0 END), 0) AS tc_cho
        FROM CHI_TIET_DANG_KY ct
        JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
        JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
        JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
        WHERE dk.Ma_SV = :sv
          AND dk.Ma_nam_hoc = :nh AND dk.Ma_HK = :hk
          AND ct.Trang_thai_DK IN ('Da_dang_ky', 'Cho_dang_ky')
    ");
    $stReg->execute([
        'sv' => $maSV,
        'nh' => $regSem['Ma_nam_hoc'],
        'hk' => $regSem['Ma_HK'],
    ]);
    $regRow = $stReg->fetch();
    $soMonDaDKReg = (int)($regRow['so_mon_dk'] ?? 0);
    $tcDaDKReg    = (int)($regRow['tc_dk'] ?? 0);
    $tcChoDKReg   = (int)($regRow['tc_cho'] ?? 0);
}

// Tổng số tín chỉ trong KHHT cá nhân
$stKhht = $pdo->prepare("
    SELECT COUNT(*) AS so_mon, COALESCE(SUM(m.So_tin_chi), 0) AS tong_tc
    FROM CHI_TIET_KHHT ct
    JOIN KE_HOACH_HOC_TAP kh ON ct.Ma_KH = kh.Ma_KH
    JOIN MON_HOC m ON ct.Ma_mon = m.Ma_mon
    WHERE kh.Ma_SV = :sv
");
$stKhht->execute(['sv' => $maSV]);
$khhtStat = $stKhht->fetch();

// Ghi chú tư vấn học vụ từ Cố vấn học tập (TU_VAN_HOC_VU)
$stAdvising = $pdo->prepare("
    SELECT tv.Ma_tu_van, tv.Noi_dung, tv.Muc_do, tv.Ngay_tao,
           nh.Ten_nam_hoc, hk.Ten_HK,
           cb.Ho_ten AS CB_Ho_ten, cb.Hoc_ham_hoc_vi AS CB_Hoc_ham
    FROM TU_VAN_HOC_VU tv
    JOIN CAN_BO cb ON tv.Ma_CB = cb.Ma_CB
    JOIN NAM_HOC nh ON tv.Ma_nam_hoc = nh.Ma_nam_hoc
    JOIN HOC_KY hk ON tv.Ma_HK = hk.Ma_HK
    WHERE tv.Ma_SV = :sv
    ORDER BY tv.Ngay_tao DESC, tv.Ma_tu_van DESC
    LIMIT 5
");
$stAdvising->execute(['sv' => $maSV]);
$advisingNotes = $stAdvising->fetchAll();

$statusMap = [
    'Dang_hoc'   => ['Đang học',          'ctu-tag--success'],
    'Canh_bao'   => ['Cảnh báo học vụ',   'ctu-tag--danger'],
    'Bao_luu'    => ['Bảo lưu',           'ctu-tag--warning'],
    'Tot_nghiep' => ['Đã tốt nghiệp',     'ctu-tag--info'],
];
$stMeta = $statusMap[$sv['Trang_thai_hoc']] ?? [$sv['Trang_thai_hoc'], 'ctu-tag--neutral'];
$avatarChar = getAvatarInitial($sv['Ho_ten']);

renderLayoutHeader($pdo, 'sinh_vien', 'Thông tin cá nhân', 'index');
?>

<section class="ctu-section">
    <div class="ctu-section-head">
        <h1 class="ctu-section-title">Hồ sơ sinh viên &amp; Tiến độ học tập</h1>
        <span class="ctu-section-sub">
            Lớp chuyên ngành: <strong><?= e($sv['Ma_lop_CN']) ?></strong> &middot; Khóa <strong><?= e($sv['Ma_khoa']) ?></strong>
        </span>
    </div>

    <?php if ($sv['Trang_thai_hoc'] === 'Canh_bao'): ?>
        <div class="ctu-alert ctu-alert--warning">
            <span>
                <strong>Lưu ý học vụ:</strong> Tài khoản hiện ở trạng thái <strong>Cảnh báo học vụ</strong>. Theo quy chế đào tạo Đại học Cần Thơ, định mức đăng ký tối đa mỗi học kỳ là <strong><?= $regCreditCap ?> tín chỉ</strong>. Vui lòng trao đổi với Cố vấn học tập để điều chỉnh KHHT phù hợp.
            </span>
        </div>
    <?php endif; ?>

    <!-- Dải số liệu tiến độ học tập động -->
    <div class="ctu-metrics">
        <div class="ctu-metric">
            <div class="ctu-metric-label">Tín chỉ tích lũy</div>
            <div class="ctu-metric-value ctu-metric-value--blue">
                <?= (int)$summary['tong_tc_tich_luy'] ?> / <?= (int)$summary['tong_tc_chuong_trinh'] ?> TC
            </div>
            <div class="ctu-metric-note">Hoàn thành <?= (int)$summary['phan_tram_hoan_thanh'] ?>% chương trình <?= e($sv['Trinh_do']) ?></div>
        </div>
        <div class="ctu-metric">
            <div class="ctu-metric-label">Điểm trung bình tích lũy</div>
            <div class="ctu-metric-value">
                <?= $summary['cpa_tich_luy'] !== null ? number_format((float)$summary['cpa_tich_luy'], 2) : '—' ?>
                <span style="font-size:0.82rem;font-weight:600;color:var(--ctu-text-secondary);">/ 4.00</span>
            </div>
            <div class="ctu-metric-note">
                Xếp loại: <?= e($summary['xep_loai']) ?> &middot; <?= (int)$summary['tong_tc_tinh_gpa'] ?> TC tính GPA
            </div>
        </div>
        <div class="ctu-metric">
            <div class="ctu-metric-label">Đang học &mdash; <?= $studySem ? e($studySem['Ma_HK'] . ' ' . $studySem['Ten_nam_hoc']) : 'Hiện hành' ?></div>
            <div class="ctu-metric-value"><?= $tcDangHoc ?> TC</div>
            <div class="ctu-metric-note"><?= $soMonDangHoc ?> học phần đang theo học / chờ điểm</div>
        </div>
        <div class="ctu-metric">
            <div class="ctu-metric-label">Đã ĐKHP &mdash; <?= $regSem ? e($regSem['Ma_HK'] . ' ' . $regSem['Ten_nam_hoc']) : 'Kỳ tới' ?></div>
            <div class="ctu-metric-value <?= $tcDaDKReg > 0 ? 'ctu-metric-value--blue' : '' ?>">
                <?= $tcDaDKReg ?> / <?= $regCreditCap ?> TC
            </div>
            <div class="ctu-metric-note">
                <?= $soMonDaDKReg ?> học phần chính thức<?= $tcChoDKReg > 0 ? " · {$tcChoDKReg} TC chờ lưu" : '' ?>
            </div>
        </div>
    </div>

    <div class="ctu-profile-grid">
        <!-- Cột trái: Thông tin hồ sơ sinh viên -->
        <div class="ctu-box">
            <div class="ctu-profile-hero">
                <span class="ctu-avatar--lg" aria-hidden="true"><?= e($avatarChar) ?></span>
                <div>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <h2 class="h6 fw-bold mb-0"><?= e($sv['Ho_ten']) ?></h2>
                        <span class="ctu-tag <?= e($stMeta[1]) ?>"><?= e($stMeta[0]) ?></span>
                    </div>
                    <div class="text-secondary small mt-1 num">
                        MSSV: <strong><?= e($sv['Ma_SV']) ?></strong> &middot; Lớp: <strong><?= e($sv['Ma_lop_CN']) ?></strong> &middot; <?= e($sv['Ten_nganh']) ?>
                    </div>
                </div>
            </div>

            <table class="ctu-info-table">
                <tbody>
                    <tr>
                        <th>Mã số sinh viên</th>
                        <td class="code"><?= e($sv['Ma_SV']) ?></td>
                    </tr>
                    <tr>
                        <th>Họ và tên</th>
                        <td class="fw-semibold"><?= e($sv['Ho_ten']) ?></td>
                    </tr>
                    <tr>
                        <th>Ngày sinh / Giới tính</th>
                        <td class="num"><?= e(date('d/m/Y', strtotime($sv['Ngay_sinh']))) ?> &middot; <?= e($sv['Gioi_tinh']) ?></td>
                    </tr>
                    <tr>
                        <th>Lớp chuyên ngành</th>
                        <td><strong class="num"><?= e($sv['Ma_lop_CN']) ?></strong> &ndash; <?= e($sv['Ten_lop_CN']) ?></td>
                    </tr>
                    <tr>
                        <th>Khóa học</th>
                        <td class="num">
                            <strong><?= e($sv['Ma_khoa']) ?></strong> (<?= (int)$sv['Nam_tuyen_sinh'] ?>&ndash;<?= (int)$sv['Nam_ket_thuc_du_kien'] ?>)
                        </td>
                    </tr>
                    <tr>
                        <th>Ngành đào tạo</th>
                        <td>
                            <?php
                            $maxGradStart = (int)$sv['Nam_tuyen_sinh'] + 8;
                            $maxGradEnd   = (int)$sv['Nam_tuyen_sinh'] + 9;
                            ?>
                            <strong><?= e($sv['Ten_nganh']) ?></strong> &middot; Mã ngành <span class="num"><?= e($sv['Ma_nganh']) ?></span><br>
                            <span class="text-secondary small num">
                                Hệ <?= e($sv['Trinh_do']) ?> &middot; <?= (int)$sv['Tong_tin_chi'] ?> tín chỉ &middot; Chuẩn <?= e($sv['Thoi_gian_dao_tao']) ?> năm &middot; Tối đa 9 năm (đến năm học <?= $maxGradStart ?>&ndash;<?= $maxGradEnd ?>) &middot; Khối ngành <?= e($sv['Khoi_nganh']) ?>
                            </span>
                        </td>
                    </tr>
                    <tr>
                        <th>Khoa / Đơn vị quản lý</th>
                        <td>
                            <?= e($sv['Ten_DV']) ?><br>
                            <span class="text-secondary small">Trường Công nghệ Thông tin và Truyền thông &ndash; Đại học Cần Thơ &middot; Nhóm khoa <?= (int)$sv['Nhom_khoa'] ?></span>
                        </td>
                    </tr>
                    <tr>
                        <th>Email sinh viên</th>
                        <td><a href="mailto:<?= e($sv['Email']) ?>"><?= e($sv['Email']) ?></a></td>
                    </tr>
                    <tr>
                        <th>Số điện thoại</th>
                        <td class="num"><?= $sv['SDT'] ? e($sv['SDT']) : '&mdash;' ?></td>
                    </tr>
                    <tr>
                        <th>Trạng thái học vụ</th>
                        <td><span class="ctu-tag <?= e($stMeta[1]) ?>"><?= e($stMeta[0]) ?></span></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Cột phải: Tiến độ + Cố vấn học tập + Truy cập nhanh -->
        <div class="d-flex flex-column gap-3">
            <!-- Thanh tiến độ chương trình -->
            <div class="ctu-box">
                <h2 class="ctu-box-title">
                    <span>Tiến độ hoàn thành chương trình</span>
                    <span class="num text-primary"><?= (int)$summary['phan_tram_hoan_thanh'] ?>%</span>
                </h2>
                <div class="ctu-progress mb-2" role="progressbar" aria-valuenow="<?= (int)$summary['phan_tram_hoan_thanh'] ?>" aria-valuemin="0" aria-valuemax="100">
                    <div class="ctu-progress-bar" style="width: <?= (int)$summary['phan_tram_hoan_thanh'] ?>%;"></div>
                </div>
                <div class="d-flex justify-content-between small text-secondary num mb-2">
                    <span>Tích lũy: <strong><?= (int)$summary['tong_tc_tich_luy'] ?> TC</strong></span>
                    <span>Còn lại: <strong><?= max(0, (int)$summary['tong_tc_chuong_trinh'] - (int)$summary['tong_tc_tich_luy']) ?> TC</strong></span>
                    <span>Định mức: <strong><?= (int)$summary['tong_tc_chuong_trinh'] ?> TC</strong></span>
                </div>
                <div class="small text-secondary pt-2 border-top">
                    KHHT cá nhân hiện lập: <strong class="num"><?= (int)($khhtStat['so_mon'] ?? 0) ?> học phần / <?= (int)($khhtStat['tong_tc'] ?? 0) ?> TC</strong>
                    <?php if ($regSem): ?>
                        <br>Đợt ĐKHP <strong><?= e($regSem['Ma_HK'] . ' ' . $regSem['Ten_nam_hoc']) ?></strong>:
                        <?php if ($dkhpPeriod['is_open']): ?>
                            <span class="ctu-tag ctu-tag--success ms-1">Đang mở</span>
                        <?php else: ?>
                            <span class="ctu-tag ctu-tag--neutral ms-1">Đang đóng</span>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>

                <div class="ctu-quick-links">
                    <a href="<?= e(appUrl('sinh_vien/ket_qua.php')) ?>" class="ctu-quick-link">
                        <span class="ctu-quick-link-title">Kết quả học tập</span>
                        <span class="ctu-quick-link-sub">Xem điểm &amp; in bảng điểm</span>
                    </a>
                    <a href="<?= e(appUrl('sinh_vien/khht.php')) ?>" class="ctu-quick-link">
                        <span class="ctu-quick-link-title">Kế hoạch học tập</span>
                        <span class="ctu-quick-link-sub">Xem &amp; cập nhật KHHT</span>
                    </a>
                    <a href="<?= e(appUrl('sinh_vien/dang_ky.php?tab=dang_ky')) ?>" class="ctu-quick-link">
                        <span class="ctu-quick-link-title">Đăng ký học phần</span>
                        <span class="ctu-quick-link-sub">ĐKHP, TKB &amp; học phí</span>
                    </a>
                </div>
            </div>

            <!-- Cố vấn học tập -->
            <div class="ctu-box ctu-box--alt">
                <h2 class="ctu-box-title">
                    <span>Thông tin Cố vấn học tập</span>
                    <span class="ctu-tag ctu-tag--info num"><?= e($sv['Ma_lop_CN']) ?></span>
                </h2>
                <?php if (!empty($sv['CV_Ma_CB'])): ?>
                    <table class="ctu-info-table">
                        <tbody>
                            <tr>
                                <th style="width:130px;">Mã số cán bộ</th>
                                <td class="code"><?= e($sv['CV_Ma_CB']) ?></td>
                            </tr>
                            <tr>
                                <th>Họ và tên</th>
                                <td class="fw-semibold"><?= e(trim(($sv['CV_Hoc_ham'] ?? '') . ' ' . $sv['CV_Ho_ten'])) ?></td>
                            </tr>
                            <tr>
                                <th>Email</th>
                                <td><a href="mailto:<?= e($sv['CV_Email']) ?>"><?= e($sv['CV_Email']) ?></a></td>
                            </tr>
                            <tr>
                                <th>Điện thoại</th>
                                <td class="num"><?= $sv['CV_SDT'] ? e($sv['CV_SDT']) : '&mdash;' ?></td>
                            </tr>
                        </tbody>
                    </table>
                <?php else: ?>
                    <p class="text-secondary small mb-0">Lớp chuyên ngành chưa được phân công Cố vấn học tập.</p>
                <?php endif; ?>
            </div>

            <?php if (!empty($advisingNotes)): ?>
                <!-- Ghi chú tư vấn học vụ từ Cố vấn học tập -->
                <div class="ctu-box">
                    <h2 class="ctu-box-title">
                        <span>Ghi chú tư vấn từ Cố vấn học tập</span>
                        <span class="ctu-tag ctu-tag--info num"><?= count($advisingNotes) ?></span>
                    </h2>
                    <div class="d-flex flex-column gap-2">
                        <?php foreach ($advisingNotes as $note):
                            $isWarn = ($note['Muc_do'] === 'Canh_bao');
                        ?>
                            <div class="p-2 px-3 rounded-2" style="background:<?= $isWarn ? '#fff5f5' : '#f7faff' ?>;border:1px solid <?= $isWarn ? '#f1b5b2' : '#d5e2f2' ?>;">
                                <div class="d-flex align-items-center justify-content-between flex-wrap gap-1 mb-1">
                                    <span class="ctu-tag <?= $isWarn ? 'ctu-tag--danger' : 'ctu-tag--info' ?>">
                                        <?= $isWarn ? 'Cảnh báo học vụ' : 'Tư vấn học vụ' ?>
                                    </span>
                                    <span class="small text-secondary num">
                                        <?= e(date('H:i d/m/Y', strtotime((string)$note['Ngay_tao']))) ?>
                                    </span>
                                </div>
                                <div class="small" style="white-space:pre-line;"><?= e($note['Noi_dung']) ?></div>
                                <div class="small text-secondary mt-1">
                                    <?= e(trim(($note['CB_Hoc_ham'] ?? '') . ' ' . $note['CB_Ho_ten'])) ?> &middot; <?= e($note['Ten_HK'] . ' · ' . $note['Ten_nam_hoc']) ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>

<?php renderLayoutFooter(); ?>
