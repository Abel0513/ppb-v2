<?php

namespace App\Services\Ppb\Labor;

use GdImage;
use Illuminate\Http\UploadedFile;
use RuntimeException;

final class LaborIdStamp
{
    private const MAX_BYTES = 5 * 1024 * 1024;
    private const MAX_PIXELS = 32_000_000;

    /** Decode, orient and re-encode in memory. Never persist the uploaded bytes. */
    public function render(UploadedFile $file, string $side): string
    {
        [$w, $h, $type] = getimagesize($file->getPathname());
        if ($w * $h > self::MAX_PIXELS || !in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            throw new RuntimeException('Unsupported image dimensions or format');
        }
        $jpeg = $type === IMAGETYPE_JPEG;
        $image = $jpeg ? imagecreatefromjpeg($file->getPathname()) : imagecreatefrompng($file->getPathname());
        if (!$image || !imagepalettetotruecolor($image)) throw new RuntimeException('Invalid image');
        $orientation = LaborImageOrientation::read($file->getContent());
        if ($orientation !== 1) {
            if (in_array($orientation, [2, 5, 7], true)) imageflip($image, IMG_FLIP_HORIZONTAL);
            if ($orientation === 4) imageflip($image, IMG_FLIP_VERTICAL);
            $angle = match ($orientation) { 3 => 180, 5, 8 => 90, 6, 7 => -90, default => 0 };
            if ($angle) $image = imagerotate($image, $angle, imagecolorallocatealpha($image, 0, 0, 0, 127));
        }
        $w = imagesx($image);
        $h = imagesy($image);
        if ($w < 1200) {
            $height = (int) round($h * 1200 / $w);
            if ($height * 1200 > self::MAX_PIXELS) throw new RuntimeException('Image too tall');
            $scaled = imagecreatetruecolor(1200, $height);
            imagealphablending($scaled, false);
            if (!imagecopyresampled($scaled, $image, 0, 0, 0, 0, 1200, $height, $w, $h)) {
                throw new RuntimeException('Image resize failed');
            }
            $image = $scaled;
            $w = 1200;
            $h = $height;
        }

        // Centre over the portrait (front) or right of the family fields (back).
        // Keep the entire frame within the safe zone even for unusual crops.
        $standard = $w / $h >= 1.45 && $w / $h <= 1.75;
        $front = $side === 'front';
        $sw = (int) floor($w * ($standard ? 0.42 : 0.34));
        $sh = min((int) round($sw / 4), (int) floor($h * ($front ? 0.46 : 0.38)));
        if ($sh < 86) throw new RuntimeException('Image too shallow for a legible stamp');
        $x = (int) round($w * ($front ? 0.75 : 0.74) - $sw / 2);
        $y = (int) round($h * ($front ? 0.42 : 0.25) - $sh / 2);
        imagealphablending($image, true);
        imagesavealpha($image, true);
        $stamp = $this->stamp();
        if (!imagecopyresampled($image, $stamp, $x, $y, 0, 0, $sw, $sh, imagesx($stamp), imagesy($stamp))) {
            throw new RuntimeException('Stamp failed');
        }

        if (!$jpeg) {
            $bytes = $this->encode($image, null);
            if (strlen($bytes) <= self::MAX_BYTES) return $bytes;
            unset($bytes);
            // JPEG has no alpha. Flatten transparent areas onto paper white.
            $paper = imagecreatetruecolor($w, $h);
            imagefill($paper, 0, 0, 0xffffff);
            imagecopy($paper, $image, 0, 0, 0, 0, $w, $h);
            $image = $paper;
        }
        foreach ([94, 87, 78, 65, 50, 35, 20, 10] as $quality) {
            $bytes = $this->encode($image, $quality);
            if (strlen($bytes) <= self::MAX_BYTES) return $bytes;
            unset($bytes);
        }
        throw new RuntimeException('Stamped image exceeds 5 MiB');
    }

    private function encode(GdImage $image, ?int $quality): string
    {
        ob_start();
        try {
            $ok = $quality === null ? imagepng($image) : imagejpeg($image, null, $quality);
            $bytes = ob_get_contents();
            if (!$ok || !$bytes) throw new RuntimeException('Encoding failed');
            return $bytes;
        } finally {
            ob_end_clean();
        }
    }

    private function stamp(): GdImage
    {
        // Sun-ExtA is shipped with the existing mpdf/mpdf dependency.
        $font = base_path('vendor/mpdf/mpdf/ttfonts/Sun-ExtA.ttf');
        $stamp = imagecreatetruecolor(1024, 256);
        imagealphablending($stamp, false);
        $clear = imagecolorallocatealpha($stamp, 255, 255, 255, 127);
        imagefill($stamp, 0, 0, $clear);
        $red = imagecolorallocatealpha($stamp, 208, 2, 27, 38); // ~70% opacity
        // Two filled rounded rectangles keep corners as thick as the sides.
        foreach ([[0,$red],[14,$clear]] as [$inset,$color]) {
            $diameter = 2 * (36 - $inset);
            imagefilledrectangle($stamp, 36, $inset, 987, 255-$inset, $color);
            imagefilledrectangle($stamp, $inset, 36, 1023-$inset, 219, $color);
            foreach ([36,987] as $cx) foreach ([36,219] as $cy) {
                imagefilledellipse($stamp, $cx, $cy, $diameter, $diameter, $color);
            }
        }
        // Build the bold glyphs on a mask so overlapping strokes do not darken
        // the stamp or erase each other's antialiased edges.
        $mask = imagecreatetruecolor(1024, 256);
        $ink = imagecolorallocate($mask, 255, 255, 255);
        foreach ([['勞保專用章', 82, 80], ['僅供申報使用，其他用途無效', 53, 192]] as [$text,$size,$centre]) {
            $box = imagettfbbox($size, 0, $font, $text);
            if (!$box) throw new RuntimeException('Stamp font unavailable');
            $x = (int) ((1024-$box[2]-$box[0])/2);
            $y = (int) ($centre-($box[1]+$box[7])/2);
            foreach ([[0,0],[2,0],[-2,0],[0,2],[0,-2]] as [$dx,$dy]) {
                if (!imagettftext($mask, $size, 0, $x+$dx, $y+$dy, $ink, $font, $text)) {
                    throw new RuntimeException('Stamp text failed');
                }
            }
        }
        $palette = [];
        for ($y = 0; $y < 256; ++$y) {
            for ($x = 0; $x < 1024; ++$x) {
                $coverage = imagecolorat($mask, $x, $y) & 255;
                if (!$coverage) continue;
                $palette[$coverage] ??= imagecolorallocatealpha($stamp, 208, 2, 27, 127 - (int) round(89 * $coverage / 255));
                imagesetpixel($stamp, $x, $y, $palette[$coverage]);
            }
        }
        return $stamp;
    }
}
