<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'request_code_id',
    'solicitante_user_id',
    'status',
    'expires_at',
    'closed_at',
])]
#[Hidden([
    'active_request_code_id',
])]
class RequestCodeReservation extends Model
{
    public const RESERVATION_TIMEOUT_MINUTES = 5;

    public const STATUS_ACTIVE = 'ATIVA';

    public const STATUS_RELEASED = 'LIBERTADA';

    public const STATUS_EXPIRED = 'EXPIRADA';

    public const STATUS_CONFIRMED = 'CONFIRMADA';

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function code(): BelongsTo
    {
        return $this->belongsTo(RequestCode::class, 'request_code_id');
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitante_user_id');
    }
}
