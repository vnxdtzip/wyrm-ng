<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cookie session for the web panel (Sanctum SPA mode).
 */
class SessionAuthTest extends TestCase
{
    use RefreshDatabase;

    private const PANEL = ['Referer' => 'http://localhost/admin/login', 'Accept' => 'application/json'];

    public function test_panel_login_creates_a_session_without_issuing_a_token(): void
    {
        $user = User::factory()->operator()->create(['email' => 'op@example.com']);

        $this->withHeaders(self::PANEL)
            ->postJson('/api/v1/admin/auth/session', ['email' => 'op@example.com', 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('user.email', 'op@example.com')
            ->assertJsonMissingPath('token');

        $this->assertAuthenticatedAs($user, 'web');
        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->withHeaders(self::PANEL)->getJson('/api/v1/admin/auth/me')->assertOk()->assertJsonPath('data.role', 'OPERATOR');
    }

    public function test_wrong_credentials_are_rejected(): void
    {
        User::factory()->create(['email' => 'op@example.com']);

        $this->withHeaders(self::PANEL)
            ->postJson('/api/v1/admin/auth/session', ['email' => 'op@example.com', 'password' => 'nope'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertGuest('web');
    }

    public function test_session_login_requires_a_first_party_request(): void
    {
        User::factory()->create(['email' => 'op@example.com']);

        // No Referer/Origin from a stateful domain: Sanctum starts no session.
        $this->postJson('/api/v1/admin/auth/session', ['email' => 'op@example.com', 'password' => 'password'])
            ->assertStatus(400);
    }

    public function test_logout_ends_the_session(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'web')
            ->withHeaders(self::PANEL)
            ->postJson('/api/v1/admin/auth/logout')
            ->assertNoContent();

        $this->assertGuest('web');
    }

    public function test_a_deactivated_user_loses_the_session_immediately(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user, 'web');
        $user->update(['is_active' => false]);

        $this->withHeaders(self::PANEL)->getJson('/api/v1/admin/devices')->assertForbidden();
    }
}
