<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\Sanctum;

#[Fillable([
    'full_name',
    'email',
    'password_hash',
])]
#[Hidden([
    'password_hash',
])]
class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    private ?int $accessTokenSessionId = null;

    protected function casts(): array
    {
        return [
            'password_hash' => 'hashed',
            'is_master_technician' => 'boolean',
            'failed_login_attempts' => 'integer',
            'login_blocked' => 'boolean',
        ];
    }

    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    public function setAccessTokenSessionId(?int $sessionId): void
    {
        $this->accessTokenSessionId = $sessionId;
    }

    public function tokens(): MorphMany
    {
        $tokens = $this->morphMany(
            Sanctum::$personalAccessTokenModel,
            'tokenable'
        );

        if ($this->accessTokenSessionId !== null) {
            $tokens->getQuery()->withAttributes(
                ['user_session_id' => $this->accessTokenSessionId],
                asConditions: false
            );
        }

        return $tokens;
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(UserRole::class);
    }

    /**
     * Permissões atribuídas a este utilizador.
     */
    public function userPermissions(): HasMany
    {
        return $this->hasMany(UserPermission::class);
    }

    /**
     * Permissões que este utilizador concedeu.
     */
    public function grantedUserPermissions(): HasMany
    {
        return $this->hasMany(
            UserPermission::class,
            'granted_by_user_id'
        );
    }

    /**
     * Permissões que este utilizador revogou.
     */
    public function revokedUserPermissions(): HasMany
    {
        return $this->hasMany(
            UserPermission::class,
            'revoked_by_user_id'
        );
    }

    public function userSessions(): HasMany
    {
        return $this->hasMany(UserSession::class);
    }

    public function requestDrafts(): HasMany
    {
        return $this->hasMany(RequestDraft::class, 'technician_user_id');
    }

    public function technicianRequests(): HasMany
    {
        return $this->hasMany(EquipmentRequest::class, 'technician_user_id');
    }

    public function requestsAsSolicitante(): HasMany
    {
        return $this->hasMany(EquipmentRequest::class, 'solicitante_user_id');
    }

    public function requestCodeReservations(): HasMany
    {
        return $this->hasMany(RequestCodeReservation::class, 'solicitante_user_id');
    }

    public function requestCodeEvents(): HasMany
    {
        return $this->hasMany(RequestCodeEvent::class, 'actor_user_id');
    }

    public function requestDraftOperations(): HasMany
    {
        return $this->hasMany(RequestDraftOperation::class, 'technician_user_id');
    }
}
