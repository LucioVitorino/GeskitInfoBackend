<?php

namespace App\Services\Auth;

use App\Models\RefreshToken;
use App\Models\User;
use App\Models\UserSession;
use Illuminate\Support\Facades\DB;

class RefreshUserTokenService
{
    /** @return array{tokens: array<string, mixed>}|null */
    public function refresh(string $plainTextToken): ?array
    {
        return DB::transaction(function () use ($plainTextToken): ?array {
            $now = now();
            $token = RefreshToken::query()
                ->where('token_hash', hash('sha256', $plainTextToken))
                ->lockForUpdate()
                ->first();

            if (! $token) {
                return null;
            }

            $session = UserSession::query()
                ->whereKey($token->session_id)
                ->lockForUpdate()
                ->first();

            if (! $session) {
                return null;
            }

            // Reuse is a session compromise signal, even if the session was since expired.
            if ($token->consumed_at !== null) {
                $this->revokeSession($session, $now);

                return null;
            }

            if (
                $token->revoked_at !== null ||
                $token->expires_at->lessThanOrEqualTo($now)
            ) {
                return null;
            }

            $user = User::query()->whereKey($session->user_id)->lockForUpdate()->first();

            if (! $user || $user->status !== 'ACTIVO' || $user->login_blocked) {
                return null;
            }

            if (
                $session->status !== UserSession::STATUS_ACTIVE ||
                $session->expires_at->lessThanOrEqualTo($now) ||
                $session->last_activity_at->lessThanOrEqualTo($now->copy()->subMinutes(20))
            ) {
                if ($session->status === UserSession::STATUS_ACTIVE) {
                    $session->status = UserSession::STATUS_EXPIRED;
                    $session->save();
                }

                return null;
            }

            $refreshPlainText = bin2hex(random_bytes(64));
            $refreshExpiresAt = $now->copy()->addDays(30);
            $successor = RefreshToken::query()->create([
                'session_id' => $session->id,
                'token_hash' => hash('sha256', $refreshPlainText),
                'expires_at' => $refreshExpiresAt,
            ]);

            $token->consumed_at = $now;
            $token->replaced_by_id = $successor->id;
            $token->save();

            $accessExpiresAt = $now->copy()->addMinutes(15);
            $user->setAccessTokenSessionId($session->id);

            try {
                $issuedAccessToken = $user->createToken(
                    'geskitinfo-mobile',
                    ['*'],
                    $accessExpiresAt
                );
            } finally {
                $user->setAccessTokenSessionId(null);
            }

            return ['tokens' => [
                'token_type' => 'Bearer',
                'access_token' => $issuedAccessToken->plainTextToken,
                'access_token_expires_at' => $accessExpiresAt->toISOString(),
                'refresh_token' => $refreshPlainText,
                'refresh_token_expires_at' => $refreshExpiresAt->toISOString(),
                'session' => [
                    'id' => $session->id,
                    'expires_at' => $session->expires_at->toISOString(),
                ],
            ]];
        }, attempts: 3);
    }

    private function revokeSession(UserSession $session, mixed $now): void
    {
        $session->status = UserSession::STATUS_REVOKED;
        $session->revoked_at = $now;
        $session->save();

        $session->refreshTokens()->whereNull('revoked_at')->update(['revoked_at' => $now]);
        $session->personalAccessTokens()->delete();
    }
}
