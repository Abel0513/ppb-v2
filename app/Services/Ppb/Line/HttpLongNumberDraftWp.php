<?php

namespace App\Services\Ppb\Line;

/** No routes or schedules invoke this adapter. The confirmed CLI wraps it with an owned-draft guard. */
class HttpLongNumberDraftWp extends HttpLongNumberWp implements LongNumberDraftWp
{
    private ?int $createdId = null;

    private string $prefix = '';

    private int $author = 0;

    public function createDraft(string $prefix, string $content, int $author): int
    {
        if (! preg_match('/^ppb-v2-longnumber-test-[a-f0-9-]{36}$/D', $prefix) || $author < 1) {
            throw new LongNumberException('DRAFT_PREFIX_INVALID');
        }
        try {
            $r = $this->client()->post('https://csdatw.com/wp-json/yl/v1/clone-from-template', [
                'template_id' => 20855, 'post_type' => 'post', 'post_status' => 'draft', 'post_author' => $author, 'slug' => $prefix, 'post_title' => $prefix,
                'replacements' => ['{{content}}' => $content],
            ]);
            $id = $r->json('post_id');
            if (! $r->successful() || ! is_int($id) || $id < 1) {
                throw new \RuntimeException;
            }$this->createdId = $id;
            $this->prefix = $prefix;
            $this->author = $author;

            return $id;
        } catch (\Throwable $e) {
            throw new LongNumberException('DRAFT_CREATE_FAILED');
        }
    }

    public function deleteDraft(int $id): void
    {
        if ($id !== $this->createdId) {
            throw new LongNumberException('DRAFT_OWNERSHIP_FAILED');
        }
        $post = $this->post($id);
        if (($post['id'] ?? null) !== $id || ($post['status'] ?? null) !== 'draft' || ($post['author'] ?? null) !== $this->author
            || ! str_starts_with((string) ($post['title']['raw'] ?? ''), $this->prefix) || ! str_starts_with((string) ($post['slug'] ?? ''), $this->prefix)) {
            throw new LongNumberException('DRAFT_OWNERSHIP_FAILED');
        }
        try {
            $r = $this->client()->delete('https://csdatw.com/wp-json/wp/v2/posts/'.$id.'?force=true');
            if (! $r->successful() || $r->json('deleted') !== true) {
                throw new \RuntimeException;
            }
        } catch (\Throwable $e) {
            throw new LongNumberException('DRAFT_DELETE_FAILED');
        }
    }
}
