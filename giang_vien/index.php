<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';

$user = requireRole(['GIANG_VIEN', 'CO_VAN_HOC_TAP']);
$maCB = $user['username'];

// 1. Hồ sơ cán bộ & vai trò
$stCB = $pdo->prepare("
    SELECT cb.*, dv.Ten_DV, dv.Loai_DV, dv.Email AS DV_Email, dv.SDT AS DV_SDT
    FROM CAN_BO cb
    JOIN DON_VI dv ON cb.Ma_DV = dv.Ma_DV
    WHERE cb.Ma_CB = :cb
    LIMIT 1
");
$stCB->execute(['cb' => $maCB]);
$cb = $stCB->fetch();

if (!$cb) {
    renderLayoutHeader($pdo, 'giang_vien', 'Tổng quan & Lịch dạy', 'index');
    echo '<div class="ctu-alert ctu-alert--danger">Không tìm thấy hồ sơ cán bộ trong hệ thống.</div>';
    renderLayoutFooter();
    exit;
}

$stRoles = $pdo->prepare("
    SELECT vt.Ma_vai_tro, vt.Ten_vai_tro
    FROM PHAN_QUYEN pq
    JOIN VAI_TRO vt ON pq.Ma_vai_tro = vt.Ma_vai_tro
    WHERE pq.Ten_dang_nhap = :cb
    ORDER BY FIELD(vt.Ma_vai_tro, 'QUAN_TRI_DAO_TAO', 'GIANG_VIEN', 'CO_VAN_HOC_TAP', 'SINH_VIEN')
");
$stRoles->execute(['cb' => $maCB]);
$cbRoles = $stRoles->fetchAll();

// 2. Học kỳ hiện hành & học kỳ mở ĐKHP
$studySem = getCurrentStudySemester($pdo);
$regSem   = getActiveRegistrationSemester($pdo);

$studyNH  = $studySem['Ma_nam_hoc'] ?? 'NH2627';
$studyHK  = $studySem['Ma_HK'] ?? 'HK1';
$studyKey = $studyNH . '|' . $studyHK;

$regNH    = $regSem['Ma_nam_hoc'] ?? 'NH2627';
$regHK    = $regSem['Ma_HK'] ?? 'HK2';
$regKey   = $regNH . '|' . $regHK;

// 3. Thống kê động theo thời gian thực
// 3a. Lớp giảng dạy kỳ hiện tại (HK1 2026-2027)
$stStatCur = $pdo->prepare("
    SELECT COUNT(*) AS so_lop,
           COALESCE(SUM(l.Si_so_hien_tai), 0) AS tong_sv,
           SUM(CASE WHEN l.Da_chot_diem = 0 AND l.Trang_thai_lop <> 'Da_chot_diem' THEN 1 ELSE 0 END) AS chua_chot
    FROM GIANG_DAY gd
    JOIN LOP_HOC_PHAN l ON gd.Ma_lop = l.Ma_lop
    WHERE gd.Ma_CB = :cb
      AND l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk
      AND l.Trang_thai_lop <> 'Da_huy'
");
$stStatCur->execute(['cb' => $maCB, 'nh' => $studyNH, 'hk' => $studyHK]);
$statCur = $stStatCur->fetch();
$cntLopCur     = (int)($statCur['so_lop'] ?? 0);
$cntSvCur      = (int)($statCur['tong_sv'] ?? 0);
$cntChuaChot   = (int)($statCur['chua_chot'] ?? 0);

// 3b. Lớp phân công kỳ sắp tới (HK2 2026-2027)
$stStatNext = $pdo->prepare("
    SELECT COUNT(*) AS so_lop, COALESCE(SUM(l.Si_so_hien_tai), 0) AS tong_sv
    FROM GIANG_DAY gd
    JOIN LOP_HOC_PHAN l ON gd.Ma_lop = l.Ma_lop
    WHERE gd.Ma_CB = :cb
      AND l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk
      AND l.Trang_thai_lop <> 'Da_huy'
");
$stStatNext->execute(['cb' => $maCB, 'nh' => $regNH, 'hk' => $regHK]);
$statNext = $stStatNext->fetch();
$cntLopNext = (int)($statNext['so_lop'] ?? 0);

// 3c. Đợt nhập điểm học kỳ hiện tại
$nhapDiemPeriod = isPeriodOpen($pdo, 'NHAP_DIEM', $studyNH, $studyHK);

// 3d. Thống kê cố vấn học tập
$stAdv = $pdo->prepare("
    SELECT COUNT(DISTINCT lcn.Ma_lop_CN) AS so_lop_cn,
           COUNT(sv.Ma_SV) AS tong_sv_cv,
           SUM(CASE WHEN sv.Trang_thai_hoc = 'Canh_bao' THEN 1 ELSE 0 END) AS sv_canh_bao
    FROM LOP_CHUYEN_NGANH lcn
    LEFT JOIN SINH_VIEN sv ON lcn.Ma_lop_CN = sv.Ma_lop_CN
    WHERE lcn.Ma_CB_co_van = :cb
");
$stAdv->execute(['cb' => $maCB]);
$statAdv = $stAdv->fetch();
$cntLopCV    = (int)($statAdv['so_lop_cn'] ?? 0);
$cntSvCV     = (int)($statAdv['tong_sv_cv'] ?? 0);
$cntSvCanhBao = (int)($statAdv['sv_canh_bao'] ?? 0);

// 4. Dữ liệu Lưới Lịch giảng dạy tuần trực quan (mặc định kỳ đang học HK1 2026-2027)
$allHKNH = $pdo->query("
    SELECT h.Ma_nam_hoc, nh.Ten_nam_hoc, nh.Nam_bat_dau, h.Ma_HK, hk.Ten_HK, hk.Thu_tu,
           h.Ngay_bat_dau, h.Ngay_ket_thuc, h.Trang_thai
    FROM HOC_KY_NAM_HOC h
    JOIN NAM_HOC nh ON h.Ma_nam_hoc = nh.Ma_nam_hoc
    JOIN HOC_KY hk ON h.Ma_HK = hk.Ma_HK
    ORDER BY nh.Nam_bat_dau DESC, hk.Thu_tu DESC
")->fetchAll();
$hknhMap = [];
foreach ($allHKNH as $t) {
    $hknhMap[$t['Ma_nam_hoc'] . '|' . $t['Ma_HK']] = $t;
}

// Danh sách học kỳ GV từng giảng dạy + luôn có kỳ hiện tại và kỳ tới
$stTaughtTerms = $pdo->prepare("
    SELECT DISTINCT l.Ma_nam_hoc, l.Ma_HK, nh.Ten_nam_hoc, nh.Nam_bat_dau, hk.Ten_HK, hk.Thu_tu
    FROM GIANG_DAY gd
    JOIN LOP_HOC_PHAN l ON gd.Ma_lop = l.Ma_lop
    JOIN NAM_HOC nh ON l.Ma_nam_hoc = nh.Ma_nam_hoc
    JOIN HOC_KY hk ON l.Ma_HK = hk.Ma_HK
    WHERE gd.Ma_CB = :cb
    ORDER BY nh.Nam_bat_dau DESC, hk.Thu_tu DESC
");
$stTaughtTerms->execute(['cb' => $maCB]);
$termOptions = [];
if (isset($hknhMap[$studyKey])) {
    $termOptions[$studyKey] = $hknhMap[$studyKey]['Ten_HK'] . ' · ' . $hknhMap[$studyKey]['Ten_nam_hoc'] . ' — Hiện tại';
}
if (isset($hknhMap[$regKey]) && !isset($termOptions[$regKey])) {
    $termOptions[$regKey] = $hknhMap[$regKey]['Ten_HK'] . ' · ' . $hknhMap[$regKey]['Ten_nam_hoc'] . ' — Kỳ mở ĐKHP';
}
foreach ($stTaughtTerms->fetchAll() as $tt) {
    $k = $tt['Ma_nam_hoc'] . '|' . $tt['Ma_HK'];
    if (!isset($termOptions[$k])) {
        $termOptions[$k] = $tt['Ten_HK'] . ' · ' . $tt['Ten_nam_hoc'];
    }
}

$selTermKey = (string)($_GET['term'] ?? '');
if ($selTermKey === '' || !isset($hknhMap[$selTermKey])) {
    $selTermKey = $studyKey;
}
[$selNH, $selHK] = explode('|', $selTermKey);
$selTermInfo  = $hknhMap[$selTermKey];
$selWeekMeta  = getSemesterWeekMeta($selHK);
$selTotalWks  = (int)$selWeekMeta['total_weeks'];

// Tính tuần hôm nay theo đồng hồ máy chủ (nhảy về đúng kỳ hiện tại & tuần hiện tại)
$todayDT       = new DateTimeImmutable('today');
$studyStartDT  = new DateTimeImmutable($hknhMap[$studyKey]['Ngay_bat_dau']);
$studyTotalWks = (int)getSemesterWeekMeta($studyHK)['total_weeks'];
$diffStudyDays = (int)$studyStartDT->diff($todayDT)->format('%r%a');
$calcStudyWk   = (int)floor($diffStudyDays / 7) + 1;
$todayWeek     = ($calcStudyWk >= 1 && $calcStudyWk <= $studyTotalWks) ? $calcStudyWk : 1;

$termStartDT = new DateTimeImmutable($selTermInfo['Ngay_bat_dau']);
$diffSelDays = (int)$termStartDT->diff($todayDT)->format('%r%a');
$calcSelWk   = (int)floor($diffSelDays / 7) + 1;

$selWeek = isset($_GET['week']) ? (int)$_GET['week'] : 0;
if ($selWeek < 1 || $selWeek > $selTotalWks) {
    // Nếu ngày hiện tại nằm trong học kỳ đang chọn, nhảy đúng tuần thực tế; ngược lại chọn Tuần 1
    $selWeek = ($calcSelWk >= 1 && $calcSelWk <= $selTotalWks) ? $calcSelWk : 1;
}

// Truy vấn các lớp học phần của giảng viên trong học kỳ đang chọn
$stTeach = $pdo->prepare("
    SELECT l.Ma_lop, l.Ma_nhom, l.Ma_mon, l.Si_so_hien_tai, l.Si_so_toi_da,
           l.Khong_xep_TKB, l.Tuan_hoc, l.Trang_thai_lop, l.Da_chot_diem,
           m.Ten_mon, m.So_tin_chi,
           lh.Thu, lh.Tiet_bat_dau, lh.So_tiet, lh.Ma_phong
    FROM GIANG_DAY gd
    JOIN LOP_HOC_PHAN l ON gd.Ma_lop = l.Ma_lop
    JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
    LEFT JOIN LICH_HOC lh ON l.Ma_lop = lh.Ma_lop
    WHERE gd.Ma_CB = :cb
      AND l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk
      AND l.Trang_thai_lop <> 'Da_huy'
    ORDER BY lh.Thu ASC, lh.Tiet_bat_dau ASC, l.Ma_lop ASC
");
$stTeach->execute(['cb' => $maCB, 'nh' => $selNH, 'hk' => $selHK]);
$teachClasses = $stTeach->fetchAll();

// Xây dựng lưới TKB tuần $selWeek
$gridCells    = [];
$coveredSlots = [];
$shCells      = [];
$noTkbClasses = [];
$maxPeriodUsed = 10;

foreach ($teachClasses as $cl) {
    $wks = array_filter(array_map('intval', explode(',', (string)$cl['Tuan_hoc'])));
    if ((int)$cl['Khong_xep_TKB'] === 1 || empty($cl['Thu']) || empty($cl['Tiet_bat_dau'])) {
        $noTkbClasses[] = $cl;
        continue;
    }
    if (!empty($wks) && !in_array($selWeek, $wks, true)) {
        continue;
    }
    $thu = (int)$cl['Thu'];
    $tbd = (int)$cl['Tiet_bat_dau'];
    $len = max(1, (int)$cl['So_tiet']);
    if ($tbd + $len - 1 > $maxPeriodUsed) {
        $maxPeriodUsed = min(12, $tbd + $len - 1);
    }
    $gridCells[$thu][$tbd] = $cl;
    for ($p = $tbd + 1; $p < $tbd + $len; $p++) {
        $coveredSlots[$thu][$p] = true;
    }
}

// Truy vấn lịch SHCVHT của các lớp chuyên ngành mà giảng viên làm Cố vấn học tập
$stAdvSh = $pdo->prepare("
    SELECT sh.Ma_lop_CN, lcn.Ten_lop_CN, sh.Thu, sh.Tiet_bat_dau, sh.So_tiet, sh.Ma_phong, sh.Tuan_sinh_hoat, sh.Ghi_chu
    FROM LICH_SHCVHT sh
    JOIN LOP_CHUYEN_NGANH lcn ON sh.Ma_lop_CN = lcn.Ma_lop_CN
    WHERE lcn.Ma_CB_co_van = :cb
      AND sh.Ma_nam_hoc = :nh AND sh.Ma_HK = :hk
    ORDER BY sh.Thu ASC, sh.Tiet_bat_dau ASC, sh.Ma_lop_CN ASC
");
$stAdvSh->execute(['cb' => $maCB, 'nh' => $selNH, 'hk' => $selHK]);
foreach ($stAdvSh->fetchAll() as $sh) {
    $shWks = parseShcvhtWeeks((string)$sh['Tuan_sinh_hoat'], $selTotalWks);
    if (in_array($selWeek, $shWks, true)) {
        $shThu  = (int)$sh['Thu'];
        $shTiet = (int)$sh['Tiet_bat_dau'];
        $shCells[$shThu][$shTiet][] = $sh;
        if ($shTiet > $maxPeriodUsed) {
            $maxPeriodUsed = min(12, $shTiet);
        }
    }
}

$wkStartDT   = $termStartDT->modify('+' . (($selWeek - 1) * 7) . ' days');
$wkEndDT     = $wkStartDT->modify('+6 days');
$isCurWkTet  = in_array($selWeek, $selWeekMeta['tet_weeks'], true);
$isCurWkExam = in_array($selWeek, $selWeekMeta['exam_weeks'], true);
$pastStudyWks = array_filter($selWeekMeta['study_weeks_array'], fn($w) => $w <= $selWeek);
$nearestStudyWk = !empty($pastStudyWks) ? max($pastStudyWks) : 1;
$todayIsoDate = $todayDT->format('Y-m-d');

$periodTimes = [];
foreach (getCtuPeriodTimes() as $pNum => $pPair) {
    $periodTimes[$pNum] = $pPair[0] . '–' . $pPair[1];
}
$dayNames = [2 => 'Thứ 2', 3 => 'Thứ 3', 4 => 'Thứ 4', 5 => 'Thứ 5', 6 => 'Thứ 6', 7 => 'Thứ 7', 8 => 'Chủ nhật'];

$avatarChar = getAvatarInitial($cb['Ho_ten']);

renderLayoutHeader($pdo, 'giang_vien', 'Tổng quan & Lịch dạy', 'index');
?>

<section class="ctu-section">
    <div class="ctu-section-head">
        <div>
            <h1 class="ctu-section-title">Tổng quan công tác Giảng dạy &amp; Cố vấn học tập</h1>
            <div class="text-secondary small mt-1">
                <?= e(trim(($cb['Hoc_ham_hoc_vi'] ?? '') . ' ' . $cb['Ho_ten'])) ?> &middot; MSCB: <strong class="num"><?= e($cb['Ma_CB']) ?></strong> &middot; <?= e($cb['Ten_DV']) ?>
            </div>
        </div>
        <div class="d-flex align-items-center gap-2">
            <?php if ($nhapDiemPeriod['is_open']): ?>
                <span class="ctu-tag ctu-tag--success">Đợt nhập điểm <?= e($studyHK) ?> đang mở</span>
            <?php else: ?>
                <span class="ctu-tag ctu-tag--neutral">Đợt nhập điểm <?= e($studyHK) ?> đang đóng</span>
            <?php endif; ?>
        </div>
    </div>

    <!-- Dải thống kê động -->
    <div class="ctu-metrics">
        <div class="ctu-metric">
            <div class="ctu-metric-label">Giảng dạy <?= e($studyHK . ' · ' . ($studySem['Ten_nam_hoc'] ?? '')) ?></div>
            <div class="ctu-metric-value ctu-metric-value--blue"><?= $cntLopCur ?> lớp</div>
            <div class="ctu-metric-note">Tổng <?= number_format($cntSvCur) ?> lượt sinh viên đăng ký</div>
        </div>
        <div class="ctu-metric">
            <div class="ctu-metric-label">Phân công <?= e($regHK . ' · ' . ($regSem['Ten_nam_hoc'] ?? '')) ?></div>
            <div class="ctu-metric-value"><?= $cntLopNext ?> lớp</div>
            <div class="ctu-metric-note">Tự động cập nhật khi Quản trị viên mở lớp</div>
        </div>
        <div class="ctu-metric">
            <div class="ctu-metric-label">Tiến độ chốt điểm <?= e($studyHK) ?></div>
            <div class="ctu-metric-value <?= $cntChuaChot > 0 ? 'ctu-metric-value--danger' : '' ?>">
                <?= $cntChuaChot ?> lớp chưa chốt
            </div>
            <div class="ctu-metric-note">
                <?= $nhapDiemPeriod['is_open'] ? 'Đợt nhập điểm đang mở' : 'Đợt nhập điểm đang đóng' ?>
            </div>
        </div>
        <div class="ctu-metric">
            <div class="ctu-metric-label">Cố vấn học tập</div>
            <div class="ctu-metric-value"><?= $cntLopCV ?> lớp CN</div>
            <div class="ctu-metric-note">
                <?= $cntSvCV ?> sinh viên<?= $cntSvCanhBao > 0 ? " · {$cntSvCanhBao} SV cảnh báo" : '' ?>
            </div>
        </div>
    </div>

    <!-- Hồ sơ cán bộ & Truy cập nhanh -->
    <div class="ctu-profile-grid">
        <div class="ctu-box">
            <div class="ctu-profile-hero">
                <span class="ctu-avatar--lg" aria-hidden="true"><?= e($avatarChar) ?></span>
                <div>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <h2 class="h6 fw-bold mb-0"><?= e(trim(($cb['Hoc_ham_hoc_vi'] ?? '') . ' ' . $cb['Ho_ten'])) ?></h2>
                        <?php foreach ($cbRoles as $rl): ?>
                            <span class="ctu-tag ctu-tag--info"><?= e($rl['Ten_vai_tro']) ?></span>
                        <?php endforeach; ?>
                    </div>
                    <div class="text-secondary small mt-1 num">
                        MSCB: <strong><?= e($cb['Ma_CB']) ?></strong> &middot; <?= e($cb['Chuc_vu'] ?: 'Giảng viên') ?> &middot; <?= e($cb['Ten_DV']) ?>
                    </div>
                </div>
            </div>

            <table class="ctu-info-table">
                <tbody>
                    <tr>
                        <th style="width:175px;">Mã số cán bộ</th>
                        <td class="code"><?= e($cb['Ma_CB']) ?></td>
                    </tr>
                    <tr>
                        <th>Họ và tên</th>
                        <td class="fw-semibold"><?= e($cb['Ho_ten']) ?></td>
                    </tr>
                    <tr>
                        <th>Học hàm / Học vị</th>
                        <td><?= e($cb['Hoc_ham_hoc_vi'] ?: '—') ?></td>
                    </tr>
                    <tr>
                        <th>Chức vụ</th>
                        <td><?= e($cb['Chuc_vu'] ?: 'Giảng viên') ?></td>
                    </tr>
                    <tr>
                        <th>Khoa / Đơn vị công tác</th>
                        <td><?= e($cb['Ten_DV']) ?> &ndash; Trường Công nghệ Thông tin và Truyền thông</td>
                    </tr>
                    <tr>
                        <th>Email công vụ</th>
                        <td><a href="mailto:<?= e($cb['Email']) ?>"><?= e($cb['Email']) ?></a></td>
                    </tr>
                    <tr>
                        <th>Số điện thoại</th>
                        <td class="num"><?= e($cb['SDT'] ?: '—') ?></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="d-flex flex-column gap-3">
            <div class="ctu-box ctu-box--alt">
                <h2 class="ctu-box-title">
                    <span>Trạng thái đợt Nhập điểm học phần</span>
                    <span class="ctu-tag <?= $nhapDiemPeriod['is_open'] ? 'ctu-tag--success' : 'ctu-tag--neutral' ?>">
                        <?= $nhapDiemPeriod['is_open'] ? 'Đang mở' : 'Đang đóng' ?>
                    </span>
                </h2>
                <?php
                $dotND = $nhapDiemPeriod['dot'] ?? null;
                if ($dotND) {
                    $ndStart = date('H:i d/m/Y', strtotime((string)$dotND['Thoi_gian_bat_dau']));
                    $ndEnd   = date('H:i d/m/Y', strtotime((string)$dotND['Thoi_gian_ket_thuc']));
                    $ndMsg   = $dotND['Ten_dot'] . ($nhapDiemPeriod['is_open'] ? ' đang mở' : ' đang đóng') . " · Thời gian: {$ndStart} đến {$ndEnd}.";
                } else {
                    $ndMsg   = str_replace(['(', ')'], ['', ''], (string)$nhapDiemPeriod['message']);
                }
                ?>
                <p class="small text-secondary mb-3 num"><?= e($ndMsg) ?></p>

                <div class="d-grid gap-2">
                    <a href="<?= e(appUrl('giang_vien/lop_day.php')) ?>" class="ctu-quick-link">
                        <span class="ctu-quick-link-title">Lớp giảng dạy &amp; Nhập điểm &mdash; <?= $cntLopCur ?> lớp <?= e($studyHK) ?></span>
                        <span class="ctu-quick-link-sub">Xem danh sách sinh viên, nhập điểm thang 10 và chốt bảng điểm lớp</span>
                    </a>
                    <a href="<?= e(appUrl('giang_vien/co_van.php')) ?>" class="ctu-quick-link">
                        <span class="ctu-quick-link-title">Lớp cố vấn học tập &mdash; <?= $cntLopCV ?> lớp &middot; <?= $cntSvCV ?> SV</span>
                        <span class="ctu-quick-link-sub">Theo dõi CPA, tín chỉ tích lũy, sinh viên cảnh báo &amp; tư vấn KHHT</span>
                    </a>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- LƯỚI LỊCH GIẢNG DẠY TUẦN TRỰC QUAN -->
<section class="ctu-section">
    <div class="ctu-section-head">
        <div>
            <h2 class="ctu-section-title">Lịch giảng dạy theo tuần — <?= e($selTermInfo['Ten_HK'] . ' · ' . $selTermInfo['Ten_nam_hoc']) ?></h2>
            <div class="text-secondary small mt-1">
                Cơ cấu QĐ 3266 &middot; <?= e($selWeekMeta['label']) ?>
            </div>
        </div>
        <span class="ctu-section-sub">
            Tuần <?= $selWeek ?>: <?= $wkStartDT->format('d/m/Y') ?> – <?= $wkEndDT->format('d/m/Y') ?>
        </span>
    </div>

    <form method="GET" action="index.php" class="ctu-filter-bar">
        <div class="ctu-filter-group">
            <div class="ctu-field">
                <label for="fGvTerm">Năm học – Học kỳ</label>
                <select id="fGvTerm" name="term" class="ctu-select num" style="min-width: 245px;" onchange="this.form.submit()">
                    <?php foreach ($termOptions as $k => $lbl): ?>
                        <option value="<?= e($k) ?>" <?= $selTermKey === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="ctu-field">
                <label for="fGvWeek">Tuần học</label>
                <select id="fGvWeek" name="week" class="ctu-select num" style="min-width: 315px;" onchange="this.form.submit()">
                    <?php for ($w = 1; $w <= $selTotalWks; $w++):
                        $ws = $termStartDT->modify('+' . (($w - 1) * 7) . ' days');
                        $we = $ws->modify('+6 days');
                        $tag = in_array($w, $selWeekMeta['tet_weeks'], true)
                            ? ' — Nghỉ Tết Nguyên đán'
                            : (in_array($w, $selWeekMeta['exam_weeks'], true) ? ' — Ôn tập & Thi' : '');
                    ?>
                        <option value="<?= $w ?>" <?= $selWeek === $w ? 'selected' : '' ?>>
                            Tuần <?= $w ?>: <?= $ws->format('d/m/Y') ?> – <?= $we->format('d/m/Y') ?><?= $tag ?>
                        </option>
                    <?php endfor; ?>
                </select>
            </div>
        </div>

        <div class="d-flex align-items-center gap-1">
            <a class="ctu-btn ctu-btn--secondary ctu-btn--sm <?= $selWeek <= 1 ? 'disabled' : '' ?>"
               href="<?= e(appUrl('giang_vien/index.php?term=' . urlencode($selTermKey) . '&week=' . max(1, $selWeek - 1))) ?>">
                &lsaquo; Tuần trước
            </a>
            <a class="ctu-btn ctu-btn--primary ctu-btn--sm"
               href="<?= e(appUrl('giang_vien/index.php?term=' . urlencode($studyKey) . '&week=' . $todayWeek)) ?>">
                Hôm nay
            </a>
            <a class="ctu-btn ctu-btn--secondary ctu-btn--sm <?= $selWeek >= $selTotalWks ? 'disabled' : '' ?>"
               href="<?= e(appUrl('giang_vien/index.php?term=' . urlencode($selTermKey) . '&week=' . min($selTotalWks, $selWeek + 1))) ?>">
                Tuần sau &rsaquo;
            </a>
        </div>
    </form>

    <?php if ($isCurWkTet): ?>
        <div class="ctu-alert ctu-alert--warning d-flex align-items-center justify-content-between flex-wrap gap-2">
            <span><strong>Tuần <?= $selWeek ?> &middot; <?= $wkStartDT->format('d/m') ?> – <?= $wkEndDT->format('d/m/Y') ?></strong> thuộc giai đoạn Nghỉ Tết Nguyên đán &mdash; không có lịch lên lớp.</span>
            <a href="<?= e(appUrl('giang_vien/index.php?term=' . urlencode($selTermKey) . '&week=' . $nearestStudyWk)) ?>"
               class="ctu-btn ctu-btn--secondary ctu-btn--sm">
                Xem tuần <?= $nearestStudyWk ?>
            </a>
        </div>
    <?php elseif ($isCurWkExam): ?>
        <div class="ctu-alert ctu-alert--info d-flex align-items-center justify-content-between flex-wrap gap-2">
            <span><strong>Tuần <?= $selWeek ?> &middot; <?= $wkStartDT->format('d/m') ?> – <?= $wkEndDT->format('d/m/Y') ?></strong> thuộc giai đoạn Ôn tập &amp; Thi kết thúc học phần &mdash; không có lịch lên lớp.</span>
            <a href="<?= e(appUrl('giang_vien/index.php?term=' . urlencode($selTermKey) . '&week=' . $nearestStudyWk)) ?>"
               class="ctu-btn ctu-btn--primary ctu-btn--sm">
                Xem tuần <?= $nearestStudyWk ?>
            </a>
        </div>
    <?php endif; ?>

    <div class="ctu-table-wrap">
        <table class="ctu-tkb-table">
            <thead>
                <tr>
                    <th style="width: 96px;">Tiết / Giờ</th>
                    <?php for ($d = 2; $d <= 8; $d++):
                        $dayDT = $wkStartDT->modify('+' . ($d - 2) . ' days');
                        $isTodayCol = ($dayDT->format('Y-m-d') === $todayIsoDate);
                    ?>
                        <th class="<?= $isTodayCol ? 'ctu-tkb-today-col' : '' ?>">
                            <div><?= $dayNames[$d] ?></div>
                            <div class="small fw-normal num" style="font-size:0.72rem;color:<?= $isTodayCol ? 'var(--ctu-primary)' : 'var(--ctu-text-secondary)' ?>;">
                                <?= $dayDT->format('d/m') ?>
                            </div>
                        </th>
                    <?php endfor; ?>
                </tr>
            </thead>
            <tbody>
                <tr class="ctu-tkb-divider">
                    <td colspan="8">Buổi sáng &mdash; Tiết 1–5 &middot; 07:00 – 11:30</td>
                </tr>
                <?php for ($p = 1; $p <= $maxPeriodUsed; $p++): ?>
                    <?php if ($p === 6): ?>
                        <tr class="ctu-tkb-divider">
                            <td colspan="8">Buổi chiều &mdash; Tiết 6–10 &middot; 13:30 – 17:50</td>
                        </tr>
                    <?php elseif ($p === 11): ?>
                        <tr class="ctu-tkb-divider">
                            <td colspan="8">Buổi tối &mdash; Tiết 11–12 &middot; 18:00 – 19:40</td>
                        </tr>
                    <?php endif; ?>
                    <tr>
                        <td class="ctu-tkb-period <?= $p === 10 ? 'ctu-tkb-period--sh' : '' ?>">
                            <div class="ctu-tkb-period-num">Tiết <?= $p ?></div>
                            <div class="ctu-tkb-period-time"><?= $periodTimes[$p] ?></div>
                            <?php if ($p === 10): ?>
                                <div class="small" style="font-size:0.65rem;color:#166534;">SH lớp</div>
                            <?php endif; ?>
                        </td>
                        <?php for ($d = 2; $d <= 8; $d++):
                            $cellDayDT = $wkStartDT->modify('+' . ($d - 2) . ' days');
                            $isTodayCell = ($cellDayDT->format('Y-m-d') === $todayIsoDate);
                            if (isset($coveredSlots[$d][$p])) {
                                continue;
                            }
                            if (isset($gridCells[$d][$p])):
                                $cl = $gridCells[$d][$p];
                                $span = max(1, min($maxPeriodUsed - $p + 1, (int)$cl['So_tiet']));
                                $ovShList = [];
                                for ($sp = $p; $sp < $p + $span; $sp++) {
                                    if (!empty($shCells[$d][$sp])) {
                                        foreach ($shCells[$d][$sp] as $shItem) {
                                            $ovShList[] = $shItem;
                                        }
                                    }
                                }
                        ?>
                                <td rowspan="<?= $span ?>" class="<?= $isTodayCell ? 'ctu-tkb-today-cell' : '' ?>">
                                    <a href="<?= e(appUrl('giang_vien/nhap_diem.php?ma_lop=' . urlencode($cl['Ma_lop']))) ?>"
                                       class="d-block text-decoration-none">
                                        <div class="ctu-tkb-card">
                                            <div class="ctu-tkb-card-code"><?= e($cl['Ma_mon']) ?> &middot; Nhóm <?= e($cl['Ma_nhom']) ?></div>
                                            <div class="ctu-tkb-card-name"><?= e($cl['Ten_mon']) ?></div>
                                            <div class="ctu-tkb-card-meta num">
                                                <div><strong>Phòng:</strong> <?= e($cl['Ma_phong']) ?></div>
                                                <div>Lớp <?= e($cl['Ma_lop']) ?> &middot; <?= (int)$cl['Si_so_hien_tai'] ?> SV</div>
                                            </div>
                                        </div>
                                    </a>
                                    <?php foreach ($ovShList as $shItem): ?>
                                        <a href="<?= e(appUrl('giang_vien/co_van.php?lop=' . urlencode($shItem['Ma_lop_CN']))) ?>"
                                           class="d-block text-decoration-none mt-1">
                                            <div class="ctu-tkb-card ctu-tkb-card--shcvht">
                                                <div class="ctu-tkb-card-code">SHCVHT &middot; <?= e($shItem['Ma_lop_CN']) ?></div>
                                                <div class="ctu-tkb-card-meta num">
                                                    <div><strong>Phòng:</strong> <?= e($shItem['Ma_phong']) ?> &middot; Tuần <?= e(str_replace(',', ', ', (string)$shItem['Tuan_sinh_hoat'])) ?></div>
                                                </div>
                                            </div>
                                        </a>
                                    <?php endforeach; ?>
                                </td>
                            <?php elseif (!empty($shCells[$d][$p])): ?>
                                <td class="<?= $isTodayCell ? 'ctu-tkb-today-cell' : '' ?>">
                                    <?php foreach ($shCells[$d][$p] as $sIdx => $shItem): ?>
                                        <a href="<?= e(appUrl('giang_vien/co_van.php?lop=' . urlencode($shItem['Ma_lop_CN']))) ?>"
                                           class="d-block text-decoration-none <?= $sIdx > 0 ? 'mt-1' : '' ?>">
                                            <div class="ctu-tkb-card ctu-tkb-card--shcvht">
                                                <div class="ctu-tkb-card-code">SHCVHT &middot; <?= e($shItem['Ma_lop_CN']) ?></div>
                                                <div class="ctu-tkb-card-name"><?= e($shItem['Ten_lop_CN']) ?></div>
                                                <div class="ctu-tkb-card-meta num">
                                                    <div><strong>Phòng:</strong> <?= e($shItem['Ma_phong']) ?></div>
                                                    <div>Tuần: <?= e(str_replace(',', ', ', (string)$shItem['Tuan_sinh_hoat'])) ?></div>
                                                </div>
                                            </div>
                                        </a>
                                    <?php endforeach; ?>
                                </td>
                            <?php else: ?>
                                <td class="<?= $isTodayCell ? 'ctu-tkb-today-cell' : '' ?>"></td>
                            <?php endif; ?>
                        <?php endfor; ?>
                    </tr>
                <?php endfor; ?>
            </tbody>
        </table>
    </div>

    <!-- Học phần hướng dẫn không xếp TKB (Niên luận, Thực tập, Luận văn...) -->
    <div class="ctu-box ctu-box--alt mt-3">
        <div class="fw-bold small text-primary mb-2">
            Học phần hướng dẫn không xếp thời khóa biểu &mdash; <?= e($selTermInfo['Ten_HK'] . ' · ' . $selTermInfo['Ten_nam_hoc']) ?>
        </div>
        <?php if (empty($noTkbClasses)): ?>
            <div class="small text-secondary">Không có học phần hướng dẫn không xếp thời khóa biểu trong học kỳ này.</div>
        <?php else: ?>
            <div class="ctu-table-wrap">
                <table class="ctu-table">
                    <thead>
                        <tr>
                            <th style="width:115px;">Mã lớp</th>
                            <th class="text-center" style="width:62px;">Nhóm</th>
                            <th style="width:92px;">Mã HP</th>
                            <th>Tên học phần</th>
                            <th class="text-center" style="width:58px;">TC</th>
                            <th class="text-center" style="width:92px;">Sĩ số</th>
                            <th class="text-center" style="width:128px;">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($noTkbClasses as $nt): ?>
                            <tr>
                                <td class="code"><?= e($nt['Ma_lop']) ?></td>
                                <td class="text-center num"><?= e($nt['Ma_nhom']) ?></td>
                                <td class="num fw-semibold"><?= e($nt['Ma_mon']) ?></td>
                                <td><?= e($nt['Ten_mon']) ?></td>
                                <td class="text-center num"><?= (int)$nt['So_tin_chi'] ?></td>
                                <td class="text-center num"><?= (int)$nt['Si_so_hien_tai'] ?> / <?= (int)$nt['Si_so_toi_da'] ?></td>
                                <td class="text-center">
                                    <?php $ntClosed = ((int)($nt['Da_chot_diem'] ?? 0) === 1 || $nt['Trang_thai_lop'] === 'Da_chot_diem'); ?>
                                    <a href="<?= e(appUrl('giang_vien/nhap_diem.php?ma_lop=' . urlencode($nt['Ma_lop']))) ?>"
                                       class="ctu-btn <?= $ntClosed ? 'ctu-btn--secondary' : 'ctu-btn--primary' ?> ctu-btn--sm">
                                        <?= $ntClosed ? 'Xem bảng điểm' : 'Nhập điểm' ?>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php renderLayoutFooter(); ?>
