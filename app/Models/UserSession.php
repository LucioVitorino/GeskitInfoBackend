<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Sanctum\PersonalAccessToken;

#[Fillable([
    'user_id',
    'device_id',
    'last_activity_at',
    'expires_at',
    'status',
    'revoked_at',
])]
class UserSession extends Model
{
    public const STATUS_ACTIVE = 'ACTIVE';

    public const STATUS_EXPIRED = 'EXPIRED';

    public const STATUS_REVOKED = 'REVOKED';

    protected function casts(): array
    {
        return [
            'last_activity_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function refreshTokens(): HasMany
    {
        return $this->hasMany(RefreshToken::class, 'session_id');
    }

    public function personalAccessTokens(): HasMany
    {
        return $this->hasMany(PersonalAccessToken::class, 'user_session_id');
    }

    public function requestDrafts(): HasMany
    {
        return $this->hasMany(RequestDraft::class, 'user_session_id');
    }

    public function createdRequests(): HasMany
    {
        return $this->hasMany(EquipmentRequest::class, 'created_by_session_id');
    }

    public function submittedDraftOperations(): HasMany
    {
        return $this->hasMany(
            RequestDraftOperation::class,
            'submitted_by_session_id'
        );
    }
}
