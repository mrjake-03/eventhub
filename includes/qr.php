<?php
declare(strict_types=1);

/**
 * Pure-PHP, zero-dependency ISO/IEC 18004 QR Code SVG generator.
 * Supports Byte mode with Error Correction Level M for Versions 1 to 3 (up to 42 bytes).
 * Works completely offline on XAMPP without GD or external packages.
 */
final class QrSvg
{
    // [version => [size, dataBytes, ecBytes, remainderBits, alignCenter]]
    private const SPECS = [
        1 => [21, 16, 10, 0, null],
        2 => [25, 28, 16, 7, 18],
        3 => [29, 44, 26, 7, 22],
    ];

    public static function render(string $text, int $pixelSize = 184, int $quiet = 4): string
    {
        $matrix = self::encode($text);
        $count = count($matrix);
        $total = $count + $quiet * 2;

        $paths = [];
        for ($r = 0; $r < $count; $r++) {
            for ($c = 0; $c < $count; $c++) {
                if ($matrix[$r][$c]) {
                    $x = $c + $quiet;
                    $y = $r + $quiet;
                    $paths[] = "M{$x},{$y}h1v1h-1z";
                }
            }
        }

        $d = implode('', $paths);
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $total . ' ' . $total . '" '
             . 'width="' . $pixelSize . '" height="' . $pixelSize . '" shape-rendering="crispEdges" '
             . 'role="img" aria-label="QR Code for ' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '">'
             . '<rect width="' . $total . '" height="' . $total . '" fill="#FFFFFF"/>'
             . '<path d="' . $d . '" fill="#000000"/>'
             . '</svg>';
    }

