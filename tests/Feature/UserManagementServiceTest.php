<?php

namespace Tests\Feature;

use App\Exceptions\EmailAlreadyRegisteredException;
use App\Models\Department;
use App\Models\User;
use App\Models\UserAuditLog;
use App\Models\UserRole;
use App\Services\Users\UserManagementService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PDOException;
use Tests\TestCase;

class UserManagementServiceTest extends TestCase
{
    use RefreshDatabase;

    private int $departmentId;

    private int $solicitanteRoleId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            \Database\Seeders\DepartmentSeeder::class,
            \Database\Seeders\UserRoleSeeder::class,
        ]);

        $this->departmentId = (int) Department::query()->value('id');
        $this->solicitanteRoleId = (int) UserRole::query()
            ->where('name', 'SOLICITANTE')
            ->value('id');
    }

    public function test_profile_update_persists_changes_and_audit_log(): void
    {
        $user = $this->createUser('perfil@isptec.co.ao');

        $updated = app(UserManagementService::class)->updateProfile(
            $user,
            $user,
            ['full_name' => 'Nome Actualizado', 'email' => 'NOVO@ISPTEC.CO.AO']
        );

        $this->assertSame('Nome Actualizado', $updated->full_name);
        $this->assertSame('novo@isptec.co.ao', $updated->email);
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'full_name' => 'Nome Actualizado',
            'email' => 'novo@isptec.co.ao',
        ]);
        $this->assertDatabaseHas('user_audit_logs', [
            'actor_id' => $user->id,
            'target_user_id' => $user->id,
            'action' => 'USER_PROFILE_UPDATED',
        ]);
    }

    public function test_previously_used_profile_email_throws_conflict_without_changes(): void
    {
        $target = $this->createUser('perfil@isptec.co.ao');
        $this->createUser('usado@isptec.co.ao');

        try {
            app(UserManagementService::class)->updateProfile(
                $target,
                $target,
                ['full_name' => 'Não deve persistir', 'email' => 'usado@isptec.co.ao']
            );
            $this->fail('Expected the existing email conflict.');
        } catch (EmailAlreadyRegisteredException) {
            $this->assertDatabaseHas('users', [
                'id' => $target->id,
                'full_name' => $target->full_name,
                'email' => 'perfil@isptec.co.ao',
            ]);
            $this->assertSame(0, UserAuditLog::query()->count());
        }
    }

    public function test_email_unique_race_during_profile_save_is_converted_and_rolled_back(): void
    {
        $target = $this->createUser('antes@isptec.co.ao');
        $newEmail = 'corrida@isptec.co.ao';

        Event::listen('eloquent.updating: '.User::class, function (User $user) use (
            $target,
            $newEmail
        ): void {
            if ($user->is($target) && $user->email === $newEmail) {
                DB::table('users')->insert($this->userRow(
                    'Utilizador concorrente',
                    $newEmail
                ));
            }
        });

        try {
            app(UserManagementService::class)->updateProfile(
                $target,
                $target,
                ['full_name' => 'Nome alterado', 'email' => $newEmail]
            );
            $this->fail('Expected the unique email race to become a conflict.');
        } catch (EmailAlreadyRegisteredException) {
            $this->assertDatabaseHas('users', [
                'id' => $target->id,
                'full_name' => $target->full_name,
                'email' => 'antes@isptec.co.ao',
            ]);
            $this->assertDatabaseMissing('users', ['email' => $newEmail]);
            $this->assertSame(0, UserAuditLog::query()->count());
        }
    }

    public function test_other_unique_constraint_violation_is_preserved(): void
    {
        $user = $this->createUser('perfil@isptec.co.ao');
        $exception = $this->queryException(
            'mysql',
            1062,
            "Duplicate entry 'value' for key 'users_other_unique'"
        );
        $this->throwWhenUpdating($user, $exception);

        try {
            app(UserManagementService::class)->updateProfile(
                $user,
                $user,
                ['full_name' => 'Nome que falha']
            );
            $this->fail('Expected the unrelated unique error to propagate.');
        } catch (QueryException $caught) {
            $this->assertSame($exception, $caught);
            $this->assertDatabaseMissing('users', ['full_name' => 'Nome que falha']);
            $this->assertSame(0, UserAuditLog::query()->count());
        }
    }

    public function test_mysql_users_email_constraint_violation_is_converted(): void
    {
        $user = $this->createUser('perfil@isptec.co.ao');
        $this->throwWhenUpdating(
            $user,
            $this->queryException(
                'mysql',
                1062,
                "Duplicate entry 'corrida@isptec.co.ao' for key 'users_email_unique'"
            )
        );

        try {
            app(UserManagementService::class)->updateProfile(
                $user,
                $user,
                ['email' => 'corrida@isptec.co.ao']
            );
            $this->fail('Expected the MySQL email constraint to become a conflict.');
        } catch (EmailAlreadyRegisteredException) {
            $this->assertDatabaseHas('users', [
                'id' => $user->id,
                'email' => 'perfil@isptec.co.ao',
            ]);
            $this->assertSame(0, UserAuditLog::query()->count());
        }
    }

    public function test_unrelated_sql_error_is_preserved(): void
    {
        $user = $this->createUser('perfil@isptec.co.ao');
        $exception = $this->queryException(
            'sqlite',
            1,
            'SQLSTATE[HY000]: General error: 1 no such column: broken_column'
        );
        $this->throwWhenUpdating($user, $exception);

        try {
            app(UserManagementService::class)->updateProfile(
                $user,
                $user,
                ['full_name' => 'Nome que falha']
            );
            $this->fail('Expected the unrelated SQL error to propagate.');
        } catch (QueryException $caught) {
            $this->assertSame($exception, $caught);
            $this->assertDatabaseMissing('users', ['full_name' => 'Nome que falha']);
            $this->assertSame(0, UserAuditLog::query()->count());
        }
    }

    private function createUser(string $email): User
    {
        return User::factory()->create([
            'full_name' => 'Utilizador de teste',
            'email' => $email,
            'department_id' => $this->departmentId,
            'role_id' => $this->solicitanteRoleId,
            'is_master_technician' => false,
            'failed_login_attempts' => 0,
            'login_blocked' => false,
            'status' => 'ACTIVO',
        ]);
    }

    private function userRow(string $name, string $email): array
    {
        return [
            'full_name' => $name,
            'email' => $email,
            'password_hash' => 'hashed-placeholder',
            'department_id' => $this->departmentId,
            'role_id' => $this->solicitanteRoleId,
            'is_master_technician' => false,
            'failed_login_attempts' => 0,
            'login_blocked' => false,
            'status' => 'ACTIVO',
        ];
    }

    private function throwWhenUpdating(User $target, QueryException $exception): void
    {
        Event::listen('eloquent.updating: '.User::class, function (User $user) use (
            $target,
            $exception
        ): void {
            if ($user->is($target)) {
                throw $exception;
            }
        });
    }

    private function queryException(
        string $driver,
        int $nativeCode,
        string $message
    ): QueryException {
        $previous = new PDOException(
            "SQLSTATE[23000]: Integrity constraint violation: {$nativeCode} {$message}"
        );
        $previous->errorInfo = [
            $driver === 'mysql' ? '23000' : 'HY000',
            $nativeCode,
            $message,
        ];

        return new QueryException(
            $driver,
            'update users set full_name = ? where id = ?',
            ['Nome que falha', 1],
            $previous,
            ['driver' => $driver]
        );
    }
}
