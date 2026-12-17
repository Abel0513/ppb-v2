<?php
namespace Tests\Feature;

use App\Services\Ppb\Evaluation\LegacyReader;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Tests\TestCase;

class LegacyReaderOutageTest extends TestCase
{
    private function route(string $method, string $name): void
    {
        $request = Request::create('/', $method);
        $request->setRouteResolver(fn() => (new Route($method, '/', fn() => null))->name($name));
        $this->app->instance('request', $request);
    }

    public function test_display_reads_share_only_complete_pages_and_retry_after_stop(): void
    {
        $this->route('GET', 'ppb.public.ranking');
        $reader = new class extends LegacyReader {
            public int $calls = 0;
            public function query(array $query): array
            {
                if (++$this->calls === 2) throw new \RuntimeException('LEGACY_READER_BOUNDARY_NOT_PROVEN');
                return ['rows'=>array_fill(0, $query['offset'] === 0 ? 50 : 1, ['id'=>1])];
            }
        };
        try {
            $reader->profiles();
            self::fail('Partial roster accepted');
        } catch (\RuntimeException $e) {
            self::assertSame('LEGACY_READER_BOUNDARY_NOT_PROVEN', $e->getMessage());
        }
        self::assertCount(51, $reader->profiles());
        $this->route('GET', 'ppb.analyst-list.page');
        self::assertCount(51, (clone $reader)->profiles());
        $reader->profiles();
        self::assertSame(4, $reader->calls);
        $this->travel(301)->seconds();
        $reader->profiles();
        self::assertSame(6, $reader->calls);
        $this->route('POST', 'ppb.evaluations.save');
        $reader->profiles();
        self::assertSame(8, $reader->calls);
    }

    public function test_failed_scan_does_not_fan_out_to_per_analyst_retry(): void
    {
        $this->route('GET', 'ppb.analyst-list.page');
        $reader = new class extends LegacyReader {
            public int $calls = 0;
            public function query(array $query): array
            {
                if (++$this->calls === 1) throw new \RuntimeException('LEGACY_READER_BOUNDARY_NOT_PROVEN');
                return ['rows'=>[]];
            }
        };
        try {
            $reader->availableMonths(1);
            self::fail('Reader STOP hidden');
        } catch (\RuntimeException $e) {
            self::assertSame(1, $reader->calls);
        }
        self::assertSame([], $reader->availableMonths(1));
        self::assertSame([], $reader->availableMonths(2));
        self::assertSame(2, $reader->calls);
    }
}
