<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

$user = requireRole(['SINH_VIEN']);
$maSV = $user['username'];

$stSV = $pdo->prepare("
    SELECT sv.*, lcn.Ten_lop_CN, n.Ten_nganh, n.Trinh_do, n.Tong_tin_chi, dv.Ten_DV
    FROM SINH_VIEN sv
    JOIN LOP_CHUYEN_NGANH lcn ON sv.Ma_lop_CN = lcn.Ma_lop_CN
    JOIN NGANH_DAO_TAO n ON sv.Ma_nganh = n.Ma_nganh
    JOIN DON_VI dv ON n.Ma_DV = dv.Ma_DV
    WHERE sv.Ma_SV = :sv
    LIMIT 1
");
$stSV->execute(['sv' => $maSV]);
$sv = $stSV->fetch();

if (!$sv) {
    http_response_code(404);
    exit('Không tìm thấy thông tin sinh viên.');
}

$summary = calculateStudentAcademicSummary($pdo, $maSV);
$allSemesters = array_values($summary['theo_hoc_ky']);

$scope    = (string)($_GET['scope'] ?? 'all');
$fromTerm = (string)($_GET['from_term'] ?? '');
$toTerm   = (string)($_GET['to_term'] ?? '');

$printSemesters = $allSemesters;
if ($scope === 'range' && !empty($allSemesters)) {
    $fromIdx = 0;
    $toIdx   = count($allSemesters) - 1;
    foreach ($allSemesters as $i => $s) {
        $k = $s['Ma_nam_hoc'] . '|' . $s['Ma_HK'];
        if ($k === $fromTerm) {
            $fromIdx = $i;
        }
        if ($k === $toTerm) {
            $toIdx = $i;
        }
    }
    if ($fromIdx > $toIdx) {
        [$fromIdx, $toIdx] = [$toIdx, $fromIdx];
    }
    $printSemesters = array_slice($allSemesters, $fromIdx, $toIdx - $fromIdx + 1);
}

$nowDay   = date('d');
$nowMonth = date('m');
$nowYear  = date('Y');
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bảng điểm học tập cá nhân - <?= e($sv['Ma_SV']) ?> | Đại học Cần Thơ</title>
    <link rel="icon" type="image/svg+xml" href="https://upload.wikimedia.org/wikipedia/vi/6/6c/Logo_Dai_hoc_Can_Tho.svg">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <style>
        body {
            background: #e9eef4;
            color: #111827;
            font-family: 'Times New Roman', Times, serif;
            font-size: 13.5px;
            line-height: 1.42;
            margin: 0;
            padding: 20px 14px 40px;
        }
        .print-toolbar {
            max-width: 900px;
            margin: 0 auto 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            font-family: 'Segoe UI', Roboto, Arial, sans-serif;
            background: #ffffff;
            border: 1px solid #d6e0eb;
            border-radius: 10px;
            padding: 10px 16px;
        }
        .print-paper {
            max-width: 900px;
            margin: 0 auto;
            background: #ffffff;
            border: 1px solid #d6e0eb;
            border-radius: 12px;
            padding: 28px 34px 36px;
        }
        .doc-head {
            display: flex;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 18px;
        }
        .doc-head-col {
            text-align: center;
            flex: 1;
        }
        .doc-head-upper {
            font-size: 12.5px;
            font-weight: 700;
            text-transform: uppercase;
        }
        .doc-head-sub {
            font-size: 12.5px;
            font-weight: 700;
        }
        .doc-head-line {
            width: 120px;
            height: 1px;
            background: #111827;
            margin: 4px auto 0;
        }
        .doc-title {
            text-align: center;
            font-size: 18px;
            font-weight: 700;
            text-transform: uppercase;
            margin: 12px 0 4px;
            letter-spacing: 0.02em;
        }
        .doc-subtitle {
            text-align: center;
            font-style: italic;
            font-size: 12.5px;
            margin-bottom: 16px;
            color: #374151;
        }
        .info-grid {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
            font-size: 13px;
        }
        .info-grid td {
            padding: 3px 6px 3px 0;
            vertical-align: top;
        }
        .sem-caption {
            font-weight: 700;
            font-size: 13.5px;
            margin: 14px 0 5px;
            color: #0c52a0;
        }
        table.grade-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 12.5px;
            font-variant-numeric: tabular-nums;
        }
        table.grade-table th,
        table.grade-table td {
            border: 1px solid #374151;
            padding: 4px 6px;
            vertical-align: middle;
        }
        table.grade-table th {
            background: #eef4fb;
            font-weight: 700;
            text-align: center;
        }
        .sem-foot {
            border: 1px solid #374151;
            border-top: none;
            padding: 6px 10px;
            background: #fafafa;
            font-size: 12.5px;
            display: flex;
            flex-wrap: wrap;
            gap: 4px 20px;
        }
        .overall-box {
            margin-top: 18px;
            border: 1.5px solid #111827;
            padding: 10px 14px;
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 8px 16px;
            font-size: 13px;
        }
        .sign-row {
            margin-top: 22px;
            display: flex;
            justify-content: flex-end;
        }
        .sign-box {
            text-align: center;
            width: 280px;
        }
        @media print {
            body {
                background: #ffffff;
                padding: 0;
            }
            .no-print {
                display: none !important;
            }
            .print-paper {
                max-width: 100%;
                border: none;
                border-radius: 0;
                padding: 0;
            }
            .sem-caption {
                color: #000000;
                page-break-after: avoid;
            }
            tr {
                page-break-inside: avoid;
            }
            @page {
                size: A4 portrait;
                margin: 14mm 12mm;
            }
        }
    </style>
