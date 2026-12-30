<?php

namespace App\Services;

use App\Models\User;

class JitsiTokenService
{
    /**
     * @return array{auth_enabled: bool, jwt: ?string, expires_at: ?string}
     */
    public function forRoom(User $user, string $roomName, bool $moderator): array
    {
        $config = config('services.jitsi', []);
        $authEnabled = filter_var($config['auth_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (! $authEnabled) {
            return [
                'auth_enabled' => false,
                'jwt' => null,
                'expires_at' => null,
            ];
        }

        $secret = trim((string) ($config['jwt_secret'] ?? ''));
        $appId = trim((string) ($config['app_id'] ?? ''));
        $issuer = $appId !== '' ? $appId : trim((string) ($config['jwt_issuer'] ?? 'academy'));
        $domain = trim((string) ($config['domain'] ?? ''));
        $audience = trim((string) ($config['jwt_audience'] ?? 'jitsi'));
        $ttl = (int) ($config['token_ttl_seconds'] ?? 3600);

        if ($secret === '' || $issuer === '' || $domain === '' || $audience === '' || $ttl < 1) {
            return [
                'auth_enabled' => true,
                'jwt' => null,
                'expires_at' => null,
            ];
        }

        $expiresAt = now()->addSeconds($ttl);

        return [
            'auth_enabled' => true,
            'jwt' => $this->encode([
                'aud' => $audience,
                'iss' => $issuer,
                'sub' => $domain,
                'room' => $roomName,
                'nbf' => now()->getTimestamp(),
                'exp' => $expiresAt->getTimestamp(),
                'context' => [
                    'user' => [
                        'id' => (string) $user->id,
                        'name' => (string) $user->name,
                        'moderator' => $moderator,
                        'affiliation' => $moderator ? 'owner' : 'member',
                    ],
                ],
            ], $secret),
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function encode(array $payload, string $secret): string
    {
        $header = $this->base64Url((string) json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $body = $this->base64Url((string) json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $signature = $this->base64Url(hash_hmac('sha256', $header.'.'.$body, $secret, true));

        return $header.'.'.$body.'.'.$signature;
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
