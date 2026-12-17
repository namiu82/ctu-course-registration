<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/academic_helpers.php';

$user = requireRole(['GIANG_VIEN', 'CO_VAN_HOC_TAP']);
$maCB = $user['username'];
$pdo  = getDBConnection();

$maLopCN = trim((string)($_GET['lop'] ?? ''));
if ($maLopCN === '') {
    header('Location: ' . appUrl('giang_vien/co_van.php'));
    exit;
}

$stLop = $pdo->prepare("
    SELECT lcn.Ma_lop_CN, lcn.Ten_lop_CN, lcn.Ma_nganh, lcn.Ma_khoa,
           n.Ten_nganh, n.Tong_tin_chi,
           dv.Ten_DV,
           kh.Nam_tuyen_sinh, kh.Nam_ket_thuc_du_kien,
           cb.Ho_ten AS CV_Ho_ten, cb.Hoc_ham_hoc_vi AS CV_Hoc_ham, cb.Email AS CV_Email, cb.SDT AS CV_SDT
    FROM LOP_CHUYEN_NGANH lcn
    JOIN NGANH_DAO_TAO n ON lcn.Ma_nganh = n.Ma_nganh
    JOIN DON_VI dv ON n.Ma_DV = dv.Ma_DV
    JOIN KHOA_HOC kh ON lcn.Ma_khoa = kh.Ma_khoa
    JOIN CAN_BO cb ON lcn.Ma_CB_co_van = cb.Ma_CB
    WHERE lcn.Ma_lop_CN = :lop AND lcn.Ma_CB_co_van = :cb
    LIMIT 1
");
$stLop->execute(['lop' => $maLopCN, 'cb' => $maCB]);
$lopInfo = $stLop->fetch();

if (!$lopInfo) {
    http_response_code(403);
    echo '<!DOCTYPE html><html lang="vi"><head><meta charset="UTF-8"><title>403</title></head><body style="font-family:sans-serif;padding:24px;"><h3>403 — Bạn không có quyền in danh sách lớp chuyên ngành này.</h3><a href="' . htmlspecialchars(appUrl('giang_vien/co_van.php'), ENT_QUOTES, 'UTF-8') . '">Quay lại</a></body></html>';
    exit;
}

$studySem = getCurrentStudySemester($pdo);
$studyNH  = $studySem['Ma_nam_hoc'] ?? 'NH2627';
$studyHK  = $studySem['Ma_HK'] ?? 'HK1';

$stSh = $pdo->prepare("
    SELECT Thu, Tiet_bat_dau, So_tiet, Ma_phong, Tuan_sinh_hoat
    FROM LICH_SHCVHT
    WHERE Ma_lop_CN = :lop AND Ma_nam_hoc = :nh AND Ma_HK = :hk
    LIMIT 1
");
$stSh->execute(['lop' => $maLopCN, 'nh' => $studyNH, 'hk' => $studyHK]);
$shInfo = $stSh->fetch();

$stSV = $pdo->prepare("
    SELECT Ma_SV, Ho_ten, Trang_thai_hoc
    FROM SINH_VIEN
    WHERE Ma_lop_CN = :lop
    ORDER BY Ma_SV ASC
");
$stSV->execute(['lop' => $maLopCN]);
$students = $stSV->fetchAll();

$statusLabels = [
    'Dang_hoc'   => 'Đang học',
    'Canh_bao'   => 'Cảnh báo học vụ',
    'Bao_luu'    => 'Bảo lưu',
    'Tot_nghiep' => 'Đã tốt nghiệp',
];

$rows = [];
foreach ($students as $sv) {
    $sum = calculateStudentAcademicSummary($pdo, $sv['Ma_SV']);
    $rows[] = [
        'Ma_SV'      => $sv['Ma_SV'],
        'Ho_ten'     => $sv['Ho_ten'],
        'tc_tl'      => (int)$sum['tong_tc_tich_luy'],
        'tc_ct'      => (int)$sum['tong_tc_chuong_trinh'],
        'cpa'        => $sum['cpa_tich_luy'],
        'trang_thai' => $statusLabels[$sv['Trang_thai_hoc']] ?? $sv['Trang_thai_hoc'],
    ];
}

function ePrint(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Danh sách lớp <?= ePrint($lopInfo['Ma_lop_CN']) ?> — SHCVHT | CTU</title>
    <style>
        @page { size: A4 portrait; margin: 14mm 12mm; }
        * { box-sizing: border-box; }
        body {
            font-family: "Times New Roman", Times, serif;
            color: #111;
            margin: 0;
            padding: 18px;
            background: #eef2f6;
            font-size: 13px;
            line-height: 1.4;
        }
        .toolbar {
            max-width: 820px;
            margin: 0 auto 14px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif;
        }
        .btn {
            display: inline-block;
            padding: 7px 14px;
            border-radius: 6px;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            border: 1px solid #cbd5e1;
            background: #fff;
            color: #1e293b;
        }
        .btn-primary {
            background: #0c52a0;
            border-color: #0c52a0;
            color: #fff;
        }
        .sheet {
            max-width: 820px;
            margin: 0 auto;
            background: #fff;
            padding: 24px 28px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
        }
        .head-grid {
            display: flex;
            justify-content: space-between;
            text-align: center;
            margin-bottom: 14px;
        }
        .head-grid .col-l, .head-grid .col-r { width: 48%; }
        .u-title { font-weight: 700; text-transform: uppercase; font-size: 12.5px; }
        .u-sub { font-size: 12px; }
        .doc-title {
            text-align: center;
            font-size: 16px;
            font-weight: 700;
            text-transform: uppercase;
            margin: 10px 0 4px;
        }
        .doc-sub {
            text-align: center;
            font-size: 13px;
            margin-bottom: 12px;
        }
        .meta-box {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 4px 18px;
            margin-bottom: 12px;
            font-size: 13px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 12.5px;
        }
        th, td {
            border: 1px solid #222;
            padding: 5px 6px;
        }
        th {
            background: #edf3fa;
            font-weight: 700;
            text-align: center;
        }
        .tc { text-align: center; }
        .num { font-variant-numeric: tabular-nums; }
        .sign-row {
            display: flex;
            justify-content: flex-end;
            margin-top: 22px;
        }
        .sign-box {
            width: 260px;
            text-align: center;
        }
        @media print {
            body { background: #fff; padding: 0; }
            .toolbar { display: none !important; }
            .sheet { box-shadow: none; padding: 0; max-width: 100%; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <a href="<?= ePrint(appUrl('giang_vien/co_van.php?lop=' . urlencode($maLopCN))) ?>" class="btn">&lsaquo; Quay lại Lớp cố vấn</a>
        <button type="button" class="btn btn-primary" onclick="window.print()">In danh sách A4</button>
    </div>

    <div class="sheet">
        <div class="head-grid">
            <div class="col-l">
                <div class="u-title">TRƯỜNG ĐẠI HỌC CẦN THƠ</div>
                <div class="u-title">TRƯỜNG CNTT &amp; TRUYỀN THÔNG</div>
                <div class="u-sub"><?= ePrint($lopInfo['Ten_DV']) ?></div>
            </div>
            <div class="col-r">
                <div class="u-title">CỘNG HÒA XÃ HỘI CHỦ NGHĨA VIỆT NAM</div>
                <div class="u-sub"><strong>Độc lập – Tự do – Hạnh phúc</strong></div>
            </div>
        </div>

        <div class="doc-title">DANH SÁCH SINH VIÊN LỚP CHUYÊN NGÀNH &amp; ĐIỂM DANH SHCVHT</div>
        <div class="doc-sub">
            <?= ePrint(($studySem['Ten_HK'] ?? 'Học kỳ 1') . ' — Năm học ' . ($studySem['Ten_nam_hoc'] ?? '2026-2027')) ?>
        </div>

        <div class="meta-box">
            <div><strong>Mã lớp chuyên ngành:</strong> <?= ePrint($lopInfo['Ma_lop_CN']) ?></div>
            <div><strong>Khóa học:</strong> <?= ePrint($lopInfo['Ma_khoa']) ?> &middot; Niên khóa <?= (int)$lopInfo['Nam_tuyen_sinh'] ?>–<?= (int)$lopInfo['Nam_ket_thuc_du_kien'] ?></div>
            <div><strong>Ngành đào tạo:</strong> <?= ePrint($lopInfo['Ten_nganh']) ?></div>
            <div><strong>Sĩ số:</strong> <?= count($rows) ?> sinh viên</div>
            <div><strong>Cố vấn học tập:</strong> <?= ePrint(trim(($lopInfo['CV_Hoc_ham'] ?? '') . ' ' . $lopInfo['CV_Ho_ten'])) ?></div>
            <div>
                <strong>Lịch SHCVHT:</strong>
                <?php if ($shInfo): ?>
                    <?= ePrint(formatThuLabel((int)$shInfo['Thu']) . ', ' . formatTietHoc((int)$shInfo['Tiet_bat_dau'], (int)$shInfo['So_tiet'], true) . ', Phòng ' . $shInfo['Ma_phong']) ?>
                <?php else: ?>
                    Chưa xếp lịch
                <?php endif; ?>
            </div>
        </div>

        <table>
            <thead>
                <tr>
                    <th style="width: 36px;">STT</th>
                    <th style="width: 88px;">MSSV</th>
                    <th>Họ và tên sinh viên</th>
                    <th style="width: 78px;">TC tích lũy</th>
                    <th style="width: 58px;">CPA</th>
                    <th style="width: 112px;">Trạng thái học vụ</th>
                    <th style="width: 78px;">Điểm danh</th>
                    <th style="width: 120px;">Ghi chú</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $idx => $r): ?>
                    <tr>
                        <td class="tc num"><?= $idx + 1 ?></td>
                        <td class="tc num"><strong><?= ePrint($r['Ma_SV']) ?></strong></td>
                        <td><?= ePrint($r['Ho_ten']) ?></td>
                        <td class="tc num"><?= $r['tc_tl'] ?> / <?= $r['tc_ct'] ?></td>
                        <td class="tc num"><?= $r['cpa'] !== null ? number_format((float)$r['cpa'], 2) : '—' ?></td>
                        <td class="tc"><?= ePrint($r['trang_thai']) ?></td>
                        <td></td>
                        <td></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <div class="sign-row">
            <div class="sign-box">
                <div style="font-style:italic;">Cần Thơ, ngày <?= date('d') ?> tháng <?= date('m') ?> năm <?= date('Y') ?></div>
                <div style="font-weight:700;margin-top:4px;">CỐ VẤN HỌC TẬP</div>
                <div style="height:58px;"></div>
                <div style="font-weight:700;"><?= ePrint(trim(($lopInfo['CV_Hoc_ham'] ?? '') . ' ' . $lopInfo['CV_Ho_ten'])) ?></div>
            </div>
        </div>
    </div>
</body>
</html>
