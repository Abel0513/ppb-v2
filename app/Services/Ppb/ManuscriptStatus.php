<?php

namespace App\Services\Ppb;

final class ManuscriptStatus
{
    public const NATIVE = ['submitted', 'approved', 'changes_requested'];
    public const FORMAL = [...self::NATIVE, 'legacy_imported'];

    public static function formal(?string $status): bool
    {
        return in_array($status, self::FORMAL, true);
    }
}
