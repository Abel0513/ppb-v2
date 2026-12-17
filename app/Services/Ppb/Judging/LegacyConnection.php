<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use App\Console\Commands\JbotJudgingDryRun;
use App\Console\Commands\JbotJudgingReport;
use PDO;
use PDOException;
use RuntimeException;

/** Same private process environment as scripts/legacy/export-cutover-snapshot.php. */
final class LegacyConnection
{
    public function open(JbotJudgingDryRun|JbotJudgingReport|null $command = null): PDO
    {
        $dsn = (string) getenv('PPB_LEGACY_EXPORT_DSN');
        $user = (string) getenv('PPB_LEGACY_EXPORT_USER');
        if (! str_starts_with($dsn, 'mysql:') || ! preg_match('/(?:^|;)dbname=pay(?:;|$)/', substr($dsn, 6))) {
            throw new RuntimeException('Expected a MySQL legacy DSN for database pay');
        }
        if ($user === '' || trim($user) !== $user || str_contains($user, "\0")) {
            throw new RuntimeException('Missing or invalid legacy database user');
        }

        $admin = strcasecmp($user, 'root') === 0;
        if ($admin && (PHP_SAPI !== 'cli' || ! $command?->option('allow-legacy-admin-readonly')
            || ($command instanceof JbotJudgingDryRun && ! $command->option('dry-run')))) {
            throw new RuntimeException('Legacy root refused without explicit CLI read-only opt-in');
        }

        $pdo = new PDO($dsn, $user, (string) getenv('PPB_LEGACY_EXPORT_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_PERSISTENT => false,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        if ($admin) {
            $this->enforceReadOnly($pdo);
        }
        if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'pay') {
            throw new RuntimeException('Connected to an unexpected legacy database');
        }

        return $pdo;
    }

    private function enforceReadOnly(PDO $pdo): void
    {
        // Must be the first statement, even before checking the selected database.
        if ($pdo->exec('SET SESSION TRANSACTION READ ONLY') === false) {
            throw new RuntimeException('Failed to set legacy session read-only');
        }
        try {
            $value = $pdo->query('SELECT @@session.transaction_read_only')->fetchColumn();
        } catch (PDOException $error) {
            // Older MySQL 5.7 only knows tx_read_only. Never retry other errors.
            if (($error->errorInfo[1] ?? null) !== 1193) {
                throw $error;
            }
            $value = $pdo->query('SELECT @@session.tx_read_only')->fetchColumn();
        }
        if (! in_array($value, [1, '1'], true)) {
            throw new RuntimeException('Legacy session read-only verification failed (expected 1)');
        }
    }
}
