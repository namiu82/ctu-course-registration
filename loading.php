<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

$user = requireLogin();
$roles = $user['roles'] ?? [];

$requestedPortal = (string)($_GET['portal'] ?? '');
$targetUrl = getDefaultPortalUrl($roles);

if ($requestedPortal === 'quan_tri' && hasRole('QUAN_TRI_DAO_TAO', $user)) {
    $targetUrl = appUrl('quan_tri/index.php');
} elseif ($requestedPortal === 'giang_vien' && hasRole(['GIANG_VIEN', 'CO_VAN_HOC_TAP'], $user)) {
    $targetUrl = appUrl('giang_vien/index.php');
} elseif ($requestedPortal === 'sinh_vien' && hasRole('SINH_VIEN', $user)) {
    $targetUrl = appUrl('sinh_vien/index.php');
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="refresh" content="1;url=<?= e($targetUrl) ?>">
    <title>Đang tải hệ thống - Đại học Cần Thơ</title>
    <link rel="icon" type="image/svg+xml" href="https://upload.wikimedia.org/wikipedia/vi/6/6c/Logo_Dai_hoc_Can_Tho.svg">
    <style>
        * {
            box-sizing: border-box;
        }
        body {
            margin: 0;
            min-height: 100vh;
            background-color: #1652a0;
            color: #ffffff;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            font-family: 'Segoe UI', -apple-system, BlinkMacSystemFont, Roboto, sans-serif;
            overflow: hidden;
        }
        .ctu-splash {
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            animation: splashFadeIn 0.35s ease-out both;
        }
        .ctu-splash-logo {
            width: 118px;
            height: 118px;
            object-fit: contain;
            margin-bottom: 12px;
            animation: gentlePulse 1.1s ease-in-out infinite;
        }
        .ctu-splash-wordmark {
            font-size: 2.85rem;
            font-weight: 900;
            letter-spacing: 0.08em;
            line-height: 1;
            margin: 0 0 18px;
            color: #ffffff;
        }
        .ctu-loader-track {
            width: 150px;
            height: 3px;
            background-color: rgba(255, 255, 255, 0.25);
            border-radius: 3px;
            overflow: hidden;
        }
        .ctu-loader-bar {
            width: 45%;
            height: 100%;
            background-color: #ffffff;
            border-radius: 3px;
            animation: loaderSlide 0.85s ease-in-out forwards;
        }
        @keyframes splashFadeIn {
            from { opacity: 0; transform: scale(0.96); }
            to   { opacity: 1; transform: scale(1); }
        }
        @keyframes gentlePulse {
            0%, 100% { transform: scale(1); }
            50%      { transform: scale(1.035); }
        }
        @keyframes loaderSlide {
            0%   { width: 12%; }
            100% { width: 100%; }
        }
    </style>
</head>
<body>
    <div class="ctu-splash" role="status" aria-live="polite">
        <img src="https://upload.wikimedia.org/wikipedia/vi/6/6c/Logo_Dai_hoc_Can_Tho.svg"
             alt="Logo Đại học Cần Thơ"
             class="ctu-splash-logo">
        <div class="ctu-splash-wordmark">CTU</div>
        <div class="ctu-loader-track" aria-hidden="true">
            <div class="ctu-loader-bar"></div>
        </div>
    </div>

    <script>
        setTimeout(function () {
            window.location.replace(<?= json_encode($targetUrl, JSON_UNESCAPED_SLASHES) ?>);
        }, 850);
    </script>
</body>
</html>
