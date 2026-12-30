<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use App\Models\UserSession;
use App\Services\Auth\RegisterUserService;
use Database\Seeders\DepartmentSeeder;
use Database\Seeders\UserRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MeEndpointTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([DepartmentSeeder::class, UserRoleSeeder::class]);
        $departmentId = (int) Department::query()->where('name', 'DTI - Serviços Técnicos')->value('id');
        $this->user = app(RegisterUserService::class)->register([
            'full_name' => 'Utilizador Me',
            'email' => 'me@isptec.co.ao',
            'department_id' => $departmentId,
            'password' => 'Password123!',
        ]);
    }

    public function test_authenticated_user_with_valid_session_gets_controlled_user_and_session_data(): void
    {
        [$session, $accessToken] = $this->issueToken();

        $this->withToken($accessToken)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.id', $this->user->id)
            ->assertJsonPath('data.user.full_name', $this->user->full_name)
            ->assertJsonPath('data.user.email', $this->user->email)
            ->assertJsonPath('data.user.department_id', $this->user->department_id)
            ->assertJsonPath('data.user.role', 'SOLICITANTE')
            ->assertJsonPath('data.session.id', $session->id)
            ->assertJsonPath('data.session.device_id', $session->device_id)
            ->assertJsonPath('data.session.status', UserSession::STATUS_ACTIVE);
    }

    public function test_unauthenticated_request_returns_api_response_401(): void
    {
        $this->getJson('/api/v1/auth/me')->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('errors.code', 'UNAUTHENTICATED');
    }

    public function test_access_token_without_session_association_is_rejected(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/v1/auth/me')->assertUnauthorized()
            ->assertJsonPath('errors.code', 'UNAUTHENTICATED');
    }

    public function test_nonexistent_session_is_rejected(): void
    {
        Auth::guard('sanctum')->setUser($this->user->withAccessToken((object) [
            'user_session_id' => 999999,
        ]));

        $this->getJson('/api/v1/auth/me')->assertUnauthorized()
            ->assertJsonPath('errors.code', 'UNAUTHENTICATED');
    }

    public function test_session_belonging_to_another_user_is_rejected(): void
    {
        $otherUser = $this->createAnotherUser();
        $otherSession = $this->createSession($otherUser, 'other-device');
        [, $token] = $this->issueToken($this->user, $otherSession);

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized()
            ->assertJsonPath('errors.code', 'UNAUTHENTICATED');
    }

    public function test_revoked_session_is_rejected(): void
    {
        [$session, $token] = $this->issueToken();
        $session->update(['status' => UserSession::STATUS_REVOKED, 'revoked_at' => now()]);

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized()
            ->assertJsonPath('errors.code', 'UNAUTHENTICATED');
    }

    public function test_session_past_inactivity_expiry_is_rejected(): void
    {
        [$session, $token] = $this->issueToken();
        $session->update(['expires_at' => now()->subSecond()]);

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized()
            ->assertJsonPath('errors.code', 'UNAUTHENTICATED');
    }

    public function test_inactive_user_is_rejected(): void
    {
        [, $token] = $this->issueToken();
        $this->user->forceFill(['status' => 'INACTIVO'])->save();

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized()
            ->assertJsonPath('errors.code', 'UNAUTHENTICATED');
    }

    public function test_authenticated_read_refreshes_session_activity_and_expiration(): void
    {
        [$session, $token] = $this->issueToken();
        $session->update([
            'last_activity_at' => now()->subMinutes(2),
            'expires_at' => now()->addMinutes(18),
        ]);
        $this->travel(1)->minutes();

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();

        $this->assertEquals(now()->startOfSecond(), $session->fresh()->last_activity_at);
        $this->assertEquals(now()->addMinutes(20)->startOfSecond(), $session->fresh()->expires_at);
        $this->travelBack();
    }

    public function test_response_does_not_expose_password_hashes_or_tokens(): void
    {
        [, $token] = $this->issueToken();

        $response = $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();
        $json = $response->getContent();

        $this->assertStringNotContainsString('password_hash', $json);
        $this->assertStringNotContainsString($this->user->password_hash, $json);
        $this->assertStringNotContainsString('token_hash', $json);
        $this->assertStringNotContainsString('access_token', $json);
        $this->assertStringNotContainsString('refresh_token', $json);
        $this->assertStringNotContainsString($token, $json);
    }

    private function issueToken(?User $user = null, ?UserSession $session = null): array
    {
        $user ??= $this->user;
        $session ??= $this->createSession($user);
        $user->setAccessTokenSessionId($session->id);
        try {
            $token = $user->createToken('geskitinfo-mobile', ['*'], now()->addMinutes(15));
        } finally {
            $user->setAccessTokenSessionId(null);
        }

        return [$session, $token->plainTextToken];
    }

    private function createSession(User $user, string $device = 'me-device'): UserSession
    {
        $now = now();
        return UserSession::query()->create([
            'user_id' => $user->id,
            'device_id' => $device,
            'last_activity_at' => $now,
            'expires_at' => $now->copy()->addMinutes(20),
            'status' => UserSession::STATUS_ACTIVE,
        ]);
    }

    private function createAnotherUser(): User
    {
        return app(RegisterUserService::class)->register([
            'full_name' => 'Outro Utilizador',
            'email' => 'outro-me@isptec.co.ao',
            'department_id' => $this->user->department_id,
            'password' => 'Password123!',
        ]);
    }
}

