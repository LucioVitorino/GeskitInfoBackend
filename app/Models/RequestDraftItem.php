<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'request_draft_id',
    'equipment_id',
])]
class RequestDraftItem extends Model
{
    public function draft(): BelongsTo
    {
        return $this->belongsTo(RequestDraft::class, 'request_draft_id');
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }
}
