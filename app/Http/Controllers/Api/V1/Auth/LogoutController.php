<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Services\Auth\LogoutUserSessionService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LogoutController extends Controller
{
    public function __invoke(
        Request $request,
        LogoutUserSessionService $logoutUserSessionService
    ): JsonResponse {
        $user = $request->user();
        $accessToken = $user?->currentAccessToken();
        $sessionId = $accessToken && isset($accessToken->user_session_id)
            ? $accessToken->user_session_id
            : null;

        if (! $user || ! $logoutUserSessionService->logout($user, $sessionId)) {
            return ApiResponse::error(
                $request,
                'INVALID_SESSION',
                'A sessão associada ao token não é válida.',
                null,
                401
            );
        }

        return ApiResponse::success(
            null,
            'A sessão actual foi terminada com sucesso.'
        );
    }
}
