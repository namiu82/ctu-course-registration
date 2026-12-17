<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Bỏ các ký tự dễ nhầm lẫn (0, O, 1, I)
$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
$code = '';
$maxIdx = strlen($alphabet) - 1;
for ($i = 0; $i < 5; $i++) {
    $code .= $alphabet[random_int(0, $maxIdx)];
}

$_SESSION['captcha_code'] = $code;

header('Content-Type: image/svg+xml; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

$width = 132;
$height = 42;
$colors = ['#0c52a0', '#083d7a', '#1e3a5f', '#24527a', '#0f4c81'];

$noiseLines = '';
for ($i = 0; $i < 5; $i++) {
    $x1 = random_int(0, 30);
    $y1 = random_int(4, $height - 4);
    $x2 = random_int($width - 30, $width);
    $y2 = random_int(4, $height - 4);
    $cx = random_int(35, $width - 35);
    $cy = random_int(0, $height);
    $opacity = number_format(random_int(18, 35) / 100, 2);
    $noiseLines .= "<path d=\"M {$x1} {$y1} Q {$cx} {$cy} {$x2} {$y2}\" stroke=\"#6c8eb5\" stroke-width=\"1.2\" fill=\"none\" opacity=\"{$opacity}\"/>";
}

$noiseDots = '';
for ($i = 0; $i < 28; $i++) {
    $cx = random_int(3, $width - 3);
    $cy = random_int(3, $height - 3);
    $r = number_format(random_int(7, 15) / 10, 1);
    $opacity = number_format(random_int(15, 35) / 100, 2);
    $noiseDots .= "<circle cx=\"{$cx}\" cy=\"{$cy}\" r=\"{$r}\" fill=\"#5c7fa8\" opacity=\"{$opacity}\"/>";
}

$charsSvg = '';
for ($i = 0; $i < 5; $i++) {
    $ch = htmlspecialchars($code[$i], ENT_QUOTES, 'UTF-8');
    $x = 16 + $i * 22 + random_int(-2, 2);
    $y = 29 + random_int(-3, 3);
    $rot = random_int(-14, 14);
    $color = $colors[random_int(0, count($colors) - 1)];
    $size = random_int(21, 24);
    $charsSvg .= "<text x=\"{$x}\" y=\"{$y}\" font-family=\"Consolas, 'Courier New', monospace\" font-size=\"{$size}\" font-weight=\"700\" fill=\"{$color}\" transform=\"rotate({$rot} {$x} {$y})\">{$ch}</text>";
}

echo <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="{$width}" height="{$height}" viewBox="0 0 {$width} {$height}">
    <rect width="100%" height="100%" rx="4" fill="#eef4fb"/>
    <rect x="0.5" y="0.5" width="131" height="41" rx="4" fill="none" stroke="#c8d8ea"/>
    {$noiseLines}
    {$noiseDots}
    {$charsSvg}
</svg>
SVG;
