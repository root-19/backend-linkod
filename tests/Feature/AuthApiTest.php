<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email = 'jane@example.com', string $password = 'secret123'): User
    {
        return User::create([
            'name' => 'Jane',
            'email' => $email,
            'password' => Hash::make($password),
        ]);
    }

    public function test_register_normalizes_email_and_returns_token(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Jane',
            'email' => '  Jane@Example.COM ',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('user.email', 'jane@example.com')
            ->assertJsonStructure(['token']);

        $this->assertDatabaseHas('users', ['email' => 'jane@example.com']);
    }

    public function test_register_validation_message_is_first_error(): void
    {
        $this->makeUser();

        $response = $this->postJson('/api/register', [
            'name' => 'Jane',
            'email' => 'JANE@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'The email has already been taken.')
            ->assertJsonStructure(['errors' => ['email']]);
    }

    public function test_login_is_case_insensitive_and_rejects_bad_password(): void
    {
        $this->makeUser();

        $this->postJson('/api/login', ['email' => ' JANE@example.com', 'password' => 'secret123'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'email']]);

        $this->postJson('/api/login', ['email' => 'jane@example.com', 'password' => 'wrong'])
            ->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Invalid credentials');
    }

    public function test_login_is_throttled(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/login', ['email' => 'x@example.com', 'password' => 'nope'])->assertStatus(401);
        }

        $this->postJson('/api/login', ['email' => 'x@example.com', 'password' => 'nope'])
            ->assertStatus(429)
            ->assertJsonPath('success', false);
    }

    public function test_unauthenticated_request_without_accept_header_returns_401_json(): void
    {
        // Plain get()/post() send no "Accept: application/json".
        $this->get('/api/notifications')
            ->assertStatus(401)
            ->assertExactJson(['success' => false, 'message' => 'Unauthenticated.']);

        $this->post('/api/notifications', ['package_name' => 'x'])
            ->assertStatus(401)
            ->assertJsonPath('message', 'Unauthenticated.');
    }

    public function test_unknown_api_route_returns_404_json(): void
    {
        $this->get('/api/does-not-exist')
            ->assertStatus(404)
            ->assertJsonPath('success', false);
    }

    public function test_change_password(): void
    {
        $user = $this->makeUser();
        $otherToken = $user->createToken('other')->plainTextToken;
        $currentToken = $user->createToken('current')->plainTextToken;
        $headers = ['Authorization' => 'Bearer '.$currentToken];

        $this->putJson('/api/password', [
            'current_password' => 'wrong-one',
            'password' => 'newpass123',
            'password_confirmation' => 'newpass123',
        ], $headers)
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Current password is incorrect');

        $this->putJson('/api/password', [
            'current_password' => 'secret123',
            'password' => 'newpass123',
            'password_confirmation' => 'mismatch',
        ], $headers)
            ->assertStatus(422)
            ->assertJsonPath('message', 'The password field confirmation does not match.');

        $this->putJson('/api/password', [
            'current_password' => 'secret123',
            'password' => 'newpass123',
            'password_confirmation' => 'newpass123',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertTrue(Hash::check('newpass123', $user->fresh()->password));

        $remaining = $user->tokens()->pluck('name')->all();
        $this->assertSame(['current'], $remaining, 'Other tokens revoked, current token kept');
        $this->assertNotEmpty($otherToken);
    }

    public function test_delete_account(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser('other@example.com');
        $token = $user->createToken('t')->plainTextToken;
        $headers = ['Authorization' => 'Bearer '.$token];

        $user->appNotifications()->create([
            'package_name' => 'com.a', 'app_name' => 'A', 'post_time' => now(),
        ]);
        $other->appNotifications()->create([
            'package_name' => 'com.b', 'app_name' => 'B', 'post_time' => now(),
        ]);

        $this->deleteJson('/api/account', ['password' => 'wrong'], $headers)
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->deleteJson('/api/account', [], $headers)
            ->assertStatus(422)
            ->assertJsonPath('message', 'The password field is required.');

        $this->deleteJson('/api/account', ['password' => 'secret123'], $headers)
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertSame(0, Notification::where('user_id', $user->id)->count());
        $this->assertSame(1, Notification::where('user_id', $other->id)->count());
    }
}
