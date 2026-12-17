<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use Throwable;

final class JbotDiagnostic
{
    /** No trace, request, response body or exception context. */
    public static function write(string $stage, Throwable $error): void
    {
        $dsn = (string) getenv('PPB_LEGACY_EXPORT_DSN');
        $values = [
            $dsn,
            (string) getenv('PPB_LEGACY_EXPORT_PASSWORD'),
            (string) getenv('PPB_JBOT_TOKEN'),
            (string) config('ppb_schedule.jbot_token'),
        ];
        // PDO can quote a single DSN component, e.g. a host or socket path.
        foreach (explode(';', substr($dsn, 6)) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            if (in_array(trim($key), ['host', 'unix_socket', 'password'], true)) {
                $values[] = $value;
            }
        }
        $redactions = [];
        foreach ($values as $value) {
            if ($value !== '') {
                foreach ([$value, rawurlencode($value), urlencode($value), addslashes($value)] as $variant) {
                    $redactions[$variant] = '[redacted]';
                }
            }
        }
        $message = strtr($error->getMessage(), $redactions);
        $message = preg_replace('/mysql:[^\r\n]*/i', '[redacted]', $message);
        $message = preg_replace('/\b(?:password|passwd|pwd|dsn|authorization|x-jbot-token|token)\s*[:=][^\r\n]*/i', '[redacted]', $message);
        $message = preg_replace('/[\x00-\x1f\x7f]+/', ' ', $message);
        fwrite(STDERR, sprintf("%s: %s: %s\n", $stage, $error::class, substr($message, 0, 1500)));
    }
}
