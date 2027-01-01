<?php

namespace App\Services\Requests;

use App\Models\RequestDraft;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class RequestDraftService
{
    public function __construct(
        private readonly RequestDraftAccessService $access
    ) {}

    /**
     * Return the technician's active draft or create one under the current
     * active session. The original session remains unchanged on recovery.
     */
    public function openOrCreate(User $actor, int $sessionId): RequestDraft
    {
        return DB::transaction(function () use ($actor, $sessionId) {
            [$technician, $session] = $this->access
                ->lockTechnicianAndSession($actor, $sessionId);

            $now = now();
            $draft = RequestDraft::query()
                ->where('technician_user_id', $technician->getKey())
                ->where('status', RequestDraft::STATUS_COMPOSING)
                ->lockForUpdate()
                ->first();

            if ($draft && $this->access->isExpired($draft, $now)) {
                $this->access->expireDraft($draft, $now);
                $draft = null;
            }

            if (! $draft) {
                $draft = RequestDraft::query()->create([
                    'technician_user_id' => $technician->getKey(),
                    'user_session_id' => $session->getKey(),
                    'status' => RequestDraft::STATUS_COMPOSING,
                    'last_activity_at' => $now,
                    'last_processed_operation_sequence' => 0,
                ]);
            }

            return $draft->load('items.equipment');
        }, attempts: 3);
    }

    /**
     * Read an owned active draft without renewing its inactivity deadline.
     */
    public function findActive(
        User $actor,
        int $sessionId,
        int $draftId
    ): RequestDraft {
        $outcome = DB::transaction(function () use (
            $actor,
            $sessionId,
            $draftId
        ) {
            [$technician] = $this->access
                ->lockTechnicianAndSession($actor, $sessionId);
            $draft = $this->access->lockOwnedDraft($technician, $draftId);
            $now = now();

            if ($draft->status === RequestDraft::STATUS_COMPOSING) {
                if ($this->access->isExpired($draft, $now)) {
                    $this->access->expireDraft($draft, $now);

                    return ['expired' => true, 'draft' => null];
                }

                return ['expired' => false, 'draft' => $draft];
            }

            return ['expired' => false, 'draft' => $draft];
        }, attempts: 3);

        if ($outcome['expired']) {
            throw new ConflictHttpException('O rascunho expirou por inactividade.');
        }

        /** @var RequestDraft $draft */
        $draft = $outcome['draft'];

        if ($draft->status !== RequestDraft::STATUS_COMPOSING) {
            throw new ConflictHttpException(
                'O rascunho já não está em composição.'
            );
        }

        return $draft->load('items.equipment');
    }

    /**
     * Cancel a composing draft and remove its current composition. Operation
     * and result rows remain as historical records.
     */
    public function cancel(
        User $actor,
        int $sessionId,
        int $draftId
    ): RequestDraft {
        $outcome = DB::transaction(function () use (
            $actor,
            $sessionId,
            $draftId
        ) {
            [$technician] = $this->access
                ->lockTechnicianAndSession($actor, $sessionId);
            $draft = $this->access->lockOwnedDraft($technician, $draftId);
            $now = now();

            if ($draft->status === RequestDraft::STATUS_CANCELLED) {
                return ['expired' => false, 'draft' => $draft];
            }

            if ($draft->status !== RequestDraft::STATUS_COMPOSING) {
                throw new ConflictHttpException(
                    'Apenas um rascunho em composição pode ser cancelado.'
                );
            }

            if ($this->access->isExpired($draft, $now)) {
                $this->access->expireDraft($draft, $now);

                return ['expired' => true, 'draft' => null];
            }

            // The item trigger permits deletion while the parent is composing.
            $draft->items()->delete();
            $this->access->rejectPendingOperations(
                $draft,
                $now,
                'DRAFT_CANCELLED'
            );

            $draft->status = RequestDraft::STATUS_CANCELLED;
            $draft->save();

            return ['expired' => false, 'draft' => $draft];
        }, attempts: 3);

        if ($outcome['expired']) {
            throw new ConflictHttpException('O rascunho expirou por inactividade.');
        }

        return $outcome['draft']->load('items.equipment');
    }
}
