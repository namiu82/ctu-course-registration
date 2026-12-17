<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';

$user = requireRole(['QUAN_TRI_DAO_TAO']);

$studySem = getCurrentStudySemester($pdo);
$regSem   = getActiveRegistrationSemester($pdo);

$khoiNganhCatalog = [
    'I'   => 'Khối I: Khoa học giáo dục và đào tạo giáo viên',
    'II'  => 'Khối II: Nghệ thuật',
    'III' => 'Khối III: Kinh doanh và quản lý, Pháp luật',
    'IV'  => 'Khối IV: Khoa học sự sống, Khoa học tự nhiên',
    'V'   => 'Khối V: Toán và thống kê, Máy tính & CNTT, Kỹ thuật, Công nghệ',
    'VI'  => 'Khối VI: Sức khỏe',
    'VII' => 'Khối VII: Nhân văn, Khoa học xã hội và hành vi',
];

$khoiKTLabels = [
    'DAI_CUONG'    => 'Khối kiến thức Đại cương',
    'CHUYEN_NGANH' => 'Khối kiến thức Chuyên ngành',
];

$activeTab = (string)($_GET['tab'] ?? 'don_gia');
if (!in_array($activeTab, ['don_gia', 'cong_no'], true)) {
    $activeTab = 'don_gia';
}

$defaultTerm = ($activeTab === 'cong_no')
    ? (($studySem['Ma_nam_hoc'] ?? 'NH2627') . '|' . ($studySem['Ma_HK'] ?? 'HK1'))
    : (($regSem['Ma_nam_hoc'] ?? 'NH2627') . '|' . ($regSem['Ma_HK'] ?? 'HK2'));

$selTerm = (string)($_GET['term'] ?? $defaultTerm);
[$selNH, $selHK] = array_pad(explode('|', $selTerm), 2, '');
if ($selNH === '' || $selHK === '') {
    [$selNH, $selHK] = explode('|', $defaultTerm);
    $selTerm = $defaultTerm;
}

$fKhoa   = (string)($_GET['khoa'] ?? 'ALL');
$fLop    = (string)($_GET['lop_cn'] ?? 'ALL');
$fNo     = (string)($_GET['tt_no'] ?? 'all');
$fQ      = trim((string)($_GET['q'] ?? ''));
$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;

