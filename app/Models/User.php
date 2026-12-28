<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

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
    use HasFactory, Notifiable;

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
}
