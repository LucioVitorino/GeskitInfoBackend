<?php

namespace App\Services\Users;

use App\Models\User;
use App\Models\UserRole;
use App\Models\Department;
use App\Exceptions\EmailAlreadyRegisteredException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class UserManagementService
{
    public function __construct(
        private readonly UserAuditService $auditService,
        private readonly UserPermissionService $permissionService
    ) {
    }

    /**
     * Actualizar os dados pessoais do próprio utilizador.
     */
    public function updateProfile(
        User $actor,
        User $target,
        array $data
    ): User {
        if ($actor->id !== $target->id) {
            throw new AuthorizationException(
                'Só é permitido actualizar o próprio perfil.'
            );
        }

        if (array_key_exists('department_id', $data)) {
            throw new AuthorizationException(
                'Não é permitido alterar o próprio departamento.'
            );
        }

        return DB::transaction(function () use ($actor, $target, $data) {
            $lockedTarget = User::query()
                ->lockForUpdate()
                ->findOrFail($target->id);

            $oldValues = [];
            $newValues = [];

            foreach (['full_name', 'email'] as $field) {
                if (!array_key_exists($field, $data)) {
                    continue;
                }

                $value = $field === 'full_name'
                    ? trim($data[$field])
                    : mb_strtolower(trim($data[$field]));

                if ($field === 'email') {
                    $emailExists = User::query()
                        ->where('email', $value)
                        ->where('id', '!=', $lockedTarget->id)
                        ->exists();

                    if ($emailExists) {
                        throw new EmailAlreadyRegisteredException();
                    }
                }

                if ($lockedTarget->{$field} !== $value) {
                    $oldValues[$field] = $lockedTarget->{$field};
                    $newValues[$field] = $value;

                    $lockedTarget->{$field} = $value;
                }
            }

            if (!empty($newValues)) {
                try {
                    $lockedTarget->save();
                } catch (QueryException $exception) {
                    if (!$this->isUsersEmailUniqueViolation($exception)) {
                        throw $exception;
                    }

                    throw new EmailAlreadyRegisteredException();
                }

                $this->auditService->record(
                    $lockedTarget,
                    $lockedTarget,
                    'USER_PROFILE_UPDATED',
                    $oldValues,
                    $newValues
                );
            }

            return $lockedTarget->load([
                'department:id,name',
                'role:id,name',
            ]);
        });
    }

    /**
     * Alterar o departamento de outro utilizador.
     *
     * Exige users.department.update,
     * excepto para o Técnico Master activo.
     */
    public function updateDepartment(
        User $actor,
        User $target,
        int $departmentId
    ): User {
        if ($actor->id === $target->id) {
            throw new AuthorizationException(
                'Não é permitido alterar o próprio departamento.'
            );
        }

        return DB::transaction(function () use (
            $actor,
            $target,
            $departmentId
        ) {
            $users = User::query()
                ->whereIn('id', [$actor->id, $target->id])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lockedActor = $users->get($actor->id);
            $lockedTarget = $users->get($target->id);

            if (!$lockedActor || !$lockedTarget) {
                throw (new ModelNotFoundException())
                    ->setModel(User::class);
            }

            if (!$this->permissionService->hasPermission(
                $lockedActor,
                'users.department.update'
            )) {
                throw new AuthorizationException(
                    'Não possui autorização para alterar o departamento de outro utilizador.'
                );
            }

            $department = Department::query()
                ->where('id', $departmentId)
                ->where('status', 'ACTIVO')
                ->firstOrFail();

            if ($lockedTarget->department_id === $department->id) {
                return $lockedTarget->load([
                    'department:id,name',
                    'role:id,name',
                ]);
            }

            $oldDepartmentId = $lockedTarget->department_id;

            $lockedTarget->department()->associate($department);
            $lockedTarget->save();

            $this->auditService->record(
                $lockedActor,
                $lockedTarget,
                'USER_DEPARTMENT_UPDATED',
                [
                    'department_id' => $oldDepartmentId,
                ],
                [
                    'department_id' => $department->id,
                ]
            );

            return $lockedTarget->load([
                'department:id,name',
                'role:id,name',
            ]);
        });
    }

    /**
     * Alterar o perfil funcional de um utilizador.
     */
    public function updateRole(
        User $actor,
        User $target,
        string $newRoleName
    ): User {
        return DB::transaction(function () use (
            $actor,
            $target,
            $newRoleName
        ) {
            // Serializar operações que possam afectar os Técnicos Master.
            $lockedMasters = $this->lockMasterTechnicians();

            $this->ensureMasterTechnician($actor);

            if ($actor->id === $target->id) {
                throw new AuthorizationException(
                    'Não é permitido alterar o próprio perfil funcional.'
                );
            }

            $lockedTarget = User::query()
                ->lockForUpdate()
                ->findOrFail($target->id);

            $lockedTarget->load('role');

            $newRole = UserRole::query()
                ->where('name', $newRoleName)
                ->firstOrFail();

            $oldValues = [
                'role' => $lockedTarget->role?->name,
                'is_master_technician' => $lockedTarget->is_master_technician,
            ];

            $roleChanged = $oldValues['role'] !== $newRoleName;

            $mustRemoveMasterFlag = (
                $lockedTarget->is_master_technician
                && $newRoleName !== 'TECNICO'
            );

            if (!$roleChanged && !$mustRemoveMasterFlag) {
                return $lockedTarget->load([
                    'department:id,name',
                    'role:id,name',
                ]);
            }

            if ($mustRemoveMasterFlag) {
                if (
                    $lockedTarget->status === 'ACTIVO'
                    && $this->countActiveMasters($lockedMasters) <= 1
                ) {
                    throw new ConflictHttpException(
                        'Não é possível alterar o perfil do último Técnico Master activo.'
                    );
                }

                $lockedTarget->is_master_technician = false;
            }

            if ($roleChanged) {
                $lockedTarget->role()->associate($newRole);
            }

            $lockedTarget->save();

            $this->auditService->record(
                $actor,
                $lockedTarget,
                'USER_ROLE_UPDATED',
                $oldValues,
                [
                    'role' => $newRoleName,
                    'is_master_technician' => $lockedTarget->is_master_technician,
                ]
            );

            return $lockedTarget->load([
                'department:id,name',
                'role:id,name',
            ]);
        });
    }

    /**
     * Alterar o estado de uma conta.
     */
    public function updateStatus(
        User $actor,
        User $target,
        string $newStatus
    ): User {
        return DB::transaction(function () use (
            $actor,
            $target,
            $newStatus
        ) {
            // Serializar operações que possam afectar os Técnicos Master.
            $lockedMasters = $this->lockMasterTechnicians();

            $this->ensureMasterTechnician($actor);

            $lockedTarget = User::query()
                ->lockForUpdate()
                ->findOrFail($target->id);

            $oldStatus = $lockedTarget->status;

            if ($oldStatus === $newStatus) {
                return $lockedTarget->load([
                    'department:id,name',
                    'role:id,name',
                ]);
            }

            if (
                $newStatus === 'INACTIVO'
                && $lockedTarget->is_master_technician
                && $oldStatus === 'ACTIVO'
                && $this->countActiveMasters($lockedMasters) <= 1
            ) {
                throw new ConflictHttpException(
                    'Não é possível desactivar o último Técnico Master activo.'
                );
            }

            $lockedTarget->status = $newStatus;
            $lockedTarget->save();

            $this->auditService->record(
                $actor,
                $lockedTarget,
                'USER_STATUS_UPDATED',
                ['status' => $oldStatus],
                ['status' => $newStatus]
            );

            return $lockedTarget->load([
                'department:id,name',
                'role:id,name',
            ]);
        });
    }

    /**
     * Bloquear todos os registos de Técnicos Master
     * por ordem crescente de ID.
     *
     * Permite serializar operações que possam remover
     * o último Técnico Master activo.
     */
    private function lockMasterTechnicians(): Collection
    {
        return User::query()
            ->where('is_master_technician', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * Contar os Técnicos Master activos nos registos bloqueados.
     */
    private function countActiveMasters(Collection $masters): int
    {
        return $masters
            ->where('status', 'ACTIVO')
            ->count();
    }

    /**
     * Confirmar se o actor é Técnico Master activo.
     */
    private function ensureMasterTechnician(User $actor): void
    {
        $currentActor = User::query()
            ->with('role')
            ->lockForUpdate()
            ->findOrFail($actor->id);

        if (
            $currentActor->role?->name !== 'TECNICO'
            || !$currentActor->is_master_technician
            || $currentActor->status !== 'ACTIVO'
        ) {
            throw new AuthorizationException(
                'Esta operação exige permissões de Técnico Master activo.'
            );
        }
    }

    private function isUsersEmailUniqueViolation(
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
                && str_contains($message, 'users_email_unique');
        }

        if ($driver !== 'sqlite' || !in_array($nativeCode, [19, 2067], true)) {
            return false;
        }

        if (!preg_match(
            '/unique constraint failed:\s*([^\r\n(]+)/i',
            $message,
            $matches
        )) {
            return false;
        }

        $columns = array_map(
            static fn (string $column): string => strtolower(trim(
                $column,
                " `\"[]\t\n\r\0\x0B"
            )),
            explode(',', $matches[1])
        );

        return $columns === ['users.email'];
    }
}
