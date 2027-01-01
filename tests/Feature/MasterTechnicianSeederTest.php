<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use App\Models\UserRole;
use Database\Seeders\DepartmentSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\MasterTechnicianSeeder;
use Database\Seeders\UserRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class MasterTechnicianSeederTest extends TestCase
{
    use RefreshDatabase;

    private Department $department;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([DepartmentSeeder::class, UserRoleSeeder::class]);
        $this->department = Department::query()
            ->where('name', 'like', 'DTI -%')
            ->where('status', 'ACTIVO')
            ->firstOrFail();
        $this->setMasterConfiguration();
    }

    public function test_it_creates_an_active_master_technician_with_a_hashed_password(): void
    {
        app(MasterTechnicianSeeder::class)->run();

        $user = User::query()
            ->where('email', 'master.seed@isptec.co.ao')
            ->firstOrFail();

        $this->assertSame('Técnico Master Inicial', $user->full_name);
        $this->assertSame('TECNICO', $user->role?->name);
        $this->assertTrue($user->is_master_technician);
        $this->assertSame((int) $this->department->id, (int) $user->department_id);
        $this->assertSame('ACTIVO', $user->status);
        $this->assertTrue(Hash::check('Seeder-Test-Password-2026!', $user->password_hash));
        $this->assertNotSame('Seeder-Test-Password-2026!', $user->password_hash);
    }

    public function test_running_the_seeder_again_is_idempotent(): void
    {
        $seeder = app(MasterTechnicianSeeder::class);
        $seeder->run();
        $firstUser = User::query()
            ->where('email', 'master.seed@isptec.co.ao')
            ->firstOrFail();
        $originalHash = $firstUser->password_hash;
        $originalUpdatedAt = $firstUser->updated_at?->toISOString();

        $seeder->run();

        $this->assertSame(
            1,
            User::query()->where('email', 'master.seed@isptec.co.ao')->count()
        );
        $this->assertSame($originalHash, $firstUser->fresh()->password_hash);
        $this->assertSame(
            $originalUpdatedAt,
            $firstUser->fresh()->updated_at?->toISOString()
        );
    }

    public function test_existing_email_with_different_account_data_is_not_modified(): void
    {
        $roleId = (int) UserRole::query()
            ->where('name', 'SOLICITANTE')
            ->value('id');
        $existing = User::factory()->create([
            'full_name' => 'Utilizador existente',
            'email' => 'master.seed@isptec.co.ao',
            'department_id' => $this->department->id,
            'role_id' => $roleId,
            'is_master_technician' => false,
            'status' => 'ACTIVO',
        ]);
        $original = $existing->only([
            'full_name',
            'email',
            'password_hash',
            'department_id',
            'role_id',
            'is_master_technician',
            'status',
        ]);

        try {
            app(MasterTechnicianSeeder::class)->run();
            $this->fail('Expected the existing account to be protected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                'nenhuma alteracao foi aplicada',
                $exception->getMessage()
            );
        }

        $this->assertSame($original, $existing->fresh()->only(array_keys($original)));
        $this->assertSame(1, User::query()->where('email', $existing->email)->count());
    }

    public function test_missing_dti_department_is_rejected_without_creating_user(): void
    {
        $this->department->delete();

        try {
            app(MasterTechnicianSeeder::class)->run();
            $this->fail('Expected a missing DTI department to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                'departamento DTI nao existe',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseMissing('users', [
            'email' => 'master.seed@isptec.co.ao',
        ]);
    }

    public function test_inactive_dti_department_is_rejected_without_creating_user(): void
    {
        $this->department->update(['status' => 'INACTIVO']);

        try {
            app(MasterTechnicianSeeder::class)->run();
            $this->fail('Expected an inactive DTI department to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                'departamento DTI existe, mas esta inactivo',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseMissing('users', [
            'email' => 'master.seed@isptec.co.ao',
        ]);
    }

    public function test_missing_required_configuration_is_rejected_without_creating_user(): void
    {
        $requiredKeys = ['name', 'email', 'password'];

        foreach ($requiredKeys as $requiredKey) {
            config(['geskitinfo.master_seed.'.$requiredKey => null]);

            try {
                app(MasterTechnicianSeeder::class)->run();
                $this->fail('Expected missing configuration to be rejected.');
            } catch (RuntimeException) {
                $this->assertDatabaseMissing('users', [
                    'email' => 'master.seed@isptec.co.ao',
                ]);
            }

            $this->setMasterConfiguration();
        }
    }

    public function test_database_seeder_requires_explicit_master_seed_opt_in(): void
    {
        app(DatabaseSeeder::class)->run();

        $this->assertDatabaseMissing('users', [
            'email' => 'master.seed@isptec.co.ao',
        ]);

        config(['geskitinfo.master_seed.enabled' => true]);
        app(DatabaseSeeder::class)->run();

        $this->assertDatabaseHas('users', [
            'email' => 'master.seed@isptec.co.ao',
            'is_master_technician' => true,
            'status' => 'ACTIVO',
        ]);
    }

    public function test_database_seeder_does_not_create_dti_before_master_check(): void
    {
        $this->department->delete();
        config(['geskitinfo.master_seed.enabled' => true]);

        try {
            app(DatabaseSeeder::class)->run();
            $this->fail('Expected DatabaseSeeder to stop when DTI is missing.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                'departamento DTI nao existe',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseMissing('departments', ['name' => $this->department->name]);
        $this->assertDatabaseMissing('users', [
            'email' => 'master.seed@isptec.co.ao',
        ]);
    }

    private function setMasterConfiguration(): void
    {
        config([
            'geskitinfo.master_seed.enabled' => false,
            'geskitinfo.master_seed.name' => 'Técnico Master Inicial',
            'geskitinfo.master_seed.email' => 'master.seed@isptec.co.ao',
            'geskitinfo.master_seed.password' => 'Seeder-Test-Password-2026!',
        ]);
    }
}
