<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';

$user = requireRole(['SINH_VIEN']);
$maSV = $user['username'];

$summary = calculateStudentAcademicSummary($pdo, $maSV);
$allSemesters = array_values($summary['theo_hoc_ky']);
$studySem = getCurrentStudySemester($pdo);

// Danh sách Năm học sinh viên đã có đăng ký học phần (mới nhất lên đầu)
$yearsMap = [];
foreach ($allSemesters as $sem) {
    $yearsMap[$sem['Ma_nam_hoc']] = $sem['Ten_nam_hoc'];
}
if ($studySem && !isset($yearsMap[$studySem['Ma_nam_hoc']])) {
    $yearsMap[$studySem['Ma_nam_hoc']] = $studySem['Ten_nam_hoc'];
}
krsort($yearsMap);

// Mặc định ưu tiên Học kỳ đang học hiện tại (getCurrentStudySemester) khi không có tham số GET
$hasFilterParams = array_key_exists('nam_hoc', $_GET) || array_key_exists('hoc_ky', $_GET);
if ($hasFilterParams) {
    $selNH = (string)($_GET['nam_hoc'] ?? 'ALL');
    $selHK = (string)($_GET['hoc_ky'] ?? 'ALL');
} else {
    $selNH = $studySem['Ma_nam_hoc'] ?? 'ALL';
    $selHK = $studySem['Ma_HK'] ?? 'ALL';
}

if (!in_array($selHK, ['ALL', 'HK1', 'HK2', 'HK3'], true)) {
    $selHK = 'ALL';
}
if ($selNH !== 'ALL' && !isset($yearsMap[$selNH])) {
    $selNH = 'ALL';
}

$filteredSemesters = array_values(array_filter($allSemesters, function (array $s) use ($selNH, $selHK): bool {
    if ($selNH !== 'ALL' && $s['Ma_nam_hoc'] !== $selNH) {
        return false;
    }
    if ($selHK !== 'ALL' && $s['Ma_HK'] !== $selHK) {
        return false;
    }
    return true;
}));

renderLayoutHeader($pdo, 'sinh_vien', 'Kết quả học tập', 'ket_qua');
?>

