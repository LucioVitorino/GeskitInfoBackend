<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'request_draft_id',
    'technician_user_id',
    'created_by_session_id',
    'solicitante_user_id',
    'status',
])]
class EquipmentRequest extends Model
{
    use SoftDeletes;

    protected $table = 'requests';

    public const STATUS_AWAITING_PICKUP = 'AGUARDANDO_LEVANTAMENTO';

    public const STATUS_PENDING = 'PENDENTE';

    public const STATUS_CANCELLED_BY_TECHNICIAN = 'CANCELADO_PELO_TECNICO';

    public const STATUS_PICKUP_CANCELLED = 'LEVANTAMENTO_CANCELADO';

    public const STATUS_RETURNED = 'DEVOLVIDO';

    public function sourceDraft(): BelongsTo
    {
        return $this->belongsTo(RequestDraft::class, 'request_draft_id');
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technician_user_id');
    }

    public function createdBySession(): BelongsTo
    {
        return $this->belongsTo(UserSession::class, 'created_by_session_id');
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitante_user_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(RequestItem::class, 'request_id');
    }

    public function code(): HasOne
    {
        return $this->hasOne(RequestCode::class, 'request_id');
    }
}
