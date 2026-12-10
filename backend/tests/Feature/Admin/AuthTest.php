<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_returns_a_bearer_token_that_authenticates(): void
    {
        $user = User::factory()->admin()->create(['email' => 'admin@example.com']);

        $response = $this->postJson('/api/v1/admin/auth/login', ['email' => 'admin@example.com', 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.role', 'ADMIN');
        $this->assertNotNull($response->json('expires_at'), 'tokens expire (sanctum.expiration)');

        $this->withToken($response->json('token'))
            ->getJson('/api/v1/admin/auth/me')
            ->assertOk()
            ->assertJsonPath('data.email', $user->email);
    }

    public function test_wrong_password_and_deactivated_users_get_the_same_error(): void
    {
        User::factory()->create(['email' => 'a@example.com']);
        User::factory()->inactive()->create(['email' => 'b@example.com']);

        $this->postJson('/api/v1/admin/auth/login', ['email' => 'a@example.com', 'password' => 'nope'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson('/api/v1/admin/auth/login', ['email' => 'b@example.com', 'password' => 'password'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_deactivating_a_user_cuts_off_existing_tokens(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('panel')->plainTextToken;
        $user->update(['is_active' => false]);

        $this->withToken($token)->getJson('/api/v1/admin/auth/me')->assertForbidden();
    }

    public function test_api_returns_json_401_even_without_an_accept_header(): void
    {
        $this->get('/api/v1/admin/devices')
            ->assertUnauthorized()
            ->assertJson(['message' => 'Unauthenticated.']);
    }

    public function test_logout_revokes_the_token(): void
    {
        $token = User::factory()->create()->createToken('panel')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/admin/auth/logout')->assertNoContent();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/admin/auth/me')->assertUnauthorized();
    }

    public function test_tokens_expire(): void
    {
        $token = User::factory()->create()->createToken('panel')->plainTextToken;

        $this->travel(721)->minutes();

        $this->withToken($token)->getJson('/api/v1/admin/auth/me')->assertUnauthorized();
    }

    public function test_login_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/admin/auth/login', ['email' => 'x@example.com', 'password' => 'nope'])->assertUnprocessable();
        }

        $this->postJson('/api/v1/admin/auth/login', ['email' => 'x@example.com', 'password' => 'nope'])->assertTooManyRequests();
    }
}
