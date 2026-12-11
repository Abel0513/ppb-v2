<?php

namespace App\Services\Ppb\Line;

interface LongNumberDraftWp extends LongNumberWp
{
    public function createDraft(string $prefix, string $content, int $author): int;

    public function deleteDraft(int $id): void;
}
