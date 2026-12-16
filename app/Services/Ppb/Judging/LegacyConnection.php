<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use PDO;
use RuntimeException;

/** Same private process environment as scripts/legacy/export-cutover-snapshot.php. */
final class LegacyConnection
{
    public function open(): PDO
    {
        $dsn = getenv('PPB_LEGACY_EXPORT_DSN') ?: '';
        $user = getenv('PPB_LEGACY_EXPORT_USER') ?: '';
        if (! str_starts_with($dsn, 'mysql:') || ! preg_match('/(?:^|;)dbname=pay(?:;|$)/', substr($dsn, 6))
            || $user === '' || strtolower($user) === 'root') {
            throw new RuntimeException('legacy configuration');
        }
        $pdo = new PDO($dsn, $user, getenv('PPB_LEGACY_EXPORT_PASSWORD') ?: '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'pay') {
            throw new RuntimeException('legacy database');
        }

        return $pdo;
    }
}
