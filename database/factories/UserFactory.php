<?php

namespace Database\Factories;

use App\Models\Department;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'full_name' => fake()->name(),

            'email' => fake()
                ->unique()
                ->userName() . '@isptec.co.ao',

            'password_hash' => 'password123',

            'department_id' => Department::query()
                ->inRandomOrder()
                ->value('id'),

            'role_id' => UserRole::query()
                ->inRandomOrder()
                ->value('id'),

            'is_master_technician' => false,
            'failed_login_attempts' => 0,
            'login_blocked' => false,
            'status' => 'ACTIVO',
        ];
    }
}
