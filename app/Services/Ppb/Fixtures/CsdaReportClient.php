<?php

namespace App\Services\Ppb\Fixtures;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

final class CsdaReportClient
{
    private const MAX_PAGES = 100;

    private array $options = [];

    public function __construct(private string $url, private string $token, mixed $resolve)
    {
        $host = parse_url($url, PHP_URL_HOST);
        $https = str_starts_with($url, 'https://');
        if (! filter_var($url, FILTER_VALIDATE_URL) || ! ($https
            || (str_starts_with($url, 'http://') && in_array($host, ['127.0.0.1', '[::1]', 'localhost'], true)))) {
            throw new InvalidArgumentException('PPB_CSDA_REPORT_URL 需使用 HTTPS 或本機 HTTP');
        }
        if ($resolve === null || $resolve === '') {
            return;
        }
        if (! in_array($resolve, ['127.0.0.1', '::1'], true) || ! defined('CURLOPT_RESOLVE') || ! function_exists('curl_exec')) {
            throw new InvalidArgumentException('PPB_CSDA_REPORT_RESOLVE 僅允許 127.0.0.1 或 ::1，且需要 PHP cURL');
        }
        $port = parse_url($url, PHP_URL_PORT) ?? ($https ? 443 : 80);
        $address = $resolve === '::1' ? '[::1]' : $resolve;
        // Keep the original URL for Host, SNI and certificate checks. Never route via an environment proxy.
        $this->options = ['verify' => true, 'proxy' => '', 'curl' => [
            CURLOPT_RESOLVE => ["$host:$port:$address"],
        ]];
    }

    public function day(string $date, ?string $since): array
    {
        $query = ['date' => $date, 'limit' => 100];
        if ($since !== null && $since !== '') {
            $query['updated_since'] = $since;
        }
        $rows = $seen = [];
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $response = Http::withToken($this->token)->acceptJson()->withoutRedirecting()
                ->withOptions($this->options)->timeout(12)->get($this->url, $query);
            $body = $response->json();
            if (! $response->ok() || ! is_array($body)) {
                throw new RuntimeException('協會端點回應錯誤');
            }
            $items = $body['items'] ?? $body['fixtures'] ?? $body['data'] ?? $body;
            if (! is_array($items) || ! array_is_list($items)) {
                throw new RuntimeException('協會場次格式無效');
            }
            array_push($rows, ...$items);
            $cursor = $body['next_cursor'] ?? null;
            if ($cursor === null) {
                return $rows;
            }
            if (! is_string($cursor) || trim($cursor) === '' || isset($seen[$cursor])) {
                throw new RuntimeException('協會分頁游標無效或重複');
            }
            $seen[$cursor] = true;
            $query['cursor'] = $cursor;
        }

        throw new RuntimeException('協會分頁超過上限');
    }
}
