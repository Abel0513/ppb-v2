<?php
namespace App\Services\Ppb\LegacySnapshot;

/** Only numeric schedule/game/Expert identities are safe for CLI conflict output. */
final class ExpertIdentityConflict extends \RuntimeException
{
    public function __construct(public readonly array $conflicts)
    {
        parent::__construct('V2_EXPERT_ID_IMPORT_CONFLICT');
    }
}
