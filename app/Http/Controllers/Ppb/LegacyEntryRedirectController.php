<?php
namespace App\Http\Controllers\Ppb;

use App\Services\Ppb\Evaluation\PublicAnalystIdentity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Old ppbaos.com entry URLs (ThinkPHP rewrite style /eveonline_<Controller>_<action>[_k_v...].html,
 * the /csdatw login entry and /index.php?s=...) redirected to their V2 equivalents.
 * Owner decision: old URLs still in use must keep working on V2 after cutover.
 * LIFF entries (liff_*, Line_Liff_*, User_Liff_*) are intentionally not handled here.
 */
final class LegacyEntryRedirectController
{
    /** Old Admin module Controller/action (lower case) => [V2 path, public?]. */
    private const MAP = [
        'index/index' => ['/admin', false],
        'index/logindl' => ['/admin/login', true],
        'index/quit' => ['/admin/login', true],
        'adminschedule/shift' => ['/admin/games', false],
        'adminschedule/scheduleoverview' => ['/schedule-overview', true],
        'adminschedule/analysisscheduleoverview' => ['/analysis-schedule', true],
        'adminschedule/shiftpublic' => ['/analysts/rotation', true],
        'analyst/index' => ['/analysts/list', true],
        'adminschedule/analystlist' => ['/analysts/list', true],
        'analystperformance/index' => ['/analysts/performance', true],
        'adminschedule/analystperformance' => ['/analysts/performance', true],
        'adminschedule/videoschedule' => ['/admin/schedule/videos', false],
        'adminschedule/attendancerecord' => ['/admin/schedule/attendance', false],
        'analystrating/index' => ['/admin/rating/index', false],
        'analystrating/salary' => ['/admin/rating/salary', false],
        'analystrating/rating' => ['/admin/rating/change', false],
    ];

    public function entry(Request $request, PublicAnalystIdentity $ids)
    {
        // The web server runs /index.php as the front controller, so path() is '/'; read the raw request target instead.
        $path = '/'.ltrim(explode('?', (string) $request->server('REQUEST_URI', '/'), 2)[0], '/');
        $params = [];
        if (strcasecmp($path, '/index.php') === 0) {
            $s = $request->query('s');
            if (!is_string($s) || $s === '') abort(404);
            $segments = array_values(array_filter(explode('/', trim($s, '/')), fn ($v) => $v !== ''));
            // s=/Admin/Controller/action/k/v... or s=/Controller/action...; drop a leading Admin module.
            if ($segments && strcasecmp($segments[0], 'Admin') === 0) array_shift($segments);
            if (count($segments) < 2) {
                if (count($segments) === 1 && strcasecmp($segments[0], 'Index') === 0) $segments[] = 'index';
                else abort(404);
            }
            $segments[1] = preg_replace('/\.html$/i', '', $segments[1]);
            $key = strtolower($segments[0].'/'.$segments[1]);
            $rest = array_slice($segments, 2);
            if (count($rest) % 2 === 1 && preg_match('/\.html$/i', end($rest))) $rest[count($rest) - 1] = preg_replace('/\.html$/i', '', end($rest));
            for ($i = 0; $i + 1 < count($rest); $i += 2) $params[$rest[$i]] = $rest[$i + 1];
        } else {
            if (!preg_match('#^/(?:eveonline(?:_([A-Za-z]+)_([A-Za-z0-9]+))?((?:_[^/]*?)?))(?:\.html)?$#i', $path, $m)) abort(404);
            if (empty($m[1])) $key = 'index/index'; // /eveonline : login.js sends a successful login to "/"+dlurl, dlurl="eveonline".
            else $key = strtolower($m[1].'/'.$m[2]);
            $tail = $m[3] ?? '';
            if ($tail !== '') {
                $parts = explode('_', ltrim($tail, '_'));
                // Trailing _k_v pairs; keys may contain underscores (match_no, match_date), so pair from the right by known keys.
                $params = $this->pairs($parts);
            }
        }
        if ($key === 'adminschedule/analyststats') {
            foreach ($params as $k => $v) if (!$request->query->has($k)) $request->query->set($k, $v);
            return $this->stats($request, $ids);
        }
        if (!isset(self::MAP[$key])) abort(404);
        [$target] = self::MAP[$key];
        $query = $request->query();
        unset($query['s']);
        foreach ($params as $k => $v) if (!array_key_exists($k, $query)) $query[$k] = $v;
        if ($key === 'index/logindl' || $key === 'index/quit') $query = [];
        $url = $target.($query ? '?'.http_build_query($query) : '');
        return new RedirectResponse($url, 302);
    }

    /** /Admin/<Controller>/<action> (ThinkPHP default path style). */
    public function adminPath(Request $request, PublicAnalystIdentity $ids, string $legacyController, string $legacyAction)
    {
        $action = preg_replace('/\.html$/i', '', $legacyAction);
        $key = strtolower($legacyController.'/'.$action);
        if ($key === 'adminschedule/analyststats') return $this->stats($request, $ids);
        if (!isset(self::MAP[$key]) || str_starts_with($key, 'index/')) abort(404);
        [$target] = self::MAP[$key];
        // This bookmark also served the authenticated admin ranking.
        if ($key === 'analystperformance/index' && ($account = $request->user('ppb'))) {
            abort_unless(\App\Http\Middleware\PpbRequireSecureHost::eligible($request)
                && $account->hasPpbPermission('schedules.view'), 403);
            $target = route('ppb.performance');
        }
        $query = $request->query();
        return new RedirectResponse($target.($query ? '?'.http_build_query($query) : ''), 302);
    }

    public function login(Request $request): RedirectResponse
    {
        return new RedirectResponse('/admin/login', 302);
    }

    private function pairs(array $parts): array
    {
        $known = ['p', 'r', 'match_no', 'match_date', 'month', 'id'];
        $out = [];
        $i = 0;
        while ($i < count($parts)) {
            $found = null;
            foreach ($known as $k) {
                $kp = explode('_', $k);
                if (array_slice($parts, $i, count($kp)) === $kp && isset($parts[$i + count($kp)])) { $found = [$k, count($kp)]; break; }
            }
            if (!$found) { $i++; continue; }
            $out[$found[0]] = $parts[$i + $found[1]];
            $i += $found[1] + 1;
        }
        return $out;
    }

    /** Old AdminSchedule/analyststats?id=<profile id>&month= -> /admin/evaluations/{type}/{subject id}. */
    private function stats(Request $request, PublicAnalystIdentity $ids)
    {
        $id = $request->query('id');
        if ($id === null || $id === '' || $id === '0' || $id === 0) return response('缺少分析師ID', 400, ['Content-Type' => 'text/plain; charset=UTF-8']);
        if (!is_string($id) || !ctype_digit($id)) return response('找不到該分析師', 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
        try { $subject = $ids->resolve((int) $id); }
        catch (\Throwable $e) { return response('分析師資料暫時無法讀取', 503, ['Content-Type' => 'text/plain; charset=UTF-8']); }
        if (!$subject) return response($ids->hasConflict() ? '找不到分析師' : '找不到該分析師', 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
        $query = $request->query();
        unset($query['id'], $query['s']);
        $url = '/admin/evaluations/'.$subject['type'].'/'.(int) $subject['id'].($query ? '?'.http_build_query($query) : '');
        return new RedirectResponse($url, 302);
    }
}
