<?php

namespace Tests\Feature;

use App\Exceptions\EmailAlreadyRegisteredException;
use App\Models\Department;
use App\Models\User;
use App\Services\Auth\RegisterUserService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PDOException;
use Tests\TestCase;

class RegisterUserServiceTest extends TestCase
{
    use RefreshDatabase;

    private int $departmentId;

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
    }

    public function test_register_creates_a_solicitante_for_a_new_email(): void
    {
        $user = app(RegisterUserService::class)->register(
            $this->registrationData('novo@isptec.co.ao')
        );

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'email' => 'novo@isptec.co.ao',
            'status' => 'ACTIVO',
        ]);
        $this->assertSame('SOLICITANTE', $user->role()->value('name'));
    }

    public function test_previously_registered_email_still_throws_email_conflict(): void
    {
        $service = app(RegisterUserService::class);
        $data = $this->registrationData('existente@isptec.co.ao');
        $service->register($data);

        try {
            $service->register($data);
            $this->fail('Expected an email-already-registered conflict.');
        } catch (EmailAlreadyRegisteredException) {
            $this->assertSame(1, User::query()
                ->where('email', 'existente@isptec.co.ao')
                ->count());
        }
    }

    public function test_email_unique_violation_during_save_is_converted_and_rolled_back(): void
    {
        $email = 'concorrente@isptec.co.ao';
        $roleId = DB::table('user_roles')
            ->where('name', 'SOLICITANTE')
            ->value('id');

        Event::listen(
            'eloquent.creating: '.User::class,
            function (User $user) use ($email, $roleId): void {
                if ($user->email !== $email) {
                    return;
                }

                // Simular outra transacção a ganhar a corrida após a verificação prévia.
                DB::table('users')->insert([
                    'full_name' => 'Registo concorrente',
                    'email' => $email,
                    'password_hash' => 'hashed-placeholder',
                    'department_id' => $this->departmentId,
                    'role_id' => $roleId,
                    'is_master_technician' => false,
                    'failed_login_attempts' => 0,
                    'login_blocked' => false,
                    'status' => 'ACTIVO',
                ]);
            }
        );

        try {
            app(RegisterUserService::class)->register(
                $this->registrationData($email)
            );
            $this->fail('Expected the email unique violation to be converted.');
        } catch (EmailAlreadyRegisteredException) {
            // A transacção do registo reverte também a linha concorrente simulada.
            $this->assertDatabaseMissing('users', ['email' => $email]);
        }
    }

    public function test_mysql_email_index_signature_is_converted(): void
    {
        $emailViolation = $this->queryException(
            'mysql',
            1062,
            "Duplicate entry 'email' for key 'users_email_unique'"
        );
        $this->throwWhenUserIsCreated($emailViolation);

        try {
            app(RegisterUserService::class)->register(
                $this->registrationData('mysql-race@isptec.co.ao')
            );
            $this->fail('Expected the MySQL email constraint to be converted.');
        } catch (EmailAlreadyRegisteredException) {
            $this->assertDatabaseMissing('users', [
                'email' => 'mysql-race@isptec.co.ao',
            ]);
        }
    }

    public function test_other_unique_constraint_is_propagated_without_email_conversion(): void
    {
        $existing = app(RegisterUserService::class)->register(
            $this->registrationData('existente-pk@isptec.co.ao')
        );

        Event::listen(
            'eloquent.creating: '.User::class,
            function (User $user) use ($existing): void {
                if ($user->email === 'nova-pk@isptec.co.ao') {
                    $user->id = $existing->id;
                }
            }
        );

        try {
            app(RegisterUserService::class)->register(
                $this->registrationData('nova-pk@isptec.co.ao')
            );
            $this->fail('Expected the primary key violation to remain a QueryException.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('users.id', $exception->getMessage());
        }

        $this->assertDatabaseMissing('users', [
            'email' => 'nova-pk@isptec.co.ao',
        ]);
    }

    public function test_unrelated_sql_error_is_propagated_and_does_not_leave_a_user(): void
    {
        $email = 'fk-error@isptec.co.ao';

        try {
            app(RegisterUserService::class)->register(
                $this->registrationData($email, departmentId: 999999)
            );
            $this->fail('Expected the department foreign key error.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString(
                'FOREIGN KEY constraint failed',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseMissing('users', ['email' => $email]);
    }

    public function test_register_endpoint_idempotency_still_replays_the_original_response(): void
    {
        $data = $this->registrationData('idempotente@isptec.co.ao');
        $headers = ['Idempotency-Key' => 'register-idempotency-key'];

        $first = $this->postJson('/api/v1/auth/register', $data, $headers);
        $replay = $this->postJson('/api/v1/auth/register', $data, $headers);

        $first->assertCreated();
        $replay->assertCreated();
        $this->assertSame($first->json(), $replay->json());
        $this->assertSame(1, User::query()
            ->where('email', 'idempotente@isptec.co.ao')
            ->count());
    }

    public function test_register_endpoint_returns_http_409_for_an_existing_email(): void
    {
        $data = $this->registrationData('conflito@isptec.co.ao');

        $this->postJson(
            '/api/v1/auth/register',
            $data,
            ['Idempotency-Key' => 'register-email-first']
        )->assertCreated();

        $this->postJson(
            '/api/v1/auth/register',
            $data,
            ['Idempotency-Key' => 'register-email-second']
        )->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data', null)
            ->assertJsonPath('errors.code', 'EMAIL_ALREADY_REGISTERED');
    }

    private function registrationData(
        string $email,
        ?int $departmentId = null
    ): array {
        return [
            'full_name' => 'Utilizador de Teste',
            'email' => $email,
            'department_id' => $departmentId ?? $this->departmentId,
            'password' => 'Password123!',
        ];
    }

    private function throwWhenUserIsCreated(QueryException $exception): void
    {
        Event::listen(
            'eloquent.creating: '.User::class,
            static function () use ($exception): never {
                throw $exception;
            }
        );
    }

    private function queryException(
        string $driver,
        int $nativeCode,
        string $driverMessage
    ): QueryException {
        $previous = new PDOException(
            "SQLSTATE[23000]: Integrity constraint violation: {$nativeCode} {$driverMessage}"
        );
        $previous->errorInfo = ['23000', $nativeCode, $driverMessage];

        return new QueryException(
            $driver,
            'insert into users (...) values (...)',
            [],
            $previous,
            ['driver' => $driver]
        );
    }
}
