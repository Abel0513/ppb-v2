<?php

namespace App\Services\Ppb\Labor;

use GdImage;
use Illuminate\Http\UploadedFile;
use RuntimeException;

final class LaborIdStamp
{
    /** Decode, orient and re-encode in memory. Never persist the uploaded bytes. */
    public function render(UploadedFile $file, string $side): string
    {
        [$w, $h, $type] = getimagesize($file->getPathname());
        if ($w * $h > 32_000_000 || !in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            throw new RuntimeException('Unsupported image dimensions or format');
        }
        $jpeg = $type === IMAGETYPE_JPEG;
        $image = $jpeg ? imagecreatefromjpeg($file->getPathname()) : imagecreatefrompng($file->getPathname());
        if (!$image || !imagepalettetotruecolor($image)) throw new RuntimeException('Invalid image');
        $orientation = $this->orientation($file, $jpeg);
        if ($orientation !== 1) {
            if (in_array($orientation, [2, 5, 7], true)) imageflip($image, IMG_FLIP_HORIZONTAL);
            if ($orientation === 4) imageflip($image, IMG_FLIP_VERTICAL);
            $angle = match ($orientation) { 3 => 180, 5, 8 => 90, 6, 7 => -90, default => 0 };
            if ($angle) $image = imagerotate($image, $angle, imagecolorallocatealpha($image, 0, 0, 0, 127));
        }
        $w = imagesx($image);
        $h = imagesy($image);
        // Bound the entire frame, including text. Stay below the address and right of the ID text.
        $standard = $w / $h >= 1.45 && $w / $h <= 1.75;
        $width = $standard ? 0.30 : 0.20;
        $height = $standard ? ($side === 'front' ? 0.16 : 0.13) : 0.08;
        $scale = min($width * $w / 960, $height * $h / 260);
        $sw = max(1, (int) floor(960 * $scale));
        $sh = max(1, (int) floor(260 * $scale));
        $x = $w - $sw - (int) ($w * 0.02);
        $y = $h - $sh - (int) ($h * ($standard ? 0.02 : 0.01));
        imagealphablending($image, true);
        imagesavealpha($image, true);
        if (!imagecopyresampled($image, $this->stamp(), $x, $y, 0, 0, $sw, $sh, 960, 260)) {
            throw new RuntimeException('Stamp failed');
        }
        ob_start();
        try {
            $ok = $jpeg ? imagejpeg($image, null, 94) : imagepng($image);
            $bytes = ob_get_contents();
            if (!$ok || !$bytes) throw new RuntimeException('Encoding failed');
            return $bytes;
        } finally {
            ob_end_clean();
        }
    }

    private function orientation(UploadedFile $file, bool $jpeg): int
    {
        if ($jpeg) return (int) (@exif_read_data($file->getPathname(), 'IFD0')['Orientation'] ?? 1);

        // PNG eXIf chunks contain a TIFF payload without the JPEG APP1 prefix.
        $png = $file->getContent();
        for ($offset = 8; $offset + 12 <= strlen($png); $offset += 12 + $length) {
            $length = unpack('N', $png, $offset)[1];
            if ($offset + 12 + $length > strlen($png)) break;
            if (substr($png, $offset + 4, 4) !== 'eXIf') continue;
            $stream = fopen('php://memory', 'w+b');
            try {
                fwrite($stream, substr($png, $offset + 8, $length));
                rewind($stream);
                return (int) (@exif_read_data($stream, 'IFD0')['Orientation'] ?? 1);
            } finally {
                fclose($stream);
            }
        }
        return 1;
    }

    private function stamp(): GdImage
    {
        // Sun-ExtA is shipped with the existing mpdf/mpdf dependency.
        $font = base_path('vendor/mpdf/mpdf/ttfonts/Sun-ExtA.ttf');
        $stamp = imagecreatetruecolor(960, 260);
        imagealphablending($stamp, false);
        imagefill($stamp, 0, 0, imagecolorallocatealpha($stamp, 255, 255, 255, 127));
        $red = imagecolorallocatealpha($stamp, 212, 0, 0, 76);
        imagesetthickness($stamp, 10);
        foreach ([6, 253] as $y) imageline($stamp, 32, $y, 927, $y, $red);
        foreach ([6, 953] as $x) imageline($stamp, $x, 32, $x, 227, $red);
        foreach ([[32,32,180],[927,32,270],[927,227,0],[32,227,90]] as [$x,$y,$a]) {
            imagearc($stamp, $x, $y, 52, 52, $a, $a+90, $red);
        }
        foreach ([
            ['勞保專用章', 57, 84],
            ['僅供申報使用，其他用途無效', 48, 161],
            ['日期：'.now('Asia/Taipei')->format('Y/m/d'), 43, 230],
        ] as [$text,$size,$baseline]) {
            $box = imagettfbbox($size, 0, $font, $text);
            if (!$box || !imagettftext($stamp, $size, 0, (int) ((960-$box[2]-$box[0])/2), $baseline, $red, $font, $text)) {
                throw new RuntimeException('Stamp text failed');
            }
        }
        return $stamp;
    }
}
