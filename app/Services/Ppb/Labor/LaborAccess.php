<?php
namespace App\Services\Ppb\Labor;

/** One authorization rule shared by navigation and every administration action. */
final class LaborAccess
{
    public function allowed($account): bool
    {
        return $account && $account->is_active && $account->roles()->where('ppb_roles.code', 'owner')->exists();
    }
}