// Tra cứu danh mục học kỳ – năm học để hiển thị nhãn tiếng Việt đầy đủ
$allTerms = $pdo->query("
    SELECT hknh.Ma_nam_hoc, nh.Ten_nam_hoc, hknh.Ma_HK, hk.Ten_HK
    FROM HOC_KY_NAM_HOC hknh
    JOIN NAM_HOC nh ON hknh.Ma_nam_hoc = nh.Ma_nam_hoc
    JOIN HOC_KY hk ON hknh.Ma_HK = hk.Ma_HK
    ORDER BY nh.Nam_bat_dau DESC, hk.Thu_tu DESC
")->fetchAll();

$termFullLabelMap = [];
foreach ($allTerms as $t) {
    $k = $t['Ma_nam_hoc'] . '|' . $t['Ma_HK'];
    $termFullLabelMap[$k] = $t['Ten_HK'] . ' — Năm học ' . str_replace('-', '–', (string)$t['Ten_nam_hoc']);
}
$selTermFullLabel = $termFullLabelMap[$selTerm] ?? ($selHK . ' — ' . $selNH);

// ============================================================================
// XỬ LÝ POST ACTIONS
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_don_gia') {
        $postTerm = (string)($_POST['term'] ?? $selTerm);
        [$maNH, $maHK] = array_pad(explode('|', $postTerm), 2, '');
        $khoiNganh = strtoupper(trim((string)($_POST['khoi_nganh'] ?? 'V')));
        $khoiKT    = ((string)($_POST['khoi_kien_thuc'] ?? 'DAI_CUONG') === 'CHUYEN_NGANH') ? 'CHUYEN_NGANH' : 'DAI_CUONG';
        $donGia    = max(0, (float)($_POST['don_gia_tin_chi'] ?? 0));
        $mienGiam  = max(0, (float)($_POST['muc_mien_giam_mac_dinh'] ?? 0));

        if ($maNH === '' || $maHK === '' || !isset($termFullLabelMap[$maNH . '|' . $maHK])) {
            setFlash('danger', 'Học kỳ áp dụng không hợp lệ.');
        } elseif (!isset($khoiNganhCatalog[$khoiNganh])) {
            setFlash('danger', 'Khối ngành đào tạo không hợp lệ (chỉ chấp nhận Khối I đến Khối VII).');
        } elseif ($mienGiam > $donGia) {
            setFlash('danger', 'Mức miễn giảm mặc định không được vượt quá đơn giá tín chỉ.');
        } else {
            $pdo->prepare("
                INSERT INTO CAU_HINH_HOC_PHI (Ma_nam_hoc, Ma_HK, Khoi_nganh, Khoi_kien_thuc, Don_gia_tin_chi, Muc_mien_giam_mac_dinh)
                VALUES (:nh, :hk, :kn, :kt, :dg, :mg)
                ON DUPLICATE KEY UPDATE
                    Don_gia_tin_chi = VALUES(Don_gia_tin_chi),
                    Muc_mien_giam_mac_dinh = VALUES(Muc_mien_giam_mac_dinh)
            ")->execute([
                'nh' => $maNH, 'hk' => $maHK, 'kn' => $khoiNganh, 'kt' => $khoiKT, 'dg' => $donGia, 'mg' => $mienGiam,
            ]);
            $lblTerm = $termFullLabelMap[$maNH . '|' . $maHK];
            $lblKT   = $khoiKTLabels[$khoiKT];
            setFlash('success', "Đã cập nhật đơn giá tín chỉ {$lblKT} (Khối {$khoiNganh}) cho {$lblTerm}.");
        }
        header('Location: ' . appUrl('quan_tri/hoc_phi.php?tab=don_gia&term=' . urlencode($maNH . '|' . $maHK)));
        exit;
    }

    if ($action === 'update_payment') {
        $maSV   = trim((string)($_POST['ma_sv'] ?? ''));
        $postTerm = (string)($_POST['term'] ?? $selTerm);
        [$maNH, $maHK] = array_pad(explode('|', $postTerm), 2, '');
        $soTien = max(0, (float)($_POST['so_tien_da_dong'] ?? 0));
        $ghiChu = trim((string)($_POST['ghi_chu'] ?? ''));
        $retUrl = trim((string)($_POST['return_url'] ?? ''));
        if ($retUrl === '' || !str_starts_with($retUrl, '/') || str_starts_with($retUrl, '//')) {
            $retUrl = appUrl('quan_tri/hoc_phi.php?tab=cong_no&term=' . urlencode($maNH . '|' . $maHK));
        }

        if ($maSV !== '' && $maNH !== '' && $maHK !== '') {
            $finalNote = $ghiChu !== '' ? $ghiChu : 'Nộp trực tiếp tại Phòng Tài chính (90 Lý Tự Trọng)';
            $pdo->prepare("
                INSERT INTO THANH_TOAN_HOC_PHI (Ma_SV, Ma_nam_hoc, Ma_HK, So_tien_da_dong, Ngay_dong, Ghi_chu)
                VALUES (:sv, :nh, :hk, :st, NOW(), :gc)
                ON DUPLICATE KEY UPDATE
                    So_tien_da_dong = VALUES(So_tien_da_dong),
                    Ngay_dong = NOW(),
                    Ghi_chu = VALUES(Ghi_chu)
            ")->execute([
                'sv' => $maSV, 'nh' => $maNH, 'hk' => $maHK, 'st' => $soTien, 'gc' => $finalNote,
            ]);
            setFlash('success', "Đã cập nhật thanh toán học phí cho sinh viên [{$maSV}] (" . formatCurrencyVND($soTien) . ").");
        }
        header('Location: ' . $retUrl);
        exit;
    }
}

// ============================================================================
// TRUY VẤN DỮ LIỆU
// ============================================================================
$khoaList = $pdo->query("SELECT Ma_khoa FROM KHOA_HOC ORDER BY Nam_tuyen_sinh DESC")->fetchAll(PDO::FETCH_COLUMN);
$lopList  = $pdo->query("SELECT Ma_lop_CN FROM LOP_CHUYEN_NGANH ORDER BY Ma_khoa DESC, Ma_lop_CN ASC")->fetchAll(PDO::FETCH_COLUMN);

