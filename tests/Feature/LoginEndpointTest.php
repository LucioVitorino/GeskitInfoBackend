<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\RefreshToken;
use App\Models\User;
use App\Models\UserSession;
use App\Services\Auth\RegisterUserService;
use Database\Seeders\DepartmentSeeder;
use Database\Seeders\UserRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\TestCase;

class LoginEndpointTest extends TestCase
{
    use RefreshDatabase;

    private int $departmentId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            DepartmentSeeder::class,
            UserRoleSeeder::class,
        ]);

        $this->departmentId = (int) Department::query()
            ->where('name', 'DTI - Serviços Técnicos')
            ->value('id');
    }

    public function test_correct_login_returns_tokens_and_associates_them_with_the_session(): void
    {
        $user = $this->createUser();
        $user->failed_login_attempts = 2;
        $user->save();

        $response = $this->postJson('/api/v1/auth/login', $this->loginData());

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.email', $user->email)
            ->assertJsonPath('data.session.id', UserSession::query()->value('id'));

        $this->assertSame(0, $user->fresh()->failed_login_attempts);

        $session = UserSession::query()->sole();
        $refreshToken = RefreshToken::query()->sole();
        $refreshPlainText = $response->json('data.refresh_token');
        $accessPlainText = $response->json('data.access_token');
        [$accessTokenId, $accessSecret] = explode('|', $accessPlainText, 2);

        $this->assertSame($session->id, $refreshToken->session_id);
        $this->assertSame(hash('sha256', $refreshPlainText), $refreshToken->token_hash);
        $this->assertNotSame($refreshPlainText, $refreshToken->token_hash);
        $this->assertEqualsWithDelta(
            900,
            strtotime($response->json('data.access_token_expires_at'))
                - $session->created_at->timestamp,
            1
        );
        $this->assertEqualsWithDelta(
            2_592_000,
            $refreshToken->expires_at->timestamp
                - $refreshToken->created_at->timestamp,
            1
        );
        $this->assertEqualsWithDelta(
            1_200,
            $session->expires_at->timestamp - $session->last_activity_at->timestamp,
            1
        );
        $this->assertDatabaseHas('personal_access_tokens', [
            'id' => $accessTokenId,
            'tokenable_id' => $user->id,
            'user_session_id' => $session->id,
            'token' => hash('sha256', $accessSecret),
        ]);
        $this->assertSame($session->id, $response->json('data.session.id'));
    }

    public function test_incorrect_password_returns_generic_401_and_increments_attempts(): void
    {
        $user = $this->createUser();

        $response = $this->postJson('/api/v1/auth/login', [
            ...$this->loginData(),
            'password' => 'Incorrecta123!',
        ]);

        $response->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('data', null)
            ->assertJsonPath('errors.code', 'INVALID_CREDENTIALS')
            ->assertJsonPath('message', 'O e-mail ou a palavra-passe são inválidos.');

        $unknownEmailResponse = $this->postJson('/api/v1/auth/login', [
            ...$this->loginData(),
            'email' => 'inexistente@isptec.co.ao',
            'password' => 'Incorrecta123!',
        ]);
        $unknownEmailResponse->assertUnauthorized();
        $this->assertSame($response->json(), $unknownEmailResponse->json());

        $this->assertSame(1, $user->fresh()->failed_login_attempts);
        $this->assertFalse($user->fresh()->login_blocked);
    }

    public function test_account_is_blocked_after_three_consecutive_incorrect_passwords(): void
    {
        $user = $this->createUser();

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postJson('/api/v1/auth/login', [
                ...$this->loginData(),
                'password' => 'Incorrecta123!',
            ])->assertUnauthorized();
        }

        $this->assertSame(3, $user->fresh()->failed_login_attempts);
        $this->assertTrue($user->fresh()->login_blocked);

        $this->postJson('/api/v1/auth/login', $this->loginData())
            ->assertUnauthorized()
            ->assertJsonPath('errors.code', 'INVALID_CREDENTIALS');

        $this->assertSame(3, $user->fresh()->failed_login_attempts);
        $this->assertSame(0, UserSession::query()->count());
    }

    public function test_login_reuses_the_active_session_for_the_same_device(): void
    {
        $this->createUser();

        $this->postJson('/api/v1/auth/login', $this->loginData())->assertOk();
        $firstSessionId = UserSession::query()->value('id');
        $this->postJson('/api/v1/auth/login', $this->loginData())->assertOk();

        $this->assertSame(1, UserSession::query()->count());
        $this->assertSame(2, RefreshToken::query()->count());
        $this->assertSame(2, UserSession::query()->sole()->personalAccessTokens()->count());
        $this->assertSame($firstSessionId, UserSession::query()->sole()->id);
    }

    public function test_login_creates_a_second_session_for_a_second_device(): void
    {
        $this->createUser();

        $this->postJson('/api/v1/auth/login', $this->loginData())->assertOk();
        $this->postJson('/api/v1/auth/login', $this->loginData('android-installation-2'))
            ->assertOk();

        $this->assertSame(2, UserSession::query()
            ->where('status', UserSession::STATUS_ACTIVE)
            ->count());
        $this->assertSame(2, RefreshToken::query()->count());
    }

    public function test_login_rejects_a_third_active_device_without_creating_session_or_tokens(): void
    {
        $user = $this->createUser();

        $this->postJson('/api/v1/auth/login', $this->loginData())->assertOk();
        $this->postJson('/api/v1/auth/login', $this->loginData('android-installation-2'))
            ->assertOk();

        $this->postJson('/api/v1/auth/login', $this->loginData('android-installation-3'))
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data', null)
            ->assertJsonPath('errors.code', 'SESSION_LIMIT_REACHED');

        $this->assertSame(2, UserSession::query()->count());
        $this->assertSame(2, RefreshToken::query()->count());
        $this->assertSame(2, $user->tokens()->count());
        $this->assertSame(0, $user->fresh()->failed_login_attempts);
    }

    public function test_token_creation_failure_rolls_back_the_session_and_both_token_records(): void
    {
        $user = $this->createUser();

        Event::listen(
            'eloquent.creating: '.RefreshToken::class,
            static function (): never {
                throw new RuntimeException('Simulated token persistence failure.');
            }
        );

        $this->postJson('/api/v1/auth/login', $this->loginData())
            ->assertStatus(500)
            ->assertJsonPath('errors.code', 'INTERNAL_SERVER_ERROR');

        $this->assertSame(0, UserSession::query()->count());
        $this->assertSame(0, RefreshToken::query()->count());
        $this->assertSame(0, $user->tokens()->count());
    }

    private function createUser(): User
    {
        return app(RegisterUserService::class)->register([
            'full_name' => 'Utilizador de Login',
            'email' => 'login@isptec.co.ao',
            'department_id' => $this->departmentId,
            'password' => 'Password123!',
        ]);
    }

    private function loginData(string $deviceId = 'android-installation-1'): array
    {
        return [
            'email' => 'login@isptec.co.ao',
            'password' => 'Password123!',
            'device_id' => $deviceId,
        ];
    }
}
