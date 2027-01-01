<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\EquipmentPhoto;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserSession;
use App\Services\Auth\RegisterUserService;
use Database\Seeders\DepartmentSeeder;
use Database\Seeders\UserRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PrivateApiRoutesProtectionTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private User $target;

    private int $departmentId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([DepartmentSeeder::class, UserRoleSeeder::class]);
        $this->departmentId = (int) Department::query()
            ->where('name', 'DTI - Serviços Técnicos')
            ->value('id');

        $register = app(RegisterUserService::class);
        $this->actor = $register->register([
            'full_name' => 'Actor das Rotas',
            'email' => 'actor-routes@isptec.co.ao',
            'department_id' => $this->departmentId,
            'password' => 'Password123!',
        ]);
        $technicianRole = UserRole::query()->where('name', 'TECNICO')->firstOrFail();
        $this->actor->role()->associate($technicianRole);
        $this->actor->is_master_technician = true;
        $this->actor->save();

        $this->target = $register->register([
            'full_name' => 'Alvo das Rotas',
            'email' => 'target-routes@isptec.co.ao',
            'department_id' => $this->departmentId,
            'password' => 'Password123!',
        ]);
    }

    public function test_every_private_route_rejects_requests_without_authentication(): void
    {
        foreach ($this->privateRoutes() as [$method, $uri]) {
            Auth::forgetGuards();

            $this->json($method, $uri)->assertUnauthorized()
                ->assertJsonPath('errors.code', 'UNAUTHENTICATED');
        }
    }

    public function test_valid_session_can_access_auth_and_user_routes_and_logout(): void
    {
        Storage::fake('public');
        $login = $this->login();
        $accessToken = $login->json('data.access_token');
        $category = EquipmentCategory::query()->create([
            'name' => 'Categoria protegida',
            'description' => 'Fixture para testes de rotas.',
        ]);
        $equipment = Equipment::query()->create([
            'code' => 'EQP-ROUTE01',
            'name' => 'Equipamento protegido',
            'category_id' => $category->id,
            'status' => 'DISPONIVEL',
        ]);
        $existingPhoto = EquipmentPhoto::query()->create([
            'equipment_id' => $equipment->id,
            'path' => 'equipment/'.$equipment->id.'/existing.jpg',
            'disk' => 'public',
            'mime_type' => 'image/jpeg',
            'size' => 100,
        ]);
        $this->assertSame('equipments', $equipment->getTable());
        $this->assertSame(1, $equipment->photos()->count());

        $this->withToken($accessToken)->getJson('/api/v1/auth/me')->assertOk();
        $this->withToken($accessToken)->getJson('/api/v1/users')->assertOk();
        $this->withToken($accessToken)->getJson('/api/v1/users/'.$this->target->id)->assertOk();
        $this->withToken($accessToken)->patchJson('/api/v1/users/'.$this->actor->id, [
            'full_name' => 'Actor actualizado',
        ])->assertOk();
        $this->withToken($accessToken)->patchJson('/api/v1/users/'.$this->target->id.'/role', [
            'role' => 'TECNICO',
        ])->assertOk();
        $this->withToken($accessToken)->patchJson('/api/v1/users/'.$this->target->id.'/status', [
            'status' => 'INACTIVO',
        ])->assertOk();

        $this->withToken($accessToken)->getJson('/api/v1/equipment-categories')->assertOk();
        $createdCategory = $this->withToken($accessToken)->postJson('/api/v1/equipment-categories', [
            'name' => 'Categoria criada pela rota',
            'description' => 'Categoria criada no teste.',
        ])->assertOk()->json('data');
        $this->withToken($accessToken)->patchJson(
            '/api/v1/equipment-categories/'.$createdCategory['id'],
            ['description' => 'Categoria actualizada no teste.']
        )->assertOk();

        $this->withToken($accessToken)->getJson('/api/v1/equipments')->assertOk();
        $this->withToken($accessToken)->getJson('/api/v1/equipments/'.$equipment->id)->assertOk();
        $createdEquipment = $this->withToken($accessToken)->postJson('/api/v1/equipments', [
            'name' => 'Equipamento criado pela rota',
            'category_id' => $category->id,
        ])->assertOk()->json('data');
        $this->withToken($accessToken)->patchJson(
            '/api/v1/equipments/'.$createdEquipment['id'],
            ['name' => 'Equipamento actualizado pela rota']
        )->assertOk();

        $photoList = $this->withToken($accessToken)->getJson(
            '/api/v1/equipments/'.$equipment->id.'/photos'
        )->assertOk();
        $this->assertSame($existingPhoto->id, $photoList->json('data.0.id'));
        $this->withToken($accessToken)->post(
            '/api/v1/equipments/'.$equipment->id.'/photos',
            [],
            ['Accept' => 'application/json']
        )->assertUnprocessable()->assertJsonPath('errors.code', 'VALIDATION_ERROR');
        $uploadedPhoto = $this->withToken($accessToken)->post(
            '/api/v1/equipments/'.$equipment->id.'/photos',
            ['photo' => UploadedFile::fake()->image('equipment.jpg')],
            ['Accept' => 'application/json']
        )->assertOk()->json('data');
        Storage::disk('public')->assertExists($uploadedPhoto['path']);
        $this->withToken($accessToken)->delete(
            '/api/v1/equipments/'.$createdEquipment['id'].'/photos/'.$uploadedPhoto['id']
        )->assertNotFound();
        $this->withToken($accessToken)->delete(
            '/api/v1/equipments/'.$equipment->id.'/photos/'.$uploadedPhoto['id']
        )->assertOk();
        $this->assertDatabaseMissing('equipment_photos', ['id' => $uploadedPhoto['id']]);

        $this->withToken($accessToken)->postJson('/api/v1/auth/logout')->assertOk();
    }

    public function test_equipment_status_endpoint_accepts_each_defined_status(): void
    {
        $accessToken = $this->login()->json('data.access_token');
        $equipment = $this->createEquipment();

        foreach (Equipment::STATUSES as $status) {
            $this->withToken($accessToken)
                ->patchJson('/api/v1/equipments/'.$equipment->id.'/status', [
                    'status' => $status,
                ])
                ->assertOk()
                ->assertJsonPath('data.status', $status);
        }
    }

    public function test_invalid_equipment_status_and_status_filter_are_rejected(): void
    {
        $accessToken = $this->login()->json('data.access_token');
        $equipment = $this->createEquipment();

        $this->withToken($accessToken)
            ->patchJson('/api/v1/equipments/'.$equipment->id.'/status', [
                'status' => 'DESCONHECIDO',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.code', 'VALIDATION_ERROR');

        $this->withToken($accessToken)
            ->getJson('/api/v1/equipments?status=DESCONHECIDO')
            ->assertUnprocessable()
            ->assertJsonPath('errors.code', 'VALIDATION_ERROR');
    }

    public function test_general_update_cannot_change_status_and_repeating_current_status_does_not_save(): void
    {
        $accessToken = $this->login()->json('data.access_token');
        $equipment = $this->createEquipment();

        $this->withToken($accessToken)
            ->patchJson('/api/v1/equipments/'.$equipment->id, [
                'name' => 'Nome actualizado',
                'status' => 'INACTIVO',
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Nome actualizado')
            ->assertJsonPath('data.status', 'DISPONIVEL');

        $this->withToken($accessToken)
            ->patchJson('/api/v1/equipments/'.$equipment->id.'/status', [
                'status' => 'EM_MANUTENCAO',
            ])
            ->assertOk();

        $updatedAt = $equipment->fresh()->updated_at->format('Y-m-d H:i:s.u');

        $this->withToken($accessToken)
            ->patchJson('/api/v1/equipments/'.$equipment->id.'/status', [
                'status' => 'EM_MANUTENCAO',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'EM_MANUTENCAO');

        $this->assertSame(
            $updatedAt,
            $equipment->fresh()->updated_at->format('Y-m-d H:i:s.u')
        );
    }

    public function test_equipment_status_endpoint_rejects_missing_equipment(): void
    {
        $accessToken = $this->login()->json('data.access_token');

        $this->withToken($accessToken)
            ->patchJson('/api/v1/equipments/999999/status', [
                'status' => 'DISPONIVEL',
            ])
            ->assertNotFound()
            ->assertJsonPath('errors.code', 'RESOURCE_NOT_FOUND');
    }

    public function test_every_private_route_declares_sanctum_before_session_validation(): void
    {
        foreach ($this->privateRoutes() as [$method, $uri]) {
            $route = app('router')->getRoutes()->match(Request::create($uri, $method));
            $middleware = $route->gatherMiddleware();
            $authIndex = array_search('auth:sanctum', $middleware, true);
            $sessionIndex = array_search('session.valid', $middleware, true);

            $this->assertNotFalse($authIndex, $method.' '.$uri.' lacks Sanctum authentication.');
            $this->assertNotFalse($sessionIndex, $method.' '.$uri.' lacks session validation.');
            $this->assertLessThan($sessionIndex, $authIndex, $method.' '.$uri.' has the wrong middleware order.');
        }
    }

    public function test_revoked_session_cannot_access_private_routes(): void
    {
        [$session, $accessToken] = $this->issueSessionToken();
        $session->update([
            'status' => UserSession::STATUS_REVOKED,
            'revoked_at' => now(),
        ]);

        foreach ($this->privateRoutes() as [$method, $uri]) {
            Auth::forgetGuards();

            $this->withToken($accessToken)->json($method, $uri)->assertUnauthorized();
        }
    }

    public function test_expired_session_cannot_access_private_routes(): void
    {
        [$session, $accessToken] = $this->issueSessionToken();
        $session->update(['expires_at' => now()->subSecond()]);

        foreach ($this->privateRoutes() as [$method, $uri]) {
            Auth::forgetGuards();

            $this->withToken($accessToken)->json($method, $uri)->assertUnauthorized();
        }

        $this->assertSame(UserSession::STATUS_EXPIRED, $session->fresh()->status);
    }

    public function test_public_routes_remain_accessible_without_an_access_token(): void
    {
        $this->getJson('/api/v1/test')->assertOk();
        $this->getJson('/api/v1/departments')->assertOk();

        $this->postJson('/api/v1/auth/register', [
            'full_name' => 'Registo Público',
            'email' => 'public-route@isptec.co.ao',
            'department_id' => $this->departmentId,
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ], ['Idempotency-Key' => 'public-route-register-key'])->assertCreated();

        $login = $this->login();
        $login->assertOk();
        $this->postJson('/api/v1/auth/refresh', [
            'refresh_token' => $login->json('data.refresh_token'),
        ])->assertOk();
    }

    private function privateRoutes(): array
    {
        return [
            ['GET', '/api/v1/auth/me'],
            ['POST', '/api/v1/auth/logout'],
            ['GET', '/api/v1/users'],
            ['GET', '/api/v1/users/1'],
            ['PATCH', '/api/v1/users/1'],
            ['PATCH', '/api/v1/users/1/role'],
            ['PATCH', '/api/v1/users/1/status'],
            ['GET', '/api/v1/equipment-categories'],
            ['POST', '/api/v1/equipment-categories'],
            ['PATCH', '/api/v1/equipment-categories/1'],
            ['GET', '/api/v1/equipments'],
            ['GET', '/api/v1/equipments/1'],
            ['POST', '/api/v1/equipments'],
            ['PATCH', '/api/v1/equipments/1'],
            ['PATCH', '/api/v1/equipments/1/status'],
            ['GET', '/api/v1/equipments/1/photos'],
            ['POST', '/api/v1/equipments/1/photos'],
            ['DELETE', '/api/v1/equipments/1/photos/1'],
        ];
    }

    private function login(): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/auth/login', [
            'email' => $this->actor->email,
            'password' => 'Password123!',
            'device_id' => 'private-routes-device',
        ]);
    }

    private function createEquipment(): Equipment
    {
        $category = EquipmentCategory::query()->create([
            'name' => 'Categoria estado '.uniqid(),
            'description' => 'Fixture para testes de estado.',
        ]);

        return Equipment::query()->create([
            'code' => 'EQP-'.strtoupper(substr(uniqid(), -8)),
            'name' => 'Equipamento para estado',
            'category_id' => $category->id,
            'status' => 'DISPONIVEL',
        ]);
    }

    private function issueSessionToken(): array
    {
        $now = now();
        $session = UserSession::query()->create([
            'user_id' => $this->actor->id,
            'device_id' => 'route-check-device',
            'last_activity_at' => $now,
            'expires_at' => $now->copy()->addMinutes(20),
            'status' => UserSession::STATUS_ACTIVE,
        ]);
        $this->actor->setAccessTokenSessionId($session->id);
        try {
            $accessToken = $this->actor->createToken(
                'route-protection-test',
                ['*'],
                now()->addHours(2)
            )->plainTextToken;
        } finally {
            $this->actor->setAccessTokenSessionId(null);
        }

        return [$session, $accessToken];
    }
}
