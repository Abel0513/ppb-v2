<?php

namespace App\Services\Ppb\Labor;

/** Read only IFD0 Orientation, without requiring PHP's optional EXIF extension. */
final class LaborImageOrientation
{
    public static function read(string $bytes): int
    {
        if (str_starts_with($bytes, "\xff\xd8")) {
            return self::jpeg($bytes);
        }
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return self::png($bytes);
        }
        return 1;
    }

    private static function jpeg(string $bytes): int
    {
        $size = strlen($bytes);
        $offset = 2;
        while ($offset < $size && $bytes[$offset] === "\xff") {
            $offset += strspn($bytes, "\xff", $offset);
            if ($offset >= $size) break;
            $marker = ord($bytes[$offset++]);
            if ($marker === 0xda || $marker === 0xd9) break; // Scan data or end.
            if ($marker === 1 || ($marker >= 0xd0 && $marker <= 0xd7)) continue;
            if ($offset + 2 > $size) break;
            $length = unpack('n', $bytes, $offset)[1]; // Includes the length itself.
            if ($length < 2 || $offset + $length > $size) break;
            if ($marker === 0xe1 && $length >= 8 && substr($bytes, $offset + 2, 6) === "Exif\0\0") {
                return self::tiff(substr($bytes, $offset + 8, $length - 8));
            }
            $offset += $length;
        }
        return 1;
    }

    private static function png(string $bytes): int
    {
        $size = strlen($bytes);
        for ($offset = 8; $offset + 12 <= $size; $offset += 12 + $length) {
            $length = unpack('N', $bytes, $offset)[1];
            if ($offset + 12 + $length > $size) break;
            if (substr($bytes, $offset + 4, 4) === 'eXIf') {
                return self::tiff(substr($bytes, $offset + 8, $length));
            }
        }
        return 1;
    }

    private static function tiff(string $data): int
    {
        $size = strlen($data);
        if ($size < 8) return 1;
        $order = substr($data, 0, 4);
        if ($order === "II\x2a\0") {
            [$short, $long] = ['v', 'V'];
        } elseif ($order === "MM\0\x2a") {
            [$short, $long] = ['n', 'N'];
        } else {
            return 1;
        }
        $ifd = unpack($long, $data, 4)[1];
        if ($ifd < 8 || $ifd + 2 > $size) return 1;
        $count = unpack($short, $data, $ifd)[1];
        $entry = $ifd + 2;
        if ($entry + 12 * $count > $size) return 1;
        for ($i = 0; $i < $count; ++$i, $entry += 12) {
            if (unpack($short, $data, $entry)[1] !== 0x0112) continue;
            // A single SHORT is stored inline, not via a second offset.
            if (unpack($short, $data, $entry + 2)[1] !== 3 ||
                unpack($long, $data, $entry + 4)[1] !== 1) return 1;
            $value = unpack($short, $data, $entry + 8)[1];
            return $value >= 1 && $value <= 8 ? $value : 1;
        }
        return 1;
    }
}
