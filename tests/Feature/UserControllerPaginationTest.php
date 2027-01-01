<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserControllerPaginationTest extends TestCase
{
    use RefreshDatabase;

    private int $departmentId;

    private int $solicitanteRoleId;

    private int $tecnicoRoleId;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            \Database\Seeders\DepartmentSeeder::class,
            \Database\Seeders\UserRoleSeeder::class,
        ]);

        $this->departmentId = (int) Department::query()
            ->where('name', 'DTI - Serviços Técnicos')
            ->value('id');
        $this->solicitanteRoleId = (int) UserRole::query()
            ->where('name', 'SOLICITANTE')
            ->value('id');
        $this->tecnicoRoleId = (int) UserRole::query()
            ->where('name', 'TECNICO')
            ->value('id');

        $this->actor = $this->createUser([
            'full_name' => 'Actor de paginação',
        ]);
    }

    public function test_first_page_uses_contract_metadata_and_default_page_size(): void
    {
        $this->createUsers(16);

        $response = $this->withSessionToken($this->actor)
            ->getJson('/api/v1/users');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.current_page', 1)
            ->assertJsonPath('data.per_page', 15)
            ->assertJsonPath('data.total_items', 17)
            ->assertJsonPath('data.total_pages', 2);

        $this->assertCount(15, $response->json('data.items'));
        $this->assertEqualsCanonicalizing(
            ['current_page', 'items', 'per_page', 'total_items', 'total_pages'],
            array_keys($response->json('data'))
        );
    }

    public function test_page_and_custom_page_size_select_the_requested_page(): void
    {
        $this->createUsers(4);
        $orderedIds = User::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->pluck('id')
            ->all();

        $response = $this->withSessionToken($this->actor)
            ->getJson('/api/v1/users?page=2&per_page=2');

        $response->assertOk()
            ->assertJsonPath('data.current_page', 2)
            ->assertJsonPath('data.per_page', 2)
            ->assertJsonPath('data.total_items', 5)
            ->assertJsonPath('data.total_pages', 3);

        $this->assertSame(
            array_slice($orderedIds, 2, 2),
            array_column($response->json('data.items'), 'id')
        );
    }

    public function test_page_must_be_an_integer_greater_than_or_equal_to_one(): void
    {
        foreach (['0', '-1', 'not-an-integer', '1.5'] as $page) {
            $response = $this->withSessionToken($this->actor)
                ->getJson('/api/v1/users?page='.urlencode($page));

            $response->assertUnprocessable()
                ->assertJsonPath('success', false)
                ->assertJsonPath('errors.code', 'VALIDATION_ERROR');
            $this->assertNotEmpty($response->json('errors.details.page'));
        }
    }

    public function test_existing_search_department_role_and_status_filters_are_preserved(): void
    {
        $department = $this->departmentId;
        $otherDepartment = (int) Department::query()
            ->where('id', '!=', $department)
            ->value('id');

        $matching = $this->createUser([
            'full_name' => 'Correspondente DTI',
            'department_id' => $department,
            'role_id' => $this->tecnicoRoleId,
            'status' => 'ACTIVO',
        ]);

        $this->createUser([
            'full_name' => 'Correspondente Outro Departamento',
            'department_id' => $otherDepartment,
            'role_id' => $this->tecnicoRoleId,
            'status' => 'ACTIVO',
        ]);
        $this->createUser([
            'full_name' => 'Correspondente Solicitante',
            'department_id' => $department,
            'role_id' => $this->solicitanteRoleId,
            'status' => 'ACTIVO',
        ]);
        $this->createUser([
            'full_name' => 'Correspondente Inactivo',
            'department_id' => $department,
            'role_id' => $this->tecnicoRoleId,
            'status' => 'INACTIVO',
        ]);

        $response = $this->withSessionToken($this->actor)
            ->getJson('/api/v1/users?'.http_build_query([
            'search' => 'Correspondente',
            'department_id' => $department,
            'role' => 'TECNICO',
            'status' => 'ACTIVO',
            'per_page' => 10,
            ]));

        $response->assertOk()
            ->assertJsonPath('data.total_items', 1)
            ->assertJsonPath('data.items.0.id', $matching->id)
            ->assertJsonPath('data.items.0.department.id', $department)
            ->assertJsonPath('data.items.0.role.name', 'TECNICO');
    }

    private function createUsers(int $count): void
    {
        for ($index = 1; $index <= $count; $index++) {
            $this->createUser([
                'full_name' => "Utilizador {$index}",
                'created_at' => now()->addSeconds($index),
                'updated_at' => now()->addSeconds($index),
            ]);
        }
    }

    private function createUser(array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'department_id' => $this->departmentId,
            'role_id' => $this->solicitanteRoleId,
            'status' => 'ACTIVO',
        ], $overrides));
    }

    private function withSessionToken(User $user): static
    {
        $now = now();
        $session = UserSession::query()->create([
            'user_id' => $user->id,
            'device_id' => 'pagination-test-'.$user->id.'-'.uniqid(),
            'last_activity_at' => $now,
            'expires_at' => $now->copy()->addMinutes(20),
            'status' => UserSession::STATUS_ACTIVE,
        ]);

        $user->setAccessTokenSessionId($session->id);
        try {
            $token = $user->createToken(
                'pagination-test',
                ['*'],
                $now->copy()->addMinutes(15)
            )->plainTextToken;
        } finally {
            $user->setAccessTokenSessionId(null);
        }

        return $this->withToken($token);
    }
}
