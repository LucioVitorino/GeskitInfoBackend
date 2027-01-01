<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'request_code_id',
    'actor_user_id',
    'event_type',
])]
class RequestCodeEvent extends Model
{
    public $timestamps = false;

    public const EVENT_ISSUED = 'EMITIDO';

    public const EVENT_INVALIDATED = 'INVALIDADO';

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
        ];
    }

    public function code(): BelongsTo
    {
        return $this->belongsTo(RequestCode::class, 'request_code_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
