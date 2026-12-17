<?php
require_once __DIR__ . '/../config/db.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$current_page = basename($_SERVER['PHP_SELF']);
$role =$_SESSION['role'];
$user =$_SESSION['user_data'];
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= isset($page_title) ? htmlspecialchars($page_title) . ' - ' : '' ?>Hệ thống Quản lý Đào tạo CTU</title>
    <link rel="icon" type="image/svg+xml" href="https://upload.wikimedia.org/wikipedia/vi/6/6c/Logo_Dai_hoc_Can_Tho.svg">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <style>
        body {
            background-color: #f4f7fb;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        /* Thanh Banner & Navbar chuẩn tông màu CTU */
        .ctu-topbar {
            background: linear-gradient(90deg, #003d73 0%, #005baa 100%);
            color: #ffffff;
            padding: 10px 0;
            border-bottom: 3px solid #ffb703;
        }
        .ctu-logo-nav {
            width: 44px;
            height: 44px;
            object-fit: contain;
            background: #ffffff;
            border-radius: 50%;
            padding: 3px;
        }
        .ctu-subnav {
            background-color: #ffffff;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.05);
        }
        .ctu-subnav .nav-link {
            color: #334155;
            font-weight: 600;
            font-size: 0.92rem;
            padding: 12px 18px;
            border-bottom: 3px solid transparent;
            transition: all 0.2s;
        }
        .ctu-subnav .nav-link:hover {
            color: #005baa;
            background-color: #f8fafc;
        }
        .ctu-subnav .nav-link.active {
            color: #005baa;
            border-bottom-color: #005baa;
            background-color: #f0f7ff;
        }
        .card-ctu {
            border: none;
            border-radius: 12px;
            box-shadow: 0 4px 16px rgba(15, 45, 90, 0.06);
            overflow: hidden;
        }
        .card-header-ctu {
            background: linear-gradient(90deg, #004b93 0%, #0062b8 100%);
            color: #ffffff;
            font-weight: 700;
            padding: 12px 20px;
            font-size: 0.95rem;
            letter-spacing: 0.3px;
        }
        .table-ctu thead th {
            background-color: #e6f0fa;
            color: #003d73;
            font-weight: 700;
            font-size: 0.86rem;
            text-transform: uppercase;
            border-bottom: 2px solid #b8d4f2;
            vertical-align: middle;
        }
        @media print {
            .no-print {
                display: none !important;
            }
            body {
                background-color: #ffffff;
            }
            .card-ctu {
                box-shadow: none;
                border: 1px solid #dee2e6;
            }
        }
    </style>
</head>
<body>

<!-- Thanh Header trên cùng -->
<header class="ctu-topbar no-print">
    <div class="container d-flex flex-wrap justify-content-between align-items-center">
        <a href="index.php" class="d-flex align-items-center text-white text-decoration-none gap-3">
            <img src="https://upload.wikimedia.org/wikipedia/vi/6/6c/Logo_Dai_hoc_Can_Tho.svg" alt="CTU" class="ctu-logo-nav">
            <div>
                <div class="fw-bold" style="font-size: 1.05rem; letter-spacing: 0.5px;">TRƯỜNG ĐẠI HỌC CẦN THƠ</div>
                <div class="small opacity-75" style="font-size: 0.8rem;">Hệ thống Lập Kế hoạch Học tập & Đăng ký Học phần</div>
            </div>
        </a>

        <div class="d-flex align-items-center gap-3 mt-2 mt-md-0">
            <span class="badge bg-warning text-dark px-3 py-2 rounded-pill fw-semibold">
                <i class="fa-regular fa-calendar-check me-1"></i>
                Học kỳ <?= formatHocKy(CURRENT_HOC_KY) ?> • Năm học <?= formatNamHoc(CURRENT_NAM_HOC) ?>
            </span>

            <div class="text-end d-none d-sm-block">
                <div class="fw-bold small"><?= htmlspecialchars($_SESSION['user_name']) ?></div>
                <div class=" opacity-75" style="font-size: 0.78rem;">
                    <?= $role === 'sinhvien' ? 'MSSV: ' : 'MSCB: ' ?><?= htmlspecialchars($_SESSION['user_id']) ?>
                </div>
            </div>

            <a href="logout.php" class="btn btn-sm btn-light text-danger fw-bold px-3">
                <i class="fa-solid fa-power-off me-1"></i> Thoát
            </a>
        </div>
    </div>
</header>

<!-- Thanh Menu điều hướng chức năng -->
<nav class="ctu-subnav mb-4 no-print">
    <div class="container">
        <ul class="nav">
            <li class="nav-item">
                <a class="nav-link <?= $current_page === 'index.php' ? 'active' : '' ?>" href="index.php">
                    <i class="fa-solid fa-id-card me-1"></i> Thông tin cá nhân
                </a>
            </li>
            <?php if ($role === 'sinhvien'): ?>
                <li class="nav-item">
                    <a class="nav-link <?= $current_page === 'ket_qua_hoc_tap.php' ? 'active' : '' ?>" href="ket_qua_hoc_tap.php">
                        <i class="fa-solid fa-chart-Simple fa-award me-1"></i> Kết quả học tập
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $current_page === 'ke_hoach_hoc_tap.php' ? 'active' : '' ?>" href="ke_hoach_hoc_tap.php">
                        <i class="fa-solid fa-calendar-days me-1"></i> Kế hoạch học tập (KHHT)
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $current_page === 'dang_ky_hoc_phan.php' ? 'active' : '' ?>" href="dang_ky_hoc_phan.php">
                        <i class="fa-solid fa-pen-to-square me-1"></i> Đăng ký học phần & TKB
                    </a>
                </li>
            <?php else: ?>
                <li class="nav-item">
                    <a class="nav-link <?= $current_page === 'giang_vien.php' ? 'active' : '' ?>" href="giang_vien.php">
                        <i class="fa-solid fa-chalkboard-user me-1"></i> Quản lý Lớp dạy & Tra cứu KHHT
                    </a>
                </li>
            <?php endif; ?>
        </ul>
    </div>
</nav>

<main class="container mb-5 flex-grow-1">