</head>
<body>

<div class="print-toolbar no-print">
    <div>
        <strong style="color:#0c52a0;">Bản in Bảng điểm cá nhân</strong>
        <span class="text-secondary small ms-2">
            Phạm vi: <?= $scope === 'range' ? count($printSemesters) . ' học kỳ đã chọn' : 'Tất cả học kỳ (' . count($printSemesters) . ' kỳ)' ?>
        </span>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= e(appUrl('sinh_vien/ket_qua.php')) ?>" class="btn btn-sm btn-outline-secondary" style="border-radius:8px;">
            Quay lại Kết quả học tập
        </a>
        <button type="button" class="btn btn-sm btn-primary" style="border-radius:8px;background:#0c52a0;border-color:#0c52a0;" onclick="window.print()">
            <i class="fa-solid fa-print me-1" aria-hidden="true"></i> In bảng điểm
        </button>
    </div>
</div>

<div class="print-paper">
    <div class="doc-head">
        <div class="doc-head-col">
            <div class="doc-head-upper">BỘ GIÁO DỤC VÀ ĐÀO TẠO</div>
            <div class="doc-head-upper">TRƯỜNG ĐẠI HỌC CẦN THƠ</div>
            <div class="doc-head-sub">Trường Công nghệ Thông tin và Truyền thông</div>
            <div class="doc-head-line"></div>
        </div>
        <div class="doc-head-col">
            <div class="doc-head-upper">CỘNG HÒA XÃ HỘI CHỦ NGHĨA VIỆT NAM</div>
            <div class="doc-head-sub">Độc lập – Tự do – Hạnh phúc</div>
            <div class="doc-head-line"></div>
        </div>
    </div>

    <div class="doc-title">BẢNG ĐIỂM HỌC TẬP CÁ NHÂN</div>
    <div class="doc-subtitle">(Bản trích xuất từ Hệ thống Quản lý Đào tạo — phục vụ tra cứu học vụ)</div>

    <table class="info-grid">
        <tbody>
            <tr>
                <td style="width:52%;">Họ và tên sinh viên: <strong><?= e($sv['Ho_ten']) ?></strong></td>
                <td>Mã số sinh viên: <strong><?= e($sv['Ma_SV']) ?></strong></td>
            </tr>
            <tr>
                <td>Ngày sinh: <strong><?= e(date('d/m/Y', strtotime($sv['Ngay_sinh']))) ?></strong> &nbsp;|&nbsp; Giới tính: <strong><?= e($sv['Gioi_tinh']) ?></strong></td>
                <td>Lớp chuyên ngành: <strong><?= e($sv['Ma_lop_CN']) ?></strong> &nbsp;|&nbsp; Khóa: <strong><?= e($sv['Ma_khoa']) ?></strong></td>
            </tr>
            <tr>
                <td>Ngành đào tạo: <strong><?= e($sv['Ten_nganh']) ?></strong> (<?= e($sv['Trinh_do']) ?>)</td>
                <td>Khoa quản lý: <strong><?= e($sv['Ten_DV']) ?></strong></td>
            </tr>
        </tbody>
    </table>

    <?php if (empty($printSemesters)): ?>
        <p class="text-center fst-italic my-4">Không có dữ liệu học phần trong phạm vi đã chọn.</p>
    <?php else: ?>
        <?php foreach ($printSemesters as $sem):
            $hasGraded = false;
            $hasPending = false;
            foreach ($sem['mon_hoc'] as $mh) {
                $laRut = ($mh['Trang_thai_DK'] === 'Da_rut' || $mh['Trang_thai_qua_mon'] === 'Rut_HP' || $mh['Diem_chu'] === 'W');
                if ($laRut) {
                    continue;
                }
                $laMien = ((int)$mh['La_diem_mien'] === 1 || $mh['Trang_thai_qua_mon'] === 'Mien' || $mh['Diem_chu'] === 'M');
                if ($laMien || $mh['Diem_so'] !== null || $mh['Diem_he_4'] !== null) {
                    $hasGraded = true;
                } else {
                    $hasPending = true;
                }
            }
            $isProcessingOnly = !$hasGraded && $hasPending;
        ?>
            <div class="sem-caption"><?= e($sem['Ten_HK'] . ' — Năm học ' . $sem['Ten_nam_hoc']) ?></div>
            <table class="grade-table">
                <thead>
                    <tr>
                        <th style="width:36px;">STT</th>
                        <th style="width:74px;">Mã HP</th>
                        <th>Tên học phần</th>
                        <th style="width:58px;">ĐK</th>
                        <th style="width:50px;">Nhóm</th>
                        <th style="width:46px;">TC</th>
                        <th style="width:62px;">Điểm chữ</th>
                        <th style="width:68px;">Điểm số</th>
                        <th style="width:54px;">Tích lũy</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($sem['mon_hoc'] as $i => $m):
                        $isDK        = ((int)$m['La_dieu_kien'] === 1);
                        $isWithdrawn = ($m['Trang_thai_DK'] === 'Da_rut' || $m['Trang_thai_qua_mon'] === 'Rut_HP' || $m['Diem_chu'] === 'W');
                        $isMien      = (!$isWithdrawn && ((int)$m['La_diem_mien'] === 1 || $m['Trang_thai_qua_mon'] === 'Mien' || $m['Diem_chu'] === 'M'));
                        $isPending   = (!$isWithdrawn && !$isMien && $m['Diem_so'] === null && $m['Diem_he_4'] === null);
                        $isFail      = (!$isWithdrawn && !$isMien && !$isPending && ($m['Trang_thai_qua_mon'] === 'Khong_dat' || $m['Diem_chu'] === 'F'));
                        $isPassed    = (!$isWithdrawn && ($isMien || (!$isPending && !$isFail)));

                        $diemChu = $isWithdrawn ? 'W' : ($isMien ? 'M' : ($isPending ? '' : (string)($m['Diem_chu'] ?? '')));
                        $diemSo  = ($isWithdrawn || $isPending) ? '' : ($isMien ? '*(BL)' : number_format((float)$m['Diem_so'], 1));
                    ?>
                        <tr>
                            <td class="text-center"><?= $i + 1 ?></td>
                            <td class="text-center fw-bold"><?= e($m['Ma_mon']) ?></td>
                            <td><?= e($m['Ten_mon']) ?><?= $isDK ? ' (*)' : '' ?></td>
                            <td class="text-center"><?= $isDK ? 'x' : '' ?></td>
                            <td class="text-center"><?= e($m['Ma_nhom']) ?></td>
                            <td class="text-center"><?= (int)$m['So_tin_chi'] ?></td>
                            <td class="text-center fw-bold"><?= e($diemChu) ?></td>
                            <td class="text-center"><?= e($diemSo) ?></td>
                            <td class="text-center fw-bold"><?= $isPassed ? '*' : '' ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <div class="sem-foot">
                <?php if ($isProcessingOnly): ?>
                    <em>Hệ thống đang xử lý điểm học kỳ này. Tổng tín chỉ đăng ký: <strong><?= (int)$sem['tc_dang_ky'] ?></strong>.</em>
                <?php else: ?>
                    <span>TC đăng ký: <strong><?= (int)$sem['tc_dang_ky'] ?></strong></span>
                    <span>TC tích lũy HK: <strong><?= (int)$sem['tc_tich_luy_hk'] ?></strong></span>
                    <span>TC tích lũy cộng dồn: <strong><?= (int)$sem['tc_tich_luy_luy_tien'] ?></strong></span>
                    <span>ĐTB học kỳ: <strong><?= $sem['gpa_hk'] !== null ? number_format((float)$sem['gpa_hk'], 2) : '—' ?></strong></span>
                    <span>ĐTB tích lũy: <strong><?= $sem['cpa_luy_tien'] !== null ? number_format((float)$sem['cpa_luy_tien'], 2) : '—' ?></strong></span>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>

    <div class="overall-box">
        <div>Tổng tín chỉ tích lũy: <strong><?= (int)$summary['tong_tc_tich_luy'] ?> / <?= (int)$summary['tong_tc_chuong_trinh'] ?> TC</strong></div>
        <div>Điểm TB tích lũy (CPA): <strong><?= $summary['cpa_tich_luy'] !== null ? number_format((float)$summary['cpa_tich_luy'], 2) : '—' ?> / 4.00</strong></div>
        <div>Xếp loại học lực: <strong><?= e($summary['xep_loai']) ?></strong></div>
    </div>

    <div class="mt-2" style="font-size:11.5px;color:#374151;">
        Ghi chú: <code>(*)</code> Học phần điều kiện; <code>M / *(BL)</code> Học phần được miễn / bảo lưu (tính tích lũy, không tính GPA); <code>W</code> Học phần đã rút (không tính GPA và không tích lũy); các học phần GDTC, GDQP không tính vào điểm trung bình chung.
    </div>

    <div class="sign-row">
        <div class="sign-box">
            <div><em>Cần Thơ, ngày <?= e($nowDay) ?> tháng <?= e($nowMonth) ?> năm <?= e($nowYear) ?></em></div>
            <div class="fw-bold mt-1">SINH VIÊN</div>
            <div style="height: 52px;"></div>
            <div class="fw-bold"><?= e($sv['Ho_ten']) ?></div>
        </div>
    </div>
</div>

</body>
</html>
