<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\EquipmentRequest;
use App\Models\RequestCode;
use App\Models\RequestCodeEvent;
use App\Models\RequestDraft;
use App\Models\RequestDraftOperation;
use App\Models\RequestDraftOperationResult;
use App\Models\RequestItem;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserSession;
use App\Services\Requests\RequestDraftAccessService;
use App\Services\Requests\RequestDraftOperationService;
use App\Services\Requests\RequestDraftService;
use App\Services\Requests\RequestDraftSubmissionService;
use Database\Seeders\DepartmentSeeder;
use Database\Seeders\UserRoleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PDOException;
use Tests\TestCase;

class RequestDraftSubmissionApiTest extends TestCase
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
            'name' => 'Categoria de submissão '.Str::random(8),
            'description' => 'Fixture para submissão definitiva.',
        ]);
    }

    public function test_technician_submits_exact_composition_and_receives_issued_code(): void
    {
        $firstEquipment = $this->createEquipment();
        $secondEquipment = $this->createEquipment();
        $draft = $this->draftWithEquipment([
            $firstEquipment,
            $secondEquipment,
        ]);

        $response = $this->postSubmission($draft, 'submit-success-key')
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath(
                'data.status',
                EquipmentRequest::STATUS_AWAITING_PICKUP
            )
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'id',
                    'status',
                    'created_at',
                    'items' => [
                        ['equipment_id'],
                    ],
                    'code' => ['public_code', 'issued_at'],
                ],
                'errors',
            ]);

        $requestId = (int) $response->json('data.id');
        $code = $response->json('data.code.public_code');
        $this->assertMatchesRegularExpression('/^PED-[A-Z0-9]{8}$/', $code);
        $this->assertSame(
            ['id', 'status', 'created_at', 'items', 'code'],
            array_keys($response->json('data'))
        );
        $this->assertArrayNotHasKey(
            'solicitante_user_id',
            $response->json('data')
        );
        $this->assertSame(
            [
                (int) $firstEquipment->id,
                (int) $secondEquipment->id,
            ],
            array_column($response->json('data.items'), 'equipment_id')
        );

        $this->assertDatabaseHas('requests', [
            'id' => $requestId,
            'request_draft_id' => $draft->id,
            'technician_user_id' => $this->technician->id,
            'created_by_session_id' => $this->session->id,
            'solicitante_user_id' => null,
            'status' => EquipmentRequest::STATUS_AWAITING_PICKUP,
        ]);
        $this->assertSame(
            RequestDraft::STATUS_REGISTERED,
            $draft->fresh()->status
        );
        $this->assertSame(2, $draft->items()->count());
        $this->assertSame(2, $draft->operations()->count());
        $this->assertSame(2, RequestItem::query()
            ->where('request_id', $requestId)
            ->count());
        $this->assertSame(
            [
                (int) $firstEquipment->id,
                (int) $secondEquipment->id,
            ],
            RequestItem::query()
                ->where('request_id', $requestId)
                ->orderBy('equipment_id')
                ->pluck('equipment_id')
                ->map(fn ($id) => (int) $id)
                ->all()
        );
        $this->assertDatabaseHas('request_codes', [
            'request_id' => $requestId,
            'public_code' => $code,
        ]);
        $this->assertDatabaseHas('request_code_events', [
            'request_code_id' => RequestCode::query()
                ->where('request_id', $requestId)
                ->value('id'),
            'actor_user_id' => $this->technician->id,
            'event_type' => RequestCodeEvent::EVENT_ISSUED,
        ]);
        $this->assertSame('DISPONIVEL', $firstEquipment->fresh()->status);
        $this->assertSame('DISPONIVEL', $secondEquipment->fresh()->status);
    }

    public function test_non_technician_cannot_submit(): void
    {
        $solicitanteRole = UserRole::query()
            ->where('name', 'SOLICITANTE')
            ->firstOrFail();
        $solicitante = User::factory()->create([
            'department_id' => $this->technician->department_id,
            'role_id' => $solicitanteRole->id,
        ]);
        [$session, $token] = $this->issueToken($solicitante);
        $draft = $this->draftWithEquipment(
            [$this->createEquipment()],
            $this->technician,
            $this->session
        );

        $this->withToken($token)
            ->withHeader('Idempotency-Key', 'non-technician-key')
            ->postJson('/api/v1/request-drafts/'.$draft->id.'/submit', [])
            ->assertForbidden()
            ->assertJsonPath('errors.code', 'FORBIDDEN');

        $this->assertSame(0, EquipmentRequest::query()->count());
        $this->assertSame((int) $solicitante->id, (int) $session->user_id);
    }

    public function test_unauthenticated_user_cannot_submit(): void
    {
        $draft = $this->draftWithEquipment([$this->createEquipment()]);

        $this->postJson(
            '/api/v1/request-drafts/'.$draft->id.'/submit',
            []
        )->assertUnauthorized()
            ->assertJsonPath('errors.code', 'UNAUTHENTICATED');
    }

    public function test_revoked_session_cannot_submit(): void
    {
        $draft = $this->draftWithEquipment([$this->createEquipment()]);
        $this->session->update([
            'status' => UserSession::STATUS_REVOKED,
            'revoked_at' => now(),
        ]);

        $this->postSubmission($draft, 'invalid-session-key')
            ->assertUnauthorized()
            ->assertJsonPath('errors.code', 'UNAUTHENTICATED');
        $this->assertSame(0, EquipmentRequest::query()->count());
    }

    public function test_technician_cannot_submit_another_technicians_draft(): void
    {
        $otherTechnician = $this->createTechnician();
        [$otherSession] = $this->issueToken($otherTechnician);
        $otherDraft = app(RequestDraftService::class)->openOrCreate(
            $otherTechnician,
            (int) $otherSession->id
        );

        $this->postSubmission($otherDraft, 'foreign-draft-key')
            ->assertNotFound()
            ->assertJsonPath('errors.code', 'RESOURCE_NOT_FOUND');
        $this->assertSame(0, EquipmentRequest::query()->count());
    }

    public function test_submission_body_rejects_client_identity_and_device_time_fields(): void
    {
        $draft = $this->draftWithEquipment([$this->createEquipment()]);

        $this->withToken($this->accessToken)
            ->withHeader('Idempotency-Key', 'forbidden-body-key')
            ->postJson('/api/v1/request-drafts/'.$draft->id.'/submit', [
                'technician_id' => $this->technician->id,
                'session_id' => $this->session->id,
                'solicitante_user_id' => $this->technician->id,
                'device_time' => '2000-01-01T00:00:00Z',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.code', 'VALIDATION_ERROR');

        $this->assertSame(0, EquipmentRequest::query()->count());
        $this->assertDatabaseMissing('idempotency_records', [
            'idempotency_key' => 'forbidden-body-key',
        ]);
    }

    public function test_missing_idempotency_key_is_rejected(): void
    {
        $draft = $this->draftWithEquipment([$this->createEquipment()]);

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/request-drafts/'.$draft->id.'/submit', [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.code', 'VALIDATION_ERROR');
    }

    public function test_expired_draft_is_persisted_as_expired_without_caching_conflict(): void
    {
        $draft = $this->draftWithEquipment([$this->createEquipment()]);
        $this->addOperation(
            $draft,
            $this->createEquipment(),
            3
        );
        $draft->update([
            'last_activity_at' => now()->subMinutes(121),
        ]);

        $this->postSubmission($draft, 'expired-draft-key')
            ->assertConflict()
            ->assertJsonPath('errors.code', 'BUSINESS_CONFLICT');

        $this->assertSame(
            RequestDraft::STATUS_EXPIRED,
            $draft->fresh()->status
        );
        $this->assertDatabaseHas('request_draft_operation_results', [
            'request_draft_operation_id' => $draft->operations()
                ->where('sequence_number', 3)
                ->value('id'),
            'status' => RequestDraftOperationResult::STATUS_REJECTED,
            'result_code' => 'DRAFT_EXPIRED',
        ]);
        $this->assertDatabaseMissing('idempotency_records', [
            'idempotency_key' => 'expired-draft-key',
        ]);
        $this->assertSame(0, EquipmentRequest::query()->count());
    }

    public function test_empty_draft_cannot_be_submitted(): void
    {
        $draft = app(RequestDraftService::class)->openOrCreate(
            $this->technician,
            (int) $this->session->id
        );

        $this->postSubmission($draft, 'empty-draft-key')
            ->assertConflict()
            ->assertJsonPath('errors.code', 'BUSINESS_CONFLICT');
        $this->assertSame(0, EquipmentRequest::query()->count());
        $this->assertDatabaseMissing('idempotency_records', [
            'idempotency_key' => 'empty-draft-key',
        ]);
    }

    public function test_pending_operation_prevents_submission(): void
    {
        $firstEquipment = $this->createEquipment();
        $draft = $this->draftWithEquipment([$firstEquipment]);
        $this->addOperation($draft, $this->createEquipment(), 3);

        $this->postSubmission($draft, 'pending-operation-key')
            ->assertConflict()
            ->assertJsonPath('errors.code', 'BUSINESS_CONFLICT');
        $this->assertSame(0, EquipmentRequest::query()->count());
        $this->assertDatabaseMissing('idempotency_records', [
            'idempotency_key' => 'pending-operation-key',
        ]);
    }

    public function test_incomplete_cursor_prevents_submission_even_without_pending_results(): void
    {
        $firstEquipment = $this->createEquipment();
        $draft = $this->draftWithEquipment([$firstEquipment]);
        $unavailable = $this->createEquipment('EMPRESTADO');
        $this->addOperation($draft, $unavailable, 3);

        $this->assertSame(1, (int) $draft->fresh()
            ->last_processed_operation_sequence);
        $this->assertSame(
            RequestDraftOperationResult::STATUS_REJECTED,
            $draft->operations()
                ->where('sequence_number', 3)
                ->firstOrFail()
                ->result
                ->status
        );

        $this->postSubmission($draft, 'incomplete-cursor-key')
            ->assertConflict()
            ->assertJsonPath('errors.code', 'BUSINESS_CONFLICT');
        $this->assertSame(0, EquipmentRequest::query()->count());
    }

    public function test_equipment_unavailable_at_submission_is_rejected(): void
    {
        $equipment = $this->createEquipment();
        $draft = $this->draftWithEquipment([$equipment]);
        $equipment->update(['status' => 'EMPRESTADO']);

        $this->postSubmission($draft, 'unavailable-equipment-key')
            ->assertConflict()
            ->assertJsonPath('errors.code', 'BUSINESS_CONFLICT');
        $this->assertSame(0, EquipmentRequest::query()->count());
        $this->assertSame(0, RequestCode::query()->count());
    }

    public function test_equipment_in_another_active_request_is_rejected(): void
    {
        $equipment = $this->createEquipment();
        $draft = $this->draftWithEquipment([$equipment]);
        $this->createActiveRequestForEquipment($equipment);

        $this->postSubmission($draft, 'active-request-equipment-key')
            ->assertConflict()
            ->assertJsonPath('errors.code', 'BUSINESS_CONFLICT');
        $this->assertSame(1, EquipmentRequest::query()->count());
        $this->assertSame(1, RequestCode::query()->count());
    }

    public function test_successful_submission_reserves_equipment_against_later_requests(): void
    {
        $equipment = $this->createEquipment();
        $firstDraft = $this->draftWithEquipment([$equipment]);
        $this->postSubmission($firstDraft, 'reservation-first-key')
            ->assertCreated();

        $secondDraft = $this->draftWithEquipment([$equipment]);
        $this->postSubmission($secondDraft, 'reservation-second-key')
            ->assertConflict()
            ->assertJsonPath('errors.code', 'BUSINESS_CONFLICT');

        $this->assertSame(1, EquipmentRequest::query()->count());
        $this->assertSame(1, RequestCode::query()->count());
    }

    public function test_same_key_replays_original_created_response(): void
    {
        $draft = $this->draftWithEquipment([$this->createEquipment()]);

        $first = $this->postSubmission($draft, 'same-submit-key')
            ->assertCreated();
        $replay = $this->postSubmission($draft, 'same-submit-key')
            ->assertCreated();

        $this->assertSame($first->json(), $replay->json());
        $this->assertSame(1, EquipmentRequest::query()->count());
        $this->assertSame(1, RequestCode::query()->count());
        $this->assertSame(1, RequestCodeEvent::query()->count());
    }

    public function test_same_key_with_different_draft_returns_idempotency_conflict(): void
    {
        $firstDraft = $this->draftWithEquipment([$this->createEquipment()]);
        $this->postSubmission($firstDraft, 'reused-submit-key')->assertCreated();
        $secondDraft = app(RequestDraftService::class)->openOrCreate(
            $this->technician,
            (int) $this->session->id
        );

        $this->postSubmission($secondDraft, 'reused-submit-key')
            ->assertConflict()
            ->assertJsonPath('errors.code', 'IDEMPOTENCY_KEY_REUSED');

        $this->assertSame(1, EquipmentRequest::query()->count());
        $this->assertSame(
            RequestDraft::STATUS_COMPOSING,
            $secondDraft->fresh()->status
        );
    }

    public function test_different_key_recovers_registered_draft_without_duplicates(): void
    {
        $draft = $this->draftWithEquipment([$this->createEquipment()]);
        $first = $this->postSubmission($draft, 'first-submit-key')
            ->assertCreated();
        $recovered = $this->postSubmission($draft, 'second-submit-key')
            ->assertOk();

        $this->assertSame($first->json('data'), $recovered->json('data'));
        $this->assertSame(1, EquipmentRequest::query()->count());
        $this->assertSame(1, RequestCode::query()->count());
        $this->assertSame(1, RequestCodeEvent::query()->count());
    }

    public function test_replay_still_checks_current_technician_authorization(): void
    {
        $draft = $this->draftWithEquipment([$this->createEquipment()]);
        $this->postSubmission($draft, 'authorized-replay-key')->assertCreated();
        $solicitanteRole = UserRole::query()
            ->where('name', 'SOLICITANTE')
            ->firstOrFail();
        $this->technician->role()->associate($solicitanteRole);
        $this->technician->save();

        $this->postSubmission($draft, 'authorized-replay-key')
            ->assertForbidden()
            ->assertJsonPath('errors.code', 'FORBIDDEN');
        $this->assertSame(1, EquipmentRequest::query()->count());
    }

    public function test_public_codes_are_unique_across_submitted_requests(): void
    {
        $firstDraft = $this->draftWithEquipment([$this->createEquipment()]);
        $first = $this->postSubmission($firstDraft, 'unique-code-first')
            ->assertCreated();

        $secondDraft = $this->draftWithEquipment([$this->createEquipment()]);
        $second = $this->postSubmission($secondDraft, 'unique-code-second')
            ->assertCreated();

        $firstCode = $first->json('data.code.public_code');
        $secondCode = $second->json('data.code.public_code');
        $this->assertNotSame($firstCode, $secondCode);
        $this->assertSame(
            2,
            RequestCode::query()->distinct()->count('public_code')
        );
    }

    public function test_public_code_collision_retries_with_a_new_secure_code(): void
    {
        $existingEquipment = $this->createEquipment();
        $existingRequest = $this->createActiveRequestForEquipment(
            $existingEquipment
        );
        $existingCode = $existingRequest->code()->value('public_code');
        $newDraft = $this->draftWithEquipment([$this->createEquipment()]);
        $submissionService = new class(app(RequestDraftAccessService::class)) extends RequestDraftSubmissionService
        {
            /**
             * @var list<string>
             */
            public array $codes;

            protected function generatePublicCode(): string
            {
                return array_shift($this->codes);
            }
        };
        $submissionService->codes = [
            $existingCode,
            'PED-NEWCODE1',
        ];
        $this->app->instance(
            RequestDraftSubmissionService::class,
            $submissionService
        );

        $response = $this->postSubmission($newDraft, 'collision-retry-key')
            ->assertCreated();

        $this->assertSame('PED-NEWCODE1', $response->json('data.code.public_code'));
        $this->assertSame(2, RequestCode::query()->count());
    }

    public function test_code_collision_attempts_are_bounded(): void
    {
        $existingRequest = $this->createActiveRequestForEquipment(
            $this->createEquipment()
        );
        $collisionCode = $existingRequest->code()->value('public_code');
        $draft = $this->draftWithEquipment([$this->createEquipment()]);
        $submissionService = new class(app(RequestDraftAccessService::class)) extends RequestDraftSubmissionService
        {
            public int $generatedCodes = 0;

            public string $collisionCode;

            protected function generatePublicCode(): string
            {
                $this->generatedCodes++;

                return $this->collisionCode;
            }
        };
        $submissionService->collisionCode = $collisionCode;
        $this->app->instance(
            RequestDraftSubmissionService::class,
            $submissionService
        );

        $this->postSubmission($draft, 'bounded-code-retry-key')
            ->assertServerError();

        $this->assertSame(5, $submissionService->generatedCodes);
        $this->assertSame(1, EquipmentRequest::query()->count());
        $this->assertSame(1, RequestCode::query()->count());
        $this->assertSame(
            RequestDraft::STATUS_COMPOSING,
            $draft->fresh()->status
        );
        $this->assertDatabaseMissing('idempotency_records', [
            'idempotency_key' => 'bounded-code-retry-key',
        ]);
    }

    public function test_unrelated_unique_error_is_not_treated_as_code_collision(): void
    {
        $this->createActiveRequestForEquipment($this->createEquipment());
        $draft = $this->draftWithEquipment([$this->createEquipment()]);
        $previous = new PDOException(
            'SQLSTATE[23000]: Integrity constraint violation: 19 '
            .'UNIQUE constraint failed: request_codes.request_id'
        );
        $previous->errorInfo = [
            '23000',
            19,
            'UNIQUE constraint failed: request_codes.request_id',
        ];
        $exception = new QueryException(
            'sqlite',
            'insert into request_codes values (...)',
            [],
            $previous,
            ['driver' => 'sqlite']
        );
        Event::listen(
            'eloquent.creating: '.RequestCode::class,
            static function () use ($exception): never {
                throw $exception;
            }
        );
        $submissionService = new class(app(RequestDraftAccessService::class)) extends RequestDraftSubmissionService
        {
            public int $generatedCodes = 0;

            protected function generatePublicCode(): string
            {
                $this->generatedCodes++;

                return 'PED-VALID123';
            }
        };
        $this->app->instance(
            RequestDraftSubmissionService::class,
            $submissionService
        );

        $this->postSubmission($draft, 'unrelated-code-error-key')
            ->assertServerError();

        $this->assertSame(1, $submissionService->generatedCodes);
        $this->assertSame(1, EquipmentRequest::query()->count());
        $this->assertSame(1, RequestCode::query()->count());
        $this->assertSame(
            RequestDraft::STATUS_COMPOSING,
            $draft->fresh()->status
        );
        $this->assertDatabaseMissing('idempotency_records', [
            'idempotency_key' => 'unrelated-code-error-key',
        ]);
    }

    public function test_item_creation_failure_rolls_back_the_entire_submission(): void
    {
        $draft = $this->draftWithEquipment([$this->createEquipment()]);
        Event::listen(
            'eloquent.creating: '.RequestItem::class,
            static function (): never {
                throw new \RuntimeException('Injected request item failure.');
            }
        );

        $this->postSubmission($draft, 'item-failure-key')->assertServerError();
        $this->assertSubmissionRolledBack($draft, 'item-failure-key');
    }

    public function test_code_creation_failure_rolls_back_the_entire_submission(): void
    {
        $draft = $this->draftWithEquipment([$this->createEquipment()]);
        Event::listen(
            'eloquent.creating: '.RequestCode::class,
            static function (): never {
                throw new \RuntimeException('Injected request code failure.');
            }
        );

        $this->postSubmission($draft, 'code-failure-key')->assertServerError();
        $this->assertSubmissionRolledBack($draft, 'code-failure-key');
    }

    private function assertSubmissionRolledBack(
        RequestDraft $draft,
        string $idempotencyKey
    ): void {
        $this->assertSame(0, EquipmentRequest::query()->count());
        $this->assertSame(0, RequestItem::query()->count());
        $this->assertSame(0, RequestCode::query()->count());
        $this->assertSame(0, RequestCodeEvent::query()->count());
        $this->assertSame(RequestDraft::STATUS_COMPOSING, $draft->fresh()->status);
        $this->assertSame(1, $draft->items()->count());
        $this->assertDatabaseMissing('idempotency_records', [
            'idempotency_key' => $idempotencyKey,
        ]);
    }

    private function postSubmission(
        RequestDraft $draft,
        string $key,
        array $body = []
    ): TestResponse {
        return $this->withToken($this->accessToken)
            ->withHeader('Idempotency-Key', $key)
            ->postJson(
                '/api/v1/request-drafts/'.$draft->id.'/submit',
                $body
            );
    }

    /**
     * @param  list<Equipment>  $equipment
     */
    private function draftWithEquipment(
        array $equipment,
        ?User $technician = null,
        ?UserSession $session = null
    ): RequestDraft {
        $technician ??= $this->technician;
        $session ??= $this->session;
        $draft = app(RequestDraftService::class)->openOrCreate(
            $technician,
            (int) $session->id
        );

        foreach (array_values($equipment) as $index => $item) {
            $this->addOperation(
                $draft,
                $item,
                $index + 1,
                $technician,
                $session
            );
        }

        return $draft->fresh();
    }

    private function addOperation(
        RequestDraft $draft,
        Equipment $equipment,
        int $sequence,
        ?User $technician = null,
        ?UserSession $session = null
    ): array {
        return app(RequestDraftOperationService::class)->submit(
            $technician ?? $this->technician,
            (int) ($session ?? $this->session)->id,
            (int) $draft->id,
            [
                'operation_id' => (string) Str::uuid(),
                'sequence_number' => $sequence,
                'operation_type' => RequestDraftOperation::TYPE_ADD,
                'equipment_id' => (int) $equipment->id,
            ]
        );
    }

    private function createEquipment(string $status = 'DISPONIVEL'): Equipment
    {
        $suffix = strtoupper(Str::random(8));

        return Equipment::query()->create([
            'code' => 'SUB-'.$suffix,
            'name' => 'Equipamento de submissão '.$suffix,
            'category_id' => $this->category->id,
            'status' => $status,
        ]);
    }

    private function createActiveRequestForEquipment(
        Equipment $equipment
    ): EquipmentRequest {
        $draft = RequestDraft::query()->create([
            'technician_user_id' => $this->technician->id,
            'user_session_id' => $this->session->id,
            'status' => RequestDraft::STATUS_REGISTERED,
            'last_activity_at' => now(),
            'last_processed_operation_sequence' => 0,
        ]);
        $request = EquipmentRequest::query()->create([
            'request_draft_id' => $draft->id,
            'technician_user_id' => $this->technician->id,
            'created_by_session_id' => $this->session->id,
            'solicitante_user_id' => null,
            'status' => EquipmentRequest::STATUS_AWAITING_PICKUP,
        ]);
        RequestItem::query()->create([
            'request_id' => $request->id,
            'equipment_id' => $equipment->id,
        ]);
        $code = RequestCode::query()->create([
            'request_id' => $request->id,
            'public_code' => 'PED-'.strtoupper(Str::random(8)),
        ]);
        RequestCodeEvent::query()->create([
            'request_code_id' => $code->id,
            'actor_user_id' => $this->technician->id,
            'event_type' => RequestCodeEvent::EVENT_ISSUED,
        ]);

        return $request;
    }

    private function createTechnician(): User
    {
        $technicianRole = UserRole::query()
            ->where('name', 'TECNICO')
            ->firstOrFail();

        return User::factory()->create([
            'department_id' => $this->technician->department_id,
            'role_id' => $technicianRole->id,
        ]);
    }

    private function issueToken(User $user): array
    {
        $now = now();
        $session = UserSession::query()->create([
            'user_id' => $user->id,
            'device_id' => 'draft-submit-'.Str::random(12),
            'last_activity_at' => $now,
            'expires_at' => $now->copy()->addMinutes(20),
            'status' => UserSession::STATUS_ACTIVE,
        ]);
        $user->setAccessTokenSessionId((int) $session->id);

        try {
            $token = $user->createToken(
                'request-draft-submission-test',
                ['*'],
                $now->copy()->addHours(6)
            )->plainTextToken;
        } finally {
            $user->setAccessTokenSessionId(null);
        }

        return [$session, $token];
    }
}
