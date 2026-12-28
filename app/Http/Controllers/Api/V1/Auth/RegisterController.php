<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\RegisterUserRequest;
use App\Services\Auth\RegisterUserService;
use App\Services\Idempotency\IdempotencyService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;

class RegisterController extends Controller
{
    public function __invoke(
        RegisterUserRequest $request,
        RegisterUserService $registerUserService,
        IdempotencyService $idempotencyService
    ): JsonResponse {

        // Obter a chave de idempotência do cabeçalho HTTP.
        $key = trim((string) $request->header('Idempotency-Key', ''));

        // Validar a presença e o formato da chave.
        Validator::make(
            ['idempotency_key' => $key],
            [
                'idempotency_key' => [
                    'required',
                    'string',
                    'max:255',
                ],
            ]
        )->validate();

        // Obter apenas os dados validados do formulário.
        $data = $request->validated();

        // Controlar a execução idempotente do registo.
        return $idempotencyService->execute(
            $key,
            'public',
            'POST:/api/v1/auth/register',
            $data,
            function () use ($registerUserService, $data) {

                // Criar o utilizador.
                $user = $registerUserService->register($data);

                // Construir a resposta sem expor dados sensíveis.
                return ApiResponse::success(
                    [
                        'id' => $user->id,
                        'full_name' => $user->full_name,
                        'email' => $user->email,
                        'department_id' => $user->department_id,
                        'role' => 'SOLICITANTE',
                    ],
                    'Conta criada com sucesso.',
                    201
                );
            }
        );
    }
}
