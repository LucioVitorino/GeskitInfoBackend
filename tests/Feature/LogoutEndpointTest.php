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
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class LogoutEndpointTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $otherUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([DepartmentSeeder::class, UserRoleSeeder::class]);
        $departmentId = (int) Department::query()->where('name', 'DTI - Serviços Técnicos')->value('id');
        $register = app(RegisterUserService::class);
        $this->user = $register->register([
            'full_name' => 'Utilizador Logout',
            'email' => 'logout@isptec.co.ao',
            'department_id' => $departmentId,
            'password' => 'Password123!',
        ]);
        $this->otherUser = $register->register([
            'full_name' => 'Outro Utilizador Logout',
            'email' => 'outro-logout@isptec.co.ao',
            'department_id' => $departmentId,
            'password' => 'Password123!',
        ]);
    }

    public function test_authenticated_logout_revokes_only_current_session_tokens(): void
    {
        [$session, $currentAccessTokens] = $this->createSessionCredentials($this->user, 'current-device', 2);
        $revokedAtBefore = $session->revoked_at;
        $refreshRecords = $this->createRefreshTokenHistory($session);
        [$otherSession, $otherSessionTokens] = $this->createSessionCredentials($this->user, 'other-device', 1);
        $otherRefreshRecords = $this->createRefreshTokenHistory($otherSession);
        [$otherUserSession, $otherUserTokens] = $this->createSessionCredentials($this->otherUser, 'other-user-device', 1);

        $this->withToken($currentAccessTokens[0])->postJson('/api/v1/auth/logout')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'A sessão actual foi terminada com sucesso.');

        $this->assertSame(UserSession::STATUS_REVOKED, $session->fresh()->status);
        $this->assertNotNull($session->fresh()->revoked_at);
        $this->assertLessThanOrEqual(now()->timestamp, $session->fresh()->revoked_at->timestamp);
        $this->assertGreaterThanOrEqual($revokedAtBefore?->timestamp ?? 0, $session->fresh()->revoked_at->timestamp);
        $this->assertSame(0, $session->fresh()->personalAccessTokens()->count());

        foreach ($refreshRecords as $refreshRecord) {
            $this->assertNotNull($refreshRecord->fresh()->revoked_at);
        }
        $this->assertSame(2, $session->fresh()->refreshTokens()->count());

        $this->assertSame(UserSession::STATUS_ACTIVE, $otherSession->fresh()->status);
        $this->assertSame(1, $otherSession->fresh()->personalAccessTokens()->count());
        $this->assertSame(2, $otherSession->fresh()->refreshTokens()->whereNull('revoked_at')->count());
        foreach ($otherRefreshRecords as $refreshRecord) {
            $this->assertNull($refreshRecord->fresh()->revoked_at);
        }
        Auth::forgetGuards();
        $this->withToken($otherSessionTokens[0])->getJson('/api/v1/auth/me')->assertOk();

        $this->assertSame(UserSession::STATUS_ACTIVE, $otherUserSession->fresh()->status);
        $this->assertSame(1, $otherUserSession->fresh()->personalAccessTokens()->count());
        Auth::forgetGuards();
        $this->withToken($otherUserTokens[0])->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_unauthenticated_logout_uses_existing_401_envelope(): void
    {
        $this->postJson('/api/v1/auth/logout')->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('errors.code', 'UNAUTHENTICATED');
    }

    public function test_repeating_logout_is_rejected_after_credentials_are_revoked_without_affecting_other_sessions(): void
    {
        [$session, $tokens] = $this->createSessionCredentials($this->user, 'repeat-current', 1);
        [$otherSession, $otherTokens] = $this->createSessionCredentials($this->user, 'repeat-other', 1);

        $this->withToken($tokens[0])->postJson('/api/v1/auth/logout')->assertOk();
        Auth::forgetGuards();
        $this->withToken($tokens[0])->postJson('/api/v1/auth/logout')->assertUnauthorized()
            ->assertJsonPath('errors.code', 'UNAUTHENTICATED');

        $this->assertSame(UserSession::STATUS_REVOKED, $session->fresh()->status);
        $this->assertSame(UserSession::STATUS_ACTIVE, $otherSession->fresh()->status);
        Auth::forgetGuards();
        $this->withToken($otherTokens[0])->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_session_and_refresh_token_history_are_preserved(): void
    {
        [$session, $tokens] = $this->createSessionCredentials($this->user, 'history-device', 1);
        $refreshRecords = $this->createRefreshTokenHistory($session);

        $this->withToken($tokens[0])->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertDatabaseHas('user_sessions', [
            'id' => $session->id,
            'status' => UserSession::STATUS_REVOKED,
        ]);
        $this->assertDatabaseHas('refresh_tokens', ['id' => $refreshRecords[0]->id]);
        $this->assertDatabaseHas('refresh_tokens', ['id' => $refreshRecords[1]->id]);
        $this->assertSame(2, RefreshToken::query()->where('session_id', $session->id)->count());
    }

    private function createSessionCredentials(
        User $user,
        string $device,
        int $accessTokenCount,
        ?UserSession $session = null
    ): array {
        $session ??= $this->createSession($user, $device);
        $plainTokens = [];

        for ($index = 0; $index < $accessTokenCount; $index++) {
            $user->setAccessTokenSessionId($session->id);
            try {
                $plainTokens[] = $user->createToken(
                    'logout-test-'.$index,
                    ['*'],
                    now()->addMinutes(15)
                )->plainTextToken;
            } finally {
                $user->setAccessTokenSessionId(null);
            }
        }

        return [$session, $plainTokens];
    }

    private function createSession(User $user, string $device): UserSession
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

    private function createRefreshTokenHistory(UserSession $session): array
    {
        $successor = RefreshToken::query()->create([
            'session_id' => $session->id,
            'token_hash' => hash('sha256', bin2hex(random_bytes(64))),
            'expires_at' => now()->addDays(30),
        ]);
        $original = RefreshToken::query()->create([
            'session_id' => $session->id,
            'token_hash' => hash('sha256', bin2hex(random_bytes(64))),
            'expires_at' => now()->addDays(30),
            'consumed_at' => now(),
            'replaced_by_id' => $successor->id,
        ]);

        return [$original, $successor];
    }
}
