<?php

namespace App\Services\Requests;

use App\Models\Equipment;
use App\Models\EquipmentRequest;
use App\Models\RequestCode;
use App\Models\RequestCodeEvent;
use App\Models\RequestDraft;
use App\Models\RequestDraftOperationResult;
use App\Models\RequestItem;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class RequestDraftSubmissionService
{
    private const CODE_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    private const CODE_GENERATION_ATTEMPTS = 5;

    public function __construct(
        private readonly RequestDraftAccessService $access
    ) {}

    public function authorize(User $actor, int $sessionId, int $draftId): void
    {
        DB::transaction(function () use ($actor, $sessionId, $draftId): void {
            [$technician] = $this->access
                ->lockTechnicianAndSession($actor, $sessionId);
            $this->access->lockOwnedDraft($technician, $draftId);
        });
    }

    /**
     * @return array{request: EquipmentRequest, created: bool, expired: false}|array{request: null, created: false, expired: true}
     */
    public function submit(
        User $actor,
        int $sessionId,
        int $draftId
    ): array {
        return DB::transaction(function () use (
            $actor,
            $sessionId,
            $draftId
        ): array {
            [$technician] = $this->access
                ->lockTechnicianAndSession($actor, $sessionId);
            $draft = $this->access->lockOwnedDraft($technician, $draftId);

            if ($draft->status === RequestDraft::STATUS_REGISTERED) {
                $request = $this->findRequestForDraft($draft);

                if (! $request) {
                    throw new RuntimeException(
                        'Um rascunho registado não possui pedido associado.'
                    );
                }

                return [
                    'request' => $request,
                    'created' => false,
                    'expired' => false,
                ];
            }

            if ($draft->status !== RequestDraft::STATUS_COMPOSING) {
                throw new ConflictHttpException(
                    'Apenas um rascunho em composição pode ser submetido.'
                );
            }

            $now = now();

            if ($this->access->isExpired($draft, $now)) {
                $this->access->expireDraft($draft, $now);

                return [
                    'request' => null,
                    'created' => false,
                    'expired' => true,
                ];
            }

            $this->assertOperationsAreComplete($draft);

            $draftItems = $draft->items()
                ->orderBy('equipment_id')
                ->lockForUpdate()
                ->get();

            if ($draftItems->isEmpty()) {
                throw new ConflictHttpException(
                    'Não é possível submeter um rascunho sem equipamentos.'
                );
            }

            $equipmentIds = $draftItems
                ->pluck('equipment_id')
                ->map(fn ($id) => (int) $id);

            if ($equipmentIds->unique()->count() !== $draftItems->count()) {
                throw new ConflictHttpException(
                    'A composição contém equipamentos duplicados.'
                );
            }

            $equipmentIds = $equipmentIds->sort()->values();
            $equipment = Equipment::query()
                ->whereIn('id', $equipmentIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($equipment->count() !== $equipmentIds->count()) {
                throw new ConflictHttpException(
                    'Um ou mais equipamentos da composição já não existem.'
                );
            }

            foreach ($equipment as $item) {
                if ($item->status !== 'DISPONIVEL') {
                    throw new ConflictHttpException(
                        'Todos os equipamentos devem estar disponíveis.'
                    );
                }
            }

            $hasActiveRequest = RequestItem::query()
                ->select('request_items.id')
                ->join(
                    'requests',
                    'requests.id',
                    '=',
                    'request_items.request_id'
                )
                ->whereIn('request_items.equipment_id', $equipmentIds)
                ->whereIn('requests.status', [
                    EquipmentRequest::STATUS_AWAITING_PICKUP,
                    EquipmentRequest::STATUS_PENDING,
                ])
                ->whereNull('requests.deleted_at')
                ->lockForUpdate()
                ->first();

            if ($hasActiveRequest) {
                throw new ConflictHttpException(
                    'Um ou mais equipamentos já pertencem a outro pedido activo.'
                );
            }

            if ($this->findRequestForDraft($draft)) {
                throw new RuntimeException(
                    'Existe um pedido associado a um rascunho ainda em composição.'
                );
            }

            $request = EquipmentRequest::query()->create([
                'request_draft_id' => $draft->getKey(),
                'technician_user_id' => $technician->getKey(),
                'created_by_session_id' => $sessionId,
                'solicitante_user_id' => null,
                'status' => EquipmentRequest::STATUS_AWAITING_PICKUP,
            ]);

            foreach ($draftItems as $draftItem) {
                RequestItem::query()->create([
                    'request_id' => $request->getKey(),
                    'equipment_id' => $draftItem->equipment_id,
                ]);
            }

            $code = $this->createUniqueCode($request->getKey());
            RequestCodeEvent::query()->create([
                'request_code_id' => $code->getKey(),
                'actor_user_id' => $technician->getKey(),
                'event_type' => RequestCodeEvent::EVENT_ISSUED,
            ]);

            $draft->status = RequestDraft::STATUS_REGISTERED;
            $draft->save();

            $request->load(['items', 'code']);

            return [
                'request' => $request,
                'created' => true,
                'expired' => false,
            ];
        }, attempts: 3);
    }

    private function assertOperationsAreComplete(RequestDraft $draft): void
    {
        $operations = $draft->operations()
            ->orderBy('sequence_number')
            ->lockForUpdate()
            ->get();
        $expectedSequence = 1;

        foreach ($operations as $operation) {
            $result = $operation->result()
                ->lockForUpdate()
                ->first();

            if (! $result) {
                throw new RuntimeException(
                    'Uma operação do rascunho não possui resultado persistido.'
                );
            }

            if (
                $result->status
                === RequestDraftOperationResult::STATUS_PENDING
            ) {
                throw new ConflictHttpException(
                    'O rascunho possui operações pendentes.'
                );
            }

            if ((int) $operation->sequence_number !== $expectedSequence) {
                throw new ConflictHttpException(
                    'O cursor do rascunho não cobre todas as sequências recebidas.'
                );
            }

            $expectedSequence++;
        }

        $lastContiguousSequence = $expectedSequence - 1;

        if (
            $lastContiguousSequence
            !== (int) $draft->last_processed_operation_sequence
        ) {
            throw new ConflictHttpException(
                'O cursor do rascunho não cobre todas as sequências recebidas.'
            );
        }
    }

    private function findRequestForDraft(
        RequestDraft $draft
    ): ?EquipmentRequest {
        $request = EquipmentRequest::withTrashed()
            ->where('request_draft_id', $draft->getKey())
            ->lockForUpdate()
            ->first();

        if (! $request) {
            return null;
        }

        $items = RequestItem::query()
            ->where('request_id', $request->getKey())
            ->orderBy('equipment_id')
            ->lockForUpdate()
            ->get();
        $code = RequestCode::query()
            ->where('request_id', $request->getKey())
            ->lockForUpdate()
            ->first();

        if (! $code || $items->isEmpty()) {
            throw new RuntimeException(
                'O pedido registado não possui código ou itens definitivos.'
            );
        }

        $request->setRelation('items', $items);
        $request->setRelation('code', $code);

        return $request;
    }

    private function createUniqueCode(int $requestId): RequestCode
    {
        for ($attempt = 0; $attempt < self::CODE_GENERATION_ATTEMPTS; $attempt++) {
            try {
                return RequestCode::query()->create([
                    'request_id' => $requestId,
                    'public_code' => $this->generatePublicCode(),
                ]);
            } catch (QueryException $exception) {
                if (! $this->isPublicCodeUniqueViolation($exception)) {
                    throw $exception;
                }
            }
        }

        throw new RuntimeException(
            'Não foi possível gerar um código público único após várias tentativas.'
        );
    }

    protected function generatePublicCode(): string
    {
        $code = 'PED-';
        $alphabetLength = strlen(self::CODE_ALPHABET) - 1;

        for ($position = 0; $position < 8; $position++) {
            $code .= self::CODE_ALPHABET[random_int(0, $alphabetLength)];
        }

        return $code;
    }

    private function isPublicCodeUniqueViolation(
        QueryException $exception
    ): bool {
        $driver = $exception->getConnectionDetails()['driver'] ?? null;
        $errorInfo = $exception->errorInfo
            ?? $exception->getPrevious()?->errorInfo
            ?? [];
        $nativeCode = $errorInfo[1] ?? null;
        $message = $exception->getMessage();

        if ($driver === 'mysql') {
            return $nativeCode === 1062
                && str_contains($message, 'request_codes_public_code_unique');
        }

        if (
            $driver !== 'sqlite'
            || ! in_array($nativeCode, [19, 2067], true)
        ) {
            return false;
        }

        return preg_match(
            '/unique constraint failed:\s*request_codes\.public_code/i',
            $message
        ) === 1;
    }
}
