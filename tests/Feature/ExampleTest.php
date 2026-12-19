<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    public static function adminRedirects(): iterable
    {
        $paths = [
            '/' => '/admin',
            '/admin/preview' => '/admin',
            '/admin/preview/accounts' => '/admin/accounts',
            '/admin/preview/operations' => '/admin/games',
        ];

        foreach (['ppbaos.com', 'v2.csdatw.xyz', 'alternate.example.test:8443'] as $host) {
            foreach ($paths as $path => $target) {
                yield $host.$path => ["https://{$host}{$path}", $target];
            }
        }
    }

    #[DataProvider('adminRedirects')]
    public function test_admin_redirect_location_is_root_relative(string $url, string $target): void
    {
        $this->get($url)->assertStatus(302)->assertHeader('Location', $target);
    }
}
