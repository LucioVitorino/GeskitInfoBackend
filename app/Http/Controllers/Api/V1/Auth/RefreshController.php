<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\RefreshUserTokenRequest;
use App\Services\Auth\RefreshUserTokenService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class RefreshController extends Controller
{
    public function __invoke(
        RefreshUserTokenRequest $request,
        RefreshUserTokenService $refreshUserTokenService
    ): JsonResponse {
        $result = $refreshUserTokenService->refresh($request->validated('refresh_token'));

        if ($result === null) {
            return ApiResponse::error(
                $request,
                'INVALID_REFRESH_TOKEN',
                'O refresh token é inválido ou já não pode ser utilizado.',
                null,
                401
            );
        }

        return ApiResponse::success($result['tokens'], 'Tokens renovados com sucesso.');
    }
}