<section class="ctu-section">
    <div class="ctu-section-head">
        <div>
            <h1 class="ctu-section-title">Kết quả học tập cá nhân</h1>
            <div class="text-secondary small mt-1">
                Thang điểm 4 chuẩn Đại học Cần Thơ &middot; Không tính các học phần miễn (<code>M</code>) và các học phần điều kiện không tính điểm trung bình (GDTC, GDQP) vào GPA/CPA.
            </div>
        </div>
        <button type="button" class="ctu-btn ctu-btn--primary" data-bs-toggle="modal" data-bs-target="#modalPrintTranscript">
            <i class="fa-solid fa-print" aria-hidden="true"></i>
            In bảng điểm cá nhân
        </button>
    </div>

    <!-- Tổng quan kết quả toàn khóa -->
    <div class="ctu-metrics">
        <div class="ctu-metric">
            <div class="ctu-metric-label">Tín chỉ tích lũy toàn khóa</div>
            <div class="ctu-metric-value ctu-metric-value--blue">
                <?= (int)$summary['tong_tc_tich_luy'] ?> / <?= (int)$summary['tong_tc_chuong_trinh'] ?> TC
            </div>
            <div class="ctu-metric-note">Hoàn thành <?= (int)$summary['phan_tram_hoan_thanh'] ?>% chương trình</div>
        </div>
        <div class="ctu-metric">
            <div class="ctu-metric-label">Điểm trung bình tích lũy</div>
            <div class="ctu-metric-value">
                <?= $summary['cpa_tich_luy'] !== null ? number_format((float)$summary['cpa_tich_luy'], 2) : '—' ?>
                <span style="font-size:0.82rem;font-weight:600;color:var(--ctu-text-secondary);">/ 4.00</span>
            </div>
            <div class="ctu-metric-note">Xếp loại học lực: <strong><?= e($summary['xep_loai']) ?></strong></div>
        </div>
        <div class="ctu-metric">
            <div class="ctu-metric-label">Tín chỉ tính GPA tích lũy</div>
            <div class="ctu-metric-value"><?= (int)$summary['tong_tc_tinh_gpa'] ?> TC</div>
            <div class="ctu-metric-note">Đã loại trừ môn miễn &amp; môn không tính GPA</div>
        </div>
        <div class="ctu-metric">
            <div class="ctu-metric-label">Số học kỳ có dữ liệu</div>
            <div class="ctu-metric-value"><?= count($allSemesters) ?> học kỳ</div>
            <div class="ctu-metric-note">Đang hiển thị: <?= count($filteredSemesters) ?> học kỳ</div>
        </div>
    </div>

    <!-- Bộ lọc Năm học / Học kỳ -->
    <form method="GET" action="ket_qua.php" class="ctu-filter-bar">
        <div class="ctu-filter-group">
            <div class="ctu-field">
                <label for="fNamHoc">Năm học</label>
                <select id="fNamHoc" name="nam_hoc" class="ctu-select num" style="min-width: 175px;">
                    <?php foreach ($yearsMap as $maNH => $tenNH): ?>
                        <option value="<?= e($maNH) ?>" <?= $selNH === $maNH ? 'selected' : '' ?>>
                            Năm học <?= e($tenNH) ?>
                        </option>
                    <?php endforeach; ?>
                    <option value="ALL" <?= $selNH === 'ALL' ? 'selected' : '' ?>>Tất cả năm học</option>
                </select>
            </div>

            <div class="ctu-field">
                <label for="fHocKy">Học kỳ</label>
                <select id="fHocKy" name="hoc_ky" class="ctu-select" style="min-width: 145px;">
                    <option value="HK1" <?= $selHK === 'HK1' ? 'selected' : '' ?>>Học kỳ 1</option>
                    <option value="HK2" <?= $selHK === 'HK2' ? 'selected' : '' ?>>Học kỳ 2</option>
                    <option value="HK3" <?= $selHK === 'HK3' ? 'selected' : '' ?>>Học kỳ 3</option>
                    <option value="ALL" <?= $selHK === 'ALL' ? 'selected' : '' ?>>Tất cả</option>
                </select>
            </div>

            <?php $isViewingAll = ($selNH === 'ALL' && $selHK === 'ALL'); ?>
            <button type="submit" class="ctu-btn ctu-btn--primary">Liệt kê</button>
            <?php if ($isViewingAll): ?>
                <a href="<?= e(appUrl('sinh_vien/ket_qua.php')) ?>" class="ctu-btn ctu-btn--secondary">Học kỳ hiện tại</a>
            <?php else: ?>
                <a href="<?= e(appUrl('sinh_vien/ket_qua.php?nam_hoc=ALL&hoc_ky=ALL')) ?>" class="ctu-btn ctu-btn--secondary">Xem toàn khóa</a>
            <?php endif; ?>
        </div>

        <div class="small text-secondary">
            Chú thích: <code>(*)</code> Học phần điều kiện &middot; <code>*(BL)</code> Miễn/Bảo lưu &middot; <code>W</code> Rút học phần &middot; <code>*</code> Đã tích lũy
        </div>
    </form>

    <?php if (empty($filteredSemesters)): ?>
        <div class="ctu-alert ctu-alert--info mb-0">
            <span>Không có dữ liệu kết quả học tập phù hợp với điều kiện lọc đã chọn.</span>
        </div>
    <?php else: ?>
        <?php foreach ($filteredSemesters as $sem):
            $hasGradedCourse = false;
            $hasPendingCourse = false;
            foreach ($sem['mon_hoc'] as $mh) {
                $laRut = ($mh['Trang_thai_DK'] === 'Da_rut' || $mh['Trang_thai_qua_mon'] === 'Rut_HP' || $mh['Diem_chu'] === 'W');
                if ($laRut) {
                    continue;
                }
                $laMien = ((int)$mh['La_diem_mien'] === 1 || $mh['Trang_thai_qua_mon'] === 'Mien' || $mh['Diem_chu'] === 'M');
                if ($laMien || $mh['Diem_so'] !== null || $mh['Diem_he_4'] !== null) {
                    $hasGradedCourse = true;
                } else {
                    $hasPendingCourse = true;
                }
            }
            $isProcessingOnly = !$hasGradedCourse && $hasPendingCourse;
        ?>
            <div class="ctu-sem-block ctu-sem-block--has-summary">
                <div class="ctu-sem-head">
                    <span><?= e($sem['Ten_HK'] . ' — Năm học ' . $sem['Ten_nam_hoc']) ?></span>
                    <span class="num small fw-semibold">
                        <?= count($sem['mon_hoc']) ?> học phần &middot; <?= (int)$sem['tc_dang_ky'] ?> TC đăng ký
                    </span>
                </div>

                <div class="ctu-table-wrap">
                    <table class="ctu-table">
                        <thead>
                            <tr>
                                <th class="text-center" style="width: 48px;">STT</th>
                                <th style="width: 96px;">Mã HP</th>
                                <th>Tên học phần</th>
                                <th class="text-center" style="width: 82px;">Điều kiện</th>
                                <th class="text-center" style="width: 68px;">Nhóm</th>
                                <th class="text-center" style="width: 68px;">Tín chỉ</th>
                                <th class="text-center" style="width: 86px;">Điểm chữ</th>
                                <th class="text-center" style="width: 92px;">Điểm số</th>
                                <th class="text-center" style="width: 76px;">Tích lũy</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sem['mon_hoc'] as $idx => $m):
                                $isDK        = ((int)$m['La_dieu_kien'] === 1);
                                $isWithdrawn = ($m['Trang_thai_DK'] === 'Da_rut' || $m['Trang_thai_qua_mon'] === 'Rut_HP' || $m['Diem_chu'] === 'W');
                                $isMien      = (!$isWithdrawn && ((int)$m['La_diem_mien'] === 1 || $m['Trang_thai_qua_mon'] === 'Mien' || $m['Diem_chu'] === 'M'));
                                $isPending   = (!$isWithdrawn && !$isMien && $m['Diem_so'] === null && $m['Diem_he_4'] === null);
                                $isFail      = (!$isWithdrawn && !$isMien && !$isPending && ($m['Trang_thai_qua_mon'] === 'Khong_dat' || $m['Diem_chu'] === 'F'));
                                $isPassed    = (!$isWithdrawn && ($isMien || (!$isPending && !$isFail)));

                                $diemChuHienThi = $isWithdrawn
                                    ? 'W'
                                    : ($isMien ? 'M' : ($isPending ? '' : (string)($m['Diem_chu'] ?? '')));
                                $diemSoHienThi  = ($isWithdrawn || $isPending)
                                    ? ''
                                    : ($isMien ? '*(BL)' : number_format((float)$m['Diem_so'], 1));
                                $rowCls = $isWithdrawn ? 'row-muted' : ($isFail ? 'row-danger' : '');
                            ?>
                                <tr class="<?= $rowCls ?>">
                                    <td class="text-center num text-secondary"><?= $idx + 1 ?></td>
                                    <td class="code"><?= e($m['Ma_mon']) ?></td>
                                    <td>
                                        <?= e($m['Ten_mon']) ?><?= $isDK ? ' <span class="text-secondary fw-semibold">(*)</span>' : '' ?>
                                        <?php if ($isWithdrawn): ?>
                                            <span class="ctu-tag ctu-tag--warning ms-1" title="Học phần đã rút (không tính GPA và tích lũy)">Rút HP (W)</span>
                                        <?php elseif ((int)$m['Khong_tinh_GPA'] === 1): ?>
                                            <span class="ctu-tag ctu-tag--neutral ms-1" title="Không tính vào GPA/CPA">Không tính GPA</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center fw-semibold"><?= $isDK ? 'x' : '' ?></td>
                                    <td class="text-center num"><?= e($m['Ma_nhom']) ?></td>
                                    <td class="text-center num"><?= (int)$m['So_tin_chi'] ?></td>
                                    <td class="text-center num fw-bold <?= $isFail ? 'text-danger' : ($isMien ? 'text-primary' : ($isWithdrawn ? 'text-warning-emphasis' : '')) ?>">
                                        <?= e($diemChuHienThi) ?>
                                    </td>
                                    <td class="text-center num <?= $isMien ? 'text-primary fw-semibold' : '' ?>">
                                        <?= e($diemSoHienThi) ?>
                                    </td>
                                    <td class="text-center fw-bold text-success"><?= $isPassed ? '*' : '' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($isProcessingOnly): ?>
                    <div class="ctu-sem-summary" style="display:block;">
                        <div class="text-secondary">
                            <i class="fa-solid fa-circle-info text-primary me-1" aria-hidden="true"></i>
                            <strong>Hệ thống đang xử lý điểm học kỳ này.</strong>
                            Đối với học phần chưa được nhập điểm thì sinh viên liên hệ giảng viên giảng dạy học phần đó để được giải đáp.
                            (Tổng tín chỉ đăng ký học kỳ: <strong class="num text-dark"><?= (int)$sem['tc_dang_ky'] ?> TC</strong>).
                        </div>
                    </div>
                <?php else: ?>
                    <div class="ctu-sem-summary">
                        <div class="ctu-summary-item">
                            <span>Tổng số tín chỉ đăng ký:</span>
                            <strong><?= (int)$sem['tc_dang_ky'] ?></strong>
                        </div>
                        <div class="ctu-summary-item">
                            <span>Tổng số tín chỉ tích lũy học kỳ:</span>
                            <strong><?= (int)$sem['tc_tich_luy_hk'] ?></strong>
                        </div>
                        <div class="ctu-summary-item">
                            <span>Tổng số tín chỉ tích lũy cộng dồn:</span>
                            <strong class="text-primary"><?= (int)$sem['tc_tich_luy_luy_tien'] ?></strong>
                        </div>
                        <div class="ctu-summary-item">
                            <span>Điểm trung bình học kỳ:</span>
                            <strong><?= $sem['gpa_hk'] !== null ? number_format((float)$sem['gpa_hk'], 2) : '—' ?></strong>
                        </div>
                        <div class="ctu-summary-item">
                            <span>Điểm trung bình tích lũy:</span>
                            <strong class="text-primary"><?= $sem['cpa_luy_tien'] !== null ? number_format((float)$sem['cpa_luy_tien'], 2) : '—' ?></strong>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</section>

