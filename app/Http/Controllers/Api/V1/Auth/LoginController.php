<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginUserRequest;
use App\Services\Auth\LoginUserService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class LoginController extends Controller
{
    public function __invoke(
        LoginUserRequest $request,
        LoginUserService $loginUserService
    ): JsonResponse {
        $result = $loginUserService->login($request->validated());

        if ($result === null) {
            return ApiResponse::error(
                $request,
                'INVALID_CREDENTIALS',
                'O e-mail ou a palavra-passe são inválidos.',
                null,
                401
            );
        }

        if (($result['failure'] ?? null) === 'session_limit') {
            return ApiResponse::error(
                $request,
                'SESSION_LIMIT_REACHED',
                'O limite de sessões activas foi atingido.',
                null,
                409
            );
        }

        return ApiResponse::success(
            $result['tokens'],
            'Sessão iniciada com sucesso.'
        );
    }
}
