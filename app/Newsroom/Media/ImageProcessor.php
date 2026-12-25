<?php

declare(strict_types=1);

namespace App\Newsroom\Media;

use GdImage;

/**
 * Traitement des images avec GD (T036) : contrôle du format par le contenu, orientation
 * appliquée, réencodage (ce qui retire toutes les métadonnées, position comprise),
 * recadrage et tailles WebP.
 */
final class ImageProcessor
{
    public const MAX_PIXELS = 24_000_000;
    public const MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** Type réel d'après le contenu du fichier, ou null si ce n'est pas une image acceptée. */
    public function detect(string $path): ?string
    {
        $info = @getimagesize($path);
        if ($info === false || !isset(self::MIMES[$info['mime']])) {
            return null;
        }
        $magic = (string) file_get_contents($path, false, null, 0, 12);
        $ok = match ($info['mime']) {
            'image/jpeg' => str_starts_with($magic, "\xFF\xD8\xFF"),
            'image/png' => str_starts_with($magic, "\x89PNG\r\n\x1A\n"),
            'image/webp' => str_starts_with($magic, 'RIFF') && substr($magic, 8, 4) === 'WEBP',
        };

        return $ok ? $info['mime'] : null;
    }

    /** @return array{0: int, 1: int} largeur et hauteur brutes */
    public function size(string $path): array
    {
        $info = getimagesize($path);

        return [(int) $info[0], (int) $info[1]];
    }

    /** Charge l'image et la remet droite selon son orientation EXIF. */
    public function load(string $path, string $mime): GdImage
    {
        $this->memory();
        $image = match ($mime) {
            'image/jpeg' => imagecreatefromjpeg($path),
            'image/png' => imagecreatefrompng($path),
            'image/webp' => imagecreatefromwebp($path),
        };
        if (!$image instanceof GdImage) {
            throw new \RuntimeException('Image illisible.');
        }
        if ($mime === 'image/jpeg') {
            $image = $this->orient($image, self::jpegOrientation((string) file_get_contents($path, false, null, 0, 131072)));
        }
        imagepalettetotruecolor($image);
        imagealphablending($image, true);
        imagesavealpha($image, true);

        return $image;
    }

    /** Enregistre l'original nettoyé (sans métadonnées) dans son format. */
    public function saveOriginal(GdImage $image, string $mime, string $path): void
    {
        $this->dir($path);
        match ($mime) {
            'image/jpeg' => imagejpeg($image, $path, 92),
            'image/png' => imagepng($image, $path, 6),
            'image/webp' => imagewebp($image, $path, 90),
        };
    }

    /**
     * Découpe la zone de recadrage (fractions de l'image).
     *
     * @param array{x: float, y: float, w: float, h: float}|null $crop
     */
    public function crop(GdImage $image, ?array $crop): GdImage
    {
        if ($crop === null) {
            return $image;
        }
        $w = imagesx($image);
        $h = imagesy($image);
        $rect = [
            'x' => (int) round($crop['x'] * $w),
            'y' => (int) round($crop['y'] * $h),
            'width' => max(1, (int) round($crop['w'] * $w)),
            'height' => max(1, (int) round($crop['h'] * $h)),
        ];
        $out = imagecrop($image, $rect);

        return $out instanceof GdImage ? $out : $image;
    }

    /**
     * Tailles WebP : une par largeur demandée, sans jamais agrandir.
     *
     * @param list<int> $widths
     * @return list<array{width: int, height: int, bytes: int, file: string}>
     */
    public function variants(GdImage $image, array $widths, string $pathPattern): array
    {
        $w = imagesx($image);
        $h = imagesy($image);
        $targets = array_values(array_unique(array_map(fn ($t) => min($t, $w), $widths)));
        $out = [];
        foreach ($targets as $target) {
            $height = max(1, (int) round($h * $target / $w));
            $resized = $target === $w ? $image : imagescale($image, $target, $height, IMG_BICUBIC);
            $file = str_replace('{w}', (string) $target, $pathPattern);
            $this->dir($file);
            imagewebp($resized, $file, $target <= 160 ? 70 : 78);
            $out[] = ['width' => $target, 'height' => $height, 'bytes' => (int) filesize($file), 'file' => $file];
        }

        return $out;
    }

