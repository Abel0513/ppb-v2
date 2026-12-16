<?php
namespace App\Services\Ppb\Line;

final class LinePolicy
{
    public function ready(): bool
    {
        return $this->readyForBindingAdmin()
            && (config('ppb_line.mode') !== 'test' || count(config('ppb_line.test_analyst_ids', [])) > 0);
    }

    public function readyForBindingAdmin(): bool
    {
        $c = config('ppb_line');
        foreach (['provider_id', 'channel_id', 'production_provider_id', 'production_channel_id'] as $key) {
            if (!preg_match('/^[0-9]+$/D', (string) ($c[$key] ?? ''))) return false;
        }
        if (empty($c['channel_secret']) || empty(config('app.key'))) return false;
        if ($c['mode'] === 'production') {
            return $c['provider_id'] === $c['production_provider_id']
                && $c['channel_id'] === $c['production_channel_id'];
        }
        return $c['mode'] === 'test'
            && $c['provider_id'] !== $c['production_provider_id']
            && $c['channel_id'] !== $c['production_channel_id'];
    }

    public function allowed(int $id): bool
    {
        if (config('ppb_line.mode') === 'production') {
            $ids = config('ppb_line.production_analyst_ids', []);
            return (!config('ppb_line.production_allowlist_configured', false) && $ids === []) || in_array($id, $ids, true);
        }
        return in_array($id, config('ppb_line.test_analyst_ids', []), true);
    }

    public function context(): string
    {
        return hash('sha256', json_encode([
            config('ppb_line.mode'), config('ppb_line.provider_id'), config('ppb_line.channel_id'),
            config('ppb_line.liff_id'), config('ppb_line.production_provider_id'),
            config('ppb_line.production_channel_id'), config('ppb_line.test_analyst_ids'),
            config('ppb_line.liff_ids'), config('ppb_line.request_openid', false),
            config('ppb_line.production_analyst_ids', []), config('ppb_line.production_allowlist_configured', false),
        ], JSON_THROW_ON_ERROR));
    }

    public function liffId(string $page): string
    {
        return (string) config('ppb_line.liff_ids.'.$page, $page === 'analyst' ? config('ppb_line.liff_id', '') : '');
    }

    public function userHash(string $userId): string
    {
        return hash_hmac('sha256', json_encode([
            config('ppb_line.provider_id'), config('ppb_line.channel_id'), $userId,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }
}
