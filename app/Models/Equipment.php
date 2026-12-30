<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Equipment extends Model
{
    protected $table = 'equipments';

    /**
     * Atributos que podem ser preenchidos em massa.
     */
    protected $fillable = [
        'code',
        'name',
        'category_id',
        'brand',
        'model',
        'description',
        'status',
    ];

    /**
     * Categoria à qual o equipamento pertence.
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(EquipmentCategory::class, 'category_id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(EquipmentPhoto::class, 'equipment_id');
    }
}
