<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'session_id',
    'token_hash',
    'expires_at',
    'consumed_at',
    'revoked_at',
    'replaced_by_id',
])]
#[Hidden([
    'token_hash',
])]
class RefreshToken extends Model
{
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function userSession(): BelongsTo
    {
        return $this->belongsTo(UserSession::class, 'session_id');
    }

    public function replacedBy(): BelongsTo
    {
        // The composite foreign key in the migration enforces the same-session invariant.
        return $this->belongsTo(self::class, 'replaced_by_id');
    }
}
