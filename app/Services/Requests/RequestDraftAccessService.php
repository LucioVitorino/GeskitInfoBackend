<?php

namespace App\Services\Requests;

use App\Models\RequestDraft;
use App\Models\RequestDraftOperationResult;
use App\Models\User;
use App\Models\UserSession;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class RequestDraftAccessService
{
    /**
     * Lock the technician first and the current session second. Every draft
     * service uses this order before locking a draft or its child records.
     *
     * @return array{0: User, 1: UserSession}
     */
    public function lockTechnicianAndSession(
        User $actor,
        int $sessionId
    ): array {
        $technician = User::query()
            ->whereKey($actor->getKey())
            ->lockForUpdate()
            ->firstOrFail();

        if ($technician->status !== 'ACTIVO') {
            throw new AuthenticationException();
        }

        if (! $technician->role()->where('name', 'TECNICO')->exists()) {
            throw new AccessDeniedHttpException(
                'Apenas utilizadores TECNICO podem gerir rascunhos.'
            );
        }

        $session = UserSession::query()
            ->whereKey($sessionId)
            ->where('user_id', $technician->getKey())
            ->lockForUpdate()
            ->first();

        $now = now();

        if (
            ! $session
            || $session->status !== UserSession::STATUS_ACTIVE
            || $session->expires_at->lessThanOrEqualTo($now)
        ) {
            throw new AuthenticationException();
        }

        return [$technician, $session];
    }

    public function lockOwnedDraft(User $technician, int $draftId): RequestDraft
    {
        return RequestDraft::query()
            ->whereKey($draftId)
            ->where('technician_user_id', $technician->getKey())
            ->lockForUpdate()
            ->firstOrFail();
    }

    public function isExpired(RequestDraft $draft, Carbon $now): bool
    {
        return $draft->last_activity_at
            ->copy()
            ->addMinutes(RequestDraft::INACTIVITY_TIMEOUT_MINUTES)
            ->lessThanOrEqualTo($now);
    }

    /**
     * Close pending operation results before making the draft terminal.
     * The migration trigger permits PENDENTE -> REJEITADA.
     */
    public function expireDraft(
        RequestDraft $draft,
        Carbon $now,
        string $resultCode = 'DRAFT_EXPIRED'
    ): void {
        if ($draft->status !== RequestDraft::STATUS_COMPOSING) {
            return;
        }

        $this->rejectPendingOperations($draft, $now, $resultCode);

        $draft->status = RequestDraft::STATUS_EXPIRED;
        $draft->save();
    }

    public function rejectPendingOperations(
        RequestDraft $draft,
        Carbon $now,
        string $resultCode
    ): void {
        $results = RequestDraftOperationResult::query()
            ->whereHas(
                'operation',
                fn ($query) => $query->where(
                    'request_draft_id',
                    $draft->getKey()
                )
            )
            ->where('status', RequestDraftOperationResult::STATUS_PENDING)
            ->orderBy('request_draft_operation_id')
            ->lockForUpdate()
            ->get();

        foreach ($results as $result) {
            $result->status = RequestDraftOperationResult::STATUS_REJECTED;
            $result->result_code = $resultCode;
            $result->response_body = [
                'status' => RequestDraftOperationResult::STATUS_REJECTED,
                'code' => $resultCode,
            ];
            $result->processed_at = $now;
            $result->save();
        }
    }
}
