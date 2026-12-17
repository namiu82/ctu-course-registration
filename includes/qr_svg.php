<?php
declare(strict_types=1);

/**
 * Bộ sinh mã QR Code chuẩn ISO/IEC 18004 (Version 5 - ECC Level L, Byte mode, 37x37 modules)
 * chạy hoàn toàn offline trên PHP (không phụ thuộc API ngoài), xuất trực tiếp thẻ <svg> sắc nét.
 * Dung lượng tối đa: 106 byte UTF-8 (đủ cho toàn bộ chuỗi thanh toán học phí CTU).
 */
final class CtuOfflineQrSvg
{
    private const VERSION     = 5;
    private const SIZE        = 37; // 21 + (5 - 1) * 4
    private const DATA_CW     = 108;
    private const EC_CW       = 26;
    private const ALIGN_COORD = 30;

    /** @var int[] */
    private static array $exp = [];
    /** @var int[] */
    private static array $log = [];

    private static function initGf(): void
    {
        if (!empty(self::$exp)) {
            return;
        }
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            self::$exp[$i] = $x;
            self::$log[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11D;
            }
        }
        for ($i = 255; $i < 512; $i++) {
            self::$exp[$i] = self::$exp[$i - 255];
        }
    }

    private static function gfMul(int $a, int $b): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }
        return self::$exp[self::$log[$a] + self::$log[$b]];
    }

    /**
     * Tính 26 byte Reed-Solomon error correction cho 108 byte dữ liệu.
     * @param int[] $data
     * @return int[]
     */
    private static function computeEcc(array $data): array
    {
        self::initGf();
        // Generator polynomial g(x) = prod_{i=0..25}(x - alpha^i)
        $gen = [1];
        for ($i = 0; $i < self::EC_CW; $i++) {
            $next = array_fill(0, count($gen) + 1, 0);
            $factor = self::$exp[$i];
            for ($j = 0; $j < count($gen); $j++) {
                $next[$j]     ^= $gen[$j];
                $next[$j + 1] ^= self::gfMul($gen[$j], $factor);
            }
            $gen = $next;
        }

        $rem = array_fill(0, self::EC_CW, 0);
        foreach ($data as $byte) {
            $lead = $byte ^ array_shift($rem);
            $rem[] = 0;
            if ($lead !== 0) {
                for ($j = 0; $j < self::EC_CW; $j++) {
                    $rem[$j] ^= self::gfMul($gen[$j + 1], $lead);
                }
            }
        }
        return $rem;
    }

    /**
     * Mã hóa chuỗi thành 108 data codewords + 26 ECC codewords.
     * @return int[]
     */
    private static function encodeCodewords(string $text): array
    {
        $bytes = array_values(unpack('C*', substr($text, 0, self::DATA_CW - 2)) ?: []);
        $len   = count($bytes);

        $bits = [];
        $pushBits = function (int $val, int $cnt) use (&$bits): void {
            for ($i = $cnt - 1; $i >= 0; $i--) {
                $bits[] = ($val >> $i) & 1;
            }
        };

        // Mode indicator: Byte mode (0100) + 8-bit character count (Version 1..9)
        $pushBits(0b0100, 4);
        $pushBits($len, 8);
        foreach ($bytes as $b) {
            $pushBits($b, 8);
        }

        $maxBits = self::DATA_CW * 8;
        // Terminator (tối đa 4 bit 0)
        $term = min(4, $maxBits - count($bits));
        for ($i = 0; $i < $term; $i++) {
            $bits[] = 0;
        }
        // Pad về bội số của 8
        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }

        $data = [];
        for ($i = 0; $i < count($bits); $i += 8) {
            $val = 0;
            for ($k = 0; $k < 8; $k++) {
                $val = ($val << 1) | $bits[$i + $k];
            }
            $data[] = $val;
        }

        // Pad codewords luân phiên 0xEC, 0x11
        $pad = [0xEC, 0x11];
        $pIdx = 0;
        while (count($data) < self::DATA_CW) {
            $data[] = $pad[$pIdx % 2];
            $pIdx++;
        }

        return array_merge($data, self::computeEcc($data));
    }

    /**
     * Dựng ma trận 37x37 đã áp dụng mask tối ưu.
     * @return int[][]
     */
    public static function buildMatrix(string $text): array
    {
        $n = self::SIZE;
        $modules = array_fill(0, $n, array_fill(0, $n, 0));
        $isFunc  = array_fill(0, $n, array_fill(0, $n, false));

        $setFunc = function (int $r, int $c, int $v) use (&$modules, &$isFunc, $n): void {
            if ($r >= 0 && $r < $n && $c >= 0 && $c < $n) {
                $modules[$r][$c] = $v;
                $isFunc[$r][$c]  = true;
            }
        };

        // 1. Ba Finder patterns + Separator
        $drawFinder = function (int $cr, int $cc) use ($setFunc): void {
            for ($dr = -4; $dr <= 4; $dr++) {
                for ($dc = -4; $dc <= 4; $dc++) {
                    $dist = max(abs($dr), abs($dc));
                    $dark = ($dist !== 2 && $dist !== 4) ? 1 : 0;
                    $setFunc($cr + $dr, $cc + $dc, $dark);
                }
            }
        };
        $drawFinder(3, 3);
        $drawFinder(3, $n - 4);
        $drawFinder($n - 4, 3);

        // 2. Alignment pattern cho Version 5 tại (30, 30)
        for ($dr = -2; $dr <= 2; $dr++) {
            for ($dc = -2; $dc <= 2; $dc++) {
                $dist = max(abs($dr), abs($dc));
                $setFunc(self::ALIGN_COORD + $dr, self::ALIGN_COORD + $dc, $dist !== 1 ? 1 : 0);
            }
        }

        // 3. Timing patterns
        for ($i = 8; $i < $n - 8; $i++) {
            $bit = ($i % 2 === 0) ? 1 : 0;
            if (!$isFunc[6][$i]) {
                $setFunc(6, $i, $bit);
            }
            if (!$isFunc[$i][6]) {
                $setFunc($i, 6, $bit);
            }
        }

        // 4. Dự trữ vùng Format Info + Dark Module tại (4*V + 9, 8) = (29, 8)
        for ($i = 0; $i < 9; $i++) {
            if (!$isFunc[8][$i]) $setFunc(8, $i, 0);
            if (!$isFunc[$i][8]) $setFunc($i, 8, 0);
        }
        for ($i = 0; $i < 8; $i++) {
            $setFunc(8, $n - 1 - $i, 0);
            $setFunc($n - 1 - $i, 8, 0);
        }
        $setFunc(4 * self::VERSION + 9, 8, 1);

        // 5. Ghi luồng bit dữ liệu + ECC theo đường zigzag từ phải sang trái
        $codewords = self::encodeCodewords($text);
        $bitStream = [];
        foreach ($codewords as $cw) {
            for ($b = 7; $b >= 0; $b--) {
                $bitStream[] = ($cw >> $b) & 1;
            }
        }
        // Version 5 có 7 remainder bits = 0
        for ($i = 0; $i < 7; $i++) {
            $bitStream[] = 0;
        }

        $bitIdx = 0;
        $bitLen = count($bitStream);
        $upward = true;
        for ($right = $n - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5; // bỏ qua cột timing 6
            }
            for ($vert = 0; $vert < $n; $vert++) {
                $r = $upward ? ($n - 1 - $vert) : $vert;
                for ($j = 0; $j < 2; $j++) {
                    $c = $right - $j;
                    if (!$isFunc[$r][$c]) {
                        $modules[$r][$c] = ($bitIdx < $bitLen) ? $bitStream[$bitIdx++] : 0;
                    }
                }
            }
            $upward = !$upward;
        }

        // 6. Chọn mask pattern 0..7 có điểm phạt thấp nhất
        $bestMask = 0;
        $bestPenalty = PHP_INT_MAX;
        $bestGrid = $modules;

        for ($mask = 0; $mask < 8; $mask++) {
            $grid = self::applyMask($modules, $isFunc, $mask);
            self::writeFormatBits($grid, $mask);
            $pen = self::penaltyScore($grid);
            if ($pen < $bestPenalty) {
                $bestPenalty = $pen;
                $bestMask = $mask;
                $bestGrid = $grid;
            }
        }

        return $bestGrid;
    }

    /**
     * @param int[][] $modules
     * @param bool[][] $isFunc
     * @return int[][]
     */
    private static function applyMask(array $modules, array $isFunc, int $mask): array
    {
        $n = self::SIZE;
        $out = $modules;
        for ($r = 0; $r < $n; $r++) {
            for ($c = 0; $c < $n; $c++) {
                if ($isFunc[$r][$c]) {
                    continue;
                }
                $invert = match ($mask) {
                    0 => (($r + $c) % 2 === 0),
                    1 => ($r % 2 === 0),
                    2 => ($c % 3 === 0),
                    3 => (($r + $c) % 3 === 0),
                    4 => ((intdiv($r, 2) + intdiv($c, 3)) % 2 === 0),
                    5 => ((($r * $c) % 2) + (($r * $c) % 3) === 0),
                    6 => (((($r * $c) % 2) + (($r * $c) % 3)) % 2 === 0),
                    7 => (((($r + $c) % 2) + (($r * $c) % 3)) % 2 === 0),
                    default => false,
                };
                if ($invert) {
                    $out[$r][$c] ^= 1;
                }
            }
        }
        return $out;
    }

    /**
     * Ghi 15-bit Format Info cho ECC Level L (01) + Mask (0..7).
     * @param int[][] $grid
     */
    private static function writeFormatBits(array &$grid, int $mask): void
    {
        $n = self::SIZE;
        $data = (0b01 << 3) | $mask; // ECC-L = 01
        $rem  = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ ((($rem >> 9) & 1) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;

        // Quanh finder trên-trái
        for ($i = 0; $i <= 5; $i++) {
            $grid[8][$i] = ($bits >> (14 - $i)) & 1;
        }
        $grid[8][7] = ($bits >> 8) & 1;
        $grid[8][8] = ($bits >> 7) & 1;
        $grid[7][8] = ($bits >> 6) & 1;
        for ($i = 0; $i <= 5; $i++) {
            $grid[5 - $i][8] = ($bits >> (5 - $i)) & 1;
        }

        // Cạnh dưới-trái và trên-phải
        for ($i = 0; $i < 7; $i++) {
            $grid[$n - 1 - $i][8] = ($bits >> (14 - $i)) & 1;
        }
        for ($i = 0; $i < 8; $i++) {
            $grid[8][$n - 8 + $i] = ($bits >> (7 - $i)) & 1;
        }
    }

    /**
     * @param int[][] $g
     */
    private static function penaltyScore(array $g): int
    {
        $n = self::SIZE;
        $score = 0;
        // Rule 1: chuỗi liên tiếp >= 5 ô cùng màu theo hàng/cột
        for ($r = 0; $r < $n; $r++) {
            $runR = 1;
            $runC = 1;
            for ($c = 1; $c < $n; $c++) {
                if ($g[$r][$c] === $g[$r][$c - 1]) {
                    $runR++;
                } else {
                    if ($runR >= 5) $score += 3 + ($runR - 5);
                    $runR = 1;
                }
                if ($g[$c][$r] === $g[$c - 1][$r]) {
                    $runC++;
                } else {
                    if ($runC >= 5) $score += 3 + ($runC - 5);
                    $runC = 1;
                }
            }
            if ($runR >= 5) $score += 3 + ($runR - 5);
            if ($runC >= 5) $score += 3 + ($runC - 5);
        }
        // Rule 2: khối 2x2 cùng màu
        for ($r = 0; $r < $n - 1; $r++) {
            for ($c = 0; $c < $n - 1; $c++) {
                $v = $g[$r][$c];
                if ($v === $g[$r][$c + 1] && $v === $g[$r + 1][$c] && $v === $g[$r + 1][$c + 1]) {
                    $score += 3;
                }
            }
        }
        // Rule 4: tỷ lệ ô tối gần 50%
        $dark = 0;
        for ($r = 0; $r < $n; $r++) {
            for ($c = 0; $c < $n; $c++) {
                $dark += $g[$r][$c];
            }
        }
        $k = intdiv(abs($dark * 20 - $n * $n * 10), $n * $n);
        $score += $k * 10;
        return $score;
    }

    /**
     * Xuất trực tiếp thẻ <svg> có quiet zone 4 module chuẩn quét QR.
     */
    public static function renderSvg(string $text, int $pixelSize = 216, string $darkColor = '#0c2340'): string
    {
        $grid  = self::buildMatrix($text);
        $n     = self::SIZE;
        $quiet = 4;
        $vb    = $n + $quiet * 2;

        $path = [];
        for ($r = 0; $r < $n; $r++) {
            for ($c = 0; $c < $n; $c++) {
                if ($grid[$r][$c] === 1) {
                    $x = $c + $quiet;
                    $y = $r + $quiet;
                    $path[] = "M{$x} {$y}h1v1h-1z";
                }
            }
        }
        $d = implode('', $path);

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $vb . ' ' . $vb . '"'
            . ' width="' . $pixelSize . '" height="' . $pixelSize . '"'
            . ' role="img" aria-label="Mã QR thanh toán học phí Đại học Cần Thơ"'
            . ' style="display:block;max-width:100%;height:auto;shape-rendering:crispEdges;">'
            . '<rect width="' . $vb . '" height="' . $vb . '" fill="#ffffff"/>'
            . '<path d="' . $d . '" fill="' . htmlspecialchars($darkColor, ENT_QUOTES, 'UTF-8') . '"/>'
            . '</svg>';
    }
}
