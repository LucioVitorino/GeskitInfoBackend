<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Services\Auth\GetAuthenticatedUserService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeController extends Controller
{
    public function __invoke(
        Request $request,
        GetAuthenticatedUserService $getAuthenticatedUserService
    ): JsonResponse {
        $user = $request->user();
        $accessToken = $user?->currentAccessToken();
        $sessionId = $accessToken && isset($accessToken->user_session_id)
            ? $accessToken->user_session_id
            : null;
        $data = $user
            ? $getAuthenticatedUserService->getCurrentUser(
                $user,
                $sessionId
            )
            : null;

        if ($data === null) {
            return ApiResponse::error(
                $request,
                'INVALID_SESSION',
                'A sessão associada ao token não é válida.',
                null,
                401
            );
        }

        return ApiResponse::success($data, 'Dados da sessão obtidos com sucesso.');
    }
}
