<?php

namespace App\Services\Ppb\PublicPages;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** The ranking command holds one cross-month lock throughout staging and promotion. */
final class RankingSnapshots
{
    public const PATH = 'wp-ranking/snapshots.enc';

    public function read(): array
    {
        $path = Storage::disk('local')->path(self::PATH);
        if (! file_exists($path)) {
            return [];
        }

        $copies = json_decode(Crypt::decryptString(File::get($path)), true, flags: JSON_THROW_ON_ERROR);
        foreach ($copies as $copy) {
            if (! is_array($copy['entries']) || ! $copy['entries'] || count($copy['entries']) !== $copy['count']) {
                throw new RuntimeException('Invalid ranking snapshot');
            }
        }

        return $copies;
    }

    public function save(array $copies): void
    {
        $path = Storage::disk('local')->path(self::PATH);
        File::ensureDirectoryExists(dirname($path), 0700);
        $encrypted = Crypt::encryptString(json_encode($copies, JSON_THROW_ON_ERROR));
        // Verify the complete temporary file before replacing the only recovery copy.
        $temp = tempnam(dirname($path), 'ranking-');
        if ($temp === false) {
            throw new RuntimeException('Cannot stage ranking snapshot');
        }
        try {
            if (dirname($temp) !== realpath(dirname($path)) || file_put_contents($temp, $encrypted) !== strlen($encrypted)
                || File::get($temp) !== $encrypted || ! rename($temp, $path)) {
                throw new RuntimeException('Cannot persist ranking snapshot');
            }
        } finally {
            if (file_exists($temp)) {
                unlink($temp);
            }
        }
    }
}
