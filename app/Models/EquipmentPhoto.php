<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class EquipmentPhoto extends Model
{
    /**
     * Atributos que podem ser preenchidos em massa.
     */
    protected $fillable = [
        'equipment_id',
        'path',
        'disk',
        'mime_type',
        'size',
    ];

    /**
     * Atributos adicionais incluídos nas respostas JSON.
     */
    protected $appends = [
        'url',
    ];

    /**
     * Equipamento ao qual a fotografia pertence.
     */
    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    /**
     * Obter o URL público da fotografia.
     */
    public function getUrlAttribute(): string
    {
        return Storage::disk($this->disk)->url($this->path);
    }
}
