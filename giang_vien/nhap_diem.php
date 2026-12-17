<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';

$user = requireRole(['GIANG_VIEN', 'CO_VAN_HOC_TAP']);
$maCB = $user['username'];

$maLop = trim((string)($_REQUEST['ma_lop'] ?? ''));
if ($maLop === '') {
    header('Location: ' . appUrl('giang_vien/lop_day.php'));
    exit;
}

// ============================================================================
// KIỂM TRA BẢO MẬT PHÍA MÁY CHỦ: XÁC MINH LỚP THUỘC PHÂN CÔNG CỦA GIẢNG VIÊN
// ============================================================================
$stCheck = $pdo->prepare("
    SELECT l.*, nh.Ten_nam_hoc, hk.Ten_HK,
           m.Ten_mon, m.So_tin_chi, m.La_dieu_kien, m.Khong_tinh_GPA,
           cb.Ho_ten AS Ten_GV, cb.Hoc_ham_hoc_vi
    FROM GIANG_DAY gd
    JOIN LOP_HOC_PHAN l ON gd.Ma_lop = l.Ma_lop
    JOIN MON_HOC m ON l.Ma_mon = m.Ma_mon
    JOIN NAM_HOC nh ON l.Ma_nam_hoc = nh.Ma_nam_hoc
    JOIN HOC_KY hk ON l.Ma_HK = hk.Ma_HK
    JOIN CAN_BO cb ON gd.Ma_CB = cb.Ma_CB
    WHERE gd.Ma_lop = :ml AND gd.Ma_CB = :cb
    LIMIT 1
");
$stCheck->execute(['ml' => $maLop, 'cb' => $maCB]);
$lop = $stCheck->fetch();

if (!$lop) {
    http_response_code(403);
    $backUrl = htmlspecialchars(appUrl('giang_vien/lop_day.php'), ENT_QUOTES, 'UTF-8');
    $cssUrl  = htmlspecialchars(appUrl('assets/css/app.css'), ENT_QUOTES, 'UTF-8');
    $mlEsc   = htmlspecialchars($maLop, ENT_QUOTES, 'UTF-8');
    $cbEsc   = htmlspecialchars($maCB, ENT_QUOTES, 'UTF-8');
    echo <<<HTML
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>403 - Không có quyền truy cập lớp học phần | CTU</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="{$cssUrl}" rel="stylesheet">
</head>
<body style="justify-content:center;align-items:center;padding:24px;">
    <div class="ctu-sheet" style="max-width:540px;width:100%;">
        <div class="ctu-section-head">
            <h1 class="ctu-section-title" style="color:#b42318;">403 — Không có quyền truy cập lớp học phần</h1>
        </div>
        <p class="mb-2">Lớp học phần <strong>{$mlEsc}</strong> không tồn tại hoặc không thuộc phân công giảng dạy của cán bộ <strong>{$cbEsc}</strong>.</p>
        <p class="text-secondary small mb-4">Hệ thống khóa truy cập chéo nhằm bảo mật dữ liệu bảng điểm sinh viên.</p>
        <a href="{$backUrl}" class="ctu-btn ctu-btn--primary">Quay lại Danh sách lớp giảng dạy</a>
    </div>
</body>
</html>
HTML;
    exit;
}

// Toàn bộ lịch học của lớp
$stSess = $pdo->prepare("
    SELECT Thu, Tiet_bat_dau, So_tiet, Ma_phong
    FROM LICH_HOC
    WHERE Ma_lop = :ml
    ORDER BY Thu ASC, Tiet_bat_dau ASC
");
$stSess->execute(['ml' => $maLop]);
$lopSessions = $stSess->fetchAll();

$nhapPeriod = isPeriodOpen($pdo, 'NHAP_DIEM', $lop['Ma_nam_hoc'], $lop['Ma_HK']);
$isChotDiem = ((int)($lop['Da_chot_diem'] ?? 0) === 1 || $lop['Trang_thai_lop'] === 'Da_chot_diem');
$isLocked   = (!$nhapPeriod['is_open'] || $isChotDiem || $lop['Trang_thai_lop'] === 'Da_huy');
$tyLeQT     = (int)($lop['Ty_le_qua_trinh'] ?? 40);
if (!in_array($tyLeQT, [30, 40, 50], true)) {
    $tyLeQT = 40;
}
$wkRange = formatStudyWeeksRange((string)($lop['Tuan_hoc'] ?? ''), (string)$lop['Ma_HK']);

// ============================================================================
// XUẤT MẪU CSV (BOM UTF-8 CHUẨN EXCEL TIẾNG VIỆT)
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['export_csv'])) {
    $stCsv = $pdo->prepare("
        SELECT ct.Trang_thai_DK, ct.Diem_qua_trinh, ct.Diem_cuoi_ky, ct.Diem_so, ct.Diem_chu, ct.La_diem_mien, ct.Trang_thai_qua_mon,
               dk.Ma_SV, sv.Ho_ten
        FROM CHI_TIET_DANG_KY ct
        JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
        JOIN SINH_VIEN sv ON dk.Ma_SV = sv.Ma_SV
        WHERE ct.Ma_lop = :ml AND ct.Trang_thai_DK IN ('Da_dang_ky', 'Da_rut')
        ORDER BY dk.Ma_SV ASC
    ");
    $stCsv->execute(['ml' => $maLop]);
    $csvRows = $stCsv->fetchAll();

    $filename = 'BangDiem_' . preg_replace('/[^A-Za-z0-9_-]/', '', $maLop) . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['STT', 'MSSV', 'Ho_ten', 'Diem_qua_trinh', 'Diem_cuoi_ky', 'Diem_tong_ket'], ',', '"', '');
    foreach ($csvRows as $idx => $r) {
        $isW = ($r['Trang_thai_DK'] === 'Da_rut' || $r['Trang_thai_qua_mon'] === 'Rut_HP' || $r['Diem_chu'] === 'W');
        $isM = (!$isW && ((int)$r['La_diem_mien'] === 1 || $r['Trang_thai_qua_mon'] === 'Mien' || $r['Diem_chu'] === 'M'));
        if ($isW) {
            fputcsv($out, [$idx + 1, $r['Ma_SV'], $r['Ho_ten'], '', '', 'W'], ',', '"', '');
        } elseif ($isM) {
            fputcsv($out, [$idx + 1, $r['Ma_SV'], $r['Ho_ten'], '', '', 'M'], ',', '"', '');
        } else {
            fputcsv($out, [
                $idx + 1,
                $r['Ma_SV'],
                $r['Ho_ten'],
                $r['Diem_qua_trinh'] !== null ? number_format((float)$r['Diem_qua_trinh'], 1, '.', '') : '',
                $r['Diem_cuoi_ky'] !== null ? number_format((float)$r['Diem_cuoi_ky'], 1, '.', '') : '',
                $r['Diem_so'] !== null ? number_format((float)$r['Diem_so'], 1, '.', '') : '',
            ], ',', '"', '');
        }
    }
    fclose($out);
    exit;
}

