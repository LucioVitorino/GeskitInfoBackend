<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class UserRoleSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            [
                'name' => 'SOLICITANTE',
                'description' => null,
            ],
            [
                'name' => 'TECNICO',
                'description' => null,
            ],
        ];

        DB::table('user_roles')->upsert(
            $roles,
            ['name'],
            ['description']
        );
    }
}
