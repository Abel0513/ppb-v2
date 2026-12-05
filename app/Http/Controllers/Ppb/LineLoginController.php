<?php
namespace App\Http\Controllers\Ppb;

use App\Http\Controllers\Controller;
use App\Services\Ppb\Line\{LineBindings, LinePolicy, LineTokens};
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
        if (!$this->validFlow($flow) || !is_string($request->query('state'))
            || !hash_equals($flow['state'], $request->query('state')) || $request->has('error')
            || !is_string($request->query('code')) || strlen($request->query('code')) > 4096) {
            return $this->denied();
        }
        try {
            $token = $this->tokens->exchange($request->query('code'), $flow['verifier']);
            return $this->login($request, $this->tokens->identity($token['access_token'], $token['id_token'], $flow['nonce']));
        } catch (\Throwable $e) {
            return $this->denied(); // Never report token/SQL/HTTP exception payloads.
        }
    }

    public function liff(Request $request)
    {
        $page = (string) $request->route('page', 'analyst');
        $liffId = $this->policy->liffId($page);
        abort_if($liffId === '', 503, '此 LIFF 入口尚未完成設定。');
        $flow = $this->flow();
        $flow['page'] = $page;
        $request->session()->put('ppb_line_liff', $flow);
        return response()->view('ppb.line.liff', ['challenge' => $flow['state'], 'liffId' => $liffId,
            'liffEndpoint' => route('ppb.line.liff.'.$page)]);
    }

    public function liffVerify(Request $request)
    {
        $flow = $request->session()->pull('ppb_line_liff');
        if (!$this->validFlow($flow) || !is_string($request->input('challenge'))
            || !hash_equals($flow['state'], $request->input('challenge'))
            || !$this->tokens->boundedToken($request->input('access_token'))
            || ($request->input('id_token') !== null && !$this->tokens->boundedToken($request->input('id_token')))) {
            return $this->denied();
        }
        try {
            // Profile scope needs no ID token; optional ID token must agree with verified profile.
            return $this->login($request, $this->tokens->identity($request->input('access_token'), $request->input('id_token')));
        } catch (\Throwable $e) {
            return $this->denied();
        }
    }

    private function login(Request $request, string $subject)
    {
        $analyst = $this->bindings->resolve($subject);
        if (!$analyst) return $this->denied();
        $request->session()->regenerate(true);
        $request->session()->forget(['ppb_line_oauth', 'ppb_line_liff']);
        $request->session()->put('ppb_line_identity', [
            'analyst_id' => (int) $analyst->id, 'user_hash' => $this->policy->userHash($subject),
            'context' => $this->policy->context(), 'expires' => time() + 3600,
        ]);
        return redirect()->route('ppb.line.home');
    }

    public function home(Request $request)
    {
        $identity = $request->session()->get('ppb_line_identity');
        try {
            $valid = is_array($identity) && ($identity['context'] ?? null) === $this->policy->context()
                && is_int($identity['expires'] ?? null) && $identity['expires'] > time()
                && is_int($identity['analyst_id'] ?? null) && is_string($identity['user_hash'] ?? null);
            $analyst = $valid ? $this->bindings->sessionAnalyst($identity['analyst_id'], $identity['user_hash']) : null;
        } catch (\Throwable $e) { $analyst = null; }
        if (!$analyst) {
            $request->session()->forget('ppb_line_identity');
            return $this->denied();
        }
        return response()->view('ppb.line.home', ['label' => $analyst->display_name ?: $analyst->name]);
    }

    public function logout(Request $request)
    {
        $request->session()->forget(['ppb_line_identity', 'ppb_line_oauth', 'ppb_line_liff']);
        $request->session()->regenerate(true);
        $request->session()->regenerateToken();
        return response('已登出分析師身分。');
    }

    private function denied()
    {
        return response('LINE 登入未獲授權或已逾時，請重新登入；測試帳號須由管理者預先綁定。', 403);
    }
}