// ============================================================================
// XỬ LÝ POST: LƯU ĐIỂM (save_draft), CHỐT BẢNG ĐIỂM (finalize_grades), NHẬP CSV
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action      = (string)($_POST['action'] ?? '');
    $redirectUrl = appUrl('giang_vien/nhap_diem.php?ma_lop=' . urlencode($maLop));

    if ($isLocked) {
        setFlash('danger', 'Bảng điểm lớp này đang bị khóa chỉnh sửa do đã chốt điểm hoặc ngoài thời gian đợt nhập điểm.');
        header('Location: ' . $redirectUrl);
        exit;
    }

    // 1. NHẬP ĐIỂM NHANH TỪ TỆP CSV
    if ($action === 'import_csv') {
        $postWeight = (int)($_POST['ty_le_qt'] ?? $tyLeQT);
        if (!in_array($postWeight, [30, 40, 50], true)) {
            $postWeight = $tyLeQT;
        }

        if (empty($_FILES['csv_file']['tmp_name']) || (int)($_FILES['csv_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            setFlash('danger', 'Vui lòng chọn tệp CSV hợp lệ để nhập điểm.');
            header('Location: ' . $redirectUrl);
            exit;
        }

        $rawContent = (string)file_get_contents($_FILES['csv_file']['tmp_name']);
        $rawContent = preg_replace('/^\xEF\xBB\xBF/', '', $rawContent) ?? $rawContent;
        $lines = preg_split('/\r\n|\r|\n/', trim($rawContent)) ?: [];
        if (count($lines) < 2) {
            setFlash('danger', 'Tệp CSV không có dữ liệu sinh viên.');
            header('Location: ' . $redirectUrl);
            exit;
        }

        $firstLine = $lines[0];
        $delimiter = (substr_count($firstLine, ';') > substr_count($firstLine, ',')) ? ';' : ',';
        $headers   = array_map(fn($h) => strtolower(trim((string)$h)), str_getcsv($firstLine, $delimiter, '"', ''));

        $idxMSSV = array_search('mssv', $headers, true);
        if ($idxMSSV === false) $idxMSSV = 1;
        $idxQT = array_search('diem_qua_trinh', $headers, true);
        if ($idxQT === false) $idxQT = 3;
        $idxCK = array_search('diem_cuoi_ky', $headers, true);
        if ($idxCK === false) $idxCK = 4;
        $idxTK = array_search('diem_tong_ket', $headers, true);
        if ($idxTK === false) $idxTK = 5;

        try {
            $pdo->beginTransaction();

            $stList = $pdo->prepare("
                SELECT ct.Ma_phieu, ct.Trang_thai_DK, ct.La_diem_mien, ct.Trang_thai_qua_mon, ct.Diem_chu, dk.Ma_SV
                FROM CHI_TIET_DANG_KY ct
                JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
                WHERE ct.Ma_lop = :ml AND ct.Trang_thai_DK IN ('Da_dang_ky', 'Da_rut')
                FOR UPDATE
            ");
            $stList->execute(['ml' => $maLop]);
            $rosterBySV = [];
            foreach ($stList->fetchAll() as $r) {
                $rosterBySV[strtoupper(trim((string)$r['Ma_SV']))] = $r;
            }

            $stUpd = $pdo->prepare("
                UPDATE CHI_TIET_DANG_KY
                SET Diem_qua_trinh = :qt,
                    Diem_cuoi_ky = :ck,
                    Diem_so = :ds,
                    Diem_chu = :dc,
                    Diem_he_4 = :d4,
                    Trang_thai_qua_mon = :tt
                WHERE Ma_phieu = :mp AND Ma_lop = :ml AND Trang_thai_DK = 'Da_dang_ky' AND La_diem_mien = 0
            ");

            $imported = 0;
            $skipped  = 0;
            $errors   = [];
            $usedComp = false;

            for ($li = 1; $li < count($lines); $li++) {
                if (trim($lines[$li]) === '') continue;
                $cols = str_getcsv($lines[$li], $delimiter, '"', '');
                $mssv = strtoupper(trim((string)($cols[$idxMSSV] ?? '')));
                if ($mssv === '' || !isset($rosterBySV[$mssv])) {
                    $skipped++;
                    continue;
                }
                $rowInfo = $rosterBySV[$mssv];
                $isW = ($rowInfo['Trang_thai_DK'] === 'Da_rut' || $rowInfo['Trang_thai_qua_mon'] === 'Rut_HP' || $rowInfo['Diem_chu'] === 'W');
                $isM = (!$isW && ((int)$rowInfo['La_diem_mien'] === 1 || $rowInfo['Trang_thai_qua_mon'] === 'Mien' || $rowInfo['Diem_chu'] === 'M'));
                if ($isW || $isM) {
                    $skipped++;
                    continue;
                }

                $rawQT = trim(str_replace(',', '.', (string)($cols[$idxQT] ?? '')));
                $rawCK = trim(str_replace(',', '.', (string)($cols[$idxCK] ?? '')));
                $rawTK = trim(str_replace(',', '.', (string)($cols[$idxTK] ?? '')));

                if (in_array(strtoupper($rawTK), ['W', 'M'], true)) {
                    $skipped++;
                    continue;
                }
                if ($rawQT === '' && $rawCK === '' && $rawTK === '') {
                    continue;
                }

                $qtVal = null;
                $ckVal = null;
                $tkVal = null;

                if ($rawQT !== '') {
                    if (!is_numeric($rawQT) || (float)$rawQT < 0.0 || (float)$rawQT > 10.0) {
                        $errors[] = "Dòng " . ($li + 1) . " ({$mssv}): Điểm quá trình '{$rawQT}' ngoài khoảng 0.0–10.0.";
                        continue;
                    }
                    $qtVal = round((float)$rawQT, 1);
                }
                if ($rawCK !== '') {
                    if (!is_numeric($rawCK) || (float)$rawCK < 0.0 || (float)$rawCK > 10.0) {
                        $errors[] = "Dòng " . ($li + 1) . " ({$mssv}): Điểm cuối kỳ '{$rawCK}' ngoài khoảng 0.0–10.0.";
                        continue;
                    }
                    $ckVal = round((float)$rawCK, 1);
                }
                if ($rawTK !== '') {
                    if (!is_numeric($rawTK) || (float)$rawTK < 0.0 || (float)$rawTK > 10.0) {
                        $errors[] = "Dòng " . ($li + 1) . " ({$mssv}): Điểm tổng kết '{$rawTK}' ngoài khoảng 0.0–10.0.";
                        continue;
                    }
                    $tkVal = round((float)$rawTK, 1);
                } elseif ($qtVal !== null && $ckVal !== null) {
                    $tkVal = round(($qtVal * $postWeight + $ckVal * (100 - $postWeight)) / 100, 1);
                    $usedComp = true;
                } else {
                    $errors[] = "Dòng " . ($li + 1) . " ({$mssv}): Thiếu điểm tổng kết hoặc thiếu một trong hai điểm thành phần.";
                    continue;
                }

                if ($qtVal !== null || $ckVal !== null) {
                    $usedComp = true;
                }

                $qd = convertScoreToCTU($tkVal, false);
                $stUpd->execute([
                    'qt' => $qtVal,
                    'ck' => $ckVal,
                    'ds' => $tkVal,
                    'dc' => $qd['diem_chu'],
                    'd4' => $qd['diem_he_4'],
                    'tt' => $qd['trang_thai'],
                    'mp' => $rowInfo['Ma_phieu'],
                    'ml' => $maLop,
                ]);
                $imported++;
            }

            if (!empty($errors)) {
                $pdo->rollBack();
                setFlash('danger', 'Tệp CSV có lỗi dữ liệu: ' . implode(' | ', array_slice($errors, 0, 5)));
                header('Location: ' . $redirectUrl);
                exit;
            }

            if ($usedComp) {
                $pdo->prepare("UPDATE LOP_HOC_PHAN SET Ty_le_qua_trinh = :tl WHERE Ma_lop = :ml")
                    ->execute(['tl' => $postWeight, 'ml' => $maLop]);
            }

            $pdo->commit();
            setFlash('success', "Đã nhập điểm từ tệp CSV cho {$imported} sinh viên lớp [{$maLop}]" . ($skipped > 0 ? " (bỏ qua {$skipped} dòng không thuộc lớp hoặc đã rút/miễn)." : '.'));
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            setFlash('danger', 'Lỗi khi đọc tệp CSV: ' . $e->getMessage());
        }

        header('Location: ' . $redirectUrl);
        exit;
    }

    // 2. LƯU BẢNG ĐIỂM HOẶC CHỐT BẢNG ĐIỂM CHÍNH THỨC
    if (in_array($action, ['save_draft', 'finalize_grades'], true)) {
        $gradeMode  = ((string)($_POST['grade_mode'] ?? 'total') === 'component') ? 'component' : 'total';
        $postWeight = (int)($_POST['ty_le_qt'] ?? $tyLeQT);
        if (!in_array($postWeight, [30, 40, 50], true)) {
            $postWeight = 40;
        }

        $scoresInput = is_array($_POST['scores'] ?? null) ? $_POST['scores'] : [];
        $qtInput     = is_array($_POST['qt_scores'] ?? null) ? $_POST['qt_scores'] : [];
        $ckInput     = is_array($_POST['ck_scores'] ?? null) ? $_POST['ck_scores'] : [];

        try {
            $pdo->beginTransaction();

            $pdo->prepare("UPDATE LOP_HOC_PHAN SET Ty_le_qua_trinh = :tl WHERE Ma_lop = :ml")
                ->execute(['tl' => $postWeight, 'ml' => $maLop]);

            $stList = $pdo->prepare("
                SELECT ct.Ma_phieu, ct.La_diem_mien, ct.Trang_thai_DK, ct.Trang_thai_qua_mon, ct.Diem_chu, dk.Ma_SV, sv.Ho_ten
                FROM CHI_TIET_DANG_KY ct
                JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
                JOIN SINH_VIEN sv ON dk.Ma_SV = sv.Ma_SV
                WHERE ct.Ma_lop = :ml AND ct.Trang_thai_DK = 'Da_dang_ky'
                FOR UPDATE
            ");
            $stList->execute(['ml' => $maLop]);
            $enrolledRows = $stList->fetchAll();

            $stUpd = $pdo->prepare("
                UPDATE CHI_TIET_DANG_KY
                SET Diem_qua_trinh = :qt,
                    Diem_cuoi_ky = :ck,
                    Diem_so = :ds,
                    Diem_chu = :dc,
                    Diem_he_4 = :d4,
                    Trang_thai_qua_mon = :tt
                WHERE Ma_phieu = :mp AND Ma_lop = :ml AND Trang_thai_DK = 'Da_dang_ky' AND La_diem_mien = 0
            ");

            $validationErrors = [];
            $updatedCount = 0;

            foreach ($enrolledRows as $er) {
                $isMien = ((int)$er['La_diem_mien'] === 1 || $er['Trang_thai_qua_mon'] === 'Mien' || $er['Diem_chu'] === 'M');
                if ($isMien) {
                    continue;
                }
                $mp = $er['Ma_phieu'];

                if ($gradeMode === 'component') {
                    $rawQT = trim(str_replace(',', '.', (string)($qtInput[$mp] ?? '')));
                    $rawCK = trim(str_replace(',', '.', (string)($ckInput[$mp] ?? '')));
                    $rawTK = trim(str_replace(',', '.', (string)($scoresInput[$mp] ?? '')));

                    if ($rawQT === '' && $rawCK === '' && $rawTK === '') {
                        $stUpd->execute([
                            'qt' => null, 'ck' => null, 'ds' => null, 'dc' => null, 'd4' => null,
                            'tt' => 'Dang_hoc', 'mp' => $mp, 'ml' => $maLop,
                        ]);
                        $updatedCount++;
                        continue;
                    }

                    $qtVal = null;
                    $ckVal = null;
                    if ($rawQT !== '') {
                        if (!is_numeric($rawQT) || (float)$rawQT < 0.0 || (float)$rawQT > 10.0) {
                            $validationErrors[] = "MSSV {$er['Ma_SV']}: điểm quá trình '{$rawQT}' phải từ 0.0 đến 10.0.";
                            continue;
                        }
                        $qtVal = round((float)$rawQT, 1);
                    }
                    if ($rawCK !== '') {
                        if (!is_numeric($rawCK) || (float)$rawCK < 0.0 || (float)$rawCK > 10.0) {
                            $validationErrors[] = "MSSV {$er['Ma_SV']}: điểm cuối kỳ '{$rawCK}' phải từ 0.0 đến 10.0.";
                            continue;
                        }
                        $ckVal = round((float)$rawCK, 1);
                    }

                    $tkVal = null;
                    if ($qtVal !== null && $ckVal !== null) {
                        $tkVal = round(($qtVal * $postWeight + $ckVal * (100 - $postWeight)) / 100, 1);
                    } elseif ($rawTK !== '') {
                        if (!is_numeric($rawTK) || (float)$rawTK < 0.0 || (float)$rawTK > 10.0) {
                            $validationErrors[] = "MSSV {$er['Ma_SV']}: điểm tổng kết '{$rawTK}' phải từ 0.0 đến 10.0.";
                            continue;
                        }
                        $tkVal = round((float)$rawTK, 1);
                    }

                    if ($tkVal === null) {
                        // Chỉ mới nhập 1 thành phần -> lưu tạm thành phần, giữ điểm tổng kết NULL
                        $stUpd->execute([
                            'qt' => $qtVal, 'ck' => $ckVal, 'ds' => null, 'dc' => null, 'd4' => null,
                            'tt' => 'Dang_hoc', 'mp' => $mp, 'ml' => $maLop,
                        ]);
                        $updatedCount++;
                        continue;
                    }

                    $qd = convertScoreToCTU($tkVal, false);
                    $stUpd->execute([
                        'qt' => $qtVal,
                        'ck' => $ckVal,
                        'ds' => $tkVal,
                        'dc' => $qd['diem_chu'],
                        'd4' => $qd['diem_he_4'],
                        'tt' => $qd['trang_thai'],
                        'mp' => $mp,
                        'ml' => $maLop,
                    ]);
                    $updatedCount++;
                } else {
                    if (!array_key_exists($mp, $scoresInput)) {
                        continue;
                    }
                    $raw = trim(str_replace(',', '.', (string)$scoresInput[$mp]));
                    if ($raw === '') {
                        $stUpd->execute([
                            'qt' => null, 'ck' => null, 'ds' => null, 'dc' => null, 'd4' => null,
                            'tt' => 'Dang_hoc', 'mp' => $mp, 'ml' => $maLop,
                        ]);
                        $updatedCount++;
                        continue;
                    }
                    if (!is_numeric($raw)) {
                        $validationErrors[] = "MSSV {$er['Ma_SV']}: điểm '{$raw}' không phải số hợp lệ.";
                        continue;
                    }
                    $num = round((float)$raw, 1);
                    if ($num < 0.0 || $num > 10.0) {
                        $validationErrors[] = "MSSV {$er['Ma_SV']}: điểm {$num} phải nằm trong khoảng 0.0 đến 10.0.";
                        continue;
                    }
                    $qd = convertScoreToCTU($num, false);
                    $stUpd->execute([
                        'qt' => null,
                        'ck' => null,
                        'ds' => $num,
                        'dc' => $qd['diem_chu'],
                        'd4' => $qd['diem_he_4'],
                        'tt' => $qd['trang_thai'],
                        'mp' => $mp,
                        'ml' => $maLop,
                    ]);
                    $updatedCount++;
                }
            }

            if (!empty($validationErrors)) {
                $pdo->rollBack();
                setFlash('danger', 'Dữ liệu điểm không hợp lệ: ' . implode(' | ', array_slice($validationErrors, 0, 5)));
                header('Location: ' . $redirectUrl);
                exit;
            }

            if ($action === 'finalize_grades') {
                $stMiss = $pdo->prepare("
                    SELECT COUNT(*)
                    FROM CHI_TIET_DANG_KY
                    WHERE Ma_lop = :ml
                      AND Trang_thai_DK = 'Da_dang_ky'
                      AND La_diem_mien = 0
                      AND Trang_thai_qua_mon NOT IN ('Mien', 'Rut_HP')
                      AND Diem_so IS NULL
                ");
                $stMiss->execute(['ml' => $maLop]);
                $missingCnt = (int)$stMiss->fetchColumn();

                if ($missingCnt > 0) {
                    $pdo->rollBack();
                    setFlash('danger', "Chưa thể chốt bảng điểm chính thức: vẫn còn {$missingCnt} sinh viên chưa có điểm tổng kết. Vui lòng nhập đủ điểm hoặc nhấn Lưu bảng điểm.");
                    header('Location: ' . $redirectUrl);
                    exit;
                }

                $pdo->prepare("
                    UPDATE LOP_HOC_PHAN
                    SET Trang_thai_lop = 'Da_chot_diem',
                        Da_chot_diem = 1,
                        Ngay_chot_diem = NOW()
                    WHERE Ma_lop = :ml
                ")->execute(['ml' => $maLop]);
                $pdo->commit();
                setFlash('success', "Đã chốt bảng điểm chính thức cho lớp [{$maLop}]. Toàn bộ ô nhập đã được khóa; nếu cần đính chính điểm vui lòng gửi đề nghị về Phòng Đào tạo để mở khóa.");
            } else {
                $pdo->commit();
                setFlash('success', "Đã lưu bảng điểm cho {$updatedCount} sinh viên lớp [{$maLop}]. Bạn vẫn có thể tiếp tục điều chỉnh trước khi chốt bảng điểm chính thức.");
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            setFlash('danger', 'Lỗi khi lưu bảng điểm: ' . $e->getMessage());
        }

        header('Location: ' . $redirectUrl);
        exit;
    }
}

// ============================================================================
// NẠP DANH SÁCH SINH VIÊN (BAO GỒM CẢ ĐÃ RÚT W & MIỄN M) & THỐNG KÊ ĐIỂM LỚP
// ============================================================================
$stStudents = $pdo->prepare("
    SELECT ct.Ma_phieu, ct.Trang_thai_DK, ct.Diem_qua_trinh, ct.Diem_cuoi_ky,
           ct.Diem_so, ct.Diem_chu, ct.Diem_he_4, ct.La_diem_mien, ct.Trang_thai_qua_mon,
           dk.Ma_SV, sv.Ho_ten, sv.Ma_lop_CN, sv.Email
    FROM CHI_TIET_DANG_KY ct
    JOIN DANG_KY_HOC_PHAN dk ON ct.Ma_phieu = dk.Ma_phieu
    JOIN SINH_VIEN sv ON dk.Ma_SV = sv.Ma_SV
    WHERE ct.Ma_lop = :ml AND ct.Trang_thai_DK IN ('Da_dang_ky', 'Da_rut')
    ORDER BY dk.Ma_SV ASC
");
$stStudents->execute(['ml' => $maLop]);
$students = $stStudents->fetchAll();

$cntActive    = 0;
$cntWithdrawn = 0;
$cntGraded    = 0;
$cntPassed    = 0;
$cntFailed    = 0;
$hasAnyComp   = false;

foreach ($students as $s) {
    $isW = ($s['Trang_thai_DK'] === 'Da_rut' || $s['Trang_thai_qua_mon'] === 'Rut_HP' || $s['Diem_chu'] === 'W');
    if ($isW) {
        $cntWithdrawn++;
        continue;
    }
    $cntActive++;
    if ($s['Diem_qua_trinh'] !== null || $s['Diem_cuoi_ky'] !== null) {
        $hasAnyComp = true;
    }
    $isM = ((int)$s['La_diem_mien'] === 1 || $s['Trang_thai_qua_mon'] === 'Mien' || $s['Diem_chu'] === 'M');
    if ($isM) {
        $cntGraded++;
        $cntPassed++;
    } elseif ($s['Diem_so'] !== null) {
        $cntGraded++;
        if ($s['Trang_thai_qua_mon'] === 'Dat') {
            $cntPassed++;
        } else {
            $cntFailed++;
        }
    }
}

$defaultMode = $hasAnyComp ? 'component' : 'total';
$isNoTkb     = ((int)$lop['Khong_xep_TKB'] === 1 || empty($lopSessions));

renderLayoutHeader($pdo, 'giang_vien', 'Nhập điểm lớp ' . $maLop, 'lop_day');
?>

<style>
.grade-mode-switch {
    display: inline-flex;
    background: #eef3f9;
    border: 1px solid var(--ctu-border);
    border-radius: 8px;
    padding: 3px;
    gap: 3px;
}
.grade-mode-btn {
    border: none;
    background: transparent;
    color: var(--ctu-text-secondary);
    font-size: 0.82rem;
    font-weight: 600;
    padding: 5px 12px;
    border-radius: 6px;
    cursor: pointer;
    transition: all 0.15s ease;
}
.grade-mode-btn.active {
    background: #ffffff;
    color: var(--ctu-primary);
    box-shadow: 0 1px 2px rgba(15, 23, 42, 0.08);
}
.col-comp-hidden {
    display: none !important;
}
.grade-table-wrap .ctu-input {
    height: 30px;
    padding: 2px 6px;
}
@media print {
    .col-comp-hidden { display: none !important; }
}
</style>

<!-- Tiêu đề bản in -->
<div class="d-none d-print-block mb-3">
    <div class="d-flex justify-content-between text-center small fw-bold mb-2">
        <div>
            <div>TRƯỜNG ĐẠI HỌC CẦN THƠ</div>
            <div>TRƯỜNG CÔNG NGHỆ THÔNG TIN &amp; TRUYỀN THÔNG</div>
        </div>
        <div>
            <div>CỘNG HÒA XÃ HỘI CHỦ NGHĨA VIỆT NAM</div>
            <div class="fw-normal">Độc lập – Tự do – Hạnh phúc</div>
        </div>
    </div>
    <h2 class="text-center h5 fw-bold text-uppercase mb-1">BẢNG ĐIỂM KẾT THÚC HỌC PHẦN</h2>
    <div class="text-center small mb-2">
        <?= e($lop['Ten_HK'] . ' — Năm học ' . $lop['Ten_nam_hoc']) ?>
    </div>
</div>

<section class="ctu-section">
    <div class="ctu-section-head">
        <div>
            <h1 class="ctu-section-title">
                Bảng điểm lớp [<?= e($lop['Ma_lop']) ?>] — <?= e($lop['Ma_mon'] . ' · ' . $lop['Ten_mon']) ?>
            </h1>
            <div class="text-secondary small mt-1 num">
                Nhóm <strong><?= e($lop['Ma_nhom']) ?></strong> &middot;
                <strong><?= (int)$lop['So_tin_chi'] ?> TC</strong> &middot;
                <?= e($lop['Ten_HK'] . ' · ' . $lop['Ten_nam_hoc']) ?> &middot;
                <?php if ($isNoTkb): ?>
                    Không xếp TKB
                <?php else: ?>
                    <?php
                    $sessParts = [];
                    foreach ($lopSessions as $ss) {
                        $sessParts[] = formatThuLabel((int)$ss['Thu']) . ', ' . formatTietHoc((int)$ss['Tiet_bat_dau'], (int)$ss['So_tiet']) . ', Phòng ' . $ss['Ma_phong'];
                    }
                    echo e(implode(' | ', $sessParts));
                    ?>
                <?php endif; ?>
                &middot; Tuần học: <strong><?= e($wkRange) ?></strong>
            </div>
        </div>
        <div class="d-flex align-items-center gap-2 flex-wrap no-print">
            <a href="<?= e(appUrl('giang_vien/lop_day.php?term=' . urlencode($lop['Ma_nam_hoc'] . '|' . $lop['Ma_HK']))) ?>" class="ctu-btn ctu-btn--secondary">
                &lsaquo; Danh sách lớp
            </a>
            <a href="<?= e(appUrl('giang_vien/nhap_diem.php?ma_lop=' . urlencode($maLop) . '&export_csv=1')) ?>" class="ctu-btn ctu-btn--secondary">
                <i class="fa-solid fa-file-arrow-down" aria-hidden="true"></i> Tải mẫu CSV
            </a>
            <?php if (!$isLocked && $cntActive > 0): ?>
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-toggle="modal" data-bs-target="#modalImportCsv">
                    <i class="fa-solid fa-file-arrow-up" aria-hidden="true"></i> Nhập từ CSV
                </button>
            <?php endif; ?>
            <button type="button" class="ctu-btn ctu-btn--secondary" onclick="window.print()">
                <i class="fa-solid fa-print" aria-hidden="true"></i> In bảng điểm
            </button>
        </div>
    </div>

    <!-- Dải thống kê lớp -->
    <div class="ctu-metrics">
        <div class="ctu-metric">
            <div class="ctu-metric-label">Sĩ số lớp học phần</div>
            <div class="ctu-metric-value ctu-metric-value--blue"><?= $cntActive ?> SV</div>
            <div class="ctu-metric-note">
                Tối đa <?= (int)$lop['Si_so_toi_da'] ?> chỗ<?= $cntWithdrawn > 0 ? " · {$cntWithdrawn} SV rút HP" : '' ?>
            </div>
        </div>
        <div class="ctu-metric">
            <div class="ctu-metric-label">Tiến độ nhập điểm</div>
            <div class="ctu-metric-value"><?= $cntGraded ?> / <?= $cntActive ?> SV</div>
            <div class="ctu-metric-note">Còn <?= max(0, $cntActive - $cntGraded) ?> sinh viên chưa có điểm</div>
        </div>
        <div class="ctu-metric">
            <div class="ctu-metric-label">Kết quả Đạt / Không đạt</div>
            <div class="ctu-metric-value">
                <span class="text-success"><?= $cntPassed ?></span> / <span class="text-danger"><?= $cntFailed ?></span>
            </div>
            <div class="ctu-metric-note">
                <?php if ($cntGraded > 0): ?>
                    Tỷ lệ đạt: <strong><?= number_format(($cntPassed / $cntGraded) * 100, 1) ?>%</strong>
                <?php else: ?>
                    Chưa có sinh viên được chấm điểm
                <?php endif; ?>
            </div>
        </div>
        <div class="ctu-metric">
            <div class="ctu-metric-label">Trạng thái bảng điểm</div>
            <div class="ctu-metric-value" style="font-size:1.05rem;">
                <?php if ($isChotDiem): ?>
                    <span class="ctu-tag ctu-tag--neutral">Đã chốt điểm</span>
                <?php elseif ($nhapPeriod['is_open']): ?>
                    <span class="ctu-tag ctu-tag--success">Đang mở nhập điểm</span>
                <?php else: ?>
                    <span class="ctu-tag ctu-tag--warning">Ngoài đợt nhập điểm</span>
                <?php endif; ?>
            </div>
            <div class="ctu-metric-note">
                <?php if ($isChotDiem && !empty($lop['Ngay_chot_diem'])): ?>
                    Chốt lúc <?= e(date('H:i d/m/Y', strtotime((string)$lop['Ngay_chot_diem']))) ?>
                <?php else: ?>
                    GV: <?= e(trim(($lop['Hoc_ham_hoc_vi'] ?? '') . ' ' . $lop['Ten_GV'])) ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($isChotDiem): ?>
        <div class="ctu-alert ctu-alert--info no-print">
            <span><strong>Chế độ chỉ xem:</strong> Bảng điểm lớp học phần này đã được chốt chính thức và khóa chỉnh sửa. Nếu phát sinh đơn đính chính điểm, liên hệ Phòng Đào tạo để mở khóa.</span>
        </div>
    <?php elseif (!$nhapPeriod['is_open']): ?>
        <div class="ctu-alert ctu-alert--warning no-print">
            <span><strong>Chế độ chỉ xem:</strong> <?= e($nhapPeriod['message']) ?></span>
        </div>
    <?php else: ?>
        <div class="ctu-alert ctu-alert--info no-print">
            <span>
                <strong>Hướng dẫn nhập điểm:</strong> Nhập điểm hệ 10 từ <code>0.0</code> đến <code>10.0</code>, làm tròn 1 chữ số thập phân. Hệ thống tự quy đổi sang điểm chữ và hệ 4 theo quy chế Đại học Cần Thơ: <code>A ≥ 9.0</code>, <code>B+ ≥ 8.0</code>, <code>B ≥ 7.0</code>, <code>C+ ≥ 6.5</code>, <code>C ≥ 5.5</code>, <code>D+ ≥ 5.0</code>, <code>D ≥ 4.0</code>, <code>F &lt; 4.0</code>.
            </span>
        </div>
    <?php endif; ?>

    <form method="POST" action="nhap_diem.php?ma_lop=<?= urlencode($maLop) ?>" id="gradeForm">
        <input type="hidden" name="ma_lop" value="<?= e($maLop) ?>">
        <input type="hidden" name="action" id="gradeActionInput" value="save_draft">
        <input type="hidden" name="grade_mode" id="gradeModeInput" value="<?= e($defaultMode) ?>">

        <?php if (!$isLocked && $cntActive > 0): ?>
            <div class="ctu-filter-bar no-print">
                <div class="d-flex align-items-center gap-3 flex-wrap">
                    <div class="grade-mode-switch" role="group" aria-label="Chế độ nhập điểm">
                        <button type="button"
                                class="grade-mode-btn <?= $defaultMode === 'total' ? 'active' : '' ?>"
                                id="btnModeTotal"
                                onclick="setGradeMode('total')">
                            Nhập điểm tổng kết hệ 10
                        </button>
                        <button type="button"
                                class="grade-mode-btn <?= $defaultMode === 'component' ? 'active' : '' ?>"
                                id="btnModeComp"
                                onclick="setGradeMode('component')">
                            Nhập theo Quá trình &amp; Cuối kỳ
                        </button>
                    </div>

                    <div id="weightSelectorWrap" class="d-flex align-items-center gap-2 <?= $defaultMode === 'component' ? '' : 'd-none' ?>">
                        <label for="selTyLeQT" class="small fw-semibold text-secondary mb-0">Tỷ lệ đề cương:</label>
                        <select id="selTyLeQT" name="ty_le_qt" class="ctu-select num" style="height:32px;min-width:130px;" onchange="recalcAllComponents()">
                            <option value="30" <?= $tyLeQT === 30 ? 'selected' : '' ?>>30% QT / 70% CK</option>
                            <option value="40" <?= $tyLeQT === 40 ? 'selected' : '' ?>>40% QT / 60% CK</option>
                            <option value="50" <?= $tyLeQT === 50 ? 'selected' : '' ?>>50% QT / 50% CK</option>
                        </select>
                    </div>
                </div>
                <div class="small text-secondary num">
                    Đề cương hiện chọn: <strong id="weightSummaryLbl"><?= $tyLeQT ?>% QT / <?= 100 - $tyLeQT ?>% CK</strong>
                </div>
            </div>
        <?php else: ?>
            <input type="hidden" name="ty_le_qt" value="<?= $tyLeQT ?>">
        <?php endif; ?>

        <div class="ctu-table-wrap grade-table-wrap mb-3">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th class="text-center" style="width: 46px;">STT</th>
                        <th style="width: 105px;">MSSV</th>
                        <th>Họ và tên sinh viên</th>
                        <th class="text-center" style="width: 102px;">Lớp CN</th>
                        <th class="text-center js-comp-col <?= $defaultMode === 'component' ? '' : 'col-comp-hidden' ?>" style="width: 108px;">
                            Quá trình (<span class="js-wt-qt"><?= $tyLeQT ?></span>%)
                        </th>
                        <th class="text-center js-comp-col <?= $defaultMode === 'component' ? '' : 'col-comp-hidden' ?>" style="width: 108px;">
                            Cuối kỳ (<span class="js-wt-ck"><?= 100 - $tyLeQT ?></span>%)
                        </th>
                        <th class="text-center" style="width: 132px;">Điểm hệ 10</th>
                        <th class="text-center" style="width: 78px;">Điểm chữ</th>
                        <th class="text-center" style="width: 82px;">Hệ 4</th>
                        <th class="text-center" style="width: 118px;">Kết quả</th>
                        <?php if (!$isLocked): ?>
                            <th class="text-center no-print" style="width: 92px;">Thao tác</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($students)): ?>
                        <tr>
                            <td colspan="<?= $isLocked ? 10 : 11 ?>" class="text-center py-4 text-secondary">Lớp học phần chưa có sinh viên đăng ký.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($students as $i => $s):
                            $isW    = ($s['Trang_thai_DK'] === 'Da_rut' || $s['Trang_thai_qua_mon'] === 'Rut_HP' || $s['Diem_chu'] === 'W');
                            $isM    = (!$isW && ((int)$s['La_diem_mien'] === 1 || $s['Trang_thai_qua_mon'] === 'Mien' || $s['Diem_chu'] === 'M'));
                            $qtStr  = (!$isW && !$isM && $s['Diem_qua_trinh'] !== null) ? number_format((float)$s['Diem_qua_trinh'], 1, '.', '') : '';
                            $ckStr  = (!$isW && !$isM && $s['Diem_cuoi_ky'] !== null) ? number_format((float)$s['Diem_cuoi_ky'], 1, '.', '') : '';
                            $valStr = (!$isW && !$isM && $s['Diem_so'] !== null) ? number_format((float)$s['Diem_so'], 1, '.', '') : '';
                            $dcStr  = $isW ? 'W' : ($isM ? 'M' : (string)($s['Diem_chu'] ?? '—'));
                            $d4Str  = ($isW || $isM) ? '—' : ($s['Diem_he_4'] !== null ? number_format((float)$s['Diem_he_4'], 2) : '—');

                            if ($isW) {
                                $resTag = ['W — Đã rút', 'ctu-tag--warning'];
                            } elseif ($isM) {
                                $resTag = ['M — Miễn HP', 'ctu-tag--info'];
                            } elseif ($s['Trang_thai_qua_mon'] === 'Dat') {
                                $resTag = ['Đạt', 'ctu-tag--success'];
                            } elseif ($s['Trang_thai_qua_mon'] === 'Khong_dat') {
                                $resTag = ['Không đạt', 'ctu-tag--danger'];
                            } else {
                                $resTag = ['Chưa nhập', 'ctu-tag--neutral'];
                            }
                            $rowLocked = ($isLocked || $isW || $isM);
                        ?>
                            <tr data-row="<?= e($s['Ma_phieu']) ?>" class="<?= $isW ? 'row-muted' : '' ?>">
                                <td class="text-center num text-secondary"><?= $i + 1 ?></td>
                                <td class="code"><?= e($s['Ma_SV']) ?></td>
                                <td class="fw-semibold"><?= e($s['Ho_ten']) ?></td>
                                <td class="text-center num"><?= e($s['Ma_lop_CN']) ?></td>

                                <!-- Quá trình -->
                                <td class="text-center num js-comp-col <?= $defaultMode === 'component' ? '' : 'col-comp-hidden' ?>">
                                    <?php if ($isW || $isM): ?>
                                        <span class="text-secondary">&mdash;</span>
                                    <?php elseif ($isLocked): ?>
                                        <span><?= $qtStr !== '' ? e($qtStr) : '&mdash;' ?></span>
                                    <?php else: ?>
                                        <input type="number" step="0.1" min="0" max="10"
                                               name="qt_scores[<?= e($s['Ma_phieu']) ?>]"
                                               value="<?= e($qtStr) ?>"
                                               class="ctu-input num text-center js-qt-input no-print"
                                               style="width: 78px;"
                                               placeholder="0.0–10"
                                               oninput="onComponentChange(this)">
                                        <span class="d-none d-print-inline"><?= e($qtStr) ?></span>
                                    <?php endif; ?>
                                </td>

                                <!-- Cuối kỳ -->
                                <td class="text-center num js-comp-col <?= $defaultMode === 'component' ? '' : 'col-comp-hidden' ?>">
                                    <?php if ($isW || $isM): ?>
                                        <span class="text-secondary">&mdash;</span>
                                    <?php elseif ($isLocked): ?>
                                        <span><?= $ckStr !== '' ? e($ckStr) : '&mdash;' ?></span>
                                    <?php else: ?>
                                        <input type="number" step="0.1" min="0" max="10"
                                               name="ck_scores[<?= e($s['Ma_phieu']) ?>]"
                                               value="<?= e($ckStr) ?>"
                                               class="ctu-input num text-center js-ck-input no-print"
                                               style="width: 78px;"
                                               placeholder="0.0–10"
                                               oninput="onComponentChange(this)">
                                        <span class="d-none d-print-inline"><?= e($ckStr) ?></span>
                                    <?php endif; ?>
                                </td>

                                <!-- Điểm tổng kết hệ 10 -->
                                <td class="text-center num">
                                    <?php if ($isW): ?>
                                        <span class="ctu-tag ctu-tag--warning">W — Đã rút</span>
                                    <?php elseif ($isM): ?>
                                        <span class="ctu-tag ctu-tag--info">M — Miễn HP</span>
                                    <?php elseif ($isLocked): ?>
                                        <span class="fw-semibold"><?= $valStr !== '' ? e($valStr) : '&mdash;' ?></span>
                                    <?php else: ?>
                                        <input type="number"
                                               step="0.1"
                                               min="0"
                                               max="10"
                                               name="scores[<?= e($s['Ma_phieu']) ?>]"
                                               value="<?= e($valStr) ?>"
                                               class="ctu-input num text-center grade-input no-print"
                                               style="width: 86px;"
                                               placeholder="0.0–10.0"
                                               <?= $defaultMode === 'component' ? 'readonly style="width:86px;background:#f4f7fb;font-weight:600;"' : '' ?>
                                               oninput="updateLiveGrade(this)">
                                        <span class="d-none d-print-inline fw-semibold"><?= e($valStr) ?></span>
                                    <?php endif; ?>
                                </td>

                                <td class="text-center num fw-bold js-diem-chu <?= (!$isW && !$isM && $s['Diem_chu'] === 'F') ? 'text-danger' : ($isM ? 'text-primary' : ($isW ? 'text-warning-emphasis' : '')) ?>">
                                    <?= e($dcStr) ?>
                                </td>
                                <td class="text-center num js-diem-4"><?= e($d4Str) ?></td>
                                <td class="text-center js-ket-qua">
                                    <span class="ctu-tag <?= e($resTag[1]) ?>"><?= e($resTag[0]) ?></span>
                                </td>

                                <?php if (!$isLocked): ?>
                                    <td class="text-center no-print">
                                        <?php if ($rowLocked): ?>
                                            <span class="text-secondary small">&mdash;</span>
                                        <?php else: ?>
                                            <button type="button"
                                                    class="ctu-btn ctu-btn--danger-outline ctu-btn--sm"
                                                    title="Gán 0.0 / F do vắng thi kết thúc học phần"
                                                    onclick="markAbsentExam(this)">
                                                Vắng thi
                                            </button>
                                        <?php endif; ?>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if (!$isLocked && $cntActive > 0): ?>
            <div class="ctu-filter-bar no-print">
                <div class="small text-secondary">
                    <strong>Lưu bảng điểm</strong> cho phép tiếp tục chỉnh sửa trong thời gian đợt nhập điểm; <strong>Chốt bảng điểm chính thức</strong> yêu cầu đủ 100% sinh viên và khóa toàn bộ bảng điểm.
                </div>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <button type="button" class="ctu-btn ctu-btn--primary" onclick="submitGradeForm('save_draft')">
                        <i class="fa-regular fa-floppy-disk" aria-hidden="true"></i> Lưu bảng điểm
                    </button>
                    <button type="button" class="ctu-btn ctu-btn--success" onclick="confirmFinalizeGrades()">
                        <i class="fa-solid fa-lock" aria-hidden="true"></i> Chốt bảng điểm chính thức
                    </button>
                </div>
            </div>
        <?php endif; ?>
    </form>

    <!-- Phần ký tên khi in -->
    <div class="d-none d-print-flex justify-content-end mt-4">
        <div class="text-center" style="width:260px;">
            <div class="fst-italic small">Cần Thơ, ngày <?= date('d') ?> tháng <?= date('m') ?> năm <?= date('Y') ?></div>
            <div class="fw-bold small mt-1">GIẢNG VIÊN GIẢNG DẠY</div>
            <div style="height:56px;"></div>
            <div class="fw-bold small"><?= e(trim(($lop['Hoc_ham_hoc_vi'] ?? '') . ' ' . $lop['Ten_GV'])) ?></div>
        </div>
    </div>
</section>

<?php if (!$isLocked && $cntActive > 0): ?>
<!-- MODAL NHẬP ĐIỂM TỪ CSV -->
<div class="modal fade ctu-modal" id="modalImportCsv" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="nhap_diem.php?ma_lop=<?= urlencode($maLop) ?>" enctype="multipart/form-data" class="modal-content">
            <input type="hidden" name="ma_lop" value="<?= e($maLop) ?>">
            <input type="hidden" name="action" value="import_csv">
            <div class="modal-header">
                <h5 class="modal-title">Nhập bảng điểm nhanh từ tệp CSV</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <p class="small text-secondary mb-3">
                    Tải tệp mẫu bằng nút <strong>Tải mẫu CSV</strong>, điền điểm cột <code>Diem_tong_ket</code> hoặc cặp <code>Diem_qua_trinh</code> + <code>Diem_cuoi_ky</code>, sau đó chọn tệp để hệ thống khớp tự động theo <code>MSSV</code>. Các dòng sinh viên đã rút hoặc miễn học phần sẽ được tự động bỏ qua.
                </p>
                <div class="mb-3">
                    <label for="csvTyLe" class="form-label small fw-semibold">Tỷ lệ tính nếu chỉ điền Quá trình &amp; Cuối kỳ</label>
                    <select id="csvTyLe" name="ty_le_qt" class="ctu-select w-100 num">
                        <option value="30" <?= $tyLeQT === 30 ? 'selected' : '' ?>>30% Quá trình / 70% Cuối kỳ</option>
                        <option value="40" <?= $tyLeQT === 40 ? 'selected' : '' ?>>40% Quá trình / 60% Cuối kỳ</option>
                        <option value="50" <?= $tyLeQT === 50 ? 'selected' : '' ?>>50% Quá trình / 50% Cuối kỳ</option>
                    </select>
                </div>
                <div class="mb-2">
                    <label for="csvFileInp" class="form-label small fw-semibold">Chọn tệp CSV</label>
                    <input id="csvFileInp" type="file" name="csv_file" accept=".csv,text/csv" class="form-control" required>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
                <button type="submit" class="ctu-btn ctu-btn--primary">Nạp điểm từ CSV</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
let currentGradeMode = <?= json_encode($defaultMode) ?>;

function convertScoreCTUJS(val) {
    const d = Math.round(val * 100) / 100;
    if (d >= 9.0) return { chu: 'A',  he4: '4.00', dat: true };
    if (d >= 8.0) return { chu: 'B+', he4: '3.50', dat: true };
    if (d >= 7.0) return { chu: 'B',  he4: '3.00', dat: true };
    if (d >= 6.5) return { chu: 'C+', he4: '2.50', dat: true };
    if (d >= 5.5) return { chu: 'C',  he4: '2.00', dat: true };
    if (d >= 5.0) return { chu: 'D+', he4: '1.50', dat: true };
    if (d >= 4.0) return { chu: 'D',  he4: '1.00', dat: true };
    return { chu: 'F', he4: '0.00', dat: false };
}

function setGradeMode(mode) {
    currentGradeMode = (mode === 'component') ? 'component' : 'total';
    const modeInp = document.getElementById('gradeModeInput');
    if (modeInp) modeInp.value = currentGradeMode;

    const btnTotal = document.getElementById('btnModeTotal');
    const btnComp  = document.getElementById('btnModeComp');
    const wtWrap   = document.getElementById('weightSelectorWrap');
    if (btnTotal) btnTotal.classList.toggle('active', currentGradeMode === 'total');
    if (btnComp)  btnComp.classList.toggle('active', currentGradeMode === 'component');
    if (wtWrap)   wtWrap.classList.toggle('d-none', currentGradeMode !== 'component');

    document.querySelectorAll('.js-comp-col').forEach(el => {
        el.classList.toggle('col-comp-hidden', currentGradeMode !== 'component');
    });

    document.querySelectorAll('#gradeForm .grade-input').forEach(inp => {
        if (currentGradeMode === 'component') {
            inp.readOnly = true;
            inp.style.background = '#f4f7fb';
            inp.style.fontWeight = '600';
        } else {
            inp.readOnly = false;
            inp.style.background = '';
            inp.style.fontWeight = '';
        }
    });

    if (currentGradeMode === 'component') {
        recalcAllComponents();
    }
}

function getWeightQT() {
    const sel = document.getElementById('selTyLeQT');
    return sel ? parseInt(sel.value, 10) || 40 : <?= $tyLeQT ?>;
}

function recalcAllComponents() {
    const w = getWeightQT();
    document.querySelectorAll('.js-wt-qt').forEach(el => el.textContent = w);
    document.querySelectorAll('.js-wt-ck').forEach(el => el.textContent = 100 - w);
    const lbl = document.getElementById('weightSummaryLbl');
    if (lbl) lbl.textContent = w + '% QT / ' + (100 - w) + '% CK';

    document.querySelectorAll('#gradeForm tbody tr[data-row]').forEach(tr => {
        const qtInp = tr.querySelector('.js-qt-input');
        if (qtInp) recalcRowComponent(tr);
    });
}

function onComponentChange(input) {
    const tr = input.closest('tr');
    if (tr) recalcRowComponent(tr);
}

function recalcRowComponent(tr) {
    const qtInp = tr.querySelector('.js-qt-input');
    const ckInp = tr.querySelector('.js-ck-input');
    const tkInp = tr.querySelector('.grade-input');
    if (!qtInp || !ckInp || !tkInp) return;

    const rqt = (qtInp.value || '').trim();
    const rck = (ckInp.value || '').trim();
    if (rqt === '' && rck === '') {
        return;
    }
    if (rqt === '' || rck === '') {
        return;
    }
    const qt = parseFloat(rqt);
    const ck = parseFloat(rck);
    if (isNaN(qt) || isNaN(ck) || qt < 0 || qt > 10 || ck < 0 || ck > 10) {
        updateLiveGradeError(tr);
        return;
    }
    const w = getWeightQT();
    const total = Math.round(((qt * w + ck * (100 - w)) / 100) * 10) / 10;
    tkInp.value = total.toFixed(1);
    updateLiveGrade(tkInp);
}

function updateLiveGradeError(tr) {
    const tdChu = tr.querySelector('.js-diem-chu');
    const td4   = tr.querySelector('.js-diem-4');
    const tdKQ  = tr.querySelector('.js-ket-qua');
    tdChu.textContent = 'Lỗi';
    tdChu.classList.add('text-danger');
    td4.textContent = '—';
    tdKQ.innerHTML = '<span class="ctu-tag ctu-tag--danger">Ngoài 0–10</span>';
}

function updateLiveGrade(input) {
    const tr = input.closest('tr');
    const tdChu = tr.querySelector('.js-diem-chu');
    const td4   = tr.querySelector('.js-diem-4');
    const tdKQ  = tr.querySelector('.js-ket-qua');
    const raw   = (input.value || '').trim();

    if (raw === '') {
        tdChu.textContent = '—';
        tdChu.classList.remove('text-danger');
        td4.textContent = '—';
        tdKQ.innerHTML = '<span class="ctu-tag ctu-tag--neutral">Chưa nhập</span>';
        return;
    }

    const num = parseFloat(raw);
    if (isNaN(num) || num < 0 || num > 10) {
        updateLiveGradeError(tr);
        return;
    }

    const res = convertScoreCTUJS(num);
    tdChu.textContent = res.chu;
    tdChu.classList.toggle('text-danger', !res.dat);
    td4.textContent = res.he4;
    tdKQ.innerHTML = res.dat
        ? '<span class="ctu-tag ctu-tag--success">Đạt</span>'
        : '<span class="ctu-tag ctu-tag--danger">Không đạt</span>';
}

function markAbsentExam(btn) {
    const tr = btn.closest('tr');
    if (!tr) return;
    const qtInp = tr.querySelector('.js-qt-input');
    const ckInp = tr.querySelector('.js-ck-input');
    const tkInp = tr.querySelector('.grade-input');
    if (qtInp) qtInp.value = '0.0';
    if (ckInp) ckInp.value = '0.0';
    if (tkInp) {
        tkInp.value = '0.0';
        updateLiveGrade(tkInp);
    }
}

function submitGradeForm(action) {
    document.getElementById('gradeActionInput').value = action;
    document.getElementById('gradeForm').submit();
}

function confirmFinalizeGrades() {
    const inputs = document.querySelectorAll('#gradeForm .grade-input');
    let missing = 0;
    inputs.forEach(inp => {
        if ((inp.value || '').trim() === '') missing++;
    });
    if (missing > 0) {
        alert('Vẫn còn ' + missing + ' sinh viên chưa có điểm tổng kết. Vui lòng nhập đủ 100% sinh viên trước khi chốt bảng điểm chính thức.');
        return;
    }
    if (confirm('Xác nhận CHỐT BẢNG ĐIỂM CHÍNH THỨC cho lớp [<?= e($maLop) ?>]? Sau khi chốt, bảng điểm sẽ bị khóa chỉnh sửa.')) {
        submitGradeForm('finalize_grades');
    }
}
</script>

<?php renderLayoutFooter(); ?>
