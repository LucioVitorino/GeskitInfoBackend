<?php

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        Permission::firstOrCreate(
            [
                'name' => 'users.department.update',
            ],
            [
                'description' => 'Permite alterar o departamento de outro utilizador.',
            ]
        );
    }
}
