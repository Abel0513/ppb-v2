<?php

namespace Tests\Live;

use App\Services\Ppb\Line\ExpertPublisher;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Explicit live check only, outside the offline PHPUnit suites.
 * PPB_RUN_LIVE_GPT=1 php vendor/bin/phpunit tests/Live/ExpertDrawTest.php
 */
final class ExpertDrawTest extends TestCase
{
    public function test_g66_handicap_draws_and_consensus(): void
    {
        if (getenv('PPB_RUN_LIVE_GPT') !== '1') {
            self::markTestSkipped('Requires an explicit live GPT run.');
        }
        self::assertTrue(trim((string) config('ppb_line.gpt_api_key')) !== '', 'Missing PPB_LINE_GPT_API_KEY');

        [$game, $inputs] = require __DIR__.'/../Fixtures/g66.php';
        $seats = array_map(fn (string $pick) => (object) ['recommend_pick' => $pick], $inputs);

        // Invoke the actual classifier in isolation. Never call publish() or access the database.
        $method = new ReflectionMethod(ExpertPublisher::class, 'recommends');
        $result = $method->invoke(app(ExpertPublisher::class), $game, $seats);
        self::assertArrayNotHasKey('_failed', $result, 'No usable response from the recommendation API.');
        $labels = array_map(fn ($n) => $result["analyst$n"]['recommend'], range(1, 5));
        self::assertSame(['和局', '客隊', '主隊', '和局', '主隊'], $labels);
        foreach (['analyst1', 'analyst4'] as $seat) {
            self::assertSame('推 讓分 和局1:0', $result[$seat]['recommend_pick']);
        }
        self::assertSame('意見分歧', $result['majority']);
    }
}
