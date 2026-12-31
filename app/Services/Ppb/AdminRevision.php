<?php

namespace App\Services\Ppb;

use App\Models\PpbAccount;
use App\Models\PpbRole;

final class AdminRevision
{
    public static function token(PpbAccount|PpbRole $record, array $links): string
    {
        sort($links, SORT_NUMERIC);
        // Keep identity, access state and grants inseparable. Name fields can be edited independently.
        $security = $record instanceof PpbAccount
            ? [$record->id, $record->getRawOriginal('password'), $record->is_active]
            : [$record->id, $record->code];
        $scope = [$record->getTable(), $security, $links];
        $token = self::digest($scope);
        if ($record instanceof PpbAccount) {
            foreach (['name', 'username'] as $field) {
                $token .= self::digest([$scope, $field, $record->$field]);
            }
        }
        return $token;
    }

    private static function digest(array $value): string
    {
        return hash_hmac('sha256', json_encode($value, JSON_THROW_ON_ERROR), config('app.key'));
    }

    public static function check(PpbAccount|PpbRole $record, mixed $token, array $fields = []): array
    {
        $links = $record instanceof PpbAccount
            ? $record->roles()->pluck('ppb_roles.id')
            : $record->permissions()->pluck('ppb_permissions.id');
        $current = self::token($record, $links->all());
        $message = '資料已變更或表單已過期，請重新整理後再修改。';
        abort_unless(is_string($token) && strlen($token) === strlen($current)
            && hash_equals(substr($current, 0, 64), substr($token, 0, 64)), 409, $message);
        if ($record instanceof PpbAccount) {
            $proposal = self::token((clone $record)->fill(array_intersect_key($fields, array_flip(['name', 'username']))), $links->all());
            foreach (['name', 'username'] as $i => $field) {
                $offset = 64 * ($i + 1);
                $before = substr($token, $offset, 64);
                if (hash_equals(substr($current, $offset, 64), $before)) continue;
                abort_unless(hash_equals(substr($proposal, $offset, 64), $before), 409, $message);
                unset($fields[$field]);
            }
        }
        return $fields;
    }
}
