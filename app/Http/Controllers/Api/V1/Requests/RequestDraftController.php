<?php

namespace App\Http\Controllers\Api\V1\Requests;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Requests\RequestDraftOperationResource;
use App\Http\Resources\Api\V1\Requests\RequestDraftOperationResultResource;
use App\Http\Resources\Api\V1\Requests\RequestDraftResource;
use App\Http\Resources\Api\V1\Requests\SubmittedRequestResource;
use App\Models\User;
use App\Services\Idempotency\IdempotencyService;
use App\Services\Requests\RequestDraftOperationService;
use App\Services\Requests\RequestDraftService;
use App\Services\Requests\RequestDraftSubmissionService;
use App\Support\ApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RequestDraftController extends Controller
{
    public function __construct(
        private readonly RequestDraftService $drafts,
        private readonly RequestDraftOperationService $operations
    ) {}

    public function active(Request $request): JsonResponse
    {
        [$actor, $sessionId] = $this->authenticatedContext($request);
        $draft = $this->drafts->openOrCreate($actor, $sessionId);

        return ApiResponse::success(
            (new RequestDraftResource($draft))->resolve($request),
            'Rascunho activo obtido com sucesso.'
        );
    }

    public function show(Request $request, int $draftId): JsonResponse
    {
        [$actor, $sessionId] = $this->authenticatedContext($request);
        $draft = $this->drafts->findActive($actor, $sessionId, $draftId);

        return ApiResponse::success(
            (new RequestDraftResource($draft))->resolve($request),
            'Rascunho obtido com sucesso.'
        );
    }

    public function storeOperation(
        Request $request,
        int $draftId
    ): JsonResponse {
        [$actor, $sessionId] = $this->authenticatedContext($request);
        $outcome = $this->operations->submit(
            $actor,
            $sessionId,
            $draftId,
            $request->only([
                'operation_id',
                'sequence_number',
                'operation_type',
                'equipment_id',
            ])
        );

        return ApiResponse::success([
            'draft' => (new RequestDraftResource($outcome['draft']))
                ->resolve($request),
            'operation' => (new RequestDraftOperationResource($outcome['operation']))
                ->resolve($request),
            'result' => (new RequestDraftOperationResultResource($outcome['result']))
                ->resolve($request),
            'processed_results' => RequestDraftOperationResultResource::collection(
                $outcome['processed_results']
            )->resolve($request),
        ], 'Operação do rascunho recebida com sucesso.');
    }

    /**
     * after_sequence is the last operation sequence in the previous page.
     * The processed cursor is returned separately; if it advances, clients
     * must rescan from their previously stored processed cursor.
     */
    public function indexOperations(
        Request $request,
        int $draftId
    ): JsonResponse {
        [$actor, $sessionId] = $this->authenticatedContext($request);
        $filters = $request->validate([
            'after_sequence' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $page = $this->operations->listOperations(
            $actor,
            $sessionId,
            $draftId,
            (int) ($filters['after_sequence'] ?? 0),
            (int) ($filters['limit'] ?? 100)
        );

        return ApiResponse::success([
            'last_processed_operation_sequence' => $page[
                'last_processed_operation_sequence'
            ],
            'operations' => RequestDraftOperationResource::collection(
                $page['operations']
            )->resolve($request),
        ], 'Operações do rascunho obtidas com sucesso.');
    }

    public function cancel(Request $request, int $draftId): JsonResponse
    {
        [$actor, $sessionId] = $this->authenticatedContext($request);
        $draft = $this->drafts->cancel($actor, $sessionId, $draftId);

        return ApiResponse::success(
            (new RequestDraftResource($draft))->resolve($request),
            'Rascunho cancelado com sucesso.'
        );
    }

    public function submit(
        Request $request,
        int $draftId,
        RequestDraftSubmissionService $submissions,
        IdempotencyService $idempotency
    ): JsonResponse {
        [$actor, $sessionId] = $this->authenticatedContext($request);
        $this->validateEmptySubmissionBody($request);

        $key = trim((string) $request->header('Idempotency-Key', ''));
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

        return $idempotency->execute(
            $key,
            'technician:'.$actor->getKey(),
            'POST:/api/v1/request-drafts/{draftId}/submit',
            ['draft_id' => $draftId],
            function () use (
                $request,
                $actor,
                $sessionId,
                $draftId,
                $submissions
            ): JsonResponse {
                $outcome = $submissions->submit(
                    $actor,
                    $sessionId,
                    $draftId
                );

                if ($outcome['expired']) {
                    return ApiResponse::error(
                        $request,
                        'BUSINESS_CONFLICT',
                        'O rascunho expirou por inactividade.',
                        null,
                        409
                    );
                }

                return ApiResponse::success(
                    (new SubmittedRequestResource($outcome['request']))
                        ->resolve($request),
                    $outcome['created']
                        ? 'Pedido submetido com sucesso.'
                        : 'Pedido existente recuperado com sucesso.',
                    $outcome['created'] ? 201 : 200
                );
            },
            fn () => $submissions->authorize(
                $actor,
                $sessionId,
                $draftId
            )
        );
    }

    /**
     * @return array{0: User, 1: int}
     */
    private function authenticatedContext(Request $request): array
    {
        $actor = $request->user();
        $accessToken = $actor instanceof User
            ? $actor->currentAccessToken()
            : null;
        $sessionId = $accessToken && isset($accessToken->user_session_id)
            ? $accessToken->user_session_id
            : null;

        if (! ($actor instanceof User) || ! is_numeric($sessionId)) {
            throw new AuthenticationException;
        }

        return [$actor, (int) $sessionId];
    }

    private function validateEmptySubmissionBody(Request $request): void
    {
        $content = trim($request->getContent());

        if ($content === '') {
            return;
        }

        try {
            $body = json_decode(
                $content,
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (\JsonException) {
            throw ValidationException::withMessages([
                'body' => 'O endpoint de submissão não aceita corpo no pedido.',
            ]);
        }

        if ($body !== []) {
            throw ValidationException::withMessages([
                'body' => 'O endpoint de submissão não aceita corpo no pedido.',
            ]);
        }
    }
}