// Tab 1: Đơn giá tín chỉ theo kỳ đang chọn
$stRates = $pdo->prepare("
    SELECT *
    FROM CAU_HINH_HOC_PHI
    WHERE Ma_nam_hoc = :nh AND Ma_HK = :hk
    ORDER BY FIELD(Khoi_nganh, 'I','II','III','IV','V','VI','VII'), Khoi_nganh ASC, Khoi_kien_thuc ASC
");
$stRates->execute(['nh' => $selNH, 'hk' => $selHK]);
$rateRows = $stRates->fetchAll();

// Tab 2: Công nợ học phí sinh viên trong kỳ
$debtRows = [];
$debtTotals = ['tong_phai_thu' => 0, 'tong_da_thu' => 0, 'tong_con_no' => 0, 'so_sv_no' => 0];
$totalDebtItems = 0;
$totalPages = 1;

if ($activeTab === 'cong_no') {
    $where = ['1=1'];
    $params = ['nh1' => $selNH, 'hk1' => $selHK, 'nh2' => $selNH, 'hk2' => $selHK];
    if ($fKhoa !== 'ALL') { $where[] = 'sv.Ma_khoa = :kh'; $params['kh'] = $fKhoa; }
    if ($fLop !== 'ALL')  { $where[] = 'sv.Ma_lop_CN = :lop'; $params['lop'] = $fLop; }
    if ($fQ !== '') {
        $where[] = '(sv.Ma_SV LIKE :q1 OR sv.Ho_ten LIKE :q2)';
        $params['q1'] = "%{$fQ}%";
        $params['q2'] = "%{$fQ}%";
    }

    $sqlDebt = "
        SELECT sv.Ma_SV, sv.Ho_ten, sv.Ma_khoa, sv.Ma_lop_CN, n.Khoi_nganh,
               COALESCE(bill.tong_tc, 0) AS tong_tc,
               COALESCE(bill.thanh_tien, 0) AS thanh_tien,
               COALESCE(tt.So_tien_da_dong, 0) AS da_dong,
               tt.Ngay_dong, tt.Ghi_chu
        FROM SINH_VIEN sv
        JOIN NGANH_DAO_TAO n ON sv.Ma_nganh = n.Ma_nganh
        LEFT JOIN (
            SELECT dk.Ma_SV,
                   SUM(m.So_tin_chi) AS tong_tc,
                   SUM(
                       GREATEST(
                           0,
                           m.So_tin_chi * (
                               COALESCE(ch.Don_gia_tin_chi, IF(m.Khoi_kien_thuc = 'DAI_CUONG', 695000, 832000))
                               - COALESCE(ch.Muc_mien_giam_mac_dinh, 0)
                           )
                       )
                   ) AS thanh_tien
            FROM DANG_KY_HOC_PHAN dk
            JOIN CHI_TIET_DANG_KY ct ON dk.Ma_phieu = ct.Ma_phieu
            JOIN LOP_HOC_PHAN l ON ct.Ma_lop = l.Ma_lop
            JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
            JOIN SINH_VIEN s2 ON dk.Ma_SV = s2.Ma_SV
            JOIN NGANH_DAO_TAO n2 ON s2.Ma_nganh = n2.Ma_nganh
            LEFT JOIN CAU_HINH_HOC_PHI ch
                   ON ch.Ma_nam_hoc = l.Ma_nam_hoc AND ch.Ma_HK = l.Ma_HK
                  AND ch.Khoi_nganh = n2.Khoi_nganh AND ch.Khoi_kien_thuc = m.Khoi_kien_thuc
            WHERE dk.Ma_nam_hoc = :nh1 AND dk.Ma_HK = :hk1
              AND ct.Trang_thai_DK IN ('Da_dang_ky', 'Da_rut')
              AND ct.La_diem_mien = 0
            GROUP BY dk.Ma_SV
        ) bill ON sv.Ma_SV = bill.Ma_SV
        LEFT JOIN THANH_TOAN_HOC_PHI tt
               ON tt.Ma_SV = sv.Ma_SV AND tt.Ma_nam_hoc = :nh2 AND tt.Ma_HK = :hk2
        WHERE " . implode(' AND ', $where) . "
        ORDER BY (COALESCE(bill.thanh_tien, 0) - COALESCE(tt.So_tien_da_dong, 0)) DESC, sv.Ma_SV ASC
    ";
    $stDebt = $pdo->prepare($sqlDebt);
    $stDebt->execute($params);
    $allDebt = $stDebt->fetchAll();

    $filteredDebt = [];
    foreach ($allDebt as $r) {
        $phaiThu = (float)$r['thanh_tien'];
        $daDong  = (float)$r['da_dong'];
        $conNo   = max(0.0, $phaiThu - $daDong);
        $r['con_no'] = $conNo;

        if ($phaiThu > 0) {
            $debtTotals['tong_phai_thu'] += $phaiThu;
            $debtTotals['tong_da_thu'] += min($phaiThu, $daDong);
            $debtTotals['tong_con_no'] += $conNo;
            if ($conNo > 0) {
                $debtTotals['so_sv_no']++;
            }
        }

        if ($fNo === 'con_no' && $conNo <= 0) continue;
        if ($fNo === 'da_dong' && !($phaiThu > 0 && $conNo <= 0)) continue;
        if ($fNo === 'co_phat_sinh' && $phaiThu <= 0) continue;

        $filteredDebt[] = $r;
    }

    $totalDebtItems = count($filteredDebt);
    $totalPages = max(1, (int)ceil($totalDebtItems / $perPage));
    if ($page > $totalPages) $page = $totalPages;
    $debtRows = array_slice($filteredDebt, ($page - 1) * $perPage, $perPage);
}

$currentUrl = $_SERVER['REQUEST_URI'] ?? appUrl('quan_tri/hoc_phi.php?tab=' . $activeTab);

renderLayoutHeader($pdo, 'quan_tri', 'Quản lý Học phí', 'hoc_phi');
?>

<section class="ctu-section">
    <div class="ctu-section-head">
        <h1 class="ctu-section-title">Quản lý cấu hình đơn giá tín chỉ &amp; theo dõi công nợ học phí</h1>
        <span class="ctu-section-sub">Khối ngành V: Đại cương 695.000đ/TC &middot; Chuyên ngành 832.000đ/TC</span>
    </div>

    <nav class="ctu-tabs">
        <a class="ctu-tab <?= $activeTab === 'don_gia' ? 'active' : '' ?>" href="hoc_phi.php?tab=don_gia&term=<?= urlencode($selTerm) ?>">
            Đơn giá tín chỉ
        </a>
        <a class="ctu-tab <?= $activeTab === 'cong_no' ? 'active' : '' ?>" href="hoc_phi.php?tab=cong_no&term=<?= urlencode(($studySem['Ma_nam_hoc'] ?? 'NH2627') . '|' . ($studySem['Ma_HK'] ?? 'HK1')) ?>">
            Theo dõi công nợ sinh viên
        </a>
    </nav>

    <?php if ($activeTab === 'don_gia'): ?>
        <!-- TAB 1: ĐƠN GIÁ TÍN CHỈ -->
        <form method="GET" action="hoc_phi.php" class="ctu-filter-bar">
            <input type="hidden" name="tab" value="don_gia">
            <div class="ctu-filter-group">
                <div class="ctu-field">
                    <label for="dgTerm">Chọn Học kỳ – Năm học</label>
                    <select id="dgTerm" name="term" class="ctu-select num" style="min-width: 260px;" onchange="this.form.submit()">
                        <?php foreach ($allTerms as $t):
                            $val = $t['Ma_nam_hoc'] . '|' . $t['Ma_HK'];
                        ?>
                            <option value="<?= e($val) ?>" <?= $selTerm === $val ? 'selected' : '' ?>>
                                <?= e($termFullLabelMap[$val]) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <button type="button" class="ctu-btn ctu-btn--primary" onclick="openRateModal(null)">+ Cấu hình đơn giá</button>
        </form>

        <div class="ctu-table-wrap">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th style="width: 230px;">Học kỳ – Năm học</th>
                        <th>Khối ngành đào tạo</th>
                        <th style="width: 215px;">Khối kiến thức</th>
                        <th class="text-end" style="width: 165px;">Đơn giá / 1 tín chỉ</th>
                        <th class="text-end" style="width: 170px;">Miễn giảm mặc định</th>
                        <th class="text-center" style="width: 95px;">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rateRows)): ?>
                        <tr><td colspan="6" class="text-center py-4 text-secondary">Chưa có cấu hình đơn giá cho kỳ này.</td></tr>
                    <?php else: ?>
                        <?php foreach ($rateRows as $rt):
                            $rtKey = $rt['Ma_nam_hoc'] . '|' . $rt['Ma_HK'];
                            $rtTermLbl = $termFullLabelMap[$rtKey] ?? $selTermFullLabel;
                            $knDesc = $khoiNganhCatalog[$rt['Khoi_nganh']] ?? ('Khối ' . $rt['Khoi_nganh']);
                        ?>
                            <tr>
                                <td class="fw-semibold num"><?= e($rtTermLbl) ?></td>
                                <td>
                                    <div class="fw-bold">Khối <?= e($rt['Khoi_nganh']) ?></div>
                                    <div class="small text-secondary"><?= e($knDesc) ?></div>
                                </td>
                                <td><?= e($khoiKTLabels[$rt['Khoi_kien_thuc']] ?? $rt['Khoi_kien_thuc']) ?></td>
                                <td class="text-end num fw-bold" style="color: var(--ctu-primary);">
                                    <?= e(formatCurrencyVND((float)$rt['Don_gia_tin_chi'])) ?>
                                </td>
                                <td class="text-end num"><?= e(formatCurrencyVND((float)$rt['Muc_mien_giam_mac_dinh'])) ?></td>
                                <td class="text-center">
                                    <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm"
                                            onclick='openRateModal(<?= json_encode($rt, JSON_UNESCAPED_UNICODE) ?>)'>Sửa</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

    <?php else: ?>
        <!-- TAB 2: THEO DÕI CÔNG NỢ SINH VIÊN -->
        <div class="ctu-metrics">
            <div class="ctu-metric">
                <div class="ctu-metric-label">Tổng học phí tạm tính</div>
                <div class="ctu-metric-value ctu-metric-value--blue"><?= e(formatCurrencyVND($debtTotals['tong_phai_thu'])) ?></div>
            </div>
            <div class="ctu-metric">
                <div class="ctu-metric-label">Tổng đã thu</div>
                <div class="ctu-metric-value" style="color: var(--ctu-success-text);"><?= e(formatCurrencyVND($debtTotals['tong_da_thu'])) ?></div>
            </div>
            <div class="ctu-metric">
                <div class="ctu-metric-label">Tổng còn nợ</div>
                <div class="ctu-metric-value ctu-metric-value--danger"><?= e(formatCurrencyVND($debtTotals['tong_con_no'])) ?></div>
            </div>
            <div class="ctu-metric">
                <div class="ctu-metric-label">Số sinh viên còn nợ</div>
                <div class="ctu-metric-value ctu-metric-value--danger"><?= (int)$debtTotals['so_sv_no'] ?> SV</div>
            </div>
        </div>

        <form method="GET" action="hoc_phi.php" class="ctu-filter-bar">
            <input type="hidden" name="tab" value="cong_no">
            <div class="ctu-filter-group">
                <div class="ctu-field">
                    <label for="cnTerm">Học kỳ – Năm học</label>
                    <select id="cnTerm" name="term" class="ctu-select num" style="min-width: 240px;">
                        <?php foreach ($allTerms as $t):
                            $val = $t['Ma_nam_hoc'] . '|' . $t['Ma_HK'];
                        ?>
                            <option value="<?= e($val) ?>" <?= $selTerm === $val ? 'selected' : '' ?>>
                                <?= e($termFullLabelMap[$val]) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="cnKhoa">Khóa</label>
                    <select id="cnKhoa" name="khoa" class="ctu-select num" style="width: 92px;">
                        <option value="ALL">Tất cả</option>
                        <?php foreach ($khoaList as $kh): ?>
                            <option value="<?= e($kh) ?>" <?= $fKhoa === $kh ? 'selected' : '' ?>><?= e($kh) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="cnLop">Lớp CN</label>
                    <select id="cnLop" name="lop_cn" class="ctu-select num" style="width: 118px;">
                        <option value="ALL">Tất cả</option>
                        <?php foreach ($lopList as $lp): ?>
                            <option value="<?= e($lp) ?>" <?= $fLop === $lp ? 'selected' : '' ?>><?= e($lp) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="cnTT">Trạng thái phí</label>
                    <select id="cnTT" name="tt_no" class="ctu-select" style="width: 148px;">
                        <option value="all" <?= $fNo === 'all' ? 'selected' : '' ?>>Tất cả</option>
                        <option value="co_phat_sinh" <?= $fNo === 'co_phat_sinh' ? 'selected' : '' ?>>Có phát sinh HP</option>
                        <option value="con_no" <?= $fNo === 'con_no' ? 'selected' : '' ?>>Còn nợ học phí</option>
                        <option value="da_dong" <?= $fNo === 'da_dong' ? 'selected' : '' ?>>Đã đóng đủ</option>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="cnQ">MSSV / Họ tên</label>
                    <input id="cnQ" type="text" name="q" class="ctu-input" style="width: 165px;" value="<?= e($fQ) ?>" placeholder="B2300001...">
                </div>
                <button type="submit" class="ctu-btn ctu-btn--primary">Lọc</button>
                <a href="hoc_phi.php?tab=cong_no&term=<?= urlencode($selTerm) ?>" class="ctu-btn ctu-btn--secondary">Đặt lại</a>
            </div>
        </form>

        <div class="ctu-table-wrap">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th style="width: 92px;">MSSV</th>
                        <th>Họ và tên</th>
                        <th class="text-center" style="width: 88px;">Khóa / Lớp</th>
                        <th class="text-center" style="width: 52px;">TC</th>
                        <th class="text-end" style="width: 122px;">Thành tiền</th>
                        <th class="text-end" style="width: 122px;">Đã đóng</th>
                        <th class="text-end" style="width: 122px;">Còn nợ</th>
                        <th style="width: 215px;">Trạng thái &amp; Nguồn thu</th>
                        <th class="text-center" style="width: 96px;">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($debtRows)): ?>
                        <tr><td colspan="9" class="text-center py-4 text-secondary">Không có dữ liệu công nợ phù hợp.</td></tr>
                    <?php else: ?>
                        <?php foreach ($debtRows as $r):
                            $phaiThu = (float)$r['thanh_tien'];
                            $daDong  = (float)$r['da_dong'];
                            $conNo   = (float)$r['con_no'];
                            $ghiChu  = (string)($r['Ghi_chu'] ?? '');
                            $isOnlineQR = ($daDong > 0) && (stripos($ghiChu, 'QR') !== false || mb_stripos($ghiChu, 'trực tuyến', 0, 'UTF-8') !== false);
                        ?>
                            <tr class="<?= $conNo > 0 ? 'row-warning' : '' ?>">
                                <td class="code"><?= e($r['Ma_SV']) ?></td>
                                <td class="fw-semibold"><?= e($r['Ho_ten']) ?></td>
                                <td class="text-center num">
                                    <div><?= e($r['Ma_lop_CN']) ?></div>
                                    <div class="small text-secondary"><?= e($r['Ma_khoa']) ?></div>
                                </td>
                                <td class="text-center num fw-semibold"><?= (int)$r['tong_tc'] ?></td>
                                <td class="text-end num fw-semibold"><?= e(formatCurrencyVND($phaiThu)) ?></td>
                                <td class="text-end num"><?= e(formatCurrencyVND($daDong)) ?></td>
                                <td class="text-end num fw-bold <?= $conNo > 0 ? 'text-danger' : '' ?>">
                                    <?= e(formatCurrencyVND($conNo)) ?>
                                </td>
                                <td>
                                    <div class="d-flex flex-wrap align-items-center gap-1">
                                        <?php if ($phaiThu <= 0): ?>
                                            <span class="ctu-tag ctu-tag--neutral">Chưa phát sinh</span>
                                        <?php elseif ($conNo <= 0): ?>
                                            <span class="ctu-tag ctu-tag--success">Đã hoàn tất</span>
                                        <?php else: ?>
                                            <span class="ctu-tag ctu-tag--danger">Còn nợ</span>
                                        <?php endif; ?>

                                        <?php if ($daDong > 0): ?>
                                            <?php if ($isOnlineQR): ?>
                                                <span class="ctu-tag ctu-tag--info">Trực tuyến QR</span>
                                            <?php else: ?>
                                                <span class="ctu-tag ctu-tag--neutral">Nộp trực tiếp</span>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($daDong > 0 && ($ghiChu !== '' || !empty($r['Ngay_dong']))): ?>
                                        <div class="small text-secondary mt-1" style="line-height: 1.3;">
                                            <?php if (!empty($r['Ngay_dong'])): ?>
                                                <span class="num"><?= e(date('H:i d/m/Y', strtotime((string)$r['Ngay_dong']))) ?></span>
                                            <?php endif; ?>
                                            <?php if ($ghiChu !== ''): ?>
                                                <?= !empty($r['Ngay_dong']) ? ' · ' : '' ?><?= e($ghiChu) ?>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm"
                                            onclick='openPayModal(<?= json_encode([
                                                "ma_sv"      => $r["Ma_SV"],
                                                "ho_ten"     => $r["Ho_ten"],
                                                "thanh_tien" => $phaiThu,
                                                "da_dong"    => $daDong,
                                                "ghi_chu"    => $ghiChu,
                                            ], JSON_UNESCAPED_UNICODE) ?>)'>
                                        Cập nhật
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="ctu-pagination">
            <span class="num">Hiển thị <?= count($debtRows) ?> / <?= $totalDebtItems ?> sinh viên (Trang <?= $page ?> / <?= $totalPages ?>)</span>
            <div class="ctu-page-links">
                <?php
                $qBase = 'tab=cong_no&term=' . urlencode($selTerm) . '&khoa=' . urlencode($fKhoa) . '&lop_cn=' . urlencode($fLop) . '&tt_no=' . urlencode($fNo) . '&q=' . urlencode($fQ);
                $pStart = max(1, $page - 3);
                $pEnd = min($totalPages, $page + 3);
                if ($page > 1): ?>
                    <a class="ctu-page-link" href="hoc_phi.php?<?= $qBase ?>&page=<?= $page - 1 ?>">&laquo;</a>
                <?php endif;
                for ($p = $pStart; $p <= $pEnd; $p++): ?>
                    <a class="ctu-page-link <?= $p === $page ? 'active' : '' ?>" href="hoc_phi.php?<?= $qBase ?>&page=<?= $p ?>"><?= $p ?></a>
                <?php endfor;
                if ($page < $totalPages): ?>
                    <a class="ctu-page-link" href="hoc_phi.php?<?= $qBase ?>&page=<?= $page + 1 ?>">&raquo;</a>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</section>

