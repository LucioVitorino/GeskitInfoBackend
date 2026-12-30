<?php

namespace App\Services\Auth;

use App\Models\RefreshToken;
use App\Models\User;
use App\Models\UserSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class LoginUserService
{
    /**
     * @return array{failure: string}|array{tokens: array<string, mixed>}|null
     */
    public function login(array $data): ?array
    {
        return DB::transaction(function () use ($data): ?array {
            $email = mb_strtolower(trim($data['email']));

            // Serialise credential updates and active-session counting per user.
            $user = User::query()
                ->where('email', $email)
                ->lockForUpdate()
                ->first();

            if (
                ! $user ||
                $user->login_blocked ||
                $user->status !== 'ACTIVO'
            ) {
                return null;
            }

            if (! Hash::check($data['password'], $user->password_hash)) {
                $user->failed_login_attempts = min(
                    255,
                    $user->failed_login_attempts + 1
                );
                $user->login_blocked = $user->failed_login_attempts >= 3;
                $user->save();

                return null;
            }

            $user->failed_login_attempts = 0;
            $user->save();

            $now = now();

            UserSession::query()
                ->where('user_id', $user->id)
                ->where('status', UserSession::STATUS_ACTIVE)
                ->where('expires_at', '<=', $now)
                ->update(['status' => UserSession::STATUS_EXPIRED]);

            $session = UserSession::query()
                ->where('user_id', $user->id)
                ->where('device_id', $data['device_id'])
                ->where('status', UserSession::STATUS_ACTIVE)
                ->where('expires_at', '>', $now)
                ->lockForUpdate()
                ->first();

            if ($session) {
                $session->last_activity_at = $now;
                $session->expires_at = $now->copy()->addMinutes(20);
                $session->save();
            } else {
                $activeSessions = UserSession::query()
                    ->where('user_id', $user->id)
                    ->where('status', UserSession::STATUS_ACTIVE)
                    ->where('expires_at', '>', $now)
                    ->count();

                if ($activeSessions >= 2) {
                    return ['failure' => 'session_limit'];
                }

                $session = UserSession::query()->create([
                    'user_id' => $user->id,
                    'device_id' => $data['device_id'],
                    'last_activity_at' => $now,
                    'expires_at' => $now->copy()->addMinutes(20),
                    'status' => UserSession::STATUS_ACTIVE,
                ]);
            }

            $refreshTokenPlainText = bin2hex(random_bytes(64));
            $refreshTokenExpiresAt = $now->copy()->addDays(30);

            RefreshToken::query()->create([
                'session_id' => $session->id,
                'token_hash' => hash('sha256', $refreshTokenPlainText),
                'expires_at' => $refreshTokenExpiresAt,
            ]);

            $accessTokenExpiresAt = $now->copy()->addMinutes(15);
            $user->setAccessTokenSessionId($session->id);

            try {
                $issuedAccessToken = $user->createToken(
                    'geskitinfo-mobile',
                    ['*'],
                    $accessTokenExpiresAt
                );
            } finally {
                $user->setAccessTokenSessionId(null);
            }

            return [
                'tokens' => [
                    'token_type' => 'Bearer',
                    'access_token' => $issuedAccessToken->plainTextToken,
                    'access_token_expires_at' => $accessTokenExpiresAt->toISOString(),
                    'refresh_token' => $refreshTokenPlainText,
                    'refresh_token_expires_at' => $refreshTokenExpiresAt->toISOString(),
                    'session' => [
                        'id' => $session->id,
                        'expires_at' => $session->expires_at->toISOString(),
                    ],
                    'user' => [
                        'id' => $user->id,
                        'full_name' => $user->full_name,
                        'email' => $user->email,
                        'department_id' => $user->department_id,
                    ],
                ],
            ];
        });
    }
}
