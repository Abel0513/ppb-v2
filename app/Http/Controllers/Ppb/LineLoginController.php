<?php
namespace App\Http\Controllers\Ppb;

use App\Http\Controllers\Controller;
use App\Services\Ppb\Line\{LineBindings, LinePolicy, LineTokens, LineAuthException, LineSession};
use Illuminate\Http\Request;

class LineLoginController extends Controller
{
    public function __construct(private LinePolicy $policy, private LineTokens $tokens, private LineBindings $bindings) {}

    private function flow(): array
    {
        return ['context' => $this->policy->context(), 'issued' => time(),
            'state' => bin2hex(random_bytes(32)), 'nonce' => bin2hex(random_bytes(32)),
            'verifier' => rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=')];
    }

    public function start(Request $request)
    {
        $flow = $this->flow();
        $request->session()->put('ppb_line_oauth', $flow);
        return redirect()->away('https://access.line.me/oauth2/v2.1/authorize?'.http_build_query([
            'response_type' => 'code', 'client_id' => config('ppb_line.channel_id'),
            'redirect_uri' => route('ppb.line.callback'), 'state' => $flow['state'],
            'scope' => config('ppb_line.request_openid', false) ? 'openid profile' : 'profile', 'nonce' => $flow['nonce'],
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $flow['verifier'], true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986));
    }

    private function validFlow($flow): bool
    {
        return is_array($flow) && is_int($flow['issued'] ?? null)
            && $flow['issued'] <= time() && $flow['issued'] >= time() - 600
            && ($flow['context'] ?? null) === $this->policy->context();
    }

    public function callback(Request $request)
    {
        $flow = $request->session()->pull('ppb_line_oauth'); // Consume before HTTP/DB, including failure.
        if (!$this->validFlow($flow)) return $this->denied('LINE_FLOW_INVALID');
        if (!is_string($request->query('state')) || !hash_equals($flow['state'], $request->query('state'))) return $this->denied('LINE_STATE_MISMATCH');
        if ($request->has('error') || !is_string($request->query('code')) || strlen($request->query('code')) > 4096) return $this->denied('LINE_CODE_INVALID');
        try {
            $token = $this->tokens->exchange($request->query('code'), $flow['verifier']);
            return $this->login($request, $this->tokens->identity($token['access_token'], $token['id_token'], $flow['nonce']));
        } catch (LineAuthException $e) {
            return $this->denied($e->getMessage());
        } catch (\Throwable $e) {
            return $this->denied('LINE_AUTH_UNAVAILABLE');
        }
    }

    private function pendingChallenges(Request $request): array
    {
        $pending = $request->session()->get('ppb_line_liff', []);
        return array_filter($pending, fn ($flow) => $this->validFlow($flow));
    }

    public function liff(Request $request)
    {
        $page = (string) $request->route('page', 'analyst');
        $liffId = $this->policy->liffId($page);
        abort_if($liffId === '', 503, '此 LIFF 入口尚未完成設定。');
        try {
            $analyst = app(LineSession::class)->analyst($request);
            return app(LinePortalController::class)->page($request, $analyst, $page);
        } catch (LineAuthException $e) {
            $request->session()->forget('ppb_line_identity');
        }
        $pending = $this->pendingChallenges($request);
        $challenge = bin2hex(random_bytes(32));
        // Preserve validated local operation parameters through both SDK login and verification.
        $query = [];
        $pick = $request->query('pick_id');
        if (in_array($page, ['longtext','upload'], true) && is_string($pick)
            && preg_match('/^[1-9][0-9]*$/D', $pick) && filter_var($pick, FILTER_VALIDATE_INT)) {
            $query['pick_id'] = $pick;
        }
        if ($page === 'longtext' && $request->query('mode') === 'standalone') $query['mode'] = 'standalone';
        $month = $request->query('month');
        if (is_string($month) && preg_match('/^2[0-9]{3}-(0[1-9]|1[0-2])$/D', $month)) $query['month'] = $month;
        $pending[$challenge] = ['page' => $page, 'query'=>$query, 'context' => $this->policy->context(), 'issued' => time()];
        $request->session()->put('ppb_line_liff', array_slice($pending, -10, null, true));
        return response()->view('ppb.line.liff', ['challenge' => $challenge, 'liffId' => $liffId,
            'liffEndpoint' => route('ppb.line.liff.'.$page, $query)]);
    }

    public function liffVerify(Request $request)
    {
        $pending = $this->pendingChallenges($request);
        if (!$pending) {
            $request->session()->forget('ppb_line_liff');
            return $this->denied('LINE_FLOW_INVALID');
        }
        $challenge = $request->input('challenge');
        if (!is_string($challenge) || !preg_match('/^[a-f0-9]{64}$/D', $challenge)) {
            return $this->denied('LINE_CHALLENGE_MISMATCH');
        }
        $flow = $pending[$challenge] ?? null;
        unset($pending[$challenge]);
        $request->session()->put('ppb_line_liff', $pending);
        if (!$flow) return $this->denied('LINE_FLOW_INVALID');
        if (!$this->tokens->boundedToken($request->input('access_token')) || ($request->input('id_token') !== null && !$this->tokens->boundedToken($request->input('id_token')))) return $this->denied('LINE_TOKEN_INVALID');
        try {
            // Profile scope needs no ID token; optional ID token must agree with verified profile.
            return $this->login($request, $this->tokens->identity($request->input('access_token'), $request->input('id_token')), $flow['page'] ?? 'analyst', $flow['query'] ?? []);
        } catch (LineAuthException $e) {
            return $this->denied($e->getMessage());
        } catch (\Throwable $e) {
            return $this->denied('LINE_AUTH_UNAVAILABLE');
        }
    }

    private function login(Request $request, string $subject, string $page = 'analyst', array $query = [])
    {
        $analyst = $this->bindings->resolve($subject);
        if (!$analyst) return $this->denied('LINE_BINDING_DENIED');
        // Rotate the session ID but keep the CSRF token held by sibling LIFF tabs.
        if ($request->routeIs('ppb.line.liff.verify') && $this->pendingChallenges($request)) {
            $request->session()->migrate(true);
            $request->session()->forget('ppb_line_oauth');
        } else {
            $request->session()->regenerate(true);
            $request->session()->forget(['ppb_line_oauth', 'ppb_line_liff']);
        }
        $request->session()->put('ppb_line_identity', [
            'analyst_id' => (int) $analyst->id, 'user_hash' => $this->policy->userHash($subject),
            'context' => $this->policy->context(), 'expires' => time() + 3600,
        ]);
        return redirect()->route($page === 'analyst' ? 'ppb.line.home' : 'ppb.line.liff.'.$page, $query);
    }

    public function home(Request $request)
    {
        try {
            $analyst = app(LineSession::class)->analyst($request);
        } catch (LineAuthException $e) {
            $request->session()->forget('ppb_line_identity');
            return $this->denied($e->getMessage());
        } catch (\Throwable $e) {
            return $this->denied('LINE_AUTH_UNAVAILABLE');
        }
        // ULF:198-423: both the login landing URL and LIFF analyst URL show the same workbench.
        return app(LinePortalController::class)->page($request,$analyst,'analyst');
    }

    public function logout(Request $request)
    {
        $request->session()->forget(['ppb_line_identity', 'ppb_line_oauth', 'ppb_line_liff']);
        $request->session()->regenerate(true);
        $request->session()->regenerateToken();
        return response()->view('ppb.line.logged-out');
    }

    private function denied(string $reason = 'LINE_AUTH_DENIED')
    {
        return response('LINE 登入未獲授權或已逾時，請重新登入；若尚未綁定帳號，請聯繫管理員協助綁定。', 403)->header('X-Ppb-Line-Reason', $reason);
    }
}