<!-- MODAL CẤU HÌNH ĐƠN GIÁ TÍN CHỈ (7 KHỐI NGÀNH CHUẨN, BỎ MÃ KỸ THUẬT) -->
<div class="modal fade ctu-modal" id="modalRate" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="hoc_phi.php?tab=don_gia&term=<?= urlencode($selTerm) ?>" class="modal-content">
            <input type="hidden" name="action" value="save_don_gia">
            <input type="hidden" name="term" value="<?= e($selTerm) ?>">
            <div class="modal-header">
                <h5 class="modal-title">Cấu hình đơn giá tín chỉ</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3 small">
                    Học kỳ áp dụng: <strong style="color: var(--ctu-primary);"><?= e($selTermFullLabel) ?></strong>
                </div>
                <div class="row g-3">
                    <div class="col-12">
                        <label for="rtKN" class="form-label small fw-bold mb-1">Khối ngành đào tạo</label>
                        <select name="khoi_nganh" id="rtKN" class="ctu-select w-100" required>
                            <?php foreach ($khoiNganhCatalog as $knCode => $knLabel): ?>
                                <option value="<?= e($knCode) ?>" <?= $knCode === 'V' ? 'selected' : '' ?>><?= e($knLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12">
                        <label for="rtKT" class="form-label small fw-bold mb-1">Khối kiến thức</label>
                        <select name="khoi_kien_thuc" id="rtKT" class="ctu-select w-100">
                            <option value="DAI_CUONG">Khối kiến thức Đại cương</option>
                            <option value="CHUYEN_NGANH">Khối kiến thức Chuyên ngành</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label for="rtDG" class="form-label small fw-bold mb-1">Đơn giá / tín chỉ &mdash; VNĐ</label>
                        <input type="number" name="don_gia_tin_chi" id="rtDG" class="ctu-input w-100 num" value="832000" min="0" step="1000" required>
                    </div>
                    <div class="col-md-6">
                        <label for="rtMG" class="form-label small fw-bold mb-1">Miễn giảm mặc định &mdash; VNĐ</label>
                        <input type="number" name="muc_mien_giam_mac_dinh" id="rtMG" class="ctu-input w-100 num" value="0" min="0" step="1000">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
                <button type="submit" class="ctu-btn ctu-btn--primary">Lưu đơn giá</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL CẬP NHẬT THANH TOÁN HỌC PHÍ TRỰC TIẾP -->
<div class="modal fade ctu-modal" id="modalPay" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="hoc_phi.php?tab=cong_no&term=<?= urlencode($selTerm) ?>" class="modal-content">
            <input type="hidden" name="action" value="update_payment">
            <input type="hidden" name="term" value="<?= e($selTerm) ?>">
            <input type="hidden" name="ma_sv" id="payMaSV">
            <input type="hidden" name="return_url" value="<?= e($currentUrl) ?>">
            <div class="modal-header">
                <h5 class="modal-title" id="payTitle">Cập nhật đóng học phí</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3 small">
                    Tổng học phí phải đóng <strong><?= e($selTermFullLabel) ?></strong>:
                    <strong id="payTotalText" class="num" style="color: var(--ctu-primary);"></strong>
                </div>
                <div class="mb-3">
                    <label for="payAmount" class="form-label small fw-bold mb-1">Tổng số tiền đã đóng &mdash; VNĐ</label>
                    <div class="d-flex gap-2">
                        <input type="number" name="so_tien_da_dong" id="payAmount" class="ctu-input flex-grow-1 num fw-bold" min="0" step="1000" required>
                        <button type="button" class="ctu-btn ctu-btn--secondary" onclick="fillFullTuition()">Đóng đủ</button>
                    </div>
                </div>
                <div>
                    <label for="payNote" class="form-label small fw-bold mb-1">Ghi chú xác nhận</label>
                    <input type="text" name="ghi_chu" id="payNote" class="ctu-input w-100" placeholder="VD: Nộp trực tiếp theo biên lai tại 90 Lý Tự Trọng">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
                <button type="submit" class="ctu-btn ctu-btn--primary">Xác nhận thanh toán</button>
            </div>
        </form>
    </div>
</div>

<script>
let currentPayTotal = 0;

function openRateModal(rt) {
    document.getElementById('rtKN').value = rt ? rt.Khoi_nganh : 'V';
    document.getElementById('rtKT').value = rt ? rt.Khoi_kien_thuc : 'DAI_CUONG';
    document.getElementById('rtDG').value = rt ? rt.Don_gia_tin_chi : 695000;
    document.getElementById('rtMG').value = rt ? rt.Muc_mien_giam_mac_dinh : 0;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalRate')).show();
}

function openPayModal(info) {
    currentPayTotal = Number(info.thanh_tien || 0);
    document.getElementById('payTitle').textContent = 'Cập nhật học phí: ' + info.ma_sv + ' - ' + info.ho_ten;
    document.getElementById('payMaSV').value = info.ma_sv;
    document.getElementById('payTotalText').textContent = currentPayTotal.toLocaleString('vi-VN') + ' đ';
    document.getElementById('payAmount').value = Number(info.da_dong || 0);
    document.getElementById('payNote').value = info.ghi_chu || '';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalPay')).show();
}

function fillFullTuition() {
    document.getElementById('payAmount').value = currentPayTotal;
}
</script>

<?php renderLayoutFooter(); ?>
