<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'request_draft_id',
    'technician_user_id',
    'submitted_by_session_id',
    'equipment_id',
    'operation_id',
    'sequence_number',
    'operation_type',
    'payload_hash',
])]
class RequestDraftOperation extends Model
{
    public $timestamps = false;

    public const TYPE_ADD = 'ADICIONAR';

    public const TYPE_REMOVE = 'REMOVER';

    protected function casts(): array
    {
        return [
            'sequence_number' => 'integer',
            'received_at' => 'datetime',
        ];
    }

    public function draft(): BelongsTo
    {
        return $this->belongsTo(RequestDraft::class, 'request_draft_id');
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technician_user_id');
    }

    public function submittedBySession(): BelongsTo
    {
        return $this->belongsTo(UserSession::class, 'submitted_by_session_id');
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    public function result(): HasOne
    {
        return $this->hasOne(RequestDraftOperationResult::class);
    }
}
