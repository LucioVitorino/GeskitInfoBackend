<?php

namespace App\Services\Requests;

use App\Models\Equipment;
use App\Models\RequestDraft;
use App\Models\RequestDraftItem;
use App\Models\RequestDraftOperation;
use App\Models\RequestDraftOperationResult;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class RequestDraftOperationService
{
    public function __construct(
        private readonly RequestDraftAccessService $access
    ) {}

    /**
     * Receive one offline operation, persist its immutable payload and result,
     * then process every now-contiguous sequence in order.
     *
     * @param array{operation_id: string, sequence_number: int|string, operation_type: string, equipment_id: int|string} $input
     * @return array{draft: RequestDraft, operation: RequestDraftOperation, result: RequestDraftOperationResult, processed_results: list<RequestDraftOperationResult>}
     */
    public function submit(
        User $actor,
        int $sessionId,
        int $draftId,
        array $input
    ): array {
        $payload = $this->normalizePayload($input);
        $payloadHash = hash('sha256', json_encode(
            [
                'sequence_number' => $payload['sequence_number'],
                'operation_type' => $payload['operation_type'],
                'equipment_id' => $payload['equipment_id'],
            ],
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ));

        $outcome = DB::transaction(function () use (
            $actor,
            $sessionId,
            $draftId,
            $payload,
            $payloadHash
        ) {
            [$technician] = $this->access
                ->lockTechnicianAndSession($actor, $sessionId);
            $draft = $this->access->lockOwnedDraft($technician, $draftId);
            $now = now();
            $expired = $draft->status === RequestDraft::STATUS_COMPOSING
                && $this->access->isExpired($draft, $now);

            if ($expired) {
                $this->access->expireDraft($draft, $now);
            }

            $existing = RequestDraftOperation::query()
                ->where('request_draft_id', $draft->getKey())
                ->where('operation_id', $payload['operation_id'])
                ->lockForUpdate()
                ->first();

            if ($existing) {
                if (! hash_equals($existing->payload_hash, $payloadHash)) {
                    return ['uuid_conflict' => true];
                }

                $result = $existing->result()->lockForUpdate()->first();

                if (! $result) {
                    throw new \RuntimeException(
                        'A operação existente não possui resultado persistido.'
                    );
                }

                return [
                    'expired' => false,
                    'draft' => $draft,
                    'operation' => $existing,
                    'result' => $result,
                    'processed_results' => [],
                ];
            }

            if ($expired) {
                return ['expired' => true];
            }

            if ($draft->status !== RequestDraft::STATUS_COMPOSING) {
                throw new ConflictHttpException(
                    'Não são aceites operações para um rascunho terminal.'
                );
            }

            if ($this->access->isExpired($draft, $now)) {
                $this->access->expireDraft($draft, $now);

                return ['expired' => true];
            }

            $sequenceOwner = RequestDraftOperation::query()
                ->where('request_draft_id', $draft->getKey())
                ->where('sequence_number', $payload['sequence_number'])
                ->lockForUpdate()
                ->first();

            if ($sequenceOwner) {
                throw new ConflictHttpException(
                    'A sequência já pertence a outra operação do rascunho.'
                );
            }

            if (
                $payload['sequence_number']
                <= (int) $draft->last_processed_operation_sequence
            ) {
                throw new ConflictHttpException(
                    'A sequência da operação já foi ultrapassada.'
                );
            }

            $queuedOperations = $this->lockContiguousOperationsAfter(
                $draft,
                $payload['sequence_number']
            );
            $equipmentIds = collect([$payload['equipment_id']])
                ->merge(
                    collect($queuedOperations)
                        ->filter(
                            fn (array $entry) => $entry[1]->status
                                === RequestDraftOperationResult::STATUS_PENDING
                        )
                        ->map(
                            fn (array $entry) => (int) $entry[0]->equipment_id
                        )
                )
                ->unique()
                ->sort()
                ->values();
            $equipment = Equipment::query()
                ->whereIn('id', $equipmentIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $incomingEquipment = $equipment->get($payload['equipment_id']);

            if (! $incomingEquipment) {
                throw (new ModelNotFoundException())
                    ->setModel(Equipment::class, [$payload['equipment_id']]);
            }

            $operation = $draft->operations()->create([
                'technician_user_id' => $technician->getKey(),
                'submitted_by_session_id' => $sessionId,
                'equipment_id' => $payload['equipment_id'],
                'operation_id' => $payload['operation_id'],
                'sequence_number' => $payload['sequence_number'],
                'operation_type' => $payload['operation_type'],
                'payload_hash' => $payloadHash,
            ]);

            $initiallyRejected = $payload['operation_type']
                === RequestDraftOperation::TYPE_ADD
                && $incomingEquipment->status !== 'DISPONIVEL';
            $initialStatus = $initiallyRejected
                ? RequestDraftOperationResult::STATUS_REJECTED
                : RequestDraftOperationResult::STATUS_PENDING;
            $initialCode = $initiallyRejected
                ? 'EQUIPMENT_NOT_AVAILABLE'
                : null;

            $result = $operation->result()->create([
                'status' => $initialStatus,
                'result_code' => $initialCode,
                'response_body' => $initiallyRejected
                    ? [
                        'status' => RequestDraftOperationResult::STATUS_REJECTED,
                        'code' => $initialCode,
                    ]
                    : null,
                'processed_at' => $now,
            ]);

            $queue = (int) $payload['sequence_number']
                === (int) $draft->last_processed_operation_sequence + 1
                ? array_merge([[$operation, $result]], $queuedOperations)
                : [];
            $processedResults = $this->processContiguousOperations(
                $draft,
                $queue,
                $equipment,
                $now
            );

            $result->refresh();
            $wasDeferred = $result->status
                === RequestDraftOperationResult::STATUS_PENDING;
            $wasApplied = $result->status
                === RequestDraftOperationResult::STATUS_APPLIED;

            // A new accepted operation renews activity, including an
            // out-of-order operation that remains pending. Replays and
            // immediately rejected operations do not renew it.
            if ($wasDeferred || $wasApplied) {
                $draft->last_activity_at = $now;
            }

            $draft->save();

            return [
                'expired' => false,
                'draft' => $draft,
                'operation' => $operation,
                'result' => $result,
                'processed_results' => $processedResults,
            ];
        }, attempts: 3);

        if ($outcome['uuid_conflict'] ?? false) {
            throw new ConflictHttpException(
                'O UUID da operação já foi utilizado com outro conteúdo.'
            );
        }

        if ($outcome['expired'] ?? false) {
            throw new ConflictHttpException('O rascunho expirou por inactividade.');
        }

        return [
            'draft' => $outcome['draft']->fresh()->load('items.equipment'),
            'operation' => $outcome['operation']->fresh(),
            'result' => $outcome['result']->fresh(),
            'processed_results' => $outcome['processed_results'],
        ];
    }

    /**
     * Read a page of persisted operation results for an owned draft.
     * afterSequence is a page cursor, independent of the processed cursor.
     *
     * @return array{
     *   last_processed_operation_sequence: int,
     *   operations: Collection<int, RequestDraftOperation>
     * }
     */
    public function listOperations(
        User $actor,
        int $sessionId,
        int $draftId,
        int $afterSequence,
        int $limit
    ): array {
        return DB::transaction(function () use (
            $actor,
            $sessionId,
            $draftId,
            $afterSequence,
            $limit
        ) {
            [$technician] = $this->access
                ->lockTechnicianAndSession($actor, $sessionId);
            $draft = $this->access->lockOwnedDraft($technician, $draftId);
            $now = now();

            if (
                $draft->status === RequestDraft::STATUS_COMPOSING
                && $this->access->isExpired($draft, $now)
            ) {
                $this->access->expireDraft($draft, $now);
            }

            $operations = $draft->operations()
                ->with('result')
                ->where('sequence_number', '>', $afterSequence)
                ->orderBy('sequence_number')
                ->limit($limit)
                ->get();

            return [
                'last_processed_operation_sequence' => (int) $draft
                    ->last_processed_operation_sequence,
                'operations' => $operations,
            ];
        }, attempts: 3);
    }

    /**
     * Lock existing operations/results that become contiguous when the
     * submitted operation fills the next sequence.
     *
     * @return list<array{0: RequestDraftOperation, 1: RequestDraftOperationResult}>
     */
    private function lockContiguousOperationsAfter(
        RequestDraft $draft,
        int $incomingSequence
    ): array {
        if (
            $incomingSequence
            !== (int) $draft->last_processed_operation_sequence + 1
        ) {
            return [];
        }

        $queue = [];
        $sequence = $incomingSequence + 1;

        while (true) {
            $operation = RequestDraftOperation::query()
                ->where('request_draft_id', $draft->getKey())
                ->where('sequence_number', $sequence)
                ->lockForUpdate()
                ->first();

            if (! $operation) {
                break;
            }

            $result = $operation->result()->lockForUpdate()->first();

            if (! $result) {
                throw new \RuntimeException(
                    'Uma operação recebida não possui resultado persistido.'
                );
            }

            $queue[] = [$operation, $result];
            $sequence++;
        }

        return $queue;
    }

    /**
     * @param list<array{0: RequestDraftOperation, 1: RequestDraftOperationResult}> $queue
     * @param Collection<int, Equipment> $equipment
     * @return list<RequestDraftOperationResult>
     */
    private function processContiguousOperations(
        RequestDraft $draft,
        array $queue,
        Collection $equipment,
        $processedAt
    ): array {
        $processedResults = [];

        foreach ($queue as [$operation, $result]) {
            if ($result->status === RequestDraftOperationResult::STATUS_PENDING) {
                $this->applyOperation(
                    $draft,
                    $operation,
                    $result,
                    $equipment->get($operation->equipment_id),
                    $processedAt
                );
                $result->setRelation('operation', $operation);
                $processedResults[] = $result;
            }

            $draft->last_processed_operation_sequence =
                (int) $operation->sequence_number;
        }

        return $processedResults;
    }

    private function applyOperation(
        RequestDraft $draft,
        RequestDraftOperation $operation,
        RequestDraftOperationResult $result,
        ?Equipment $equipment,
        $processedAt
    ): void {
        if (! $equipment) {
            $this->reject($result, 'EQUIPMENT_NOT_FOUND', $processedAt);

            return;
        }

        if ($operation->operation_type === RequestDraftOperation::TYPE_ADD) {
            if ($equipment->status !== 'DISPONIVEL') {
                $this->reject($result, 'EQUIPMENT_NOT_AVAILABLE', $processedAt);

                return;
            }

            if (
                $draft->items()
                    ->where('equipment_id', $equipment->getKey())
                    ->exists()
            ) {
                $this->reject($result, 'EQUIPMENT_ALREADY_IN_DRAFT', $processedAt);

                return;
            }

            $draft->items()->create(['equipment_id' => $equipment->getKey()]);
            $this->complete($result, 'OPERATION_APPLIED', $processedAt);

            return;
        }

        $item = RequestDraftItem::query()
            ->where('request_draft_id', $draft->getKey())
            ->where('equipment_id', $equipment->getKey())
            ->lockForUpdate()
            ->first();

        if (! $item) {
            $this->reject($result, 'EQUIPMENT_NOT_IN_DRAFT', $processedAt);

            return;
        }

        $item->delete();
        $this->complete($result, 'OPERATION_APPLIED', $processedAt);
    }

    private function complete(
        RequestDraftOperationResult $result,
        string $code,
        $processedAt
    ): void {
        $result->status = RequestDraftOperationResult::STATUS_APPLIED;
        $result->result_code = $code;
        $result->response_body = [
            'status' => RequestDraftOperationResult::STATUS_APPLIED,
            'code' => $code,
        ];
        $result->processed_at = $processedAt;
        $result->save();
    }

    private function reject(
        RequestDraftOperationResult $result,
        string $code,
        $processedAt
    ): void {
        $result->status = RequestDraftOperationResult::STATUS_REJECTED;
        $result->result_code = $code;
        $result->response_body = [
            'status' => RequestDraftOperationResult::STATUS_REJECTED,
            'code' => $code,
        ];
        $result->processed_at = $processedAt;
        $result->save();
    }

    /** @return array{operation_id: string, sequence_number: int, operation_type: string, equipment_id: int} */
    private function normalizePayload(array $input): array
    {
        $errors = [];
        $operationId = $input['operation_id'] ?? null;
        $sequence = filter_var(
            $input['sequence_number'] ?? null,
            FILTER_VALIDATE_INT
        );
        $equipmentId = filter_var(
            $input['equipment_id'] ?? null,
            FILTER_VALIDATE_INT
        );
        $type = $input['operation_type'] ?? null;

        if (! is_string($operationId) || ! Str::isUuid($operationId)) {
            $errors['operation_id'][] = 'O identificador da operação deve ser um UUID válido.';
        }

        if ($sequence === false || $sequence < 1) {
            $errors['sequence_number'][] = 'A sequência deve ser um inteiro positivo.';
        }

        if ($equipmentId === false || $equipmentId < 1) {
            $errors['equipment_id'][] = 'O equipamento deve ser um identificador positivo.';
        }

        if (! in_array($type, [
            RequestDraftOperation::TYPE_ADD,
            RequestDraftOperation::TYPE_REMOVE,
        ], true)) {
            $errors['operation_type'][] = 'A operação deve ser ADICIONAR ou REMOVER.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'operation_id' => Str::lower($operationId),
            'sequence_number' => $sequence,
            'operation_type' => $type,
            'equipment_id' => $equipmentId,
        ];
    }
}
