<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';

$user = requireRole(['GIANG_VIEN', 'CO_VAN_HOC_TAP']);
$maCB = $user['username'];

$studySem = getCurrentStudySemester($pdo);
$regSem   = getActiveRegistrationSemester($pdo);

$studyNH  = $studySem['Ma_nam_hoc'] ?? 'NH2627';
$studyHK  = $studySem['Ma_HK'] ?? 'HK1';
$studyKey = $studyNH . '|' . $studyHK;
$regKey   = ($regSem['Ma_nam_hoc'] ?? 'NH2627') . '|' . ($regSem['Ma_HK'] ?? 'HK2');

// Danh sách học kỳ (luôn có kỳ hiện tại, kỳ mở ĐKHP và các kỳ GV đã/đang giảng dạy)
$allTerms = $pdo->query("
    SELECT h.Ma_nam_hoc, nh.Ten_nam_hoc, nh.Nam_bat_dau, h.Ma_HK, hk.Ten_HK, hk.Thu_tu
    FROM HOC_KY_NAM_HOC h
    JOIN NAM_HOC nh ON h.Ma_nam_hoc = nh.Ma_nam_hoc
    JOIN HOC_KY hk ON h.Ma_HK = hk.Ma_HK
    ORDER BY nh.Nam_bat_dau DESC, hk.Thu_tu DESC
")->fetchAll();
$termLabelMap = [];
foreach ($allTerms as $t) {
    $k = $t['Ma_nam_hoc'] . '|' . $t['Ma_HK'];
    $suffix = ($k === $studyKey) ? ' — Hiện tại' : (($k === $regKey) ? ' — Kỳ mở ĐKHP' : '');
    $termLabelMap[$k] = $t['Ten_HK'] . ' · ' . $t['Ten_nam_hoc'] . $suffix;
}

// Mặc định chọn học kỳ đang học hiện tại (HK1 · 2026-2027)
$selTerm   = (string)($_GET['term'] ?? $studyKey);
if ($selTerm !== 'ALL' && !isset($termLabelMap[$selTerm])) {
    $selTerm = $studyKey;
}
$selStatus = (string)($_GET['status'] ?? 'all');
if (!in_array($selStatus, ['all', 'dang_day', 'da_chot'], true)) {
    $selStatus = 'all';
}
$keyword = trim((string)($_GET['q'] ?? ''));

$where  = ["gd.Ma_CB = :cb", "l.Trang_thai_lop <> 'Da_huy'"];
$params = ['cb' => $maCB];

if ($selTerm !== 'ALL') {
    [$fNH, $fHK] = explode('|', $selTerm);
    $where[] = "l.Ma_nam_hoc = :nh AND l.Ma_HK = :hk";
    $params['nh'] = $fNH;
    $params['hk'] = $fHK;
}
if ($selStatus === 'dang_day') {
    $where[] = "l.Da_chot_diem = 0 AND l.Trang_thai_lop IN ('Dang_mo', 'Day')";
} elseif ($selStatus === 'da_chot') {
    $where[] = "(l.Da_chot_diem = 1 OR l.Trang_thai_lop = 'Da_chot_diem')";
}
if ($keyword !== '') {
    $where[] = "(l.Ma_lop LIKE :kw1 OR l.Ma_mon LIKE :kw2 OR m.Ten_mon LIKE :kw3)";
    $params['kw1'] = "%{$keyword}%";
    $params['kw2'] = "%{$keyword}%";
    $params['kw3'] = "%{$keyword}%";
}

$sql = "
    SELECT l.Ma_lop, l.Ma_nhom, l.Ma_mon, l.Ma_nam_hoc, l.Ma_HK,
           l.Si_so_toi_da, l.Si_so_hien_tai, l.Khong_xep_TKB, l.Tuan_hoc, l.Trang_thai_lop,
           l.Da_chot_diem, l.Ngay_chot_diem,
           nh.Ten_nam_hoc, hk.Ten_HK,
           m.Ten_mon, m.So_tin_chi,
           COALESCE((
               SELECT COUNT(*) FROM CHI_TIET_DANG_KY ct
               WHERE ct.Ma_lop = l.Ma_lop AND ct.Trang_thai_DK = 'Da_dang_ky'
           ), 0) AS tong_sv_dk,
           COALESCE((
               SELECT COUNT(*) FROM CHI_TIET_DANG_KY ct
               WHERE ct.Ma_lop = l.Ma_lop AND ct.Trang_thai_DK = 'Da_dang_ky'
                 AND (ct.Diem_so IS NOT NULL OR ct.La_diem_mien = 1)
           ), 0) AS sv_da_nhap_diem,
           COALESCE((
               SELECT COUNT(*) FROM CHI_TIET_DANG_KY ct
               WHERE ct.Ma_lop = l.Ma_lop AND ct.Trang_thai_DK = 'Da_dang_ky'
                 AND (ct.Trang_thai_qua_mon IN ('Dat', 'Mien') OR ct.La_diem_mien = 1)
           ), 0) AS sv_dat
    FROM GIANG_DAY gd
    JOIN LOP_HOC_PHAN l ON gd.Ma_lop = l.Ma_lop
    JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
    JOIN NAM_HOC nh ON l.Ma_nam_hoc = nh.Ma_nam_hoc
    JOIN HOC_KY hk ON l.Ma_HK = hk.Ma_HK
    WHERE " . implode(' AND ', $where) . "
    ORDER BY nh.Nam_bat_dau DESC, hk.Thu_tu DESC, l.Ma_mon ASC, l.Ma_nhom ASC
";
$st = $pdo->prepare($sql);
$st->execute($params);
$classes = $st->fetchAll();

$sessionsByLop = [];
if (!empty($classes)) {
    $codes = array_column($classes, 'Ma_lop');
    $ph = implode(',', array_fill(0, count($codes), '?'));
    $stS = $pdo->prepare("
        SELECT Ma_lop, Thu, Tiet_bat_dau, So_tiet, Ma_phong
        FROM LICH_HOC
        WHERE Ma_lop IN ({$ph})
        ORDER BY Thu ASC, Tiet_bat_dau ASC
    ");
    $stS->execute($codes);
    foreach ($stS->fetchAll() as $sr) {
        $sessionsByLop[$sr['Ma_lop']][] = $sr;
    }
}

$nhapPeriodCur = isPeriodOpen($pdo, 'NHAP_DIEM', $studyNH, $studyHK);

renderLayoutHeader($pdo, 'giang_vien', 'Lớp giảng dạy & Nhập điểm', 'lop_day');
?>

<section class="ctu-section">
    <div class="ctu-section-head">
        <div>
            <h1 class="ctu-section-title">Danh sách lớp học phần phụ trách &amp; Nhập điểm</h1>
            <div class="text-secondary small mt-1">
                Chỉ hiển thị các lớp học phần được phân công giảng dạy cho cán bộ <strong class="num"><?= e($maCB) ?></strong>.
            </div>
        </div>
        <span class="ctu-section-sub">
            Tìm thấy: <strong><?= count($classes) ?></strong> lớp học phần
        </span>
    </div>

    <div class="ctu-alert <?= $nhapPeriodCur['is_open'] ? 'ctu-alert--info' : 'ctu-alert--warning' ?>">
        <span>
            <strong>Đợt nhập điểm kỳ hiện hành &mdash; <?= e($studyHK . ' · ' . ($studySem['Ten_nam_hoc'] ?? '')) ?>:</strong>
            <?= e($nhapPeriodCur['message']) ?>
        </span>
    </div>

    <!-- Bộ lọc -->
    <form method="GET" action="lop_day.php" class="ctu-filter-bar">
        <div class="ctu-filter-group">
            <div class="ctu-field">
                <label for="fTerm">Năm học – Học kỳ</label>
                <select id="fTerm" name="term" class="ctu-select num" style="min-width: 245px;">
                    <?php foreach ($termLabelMap as $k => $lbl): ?>
                        <option value="<?= e($k) ?>" <?= $selTerm === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                    <?php endforeach; ?>
                    <option value="ALL" <?= $selTerm === 'ALL' ? 'selected' : '' ?>>Tất cả các học kỳ</option>
                </select>
            </div>

            <div class="ctu-field">
                <label for="fStatus">Trạng thái lớp</label>
                <select id="fStatus" name="status" class="ctu-select" style="min-width: 175px;">
                    <option value="all" <?= $selStatus === 'all' ? 'selected' : '' ?>>Tất cả</option>
                    <option value="dang_day" <?= $selStatus === 'dang_day' ? 'selected' : '' ?>>Đang giảng dạy</option>
                    <option value="da_chot" <?= $selStatus === 'da_chot' ? 'selected' : '' ?>>Đã chốt điểm</option>
                </select>
            </div>

            <div class="ctu-field">
                <label for="fQ">Tìm Mã lớp / Mã HP / Tên môn</label>
                <input id="fQ" type="text" name="q" class="ctu-input" style="width: 230px;"
                       placeholder="VD: CT180, 261CT..." value="<?= e($keyword) ?>">
            </div>

            <button type="submit" class="ctu-btn ctu-btn--primary">Lọc danh sách</button>
            <a href="<?= e(appUrl('giang_vien/lop_day.php')) ?>" class="ctu-btn ctu-btn--secondary">Học kỳ hiện tại</a>
        </div>
    </form>

    <div class="ctu-table-wrap">
        <table class="ctu-table">
            <thead>
                <tr>
                    <th class="text-center" style="width: 46px;">STT</th>
                    <th style="width: 112px;">Mã lớp</th>
                    <th class="text-center" style="width: 56px;">Nhóm</th>
                    <th style="width: 84px;">Mã HP</th>
                    <th>Tên học phần</th>
                    <th class="text-center" style="width: 50px;">TC</th>
                    <th style="width: 225px;">Lịch học &amp; Phòng</th>
                    <th class="text-center" style="width: 72px;">Sĩ số</th>
                    <th class="text-center" style="width: 132px;">Nhập điểm / Tỷ lệ đạt</th>
                    <th class="text-center" style="width: 115px;">Trạng thái</th>
                    <th class="text-center" style="width: 158px;">Thao tác</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($classes)): ?>
                    <tr>
                        <td colspan="11" class="text-center py-4 text-secondary">
                            Không có lớp học phần nào được phân công phù hợp với điều kiện lọc hiện tại.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($classes as $i => $cl):
                        $clSessions = $sessionsByLop[$cl['Ma_lop']] ?? [];
                        $isNoTkb = ((int)$cl['Khong_xep_TKB'] === 1 || empty($clSessions));
                        $tongSV  = (int)$cl['tong_sv_dk'];
                        $daNhap  = (int)$cl['sv_da_nhap_diem'];
                        $svDat   = (int)$cl['sv_dat'];
                        $tyLeDat = ($daNhap > 0) ? round(($svDat / $daNhap) * 100, 1) : null;
                        $isClosed = ((int)$cl['Da_chot_diem'] === 1 || $cl['Trang_thai_lop'] === 'Da_chot_diem');
                        $wkRange = formatStudyWeeksRange((string)($cl['Tuan_hoc'] ?? ''), (string)$cl['Ma_HK']);
                    ?>
                        <tr>
                            <td class="text-center num text-secondary"><?= $i + 1 ?></td>
                            <td class="code">
                                <?= e($cl['Ma_lop']) ?>
                                <?php if ($selTerm === 'ALL'): ?>
                                    <div class="small fw-normal text-secondary num"><?= e($cl['Ma_HK'] . ' · ' . $cl['Ten_nam_hoc']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="text-center num fw-semibold"><?= e($cl['Ma_nhom']) ?></td>
                            <td class="num fw-semibold"><?= e($cl['Ma_mon']) ?></td>
                            <td><?= e($cl['Ten_mon']) ?></td>
                            <td class="text-center num"><?= (int)$cl['So_tin_chi'] ?></td>
                            <td>
                                <?php if ($isNoTkb): ?>
                                    <span class="ctu-tag ctu-tag--neutral">Không xếp TKB</span>
                                    <div class="week-text mt-1">Tuần học: <?= e($wkRange) ?></div>
                                <?php else: ?>
                                    <div class="ctu-session-stack">
                                        <?php foreach ($clSessions as $ss):
                                            $mask    = formatTietMask((int)$ss['Tiet_bat_dau'], (int)$ss['So_tiet'], 12);
                                            $tietTip = formatTietHoc((int)$ss['Tiet_bat_dau'], (int)$ss['So_tiet']);
                                        ?>
                                            <div class="num ctu-session-line" title="<?= e($tietTip) ?>">
                                                <strong><?= e(formatThuLabel((int)$ss['Thu'])) ?></strong> &middot;
                                                <span class="tiet-mask"><?= e($mask) ?></span> &middot;
                                                P.<strong><?= e($ss['Ma_phong']) ?></strong>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                    <div class="week-text">Tuần học: <?= e($wkRange) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="text-center num fw-semibold"><?= $tongSV ?></td>
                            <td class="text-center num">
                                <span class="ctu-tag <?= ($tongSV > 0 && $daNhap >= $tongSV) ? 'ctu-tag--success' : ($daNhap > 0 ? 'ctu-tag--warning' : 'ctu-tag--neutral') ?>">
                                    <?= $daNhap ?> / <?= $tongSV ?> SV
                                </span>
                                <?php if ($tyLeDat !== null): ?>
                                    <div class="small text-secondary mt-1">Đạt: <strong class="<?= $tyLeDat >= 80 ? 'text-success' : ($tyLeDat >= 50 ? 'text-dark' : 'text-danger') ?>"><?= number_format($tyLeDat, 1) ?>%</strong></div>
                                <?php endif; ?>
                            </td>
                            <td class="text-center">
                                <?php if ($isClosed): ?>
                                    <span class="ctu-tag ctu-tag--neutral">Đã chốt điểm</span>
                                <?php else: ?>
                                    <span class="ctu-tag ctu-tag--success">Đang giảng dạy</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center">
                                <a href="<?= e(appUrl('giang_vien/nhap_diem.php?ma_lop=' . urlencode($cl['Ma_lop']))) ?>"
                                   class="ctu-btn <?= $isClosed ? 'ctu-btn--secondary' : 'ctu-btn--primary' ?> ctu-btn--sm">
                                    <?= $isClosed ? 'Xem bảng điểm' : 'Xem DS / Nhập điểm' ?>
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<?php renderLayoutFooter(); ?>
