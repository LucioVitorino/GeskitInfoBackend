<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name',
    'description',
])]
class Permission extends Model
{
    public function userPermissions(): HasMany
    {
        return $this->hasMany(UserPermission::class);
    }
}
