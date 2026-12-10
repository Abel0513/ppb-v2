<?php

namespace App\Services\Ppb\Line;

final class LongNumberException extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
