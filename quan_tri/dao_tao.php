<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';

$user = requireRole(['QUAN_TRI_DAO_TAO']);

$activeTab = (string)($_GET['tab'] ?? 'hoc_phan');
if (!in_array($activeTab, ['hoc_phan', 'ctdt', 'phong_hoc'], true)) {
    $activeTab = 'hoc_phan';
}

$selNganh     = (string)($_GET['nganh'] ?? '7480104');
$selDV        = (string)($_GET['ma_dv'] ?? 'ALL');
$selKhoi      = (string)($_GET['khoi'] ?? 'ALL');
$selMonStatus = (string)($_GET['tt_mon'] ?? 'ALL');
$keyword      = trim((string)($_GET['q'] ?? ''));

// Bộ lọc riêng cho tab Phòng học
$selKhuFilter  = (string)($_GET['khu'] ?? 'ALL');
$selLoaiFilter = (string)($_GET['loai_phong'] ?? 'ALL');
$phongKeyword  = trim((string)($_GET['pq'] ?? ''));

$buildingCatalog = getCtuBuildingCatalog();
$roomTypeLabels  = getCtuRoomTypeLabels();
$validRoomTypes  = array_keys($roomTypeLabels);

/**
 * Đếm số lượng tham chiếu của một học phần trên các bảng liên kết để xét quyền Xóa cứng vs Ngưng mở.
 */
function countCourseReferences(PDO $pdo, string $maMon): int
{
    $queries = [
        "SELECT COUNT(*) FROM LOP_HOC_PHAN WHERE Ma_mon = :m",
        "SELECT COUNT(*) FROM CHI_TIET_KHHT WHERE Ma_mon = :m",
        "SELECT COUNT(*) FROM KHHT_MAU WHERE Ma_mon = :m",
        "SELECT COUNT(*) FROM CHI_TIET_CTDT WHERE Ma_mon = :m",
        "SELECT COUNT(*) FROM YEU_CAU_TIEN_QUYET WHERE Ma_mon = :m1 OR Ma_mon_tien_quyet = :m2",
    ];
    $total = 0;
    foreach ($queries as $idx => $sql) {
        $st = $pdo->prepare($sql);
        if ($idx === 4) {
            $st->execute(['m1' => $maMon, 'm2' => $maMon]);
        } else {
            $st->execute(['m' => $maMon]);
        }
        $total += (int)$st->fetchColumn();
        if ($total > 0) {
            return $total;
        }
    }
    return $total;
}

