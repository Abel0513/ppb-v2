<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use Throwable;

final class JbotDiagnostic
{
    public static function write(string $stage, Throwable $error): void
    {
        fwrite(STDERR, sprintf("%s: %s: %s\n", $stage, $error::class, mb_substr(self::redact($error->getMessage()), 0, 1500)));
    }

    public static function preview(string $text): string
    {
        // Redact before truncation so a secret spanning character 300 cannot leak.
        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            $text = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        return mb_substr(self::redact($text), 0, 300);
    }

    private static function redact(string $message): string
    {
        $dsn = (string) getenv('PPB_LEGACY_EXPORT_DSN');
        $values = [
            $dsn,
            (string) getenv('PPB_LEGACY_EXPORT_PASSWORD'),
            (string) getenv('PPB_JBOT_TOKEN'),
            (string) config('ppb_schedule.jbot_token'),
            (string) config('ppb_line.gpt_api_key'),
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
        $message = strtr($message, $redactions);
        $message = preg_replace('/mysql:[^\r\n]*/i', '[redacted]', $message);
        $message = preg_replace('/"[^"]*(?:token|email|password|authorization|api[_-]?key|line[_-]?id|analyst_name)"\s*:\s*"(?:[^"\\\\]++|\\\\.)*"/i', '"[redacted]"', $message);
        $message = preg_replace('/\b(?:password|passwd|pwd|dsn|authorization|x-jbot-token|token|api[_-]?key)\s*[:=][^\r\n]*/i', '[redacted]', $message);
        $message = preg_replace('/[^\s<>"\x27,;:]+(?:@|%40)[^\s<>"\x27,;:]+/i', '[redacted]', $message);

        return preg_replace('/[\x00-\x1f\x7f]+/', ' ', $message);
    }
}
