<?php
namespace App\Services\Ppb\Line;

final readonly class WpId
{
    public function __construct(public string $kind,public int $id)
    {
        if(!in_array($kind,['post','expert'],true)||$id<1)throw new \InvalidArgumentException('INVALID_WP_ID');
    }
}
