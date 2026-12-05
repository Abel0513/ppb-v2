<?php
namespace App\Services\Ppb\Line;

use Illuminate\Support\Facades\Http;

class LineTokens
{
    public function exchange(string $code, string $verifier): string
    {
        $response = Http::asForm()->timeout(10)->connectTimeout(5)->withOptions(['allow_redirects' => false])
            ->post('https://api.line.me/oauth2/v2.1/token', [
                'grant_type' => 'authorization_code', 'code' => $code,
                'redirect_uri' => route('ppb.line.callback'),
                'client_id' => config('ppb_line.channel_id'), 'client_secret' => config('ppb_line.channel_secret'),
                'code_verifier' => $verifier,
            ]);
        $token = $response->json('id_token');
        if (!$response->successful() || !is_string($token) || strlen($token) > 16000) {
            throw new \RuntimeException('LINE_TOKEN_REJECTED');
        }
        return $token;
    }

    public function verify(string $token, ?string $nonce): string
    {
        $payload = ['id_token' => $token, 'client_id' => config('ppb_line.channel_id')];
        if ($nonce !== null) $payload['nonce'] = $nonce;
        // LINE verifies signature, issuer, audience and expiry. Recheck bounded claims here.
        $response = Http::asForm()->timeout(10)->connectTimeout(5)->withOptions(['allow_redirects' => false])
            ->post('https://api.line.me/oauth2/v2.1/verify', $payload);
        $claims = $response->json();
        if (!$response->successful() || !is_array($claims)
            || ($claims['iss'] ?? null) !== 'https://access.line.me'
            || ($claims['aud'] ?? null) !== config('ppb_line.channel_id')
            || !is_int($claims['exp'] ?? null) || $claims['exp'] <= time()
            || !is_int($claims['iat'] ?? null) || $claims['iat'] > time() + 60
            || ($nonce !== null && (!is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce'])))
            || !is_string($claims['sub'] ?? null) || !preg_match('/^U[0-9a-f]{32}$/D', $claims['sub'])) {
            throw new \RuntimeException('LINE_IDENTITY_REJECTED');
        }
        return $claims['sub'];
    }
}
