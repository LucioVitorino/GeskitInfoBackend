<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\RequestDraft;
use App\Models\RequestDraftItem;
use App\Models\RequestDraftOperation;
use App\Models\RequestDraftOperationResult;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserSession;
use App\Services\Requests\RequestDraftService;
use Database\Seeders\DepartmentSeeder;
use Database\Seeders\UserRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\TestCase;

class RequestDraftApiTest extends TestCase
{
    use RefreshDatabase;

    private User $technician;

    private UserSession $session;

    private string $accessToken;

    private EquipmentCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([DepartmentSeeder::class, UserRoleSeeder::class]);
        $department = Department::query()
            ->where('name', 'DTI - Serviços Técnicos')
            ->firstOrFail();
        $technicianRole = UserRole::query()
            ->where('name', 'TECNICO')
            ->firstOrFail();
        $this->technician = User::factory()->create([
            'department_id' => $department->id,
            'role_id' => $technicianRole->id,
        ]);
        [$this->session, $this->accessToken] = $this->issueToken(
            $this->technician
        );
        $this->category = EquipmentCategory::query()->create([
            'name' => 'Categoria API de rascunhos',
            'description' => 'Fixture da API de rascunhos.',
        ]);
    }

    public function test_create_and_recover_active_draft_returns_controlled_200_response(): void
    {
        $first = $this->openDraft();
        $equipment = $this->createEquipment();
        $this->submit($first['id'], (int) $equipment->id, 1)
            ->assertOk();

        $recovered = $this->withToken($this->accessToken)
            ->postJson('/api/v1/request-drafts/active')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $first['id'])
            ->assertJsonPath('data.status', RequestDraft::STATUS_COMPOSING)
            ->assertJsonPath('data.last_processed_operation_sequence', 1);

        $this->assertCount(1, $recovered->json('data.items'));
        $this->assertDatabaseCount('request_drafts', 1);
        $this->assertStringNotContainsString('technician_user_id', $recovered->getContent());
        $this->assertStringNotContainsString('user_session_id', $recovered->getContent());
    }

    public function test_non_technician_cannot_open_a_draft(): void
    {
        $departmentId = (int) $this->technician->department_id;
        $solicitanteRole = UserRole::query()
            ->where('name', 'SOLICITANTE')
            ->firstOrFail();
        $solicitante = User::factory()->create([
            'department_id' => $departmentId,
            'role_id' => $solicitanteRole->id,
        ]);
        [, $token] = $this->issueToken($solicitante);

        $this->withToken($token)
            ->postJson('/api/v1/request-drafts/active')
            ->assertForbidden()
            ->assertJsonPath('success', false);

        $this->assertDatabaseCount('request_drafts', 0);
    }

    public function test_invalid_session_is_rejected_by_existing_session_middleware(): void
    {
        $this->session->update([
            'status' => UserSession::STATUS_REVOKED,
            'revoked_at' => now(),
        ]);

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/request-drafts/active')
            ->assertUnauthorized()
            ->assertJsonPath('errors.code', 'UNAUTHENTICATED');
    }

    public function test_draft_owned_by_another_technician_is_not_accessible(): void
    {
        $otherTechnician = User::factory()->create([
            'department_id' => $this->technician->department_id,
            'role_id' => $this->technician->role_id,
        ]);
        [$otherSession] = $this->issueToken($otherTechnician);
        $otherDraft = app(RequestDraftService::class)->openOrCreate(
            $otherTechnician,
            (int) $otherSession->id
        );

        $this->withToken($this->accessToken)
            ->getJson('/api/v1/request-drafts/'.$otherDraft->id)
            ->assertNotFound()
            ->assertJsonPath('errors.code', 'RESOURCE_NOT_FOUND');
    }

    public function test_add_remove_and_client_supplied_identity_fields_use_server_context(): void
    {
        $draft = $this->openDraft();
        $equipment = $this->createEquipment();
        $addId = (string) Str::uuid();

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/request-drafts/'.$draft['id'].'/operations', [
                'operation_id' => $addId,
                'sequence_number' => 1,
                'operation_type' => RequestDraftOperation::TYPE_ADD,
                'equipment_id' => $equipment->id,
                'session_id' => 999999,
                'technician_id' => 999999,
                'client_time' => '2000-01-01T00:00:00Z',
            ])
            ->assertOk()
            ->assertJsonPath('data.operation.operation_id', $addId)
            ->assertJsonPath(
                'data.result.status',
                RequestDraftOperationResult::STATUS_APPLIED
            );

        $this->submit(
            $draft['id'],
            (int) $equipment->id,
            2,
            RequestDraftOperation::TYPE_REMOVE
        )->assertOk()->assertJsonPath(
            'data.result.status',
            RequestDraftOperationResult::STATUS_APPLIED
        );

        $operation = RequestDraftOperation::query()
            ->where('operation_id', $addId)
            ->firstOrFail();
        $this->assertSame((int) $this->technician->id, (int) $operation->technician_user_id);
        $this->assertSame((int) $this->session->id, (int) $operation->submitted_by_session_id);
        $this->assertDatabaseCount('request_draft_items', 0);

        $json = $this->withToken($this->accessToken)
            ->getJson('/api/v1/request-drafts/'.$draft['id'])
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString('payload_hash', $json);
        $this->assertStringNotContainsString('submitted_by_session_id', $json);
        $this->assertStringNotContainsString('technician_user_id', $json);
    }

    public function test_invalid_operation_payload_uses_validation_envelope(): void
    {
        $draft = $this->openDraft();

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/request-drafts/'.$draft['id'].'/operations', [
                'operation_id' => 'not-a-uuid',
                'sequence_number' => 0,
                'operation_type' => 'UNKNOWN',
                'equipment_id' => 'not-an-id',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('errors.code', 'VALIDATION_ERROR');

        $this->assertDatabaseCount('request_draft_operations', 0);
    }

    public function test_replaying_same_uuid_and_payload_returns_one_persisted_operation(): void
    {
        $draft = $this->openDraft();
        $equipment = $this->createEquipment();
        $operationId = (string) Str::uuid();
        $payload = [
            'operation_id' => $operationId,
            'sequence_number' => 1,
            'operation_type' => RequestDraftOperation::TYPE_ADD,
            'equipment_id' => $equipment->id,
        ];

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/request-drafts/'.$draft['id'].'/operations', $payload)
            ->assertOk();
        $replay = $this->withToken($this->accessToken)
            ->postJson('/api/v1/request-drafts/'.$draft['id'].'/operations', $payload)
            ->assertOk()
            ->assertJsonPath('data.operation.operation_id', $operationId)
            ->assertJsonPath(
                'data.result.status',
                RequestDraftOperationResult::STATUS_APPLIED
            );

        $this->assertDatabaseCount('request_draft_operations', 1);
        $this->assertDatabaseCount('request_draft_operation_results', 1);
        $this->assertDatabaseCount('request_draft_items', 1);
        $this->assertSame([], $replay->json('data.processed_results'));
    }

    public function test_reusing_uuid_with_different_payload_returns_business_conflict(): void
    {
        $draft = $this->openDraft();
        $firstEquipment = $this->createEquipment();
        $secondEquipment = $this->createEquipment();
        $operationId = (string) Str::uuid();

        $this->submit($draft['id'], (int) $firstEquipment->id, 1, operationId: $operationId)
            ->assertOk();
        $this->submit($draft['id'], (int) $secondEquipment->id, 1, operationId: $operationId)
            ->assertConflict()
            ->assertJsonPath('errors.code', 'BUSINESS_CONFLICT');

        $this->assertDatabaseCount('request_draft_operations', 1);
        $this->assertDatabaseHas('request_draft_operations', [
            'operation_id' => $operationId,
            'equipment_id' => $firstEquipment->id,
        ]);
        $this->assertDatabaseMissing('request_draft_operations', [
            'operation_id' => $operationId,
            'equipment_id' => $secondEquipment->id,
        ]);
    }

    public function test_out_of_order_operations_fill_gap_and_incremental_pages_keep_processing_cursor_separate(): void
    {
        $draft = $this->openDraft();
        $firstEquipment = $this->createEquipment();
        $secondEquipment = $this->createEquipment();
        $secondOperationId = (string) Str::uuid();

        $this->submit(
            $draft['id'],
            (int) $secondEquipment->id,
            2,
            operationId: $secondOperationId
        )->assertOk()
            ->assertJsonPath(
                'data.result.status',
                RequestDraftOperationResult::STATUS_PENDING
            )
            ->assertJsonPath('data.draft.last_processed_operation_sequence', 0);

        $pendingPage = $this->withToken($this->accessToken)
            ->getJson('/api/v1/request-drafts/'.$draft['id'].'/operations?after_sequence=0&limit=1')
            ->assertOk()
            ->assertJsonPath('data.last_processed_operation_sequence', 0)
            ->assertJsonPath('data.operations.0.operation_id', $secondOperationId)
            ->assertJsonPath(
                'data.operations.0.result.status',
                RequestDraftOperationResult::STATUS_PENDING
            );

        $this->assertStringNotContainsString('payload_hash', $pendingPage->getContent());
        $this->submit($draft['id'], (int) $firstEquipment->id, 1)
            ->assertOk()
            ->assertJsonPath('data.draft.last_processed_operation_sequence', 2)
            ->assertJsonPath(
                'data.processed_results.1.operation_id',
                $secondOperationId
            )
            ->assertJsonPath(
                'data.processed_results.1.status',
                RequestDraftOperationResult::STATUS_APPLIED
            );

        $firstPage = $this->withToken($this->accessToken)
            ->getJson('/api/v1/request-drafts/'.$draft['id'].'/operations?after_sequence=0&limit=1')
            ->assertOk()
            ->assertJsonPath('data.last_processed_operation_sequence', 2)
            ->assertJsonPath('data.operations.0.sequence_number', 1)
            ->assertJsonPath(
                'data.operations.0.result.status',
                RequestDraftOperationResult::STATUS_APPLIED
            );
        $secondPage = $this->withToken($this->accessToken)
            ->getJson('/api/v1/request-drafts/'.$draft['id'].'/operations?after_sequence=1&limit=1')
            ->assertOk()
            ->assertJsonPath('data.last_processed_operation_sequence', 2)
            ->assertJsonPath('data.operations.0.sequence_number', 2)
            ->assertJsonPath(
                'data.operations.0.result.status',
                RequestDraftOperationResult::STATUS_APPLIED
            );

        $this->assertSame(2, (int) RequestDraft::query()->findOrFail($draft['id'])
            ->last_processed_operation_sequence);
        $this->assertDatabaseCount('request_draft_items', 2);
    }

    public function test_duplicate_equipment_addition_is_rejected_without_duplicate_items(): void
    {
        $draft = $this->openDraft();
        $equipment = $this->createEquipment();

        $this->submit($draft['id'], (int) $equipment->id, 1)->assertOk();
        $this->submit($draft['id'], (int) $equipment->id, 2)
            ->assertOk()
            ->assertJsonPath(
                'data.result.status',
                RequestDraftOperationResult::STATUS_REJECTED
            )
            ->assertJsonPath('data.result.result_code', 'EQUIPMENT_ALREADY_IN_DRAFT');

        $this->assertSame(1, RequestDraftItem::query()
            ->where('request_draft_id', $draft['id'])
            ->where('equipment_id', $equipment->id)
            ->count());
    }

    public function test_cancel_removes_composition_but_keeps_operation_history(): void
    {
        $draft = $this->openDraft();
        $equipment = $this->createEquipment();
        $pendingOperationId = (string) Str::uuid();
        $this->submit(
            $draft['id'],
            (int) $equipment->id,
            2,
            operationId: $pendingOperationId
        )->assertOk();

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/request-drafts/'.$draft['id'].'/cancel')
            ->assertOk()
            ->assertJsonPath('data.status', RequestDraft::STATUS_CANCELLED)
            ->assertJsonPath('data.items', []);

        $history = $this->withToken($this->accessToken)
            ->getJson('/api/v1/request-drafts/'.$draft['id'].'/operations')
            ->assertOk()
            ->assertJsonPath('data.operations.0.operation_id', $pendingOperationId)
            ->assertJsonPath(
                'data.operations.0.result.status',
                RequestDraftOperationResult::STATUS_REJECTED
            )
            ->assertJsonPath('data.operations.0.result.result_code', 'DRAFT_CANCELLED');

        $this->assertStringNotContainsString('request_draft_operation_id', $history->getContent());
        $this->assertDatabaseCount('request_draft_operations', 1);
        $this->assertDatabaseCount('request_draft_operation_results', 1);
        $this->assertDatabaseCount('request_draft_items', 0);
    }

    public function test_expired_active_draft_expires_and_history_remains_readable(): void
    {
        $draft = $this->openDraft();
        $equipment = $this->createEquipment();
        $operationId = (string) Str::uuid();
        $this->submit(
            $draft['id'],
            (int) $equipment->id,
            2,
            operationId: $operationId
        )->assertOk();

        $this->travel(121)->minutes();
        $this->session->update([
            'expires_at' => now()->addMinutes(20),
        ]);

        try {
            $this->withToken($this->accessToken)
                ->getJson('/api/v1/request-drafts/'.$draft['id'].'/operations')
                ->assertOk()
                ->assertJsonPath(
                    'data.operations.0.result.status',
                    RequestDraftOperationResult::STATUS_REJECTED
                )
                ->assertJsonPath(
                    'data.operations.0.result.result_code',
                    'DRAFT_EXPIRED'
                )
                ->assertJsonPath('data.last_processed_operation_sequence', 0);

            $this->assertSame(
                RequestDraft::STATUS_EXPIRED,
                RequestDraft::query()->findOrFail($draft['id'])->status
            );
            $this->assertDatabaseCount('request_draft_operations', 1);
        } finally {
            $this->travelBack();
        }
    }

    public function test_invalid_history_pagination_is_rejected(): void
    {
        $draft = $this->openDraft();

        $this->withToken($this->accessToken)
            ->getJson('/api/v1/request-drafts/'.$draft['id'].'/operations?after_sequence=-1&limit=101')
            ->assertUnprocessable()
            ->assertJsonPath('errors.code', 'VALIDATION_ERROR');
    }

    public function test_all_draft_routes_require_sanctum_and_valid_session_middleware(): void
    {
        $routes = [
            ['POST', '/api/v1/request-drafts/active'],
            ['GET', '/api/v1/request-drafts/1'],
            ['POST', '/api/v1/request-drafts/1/operations'],
            ['GET', '/api/v1/request-drafts/1/operations'],
            ['POST', '/api/v1/request-drafts/1/cancel'],
        ];

        foreach ($routes as [$method, $uri]) {
            $route = app('router')->getRoutes()->match(
                Request::create($uri, $method)
            );
            $middleware = $route->gatherMiddleware();
            $authIndex = array_search('auth:sanctum', $middleware, true);
            $sessionIndex = array_search('session.valid', $middleware, true);

            $this->assertNotFalse($authIndex, $method.' '.$uri.' lacks Sanctum.');
            $this->assertNotFalse($sessionIndex, $method.' '.$uri.' lacks session validation.');
            $this->assertLessThan($sessionIndex, $authIndex);

            $this->json($method, $uri)
                ->assertUnauthorized()
                ->assertJsonPath('errors.code', 'UNAUTHENTICATED');
        }
    }

    private function openDraft(): array
    {
        return $this->withToken($this->accessToken)
            ->postJson('/api/v1/request-drafts/active')
            ->assertOk()
            ->json('data');
    }

    private function submit(
        int $draftId,
        int $equipmentId,
        int $sequence,
        string $type = RequestDraftOperation::TYPE_ADD,
        ?string $operationId = null
    ): \Illuminate\Testing\TestResponse {
        return $this->withToken($this->accessToken)
            ->postJson('/api/v1/request-drafts/'.$draftId.'/operations', [
                'operation_id' => $operationId ?? (string) Str::uuid(),
                'sequence_number' => $sequence,
                'operation_type' => $type,
                'equipment_id' => $equipmentId,
            ]);
    }

    private function createEquipment(): Equipment
    {
        $suffix = strtoupper(Str::random(8));

        return Equipment::query()->create([
            'code' => 'DRAFT-'.$suffix,
            'name' => 'Equipamento '.$suffix,
            'category_id' => $this->category->id,
            'status' => 'DISPONIVEL',
        ]);
    }

    private function issueToken(User $user): array
    {
        $now = now();
        $session = UserSession::query()->create([
            'user_id' => $user->id,
            'device_id' => 'draft-api-'.Str::random(12),
            'last_activity_at' => $now,
            'expires_at' => $now->copy()->addMinutes(20),
            'status' => UserSession::STATUS_ACTIVE,
        ]);
        $user->setAccessTokenSessionId((int) $session->id);

        try {
            $token = $user->createToken(
                'request-draft-api-test',
                ['*'],
                $now->copy()->addHours(6)
            )->plainTextToken;
        } finally {
            $user->setAccessTokenSessionId(null);
        }

        return [$session, $token];
    }
}
