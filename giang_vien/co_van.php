<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';

$user = requireRole(['GIANG_VIEN', 'CO_VAN_HOC_TAP']);
$maCB = $user['username'];

$studySem = getCurrentStudySemester($pdo);
$regSem   = getActiveRegistrationSemester($pdo);

$studyNH    = $studySem['Ma_nam_hoc'] ?? 'NH2627';
$studyHK    = $studySem['Ma_HK'] ?? 'HK1';
$studyTenNH = $studySem['Ten_nam_hoc'] ?? '2026-2027';
$studyTenHK = $studySem['Ten_HK'] ?? 'Học kỳ 1';

$regNH    = $regSem['Ma_nam_hoc'] ?? 'NH2627';
$regHK    = $regSem['Ma_HK'] ?? 'HK2';
$regTenNH = $regSem['Ten_nam_hoc'] ?? '2026-2027';
$regTenHK = $regSem['Ten_HK'] ?? 'Học kỳ 2';

// Lấy danh sách các lớp chuyên ngành mà cán bộ này làm Cố vấn học tập
$stClasses = $pdo->prepare("
    SELECT lcn.Ma_lop_CN, lcn.Ten_lop_CN, lcn.Ma_nganh, lcn.Ma_khoa,
           n.Ten_nganh, n.Tong_tin_chi,
           kh.Nam_tuyen_sinh, kh.Nam_ket_thuc_du_kien,
           (SELECT COUNT(*) FROM SINH_VIEN sv WHERE sv.Ma_lop_CN = lcn.Ma_lop_CN) AS si_so
    FROM LOP_CHUYEN_NGANH lcn
    JOIN NGANH_DAO_TAO n ON lcn.Ma_nganh = n.Ma_nganh
    JOIN KHOA_HOC kh ON lcn.Ma_khoa = kh.Ma_khoa
    WHERE lcn.Ma_CB_co_van = :cb
    ORDER BY kh.Nam_tuyen_sinh DESC, lcn.Ma_lop_CN ASC
");
$stClasses->execute(['cb' => $maCB]);
$advisedClasses = $stClasses->fetchAll();

$isAdvisorRole = hasRole('CO_VAN_HOC_TAP', $user);

if (!$isAdvisorRole || empty($advisedClasses)) {
    renderLayoutHeader($pdo, 'giang_vien', 'Lớp cố vấn học tập', 'co_van');
    ?>
    <section class="ctu-section">
        <div class="ctu-section-head">
            <h1 class="ctu-section-title">Quản lý Lớp cố vấn học tập</h1>
        </div>
        <div class="ctu-alert ctu-alert--info mb-0">
            <span>
                Tài khoản cán bộ <strong class="num"><?= e($maCB) ?></strong> hiện chưa được phân công vai trò Cố vấn học tập hoặc chưa phụ trách lớp chuyên ngành nào trong hệ thống.
                Bạn vẫn có thể sử dụng đầy đủ các chức năng tại mục <a href="<?= e(appUrl('giang_vien/lop_day.php')) ?>" class="fw-semibold">Lớp giảng dạy &amp; Nhập điểm</a>.
            </span>
        </div>
    </section>
    <?php
    renderLayoutFooter();
    exit;
}

$advisedMap = [];
foreach ($advisedClasses as $ac) {
    $advisedMap[$ac['Ma_lop_CN']] = $ac;
}

// ============================================================================
// XỬ LÝ POST: LƯU / XÓA GHI CHÚ TƯ VẤN HỌC VỤ (TU_VAN_HOC_VU)
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action  = (string)($_POST['action'] ?? '');
    $postLop = (string)($_POST['lop'] ?? $advisedClasses[0]['Ma_lop_CN']);
    if (!isset($advisedMap[$postLop])) {
        $postLop = $advisedClasses[0]['Ma_lop_CN'];
    }
    $postSV  = trim((string)($_POST['ma_sv'] ?? ''));
    $keepTT  = (string)($_POST['keep_tinh_trang'] ?? 'ALL');
    $keepQ   = trim((string)($_POST['keep_q'] ?? ''));

    $backQuery = 'lop=' . urlencode($postLop);
    if ($keepTT !== '' && $keepTT !== 'ALL') {
        $backQuery .= '&tinh_trang=' . urlencode($keepTT);
    }
    if ($keepQ !== '') {
        $backQuery .= '&q=' . urlencode($keepQ);
    }
    if ($postSV !== '') {
        $backQuery .= '&open_sv=' . urlencode($postSV);
    }

    if ($action === 'add_advising_note') {
        $noiDung = trim((string)($_POST['noi_dung'] ?? ''));
        $mucDo   = ((string)($_POST['muc_do'] ?? 'Thong_thuong') === 'Canh_bao') ? 'Canh_bao' : 'Thong_thuong';

        // Kiểm tra SV thuộc lớp cố vấn do $maCB phụ trách
        $stOwn = $pdo->prepare("
            SELECT sv.Ma_SV, sv.Ho_ten
            FROM SINH_VIEN sv
            JOIN LOP_CHUYEN_NGANH lcn ON sv.Ma_lop_CN = lcn.Ma_lop_CN
            WHERE sv.Ma_SV = :sv AND lcn.Ma_CB_co_van = :cb
            LIMIT 1
        ");
        $stOwn->execute(['sv' => $postSV, 'cb' => $maCB]);
        $ownSV = $stOwn->fetch();

        if (!$ownSV) {
            setFlash('danger', 'Sinh viên không thuộc lớp chuyên ngành bạn phụ trách cố vấn.');
        } elseif (mb_strlen($noiDung, 'UTF-8') < 3) {
            setFlash('danger', 'Nội dung ghi chú tư vấn học vụ phải có ít nhất 3 ký tự.');
        } else {
            try {
                $pdo->prepare("
                    INSERT INTO TU_VAN_HOC_VU (Ma_SV, Ma_CB, Ma_nam_hoc, Ma_HK, Noi_dung, Muc_do, Ngay_tao)
                    VALUES (:sv, :cb, :nh, :hk, :nd, :md, NOW())
                ")->execute([
                    'sv' => $postSV,
                    'cb' => $maCB,
                    'nh' => $studyNH,
                    'hk' => $studyHK,
                    'nd' => $noiDung,
                    'md' => $mucDo,
                ]);
                setFlash('success', "Đã gửi ghi chú tư vấn học vụ cho sinh viên {$ownSV['Ho_ten']} ({$postSV}). Ghi chú sẽ hiển thị ngay trên trang Thông tin cá nhân của sinh viên.");
            } catch (Throwable $e) {
                setFlash('danger', 'Lỗi khi lưu ghi chú tư vấn: ' . $e->getMessage());
            }
        }
        header('Location: ' . appUrl('giang_vien/co_van.php?' . $backQuery));
        exit;
    }

    if ($action === 'delete_advising_note') {
        $maTV = (int)($_POST['ma_tu_van'] ?? 0);
        if ($maTV > 0) {
            $pdo->prepare("DELETE FROM TU_VAN_HOC_VU WHERE Ma_tu_van = :id AND Ma_CB = :cb")
                ->execute(['id' => $maTV, 'cb' => $maCB]);
            setFlash('warning', 'Đã xóa ghi chú tư vấn học vụ.');
        }
        header('Location: ' . appUrl('giang_vien/co_van.php?' . $backQuery));
        exit;
    }
}

$statusMap = [
    'Dang_hoc'   => ['Đang học',        'ctu-tag--success'],
    'Canh_bao'   => ['Cảnh báo học vụ', 'ctu-tag--danger'],
    'Bao_luu'    => ['Bảo lưu',         'ctu-tag--warning'],
    'Tot_nghiep' => ['Đã tốt nghiệp',   'ctu-tag--info'],
];

// ============================================================================
// CHẾ ĐỘ XEM BẢNG ĐIỂM & KHHT ĐẦY ĐỦ CỦA MỘT SINH VIÊN (?sv=...) — BẢO VỆ 403
// ============================================================================
$viewMaSV = trim((string)($_GET['sv'] ?? ''));

