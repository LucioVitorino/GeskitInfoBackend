<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Models\UserSession;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnsureValidUserSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $accessToken = $user?->currentAccessToken();
        $sessionId = $accessToken && isset($accessToken->user_session_id)
            ? $accessToken->user_session_id
            : null;

        if (! $user instanceof User || ! is_numeric($sessionId)) {
            return $this->unauthenticated($request);
        }

        $valid = DB::transaction(function () use ($user, $sessionId): bool {
            $session = UserSession::query()
                ->whereKey($sessionId)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if (! $session) {
                return false;
            }

            $now = now();

            if ($session->status !== UserSession::STATUS_ACTIVE) {
                return false;
            }

            if ($session->expires_at->lessThanOrEqualTo($now)) {
                $session->status = UserSession::STATUS_EXPIRED;
                $session->save();

                // Sanctum does not store revocation state; removing a PAT invalidates it.
                $session->personalAccessTokens()->delete();
                $session->refreshTokens()
                    ->whereNull('revoked_at')
                    ->update(['revoked_at' => $now]);

                return false;
            }

            if ($user->status !== 'ACTIVO') {
                return false;
            }

            $session->last_activity_at = $now;
            $session->expires_at = $now->copy()->addMinutes(20);
            $session->save();

            return true;
        }, attempts: 3);

        if (! $valid) {
            return $this->unauthenticated($request);
        }

        return $next($request);
    }

    private function unauthenticated(Request $request): JsonResponse
    {
        return ApiResponse::error(
            $request,
            'UNAUTHENTICATED',
            'A sessão associada ao token é inválida ou expirou.',
            null,
            401
        );
    }
}
