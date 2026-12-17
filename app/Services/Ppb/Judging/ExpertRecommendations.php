<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use Illuminate\Support\Facades\Http;
use Throwable;

/** Read published Expert fields only. Never invoke the publisher or regenerate a recommendation. */
final class ExpertRecommendations
{
    private const REST = 'https://csdatw.com/wp-json/';

    /** @return array<int,string> published recommendation indexed by legacy pick ID */
    public function forGame(array $game): array
    {
        $id = $game['expert_id'] ?? null;
        if (! is_int($id) || $id < 1) {
            return [];
        }
        try {
            $fields = $this->fields($id);
            if (! $fields) {
                return [];
            }
            if (isset($fields['賽事編號']) && (string) $fields['賽事編號'] !== (string) $game['lottery_no']) {
                return [];
            }

            return $this->match($game['picks'], $fields);
        } catch (Throwable) {
            // No upstream error, header or manuscript may escape into CLI diagnostics.
            return [];
        }
    }

    private function fields(int $id): array
    {
        $http = Http::acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(10);
        $user = config('ppb_line.wp_user');
        $password = config('ppb_line.wp_app_password');
        if (is_string($user) && $user !== '' && is_string($password) && $password !== '') {
            $http->withBasicAuth($user, $password);
        }
        $response = $http->get(self::REST.'wp/v2/expert/'.$id, ['_fields' => 'id,type,status,acf']);
        if (! $response->ok()) {
            return [];
        }
        $post = $response->json();
        if (($post['id'] ?? null) !== $id || ($post['type'] ?? null) !== 'expert' || ($post['status'] ?? null) !== 'publish') {
            return [];
        }
        // ExpertPublisher stores the betting lines in ACF, leaving post_content empty.
        if (is_array($post['acf'] ?? null)) {
            foreach (array_keys($post['acf']) as $key) {
                if (preg_match('/^(?:分析師[1-5]|Bonus)推薦投注$/uD', (string) $key)) {
                    return $post['acf'];
                }
            }
        }
        $response = $http->get(self::REST.'acf/v3/expert/'.$id);
        if (! $response->ok()) {
            return [];
        }
        $acf = $response->json('acf');
        $alternate = $response->json('fields');
        if ($acf !== null && $alternate !== null && $acf !== $alternate) {
            return [];
        }
        $fields = $acf ?? $alternate;

        return is_array($fields) ? $fields : [];
    }

    private function match(array $picks, array $fields): array
    {
        $local = $published = $bonus = $lines = [];
        foreach ($picks as $pick) {
            if ($pick['kind'] === 'bonus') {
                $bonus[] = $pick;

                continue;
            }
            $key = $this->fingerprint($pick['short_analysis'] ?? null);
            if ($pick['kind'] === 'short' && $key !== null) {
                $local[$key][] = $pick['pick_id'];
            }
        }

        // WP sorts the complete items by recommendation. Slot number is not pick order.
        for ($slot = 1; $slot <= 5; $slot++) {
            $key = $this->fingerprint($fields["分析師{$slot}推薦短文"] ?? null);
            if ($key !== null) {
                $published[$key][] = $fields["分析師{$slot}推薦投注"] ?? null;
            }
        }
        foreach ($local as $key => $ids) {
            if (count($ids) === 1 && count($published[$key] ?? []) === 1) {
                $lines[$ids[0]] = $this->line($published[$key][0]);
            }
        }

        // BONUS is a separate single field, never part of the five sorted seats.
        if (count($bonus) === 1) {
            $wpKey = $this->fingerprint($fields['Bonus推薦短文'] ?? null);
            $rawKey = $this->fingerprint($bonus[0]['short_analysis'] ?? null);
            if ($wpKey === null || $rawKey === null || $wpKey === $rawKey) {
                $lines[$bonus[0]['pick_id']] = $this->line($fields['Bonus推薦投注'] ?? null);
            }
        }

        return array_filter($lines, static fn ($line) => $line !== '');
    }

    private function fingerprint(mixed $text): ?string
    {
        $plain = $this->plain($text);
        $key = preg_replace('/[\s\p{Z}]+/u', '', $plain);

        return $key === null || $key === '' ? null : hash('sha256', $key);
    }

    private function line(mixed $value): string
    {
        $text = $this->plain($value);

        return $text === '特殊玩法' ? '' : $text;
    }

    private function plain(mixed $text): string
    {
        return is_string($text) ? trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
    }
}
