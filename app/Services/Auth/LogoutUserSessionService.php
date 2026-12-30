<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Models\UserSession;
use Illuminate\Support\Facades\DB;

class LogoutUserSessionService
{
    public function logout(User $user, mixed $sessionId): bool
    {
        if (! is_numeric($sessionId)) {
            return false;
        }

        return DB::transaction(function () use ($user, $sessionId): bool {
            $session = UserSession::query()
                ->whereKey($sessionId)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if (! $session) {
                return false;
            }

            if ($session->status !== UserSession::STATUS_REVOKED) {
                $session->status = UserSession::STATUS_REVOKED;
                $session->revoked_at = now();
                $session->save();
            }

            $now = $session->revoked_at ?? now();

            // Sanctum has no revoked_at column; deleting these credentials invalidates them.
            $session->personalAccessTokens()->delete();
            $session->refreshTokens()
                ->whereNull('revoked_at')
                ->update(['revoked_at' => $now]);

            return true;
        }, attempts: 3);
    }
}
