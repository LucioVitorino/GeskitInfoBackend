<?php

namespace App\Services\Auth;

use App\Models\User;

class GetAuthenticatedUserService
{
    /** @return array<string, mixed>|null */
    public function getCurrentUser(User $user, mixed $sessionId): ?array
    {
        if (! is_numeric($sessionId)) {
            return null;
        }

        // Session validity and activity are enforced by session.valid middleware.
        $session = $user->userSessions()
            ->whereKey($sessionId)
            ->first();

        if (! $session) {
            return null;
        }

        $user->loadMissing('role');

        return [
            'user' => [
                'id' => $user->id,
                'full_name' => $user->full_name,
                'email' => $user->email,
                'department_id' => $user->department_id,
                'role' => $user->role?->name,
            ],
            'session' => [
                'id' => $session->id,
                'device_id' => $session->device_id,
                'last_activity_at' => $session->last_activity_at->toISOString(),
                'expires_at' => $session->expires_at->toISOString(),
                'status' => $session->status,
            ],
        ];
    }
}
