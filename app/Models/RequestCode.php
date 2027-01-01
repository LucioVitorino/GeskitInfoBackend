<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'request_id',
    'public_code',
])]
class RequestCode extends Model
{
    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(EquipmentRequest::class, 'request_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(RequestCodeEvent::class, 'request_code_id');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(RequestCodeReservation::class, 'request_code_id');
    }
}
