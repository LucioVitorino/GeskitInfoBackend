<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'request_draft_operation_id',
    'status',
    'result_code',
    'response_body',
    'processed_at',
])]
class RequestDraftOperationResult extends Model
{
    public const STATUS_PENDING = 'PENDENTE';

    public const STATUS_APPLIED = 'APLICADA';

    public const STATUS_REJECTED = 'REJEITADA';

    protected function casts(): array
    {
        return [
            'response_body' => 'array',
            'processed_at' => 'datetime',
        ];
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(
            RequestDraftOperation::class,
            'request_draft_operation_id'
        );
    }
}
