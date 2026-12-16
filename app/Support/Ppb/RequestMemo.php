<?php
declare(strict_types=1);
namespace App\Support\Ppb;

use Illuminate\Support\Facades\Schema;

/**
 * Per-request memo for read-only lookups repeated once per analyst row on list pages.
 * Remembering is active only while an HTTP request passes through RequestMemoMiddleware
 * (it starts empty and is cleared when the response is ready). Console commands,
 * migrations and test setup code outside an HTTP call always read fresh data.
 */
final class RequestMemo
{
    /** @var array<string,mixed> */
    private static array $values = [];
    private static bool $active = false;

    public static function begin(): void
    {
        self::$values = [];
        self::$active = true;
    }

    public static function end(): void
    {
        self::$active = false;
        self::$values = [];
    }

    public static function remember(string $key, callable $compute): mixed
    {
        if (!self::$active) return $compute();
        if (array_key_exists($key, self::$values)) return self::$values[$key];
        return self::$values[$key] = $compute();
    }

    public static function hasTable(string $table): bool
    {
        return (bool) self::remember('schema.table.'.$table, fn () => Schema::hasTable($table));
    }
}
