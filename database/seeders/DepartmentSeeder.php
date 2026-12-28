<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DepartmentSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        $departments = [
            [
                'name' => 'Engenharias',
                'description' => null,
                'status' => 'ACTIVO',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'Ciências Sociais e Humanas',
                'description' => null,
                'status' => 'ACTIVO',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'Ciências Económicas e Empresariais',
                'description' => null,
                'status' => 'ACTIVO',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'Arquitectura e Urbanismo',
                'description' => null,
                'status' => 'ACTIVO',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'DTI - Serviços Técnicos',
                'description' => null,
                'status' => 'ACTIVO',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ];

        DB::table('departments')->upsert(
            $departments,
            ['name'],
            ['description', 'status', 'updated_at']
        );
    }
}