<!-- MODAL CHỌN PHẠM VI IN BẢNG ĐIỂM CÁ NHÂN -->
<div class="modal fade ctu-modal" id="modalPrintTranscript" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="GET" action="<?= e(appUrl('sinh_vien/in_bang_diem.php')) ?>" target="_blank" class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">In bảng điểm học tập cá nhân</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="radio" name="scope" id="pScopeAll" value="all" checked onchange="togglePrintRange()">
                        <label class="form-check-label fw-semibold" for="pScopeAll">
                            In tất cả học kỳ toàn khóa
                        </label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="scope" id="pScopeRange" value="range" onchange="togglePrintRange()" <?= empty($allSemesters) ? 'disabled' : '' ?>>
                        <label class="form-check-label fw-semibold" for="pScopeRange">
                            In một số học kỳ theo khoảng chọn
                        </label>
                    </div>
                </div>

                <div id="printRangeBox" style="display:none;" class="ctu-box ctu-box--alt p-3">
                    <div class="row g-2">
                        <div class="col-12">
                            <label for="pFromTerm" class="form-label small fw-bold mb-1">Từ Năm học / Học kỳ</label>
                            <select id="pFromTerm" name="from_term" class="ctu-select w-100 num">
                                <?php foreach ($allSemesters as $idx => $s):
                                    $val = $s['Ma_nam_hoc'] . '|' . $s['Ma_HK'];
                                ?>
                                    <option value="<?= e($val) ?>" <?= $idx === 0 ? 'selected' : '' ?>>
                                        <?= e($s['Ten_nam_hoc'] . ' — ' . $s['Ten_HK']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <label for="pToTerm" class="form-label small fw-bold mb-1">Đến Năm học / Học kỳ</label>
                            <select id="pToTerm" name="to_term" class="ctu-select w-100 num">
                                <?php
                                $lastIdx = max(0, count($allSemesters) - 1);
                                foreach ($allSemesters as $idx => $s):
                                    $val = $s['Ma_nam_hoc'] . '|' . $s['Ma_HK'];
                                ?>
                                    <option value="<?= e($val) ?>" <?= $idx === $lastIdx ? 'selected' : '' ?>>
                                        <?= e($s['Ten_nam_hoc'] . ' — ' . $s['Ten_HK']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
                <button type="submit" class="ctu-btn ctu-btn--primary">
                    <i class="fa-solid fa-print" aria-hidden="true"></i> Mở bản in bảng điểm
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function togglePrintRange() {
    const isRange = document.getElementById('pScopeRange').checked;
    document.getElementById('printRangeBox').style.display = isRange ? 'block' : 'none';
}
</script>

<?php renderLayoutFooter(); ?>
