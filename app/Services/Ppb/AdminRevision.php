<?php

namespace App\Services\Ppb;

use App\Models\PpbAccount;
use App\Models\PpbRole;

final class AdminRevision
{
    public static function token(PpbAccount|PpbRole $record, array $links): string
    {
        sort($links, SORT_NUMERIC);
        $fields = $record instanceof PpbAccount
            ? ['id', 'name', 'username', 'password', 'is_active', 'updated_at']
            : ['id', 'code', 'name', 'updated_at'];
        $values = array_intersect_key($record->getRawOriginal(), array_flip($fields));

        return hash_hmac('sha256', json_encode([$record->getTable(), $values, $links], JSON_THROW_ON_ERROR), config('app.key'));
    }

    public static function check(PpbAccount|PpbRole $record, mixed $token): void
    {
        $links = $record instanceof PpbAccount
            ? $record->roles()->pluck('ppb_roles.id')
            : $record->permissions()->pluck('ppb_permissions.id');
        abort_unless(is_string($token) && hash_equals(self::token($record, $links->all()), $token),
            409, '資料已變更或表單已過期，請重新整理後再修改。');
    }
}
