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
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SessionActivityMiddlewareTest extends TestCase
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
            'full_name' => 'Utilizador Middleware',
            'email' => 'middleware@isptec.co.ao',
            'department_id' => $departmentId,
            'password' => 'Password123!',
        ]);
        $this->otherUser = $register->register([
            'full_name' => 'Outro Utilizador Middleware',
            'email' => 'outro-middleware@isptec.co.ao',
            'department_id' => $departmentId,
            'password' => 'Password123!',
        ]);
    }

    public function test_active_session_allows_request_and_slides_both_inactivity_timestamps(): void
    {
        [$session, $token] = $this->createCredentials($this->user, 'active-device');
        $session->update([
            'last_activity_at' => now()->subMinutes(2),
            'expires_at' => now()->addMinutes(18),
        ]);
        $expectedNow = now()->addMinute()->startOfSecond();
        $this->travelTo($expectedNow);

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();

        $this->assertEquals($expectedNow, $session->fresh()->last_activity_at);
        $this->assertEquals($expectedNow->copy()->addMinutes(20), $session->fresh()->expires_at);
        $this->travelBack();
    }

    public function test_expired_session_is_marked_expired_and_its_credentials_are_revoked(): void
    {
        [$session, $token] = $this->createCredentials($this->user, 'expired-device', 2);
        $session->update(['expires_at' => now()->subSecond()]);
        $refreshTokens = $this->createRefreshTokens($session);

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized()
            ->assertJsonPath('errors.code', 'UNAUTHENTICATED');

        $this->assertSame(UserSession::STATUS_EXPIRED, $session->fresh()->status);
        $this->assertSame(0, $session->fresh()->personalAccessTokens()->count());
        $this->assertSame(2, $session->fresh()->refreshTokens()->count());
        foreach ($refreshTokens as $refreshToken) {
            $this->assertNotNull($refreshToken->fresh()->revoked_at);
        }
    }

    public function test_revoked_session_and_inactive_user_are_rejected(): void
    {
        [$revokedSession, $revokedToken] = $this->createCredentials($this->user, 'revoked-device');
        $revokedSession->update([
            'status' => UserSession::STATUS_REVOKED,
            'revoked_at' => now(),
        ]);
        $this->withToken($revokedToken)->getJson('/api/v1/auth/me')->assertUnauthorized();

        [$inactiveSession, $inactiveToken] = $this->createCredentials($this->otherUser, 'inactive-device');
        $this->otherUser->forceFill(['status' => 'INACTIVO'])->save();
        $this->withToken($inactiveToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->assertSame(UserSession::STATUS_ACTIVE, $inactiveSession->fresh()->status);
    }

    public function test_missing_or_foreign_session_association_is_rejected(): void
    {
        Sanctum::actingAs($this->user);
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();

        $foreignSession = $this->createSession($this->otherUser, 'foreign-device');
        [, $foreignToken] = $this->createCredentials(
            $this->user,
            'foreign-token-device',
            1,
            $foreignSession
        );
        $this->app['auth']->forgetGuards();
        $this->withToken($foreignToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->assertSame(UserSession::STATUS_ACTIVE, $foreignSession->fresh()->status);
    }

    public function test_activity_on_one_device_does_not_modify_another_session(): void
    {
        [$session, $token] = $this->createCredentials($this->user, 'activity-device');
        [$otherSession] = $this->createCredentials($this->user, 'untouched-device');
        $otherLastActivity = $otherSession->last_activity_at->copy();
        $otherExpiry = $otherSession->expires_at->copy();
        $this->travel(1)->seconds();

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();

        $this->assertGreaterThan(
            $session->last_activity_at->timestamp,
            $session->fresh()->last_activity_at->timestamp
        );
        $this->assertEquals($otherLastActivity, $otherSession->fresh()->last_activity_at);
        $this->assertEquals($otherExpiry, $otherSession->fresh()->expires_at);
    }

    public function test_public_route_remains_available_without_authentication(): void
    {
        $this->getJson('/api/v1/test')->assertOk()
            ->assertJsonPath('success', true);
    }

    private function createCredentials(
        User $user,
        string $device,
        int $accessTokenCount = 1,
        ?UserSession $session = null
    ): array {
        $session ??= $this->createSession($user, $device);
        $tokens = [];

        for ($index = 0; $index < $accessTokenCount; $index++) {
            $user->setAccessTokenSessionId($session->id);
            try {
                $tokens[] = $user->createToken(
                    'middleware-test-'.$index,
                    ['*'],
                    now()->addHours(2)
                )->plainTextToken;
            } finally {
                $user->setAccessTokenSessionId(null);
            }
        }

        return [$session, ...$tokens];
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

    private function createRefreshTokens(UserSession $session): array
    {
        return [
            RefreshToken::query()->create([
                'session_id' => $session->id,
                'token_hash' => hash('sha256', bin2hex(random_bytes(64))),
                'expires_at' => now()->addDays(30),
            ]),
            RefreshToken::query()->create([
                'session_id' => $session->id,
                'token_hash' => hash('sha256', bin2hex(random_bytes(64))),
                'expires_at' => now()->addDays(30),
            ]),
        ];
    }
}
