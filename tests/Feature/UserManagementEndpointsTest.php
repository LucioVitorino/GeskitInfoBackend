<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserManagementEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private int $departmentId;

    private int $otherDepartmentId;

    private int $solicitanteRoleId;

    private int $tecnicoRoleId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            \Database\Seeders\DepartmentSeeder::class,
            \Database\Seeders\UserRoleSeeder::class,
        ]);

        $departmentIds = Department::query()->orderBy('id')->pluck('id');
        $this->departmentId = (int) $departmentIds[0];
        $this->otherDepartmentId = (int) $departmentIds[1];
        $this->solicitanteRoleId = (int) UserRole::query()
            ->where('name', 'SOLICITANTE')
            ->value('id');
        $this->tecnicoRoleId = (int) UserRole::query()
            ->where('name', 'TECNICO')
            ->value('id');
    }

    public function test_individual_user_response_contains_only_public_fields_and_relations(): void
    {
        $user = $this->createUser('consulta@isptec.co.ao', [
            'is_master_technician' => true,
            'failed_login_attempts' => 4,
            'login_blocked' => true,
        ]);

        $response = $this->getJson("/api/v1/users/{$user->id}");

        $response->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.department.id', $this->departmentId)
            ->assertJsonPath('data.role.name', 'SOLICITANTE');

        $this->assertUserResponseFields($response->json('data'));
    }

    public function test_profile_update_uses_the_same_safe_user_response_shape(): void
    {
        $user = $this->createUser('perfil@isptec.co.ao', [
            'failed_login_attempts' => 3,
            'login_blocked' => true,
        ]);

        $response = $this->actingAs($user)->patchJson(
            "/api/v1/users/{$user->id}",
            ['full_name' => 'Perfil Actualizado']
        );

        $response->assertOk()
            ->assertJsonPath('data.full_name', 'Perfil Actualizado');

        $this->assertUserResponseFields($response->json('data'));
    }

    public function test_department_role_and_status_updates_preserve_safe_response_shape(): void
    {
        $actor = $this->createUser('master@isptec.co.ao', [
            'role_id' => $this->tecnicoRoleId,
            'is_master_technician' => true,
        ]);
        $target = $this->createUser('alvo@isptec.co.ao');

        $departmentResponse = $this->actingAs($actor)->patchJson(
            "/api/v1/users/{$target->id}",
            ['department_id' => $this->otherDepartmentId]
        );
        $departmentResponse->assertOk()
            ->assertJsonPath('data.department_id', $this->otherDepartmentId);
        $this->assertUserResponseFields($departmentResponse->json('data'));

        $roleResponse = $this->actingAs($actor)->patchJson(
            "/api/v1/users/{$target->id}/role",
            ['role' => 'TECNICO']
        );
        $roleResponse->assertOk()
            ->assertJsonPath('data.role.name', 'TECNICO');
        $this->assertUserResponseFields($roleResponse->json('data'));

        $statusResponse = $this->actingAs($actor)->patchJson(
            "/api/v1/users/{$target->id}/status",
            ['status' => 'INACTIVO']
        );
        $statusResponse->assertOk()
            ->assertJsonPath('data.status', 'INACTIVO');
        $this->assertUserResponseFields($statusResponse->json('data'));
    }

    private function createUser(string $email, array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'email' => $email,
            'department_id' => $this->departmentId,
            'role_id' => $this->solicitanteRoleId,
            'is_master_technician' => false,
            'failed_login_attempts' => 0,
            'login_blocked' => false,
            'status' => 'ACTIVO',
        ], $overrides));
    }

    private function assertUserResponseFields(array $data): void
    {
        $this->assertEqualsCanonicalizing([
            'id',
            'full_name',
            'email',
            'department_id',
            'role_id',
            'status',
            'created_at',
            'department',
            'role',
        ], array_keys($data));
        $this->assertArrayNotHasKey('password_hash', $data);
        $this->assertArrayNotHasKey('is_master_technician', $data);
        $this->assertArrayNotHasKey('failed_login_attempts', $data);
        $this->assertArrayNotHasKey('login_blocked', $data);
    }
}
