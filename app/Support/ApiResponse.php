<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ApiResponse
{
    public static function success(
        mixed $data = null,
        string $message = 'Operação realizada com sucesso.',
        int $status = 200
    ): JsonResponse {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
            'errors' => null,
        ], $status);
    }

    public static function error(
        Request $request,
        string $code,
        string $message,
        ?array $errors = null,
        int $status = 400
    ): JsonResponse {
        $requestId = $request->attributes->get('request_id');

        if (!$requestId) {
            $requestId = (string) Str::uuid();
            $request->attributes->set('request_id', $requestId);
        }

        return response()->json([
            'success' => false,
            'message' => $message,
            'data' => null,
            'errors' => [
                'code' => $code,
                'details' => $errors,
            ],
        ], $status);
    }
}
