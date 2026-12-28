<?php

namespace App\Services\Ppb\Line;

/** A per-invocation capability: no arbitrary ID, no published post, no operation after identity drift. */
final class OwnedLongNumberDraft implements LongNumberWp
{
    public int $writes = 0;

    public function __construct(private LongNumberDraftWp $inner, private int $id, private string $prefix, private int $author) {}

    public function post(int $id): array
    {
        if ($id !== $this->id) {
            throw new LongNumberException('DRAFT_OWNERSHIP_FAILED');
        }
        $p = $this->inner->post($id);
        if (($p['id'] ?? null) !== $this->id || ($p['status'] ?? null) !== 'draft' || ($p['author'] ?? null) !== $this->author
            || ! str_starts_with((string) ($p['title']['raw'] ?? ''), $this->prefix) || ! str_starts_with((string) ($p['slug'] ?? ''), $this->prefix)) {
            throw new LongNumberException('DRAFT_OWNERSHIP_FAILED');
        }

        return $p;
    }

    public function template(): array
    {
        return $this->inner->template();
    }

    public function push(int $id, array $before, string $content, string $title): int
    {
        $this->post($id);
        if ($before['status'] !== 'draft' || $before['id'] !== $this->id || ! str_starts_with($title, $this->prefix)) {
            throw new LongNumberException('DRAFT_OWNERSHIP_FAILED');
        }
        $this->writes++;

        return $this->inner->push($id, $before, $content, $title);
    }

    public function rawContent(int $id, string $html): void
    {
        $this->post($id);
        $this->writes++;
        $this->inner->rawContent($id, $html);
    }

    public function dates(int $id, string $date, string $gmt): void
    {
        $this->post($id);
        $this->writes++;
        $this->inner->dates($id, $date, $gmt);
    }

    public function delete(): void
    {
        $this->post($this->id);
        $this->inner->deleteDraft($this->id);
    }
}