    /**
     * Generates a standard binary PNG image (8-bit grayscale, black on white) in pure PHP.
     * Requires only PHP's built-in zlib extension (no GD needed).
     */
    public static function renderPng(string $text, int $scale = 8, int $quiet = 4): string
    {
        $matrix = self::encode($text);
        $count  = count($matrix);
        $size   = ($count + $quiet * 2) * $scale;

        $whiteRow = str_repeat("\xFF", $size);
        $raw = '';
        for ($y = 0; $y < $size; $y++) {
            $raw .= "\x00"; // PNG filter type 0 (None)
            $mr = intdiv($y, $scale) - $quiet;
            if ($mr < 0 || $mr >= $count) {
                $raw .= $whiteRow;
                continue;
            }
            $rowPixels = '';
            for ($c = -$quiet; $c < $count + $quiet; $c++) {
                $isDark = ($c >= 0 && $c < $count && $matrix[$mr][$c]);
                $rowPixels .= str_repeat($isDark ? "\x00" : "\xFF", $scale);
            }
            $raw .= $rowPixels;
        }

        $ihdrData = pack('NNCCCCC', $size, $size, 8, 0, 0, 0, 0);
        $idatData = gzcompress($raw, 9);
        if ($idatData === false) {
            throw new RuntimeException('Failed to compress QR PNG data.');
        }

        $makeChunk = static function (string $type, string $data): string {
            return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data) & 0xFFFFFFFF);
        };

        return "\x89PNG\r\n\x1a\n"
             . $makeChunk('IHDR', $ihdrData)
             . $makeChunk('IDAT', $idatData)
             . $makeChunk('IEND', '');
    }

    /**
     * @return bool[][]
     */
    public static function encode(string $text): array
    {
        $bytes = array_values(unpack('C*', $text) ?: []);
        $len = count($bytes);

        $version = 0;
        foreach (self::SPECS as $v => [, $dataBytes]) {
            if ($len + 2 <= $dataBytes) {
                $version = $v;
                break;
            }
        }
        if ($version === 0) {
            throw new InvalidArgumentException('QR payload exceeds supported length (42 bytes).');
        }

        [$size, $dataBytes, $ecBytes, $remainderBits, $alignCenter] = self::SPECS[$version];

        // 1. Build bit stream: Mode 0100 (Byte), 8-bit length, data bytes, terminator
        $bits = '0100' . str_pad(decbin($len), 8, '0', STR_PAD_LEFT);
        foreach ($bytes as $b) {
            $bits .= str_pad(decbin($b), 8, '0', STR_PAD_LEFT);
        }
        $maxBits = $dataBytes * 8;
        $bits .= str_repeat('0', min(4, $maxBits - strlen($bits)));
        $rem = strlen($bits) % 8;
        if ($rem !== 0) {
            $bits .= str_repeat('0', 8 - $rem);
        }

        $data = [];
        for ($i = 0; $i < strlen($bits); $i += 8) {
            $data[] = bindec(substr($bits, $i, 8));
        }
        $pads = [0xEC, 0x11];
        $pIdx = 0;
        while (count($data) < $dataBytes) {
            $data[] = $pads[$pIdx % 2];
            $pIdx++;
        }

        // 2. Compute Reed-Solomon EC bytes over GF(256) (poly 0x11D)
        $ec = self::rsEncode($data, $ecBytes);
        $codewords = array_merge($data, $ec);

        $finalBits = '';
        foreach ($codewords as $cw) {
            $finalBits .= str_pad(decbin($cw), 8, '0', STR_PAD_LEFT);
        }
        $finalBits .= str_repeat('0', $remainderBits);

        // 3. Place function patterns
        $modules = array_fill(0, $size, array_fill(0, $size, null));
        $isFunc  = array_fill(0, $size, array_fill(0, $size, false));

        self::placeFinder($modules, $isFunc, 0, 0, $size);
        self::placeFinder($modules, $isFunc, 0, $size - 7, $size);
        self::placeFinder($modules, $isFunc, $size - 7, 0, $size);

        // Timing patterns
        for ($i = 8; $i < $size - 8; $i++) {
            $val = ($i % 2 === 0);
            $modules[6][$i] = $val;
            $isFunc[6][$i] = true;
            $modules[$i][6] = $val;
            $isFunc[$i][6] = true;
        }

        // Alignment pattern (v2, v3)
        if ($alignCenter !== null) {
            self::placeAlignment($modules, $isFunc, $alignCenter, $alignCenter);
        }

        // Dark module
        $modules[$size - 8][8] = true;
        $isFunc[$size - 8][8] = true;

        // Reserve format info areas
        for ($i = 0; $i < 9; $i++) {
            if ($i !== 6) {
                $isFunc[8][$i] = true;
                $isFunc[$i][8] = true;
            }
        }
        for ($i = $size - 8; $i < $size; $i++) {
            $isFunc[8][$i] = true;
            if ($i >= $size - 7) {
                $isFunc[$i][8] = true;
            }
        }

        // 4. Zig-zag data placement
        $bitIdx = 0;
        $bitLen = strlen($finalBits);
        $upward = true;
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $size; $vert++) {
                $r = $upward ? ($size - 1 - $vert) : $vert;
                for ($j = 0; $j < 2; $j++) {
                    $c = $right - $j;
                    if (!$isFunc[$r][$c]) {
                        $modules[$r][$c] = ($bitIdx < $bitLen) ? ($finalBits[$bitIdx] === '1') : false;
                        $bitIdx++;
                    }
                }
            }
            $upward = !$upward;
        }

        // 5. Evaluate all 8 masks and pick lowest penalty
        $bestMask = 0;
        $bestPenalty = PHP_INT_MAX;
        $bestMatrix = [];
        for ($mask = 0; $mask < 8; $mask++) {
            $candidate = $modules;
            for ($r = 0; $r < $size; $r++) {
                for ($c = 0; $c < $size; $c++) {
                    if (!$isFunc[$r][$c] && self::maskBit($mask, $r, $c)) {
                        $candidate[$r][$c] = !$candidate[$r][$c];
                    }
                }
            }
            self::placeFormatInfo($candidate, $size, $mask);
            $penalty = self::penaltyScore($candidate, $size);
            if ($penalty < $bestPenalty) {
                $bestPenalty = $penalty;
                $bestMask = $mask;
                $bestMatrix = $candidate;
            }
        }

        return $bestMatrix;
    }

    private static function placeFinder(array &$m, array &$f, int $row, int $col, int $size): void
    {
        for ($dr = -1; $dr <= 7; $dr++) {
            for ($dc = -1; $dc <= 7; $dc++) {
                $r = $row + $dr;
                $c = $col + $dc;
                if ($r < 0 || $r >= $size || $c < 0 || $c >= $size) {
                    continue;
                }
                $inOuter = ($dr >= 0 && $dr <= 6 && $dc >= 0 && $dc <= 6);
                $isDark = $inOuter && (
                    $dr === 0 || $dr === 6 || $dc === 0 || $dc === 6 ||
                    ($dr >= 2 && $dr <= 4 && $dc >= 2 && $dc <= 4)
                );
                $m[$r][$c] = $isDark;
                $f[$r][$c] = true;
            }
        }
    }

    private static function placeAlignment(array &$m, array &$f, int $centerR, int $centerC): void
    {
        for ($dr = -2; $dr <= 2; $dr++) {
            for ($dc = -2; $dc <= 2; $dc++) {
                $dist = max(abs($dr), abs($dc));
                $m[$centerR + $dr][$centerC + $dc] = ($dist !== 1);
                $f[$centerR + $dr][$centerC + $dc] = true;
            }
        }
    }

    private static function placeFormatInfo(array &$m, int $size, int $mask): void
    {
        // ECC Level M indicator = 00
        $data = (0b00 << 3) | $mask;
        $rem = $data << 10;
        for ($i = 14; $i >= 10; $i--) {
            if (($rem >> $i) & 1) {
                $rem ^= (0x537 << ($i - 10));
            }
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;

        $getBit = static fn(int $idx): bool => (($bits >> $idx) & 1) === 1;

        // First copy (around top-left finder)
        for ($i = 0; $i <= 5; $i++) {
            $m[8][$i] = $getBit(14 - $i);
        }
        $m[8][7] = $getBit(8);
        $m[8][8] = $getBit(7);
        $m[7][8] = $getBit(6);
        for ($i = 0; $i <= 5; $i++) {
            $m[5 - $i][8] = $getBit(5 - $i);
        }

        // Second copy (bottom-left and top-right)
        for ($i = 0; $i <= 6; $i++) {
            $m[$size - 1 - $i][8] = $getBit(14 - $i);
        }
        for ($i = 0; $i <= 7; $i++) {
            $m[8][$size - 8 + $i] = $getBit(7 - $i);
        }
    }

    private static function maskBit(int $mask, int $r, int $c): bool
    {
        return match ($mask) {
            0 => ($r + $c) % 2 === 0,
            1 => $r % 2 === 0,
            2 => $c % 3 === 0,
            3 => ($r + $c) % 3 === 0,
            4 => (intdiv($r, 2) + intdiv($c, 3)) % 2 === 0,
            5 => (($r * $c) % 2) + (($r * $c) % 3) === 0,
            6 => ((($r * $c) % 2) + (($r * $c) % 3)) % 2 === 0,
            7 => ((($r + $c) % 2) + (($r * $c) % 3)) % 2 === 0,
            default => false,
        };
    }

    private static function penaltyScore(array $m, int $size): int
    {
        $score = 0;
        // Rule 1: adjacent same-color runs in rows and columns
        for ($r = 0; $r < $size; $r++) {
            $run = 1;
            for ($c = 1; $c < $size; $c++) {
                if ($m[$r][$c] === $m[$r][$c - 1]) {
                    $run++;
                } else {
                    if ($run >= 5) {
                        $score += $run - 2;
                    }
                    $run = 1;
                }
            }
            if ($run >= 5) {
                $score += $run - 2;
            }
        }
        for ($c = 0; $c < $size; $c++) {
            $run = 1;
            for ($r = 1; $r < $size; $r++) {
                if ($m[$r][$c] === $m[$r - 1][$c]) {
                    $run++;
                } else {
                    if ($run >= 5) {
                        $score += $run - 2;
                    }
                    $run = 1;
                }
            }
            if ($run >= 5) {
                $score += $run - 2;
            }
        }
        // Rule 2: 2x2 blocks
        for ($r = 0; $r < $size - 1; $r++) {
            for ($c = 0; $c < $size - 1; $c++) {
                $v = $m[$r][$c];
                if ($v === $m[$r][$c + 1] && $v === $m[$r + 1][$c] && $v === $m[$r + 1][$c + 1]) {
                    $score += 3;
                }
            }
        }
        return $score;
    }

    /**
     * @param int[] $data
     * @return int[]
     */
    private static function rsEncode(array $data, int $ecCount): array
    {
        // Build generator polynomial
        $gen = [1];
        for ($i = 0; $i < $ecCount; $i++) {
            $root = self::gfPow(2, $i);
            $next = array_fill(0, count($gen) + 1, 0);
            foreach ($gen as $j => $coef) {
                $next[$j] ^= $coef;
                $next[$j + 1] ^= self::gfMul($coef, $root);
            }
            $gen = $next;
        }

        $result = array_fill(0, $ecCount, 0);
        foreach ($data as $byte) {
            $factor = $byte ^ $result[0];
            array_shift($result);
            $result[] = 0;
            if ($factor !== 0) {
                for ($i = 0; $i < $ecCount; $i++) {
                    $result[$i] ^= self::gfMul($gen[$i + 1], $factor);
                }
            }
        }
        return $result;
    }

    private static function gfMul(int $a, int $b): int
    {
        $res = 0;
        for ($i = 0; $i < 8; $i++) {
            if (($b & 1) !== 0) {
                $res ^= $a;
            }
            $hi = ($a & 0x80) !== 0;
            $a = ($a << 1) & 0xFF;
            if ($hi) {
                $a ^= 0x1D;
            }
            $b >>= 1;
        }
        return $res;
    }

    private static function gfPow(int $base, int $exp): int
    {
        $res = 1;
        for ($i = 0; $i < $exp; $i++) {
            $res = self::gfMul($res, $base);
        }
        return $res;
    }
}