// ============================================================================
// XỬ LÝ POST ACTIONS (TÁCH CỨNG THÊM MỚI VS SỬA, XÓA AN TOÀN / NGƯNG GIẢNG DẠY)
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create_mon_hoc' || $action === 'update_mon_hoc') {
        $isCreate = ($action === 'create_mon_hoc');
        $maMon    = strtoupper(trim((string)($_POST['ma_mon'] ?? '')));
        $tenMon   = trim(preg_replace('/\s+/u', ' ', (string)($_POST['ten_mon'] ?? '')) ?? '');
        $soTC     = (int)($_POST['so_tin_chi'] ?? 0);
        $lt       = max(0, (int)($_POST['so_tiet_lt'] ?? 0));
        $th       = max(0, (int)($_POST['so_tiet_th'] ?? 0));
        $khoi     = ((string)($_POST['khoi_kien_thuc'] ?? 'CHUYEN_NGANH') === 'DAI_CUONG') ? 'DAI_CUONG' : 'CHUYEN_NGANH';
        $laDK     = isset($_POST['la_dieu_kien']) ? 1 : 0;
        $khongGPA = isset($_POST['khong_tinh_gpa']) ? 1 : 0;
        $khongTKB = isset($_POST['khong_xep_tkb']) ? 1 : 0;
        $maDV     = trim((string)($_POST['ma_dv_quan_ly'] ?? ''));
        $maDVVal  = ($maDV === '') ? null : $maDV;

        $errMsg = null;

        if ($isCreate && !isValidCtuCourseCode($maMon)) {
            $errMsg = 'Mã học phần không đúng quy chuẩn ĐHCT (gồm 2 chữ cái in hoa + 3 chữ số + tùy chọn 1–2 chữ cái cuối, VD: CT101, CT263E, CT080ET, ML014, QP010E, TN001, TC003).';
        } elseif (!$isCreate && $maMon === '') {
            $errMsg = 'Thiếu mã học phần cần cập nhật.';
        } elseif (!isValidCtuCourseName($tenMon)) {
            $errMsg = 'Tên học phần phải có tối thiểu 5 ký tự tiếng Việt/Anh có nghĩa (không chấp nhận tên quá ngắn, ký tự lặp hoặc chỉ gồm chữ số).';
        } elseif ($soTC < 1 || $soTC > 15) {
            $errMsg = 'Số tín chỉ phải là số nguyên từ 1 đến 15.';
        } elseif (($lt + $th) <= 0) {
            $errMsg = 'Tổng số tiết Lý thuyết và Thực hành phải lớn hơn 0.';
        } else {
            $stCheck = $pdo->prepare("SELECT Ma_mon FROM MON_HOC WHERE Ma_mon = :mm LIMIT 1");
            $stCheck->execute(['mm' => $maMon]);
            $exists = (bool)$stCheck->fetchColumn();

            if ($isCreate && $exists) {
                $errMsg = "Mã học phần [{$maMon}] đã tồn tại trong hệ thống, vui lòng dùng nút Sửa nếu muốn cập nhật.";
            } elseif (!$isCreate && !$exists) {
                $errMsg = "Không tìm thấy học phần [{$maMon}] để cập nhật.";
            }
        }

        if ($errMsg !== null) {
            setFlash('danger', $errMsg);
        } else {
            try {
                if ($isCreate) {
                    $st = $pdo->prepare("
                        INSERT INTO MON_HOC
                            (Ma_mon, Ten_mon, So_tin_chi, So_tiet_LT, So_tiet_TH, Khoi_kien_thuc, La_dieu_kien, Khong_tinh_GPA, Khong_xep_TKB, Ma_DV_quan_ly, Trang_thai_mon)
                        VALUES
                            (:mm, :ten, :tc, :lt, :th, :khoi, :dk, :gpa, :tkb, :dv, 'Dang_giang_day')
                    ");
                    $st->execute([
                        'mm' => $maMon, 'ten' => $tenMon, 'tc' => $soTC, 'lt' => $lt, 'th' => $th,
                        'khoi' => $khoi, 'dk' => $laDK, 'gpa' => $khongGPA, 'tkb' => $khongTKB, 'dv' => $maDVVal,
                    ]);
                    setFlash('success', "Đã thêm mới học phần [{$maMon} – {$tenMon}].");
                } else {
                    $st = $pdo->prepare("
                        UPDATE MON_HOC
                        SET Ten_mon = :ten,
                            So_tin_chi = :tc,
                            So_tiet_LT = :lt,
                            So_tiet_TH = :th,
                            Khoi_kien_thuc = :khoi,
                            La_dieu_kien = :dk,
                            Khong_tinh_GPA = :gpa,
                            Khong_xep_TKB = :tkb,
                            Ma_DV_quan_ly = :dv
                        WHERE Ma_mon = :mm
                    ");
                    $st->execute([
                        'mm' => $maMon, 'ten' => $tenMon, 'tc' => $soTC, 'lt' => $lt, 'th' => $th,
                        'khoi' => $khoi, 'dk' => $laDK, 'gpa' => $khongGPA, 'tkb' => $khongTKB, 'dv' => $maDVVal,
                    ]);
                    setFlash('success', "Đã cập nhật thông tin học phần [{$maMon} – {$tenMon}].");
                }
            } catch (Throwable $e) {
                setFlash('danger', 'Lỗi cơ sở dữ liệu khi lưu học phần: ' . $e->getMessage());
            }
        }
        header('Location: ' . appUrl('quan_tri/dao_tao.php?tab=hoc_phan&q=' . urlencode($keyword)));
        exit;
    }

    if ($action === 'delete_mon_hoc') {
        $maMon = strtoupper(trim((string)($_POST['ma_mon'] ?? '')));
        if ($maMon !== '') {
            try {
                $refs = countCourseReferences($pdo, $maMon);
                if ($refs > 0) {
                    setFlash('danger', "Không thể xóa cứng học phần [{$maMon}] vì đã phát sinh dữ liệu CTĐT, KHHT hoặc lớp học phần. Vui lòng dùng nút Ngưng mở để bảo toàn dữ liệu lịch sử.");
                } else {
                    $stDel = $pdo->prepare("DELETE FROM MON_HOC WHERE Ma_mon = :mm");
                    $stDel->execute(['mm' => $maMon]);
                    setFlash('warning', "Đã xóa vĩnh viễn học phần [{$maMon}] chưa phát sinh dữ liệu liên kết.");
                }
            } catch (Throwable $e) {
                setFlash('danger', 'Không thể xóa học phần: ' . $e->getMessage());
            }
        }
        header('Location: ' . appUrl('quan_tri/dao_tao.php?tab=hoc_phan&q=' . urlencode($keyword)));
        exit;
    }

    if ($action === 'toggle_mon_status') {
        $maMon = strtoupper(trim((string)($_POST['ma_mon'] ?? '')));
        if ($maMon !== '') {
            $stCur = $pdo->prepare("SELECT Trang_thai_mon, Ten_mon FROM MON_HOC WHERE Ma_mon = :mm LIMIT 1");
            $stCur->execute(['mm' => $maMon]);
            $row = $stCur->fetch();
            if ($row) {
                $next = ($row['Trang_thai_mon'] === 'Ngung_giang_day') ? 'Dang_giang_day' : 'Ngung_giang_day';
                $pdo->prepare("UPDATE MON_HOC SET Trang_thai_mon = :tt WHERE Ma_mon = :mm")
                    ->execute(['tt' => $next, 'mm' => $maMon]);
                if ($next === 'Ngung_giang_day') {
                    setFlash('warning', "Đã chuyển học phần [{$maMon} – {$row['Ten_mon']}] sang trạng thái Ngưng giảng dạy (không xuất hiện khi thêm KHHT / mở lớp mới; bảng điểm cũ vẫn giữ nguyên).");
                } else {
                    setFlash('success', "Đã mở lại giảng dạy cho học phần [{$maMon} – {$row['Ten_mon']}].");
                }
            }
        }
        header('Location: ' . appUrl('quan_tri/dao_tao.php?tab=hoc_phan&q=' . urlencode($keyword)));
        exit;
    }

    if ($action === 'add_prereq') {
        $maMon = trim((string)($_POST['ma_mon'] ?? ''));
        $maTQ  = trim((string)($_POST['ma_mon_tien_quyet'] ?? ''));
        $loai  = (string)($_POST['loai_rang_buoc'] ?? 'Tien_quyet');

        if ($maMon === '' || $maTQ === '' || $maMon === $maTQ) {
            setFlash('danger', 'Học phần và học phần tiên quyết phải hợp lệ và khác nhau.');
        } else {
            try {
                $pdo->prepare("
                    INSERT INTO YEU_CAU_TIEN_QUYET (Ma_mon, Ma_mon_tien_quyet, Loai_rang_buoc)
                    VALUES (:mm, :tq, :loai)
                    ON DUPLICATE KEY UPDATE Loai_rang_buoc = VALUES(Loai_rang_buoc)
                ")->execute([
                    'mm' => $maMon,
                    'tq' => $maTQ,
                    'loai' => in_array($loai, ['Tien_quyet', 'Hoc_truoc', 'Song_hanh'], true) ? $loai : 'Tien_quyet',
                ]);
                setFlash('success', "Đã gắn ràng buộc {$maTQ} cho học phần {$maMon}.");
            } catch (Throwable $e) {
                setFlash('danger', 'Lỗi thêm tiên quyết: ' . $e->getMessage());
            }
        }
        header('Location: ' . appUrl('quan_tri/dao_tao.php?tab=hoc_phan&q=' . urlencode($keyword)));
        exit;
    }

    if ($action === 'del_prereq') {
        $maMon = trim((string)($_POST['ma_mon'] ?? ''));
        $maTQ  = trim((string)($_POST['ma_mon_tien_quyet'] ?? ''));
        if ($maMon !== '' && $maTQ !== '') {
            $pdo->prepare("DELETE FROM YEU_CAU_TIEN_QUYET WHERE Ma_mon = :mm AND Ma_mon_tien_quyet = :tq")
                ->execute(['mm' => $maMon, 'tq' => $maTQ]);
            setFlash('warning', "Đã gỡ ràng buộc {$maTQ} khỏi học phần {$maMon}.");
        }
        header('Location: ' . appUrl('quan_tri/dao_tao.php?tab=hoc_phan&q=' . urlencode($keyword)));
        exit;
    }

    if ($action === 'add_khht_mau') {
        $maNganh = trim((string)($_POST['ma_nganh'] ?? ''));
        $hkThu   = (int)($_POST['hoc_ky_thu'] ?? 1);
        $maMon   = strtoupper(trim((string)($_POST['ma_mon'] ?? '')));

        if ($maNganh !== '' && $maMon !== '' && $hkThu >= 1 && $hkThu <= 13) {
            $stChkM = $pdo->prepare("SELECT Trang_thai_mon FROM MON_HOC WHERE Ma_mon = :mm LIMIT 1");
            $stChkM->execute(['mm' => $maMon]);
            $monStatus = $stChkM->fetchColumn();
            if ($monStatus === false) {
                setFlash('danger', "Không tìm thấy học phần [{$maMon}].");
            } elseif ($monStatus === 'Ngung_giang_day') {
                setFlash('danger', "Học phần [{$maMon}] đã ngưng giảng dạy, không thể thêm vào KHHT mẫu.");
            } else {
                try {
                    $pdo->beginTransaction();
                    $pdo->prepare("
                        INSERT INTO KHHT_MAU (Ma_nganh, Hoc_ky_thu, Ma_mon)
                        VALUES (:ng, :hk, :mm)
                        ON DUPLICATE KEY UPDATE Hoc_ky_thu = VALUES(Hoc_ky_thu)
                    ")->execute(['ng' => $maNganh, 'hk' => $hkThu, 'mm' => $maMon]);
                    $pdo->prepare("
                        INSERT IGNORE INTO CHI_TIET_CTDT (Ma_nganh, Ma_mon, Bat_buoc, Nhom_tu_chon)
                        VALUES (:ng, :mm, 1, NULL)
                    ")->execute(['ng' => $maNganh, 'mm' => $maMon]);
                    $pdo->commit();

                    // Kiểm tra cảnh báo thứ tự tiên quyết trong KHHT mẫu
                    $posRows = $pdo->prepare("SELECT Ma_mon, Hoc_ky_thu FROM KHHT_MAU WHERE Ma_nganh = :ng");
                    $posRows->execute(['ng' => $maNganh]);
                    $posMap = [];
                    foreach ($posRows->fetchAll() as $pr) {
                        $posMap[$pr['Ma_mon']] = (int)$pr['Hoc_ky_thu'];
                    }
                    $conflicts = [];
                    $stOut = $pdo->prepare("SELECT pq.Ma_mon_tien_quyet, m.Ten_mon, pq.Loai_rang_buoc FROM YEU_CAU_TIEN_QUYET pq JOIN MON_HOC m ON pq.Ma_mon_tien_quyet = m.Ma_mon WHERE pq.Ma_mon = :mm");
                    $stOut->execute(['mm' => $maMon]);
                    foreach ($stOut->fetchAll() as $pq) {
                        $tq = $pq['Ma_mon_tien_quyet'];
                        if (!isset($posMap[$tq])) continue;
                        $bad = ($pq['Loai_rang_buoc'] === 'Song_hanh') ? ($hkThu < $posMap[$tq]) : ($hkThu <= $posMap[$tq]);
                        if ($bad) {
                            $conflicts[] = "xếp trước/cùng môn ràng buộc [{$tq} – {$pq['Ten_mon']}] đang ở " . formatHocKyThuLabel($posMap[$tq], true);
                        }
                    }
                    $stIn = $pdo->prepare("SELECT pq.Ma_mon, m.Ten_mon, pq.Loai_rang_buoc FROM YEU_CAU_TIEN_QUYET pq JOIN MON_HOC m ON pq.Ma_mon = m.Ma_mon WHERE pq.Ma_mon_tien_quyet = :mm");
                    $stIn->execute(['mm' => $maMon]);
                    foreach ($stIn->fetchAll() as $pq) {
                        $dep = $pq['Ma_mon'];
                        if (!isset($posMap[$dep])) continue;
                        $bad = ($pq['Loai_rang_buoc'] === 'Song_hanh') ? ($posMap[$dep] < $hkThu) : ($posMap[$dep] <= $hkThu);
                        if ($bad) {
                            $conflicts[] = "môn sau [{$dep} – {$pq['Ten_mon']}] đang xếp ở " . formatHocKyThuLabel($posMap[$dep], true);
                        }
                    }

                    $hkLabel = formatHocKyThuLabel($hkThu);
                    if (!empty($conflicts)) {
                        setFlash('warning', "Đã thêm học phần [{$maMon}] vào {$hkLabel}, nhưng cần lưu ý lộ trình tiên quyết: " . implode('; ', $conflicts) . '.');
                    } else {
                        setFlash('success', "Đã đưa học phần [{$maMon}] vào {$hkLabel} của KHHT mẫu ngành {$maNganh}.");
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    setFlash('danger', 'Lỗi cập nhật KHHT mẫu: ' . $e->getMessage());
                }
            }
        }
        header('Location: ' . appUrl('quan_tri/dao_tao.php?tab=ctdt&nganh=' . urlencode($maNganh)));
        exit;
    }

    if ($action === 'move_khht_mau') {
        $maNganh = trim((string)($_POST['ma_nganh'] ?? ''));
        $maMon   = strtoupper(trim((string)($_POST['ma_mon'] ?? '')));
        $hkMoi   = (int)($_POST['hoc_ky_moi'] ?? 1);
        if ($maNganh !== '' && $maMon !== '' && $hkMoi >= 1 && $hkMoi <= 13) {
            $pdo->prepare("UPDATE KHHT_MAU SET Hoc_ky_thu = :hk WHERE Ma_nganh = :ng AND Ma_mon = :mm")
                ->execute(['hk' => $hkMoi, 'ng' => $maNganh, 'mm' => $maMon]);

            $posRows = $pdo->prepare("SELECT Ma_mon, Hoc_ky_thu FROM KHHT_MAU WHERE Ma_nganh = :ng");
            $posRows->execute(['ng' => $maNganh]);
            $posMap = [];
            foreach ($posRows->fetchAll() as $pr) {
                $posMap[$pr['Ma_mon']] = (int)$pr['Hoc_ky_thu'];
            }
            $conflicts = [];
            $stOut = $pdo->prepare("SELECT pq.Ma_mon_tien_quyet, m.Ten_mon, pq.Loai_rang_buoc FROM YEU_CAU_TIEN_QUYET pq JOIN MON_HOC m ON pq.Ma_mon_tien_quyet = m.Ma_mon WHERE pq.Ma_mon = :mm");
            $stOut->execute(['mm' => $maMon]);
            foreach ($stOut->fetchAll() as $pq) {
                $tq = $pq['Ma_mon_tien_quyet'];
                if (!isset($posMap[$tq])) continue;
                $bad = ($pq['Loai_rang_buoc'] === 'Song_hanh') ? ($hkMoi < $posMap[$tq]) : ($hkMoi <= $posMap[$tq]);
                if ($bad) {
                    $conflicts[] = "xếp trước/cùng môn ràng buộc [{$tq} – {$pq['Ten_mon']}] đang ở " . formatHocKyThuLabel($posMap[$tq], true);
                }
            }
            $stIn = $pdo->prepare("SELECT pq.Ma_mon, m.Ten_mon, pq.Loai_rang_buoc FROM YEU_CAU_TIEN_QUYET pq JOIN MON_HOC m ON pq.Ma_mon = m.Ma_mon WHERE pq.Ma_mon_tien_quyet = :mm");
            $stIn->execute(['mm' => $maMon]);
            foreach ($stIn->fetchAll() as $pq) {
                $dep = $pq['Ma_mon'];
                if (!isset($posMap[$dep])) continue;
                $bad = ($pq['Loai_rang_buoc'] === 'Song_hanh') ? ($posMap[$dep] < $hkMoi) : ($posMap[$dep] <= $hkMoi);
                if ($bad) {
                    $conflicts[] = "môn sau [{$dep} – {$pq['Ten_mon']}] đang xếp ở " . formatHocKyThuLabel($posMap[$dep], true);
                }
            }

            $hkLabel = formatHocKyThuLabel($hkMoi);
            if (!empty($conflicts)) {
                setFlash('warning', "Đã chuyển học phần [{$maMon}] sang {$hkLabel}, nhưng phát hiện ngược lộ trình tiên quyết: " . implode('; ', $conflicts) . '.');
            } else {
                setFlash('success', "Đã chuyển học phần [{$maMon}] sang {$hkLabel}.");
            }
        }
        header('Location: ' . appUrl('quan_tri/dao_tao.php?tab=ctdt&nganh=' . urlencode($maNganh)));
        exit;
    }

    if ($action === 'del_khht_mau') {
        $maNganh = trim((string)($_POST['ma_nganh'] ?? ''));
        $maMon   = trim((string)($_POST['ma_mon'] ?? ''));
        if ($maNganh !== '' && $maMon !== '') {
            $pdo->prepare("DELETE FROM KHHT_MAU WHERE Ma_nganh = :ng AND Ma_mon = :mm")
                ->execute(['ng' => $maNganh, 'mm' => $maMon]);
            setFlash('warning', "Đã xóa học phần {$maMon} khỏi KHHT mẫu ngành {$maNganh}.");
        }
        header('Location: ' . appUrl('quan_tri/dao_tao.php?tab=ctdt&nganh=' . urlencode($maNganh)));
        exit;
    }

    if ($action === 'create_phong' || $action === 'update_phong') {
        $isCreate     = ($action === 'create_phong');
        $maPhong      = strtoupper(trim((string)($_POST['ma_phong'] ?? '')));
        $buildingCode = trim((string)($_POST['khu_nha_code'] ?? ''));
        $tenPhong     = trim(preg_replace('/\s+/u', ' ', (string)($_POST['ten_phong'] ?? '')) ?? '');
        $sucChua      = max(10, min(500, (int)($_POST['suc_chua'] ?? 45)));
        $loaiPhong    = (string)($_POST['loai_phong'] ?? 'Ly_thuyet');

        $errMsg = null;
        if (!isset($buildingCatalog[$buildingCode])) {
            $errMsg = 'Vui lòng chọn Khu nhà hợp lệ từ danh mục chuẩn của Đại học Cần Thơ.';
        } elseif (!in_array($loaiPhong, $validRoomTypes, true)) {
            $errMsg = 'Loại phòng học không hợp lệ.';
        } elseif (($codeErr = validateCtuRoomCode($maPhong, $buildingCode)) !== null) {
            $errMsg = $codeErr;
        } elseif (mb_strlen($tenPhong, 'UTF-8') < 5) {
            $errMsg = 'Tên phòng học phải có tối thiểu 5 ký tự mô tả rõ ràng.';
        } else {
            $stChk = $pdo->prepare("SELECT Ma_phong FROM PHONG_HOC WHERE Ma_phong = :mp LIMIT 1");
            $stChk->execute(['mp' => $maPhong]);
            $exists = (bool)$stChk->fetchColumn();
            if ($isCreate && $exists) {
                $errMsg = "Mã phòng [{$maPhong}] đã tồn tại trong hệ thống, vui lòng dùng nút Sửa nếu muốn cập nhật.";
            } elseif (!$isCreate && !$exists) {
                $errMsg = "Không tìm thấy phòng học [{$maPhong}] để cập nhật.";
            }
        }

        if ($errMsg !== null) {
            setFlash('danger', $errMsg);
        } else {
            $khuNhaTen = $buildingCatalog[$buildingCode]['ten'];
            try {
                if ($isCreate) {
                    $pdo->prepare("
                        INSERT INTO PHONG_HOC (Ma_phong, Ten_phong, Khu_nha, Suc_chua, Loai_phong)
                        VALUES (:mp, :ten, :khu, :sc, :loai)
                    ")->execute([
                        'mp' => $maPhong, 'ten' => $tenPhong, 'khu' => $khuNhaTen, 'sc' => $sucChua, 'loai' => $loaiPhong,
                    ]);
                    setFlash('success', "Đã thêm phòng học [{$maPhong} – {$tenPhong}].");
                } else {
                    $pdo->prepare("
                        UPDATE PHONG_HOC
                        SET Ten_phong = :ten, Khu_nha = :khu, Suc_chua = :sc, Loai_phong = :loai
                        WHERE Ma_phong = :mp
                    ")->execute([
                        'mp' => $maPhong, 'ten' => $tenPhong, 'khu' => $khuNhaTen, 'sc' => $sucChua, 'loai' => $loaiPhong,
                    ]);
                    setFlash('success', "Đã cập nhật phòng học [{$maPhong}].");
                }
            } catch (Throwable $e) {
                setFlash('danger', 'Lỗi cơ sở dữ liệu khi lưu phòng học: ' . $e->getMessage());
            }
        }
        header('Location: ' . appUrl('quan_tri/dao_tao.php?tab=phong_hoc'));
        exit;
    }

    if ($action === 'delete_phong') {
        $maPhong = strtoupper(trim((string)($_POST['ma_phong'] ?? '')));
        if ($maPhong !== '') {
            $stRef = $pdo->prepare("SELECT COUNT(*) FROM LICH_HOC WHERE Ma_phong = :mp");
            $stRef->execute(['mp' => $maPhong]);
            if ((int)$stRef->fetchColumn() > 0) {
                setFlash('danger', "Không thể xóa phòng [{$maPhong}] vì đã được xếp lịch học trong hệ thống.");
            } else {
                $pdo->prepare("DELETE FROM PHONG_HOC WHERE Ma_phong = :mp")->execute(['mp' => $maPhong]);
                setFlash('warning', "Đã xóa phòng học [{$maPhong}].");
            }
        }
        header('Location: ' . appUrl('quan_tri/dao_tao.php?tab=phong_hoc'));
        exit;
    }

    if ($action === 'toggle_phong_status') {
        $maPhong = strtoupper(trim((string)($_POST['ma_phong'] ?? '')));
        if ($maPhong !== '') {
            $pdo->prepare("
                UPDATE PHONG_HOC
                SET Trang_thai_phong = CASE WHEN Trang_thai_phong = 'Tam_ngung' THEN 'Dang_su_dung' ELSE 'Tam_ngung' END
                WHERE Ma_phong = :mp
            ")->execute(['mp' => $maPhong]);
            $stNew = $pdo->prepare("SELECT Trang_thai_phong FROM PHONG_HOC WHERE Ma_phong = :mp LIMIT 1");
            $stNew->execute(['mp' => $maPhong]);
            $newSt = (string)$stNew->fetchColumn();
            if ($newSt === 'Tam_ngung') {
                setFlash('warning', "Đã chuyển phòng học [{$maPhong}] sang trạng thái Tạm ngưng.");
            } else {
                setFlash('success', "Đã mở lại trạng thái Đang sử dụng cho phòng [{$maPhong}].");
            }
        }
        header('Location: ' . appUrl('quan_tri/dao_tao.php?tab=phong_hoc'));
        exit;
    }
}

// ============================================================================
// TRUY VẤN DỮ LIỆU HIỂN THỊ
// ============================================================================
$khoaList = $pdo->query("SELECT Ma_DV, Ten_DV FROM DON_VI WHERE Loai_DV = 'Khoa' ORDER BY Ten_DV ASC")->fetchAll();
$nganhList = $pdo->query("
    SELECT n.*, dv.Ten_DV
    FROM NGANH_DAO_TAO n
    JOIN DON_VI dv ON n.Ma_DV = dv.Ma_DV
    ORDER BY n.Ma_nganh ASC
")->fetchAll();

$allDvMap = $pdo->query("SELECT Ma_DV, Ten_DV FROM DON_VI")->fetchAll(PDO::FETCH_KEY_PAIR);
$activeMonSimple = $pdo->query("
    SELECT Ma_mon, Ten_mon, So_tin_chi, Khoi_kien_thuc, COALESCE(Ma_DV_quan_ly, '') AS Ma_DV_quan_ly
    FROM MON_HOC
    WHERE Trang_thai_mon = 'Dang_giang_day'
    ORDER BY Ma_mon ASC
")->fetchAll();

// Tab 1: Học phần & Tiên quyết
$monList = [];
$prereqMap = [];
$monRefMap = [];

if ($activeTab === 'hoc_phan') {
    $monWhere = ['1=1'];
    $monParams = [];
    if ($selDV === 'DAI_CUONG') {
        $monWhere[] = "(m.Ma_DV_quan_ly IS NULL OR m.Ma_DV_quan_ly IN ('K_GDTC', 'TT_GDQP', 'K_DAICUONG'))";
    } elseif ($selDV !== 'ALL') {
        $monWhere[] = 'm.Ma_DV_quan_ly = :dv';
        $monParams['dv'] = $selDV;
    }
    if ($selKhoi === 'DAI_CUONG' || $selKhoi === 'CHUYEN_NGANH') {
        $monWhere[] = 'm.Khoi_kien_thuc = :khoi';
        $monParams['khoi'] = $selKhoi;
    }
    if ($selMonStatus === 'Dang_giang_day' || $selMonStatus === 'Ngung_giang_day') {
        $monWhere[] = 'm.Trang_thai_mon = :ttm';
        $monParams['ttm'] = $selMonStatus;
    }
    if ($keyword !== '') {
        $monWhere[] = '(m.Ma_mon LIKE :kw1 OR m.Ten_mon LIKE :kw2)';
        $monParams['kw1'] = "%{$keyword}%";
        $monParams['kw2'] = "%{$keyword}%";
    }

    $stMon = $pdo->prepare("
        SELECT m.*, dv.Ten_DV
        FROM MON_HOC m
        LEFT JOIN DON_VI dv ON m.Ma_DV_quan_ly = dv.Ma_DV
        WHERE " . implode(' AND ', $monWhere) . "
        ORDER BY m.Trang_thai_mon ASC, m.Ma_mon ASC
    ");
    $stMon->execute($monParams);
    $monList = $stMon->fetchAll();

    foreach ($pdo->query("SELECT * FROM YEU_CAU_TIEN_QUYET ORDER BY Ma_mon, Ma_mon_tien_quyet")->fetchAll() as $pq) {
        $prereqMap[$pq['Ma_mon']][] = $pq;
    }

    // Tổng hợp nhanh số lượng tham chiếu để quyết định hiển thị nút Xóa vs Ngưng mở
    $refQueries = [
        "SELECT Ma_mon, COUNT(*) AS c FROM LOP_HOC_PHAN GROUP BY Ma_mon",
        "SELECT Ma_mon, COUNT(*) AS c FROM CHI_TIET_KHHT GROUP BY Ma_mon",
        "SELECT Ma_mon, COUNT(*) AS c FROM KHHT_MAU GROUP BY Ma_mon",
        "SELECT Ma_mon, COUNT(*) AS c FROM CHI_TIET_CTDT GROUP BY Ma_mon",
        "SELECT Ma_mon, COUNT(*) AS c FROM YEU_CAU_TIEN_QUYET GROUP BY Ma_mon",
        "SELECT Ma_mon_tien_quyet AS Ma_mon, COUNT(*) AS c FROM YEU_CAU_TIEN_QUYET GROUP BY Ma_mon_tien_quyet",
    ];
    foreach ($refQueries as $rq) {
        foreach ($pdo->query($rq)->fetchAll() as $rr) {
            $monRefMap[$rr['Ma_mon']] = ($monRefMap[$rr['Ma_mon']] ?? 0) + (int)$rr['c'];
        }
    }
}

// Tab 2: KHHT mẫu 161 TC
$khhtGrouped = [];
$khhtTotalTC = 0;
$khhtTargetTC = 161;
foreach ($nganhList as $ng) {
    if ($ng['Ma_nganh'] === $selNganh) {
        $khhtTargetTC = (int)$ng['Tong_tin_chi'];
    }
}
$khhtPosMap = [];
$khhtPrereqWarnings = [];
if ($activeTab === 'ctdt') {
    $stMau = $pdo->prepare("
        SELECT km.Hoc_ky_thu, m.Ma_mon, m.Ten_mon, m.So_tin_chi, m.Khoi_kien_thuc, m.Khong_tinh_GPA, m.Khong_xep_TKB
        FROM KHHT_MAU km
        JOIN MON_HOC m ON km.Ma_mon = m.Ma_mon
        WHERE km.Ma_nganh = :ng
        ORDER BY km.Hoc_ky_thu ASC, m.Ma_mon ASC
    ");
    $stMau->execute(['ng' => $selNganh]);
    foreach ($stMau->fetchAll() as $mr) {
        $hkT = (int)$mr['Hoc_ky_thu'];
        $khhtGrouped[$hkT][] = $mr;
        $khhtPosMap[$mr['Ma_mon']] = $hkT;
        $khhtTotalTC += (int)$mr['So_tin_chi'];
    }
    foreach ($pdo->query("SELECT Ma_mon, Ma_mon_tien_quyet, Loai_rang_buoc FROM YEU_CAU_TIEN_QUYET")->fetchAll() as $pq) {
        $m = $pq['Ma_mon'];
        $tq = $pq['Ma_mon_tien_quyet'];
        if (!isset($khhtPosMap[$m]) || !isset($khhtPosMap[$tq])) {
            continue;
        }
        $bad = ($pq['Loai_rang_buoc'] === 'Song_hanh') ? ($khhtPosMap[$m] < $khhtPosMap[$tq]) : ($khhtPosMap[$m] <= $khhtPosMap[$tq]);
        if ($bad) {
            $khhtPrereqWarnings[$m][] = 'Cần sau ' . $tq . ' · ' . formatHocKyThuLabel($khhtPosMap[$tq], true);
        }
    }
}

// Tab 3: Phòng học
$phongList = [];
$phongRefMap = [];
if ($activeTab === 'phong_hoc') {
    $pWhere = ['1=1'];
    $pParams = [];
    if ($selKhuFilter !== 'ALL' && isset($buildingCatalog[$selKhuFilter])) {
        $pWhere[] = 'Khu_nha = :kn';
        $pParams['kn'] = $buildingCatalog[$selKhuFilter]['ten'];
    }
    if ($selLoaiFilter !== 'ALL' && in_array($selLoaiFilter, $validRoomTypes, true)) {
        $pWhere[] = 'Loai_phong = :lp';
        $pParams['lp'] = $selLoaiFilter;
    }
    if ($phongKeyword !== '') {
        $pWhere[] = '(Ma_phong LIKE :pk1 OR Ten_phong LIKE :pk2 OR Khu_nha LIKE :pk3)';
        $pParams['pk1'] = "%{$phongKeyword}%";
        $pParams['pk2'] = "%{$phongKeyword}%";
        $pParams['pk3'] = "%{$phongKeyword}%";
    }
    $stP = $pdo->prepare("
        SELECT *
        FROM PHONG_HOC
        WHERE " . implode(' AND ', $pWhere) . "
        ORDER BY Trang_thai_phong ASC, FIELD(Loai_phong, 'Ly_thuyet', 'Thuc_hanh', 'Hoi_truong_Ao', 'San_bai_GDTC', 'Khu_GDQP'), Khu_nha ASC, Ma_phong ASC
    ");
    $stP->execute($pParams);
    $phongList = $stP->fetchAll();

    foreach ($pdo->query("SELECT Ma_phong, COUNT(*) AS c FROM LICH_HOC GROUP BY Ma_phong")->fetchAll() as $pr) {
        $phongRefMap[$pr['Ma_phong']] = (int)$pr['c'];
    }
}

renderLayoutHeader($pdo, 'quan_tri', 'Danh mục đào tạo', 'dao_tao');
?>

<section class="ctu-section">
    <div class="ctu-section-head">
        <h1 class="ctu-section-title">Quản lý danh mục đào tạo, CTĐT &amp; cơ sở vật chất</h1>
    </div>

    <nav class="ctu-tabs">
        <a class="ctu-tab <?= $activeTab === 'hoc_phan' ? 'active' : '' ?>" href="dao_tao.php?tab=hoc_phan">
            Học phần &amp; Tiên quyết
        </a>
        <a class="ctu-tab <?= $activeTab === 'ctdt' ? 'active' : '' ?>" href="dao_tao.php?tab=ctdt&nganh=<?= urlencode($selNganh) ?>">
            CTĐT &amp; KHHT mẫu
        </a>
        <a class="ctu-tab <?= $activeTab === 'phong_hoc' ? 'active' : '' ?>" href="dao_tao.php?tab=phong_hoc">
            Phòng học
        </a>
    </nav>

    <?php if ($activeTab === 'hoc_phan'): ?>
        <!-- TAB 1: HỌC PHẦN & TIÊN QUYẾT -->
        <form method="GET" action="dao_tao.php" class="ctu-filter-bar">
            <input type="hidden" name="tab" value="hoc_phan">
            <div class="ctu-filter-group">
                <div class="ctu-field">
                    <label for="mDV">Đơn vị quản lý</label>
                    <select id="mDV" name="ma_dv" class="ctu-select" style="min-width: 205px;">
                        <option value="ALL" <?= $selDV === 'ALL' ? 'selected' : '' ?>>Tất cả đơn vị</option>
                        <option value="DAI_CUONG" <?= $selDV === 'DAI_CUONG' ? 'selected' : '' ?>>Khối Đại cương / Chung</option>
                        <?php foreach ($khoaList as $k): ?>
                            <option value="<?= e($k['Ma_DV']) ?>" <?= $selDV === $k['Ma_DV'] ? 'selected' : '' ?>><?= e($k['Ten_DV']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="mKhoi">Khối kiến thức</label>
                    <select id="mKhoi" name="khoi" class="ctu-select">
                        <option value="ALL" <?= $selKhoi === 'ALL' ? 'selected' : '' ?>>Tất cả</option>
                        <option value="DAI_CUONG" <?= $selKhoi === 'DAI_CUONG' ? 'selected' : '' ?>>Đại cương</option>
                        <option value="CHUYEN_NGANH" <?= $selKhoi === 'CHUYEN_NGANH' ? 'selected' : '' ?>>Chuyên ngành</option>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="mStatus">Trạng thái</label>
                    <select id="mStatus" name="tt_mon" class="ctu-select">
                        <option value="ALL" <?= $selMonStatus === 'ALL' ? 'selected' : '' ?>>Tất cả</option>
                        <option value="Dang_giang_day" <?= $selMonStatus === 'Dang_giang_day' ? 'selected' : '' ?>>Đang giảng dạy</option>
                        <option value="Ngung_giang_day" <?= $selMonStatus === 'Ngung_giang_day' ? 'selected' : '' ?>>Ngưng giảng dạy</option>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="mQ">Tìm Mã / Tên HP</label>
                    <input id="mQ" type="text" name="q" class="ctu-input" style="width: 205px;" placeholder="CT101, Cơ sở dữ liệu..." value="<?= e($keyword) ?>">
                </div>
                <button type="submit" class="ctu-btn ctu-btn--primary">Tìm kiếm</button>
                <a href="dao_tao.php?tab=hoc_phan" class="ctu-btn ctu-btn--secondary">Đặt lại</a>
            </div>
            <button type="button" class="ctu-btn ctu-btn--primary" onclick="openMonModal(null)">+ Thêm học phần</button>
        </form>

        <div class="ctu-table-wrap">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th style="width: 82px;">Mã HP</th>
                        <th>Tên học phần</th>
                        <th class="text-center" style="width: 46px;">TC</th>
                        <th class="text-center" style="width: 68px;">LT/TH</th>
                        <th class="text-center" style="width: 108px;">Khối KT</th>
                        <th style="width: 175px;">Đơn vị quản lý</th>
                        <th style="width: 155px;">Quy chế &amp; Trạng thái</th>
                        <th style="width: 170px;">Tiên quyết / Học trước</th>
                        <th class="text-center" style="width: 196px;">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($monList)): ?>
                        <tr>
                            <td colspan="9" class="text-center py-4 text-secondary">Không tìm thấy học phần nào phù hợp.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($monList as $m):
                            $pqs = $prereqMap[$m['Ma_mon']] ?? [];
                            $isSuspended = (($m['Trang_thai_mon'] ?? 'Dang_giang_day') === 'Ngung_giang_day');
                            $hasRefs = (($monRefMap[$m['Ma_mon']] ?? 0) > 0);
                        ?>
                            <tr class="<?= $isSuspended ? 'row-muted' : '' ?>">
                                <td class="code"><?= e($m['Ma_mon']) ?></td>
                                <td><?= e($m['Ten_mon']) ?></td>
                                <td class="text-center num fw-bold"><?= (int)$m['So_tin_chi'] ?></td>
                                <td class="text-center num text-secondary"><?= (int)$m['So_tiet_LT'] ?>/<?= (int)$m['So_tiet_TH'] ?></td>
                                <td class="text-center">
                                    <?= $m['Khoi_kien_thuc'] === 'DAI_CUONG'
                                        ? '<span class="ctu-tag ctu-tag--neutral">Đại cương</span>'
                                        : '<span class="ctu-tag ctu-tag--info">Chuyên ngành</span>' ?>
                                </td>
                                <td><?= e($m['Ten_DV'] ?? 'Chung / Đại cương') ?></td>
                                <td>
                                    <div class="d-flex flex-wrap gap-1">
                                        <?php if ($isSuspended): ?><span class="ctu-tag ctu-tag--danger">Ngưng giảng dạy</span><?php endif; ?>
                                        <?php if ((int)$m['La_dieu_kien'] === 1): ?><span class="ctu-tag ctu-tag--warning">Điều kiện</span><?php endif; ?>
                                        <?php if ((int)$m['Khong_tinh_GPA'] === 1): ?><span class="ctu-tag ctu-tag--neutral">Không GPA</span><?php endif; ?>
                                        <?php if ((int)$m['Khong_xep_TKB'] === 1): ?><span class="ctu-tag ctu-tag--neutral">Không TKB</span><?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <?php $dkTC = isset($m['Dieu_kien_tin_chi']) && $m['Dieu_kien_tin_chi'] !== null ? (int)$m['Dieu_kien_tin_chi'] : 0; ?>
                                    <?php if (empty($pqs) && $dkTC <= 0): ?>
                                        <span class="text-secondary">&mdash;</span>
                                    <?php else: ?>
                                        <div class="d-flex flex-wrap gap-1">
                                            <?php if ($dkTC > 0): ?>
                                                <span class="ctu-tag ctu-tag--warning num" title="Yêu cầu tín chỉ tích lũy tối thiểu">&ge; <?= $dkTC ?> TC</span>
                                            <?php endif; ?>
                                            <?php foreach ($pqs as $pq): ?>
                                                <form method="POST" action="dao_tao.php?tab=hoc_phan&q=<?= urlencode($keyword) ?>" class="d-inline">
                                                    <input type="hidden" name="action" value="del_prereq">
                                                    <input type="hidden" name="ma_mon" value="<?= e($m['Ma_mon']) ?>">
                                                    <input type="hidden" name="ma_mon_tien_quyet" value="<?= e($pq['Ma_mon_tien_quyet']) ?>">
                                                    <span class="ctu-tag <?= $pq['Loai_rang_buoc'] === 'Song_hanh' ? 'ctu-tag--info' : 'ctu-tag--danger' ?> num" title="<?= e($pq['Loai_rang_buoc']) ?>">
                                                        <?= e($pq['Ma_mon_tien_quyet']) ?>
                                                        <button type="submit" style="border:none;background:none;color:inherit;padding:0 0 0 4px;cursor:pointer;" title="Gỡ ràng buộc">&times;</button>
                                                    </span>
                                                </form>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <div class="d-inline-flex gap-1 flex-nowrap">
                                        <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm"
                                                onclick='openMonModal(<?= json_encode($m, JSON_UNESCAPED_UNICODE) ?>)'>Sửa</button>
                                        <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm"
                                                onclick='openPrereqModal(<?= json_encode($m["Ma_mon"]) ?>, <?= json_encode($m["Ten_mon"], JSON_UNESCAPED_UNICODE) ?>)'>+ TQ</button>
                                        <?php if (!$hasRefs): ?>
                                            <form method="POST" action="dao_tao.php?tab=hoc_phan&q=<?= urlencode($keyword) ?>" class="d-inline"
                                                  onsubmit="return confirm('Xác nhận xóa vĩnh viễn học phần [<?= e($m['Ma_mon']) ?>] (chưa có dữ liệu liên kết)?');">
                                                <input type="hidden" name="action" value="delete_mon_hoc">
                                                <input type="hidden" name="ma_mon" value="<?= e($m['Ma_mon']) ?>">
                                                <button type="submit" class="ctu-btn ctu-btn--danger-outline ctu-btn--sm">Xóa</button>
                                            </form>
                                        <?php else: ?>
                                            <form method="POST" action="dao_tao.php?tab=hoc_phan&q=<?= urlencode($keyword) ?>" class="d-inline"
                                                  onsubmit="return confirm('<?= $isSuspended ? 'Mở lại giảng dạy cho học phần' : 'Chuyển sang Ngưng giảng dạy cho học phần' ?> [<?= e($m['Ma_mon']) ?>]?');">
                                                <input type="hidden" name="action" value="toggle_mon_status">
                                                <input type="hidden" name="ma_mon" value="<?= e($m['Ma_mon']) ?>">
                                                <button type="submit" class="ctu-btn <?= $isSuspended ? 'ctu-btn--success' : 'ctu-btn--danger-outline' ?> ctu-btn--sm">
                                                    <?= $isSuspended ? 'Mở lại' : 'Ngưng mở' ?>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

    <?php elseif ($activeTab === 'ctdt'): ?>
        <!-- TAB 2: CTĐT & KHHT MẪU (161 TÍN CHỈ · 13 HỌC KỲ THEO KHHT MẪU K52 CHÍNH THỨC CTU) -->
        <div class="ctu-filter-bar">
            <form method="GET" action="dao_tao.php" class="ctu-filter-group">
                <input type="hidden" name="tab" value="ctdt">
                <div class="ctu-field">
                    <label for="selNganh">Chọn ngành đào tạo</label>
                    <select id="selNganh" name="nganh" class="ctu-select" style="min-width: 360px;" onchange="this.form.submit()">
                        <?php foreach ($nganhList as $ng): ?>
                            <option value="<?= e($ng['Ma_nganh']) ?>" <?= $selNganh === $ng['Ma_nganh'] ? 'selected' : '' ?>>
                                <?= e($ng['Ma_nganh'] . ' — ' . $ng['Ten_nganh'] . ' · ' . $ng['Ten_DV']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </form>

            <div class="d-flex align-items-center gap-2 flex-wrap">
                <span class="ctu-tag <?= $khhtTotalTC === $khhtTargetTC ? 'ctu-tag--success' : 'ctu-tag--danger' ?> num"
                      style="font-size: 0.86rem; padding: 5px 12px;">
                    Tổng tín chỉ: <?= $khhtTotalTC ?> / <?= $khhtTargetTC ?> TC
                </span>
                <button type="button" class="ctu-btn ctu-btn--primary" onclick="openAddKhhtMauModal()">
                    + Thêm học phần vào KHHT mẫu
                </button>
            </div>
        </div>

        <!-- Phân bổ 13 học kỳ (theo KHHT mẫu Khóa 52 chính thức ĐHCT: Năm 1 — HK1 đến Năm 5 — HK1) -->
        <?php $maxKhhtHk = !empty($khhtGrouped) ? max(13, (int)max(array_keys($khhtGrouped))) : 13; ?>
        <?php for ($hk = 1; $hk <= $maxKhhtHk; $hk++):
            $list = $khhtGrouped[$hk] ?? [];
            $subTC = array_sum(array_map(fn($x) => (int)$x['So_tin_chi'], $list));
            $hasGDQP = !empty(array_filter($list, fn($x) => str_starts_with((string)$x['Ma_mon'], 'QP')));
        ?>
            <div class="ctu-subhead">
                <h3 class="ctu-subhead-title num">
                    <?= e(formatHocKyThuLabel($hk)) ?>
                    <?php if ($hasGDQP): ?>
                        <span class="ctu-tag ctu-tag--warning ms-2" style="font-weight: 600;">GDQP &amp; AN tập trung Hòa An</span>
                    <?php endif; ?>
                </h3>
                <span class="ctu-section-sub"><?= count($list) ?> học phần &middot; <strong><?= $subTC ?> tín chỉ</strong></span>
            </div>
            <div class="ctu-table-wrap mb-2">
                <table class="ctu-table">
                    <thead>
                        <tr>
                            <th style="width: 95px;">Mã HP</th>
                            <th>Tên học phần</th>
                            <th class="text-center" style="width: 60px;">TC</th>
                            <th class="text-center" style="width: 115px;">Khối KT</th>
                            <th class="text-center" style="width: 215px;">Chuyển học kỳ</th>
                            <th class="text-center" style="width: 80px;">Xóa</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($list)): ?>
                            <tr><td colspan="6" class="text-center text-secondary py-2">Chưa có học phần</td></tr>
                        <?php else: ?>
                            <?php foreach ($list as $item):
                                $rowWarns = $khhtPrereqWarnings[$item['Ma_mon']] ?? [];
                            ?>
                                <tr <?= !empty($rowWarns) ? 'style="background:#fffaf0;"' : '' ?>>
                                    <td class="code"><?= e($item['Ma_mon']) ?></td>
                                    <td>
                                        <?= e($item['Ten_mon']) ?>
                                        <?php if ((int)$item['Khong_tinh_GPA'] === 1): ?><span class="ctu-tag ctu-tag--neutral ms-1">Không GPA</span><?php endif; ?>
                                        <?php if ((int)$item['Khong_xep_TKB'] === 1): ?><span class="ctu-tag ctu-tag--neutral ms-1">Không TKB</span><?php endif; ?>
                                        <?php if (!empty($rowWarns)): ?>
                                            <span class="ctu-tag ctu-tag--warning ms-1"><?= e(implode(' · ', $rowWarns)) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center num fw-bold"><?= (int)$item['So_tin_chi'] ?></td>
                                    <td class="text-center">
                                        <?= $item['Khoi_kien_thuc'] === 'DAI_CUONG' ? 'Đại cương' : 'Chuyên ngành' ?>
                                    </td>
                                    <td class="text-center">
                                        <form method="POST" action="dao_tao.php?tab=ctdt&nganh=<?= urlencode($selNganh) ?>" class="d-inline-flex gap-1">
                                            <input type="hidden" name="action" value="move_khht_mau">
                                            <input type="hidden" name="ma_nganh" value="<?= e($selNganh) ?>">
                                            <input type="hidden" name="ma_mon" value="<?= e($item['Ma_mon']) ?>">
                                            <select name="hoc_ky_moi" class="ctu-select num" style="height: 29px; width: 105px; padding: 0 6px;">
                                                <?php for ($k2 = 1; $k2 <= $maxKhhtHk; $k2++): ?>
                                                    <option value="<?= $k2 ?>" <?= $k2 === $hk ? 'selected' : '' ?>><?= e(formatHocKyThuLabel($k2, true)) ?></option>
                                                <?php endfor; ?>
                                            </select>
                                            <button type="submit" class="ctu-btn ctu-btn--secondary ctu-btn--sm">Chuyển</button>
                                        </form>
                                    </td>
                                    <td class="text-center">
                                        <form method="POST" action="dao_tao.php?tab=ctdt&nganh=<?= urlencode($selNganh) ?>" onsubmit="return confirm('Xóa <?= e($item['Ma_mon']) ?> khỏi KHHT mẫu?');">
                                            <input type="hidden" name="action" value="del_khht_mau">
                                            <input type="hidden" name="ma_nganh" value="<?= e($selNganh) ?>">
                                            <input type="hidden" name="ma_mon" value="<?= e($item['Ma_mon']) ?>">
                                            <button type="submit" class="ctu-btn ctu-btn--danger-outline ctu-btn--sm">Xóa</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        <?php endfor; ?>

    <?php else: ?>
        <!-- TAB 3: PHÒNG HỌC & CƠ SỞ VẬT CHẤT CHUẨN SƠ ĐỒ KHU II ĐHCT -->
        <form method="GET" action="dao_tao.php" class="ctu-filter-bar">
            <input type="hidden" name="tab" value="phong_hoc">
            <div class="ctu-filter-group">
                <div class="ctu-field">
                    <label for="fKhu">Khu nhà / Trường / Khoa</label>
                    <select id="fKhu" name="khu" class="ctu-select" style="min-width: 245px;">
                        <option value="ALL" <?= $selKhuFilter === 'ALL' ? 'selected' : '' ?>>Tất cả khu nhà</option>
                        <?php foreach ($buildingCatalog as $bCode => $bInfo): ?>
                            <option value="<?= e($bCode) ?>" <?= $selKhuFilter === $bCode ? 'selected' : '' ?>>
                                <?= e("[{$bCode}] {$bInfo['ten']}") ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="fLoai">Loại phòng học</label>
                    <select id="fLoai" name="loai_phong" class="ctu-select" style="min-width: 210px;">
                        <option value="ALL" <?= $selLoaiFilter === 'ALL' ? 'selected' : '' ?>>Tất cả loại phòng</option>
                        <?php foreach ($roomTypeLabels as $rtKey => $rtMeta): ?>
                            <option value="<?= e($rtKey) ?>" <?= $selLoaiFilter === $rtKey ? 'selected' : '' ?>>
                                <?= e($rtMeta[0]) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ctu-field">
                    <label for="fPQ">Tìm Mã / Tên phòng</label>
                    <input id="fPQ" type="text" name="pq" class="ctu-input" style="width: 195px;" placeholder="TH01DI, 101/C1, TTGDQP..." value="<?= e($phongKeyword) ?>">
                </div>
                <button type="submit" class="ctu-btn ctu-btn--primary">Lọc phòng</button>
                <a href="dao_tao.php?tab=phong_hoc" class="ctu-btn ctu-btn--secondary">Đặt lại</a>
            </div>
            <button type="button" class="ctu-btn ctu-btn--primary" onclick="openPhongModal(null)">+ Thêm phòng học</button>
        </form>

        <div class="ctu-table-wrap">
            <table class="ctu-table">
                <thead>
                    <tr>
                        <th style="width: 125px;">Mã phòng</th>
                        <th>Tên phòng học / Cơ sở</th>
                        <th style="width: 245px;">Khu nhà / Đơn vị</th>
                        <th class="text-end" style="width: 90px;">Sức chứa</th>
                        <th class="text-center" style="width: 185px;">Loại phòng</th>
                        <th class="text-center" style="width: 125px;">Trạng thái</th>
                        <th class="text-center" style="width: 180px;">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($phongList)): ?>
                        <tr>
                            <td colspan="7" class="text-center py-4 text-secondary">Không tìm thấy phòng học phù hợp.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($phongList as $p):
                            $rtMeta = $roomTypeLabels[$p['Loai_phong']] ?? [$p['Loai_phong'], 'ctu-tag--neutral'];
                            $bCode  = resolveCtuBuildingCode($p['Khu_nha'], $p['Ma_phong']);
                            $pUsed  = (($phongRefMap[$p['Ma_phong']] ?? 0) > 0);
                            $pStatus = (string)($p['Trang_thai_phong'] ?? 'Dang_su_dung');
                            $isSuspended = ($pStatus === 'Tam_ngung');
                        ?>
                            <tr <?= $isSuspended ? 'style="opacity: 0.72;"' : '' ?>>
                                <td class="code"><?= e($p['Ma_phong']) ?></td>
                                <td><?= e($p['Ten_phong']) ?></td>
                                <td>
                                    <span class="num fw-semibold text-secondary">[<?= e($bCode) ?>]</span>
                                    <?= e($p['Khu_nha']) ?>
                                </td>
                                <td class="text-end num fw-semibold"><?= (int)$p['Suc_chua'] ?> chỗ</td>
                                <td class="text-center">
                                    <span class="ctu-tag <?= e($rtMeta[1]) ?>"><?= e($rtMeta[0]) ?></span>
                                </td>
                                <td class="text-center">
                                    <span class="ctu-tag <?= $isSuspended ? 'ctu-tag--warning' : 'ctu-tag--success' ?>">
                                        <?= $isSuspended ? 'Tạm ngưng' : 'Đang sử dụng' ?>
                                    </span>
                                </td>
                                <td class="text-center">
                                    <div class="d-inline-flex gap-1">
                                        <button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm"
                                                onclick='openPhongModal(<?= json_encode([
                                                    "Ma_phong"     => $p["Ma_phong"],
                                                    "Ten_phong"    => $p["Ten_phong"],
                                                    "Khu_nha_code" => $bCode,
                                                    "Suc_chua"     => (int)$p["Suc_chua"],
                                                    "Loai_phong"   => $p["Loai_phong"],
                                                ], JSON_UNESCAPED_UNICODE) ?>)'>Sửa</button>
                                        <?php if (!$pUsed): ?>
                                            <form method="POST" action="dao_tao.php?tab=phong_hoc" class="d-inline"
                                                  onsubmit="return confirm('Xác nhận xóa phòng [<?= e($p['Ma_phong']) ?>]?');">
                                                <input type="hidden" name="action" value="delete_phong">
                                                <input type="hidden" name="ma_phong" value="<?= e($p['Ma_phong']) ?>">
                                                <button type="submit" class="ctu-btn ctu-btn--danger-outline ctu-btn--sm">Xóa</button>
                                            </form>
                                        <?php else: ?>
                                            <form method="POST" action="dao_tao.php?tab=phong_hoc" class="d-inline"
                                                  onsubmit="return confirm('<?= $isSuspended ? 'Mở lại sử dụng' : 'Tạm ngưng sử dụng' ?> phòng [<?= e($p['Ma_phong']) ?>]?');">
                                                <input type="hidden" name="action" value="toggle_phong_status">
                                                <input type="hidden" name="ma_phong" value="<?= e($p['Ma_phong']) ?>">
                                                <button type="submit" class="ctu-btn ctu-btn--sm <?= $isSuspended ? 'ctu-btn--success' : 'ctu-btn--secondary' ?>">
                                                    <?= $isSuspended ? 'Mở lại' : 'Tạm ngưng' ?>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<!-- MODAL THÊM / SỬA HỌC PHẦN (TÁCH CỨNG CREATE VS UPDATE) -->
<div class="modal fade ctu-modal" id="modalMon" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <form method="POST" action="dao_tao.php?tab=hoc_phan&q=<?= urlencode($keyword) ?>" class="modal-content">
            <input type="hidden" name="action" id="mmAction" value="create_mon_hoc">
            <div class="modal-header">
                <h5 class="modal-title" id="monModalTitle">Thêm học phần mới</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-md-3">
                        <label for="mmCode" class="form-label small fw-bold mb-1">Mã học phần</label>
                        <input type="text" name="ma_mon" id="mmCode" class="ctu-input w-100 num text-uppercase"
                               placeholder="VD: CT101, CT263E"
                               pattern="[A-Za-z]{2}[0-9]{3}[A-Za-z]{0,2}"
                               title="2 chữ cái + 3 chữ số + tùy chọn 1 chữ cái cuối (VD: CT101, CT263E)" required>
                    </div>
                    <div class="col-md-9">
                        <label for="mmTen" class="form-label small fw-bold mb-1">Tên học phần</label>
                        <input type="text" name="ten_mon" id="mmTen" class="ctu-input w-100" minlength="5" placeholder="Nhập tên đầy đủ của học phần..." required>
                    </div>
                    <div class="col-md-2">
                        <label for="mmTC" class="form-label small fw-bold mb-1">Số TC</label>
                        <input type="number" name="so_tin_chi" id="mmTC" class="ctu-input w-100 num" value="3" min="1" max="15" required>
                    </div>
                    <div class="col-md-2">
                        <label for="mmLT" class="form-label small fw-bold mb-1">Tiết LT</label>
                        <input type="number" name="so_tiet_lt" id="mmLT" class="ctu-input w-100 num" value="30" min="0" required>
                    </div>
                    <div class="col-md-2">
                        <label for="mmTH" class="form-label small fw-bold mb-1">Tiết TH</label>
                        <input type="number" name="so_tiet_th" id="mmTH" class="ctu-input w-100 num" value="30" min="0" required>
                    </div>
                    <div class="col-md-3">
                        <label for="mmKhoi" class="form-label small fw-bold mb-1">Khối kiến thức</label>
                        <select name="khoi_kien_thuc" id="mmKhoi" class="ctu-select w-100">
                            <option value="CHUYEN_NGANH">Chuyên ngành</option>
                            <option value="DAI_CUONG">Đại cương</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label for="mmDV" class="form-label small fw-bold mb-1">Đơn vị quản lý</label>
                        <select name="ma_dv_quan_ly" id="mmDV" class="ctu-select w-100">
                            <option value="">Chung / Đại cương</option>
                            <?php foreach ($khoaList as $k): ?>
                                <option value="<?= e($k['Ma_DV']) ?>"><?= e($k['Ten_DV']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 small text-secondary">
                        Quy chuẩn ĐHCT: Mã học phần dạng <strong>2 chữ cái + 3 chữ số + tùy chọn 1–2 chữ cái cuối</strong> (VD: <code>CT101</code>, <code>CT263E</code>, <code>CT080ET</code>, <code>ML014</code>, <code>QP010E</code>), tín chỉ 1–15, tổng tiết LT + TH &gt; 0.
                    </div>
                    <div class="col-12 d-flex flex-wrap gap-4 pt-1">
                        <label class="form-check-label d-inline-flex align-items-center gap-2">
                            <input type="checkbox" class="form-check-input m-0" name="la_dieu_kien" id="mmDK" value="1"> Học phần điều kiện
                        </label>
                        <label class="form-check-label d-inline-flex align-items-center gap-2">
                            <input type="checkbox" class="form-check-input m-0" name="khong_tinh_gpa" id="mmNoGPA" value="1"> Không tính GPA
                        </label>
                        <label class="form-check-label d-inline-flex align-items-center gap-2">
                            <input type="checkbox" class="form-check-input m-0" name="khong_xep_tkb" id="mmNoTKB" value="1"> Không xếp TKB
                        </label>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
                <button type="submit" class="ctu-btn ctu-btn--primary" id="mmSubmitBtn">Thêm học phần</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL THÊM TIÊN QUYẾT -->
<div class="modal fade ctu-modal" id="modalPrereq" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="dao_tao.php?tab=hoc_phan&q=<?= urlencode($keyword) ?>" class="modal-content">
            <input type="hidden" name="action" value="add_prereq">
            <input type="hidden" name="ma_mon" id="pqMaMon">
            <div class="modal-header">
                <h5 class="modal-title" id="pqTitle">Thêm ràng buộc tiên quyết</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label small fw-bold mb-1">Chọn học phần tiên quyết / học trước</label>
                    <select name="ma_mon_tien_quyet" class="ctu-select w-100" required>
                        <option value="">-- Chọn học phần --</option>
                        <?php foreach ($activeMonSimple as $am): ?>
                            <option value="<?= e($am['Ma_mon']) ?>"><?= e($am['Ma_mon'] . ' - ' . $am['Ten_mon']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label small fw-bold mb-1">Loại ràng buộc</label>
                    <select name="loai_rang_buoc" class="ctu-select w-100">
                        <option value="Tien_quyet">Tiên quyết</option>
                        <option value="Hoc_truoc">Học trước</option>
                        <option value="Song_hanh">Song hành</option>
                    </select>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
                <button type="submit" class="ctu-btn ctu-btn--primary">Lưu ràng buộc</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL THÊM / SỬA PHÒNG HỌC (KHU NHÀ CỐ ĐỊNH SƠ ĐỒ KHU II + 5 LOẠI PHÒNG) -->
<div class="modal fade ctu-modal" id="modalPhong" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="dao_tao.php?tab=phong_hoc" class="modal-content">
            <input type="hidden" name="action" id="pAction" value="create_phong">
            <div class="modal-header">
                <h5 class="modal-title" id="pTitle">Thêm phòng học mới</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-12">
                        <label for="pKhuCode" class="form-label small fw-bold mb-1">Khu nhà / Trường / Khoa</label>
                        <select name="khu_nha_code" id="pKhuCode" class="ctu-select w-100" onchange="updateRoomCodeHint()" required>
                            <?php foreach ($buildingCatalog as $bCode => $bInfo): ?>
                                <option value="<?= e($bCode) ?>"><?= e("[{$bCode}] {$bInfo['ten']}") ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-5">
                        <label for="pMa" class="form-label small fw-bold mb-1">Mã phòng</label>
                        <input type="text" name="ma_phong" id="pMa" class="ctu-input w-100 num text-uppercase" placeholder="VD: 101/C1" required>
                    </div>
                    <div class="col-md-7">
                        <label for="pLoai" class="form-label small fw-bold mb-1">Loại phòng</label>
                        <select name="loai_phong" id="pLoai" class="ctu-select w-100">
                            <?php foreach ($roomTypeLabels as $rtKey => $rtMeta): ?>
                                <option value="<?= e($rtKey) ?>"><?= e($rtMeta[0]) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 small text-secondary" id="pCodeHint">
                        Định dạng mã phòng theo khu nhà: <strong>101/C1</strong>
                    </div>
                    <div class="col-md-8">
                        <label for="pTen" class="form-label small fw-bold mb-1">Tên phòng học / Cơ sở</label>
                        <input type="text" name="ten_phong" id="pTen" class="ctu-input w-100" minlength="5" required>
                    </div>
                    <div class="col-md-4">
                        <label for="pSC" class="form-label small fw-bold mb-1">Sức chứa</label>
                        <input type="number" name="suc_chua" id="pSC" class="ctu-input w-100 num" value="45" min="10" max="500" required>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
                <button type="submit" class="ctu-btn ctu-btn--primary" id="pSubmitBtn">Thêm phòng học</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL TÌM KIẾM THÔNG MINH THÊM HỌC PHẦN VÀO KHHT MẪU -->
<div class="modal fade ctu-modal" id="modalAddKhhtMau" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Thêm học phần vào KHHT mẫu &mdash; Ngành <?= e($selNganh) ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="ctu-filter-bar mb-3">
                    <div class="ctu-filter-group">
                        <div class="ctu-field">
                            <label for="kmFilterDV">Khoa / Đơn vị quản lý</label>
                            <select id="kmFilterDV" class="ctu-select" style="min-width: 240px;" onchange="renderKhhtAddTable()">
                                <option value="ALL">Tất cả đơn vị</option>
                                <?php foreach ($allDvMap as $dvId => $dvTen): ?>
                                    <option value="<?= e($dvId) ?>"><?= e($dvTen) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="ctu-field">
                            <label for="kmFilterKhoi">Khối kiến thức</label>
                            <select id="kmFilterKhoi" class="ctu-select" style="width: 165px;" onchange="renderKhhtAddTable()">
                                <option value="ALL">Tất cả khối</option>
                                <option value="DAI_CUONG">Đại cương</option>
                                <option value="CHUYEN_NGANH">Chuyên ngành</option>
                            </select>
                        </div>
                        <div class="ctu-field">
                            <label for="kmFilterSearch">Tìm nhanh Mã / Tên học phần</label>
                            <input type="text" id="kmFilterSearch" class="ctu-input" style="width: 240px;" placeholder="CT275, Lập trình Web..." oninput="renderKhhtAddTable()">
                        </div>
                    </div>
                </div>
                <div class="ctu-table-wrap" style="max-height: 410px; overflow-y: auto;">
                    <table class="ctu-table">
                        <thead>
                            <tr>
                                <th style="width: 95px;">Mã HP</th>
                                <th>Tên học phần</th>
                                <th class="text-center" style="width: 55px;">TC</th>
                                <th style="width: 130px;">Khối KT</th>
                                <th style="width: 205px;">Học kỳ dự kiến / Trạng thái</th>
                                <th class="text-center" style="width: 85px;">Thao tác</th>
                            </tr>
                        </thead>
                        <tbody id="kmSearchTbody"></tbody>
                    </table>
                </div>
                <form method="POST" action="dao_tao.php?tab=ctdt&nganh=<?= urlencode($selNganh) ?>" id="kmSubmitForm" style="display:none;">
                    <input type="hidden" name="action" value="add_khht_mau">
                    <input type="hidden" name="ma_nganh" value="<?= e($selNganh) ?>">
                    <input type="hidden" name="ma_mon" id="kmPostMon" value="">
                    <input type="hidden" name="hoc_ky_thu" id="kmPostHK" value="1">
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="ctu-btn ctu-btn--secondary" data-bs-dismiss="modal">Đóng</button>
            </div>
        </div>
    </div>
</div>

<script>
const BUILDING_CATALOG = <?= json_encode($buildingCatalog, JSON_UNESCAPED_UNICODE) ?>;
const ACTIVE_COURSES = <?= json_encode($activeMonSimple, JSON_UNESCAPED_UNICODE) ?>;
const KHHT_POS = <?= json_encode($khhtPosMap, JSON_UNESCAPED_UNICODE) ?>;
const HK_MAX_MAU = 13;
const HK14_LABELS = <?= json_encode(
    array_combine(
        range(1, 13),
        array_map(fn($i) => formatHocKyThuLabel($i), range(1, 13))
    ),
    JSON_UNESCAPED_UNICODE
) ?>;
const HK14_SHORT = <?= json_encode(
    array_combine(
        range(1, 13),
        array_map(fn($i) => formatHocKyThuLabel($i, true), range(1, 13))
    ),
    JSON_UNESCAPED_UNICODE
) ?>;

function escKmHtml(s) {
    return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function openAddKhhtMauModal() {
    document.getElementById('kmFilterDV').value = 'ALL';
    document.getElementById('kmFilterKhoi').value = 'ALL';
    document.getElementById('kmFilterSearch').value = '';
    renderKhhtAddTable();
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalAddKhhtMau')).show();
}

function renderKhhtAddTable() {
    const dv = document.getElementById('kmFilterDV').value;
    const khoi = document.getElementById('kmFilterKhoi').value;
    const q = document.getElementById('kmFilterSearch').value.trim().toLowerCase();
    const tbody = document.getElementById('kmSearchTbody');
    const rows = [];

    for (const c of ACTIVE_COURSES) {
        if (dv !== 'ALL' && c.Ma_DV_quan_ly !== dv) continue;
        if (khoi !== 'ALL' && c.Khoi_kien_thuc !== khoi) continue;
        if (q && !c.Ma_mon.toLowerCase().includes(q) && !c.Ten_mon.toLowerCase().includes(q)) continue;

        const existingHk = KHHT_POS[c.Ma_mon] || null;
        const khoiLbl = c.Khoi_kien_thuc === 'DAI_CUONG' ? 'Đại cương' : 'Chuyên ngành';

        if (existingHk) {
            rows.push(
                '<tr style="opacity:0.78;">' +
                '<td class="code">' + escKmHtml(c.Ma_mon) + '</td>' +
                '<td>' + escKmHtml(c.Ten_mon) + '</td>' +
                '<td class="text-center num fw-bold">' + c.So_tin_chi + '</td>' +
                '<td>' + khoiLbl + '</td>' +
                '<td><span class="ctu-tag ctu-tag--success">Đã có · ' + escKmHtml(HK14_SHORT[existingHk] || '') + '</span></td>' +
                '<td class="text-center"><button type="button" class="ctu-btn ctu-btn--secondary ctu-btn--sm" disabled>Đã có</button></td>' +
                '</tr>'
            );
        } else {
            let opts = '';
            for (let k = 1; k <= HK_MAX_MAU; k++) {
                opts += '<option value="' + k + '">' + escKmHtml(HK14_LABELS[k]) + '</option>';
            }
            const selId = 'kmSel_' + c.Ma_mon;
            rows.push(
                '<tr>' +
                '<td class="code">' + escKmHtml(c.Ma_mon) + '</td>' +
                '<td>' + escKmHtml(c.Ten_mon) + '</td>' +
                '<td class="text-center num fw-bold">' + c.So_tin_chi + '</td>' +
                '<td>' + khoiLbl + '</td>' +
                '<td><select id="' + selId + '" class="ctu-select w-100" style="height:30px;">' + opts + '</select></td>' +
                '<td class="text-center"><button type="button" class="ctu-btn ctu-btn--primary ctu-btn--sm" onclick="submitAddKhhtMon(\'' + escKmHtml(c.Ma_mon) + '\')">Thêm</button></td>' +
                '</tr>'
            );
        }
    }
    tbody.innerHTML = rows.length ? rows.join('') : '<tr><td colspan="6" class="text-center py-4 text-secondary">Không tìm thấy học phần phù hợp.</td></tr>';
}

function submitAddKhhtMon(maMon) {
    const sel = document.getElementById('kmSel_' + maMon);
    document.getElementById('kmPostMon').value = maMon;
    document.getElementById('kmPostHK').value = sel ? sel.value : '1';
    document.getElementById('kmSubmitForm').submit();
}

function openMonModal(m) {
    const isEdit = !!m;
    document.getElementById('mmAction').value = isEdit ? 'update_mon_hoc' : 'create_mon_hoc';
    document.getElementById('monModalTitle').textContent = isEdit ? ('Sửa học phần ' + m.Ma_mon) : 'Thêm học phần mới';
    document.getElementById('mmSubmitBtn').textContent = isEdit ? 'Lưu thay đổi' : 'Thêm học phần';

    const codeEl = document.getElementById('mmCode');
    codeEl.value = isEdit ? m.Ma_mon : '';
    codeEl.readOnly = isEdit;
    codeEl.style.background = isEdit ? '#f4f7fb' : '#ffffff';
    codeEl.setAttribute('pattern', '[A-Za-z]{2}[0-9]{3}[A-Za-z]?');
    document.getElementById('mmTC').min = '1';

    document.getElementById('mmTen').value = isEdit ? m.Ten_mon : '';
    document.getElementById('mmTC').value = isEdit ? m.So_tin_chi : 3;
    document.getElementById('mmLT').value = isEdit ? m.So_tiet_LT : 30;
    document.getElementById('mmTH').value = isEdit ? m.So_tiet_TH : 30;
    document.getElementById('mmKhoi').value = isEdit ? m.Khoi_kien_thuc : 'CHUYEN_NGANH';
    document.getElementById('mmDV').value = (isEdit && m.Ma_DV_quan_ly) ? m.Ma_DV_quan_ly : '';
    document.getElementById('mmDK').checked = !!(isEdit && Number(m.La_dieu_kien) === 1);
    document.getElementById('mmNoGPA').checked = !!(isEdit && Number(m.Khong_tinh_GPA) === 1);
    document.getElementById('mmNoTKB').checked = !!(isEdit && Number(m.Khong_xep_TKB) === 1);
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalMon')).show();
}

function openPrereqModal(maMon, tenMon) {
    document.getElementById('pqMaMon').value = maMon;
    document.getElementById('pqTitle').textContent = 'Thêm tiên quyết cho [' + maMon + '] ' + tenMon;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalPrereq')).show();
}

function updateRoomCodeHint() {
    const code = document.getElementById('pKhuCode').value;
    const info = BUILDING_CATALOG[code];
    const hintEl = document.getElementById('pCodeHint');
    const maEl = document.getElementById('pMa');
    if (info) {
        hintEl.innerHTML = 'Ký hiệu chuẩn của <strong>' + info.ten + '</strong>: <code>' + info.mau + '</code>';
        if (!maEl.readOnly) {
            maEl.placeholder = 'VD: ' + info.mau.split(',')[0].trim();
        }
    }
}

function openPhongModal(p) {
    const isEdit = !!p;
    document.getElementById('pAction').value = isEdit ? 'update_phong' : 'create_phong';
    document.getElementById('pTitle').textContent = isEdit ? ('Sửa phòng học ' + p.Ma_phong) : 'Thêm phòng học mới';
    document.getElementById('pSubmitBtn').textContent = isEdit ? 'Lưu thay đổi' : 'Thêm phòng học';

    const maEl = document.getElementById('pMa');
    maEl.value = isEdit ? p.Ma_phong : '';
    maEl.readOnly = isEdit;
    maEl.style.background = isEdit ? '#f4f7fb' : '#ffffff';

    document.getElementById('pKhuCode').value = isEdit ? (p.Khu_nha_code || 'C1') : 'C1';
    document.getElementById('pTen').value = isEdit ? p.Ten_phong : '';
    document.getElementById('pSC').value = isEdit ? p.Suc_chua : 45;
    document.getElementById('pLoai').value = isEdit ? p.Loai_phong : 'Ly_thuyet';
    updateRoomCodeHint();
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalPhong')).show();
}
</script>

<?php renderLayoutFooter(); ?>
