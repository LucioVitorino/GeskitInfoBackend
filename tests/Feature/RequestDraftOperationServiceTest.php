<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\RequestDraft;
use App\Models\RequestDraftOperation;
use App\Models\RequestDraftOperationResult;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserSession;
use App\Services\Requests\RequestDraftOperationService;
use App\Services\Requests\RequestDraftService;
use Database\Seeders\DepartmentSeeder;
use Database\Seeders\UserRoleSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class RequestDraftOperationServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $technician;

    private UserSession $session;

    private RequestDraft $draft;

    private Equipment $lowerIdEquipment;

    private Equipment $higherIdEquipment;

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
        $this->session = UserSession::query()->create([
            'user_id' => $this->technician->id,
            'device_id' => 'draft-operations-test',
            'last_activity_at' => now(),
            'expires_at' => now()->addMinutes(20),
            'status' => UserSession::STATUS_ACTIVE,
        ]);
        $this->draft = app(RequestDraftService::class)->openOrCreate(
            $this->technician,
            (int) $this->session->id
        );

        $category = EquipmentCategory::query()->create([
            'name' => 'Categoria de teste',
            'description' => 'Categoria para testes de operações de rascunho',
        ]);
        $this->lowerIdEquipment = Equipment::query()->create([
            'code' => 'DRAFT-LOWER',
            'name' => 'Equipamento de ID inferior',
            'category_id' => $category->id,
            'status' => 'DISPONIVEL',
        ]);
        $this->higherIdEquipment = Equipment::query()->create([
            'code' => 'DRAFT-HIGHER',
            'name' => 'Equipamento de ID superior',
            'category_id' => $category->id,
            'status' => 'DISPONIVEL',
        ]);
    }

    public function test_filling_a_gap_selects_incoming_and_queued_equipment_together_in_id_order(): void
    {
        $queued = $this->submit(
            2,
            $this->lowerIdEquipment
        );

        $this->assertSame(
            RequestDraftOperationResult::STATUS_PENDING,
            $queued['result']->status
        );
        $this->assertSame(
            0,
            (int) $this->draft->fresh()->last_processed_operation_sequence
        );

        $equipmentLockQueries = [];
        DB::listen(function (QueryExecuted $query) use (&$equipmentLockQueries): void {
            if (
                str_contains($query->sql, 'from "equipments"')
                && str_contains($query->sql, 'order by "id" asc')
            ) {
                $equipmentLockQueries[] = $query;
            }
        });

        $filling = $this->submit(
            1,
            $this->higherIdEquipment
        );

        $this->assertCount(1, $equipmentLockQueries);
        $this->assertSame(
            [
                (int) $this->lowerIdEquipment->id,
                (int) $this->higherIdEquipment->id,
            ],
            array_map('intval', $equipmentLockQueries[0]->bindings)
        );
        $this->assertSame(
            RequestDraftOperationResult::STATUS_APPLIED,
            $filling['result']->status
        );
        $this->assertSame(
            2,
            (int) $this->draft->fresh()->last_processed_operation_sequence
        );
        $this->assertDatabaseHas('request_draft_operation_results', [
            'request_draft_operation_id' => $queued['operation']->id,
            'status' => RequestDraftOperationResult::STATUS_APPLIED,
        ]);
        $this->assertDatabaseHas('request_draft_items', [
            'request_draft_id' => $this->draft->id,
            'equipment_id' => $this->lowerIdEquipment->id,
        ]);
        $this->assertDatabaseHas('request_draft_items', [
            'request_draft_id' => $this->draft->id,
            'equipment_id' => $this->higherIdEquipment->id,
        ]);
        $this->assertSame(
            2,
            RequestDraftOperation::query()
                ->where('request_draft_id', $this->draft->id)
                ->count()
        );
    }

    /**
     * @return array{
     *   draft: RequestDraft,
     *   operation: RequestDraftOperation,
     *   result: RequestDraftOperationResult,
     *   processed_results: list<RequestDraftOperationResult>
     * }
     */
    private function submit(int $sequence, Equipment $equipment): array
    {
        return app(RequestDraftOperationService::class)->submit(
            $this->technician,
            (int) $this->session->id,
            (int) $this->draft->id,
            [
                'operation_id' => (string) Str::uuid(),
                'sequence_number' => $sequence,
                'operation_type' => RequestDraftOperation::TYPE_ADD,
                'equipment_id' => (int) $equipment->id,
            ]
        );
    }
}
