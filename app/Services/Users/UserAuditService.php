<?php

namespace App\Services\Users;

use App\Models\User;
use App\Models\UserAuditLog;

class UserAuditService
{
    /**
     * Registar uma ação de auditoria.
     */
    public function record(
        User $actor,
        User $target,
        string $action,
        ?array $oldValues = null,
        ?array $newValues = null
    ): UserAuditLog {
        return UserAuditLog::create([
            'actor_id' => $actor->id,
            'target_user_id' => $target->id,
            'action' => $action,
            'old_values' => $oldValues,
            'new_values' => $newValues,
        ]);
    }
}