    /**
     * Zone de recadrage d'un format donné (« 16:9 », « 3:2 », « 1:1 », « 4:5 ») autour d'un point.
     *
     * @return array{x: float, y: float, w: float, h: float}|null
     */
    public static function cropFor(int $width, int $height, string $ratio, float $fx, float $fy): ?array
    {
        if (!preg_match('/^(\d{1,2}):(\d{1,2})$/', $ratio, $m) || (int) $m[1] === 0 || (int) $m[2] === 0) {
            return null;
        }
        $target = (int) $m[1] / (int) $m[2];
        $current = $width / $height;
        if ($current > $target) {
            $w = $target / $current;
            $h = 1.0;
        } else {
            $w = 1.0;
            $h = $current / $target;
        }
        $fx = max(0.0, min(1.0, $fx));
        $fy = max(0.0, min(1.0, $fy));
        $x = max(0.0, min(1.0 - $w, $fx - $w / 2));
        $y = max(0.0, min(1.0 - $h, $fy - $h / 2));

        return ['x' => round($x, 4), 'y' => round($y, 4), 'w' => round($w, 4), 'h' => round($h, 4)];
    }

    /** Lit l'orientation EXIF d'un JPEG sans l'extension exif (souvent absente des hébergements mutualisés). */
    public static function jpegOrientation(string $bytes): int
    {
        $offset = 2;
        $length = strlen($bytes);
        while ($offset + 4 <= $length && $bytes[$offset] === "\xFF") {
            $marker = ord($bytes[$offset + 1]);
            $size = unpack('n', substr($bytes, $offset + 2, 2))[1];
            if ($marker === 0xE1 && substr($bytes, $offset + 4, 6) === "Exif\0\0") {
                $tiff = substr($bytes, $offset + 10, $size - 8);
                $le = substr($tiff, 0, 2) === 'II';
                $u16 = fn (string $s) => unpack($le ? 'v' : 'n', $s)[1];
                $u32 = fn (string $s) => unpack($le ? 'V' : 'N', $s)[1];
                if (strlen($tiff) < 8) {
                    return 1;
                }
                $ifd = $u32(substr($tiff, 4, 4));
                if ($ifd + 2 > strlen($tiff)) {
                    return 1;
                }
                $count = $u16(substr($tiff, $ifd, 2));
                for ($i = 0; $i < $count; $i++) {
                    $entry = $ifd + 2 + $i * 12;
                    if ($entry + 12 > strlen($tiff)) {
                        break;
                    }
                    if ($u16(substr($tiff, $entry, 2)) === 0x0112) {
                        $value = $u16(substr($tiff, $entry + 8, 2));

                        return $value >= 1 && $value <= 8 ? $value : 1;
                    }
                }

                return 1;
            }
            if ($marker === 0xDA) {
                break; // début des données de l'image
            }
            $offset += 2 + $size;
        }

        return 1;
    }

    private function orient(GdImage $image, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }
        $angle = match ($orientation) {
            3, 4 => 180,
            5, 6 => 270, // imagerotate tourne dans le sens inverse des aiguilles
            7, 8 => 90,
            default => 0,
        };

        return $angle ? (imagerotate($image, $angle, 0) ?: $image) : $image;
    }

    private function memory(): void
    {
        $limit = ini_get('memory_limit');
        if ($limit !== false && $limit !== '-1' && (int) $limit > 0 && (int) $limit < 256) {
            @ini_set('memory_limit', '256M');
        }
    }

    private function dir(string $file): void
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Dossier impossible à créer : $dir");
        }
    }
}