if ($viewMaSV !== '') {
    $stSV = $pdo->prepare("
        SELECT sv.*, lcn.Ten_lop_CN, lcn.Ma_CB_co_van,
               n.Ten_nganh, n.Tong_tin_chi, n.Trinh_do,
               dv.Ten_DV, kh.Nam_tuyen_sinh, kh.Nam_ket_thuc_du_kien
        FROM SINH_VIEN sv
        JOIN LOP_CHUYEN_NGANH lcn ON sv.Ma_lop_CN = lcn.Ma_lop_CN
        JOIN NGANH_DAO_TAO n ON sv.Ma_nganh = n.Ma_nganh
        JOIN DON_VI dv ON n.Ma_DV = dv.Ma_DV
        JOIN KHOA_HOC kh ON sv.Ma_khoa = kh.Ma_khoa
        WHERE sv.Ma_SV = :sv AND lcn.Ma_CB_co_van = :cb
        LIMIT 1
    ");
    $stSV->execute(['sv' => $viewMaSV, 'cb' => $maCB]);
    $detailSV = $stSV->fetch();

    if (!$detailSV) {
        http_response_code(403);
        $backUrl = htmlspecialchars(appUrl('giang_vien/co_van.php'), ENT_QUOTES, 'UTF-8');
        $cssUrl  = htmlspecialchars(appUrl('assets/css/app.css'), ENT_QUOTES, 'UTF-8');
        $svEsc   = htmlspecialchars($viewMaSV, ENT_QUOTES, 'UTF-8');
        echo <<<HTML
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>403 - Không thuộc lớp cố vấn phụ trách | CTU</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="{$cssUrl}" rel="stylesheet">
</head>
<body style="justify-content:center;align-items:center;padding:24px;">
    <div class="ctu-sheet" style="max-width:540px;width:100%;">
        <div class="ctu-section-head">
            <h1 class="ctu-section-title" style="color:#b42318;">403 — Không có quyền xem hồ sơ sinh viên</h1>
        </div>
        <p class="mb-2">Sinh viên <strong>{$svEsc}</strong> không thuộc các lớp chuyên ngành do bạn làm Cố vấn học tập.</p>
        <a href="{$backUrl}" class="ctu-btn ctu-btn--primary">Quay lại Lớp cố vấn học tập</a>
    </div>
</body>
</html>
HTML;
        exit;
    }

    $svTab = (string)($_GET['sv_tab'] ?? 'ket_qua');
    if (!in_array($svTab, ['ket_qua', 'khht'], true)) {
        $svTab = 'ket_qua';
    }

    $summary = calculateStudentAcademicSummary($pdo, $viewMaSV);
    $allSems = array_values($summary['theo_hoc_ky']);
    $stMeta  = $statusMap[$detailSV['Trang_thai_hoc']] ?? [$detailSV['Trang_thai_hoc'], 'ctu-tag--neutral'];
    $backLop = $detailSV['Ma_lop_CN'];

    $kqScope = (string)($_GET['kq_scope'] ?? 'current');
    if (!in_array($kqScope, ['current', 'all'], true)) {
        $kqScope = 'current';
    }
    $shownSems = ($kqScope === 'all')
        ? $allSems
        : array_values(array_filter($allSems, fn($s) => $s['Ma_nam_hoc'] === $studyNH && $s['Ma_HK'] === $studyHK));

    $khScope = (string)($_GET['kh_scope'] ?? 'current');
    if (!in_array($khScope, ['current', 'all'], true)) {
        $khScope = 'current';
    }
    $khhtRows = [];
    $khhtTotalAll = 0;
    $khhtShownTC  = 0;
    if ($svTab === 'khht') {
        $stK = $pdo->prepare("
            SELECT ct.Ma_nam_hoc, nh.Ten_nam_hoc, nh.Nam_bat_dau,
                   ct.Ma_HK, hk.Ten_HK, hk.Thu_tu,
                   ct.Ma_mon, ct.La_cai_thien,
                   m.Ten_mon, m.So_tin_chi,
                   ctdt.Bat_buoc AS CTDT_Bat_buoc,
                   CASE WHEN ctdt.Ma_mon IS NOT NULL THEN 1 ELSE 0 END AS Trong_CTDT
            FROM CHI_TIET_KHHT ct
            JOIN KE_HOACH_HOC_TAP kh ON ct.Ma_KH = kh.Ma_KH
            JOIN NAM_HOC nh ON ct.Ma_nam_hoc = nh.Ma_nam_hoc
            JOIN HOC_KY hk ON ct.Ma_HK = hk.Ma_HK
            JOIN MON_HOC m ON ct.Ma_mon = m.Ma_mon
            LEFT JOIN CHI_TIET_CTDT ctdt ON ctdt.Ma_nganh = :nganh AND ctdt.Ma_mon = ct.Ma_mon
            WHERE kh.Ma_SV = :sv
            ORDER BY nh.Nam_bat_dau ASC, hk.Thu_tu ASC, ct.Ma_mon ASC
        ");
        $stK->execute(['nganh' => $detailSV['Ma_nganh'], 'sv' => $viewMaSV]);
        $allK = $stK->fetchAll();
        foreach ($allK as $kr) {
            $khhtTotalAll += (int)$kr['So_tin_chi'];
            if ($khScope === 'all' || $kr['Ma_nam_hoc'] === $studyNH) {
                $khhtRows[] = $kr;
                $khhtShownTC += (int)$kr['So_tin_chi'];
            }
        }
    }

    renderLayoutHeader($pdo, 'giang_vien', 'Hồ sơ SV ' . $viewMaSV, 'co_van');
    ?>
    <section class="ctu-section">
        <div class="ctu-section-head">
            <div>
                <h1 class="ctu-section-title">
                    Hồ sơ học tập — <?= e($detailSV['Ho_ten']) ?> &middot; <span class="num"><?= e($viewMaSV) ?></span>
                </h1>
                <div class="text-secondary small mt-1 num">
                    Lớp <strong><?= e($detailSV['Ma_lop_CN']) ?></strong> &middot;
                    Khóa <strong><?= e($detailSV['Ma_khoa']) ?></strong> &middot;
                    Ngành <strong><?= e($detailSV['Ten_nganh']) ?></strong> &middot;
                    Email: <a href="mailto:<?= e($detailSV['Email']) ?>"><?= e($detailSV['Email']) ?></a>
                    <?= $detailSV['SDT'] ? ' &middot; SĐT: ' . e($detailSV['SDT']) : '' ?>
                </div>
            </div>
            <div class="d-flex align-items-center gap-2">
                <span class="ctu-tag <?= e($stMeta[1]) ?>"><?= e($stMeta[0]) ?></span>
                <a href="<?= e(appUrl('giang_vien/co_van.php?lop=' . urlencode($backLop) . '&open_sv=' . urlencode($viewMaSV))) ?>" class="ctu-btn ctu-btn--secondary">
                    &lsaquo; Quay lại lớp <?= e($backLop) ?>
                </a>
            </div>
        </div>

        <div class="ctu-metrics">
            <div class="ctu-metric">
                <div class="ctu-metric-label">Tín chỉ tích lũy</div>
                <div class="ctu-metric-value ctu-metric-value--blue">
                    <?= (int)$summary['tong_tc_tich_luy'] ?> / <?= (int)$summary['tong_tc_chuong_trinh'] ?> TC
                </div>
                <div class="ctu-metric-note">Hoàn thành <?= (int)$summary['phan_tram_hoan_thanh'] ?>% chương trình</div>
            </div>
            <div class="ctu-metric">
                <div class="ctu-metric-label">Điểm trung bình tích lũy</div>
                <div class="ctu-metric-value">
                    <?= $summary['cpa_tich_luy'] !== null ? number_format((float)$summary['cpa_tich_luy'], 2) : '—' ?> / 4.00
                </div>
                <div class="ctu-metric-note">Xếp loại: <strong><?= e($summary['xep_loai']) ?></strong></div>
            </div>
            <div class="ctu-metric">
                <div class="ctu-metric-label">Số học kỳ có điểm / đang học</div>
                <div class="ctu-metric-value"><?= count($allSems) ?> học kỳ</div>
                <div class="ctu-metric-note">Tín chỉ tính GPA: <?= (int)$summary['tong_tc_tinh_gpa'] ?> TC</div>
            </div>
            <div class="ctu-metric">
                <div class="ctu-metric-label">Trạng thái học vụ</div>
                <div class="ctu-metric-value" style="font-size:1.05rem;">
                    <span class="ctu-tag <?= e($stMeta[1]) ?>"><?= e($stMeta[0]) ?></span>
                </div>
                <div class="ctu-metric-note">Định mức: <?= $detailSV['Trang_thai_hoc'] === 'Canh_bao' ? '14 TC/kỳ' : '20 TC/kỳ' ?></div>
            </div>
        </div>

        <nav class="ctu-tabs">
            <a class="ctu-tab <?= $svTab === 'ket_qua' ? 'active' : '' ?>"
               href="<?= e(appUrl('giang_vien/co_van.php?lop=' . urlencode($backLop) . '&sv=' . urlencode($viewMaSV) . '&sv_tab=ket_qua')) ?>">
                Kết quả học tập
            </a>
            <a class="ctu-tab <?= $svTab === 'khht' ? 'active' : '' ?>"
               href="<?= e(appUrl('giang_vien/co_van.php?lop=' . urlencode($backLop) . '&sv=' . urlencode($viewMaSV) . '&sv_tab=khht')) ?>">
                Kế hoạch học tập
            </a>
        </nav>

        <?php if ($svTab === 'ket_qua'): ?>
            <div class="ctu-filter-bar">
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <a href="<?= e(appUrl('giang_vien/co_van.php?lop=' . urlencode($backLop) . '&sv=' . urlencode($viewMaSV) . '&sv_tab=ket_qua&kq_scope=current')) ?>"
                       class="ctu-btn <?= $kqScope === 'current' ? 'ctu-btn--primary' : 'ctu-btn--secondary' ?> ctu-btn--sm">
                        Học kỳ hiện tại &mdash; <?= e($studyHK . ' · ' . $studyTenNH) ?>
                    </a>
                    <a href="<?= e(appUrl('giang_vien/co_van.php?lop=' . urlencode($backLop) . '&sv=' . urlencode($viewMaSV) . '&sv_tab=ket_qua&kq_scope=all')) ?>"
                       class="ctu-btn <?= $kqScope === 'all' ? 'ctu-btn--primary' : 'ctu-btn--secondary' ?> ctu-btn--sm">
                        Xem toàn khóa
                    </a>
                </div>
                <div class="small text-secondary">
                    Đang xem: <strong><?= $kqScope === 'all' ? 'Toàn bộ các học kỳ' : e($studyTenHK . ' · ' . $studyTenNH) ?></strong>
                </div>
            </div>

            <?php if (empty($shownSems)): ?>
                <div class="ctu-alert ctu-alert--info mb-0">
                    <span>
                        Sinh viên chưa có học phần đăng ký ở <strong><?= e($studyTenHK . ' · ' . $studyTenNH) ?></strong>.
                        Nhấn <a href="<?= e(appUrl('giang_vien/co_van.php?lop=' . urlencode($backLop) . '&sv=' . urlencode($viewMaSV) . '&sv_tab=ket_qua&kq_scope=all')) ?>" class="fw-semibold">Xem toàn khóa</a> để tra cứu lịch sử bảng điểm.
                    </span>
                </div>
            <?php else: ?>
                <?php foreach ($shownSems as $sem):
                    $hasGraded = false;
                    $hasPending = false;
                    foreach ($sem['mon_hoc'] as $mh) {
                        $laRut = ($mh['Trang_thai_DK'] === 'Da_rut' || $mh['Trang_thai_qua_mon'] === 'Rut_HP' || $mh['Diem_chu'] === 'W');
                        if ($laRut) continue;
                        $laMien = ((int)$mh['La_diem_mien'] === 1 || $mh['Trang_thai_qua_mon'] === 'Mien' || $mh['Diem_chu'] === 'M');
                        if ($laMien || $mh['Diem_so'] !== null || $mh['Diem_he_4'] !== null) {
                            $hasGraded = true;
                        } else {
                            $hasPending = true;
                        }
                    }
                    $isProcOnly = !$hasGraded && $hasPending;
                ?>
                    <div class="ctu-sem-block ctu-sem-block--has-summary">
                        <div class="ctu-sem-head">
                            <span><?= e($sem['Ten_HK'] . ' — Năm học ' . $sem['Ten_nam_hoc']) ?></span>
                            <span class="num small fw-semibold"><?= count($sem['mon_hoc']) ?> môn &middot; <?= (int)$sem['tc_dang_ky'] ?> TC</span>
                        </div>
                        <div class="ctu-table-wrap">
                            <table class="ctu-table">
                                <thead>
                                    <tr>
                                        <th class="text-center" style="width:46px;">STT</th>
                                        <th style="width:90px;">Mã HP</th>
                                        <th>Tên học phần</th>
                                        <th class="text-center" style="width:62px;">Nhóm</th>
                                        <th class="text-center" style="width:62px;">Tín chỉ</th>
                                        <th class="text-center" style="width:82px;">Điểm chữ</th>
                                        <th class="text-center" style="width:86px;">Điểm số</th>
                                        <th class="text-center" style="width:72px;">Tích lũy</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($sem['mon_hoc'] as $idx => $m):
                                        $isWithdrawn = ($m['Trang_thai_DK'] === 'Da_rut' || $m['Trang_thai_qua_mon'] === 'Rut_HP' || $m['Diem_chu'] === 'W');
                                        $isMien = (!$isWithdrawn && ((int)$m['La_diem_mien'] === 1 || $m['Trang_thai_qua_mon'] === 'Mien' || $m['Diem_chu'] === 'M'));
                                        $isPend = (!$isWithdrawn && !$isMien && $m['Diem_so'] === null && $m['Diem_he_4'] === null);
                                        $isFail = (!$isWithdrawn && !$isMien && !$isPend && ($m['Trang_thai_qua_mon'] === 'Khong_dat' || $m['Diem_chu'] === 'F'));
                                        $isPass = (!$isWithdrawn && ($isMien || (!$isPend && !$isFail)));
                                    ?>
                                        <tr class="<?= $isWithdrawn ? 'row-muted' : ($isFail ? 'row-danger' : '') ?>">
                                            <td class="text-center num text-secondary"><?= $idx + 1 ?></td>
                                            <td class="code"><?= e($m['Ma_mon']) ?></td>
                                            <td>
                                                <?= e($m['Ten_mon']) ?><?= ((int)$m['La_dieu_kien'] === 1) ? ' <span class="text-secondary">(*)</span>' : '' ?>
                                                <?php if ($isWithdrawn): ?>
                                                    <span class="ctu-tag ctu-tag--warning ms-1">Rút HP</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-center num"><?= e($m['Ma_nhom']) ?></td>
                                            <td class="text-center num"><?= (int)$m['So_tin_chi'] ?></td>
                                            <td class="text-center num fw-bold <?= $isFail ? 'text-danger' : ($isMien ? 'text-primary' : ($isWithdrawn ? 'text-warning-emphasis' : '')) ?>">
                                                <?= e($isWithdrawn ? 'W' : ($isMien ? 'M' : ($isPend ? '' : (string)($m['Diem_chu'] ?? '')))) ?>
                                            </td>
                                            <td class="text-center num">
                                                <?= e(($isWithdrawn || $isPend) ? '' : ($isMien ? '*(BL)' : number_format((float)$m['Diem_so'], 1))) ?>
                                            </td>
                                            <td class="text-center fw-bold text-success"><?= $isPass ? '*' : '' ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php if ($isProcOnly): ?>
                            <div class="ctu-sem-summary" style="display:block;">
                                <span class="text-secondary">Học kỳ đang học / đang xử lý điểm. Tổng tín chỉ đăng ký: <strong class="num text-dark"><?= (int)$sem['tc_dang_ky'] ?> TC</strong>.</span>
                            </div>
                        <?php else: ?>
                            <div class="ctu-sem-summary">
                                <div class="ctu-summary-item"><span>TC đăng ký:</span><strong><?= (int)$sem['tc_dang_ky'] ?></strong></div>
                                <div class="ctu-summary-item"><span>TC tích lũy HK:</span><strong><?= (int)$sem['tc_tich_luy_hk'] ?></strong></div>
                                <div class="ctu-summary-item"><span>TC tích lũy cộng dồn:</span><strong class="text-primary"><?= (int)$sem['tc_tich_luy_luy_tien'] ?></strong></div>
                                <div class="ctu-summary-item"><span>ĐTB học kỳ:</span><strong><?= $sem['gpa_hk'] !== null ? number_format((float)$sem['gpa_hk'], 2) : '—' ?></strong></div>
                                <div class="ctu-summary-item"><span>ĐTB tích lũy:</span><strong class="text-primary"><?= $sem['cpa_luy_tien'] !== null ? number_format((float)$sem['cpa_luy_tien'], 2) : '—' ?></strong></div>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php else: ?>
            <div class="ctu-filter-bar">
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <a href="<?= e(appUrl('giang_vien/co_van.php?lop=' . urlencode($backLop) . '&sv=' . urlencode($viewMaSV) . '&sv_tab=khht&kh_scope=current')) ?>"
                       class="ctu-btn <?= $khScope === 'current' ? 'ctu-btn--primary' : 'ctu-btn--secondary' ?> ctu-btn--sm">
                        Năm học hiện tại &mdash; <?= e($studyTenNH) ?>
                    </a>
                    <a href="<?= e(appUrl('giang_vien/co_van.php?lop=' . urlencode($backLop) . '&sv=' . urlencode($viewMaSV) . '&sv_tab=khht&kh_scope=all')) ?>"
                       class="ctu-btn <?= $khScope === 'all' ? 'ctu-btn--primary' : 'ctu-btn--secondary' ?> ctu-btn--sm">
                        Xem toàn khóa
                    </a>
                </div>
                <div class="small text-secondary num">
                    Hiển thị: <strong><?= count($khhtRows) ?> học phần / <?= $khhtShownTC ?> TC</strong>
                </div>
            </div>

            <div class="ctu-table-wrap">
                <table class="ctu-table">
                    <thead>
                        <tr>
                            <th class="text-center" style="width:48px;">STT</th>
                            <th class="text-center" style="width:105px;">Năm học</th>
                            <th class="text-center" style="width:96px;">Học kỳ</th>
                            <th style="width:92px;">Mã HP</th>
                            <th>Tên học phần</th>
                            <th class="text-center" style="width:64px;">Tín chỉ</th>
                            <th class="text-center" style="width:115px;">Phân loại</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($khhtRows)): ?>
                            <tr>
                                <td colspan="7" class="text-center py-4 text-secondary">
                                    Sinh viên không có học phần nào trong KHHT ở năm học <strong><?= e($studyTenNH) ?></strong>. Nhấn <strong>Xem toàn khóa</strong> để xem đầy đủ kế hoạch học tập.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($khhtRows as $idx => $kr):
                                $isCurYr = ($kr['Ma_nam_hoc'] === $studyNH);
                            ?>
                                <tr class="<?= ($khScope === 'all' && $isCurYr) ? 'row-current-year' : '' ?>">
                                    <td class="text-center num text-secondary"><?= $idx + 1 ?></td>
                                    <td class="text-center num"><?= e($kr['Ten_nam_hoc']) ?></td>
                                    <td class="text-center"><?= e($kr['Ten_HK']) ?></td>
                                    <td class="code"><?= e($kr['Ma_mon']) ?></td>
                                    <td>
                                        <?= e($kr['Ten_mon']) ?>
                                        <?php if ((int)$kr['La_cai_thien'] === 1): ?>
                                            <span class="ctu-tag ctu-tag--warning ms-1">Học lại / Cải thiện</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center num fw-semibold"><?= (int)$kr['So_tin_chi'] ?></td>
                                    <td class="text-center">
                                        <?php if ((int)$kr['Trong_CTDT'] === 0): ?>
                                            <span class="ctu-tag ctu-tag--info">Ngoài CTĐT</span>
                                        <?php elseif ((int)$kr['CTDT_Bat_buoc'] === 1): ?>
                                            <span class="ctu-tag ctu-tag--neutral">Bắt buộc</span>
                                        <?php else: ?>
                                            <span class="ctu-tag ctu-tag--neutral">Tự chọn</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="5" class="text-end">
                                Tổng tín chỉ<?= $khScope === 'current' ? ' năm học ' . e($studyTenNH) . ' · Toàn khóa: ' . $khhtTotalAll . ' TC' : ' toàn khóa' ?>:
                            </td>
                            <td class="text-center num text-primary"><?= $khhtShownTC ?> TC</td>
                            <td class="small fw-normal text-secondary num"><?= count($khhtRows) ?> môn</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php endif; ?>
    </section>
    <?php
    renderLayoutFooter();
    exit;
}

// ============================================================================
// DANH SÁCH SINH VIÊN CỦA LỚP CỐ VẤN ĐANG CHỌN + DỮ LIỆU MODAL CHI TIẾT
// ============================================================================
$selLop = (string)($_GET['lop'] ?? $advisedClasses[0]['Ma_lop_CN']);
if (!isset($advisedMap[$selLop])) {
    $selLop = $advisedClasses[0]['Ma_lop_CN'];
}
$lopInfo = $advisedMap[$selLop];

$selTinhTrang = (string)($_GET['tinh_trang'] ?? 'ALL');
$validTinhTrang = ['ALL', 'canh_bao', 'chua_khht', 'duoi_10_tc', 'con_no_f'];
if (!in_array($selTinhTrang, $validTinhTrang, true)) {
    $selTinhTrang = 'ALL';
}
$keyword = trim((string)($_GET['q'] ?? ''));
$openSvModal = trim((string)($_GET['open_sv'] ?? ''));

$stSVList = $pdo->prepare("
    SELECT sv.Ma_SV, sv.Ho_ten, sv.Ngay_sinh, sv.Gioi_tinh, sv.Email, sv.SDT, sv.Trang_thai_hoc
    FROM SINH_VIEN sv
    WHERE sv.Ma_lop_CN = :lop
    ORDER BY sv.Ma_SV ASC
");
$stSVList->execute(['lop' => $selLop]);
$allStudentsInClass = $stSVList->fetchAll();

$svIds = array_column($allStudentsInClass, 'Ma_SV');
$tcStudyMap         = [];
$tcKhhtNextMap      = [];
$tcDkhpNextMap      = [];
$khhtNextCoursesMap = [];
$dkhpNextCoursesMap = [];
$advisingNotesMap   = [];

if (!empty($svIds)) {
    $ph = implode(',', array_fill(0, count($svIds), '?'));

    // 1. Đang học HK1 (TC)
    $st1 = $pdo->prepare("
        SELECT dk.Ma_SV, COALESCE(SUM(m.So_tin_chi), 0) AS tc
        FROM DANG_KY_HOC_PHAN dk
        JOIN CHI_TIET_DANG_KY ct ON dk.Ma_phieu = ct.Ma_phieu
        JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
        JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
        WHERE dk.Ma_nam_hoc = ? AND dk.Ma_HK = ?
          AND ct.Trang_thai_DK = 'Da_dang_ky' AND ct.Trang_thai_qua_mon <> 'Rut_HP'
          AND dk.Ma_SV IN ({$ph})
        GROUP BY dk.Ma_SV
    ");
    $st1->execute(array_merge([$studyNH, $studyHK], $svIds));
    foreach ($st1->fetchAll() as $r) {
        $tcStudyMap[$r['Ma_SV']] = (int)$r['tc'];
    }

    // 2. Chi tiết KHHT kỳ tới HK2 2026-2027
    $st2 = $pdo->prepare("
        SELECT kh.Ma_SV, ct.Ma_mon, ct.La_cai_thien, m.Ten_mon, m.So_tin_chi
        FROM KE_HOACH_HOC_TAP kh
        JOIN CHI_TIET_KHHT ct ON kh.Ma_KH = ct.Ma_KH
        JOIN MON_HOC m ON ct.Ma_mon = m.Ma_mon
        WHERE ct.Ma_nam_hoc = ? AND ct.Ma_HK = ?
          AND kh.Ma_SV IN ({$ph})
        ORDER BY ct.Ma_mon ASC
    ");
    $st2->execute(array_merge([$regNH, $regHK], $svIds));
    foreach ($st2->fetchAll() as $r) {
        $sid = $r['Ma_SV'];
        $tcKhhtNextMap[$sid] = ($tcKhhtNextMap[$sid] ?? 0) + (int)$r['So_tin_chi'];
        $khhtNextCoursesMap[$sid][] = [
            'ma_mon'       => $r['Ma_mon'],
            'ten_mon'      => $r['Ten_mon'],
            'so_tc'        => (int)$r['So_tin_chi'],
            'la_cai_thien' => (int)$r['La_cai_thien'],
        ];
    }

    // 3. Chi tiết ĐKHP kỳ tới HK2 2026-2027
    $st3 = $pdo->prepare("
        SELECT dk.Ma_SV, l.Ma_mon, l.Ma_lop, l.Ma_nhom, m.Ten_mon, m.So_tin_chi, ct.Trang_thai_DK
        FROM DANG_KY_HOC_PHAN dk
        JOIN CHI_TIET_DANG_KY ct ON dk.Ma_phieu = ct.Ma_phieu
        JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
        JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
        WHERE dk.Ma_nam_hoc = ? AND dk.Ma_HK = ?
          AND ct.Trang_thai_DK IN ('Da_dang_ky', 'Cho_dang_ky')
          AND ct.Trang_thai_qua_mon <> 'Rut_HP'
          AND dk.Ma_SV IN ({$ph})
        ORDER BY l.Ma_mon ASC
    ");
    $st3->execute(array_merge([$regNH, $regHK], $svIds));
    foreach ($st3->fetchAll() as $r) {
        $sid = $r['Ma_SV'];
        if ($r['Trang_thai_DK'] === 'Da_dang_ky') {
            $tcDkhpNextMap[$sid] = ($tcDkhpNextMap[$sid] ?? 0) + (int)$r['So_tin_chi'];
        }
        $dkhpNextCoursesMap[$sid][$r['Ma_mon']] = [
            'ma_mon' => $r['Ma_mon'],
            'ten_mon'=> $r['Ten_mon'],
            'so_tc'  => (int)$r['So_tin_chi'],
            'ma_lop' => $r['Ma_lop'],
            'trang_thai' => $r['Trang_thai_DK'],
        ];
    }

    // 4. Lịch sử ghi chú tư vấn học vụ
    $stTV = $pdo->prepare("
        SELECT tv.Ma_tu_van, tv.Ma_SV, tv.Ma_CB, tv.Noi_dung, tv.Muc_do, tv.Ngay_tao,
               nh.Ten_nam_hoc, hk.Ten_HK,
               cb.Ho_ten AS CB_Ho_ten, cb.Hoc_ham_hoc_vi AS CB_Hoc_ham
        FROM TU_VAN_HOC_VU tv
        JOIN CAN_BO cb ON tv.Ma_CB = cb.Ma_CB
        JOIN NAM_HOC nh ON tv.Ma_nam_hoc = nh.Ma_nam_hoc
        JOIN HOC_KY hk ON tv.Ma_HK = hk.Ma_HK
        WHERE tv.Ma_SV IN ({$ph})
        ORDER BY tv.Ngay_tao DESC, tv.Ma_tu_van DESC
    ");
    $stTV->execute($svIds);
    foreach ($stTV->fetchAll() as $tv) {
        $advisingNotesMap[$tv['Ma_SV']][] = [
            'id'        => (int)$tv['Ma_tu_van'],
            'ma_cb'     => $tv['Ma_CB'],
            'can_del'   => ($tv['Ma_CB'] === $maCB),
            'nguoi_gui' => trim(($tv['CB_Hoc_ham'] ?? '') . ' ' . $tv['CB_Ho_ten']),
            'hoc_ky'    => $tv['Ten_HK'] . ' · ' . $tv['Ten_nam_hoc'],
            'muc_do'    => $tv['Muc_do'],
            'noi_dung'  => $tv['Noi_dung'],
            'ngay_tao'  => date('H:i d/m/Y', strtotime((string)$tv['Ngay_tao'])),
        ];
    }
}

// Tính thống kê tổng quan lớp + lọc theo tình trạng tư vấn + dựng payload Modal
$enrichedRows  = [];
$modalPayload  = [];
$cntCanhBao    = 0;
$cntHasKhht    = 0;
$cntNoF        = 0;
$sumCPA        = 0.0;
$cntHasCPA     = 0;

foreach ($allStudentsInClass as $svRow) {
    $sid = $svRow['Ma_SV'];
    $sum = calculateStudentAcademicSummary($pdo, $sid);

    // Xác định các học phần đang nợ điểm F (từng F và chưa đạt lại ở bất kỳ học kỳ nào)
    $passedSet = [];
    $failedMap = [];
    foreach ($sum['theo_hoc_ky'] as $semBlock) {
        foreach ($semBlock['mon_hoc'] as $mh) {
            $mm = $mh['Ma_mon'];
            $isW = ($mh['Trang_thai_DK'] === 'Da_rut' || $mh['Trang_thai_qua_mon'] === 'Rut_HP' || $mh['Diem_chu'] === 'W');
            if ($isW) continue;
            $isM = ((int)$mh['La_diem_mien'] === 1 || $mh['Trang_thai_qua_mon'] === 'Mien' || $mh['Diem_chu'] === 'M');
            if ($isM || $mh['Trang_thai_qua_mon'] === 'Dat') {
                $passedSet[$mm] = true;
            } elseif ($mh['Trang_thai_qua_mon'] === 'Khong_dat' || $mh['Diem_chu'] === 'F') {
                $failedMap[$mm] = [
                    'ma_mon'  => $mm,
                    'ten_mon' => $mh['Ten_mon'],
                    'so_tc'   => (int)$mh['So_tin_chi'],
                    'diem_so' => $mh['Diem_so'] !== null ? number_format((float)$mh['Diem_so'], 1) : '0.0',
                    'hoc_ky'  => $semBlock['Ma_HK'] . ' · ' . $semBlock['Ten_nam_hoc'],
                ];
            }
        }
    }
    $unpassedF = [];
    foreach ($failedMap as $mm => $fInfo) {
        if (!isset($passedSet[$mm])) {
            $unpassedF[] = $fInfo;
        }
    }

    $tcKhhtNext = $tcKhhtNextMap[$sid] ?? 0;
    $tcDkhpNext = $tcDkhpNextMap[$sid] ?? 0;

    if ($svRow['Trang_thai_hoc'] === 'Canh_bao') {
        $cntCanhBao++;
    }
    if ($tcKhhtNext > 0) {
        $cntHasKhht++;
    }
    if (!empty($unpassedF)) {
        $cntNoF++;
    }
    if ($sum['cpa_tich_luy'] !== null) {
        $sumCPA += (float)$sum['cpa_tich_luy'];
        $cntHasCPA++;
    }

    // Dựng payload chi tiết cho Modal
    $stMeta = $statusMap[$svRow['Trang_thai_hoc']] ?? [$svRow['Trang_thai_hoc'], 'ctu-tag--neutral'];
    $dkMap  = $dkhpNextCoursesMap[$sid] ?? [];
    $khList = [];
    $seenNext = [];
    foreach (($khhtNextCoursesMap[$sid] ?? []) as $kc) {
        $mm = $kc['ma_mon'];
        $seenNext[$mm] = true;
        $dkInfo = $dkMap[$mm] ?? null;
        $khList[] = [
            'ma_mon'       => $mm,
            'ten_mon'      => $kc['ten_mon'],
            'so_tc'        => $kc['so_tc'],
            'la_cai_thien' => $kc['la_cai_thien'],
            'da_dkhp'      => $dkInfo !== null && $dkInfo['trang_thai'] === 'Da_dang_ky',
            'cho_dkhp'     => $dkInfo !== null && $dkInfo['trang_thai'] === 'Cho_dang_ky',
            'ma_lop'       => $dkInfo['ma_lop'] ?? null,
        ];
    }
    foreach ($dkMap as $mm => $dkInfo) {
        if (!isset($seenNext[$mm])) {
            $khList[] = [
                'ma_mon'       => $mm,
                'ten_mon'      => $dkInfo['ten_mon'],
                'so_tc'        => $dkInfo['so_tc'],
                'la_cai_thien' => 0,
                'da_dkhp'      => $dkInfo['trang_thai'] === 'Da_dang_ky',
                'cho_dkhp'     => $dkInfo['trang_thai'] === 'Cho_dang_ky',
                'ma_lop'       => $dkInfo['ma_lop'],
            ];
        }
    }

    $modalPayload[$sid] = [
        'ma_sv'       => $sid,
        'ho_ten'      => $svRow['Ho_ten'],
        'email'       => $svRow['Email'],
        'sdt'         => $svRow['SDT'] ?: '—',
        'trang_thai'  => $stMeta[0],
        'tt_class'    => $stMeta[1],
        'tc_tl'       => (int)$sum['tong_tc_tich_luy'],
        'tc_ct'       => (int)$sum['tong_tc_chuong_trinh'],
        'pct'         => (int)$sum['phan_tram_hoan_thanh'],
        'cpa'         => $sum['cpa_tich_luy'] !== null ? number_format((float)$sum['cpa_tich_luy'], 2) : '—',
        'xep_loai'    => $sum['xep_loai'],
        'tc_khht_next'=> $tcKhhtNext,
        'tc_dkhp_next'=> $tcDkhpNext,
        'unpassed_f'  => $unpassedF,
        'next_courses'=> $khList,
        'notes'       => $advisingNotesMap[$sid] ?? [],
        'full_url'    => appUrl('giang_vien/co_van.php?lop=' . urlencode($selLop) . '&sv=' . urlencode($sid) . '&sv_tab=ket_qua'),
    ];

    // Áp dụng bộ lọc tình trạng tư vấn
    if ($selTinhTrang === 'canh_bao' && $svRow['Trang_thai_hoc'] !== 'Canh_bao') {
        continue;
    }
    if ($selTinhTrang === 'chua_khht' && $tcKhhtNext > 0) {
        continue;
    }
    if ($selTinhTrang === 'duoi_10_tc' && $tcDkhpNext >= 10) {
        continue;
    }
    if ($selTinhTrang === 'con_no_f' && empty($unpassedF)) {
        continue;
    }

    if ($keyword !== '') {
        $needle = mb_strtolower($keyword, 'UTF-8');
        $hay = mb_strtolower($sid . ' ' . $svRow['Ho_ten'], 'UTF-8');
        if (!str_contains($hay, $needle)) {
            continue;
        }
    }

    $enrichedRows[] = [
        'sv'         => $svRow,
        'tc_tl'      => (int)$sum['tong_tc_tich_luy'],
        'tc_ct'      => (int)$sum['tong_tc_chuong_trinh'],
        'cpa'        => $sum['cpa_tich_luy'],
        'xep_loai'   => $sum['xep_loai'],
        'tc_study'   => $tcStudyMap[$sid] ?? 0,
        'tc_khht'    => $tcKhhtNext,
        'tc_dkhp'    => $tcDkhpNext,
        'no_f_cnt'   => count($unpassedF),
        'notes_cnt'  => count($advisingNotesMap[$sid] ?? []),
    ];
}

$avgClassCPA = $cntHasCPA > 0 ? round($sumCPA / $cntHasCPA, 2) : null;

// Truy vấn lịch SHCVHT của đúng lớp chuyên ngành đang xem ($selLop) ở kỳ hiện tại & kỳ tới
$stShLop = $pdo->prepare("
    SELECT sh.Ma_lop_CN, lcn.Ten_lop_CN,
           sh.Ma_nam_hoc, nh.Ten_nam_hoc, sh.Ma_HK, hk.Ten_HK,
           sh.Thu, sh.Tiet_bat_dau, sh.So_tiet, sh.Ma_phong, sh.Tuan_sinh_hoat, sh.Ghi_chu
    FROM LICH_SHCVHT sh
    JOIN LOP_CHUYEN_NGANH lcn ON sh.Ma_lop_CN = lcn.Ma_lop_CN
    JOIN NAM_HOC nh ON sh.Ma_nam_hoc = nh.Ma_nam_hoc
    JOIN HOC_KY hk ON sh.Ma_HK = hk.Ma_HK
    WHERE sh.Ma_lop_CN = :lop
      AND ((sh.Ma_nam_hoc = :snh AND sh.Ma_HK = :shk) OR (sh.Ma_nam_hoc = :rnh AND sh.Ma_HK = :rhk))
    ORDER BY nh.Nam_bat_dau ASC, hk.Thu_tu ASC
");
$stShLop->execute([
    'lop' => $selLop,
    'snh' => $studyNH, 'shk' => $studyHK,
    'rnh' => $regNH,   'rhk' => $regHK,
]);
$shClassSchedules = $stShLop->fetchAll();

renderLayoutHeader($pdo, 'giang_vien', 'Lớp cố vấn học tập', 'co_van');
?>

<section class="ctu-section">
    <div class="ctu-section-head">
        <div>
            <h1 class="ctu-section-title">Lớp cố vấn học tập — <?= e($lopInfo['Ma_lop_CN']) ?></h1>
            <div class="text-secondary small mt-1 num">
                Ngành <strong><?= e($lopInfo['Ten_nganh']) ?></strong> &middot;
                <strong><?= (int)$lopInfo['Tong_tin_chi'] ?> TC</strong> &middot;
                Khóa <strong><?= e($lopInfo['Ma_khoa']) ?></strong> &middot;
                Niên khóa <?= (int)$lopInfo['Nam_tuyen_sinh'] ?>–<?= (int)$lopInfo['Nam_ket_thuc_du_kien'] ?> &middot;
                Đang phụ trách <strong><?= count($advisedClasses) ?></strong> lớp chuyên ngành
            </div>
        </div>
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <span class="ctu-section-sub">
                Hiển thị: <strong><?= count($enrichedRows) ?></strong> / <?= count($allStudentsInClass) ?> sinh viên
            </span>
            <a href="<?= e(appUrl('giang_vien/in_danh_sach_lop.php?lop=' . urlencode($selLop))) ?>"
               target="_blank"
               class="ctu-btn ctu-btn--secondary">
                <i class="fa-solid fa-print" aria-hidden="true"></i> In danh sách lớp
            </a>
        </div>
    </div>

    <!-- Thống kê nhanh lớp cố vấn -->
    <div class="ctu-metrics">
        <div class="ctu-metric">
            <div class="ctu-metric-label">Sĩ số lớp <?= e($lopInfo['Ma_lop_CN']) ?></div>
            <div class="ctu-metric-value ctu-metric-value--blue"><?= count($allStudentsInClass) ?> SV</div>
            <div class="ctu-metric-note">Khóa <?= e($lopInfo['Ma_khoa']) ?> &middot; <?= e($lopInfo['Ten_nganh']) ?></div>
        </div>
        <div class="ctu-metric">
            <div class="ctu-metric-label">Diện Cảnh báo / Nợ điểm F</div>
            <div class="ctu-metric-value <?= ($cntCanhBao > 0 || $cntNoF > 0) ? 'ctu-metric-value--danger' : '' ?>">
                <?= $cntCanhBao ?> CB &middot; <?= $cntNoF ?> nợ F
            </div>
            <div class="ctu-metric-note">Ưu tiên tư vấn điều chỉnh KHHT kỳ tới</div>
        </div>
        <div class="ctu-metric">
            <div class="ctu-metric-label">CPA trung bình toàn lớp</div>
            <div class="ctu-metric-value"><?= $avgClassCPA !== null ? number_format($avgClassCPA, 2) : '—' ?> / 4.00</div>
            <div class="ctu-metric-note">Tính trên <?= $cntHasCPA ?> SV đã có điểm</div>
        </div>
        <div class="ctu-metric">
            <div class="ctu-metric-label">Lập KHHT <?= e($regHK . ' · ' . $regTenNH) ?></div>
            <div class="ctu-metric-value"><?= $cntHasKhht ?> / <?= count($allStudentsInClass) ?> SV</div>
            <div class="ctu-metric-note">Đã có học phần dự kiến học ở kỳ tới</div>
        </div>
    </div>

    <!-- Lịch Sinh hoạt cố vấn học tập của đúng lớp đang xem -->
    <div class="ctu-box ctu-box--alt mb-3">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
            <h2 class="h6 fw-bold mb-0" style="color: #14532d;">
                Lịch Sinh hoạt cố vấn học tập — Lớp <?= e($lopInfo['Ma_lop_CN']) ?>
            </h2>
            <a href="<?= e(appUrl('giang_vien/index.php')) ?>" class="small fw-semibold">Xem trên Lịch giảng dạy tuần &rsaquo;</a>
        </div>
        <?php if (empty($shClassSchedules)): ?>
            <div class="small text-secondary">Phòng Đào tạo chưa xếp lịch SHCVHT cho lớp <?= e($lopInfo['Ma_lop_CN']) ?> ở học kỳ hiện tại.</div>
        <?php else: ?>
            <div class="d-flex flex-wrap gap-2 small num">
                <?php foreach ($shClassSchedules as $shc): ?>
                    <div class="px-3 py-2 rounded-2" style="background:#eaf7ef;border:1px solid #16803c;">
                        <span class="fw-semibold" style="color:#14532d;"><?= e($shc['Ten_HK'] . ' · ' . $shc['Ten_nam_hoc']) ?>:</span>
                        <?= e(formatThuLabel((int)$shc['Thu'])) ?> &middot;
                        <strong><?= e(formatTietHoc((int)$shc['Tiet_bat_dau'], (int)$shc['So_tiet'], true)) ?></strong> &middot;
                        Phòng <strong><?= e($shc['Ma_phong']) ?></strong> &middot;
                        Tuần: <strong><?= e(str_replace(',', ', ', (string)$shc['Tuan_sinh_hoat'])) ?></strong>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- Bộ lọc lớp cố vấn / tình trạng tư vấn / tìm kiếm -->
    <form method="GET" action="co_van.php" class="ctu-filter-bar">
        <div class="ctu-filter-group">
            <div class="ctu-field">
                <label for="fLop">Lớp chuyên ngành phụ trách</label>
                <select id="fLop" name="lop" class="ctu-select num" style="min-width: 310px;" onchange="this.form.submit()">
                    <?php foreach ($advisedClasses as $ac): ?>
                        <option value="<?= e($ac['Ma_lop_CN']) ?>" <?= $selLop === $ac['Ma_lop_CN'] ? 'selected' : '' ?>>
                            <?= e($ac['Ma_lop_CN'] . ' — ' . $ac['Ten_nganh'] . ' · ' . $ac['Ma_khoa'] . ' · ' . $ac['si_so'] . ' SV') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="ctu-field">
                <label for="fTT">Tình trạng tư vấn</label>
                <select id="fTT" name="tinh_trang" class="ctu-select" style="min-width: 215px;">
                    <option value="ALL" <?= $selTinhTrang === 'ALL' ? 'selected' : '' ?>>Tất cả sinh viên</option>
                    <option value="canh_bao" <?= $selTinhTrang === 'canh_bao' ? 'selected' : '' ?>>Diện cảnh báo học vụ</option>
                    <option value="chua_khht" <?= $selTinhTrang === 'chua_khht' ? 'selected' : '' ?>>Chưa lập KHHT kỳ tới</option>
                    <option value="duoi_10_tc" <?= $selTinhTrang === 'duoi_10_tc' ? 'selected' : '' ?>>Chưa ĐKHP / Dưới 10 TC</option>
                    <option value="con_no_f" <?= $selTinhTrang === 'con_no_f' ? 'selected' : '' ?>>Còn môn nợ điểm F</option>
                </select>
            </div>

            <div class="ctu-field">
                <label for="fQ">Tìm MSSV / Họ tên</label>
                <input id="fQ" type="text" name="q" class="ctu-input" style="width: 215px;"
                       placeholder="VD: B2305001, Khôi..." value="<?= e($keyword) ?>">
            </div>

            <button type="submit" class="ctu-btn ctu-btn--primary">Lọc sinh viên</button>
            <a href="<?= e(appUrl('giang_vien/co_van.php?lop=' . urlencode($selLop))) ?>" class="ctu-btn ctu-btn--secondary">Đặt lại</a>
        </div>
    </form>

    <!-- Bảng tổng hợp sinh viên lớp cố vấn -->
    <div class="ctu-table-wrap">
        <table class="ctu-table">
            <thead>
                <tr>
                    <th class="text-center" style="width: 44px;">STT</th>
                    <th style="width: 102px;">MSSV</th>
                    <th>Họ và tên sinh viên</th>
                    <th class="text-center" style="width: 120px;">TC tích lũy</th>
                    <th class="text-center" style="width: 100px;">CPA hệ 4</th>
                    <th class="text-center" style="width: 104px;">Đang học <?= e($studyHK) ?></th>
                    <th class="text-center" style="width: 104px;">KHHT <?= e($regHK) ?></th>
                    <th class="text-center" style="width: 106px;">Đã ĐKHP <?= e($regHK) ?></th>
                    <th class="text-center" style="width: 132px;">Trạng thái học vụ</th>
                    <th class="text-center" style="width: 120px;">Thao tác</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($enrichedRows)): ?>
                    <tr>
                        <td colspan="10" class="text-center py-4 text-secondary">Không tìm thấy sinh viên nào phù hợp với bộ lọc.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($enrichedRows as $i => $row):
                        $svRow  = $row['sv'];
                        $stMeta = $statusMap[$svRow['Trang_thai_hoc']] ?? [$svRow['Trang_thai_hoc'], 'ctu-tag--neutral'];
                        $isCB   = ($svRow['Trang_thai_hoc'] === 'Canh_bao');
                    ?>
                        <tr class="<?= $isCB ? 'row-danger' : '' ?>">
                            <td class="text-center num text-secondary"><?= $i + 1 ?></td>
                            <td class="code"><?= e($svRow['Ma_SV']) ?></td>
                            <td>
                                <div class="fw-semibold">
                                    <?= e($svRow['Ho_ten']) ?>
                                    <?php if ($row['no_f_cnt'] > 0): ?>
                                        <span class="ctu-tag ctu-tag--danger ms-1 num">Nợ <?= $row['no_f_cnt'] ?> môn F</span>
                                    <?php endif; ?>
                                    <?php if ($row['notes_cnt'] > 0): ?>
                                        <span class="ctu-tag ctu-tag--info ms-1 num"><?= $row['notes_cnt'] ?> ghi chú</span>
                                    <?php endif; ?>
                                </div>
                                <div class="small text-secondary"><?= e($svRow['Email']) ?></div>
                            </td>
                            <td class="text-center num fw-semibold">
                                <?= $row['tc_tl'] ?> / <?= $row['tc_ct'] ?> TC
                            </td>
                            <td class="text-center num">
                                <?php if ($row['cpa'] !== null): ?>
                                    <span class="fw-bold <?= (float)$row['cpa'] < 2.0 ? 'text-danger' : '' ?>">
                                        <?= number_format((float)$row['cpa'], 2) ?>
                                    </span>
                                    <div class="small text-secondary"><?= e($row['xep_loai']) ?></div>
                                <?php else: ?>
                                    <span class="text-secondary">&mdash;</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center num"><?= $row['tc_study'] ?> TC</td>
                            <td class="text-center num fw-semibold text-primary"><?= $row['tc_khht'] ?> TC</td>
                            <td class="text-center num"><?= $row['tc_dkhp'] ?> TC</td>
                            <td class="text-center">
                                <span class="ctu-tag <?= e($stMeta[1]) ?>"><?= e($stMeta[0]) ?></span>
                            </td>
                            <td class="text-center">
                                <button type="button"
                                        class="ctu-btn ctu-btn--primary ctu-btn--sm"
                                        onclick='openSvDetailModal(<?= json_encode($svRow["Ma_SV"]) ?>)'>
                                    Xem chi tiết
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<!-- MODAL XEM CHI TIẾT & TƯ VẤN HỌC VỤ SINH VIÊN (3 PHẦN RÕ RÀNG) -->
<div class="modal fade ctu-modal" id="modalSvDetail" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="mdSvTitle">Chi tiết sinh viên</h5>
                    <div class="small text-secondary num" id="mdSvSub"></div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <!-- PHẦN 1: TỔNG QUAN KẾT QUẢ & HỌC PHẦN CHƯA ĐẠT -->
                <div class="mb-4">
                    <div class="d-flex align-items-center justify-content-between border-bottom pb-2 mb-2">
                        <h6 class="fw-bold text-primary mb-0">1. Tổng quan kết quả &amp; Học phần chưa đạt</h6>
                        <a href="#" id="mdFullLink" class="small fw-semibold">Xem bảng điểm &amp; KHHT toàn khóa &rsaquo;</a>
                    </div>
                    <div class="row g-2 mb-3 num" id="mdOverviewGrid"></div>
                    <div id="mdFailedWrap"></div>
                </div>

                <!-- PHẦN 2: KHHT & TÌNH HÌNH ĐKHP KỲ TỚI -->
                <div class="mb-4">
                    <div class="d-flex align-items-center justify-content-between border-bottom pb-2 mb-2">
                        <h6 class="fw-bold text-primary mb-0">2. KHHT &amp; Tình hình ĐKHP <?= e($regHK . ' · ' . $regTenNH) ?></h6>
                        <span class="small text-secondary num" id="mdNextStats"></span>
                    </div>
                    <div id="mdNextTableWrap"></div>
                </div>

                <!-- PHẦN 3: GHI CHÚ TƯ VẤN HỌC VỤ -->
                <div>
                    <div class="d-flex align-items-center justify-content-between border-bottom pb-2 mb-2">
                        <h6 class="fw-bold text-primary mb-0">3. Ghi chú tư vấn học vụ</h6>
                        <span class="small text-secondary">Đồng bộ hiển thị trên trang chủ Sinh viên</span>
                    </div>

                    <form method="POST" action="co_van.php" class="p-3 rounded-2 mb-3" style="background:#f6f9fc;border:1px solid var(--ctu-border);">
                        <input type="hidden" name="action" value="add_advising_note">
                        <input type="hidden" name="lop" value="<?= e($selLop) ?>">
                        <input type="hidden" name="keep_tinh_trang" value="<?= e($selTinhTrang) ?>">
                        <input type="hidden" name="keep_q" value="<?= e($keyword) ?>">
                        <input type="hidden" name="ma_sv" id="mdNoteMaSV" value="">

                        <div class="row g-2 align-items-end mb-2">
                            <div class="col-md-5">
                                <label for="mdNoteMucDo" class="form-label small fw-semibold mb-1">Mức độ tư vấn</label>
                                <select id="mdNoteMucDo" name="muc_do" class="ctu-select w-100">
                                    <option value="Thong_thuong">Thông thường — Lời khuyên học vụ</option>
                                    <option value="Canh_bao">Cảnh báo — Cần lưu ý điều chỉnh sớm</option>
                                </select>
                            </div>
                            <div class="col-md-7 text-md-end small text-secondary">
                                Học kỳ ghi nhận: <strong><?= e($studyHK . ' · ' . $studyTenNH) ?></strong>
                            </div>
                        </div>
                        <div class="mb-2">
                            <label for="mdNoteContent" class="form-label small fw-semibold mb-1">Nội dung lời khuyên / nhắc nhở học vụ</label>
                            <textarea id="mdNoteContent" name="noi_dung" rows="3" class="form-control" required
                                      placeholder="Nhập nhận xét học vụ, lưu ý đăng ký môn tiên quyết, trả nợ môn F hoặc điều chỉnh KHHT kỳ tới..."></textarea>
                        </div>
                        <div class="text-end">
                            <button type="submit" class="ctu-btn ctu-btn--primary ctu-btn--sm">
                                <i class="fa-regular fa-paper-plane" aria-hidden="true"></i> Lưu &amp; gửi ghi chú tư vấn
                            </button>
                        </div>
                    </form>

                    <div id="mdNotesHistory"></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
            </div>
        </div>
    </div>
</div>

<script>
const SV_DETAIL_MAP = <?= json_encode($modalPayload, JSON_UNESCAPED_UNICODE) ?>;
const CURRENT_LOP   = <?= json_encode($selLop, JSON_UNESCAPED_UNICODE) ?>;
const KEEP_TT       = <?= json_encode($selTinhTrang, JSON_UNESCAPED_UNICODE) ?>;
const KEEP_Q        = <?= json_encode($keyword, JSON_UNESCAPED_UNICODE) ?>;

function escHtml(s) {
    return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function openSvDetailModal(maSV) {
    const sv = SV_DETAIL_MAP[maSV];
    if (!sv) return;

    document.getElementById('mdSvTitle').innerHTML =
        escHtml(sv.ho_ten) + ' &middot; <span class="num">' + escHtml(sv.ma_sv) + '</span> ' +
        '<span class="ctu-tag ' + escHtml(sv.tt_class) + ' ms-1" style="font-size:0.75rem;">' + escHtml(sv.trang_thai) + '</span>';
    document.getElementById('mdSvSub').textContent = 'Lớp ' + CURRENT_LOP + ' · Email: ' + sv.email + ' · SĐT: ' + sv.sdt;
    document.getElementById('mdFullLink').href = sv.full_url;
    document.getElementById('mdNoteMaSV').value = sv.ma_sv;
    document.getElementById('mdNoteContent').value = '';
    document.getElementById('mdNoteMucDo').value = sv.trang_thai === 'Cảnh báo học vụ' ? 'Canh_bao' : 'Thong_thuong';

    // Phần 1: Tổng quan & môn F chưa đạt
    document.getElementById('mdOverviewGrid').innerHTML =
        '<div class="col-6 col-md-3"><div class="p-2 rounded-2 border bg-light">' +
            '<div class="small text-secondary">CPA hệ 4</div>' +
            '<div class="fw-bold fs-6">' + escHtml(sv.cpa) + ' / 4.00</div>' +
            '<div class="small text-secondary">' + escHtml(sv.xep_loai) + '</div>' +
        '</div></div>' +
        '<div class="col-6 col-md-3"><div class="p-2 rounded-2 border bg-light">' +
            '<div class="small text-secondary">Tín chỉ tích lũy</div>' +
            '<div class="fw-bold fs-6 text-primary">' + sv.tc_tl + ' / ' + sv.tc_ct + ' TC</div>' +
            '<div class="small text-secondary">Hoàn thành ' + sv.pct + '%</div>' +
        '</div></div>' +
        '<div class="col-6 col-md-3"><div class="p-2 rounded-2 border bg-light">' +
            '<div class="small text-secondary">KHHT kỳ tới</div>' +
            '<div class="fw-bold fs-6">' + sv.tc_khht_next + ' TC</div>' +
            '<div class="small text-secondary">Dự kiến đăng ký</div>' +
        '</div></div>' +
        '<div class="col-6 col-md-3"><div class="p-2 rounded-2 border bg-light">' +
            '<div class="small text-secondary">Đã ĐKHP kỳ tới</div>' +
            '<div class="fw-bold fs-6">' + sv.tc_dkhp_next + ' TC</div>' +
            '<div class="small text-secondary">Chính thức</div>' +
        '</div></div>';

    const failedWrap = document.getElementById('mdFailedWrap');
    if (!sv.unpassed_f || sv.unpassed_f.length === 0) {
        failedWrap.innerHTML = '<div class="small text-success fw-semibold"><i class="fa-solid fa-circle-check me-1"></i>Sinh viên hiện không có học phần nợ điểm F chưa trả nợ.</div>';
    } else {
        let fRows = sv.unpassed_f.map(f =>
            '<tr><td class="code">' + escHtml(f.ma_mon) + '</td><td>' + escHtml(f.ten_mon) + '</td>' +
            '<td class="text-center num">' + f.so_tc + '</td>' +
            '<td class="text-center num text-danger fw-bold">' + escHtml(f.diem_so) + ' (F)</td>' +
            '<td class="text-center num">' + escHtml(f.hoc_ky) + '</td></tr>'
        ).join('');
        failedWrap.innerHTML =
            '<div class="small fw-semibold text-danger mb-1">Các học phần đang nợ điểm F chưa trả nợ (' + sv.unpassed_f.length + ' môn):</div>' +
            '<div class="ctu-table-wrap"><table class="ctu-table"><thead><tr>' +
            '<th style="width:85px;">Mã HP</th><th>Tên học phần</th><th class="text-center" style="width:55px;">TC</th>' +
            '<th class="text-center" style="width:90px;">Điểm</th><th class="text-center" style="width:120px;">Học kỳ</th>' +
            '</tr></thead><tbody>' + fRows + '</tbody></table></div>';
    }

    // Phần 2: KHHT & ĐKHP kỳ tới
    document.getElementById('mdNextStats').textContent = 'KHHT: ' + sv.tc_khht_next + ' TC · Đã ĐKHP: ' + sv.tc_dkhp_next + ' TC';
    const nextWrap = document.getElementById('mdNextTableWrap');
    if (!sv.next_courses || sv.next_courses.length === 0) {
        nextWrap.innerHTML = '<div class="small text-secondary">Sinh viên chưa lập KHHT và chưa đăng ký học phần nào cho kỳ tới.</div>';
    } else {
        let nRows = sv.next_courses.map(c => {
            let badge = c.da_dkhp
                ? '<span class="ctu-tag ctu-tag--success">Đã ĐKHP' + (c.ma_lop ? ' · ' + escHtml(c.ma_lop) : '') + '</span>'
                : (c.cho_dkhp
                    ? '<span class="ctu-tag ctu-tag--warning">Chờ lưu ĐKHP</span>'
                    : '<span class="ctu-tag ctu-tag--neutral">Chưa ĐKHP</span>');
            let ctBadge = c.la_cai_thien ? ' <span class="ctu-tag ctu-tag--warning ms-1">Cải thiện</span>' : '';
            return '<tr><td class="code">' + escHtml(c.ma_mon) + '</td><td>' + escHtml(c.ten_mon) + ctBadge + '</td>' +
                   '<td class="text-center num">' + c.so_tc + '</td><td class="text-center">' + badge + '</td></tr>';
        }).join('');
        nextWrap.innerHTML =
            '<div class="ctu-table-wrap"><table class="ctu-table"><thead><tr>' +
            '<th style="width:85px;">Mã HP</th><th>Tên học phần dự kiến</th><th class="text-center" style="width:55px;">TC</th>' +
            '<th class="text-center" style="width:165px;">Trạng thái ĐKHP</th>' +
            '</tr></thead><tbody>' + nRows + '</tbody></table></div>';
    }

    // Phần 3: Lịch sử ghi chú tư vấn
    const notesWrap = document.getElementById('mdNotesHistory');
    if (!sv.notes || sv.notes.length === 0) {
        notesWrap.innerHTML = '<div class="small text-secondary">Chưa có ghi chú tư vấn học vụ nào được gửi cho sinh viên này.</div>';
    } else {
        let html = '<div class="d-flex flex-column gap-2">';
        for (const n of sv.notes) {
            const isWarn = n.muc_do === 'Canh_bao';
            const delForm = n.can_del
                ? '<form method="POST" action="co_van.php" class="d-inline" onsubmit="return confirm(\'Xóa ghi chú tư vấn này?\');">' +
                  '<input type="hidden" name="action" value="delete_advising_note">' +
                  '<input type="hidden" name="lop" value="' + escHtml(CURRENT_LOP) + '">' +
                  '<input type="hidden" name="keep_tinh_trang" value="' + escHtml(KEEP_TT) + '">' +
                  '<input type="hidden" name="keep_q" value="' + escHtml(KEEP_Q) + '">' +
                  '<input type="hidden" name="ma_sv" value="' + escHtml(sv.ma_sv) + '">' +
                  '<input type="hidden" name="ma_tu_van" value="' + n.id + '">' +
                  '<button type="submit" class="btn btn-link btn-sm text-danger p-0 ms-2" style="font-size:0.75rem;text-decoration:none;">Xóa</button></form>'
                : '';
            html +=
                '<div class="p-2 px-3 rounded-2" style="background:' + (isWarn ? '#fff5f5' : '#ffffff') + ';border:1px solid ' + (isWarn ? '#f1b5b2' : '#d5e0ec') + ';">' +
                    '<div class="d-flex align-items-center justify-content-between flex-wrap gap-1 mb-1">' +
                        '<div><span class="ctu-tag ' + (isWarn ? 'ctu-tag--danger' : 'ctu-tag--info') + '">' + (isWarn ? 'Cảnh báo' : 'Thông thường') + '</span> ' +
                        '<strong class="small ms-1">' + escHtml(n.nguoi_gui) + '</strong> ' +
                        '<span class="small text-secondary">&middot; ' + escHtml(n.hoc_ky) + '</span></div>' +
                        '<div class="small text-secondary num">' + escHtml(n.ngay_tao) + delForm + '</div>' +
                    '</div>' +
                    '<div class="small" style="white-space:pre-line;">' + escHtml(n.noi_dung) + '</div>' +
                '</div>';
        }
        html += '</div>';
        notesWrap.innerHTML = html;
    }

    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalSvDetail')).show();
}

<?php if ($openSvModal !== '' && isset($modalPayload[$openSvModal])): ?>
document.addEventListener('DOMContentLoaded', function () {
    openSvDetailModal(<?= json_encode($openSvModal) ?>);
});
<?php endif; ?>
</script>

<?php renderLayoutFooter(); ?>
