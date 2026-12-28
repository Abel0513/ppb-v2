<?php

namespace App\Services\Ppb\Line;

/** Owner-confirmed REST contract. All methods must run outside database transactions. */
interface LongNumberWp
{
    public function post(int $id): array;

    public function template(): array;

    public function push(int $id, array $before, string $content, string $title): int;

    public function rawContent(int $id, string $html): void;

    public function dates(int $id, string $date, string $gmt): void;
}
