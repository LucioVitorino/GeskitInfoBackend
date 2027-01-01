<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'technician_user_id',
    'user_session_id',
    'status',
    'last_activity_at',
    'last_processed_operation_sequence',
])]
#[Hidden([
    'active_technician_id',
])]
class RequestDraft extends Model
{
    public const INACTIVITY_TIMEOUT_MINUTES = 120;

    public const STATUS_COMPOSING = 'EM_COMPOSICAO';

    public const STATUS_EXPIRED = 'EXPIRADO';

    public const STATUS_CANCELLED = 'CANCELADO';

    public const STATUS_REGISTERED = 'REGISTADO';

    protected function casts(): array
    {
        return [
            'last_activity_at' => 'datetime',
            'last_processed_operation_sequence' => 'integer',
        ];
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technician_user_id');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(UserSession::class, 'user_session_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(RequestDraftItem::class, 'request_draft_id');
    }

    public function request(): HasOne
    {
        return $this->hasOne(EquipmentRequest::class, 'request_draft_id');
    }

    public function operations(): HasMany
    {
        return $this->hasMany(RequestDraftOperation::class, 'request_draft_id');
    }
}
