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
use Tests\TestCase;

class RefreshEndpointTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([DepartmentSeeder::class, UserRoleSeeder::class]);
        $departmentId = (int) Department::query()->where('name', 'DTI - Serviços Técnicos')->value('id');
        $this->user = app(RegisterUserService::class)->register([
            'full_name' => 'Utilizador Refresh',
            'email' => 'refresh@isptec.co.ao',
            'department_id' => $departmentId,
            'password' => 'Password123!',
        ]);
    }

    public function test_valid_refresh_rotates_refresh_and_access_tokens_on_same_session(): void
    {
        [$oldToken, $session] = $this->login();
        $lastActivity = $session->last_activity_at->copy();
        $sessionExpiry = $session->expires_at->copy();

        $response = $this->refresh($oldToken)->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.session.id', $session->id);

        $old = RefreshToken::query()->where('token_hash', hash('sha256', $oldToken))->sole();
        $newPlain = $response->json('data.refresh_token');
        $new = RefreshToken::query()->where('token_hash', hash('sha256', $newPlain))->sole();
        $this->assertNotSame($oldToken, $newPlain);
        $this->assertNotSame($newPlain, $new->token_hash);
        $this->assertNotNull($old->consumed_at);
        $this->assertSame($new->id, $old->replaced_by_id);
        $this->assertSame($session->id, $new->session_id);
        [$accessId] = explode('|', $response->json('data.access_token'), 2);
        $this->assertDatabaseHas('personal_access_tokens', [
            'id' => $accessId,
            'tokenable_id' => $this->user->id,
            'user_session_id' => $session->id,
        ]);
        $this->assertEquals($lastActivity, $session->fresh()->last_activity_at);
        $this->assertEquals($sessionExpiry, $session->fresh()->expires_at);
    }

    public function test_nonexistent_expired_and_revoked_tokens_are_rejected_generically(): void
    {
        $this->refresh(str_repeat('a', 128))->assertUnauthorized();

        [$expired] = $this->login('expired-device');
        RefreshToken::query()->where('token_hash', hash('sha256', $expired))->update(['expires_at' => now()->subSecond()]);
        $this->refresh($expired)->assertUnauthorized()->assertJsonPath('errors.code', 'INVALID_REFRESH_TOKEN');

        [$revoked] = $this->login('revoked-device');
        RefreshToken::query()->where('token_hash', hash('sha256', $revoked))->update(['revoked_at' => now()]);
        $this->refresh($revoked)->assertUnauthorized()->assertJsonPath('errors.code', 'INVALID_REFRESH_TOKEN');
    }

    public function test_consumed_token_reuse_revokes_only_its_session_and_all_its_tokens(): void
    {
        [$old, $sessionA] = $this->login('device-a');
        [$otherToken, $sessionB] = $this->login('device-b');
        $this->refresh($old)->assertOk();
        $this->refresh($old)->assertUnauthorized();

        $this->assertSame(UserSession::STATUS_REVOKED, $sessionA->fresh()->status);
        $this->assertNotNull($sessionA->fresh()->revoked_at);
        $this->assertSame(0, $sessionA->fresh()->personalAccessTokens()->count());
        $this->assertSame(0, $sessionA->fresh()->refreshTokens()->whereNull('revoked_at')->count());
        $this->assertSame(UserSession::STATUS_ACTIVE, $sessionB->fresh()->status);
        $this->assertSame(1, $sessionB->fresh()->personalAccessTokens()->count());
        $this->assertSame(1, $sessionB->fresh()->refreshTokens()->whereNull('revoked_at')->count());
        $this->assertNotNull($otherToken);
    }

    public function test_expired_or_revoked_session_is_rejected(): void
    {
        [$expiredToken, $expiredSession] = $this->login('expired-session');
        $expiredSession->update(['expires_at' => now()->subSecond()]);
        $this->refresh($expiredToken)->assertUnauthorized();

        [$revokedToken, $revokedSession] = $this->login('revoked-session');
        $revokedSession->update(['status' => UserSession::STATUS_REVOKED, 'revoked_at' => now()]);
        $this->refresh($revokedToken)->assertUnauthorized();
    }

    public function test_inactive_account_cannot_refresh(): void
    {
        [$token] = $this->login();
        $this->user->forceFill(['status' => 'INACTIVO'])->save();
        $this->refresh($token)->assertUnauthorized();
    }

    public function test_inactivity_expiry_rejects_refresh_without_extending_session(): void
    {
        [$token, $session] = $this->login();
        $session->update([
            'last_activity_at' => now()->subMinutes(20),
            'expires_at' => now()->addMinutes(10),
        ]);
        $expiry = $session->fresh()->expires_at->copy();

        $this->refresh($token)->assertUnauthorized();

        $this->assertEquals($expiry, $session->fresh()->expires_at);
        $this->assertSame(UserSession::STATUS_EXPIRED, $session->fresh()->status);
    }

    private function login(string $device = 'refresh-device'): array
    {
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => $this->user->email,
            'password' => 'Password123!',
            'device_id' => $device,
        ])->assertOk();

        return [$response->json('data.refresh_token'), UserSession::query()->where('device_id', $device)->sole()];
    }

    private function refresh(string $token): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $token]);
    }
}
