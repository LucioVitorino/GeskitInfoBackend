<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EquipmentCategory extends Model
{
    /**
     * Atributos que podem ser preenchidos em massa.
     */
    protected $fillable = [
        'name',
        'description',
    ];

    /**
     * Equipamentos pertencentes a esta categoria.
     */
    public function equipments(): HasMany
    {
        return $this->hasMany(Equipment::class, 'category_id');
    }
}
