<?php
namespace App\Services\Ppb\Line;

use Illuminate\Support\Facades\Http;

class LineTokens
{
    public function exchange(string $code, string $verifier): array
    {
        $response = Http::asForm()->timeout(10)->connectTimeout(5)->withOptions(['allow_redirects' => false])
            ->post('https://api.line.me/oauth2/v2.1/token', [
                'grant_type' => 'authorization_code', 'code' => $code,
                'redirect_uri' => route('ppb.line.callback'),
                'client_id' => config('ppb_line.channel_id'), 'client_secret' => config('ppb_line.channel_secret'),
                'code_verifier' => $verifier,
            ]);
        $token = $response->json('access_token');
        $idToken = $response->json('id_token');
        if (!$response->successful() || !$this->boundedToken($token)
            || ($idToken !== null && !$this->boundedToken($idToken))) {
            throw new LineAuthException('LINE_TOKEN_REJECTED');
        }
        return ['access_token' => $token, 'id_token' => $idToken];
    }

    public function boundedToken($token): bool
    {
        return is_string($token) && strlen($token) > 0 && strlen($token) <= 16000
            && !preg_match('/[\x00-\x20\x7f]/', $token);
    }

    /** Profile-only Login/LIFF: verify channel ownership BEFORE fetching identity. */
    public function identity(string $accessToken, ?string $idToken = null, ?string $nonce = null): string
    {
        if (!$this->boundedToken($accessToken)) throw new LineAuthException('LINE_ACCESS_TOKEN_REJECTED');
        // LINE's documented access-token verify API is GET, unlike ID-token verify (POST).
        // Do not log the outgoing URL, query or Authorization header.
        $verified = Http::timeout(10)->connectTimeout(5)->withOptions(['allow_redirects' => false])
            ->get('https://api.line.me/oauth2/v2.1/verify', ['access_token' => $accessToken]);
        $expires = $verified->json('expires_in');
        $scope = $verified->json('scope');
        if (!$verified->successful()) throw new LineAuthException('LINE_ACCESS_REJECTED');
        if ($verified->json('client_id') !== config('ppb_line.channel_id')) throw new LineAuthException('LINE_ACCESS_CHANNEL');
        if (!is_int($expires) || $expires <= 0) throw new LineAuthException('LINE_ACCESS_EXPIRED');
        if (!is_string($scope) || !in_array('profile', preg_split('/\\s+/', trim($scope)), true)) throw new LineAuthException('LINE_ACCESS_SCOPE');
        $profile = Http::withToken($accessToken)->timeout(10)->connectTimeout(5)
            ->withOptions(['allow_redirects' => false])->get('https://api.line.me/v2/profile');
        $subject = $profile->json('userId');
        if (!$profile->successful() || !is_string($subject) || !preg_match('/^U[0-9a-f]{32}$/D', $subject)) {
            throw new LineAuthException('LINE_PROFILE_REJECTED');
        }
        if ($idToken !== null && !hash_equals($subject, $this->verify($idToken, $nonce))) {
            throw new LineAuthException('LINE_IDENTITY_REJECTED');
        }
        return $subject;
    }

    public function verify(string $token, ?string $nonce): string
    {
        $payload = ['id_token' => $token, 'client_id' => config('ppb_line.channel_id')];
        if ($nonce !== null) $payload['nonce'] = $nonce;
        // LINE verifies signature, issuer, audience and expiry. Recheck bounded claims here.
        $response = Http::asForm()->timeout(10)->connectTimeout(5)->withOptions(['allow_redirects' => false])
            ->post('https://api.line.me/oauth2/v2.1/verify', $payload);
        $claims = $response->json();
        if (!$response->successful() || !is_array($claims)) throw new LineAuthException('LINE_ID_REJECTED');
        if (($claims['iss'] ?? null) !== 'https://access.line.me') throw new LineAuthException('LINE_ID_ISSUER');
        if (($claims['aud'] ?? null) !== config('ppb_line.channel_id')) throw new LineAuthException('LINE_ID_AUDIENCE');
        if (!is_int($claims['exp'] ?? null) || $claims['exp'] <= time()) throw new LineAuthException('LINE_ID_EXPIRED');
        if (!is_int($claims['iat'] ?? null) || $claims['iat'] > time() + 60) throw new LineAuthException('LINE_ID_ISSUED');
        if ($nonce !== null && (!is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce']))) throw new LineAuthException('LINE_ID_NONCE');
        if (!is_string($claims['sub'] ?? null) || !preg_match('/^U[0-9a-f]{32}$/D', $claims['sub'])) throw new LineAuthException('LINE_ID_SUBJECT');
        return $claims['sub'];
    }
}
