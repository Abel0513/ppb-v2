<?php

namespace App\Http\Controllers\Ppb;

use App\Services\Ppb\Fixtures\FixtureFeed;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CsdaFixturesController
{
    public function __invoke(Request $request, FixtureFeed $feed): JsonResponse
    {
        // Never grant access on a forwarded header or a URL parameter.
        $ip = $request->server('REMOTE_ADDR');
        $token = config('ppb_csda.token');
        abort_unless(filter_var($ip, FILTER_VALIDATE_IP)
            && in_array($ip, ['127.0.0.1', '::1', ...config('ppb_csda.ips')], true)
            && is_string($token) && trim($token) !== ''
            && str_starts_with((string) $request->header('Authorization'), 'Bearer ')
            && hash_equals($token, (string) $request->bearerToken()), 403);

        $date = $request->query('date');
        $since = $request->query('updated_since');
        $ids = $request->query('fixture_ids', []);
        if (is_string($ids)) {
            $ids = explode(',', $ids);
        }
        abort_unless(is_array($ids) && array_is_list($ids) && ($date !== null || $since !== null || $ids), 422);
        foreach ($ids as $id) {
            abort_unless(is_string($id) && preg_match('/^(?:[fg]:\d+|x:[a-f0-9]{28})$/D', $id), 422);
        }
        if ($date !== null) {
            abort_unless(is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
                && ! date_parse($date)['warning_count'] && ! date_parse($date)['error_count'], 422, 'Invalid date');
        }
        if ($since !== null) {
            abort_unless(is_string($since) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)$/D', $since)
                && ! date_parse($since)['warning_count'] && ! date_parse($since)['error_count'], 422, 'Invalid updated_since');
            $since = CarbonImmutable::parse($since)->utc();
        }

        return response()->json(['date' => $date, 'fixtures' => $feed->list($date, $since, $ids)])
            ->header('Cache-Control', 'private, no-store');
    }
}
