<?php

namespace App\Services\Ppb\Line;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** No guessed meta-write endpoint: use clone for Elementor and the WP posts endpoint for raw HTML and dates. */
class HttpLongNumberWp implements LongNumberWp
{
    protected function client()
    {
        if (DB::transactionLevel() !== 0) {
            throw new LongNumberException('SWAP_IN_TRANSACTION');
        }
        if (config('ppb_line.wp_site') !== 'https://csdatw.com' || ! config('ppb_line.wp_user') || ! config('ppb_line.wp_app_password')) {
            throw new LongNumberException('SWAP_UNAVAILABLE');
        }

        if (app()->environment('testing')) {
            Http::preventStrayRequests();
        } elseif (config('ppb_line.mode') !== 'production') {
            throw new LongNumberException('SWAP_UNAVAILABLE');
        }

        return Http::withBasicAuth(config('ppb_line.wp_user'), config('ppb_line.wp_app_password'))->withoutRedirecting()->timeout(15);
    }

    private function get(string $path): array
    {
        try {
            $r = $this->client()->get('https://csdatw.com/wp-json/wp/v2/'.$path, ['context' => 'edit']);
            $data = $r->json();
            if (! $r->successful() || ! is_array($data)) {
                throw new \RuntimeException;
            }

            return $data;
        } catch (LongNumberException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new LongNumberException('SWAP_READ_FAILED');
        }
    }

    public function post(int $id): array
    {
        return $this->get('posts/'.$id);
    }

    public function publishedBySlug(string $slug): array
    {
        try {
            $r = $this->client()->get('https://csdatw.com/wp-json/wp/v2/posts', ['slug' => $slug, 'context' => 'edit', 'status' => 'publish']);
            $rows = $r->json();
            if (! $r->successful() || ! is_array($rows) || ! array_is_list($rows) || count($rows) !== 1 || (! is_int($rows[0]['id'] ?? null) || $rows[0]['id'] <= 0)) {
                throw new LongNumberException('SWAP_SLUG_LOOKUP');
            }

return $rows[0];
        } catch (LongNumberException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new LongNumberException('SWAP_SLUG_LOOKUP');
        }
    }

    public function template(): array
    {
        return $this->get('elementor_library/20855');
    }

    public function push(int $id, array $before, string $content, string $title): int
    {
        try {
            $r = $this->client()->post('https://csdatw.com/wp-json/yl/v1/clone-from-template', [
                'template_id' => 20855, 'post_type' => 'post', 'post_status' => $before['status'], 'post_author' => $before['author'],
                'categories' => $before['categories'] ?? [], 'tags' => $before['tags'] ?? [],
                'target_post_id' => $id, 'slug' => $before['slug'], 'post_title' => $title, 'replacements' => ['{{content}}' => $content],
            ]);
            $got = $r->json('post_id');
            if (! $r->successful() || ! is_int($got)) {
                throw new LongNumberException('SWAP_PUSH_FAILED');
            }if ($got !== $id) {
                throw new LongNumberException('LINE_WP_ID_MISMATCH');
            }

            return $got;
        } catch (LongNumberException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new LongNumberException('SWAP_PUSH_FAILED');
        }
    }

    public function rawContent(int $id, string $html): void
    {
        try {
            $r = $this->client()->post('https://csdatw.com/wp-json/wp/v2/posts/'.$id, ['content' => $html]);
            if (!$r->successful() || $r->json('id') !== $id) {
                throw new LongNumberException('SWAP_RAW_WRITE_FAILED');
            }
        } catch (\Throwable) {
            throw new LongNumberException('SWAP_RAW_WRITE_FAILED');
        }
    }

    public function dates(int $id, string $date, string $gmt): void
    {
        try {
            $r = $this->client()->post('https://csdatw.com/wp-json/wp/v2/posts/'.$id, ['date' => $date, 'date_gmt' => $gmt]);
            if (! $r->successful()) {
                throw new \RuntimeException;
            }
        } catch (\Throwable $e) {
            throw new LongNumberException('SWAP_DATE_RESTORE_FAILED');
        }
    }
}
