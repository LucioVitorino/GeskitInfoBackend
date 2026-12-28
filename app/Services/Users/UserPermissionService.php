<?php

namespace App\Services\Users;

use App\Models\Permission;
use App\Models\User;
use App\Models\UserPermission;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

class UserPermissionService
{
    public function __construct(
        private readonly UserAuditService $auditService
    ) {
    }

    /**
     * Verifica se um utilizador possui determinada permissão.
     *
     * O Técnico Master activo possui automaticamente todas as permissões.
     */
    public function hasPermission(
        User $user,
        string $permissionName
    ): bool {
        $currentUser = User::query()
            ->with('role')
            ->find($user->id);

        if (!$currentUser || $currentUser->status !== 'ACTIVO') {
            return false;
        }

        if ($this->isTechnicianMaster($currentUser)) {
            return true;
        }

        if ($currentUser->role?->name !== 'TECNICO') {
            return false;
        }

        return UserPermission::query()
            ->where('user_id', $currentUser->id)
            ->where('status', 'ACTIVA')
            ->whereHas('permission', function ($query) use ($permissionName) {
                $query->where('name', $permissionName);
            })
            ->exists();
    }

    /**
     * Concede uma permissão a um Técnico activo.
     *
     * Apenas um Técnico Master activo pode executar esta operação.
     */
    public function grant(
        User $actor,
        User $target,
        string $permissionName
    ): UserPermission {
        return DB::transaction(function () use (
            $actor,
            $target,
            $permissionName
        ) {
            [$lockedActor, $lockedTarget] = $this->lockUsers(
                $actor->id,
                $target->id
            );

            $this->ensureMasterTechnician($lockedActor);
            $this->ensureActiveTechnician($lockedTarget);

            $permission = Permission::query()
                ->where('name', $permissionName)
                ->firstOrFail();

            $assignment = UserPermission::query()
                ->where('user_id', $lockedTarget->id)
                ->where('permission_id', $permission->id)
                ->lockForUpdate()
                ->first();

            if ($assignment && $assignment->status === 'ACTIVA') {
                return $assignment;
            }

            $oldValues = $assignment ? [
                'permission' => $permissionName,
                'status' => $assignment->status,
                'granted_by_user_id' => $assignment->granted_by_user_id,
                'revoked_by_user_id' => $assignment->revoked_by_user_id,
                'granted_at' => $assignment->granted_at,
                'revoked_at' => $assignment->revoked_at,
            ] : null;

            $now = now();

            if (!$assignment) {
                $assignment = UserPermission::create([
                    'user_id' => $lockedTarget->id,
                    'permission_id' => $permission->id,
                    'granted_by_user_id' => $lockedActor->id,
                    'status' => 'ACTIVA',
                    'granted_at' => $now,
                ]);
            } else {
                $assignment->update([
                    'granted_by_user_id' => $lockedActor->id,
                    'revoked_by_user_id' => null,
                    'status' => 'ACTIVA',
                    'granted_at' => $now,
                    'revoked_at' => null,
                ]);
            }

            $this->auditService->record(
                $lockedActor,
                $lockedTarget,
                'PERMISSION_GRANTED',
                $oldValues,
                [
                    'permission' => $permissionName,
                    'status' => 'ACTIVA',
                    'granted_by_user_id' => $lockedActor->id,
                    'granted_at' => $now->toISOString(),
                ]
            );

            return $assignment;
        });
    }

    /**
     * Revoga uma permissão atribuída a um Técnico.
     */
    public function revoke(
        User $actor,
        User $target,
        string $permissionName
    ): UserPermission {
        return DB::transaction(function () use (
            $actor,
            $target,
            $permissionName
        ) {
            [$lockedActor, $lockedTarget] = $this->lockUsers(
                $actor->id,
                $target->id
            );

            $this->ensureMasterTechnician($lockedActor);
            $this->ensureActiveTechnician($lockedTarget);

            $permission = Permission::query()
                ->where('name', $permissionName)
                ->firstOrFail();

            $assignment = UserPermission::query()
                ->where('user_id', $lockedTarget->id)
                ->where('permission_id', $permission->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($assignment->status === 'REVOGADA') {
                return $assignment;
            }

            $now = now();

            $oldValues = [
                'permission' => $permissionName,
                'status' => $assignment->status,
                'granted_by_user_id' => $assignment->granted_by_user_id,
                'granted_at' => $assignment->granted_at,
            ];

            $assignment->update([
                'status' => 'REVOGADA',
                'revoked_by_user_id' => $lockedActor->id,
                'revoked_at' => $now,
            ]);

            $this->auditService->record(
                $lockedActor,
                $lockedTarget,
                'PERMISSION_REVOKED',
                $oldValues,
                [
                    'permission' => $permissionName,
                    'status' => 'REVOGADA',
                    'revoked_by_user_id' => $lockedActor->id,
                    'revoked_at' => $now->toISOString(),
                ]
            );

            return $assignment;
        });
    }

    /**
     * Obtém os utilizadores com bloqueio transaccional.
     *
     * A ordenação dos IDs reduz o risco de deadlocks.
     */
    private function lockUsers(
        int $actorId,
        int $targetId
    ): array {
        $users = User::query()
            ->with('role')
            ->whereIn('id', array_unique([$actorId, $targetId]))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $actor = $users->get($actorId);
        $target = $users->get($targetId);

        if (!$actor || !$target) {
            throw (new ModelNotFoundException())
                ->setModel(User::class);
        }

        return [$actor, $target];
    }

    /**
     * Confirma que o utilizador é um Técnico Master activo.
     */
    private function ensureMasterTechnician(User $user): void
    {
        if (!$this->isTechnicianMaster($user)) {
            throw new AuthorizationException(
                'Apenas um Técnico Master activo pode gerir permissões.'
            );
        }
    }

    /**
     * Confirma que o destinatário é um Técnico activo
     * que não possui o privilégio de Técnico Master.
     */
    private function ensureActiveTechnician(User $user): void
    {
        if (
            $user->status !== 'ACTIVO'
            || $user->role?->name !== 'TECNICO'
        ) {
            throw new AuthorizationException(
                'A permissão só pode ser atribuída a um Técnico activo.'
            );
        }

        if ($user->is_master_technician) {
            throw new AuthorizationException(
                'O Técnico Master possui todas as permissões automaticamente.'
            );
        }
    }

    /**
     * Verifica o privilégio administrativo de Técnico Master.
     */
    private function isTechnicianMaster(User $user): bool
    {
        return $user->status === 'ACTIVO'
            && $user->is_master_technician
            && $user->role?->name === 'TECNICO';
    }
}
