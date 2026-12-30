<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use App\Support\ApiResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpFoundation\Response;
use App\Exceptions\EmailAlreadyRegisteredException;
use App\Exceptions\IdempotencyKeyConflictException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(\App\Http\Middleware\AssignRequestId::class);
        $middleware->alias([
            'session.valid' => \App\Http\Middleware\EnsureValidUserSession::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {

        // Erros de validação: HTTP 422
        $exceptions->render(function (
            ValidationException $exception,
            Request $request
        ) {
            if (!$request->is('api/*')) {
                return null;
            }

            return ApiResponse::error(
                $request,
                'VALIDATION_ERROR',
                'Os dados enviados são inválidos.',
                $exception->errors(),
                422
            );
        });

        // Utilizador não autenticado: HTTP 401
        $exceptions->render(function (
            AuthenticationException $exception,
            Request $request
        ) {
            if (!$request->is('api/*')) {
                return null;
            }

            return ApiResponse::error(
                $request,
                'UNAUTHENTICATED',
                'É necessário iniciar sessão para realizar esta operação.',
                null,
                401
            );
        });

        // Acesso não autorizado: HTTP 403
        $exceptions->render(function (
            AccessDeniedHttpException $exception,
            Request $request
        ) {
            if (!$request->is('api/*')) {
                return null;
            }

            return ApiResponse::error(
                $request,
                'FORBIDDEN',
                'Não tens autorização para realizar esta operação.',
                null,
                403
            );
        });

        // Recursos e rotas da API não encontrados: HTTP 404.
        // O Laravel converte ModelNotFoundException em NotFoundHttpException
        // antes de executar os renderers registados.
        $exceptions->render(function (
            NotFoundHttpException $exception,
            Request $request
        ) {
            if (!$request->is('api/*')) {
                return null;
            }

            $isMissingResource = $exception->getPrevious()
                instanceof ModelNotFoundException;

            return ApiResponse::error(
                $request,
                $isMissingResource ? 'RESOURCE_NOT_FOUND' : 'ROUTE_NOT_FOUND',
                $isMissingResource
                    ? 'O recurso solicitado não foi encontrado.'
                    : 'O endpoint solicitado não foi encontrado.',
                null,
                404
            );
        });

                // E-mail já registado: HTTP 409
        $exceptions->render(function (
            EmailAlreadyRegisteredException $exception,
            Request $request
        ) {
            if (!$request->is('api/*')) {
                return null;
            }

            return ApiResponse::error(
                $request,
                'EMAIL_ALREADY_REGISTERED',
                $exception->getMessage(),
                null,
                409
            );
        });

                // Chave de idempotência reutilizada com dados diferentes: HTTP 409
        $exceptions->render(function (
            IdempotencyKeyConflictException $exception,
            Request $request
        ) {
            if (!$request->is('api/*')) {
                return null;
            }

            return ApiResponse::error(
                $request,
                'IDEMPOTENCY_KEY_REUSED',
                $exception->getMessage(),
                null,
                409
            );
        });

        // Conflito de negócio: HTTP 409.
        $exceptions->render(function (
            ConflictHttpException $exception,
            Request $request
        ) {
            if (!$request->is('api/*')) {
                return null;
            }

            return ApiResponse::error(
                $request,
                'BUSINESS_CONFLICT',
                'A operação não pode ser concluída devido ao estado actual do recurso.',
                null,
                409
            );
        });

        // Erros inesperados: HTTP 500
        $exceptions->render(function (
            Throwable $exception,
            Request $request
        ) {
            if (!$request->is('api/*')) {
                return null;
            }

            return ApiResponse::error(
                $request,
                'INTERNAL_SERVER_ERROR',
                'Ocorreu um erro interno no servidor.',
                null,
                500
            );
        });

        // Garantir o cabeçalho de rastreabilidade nas respostas de erro.
        $exceptions->respond(function (Response $response) {
            $request = request();

            if ($request->is('api/*')) {
                $requestId = $request->attributes->get('request_id');

                if ($requestId) {
                    $response->headers->set('X-Request-ID', $requestId);
                }
            }

            return $response;
        });

    })->create();
