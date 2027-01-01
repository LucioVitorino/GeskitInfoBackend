<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(UserRoleSeeder::class);

        if (config('geskitinfo.master_seed.enabled', false)) {
            $this->call(MasterTechnicianSeeder::class);
        }

        $this->call([
            DepartmentSeeder::class,
            PermissionSeeder::class,
        ]);
    }
}
