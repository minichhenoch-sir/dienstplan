<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

/** App-Symbol (PNG) in der Farbe der Nextcloud, mit GD gezeichnet. */
class IconService {
    public static function rgb(string $hex): array {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
            $hex = '0082c9';
        }
        return array_map('hexdec', str_split($hex, 2));
    }

    public static function light(array $rgb): bool {
        return (0.299 * $rgb[0] + 0.587 * $rgb[1] + 0.114 * $rgb[2]) / 255 > 0.6;
    }

    /**
     * @param string $kind any = abgerundet mit Rand, maskable/apple = vollflächig
     */
    public function png(int $size, string $kind, string $color): ?string {
        if (!function_exists('imagecreatetruecolor')) {
            return null;
        }
        $f = 4; // größer zeichnen, dann verkleinern = glatte Kanten
        $S = $size * $f;
        $im = imagecreatetruecolor($S, $S);
        imagesavealpha($im, true);
        imagealphablending($im, false);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
        imagealphablending($im, true);
        $bgRgb = self::rgb($color);
        $bg = imagecolorallocate($im, ...$bgRgb);
        $fgRgb = self::light($bgRgb) ? [17, 24, 39] : [255, 255, 255];
        $fg = imagecolorallocate($im, ...$fgRgb);
        $fgSoft = imagecolorallocatealpha($im, $fgRgb[0], $fgRgb[1], $fgRgb[2], 45);

        if ($kind === 'any') {
            $this->roundRect($im, 0, 0, $S - 1, $S - 1, (int)($S * 0.22), $bg);
            $area = 0.70;
        } else {
            imagefilledrectangle($im, 0, 0, $S, $S, $bg);
            $area = $kind === 'maskable' ? 0.56 : 0.66;
        }
        $s = $S * $area;
        $o = ($S - $s) / 2;
        $X = fn ($v) => (int)round($o + $s * $v);
        // Kalenderblatt mit Ringen und Haken
        $this->roundRect($im, $X(0.06), $X(0.14), $X(0.94), $X(0.94), (int)($s * 0.13), $fg);
        imagefilledrectangle($im, $X(0.06), $X(0.36), $X(0.94), $X(0.40), $bg);
        foreach ([0.28, 0.72] as $rx) {
            $this->roundRect($im, $X($rx - 0.05), $X(0.02), $X($rx + 0.05), $X(0.24), (int)($s * 0.05), $fg);
        }
        $pts = [[0.30, 0.65], [0.45, 0.80], [0.72, 0.52]];
        $w = $s * 0.0425;
        for ($i = 0; $i < 2; $i++) {
            // Strich als Viereck senkrecht zur Richtung (GD-Linien sind bei Schräge ungenau)
            [$x1, $y1, $x2, $y2] = [$o + $s * $pts[$i][0], $o + $s * $pts[$i][1], $o + $s * $pts[$i + 1][0], $o + $s * $pts[$i + 1][1]];
            $len = hypot($x2 - $x1, $y2 - $y1);
            $nx = -($y2 - $y1) / $len * $w;
            $ny = ($x2 - $x1) / $len * $w;
            $poly = [(int)($x1 + $nx), (int)($y1 + $ny), (int)($x2 + $nx), (int)($y2 + $ny), (int)($x2 - $nx), (int)($y2 - $ny), (int)($x1 - $nx), (int)($y1 - $ny)];
            PHP_VERSION_ID >= 80100 ? imagefilledpolygon($im, $poly, $bg) : imagefilledpolygon($im, $poly, 4, $bg);
        }
        foreach ($pts as [$px, $py]) {
            imagefilledellipse($im, $X($px), $X($py), (int)($s * 0.085), (int)($s * 0.085), $bg);
        }

        $out = imagecreatetruecolor($size, $size);
        imagesavealpha($out, true);
        imagealphablending($out, false);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled($out, $im, 0, 0, 0, 0, $size, $size, $S, $S);
        ob_start();
        imagepng($out);
        $png = (string)ob_get_clean();
        imagedestroy($im);
        imagedestroy($out);
        return $png;
    }

    private function roundRect($im, int $x1, int $y1, int $x2, int $y2, int $r, int $col): void {
        $r = max(0, min($r, (int)(($x2 - $x1) / 2), (int)(($y2 - $y1) / 2)));
        imagefilledrectangle($im, $x1 + $r, $y1, $x2 - $r, $y2, $col);
        imagefilledrectangle($im, $x1, $y1 + $r, $x2, $y2 - $r, $col);
        if ($r > 0) {
            foreach ([[$x1 + $r, $y1 + $r], [$x2 - $r, $y1 + $r], [$x1 + $r, $y2 - $r], [$x2 - $r, $y2 - $r]] as [$cx, $cy]) {
                imagefilledellipse($im, $cx, $cy, $r * 2, $r * 2, $col);
            }
        }
    }
}
