<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'package_name' => 'com.whatsapp',
            'app_name' => 'WhatsApp',
            'title' => 'Alice',
            'text' => 'Hello',
            'post_time' => 1781500000123,
        ], $overrides);
    }

    public function test_store_with_title_and_text(): void
    {
        $response = $this->postJson('/api/notifications', $this->payload());

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.title', 'Alice')
            ->assertJsonPath('data.text', 'Hello');

        $n = Notification::first();
        $this->assertSame($this->user->id, $n->user_id);
        $this->assertSame('2026-06-15 05:06:40', $n->post_time->format('Y-m-d H:i:s'));
    }

    public function test_store_without_title_and_text(): void
    {
        $payload = $this->payload();
        unset($payload['title'], $payload['text']);

        $this->postJson('/api/notifications', $payload)
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.title', null)
            ->assertJsonPath('data.text', null);

        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_store_duplicate_is_idempotent(): void
    {
        $this->postJson('/api/notifications', $this->payload())->assertStatus(201);
        $this->postJson('/api/notifications', $this->payload())
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        // Same for null-title notifications
        $this->postJson('/api/notifications', $this->payload(['title' => null]))->assertStatus(201);
        $this->postJson('/api/notifications', $this->payload(['title' => null]))->assertStatus(200);

        $this->assertDatabaseCount('notifications', 2);
    }

    public function test_store_validation(): void
    {
        $this->postJson('/api/notifications', $this->payload(['post_time' => -5]))
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['message', 'errors' => ['post_time']]);

        $this->postJson('/api/notifications', $this->payload(['package_name' => str_repeat('a', 256)]))
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['package_name']]);

        $this->postJson('/api/notifications', ['app_name' => 'X', 'post_time' => 1])
            ->assertStatus(422)
            ->assertJsonPath('message', 'The package name field is required.');
    }

    public function test_batch(): void
    {
        $items = [
            $this->payload(['post_time' => 1781500000000]),
            $this->payload(['post_time' => 1781500060000, 'title' => null, 'text' => null]),
            ['package_name' => 'com.gmail', 'app_name' => 'Gmail', 'post_time' => 1781500120000],
        ];

        $this->postJson('/api/notifications/batch', ['notifications' => $items])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('saved', 3);

        // Retry of the same batch creates nothing new
        $this->postJson('/api/notifications/batch', ['notifications' => $items])
            ->assertOk()
            ->assertJsonPath('saved', 0)
            ->assertJsonPath('duplicates', 3);

        $this->assertDatabaseCount('notifications', 3);
    }

    public function test_batch_validation(): void
    {
        $this->postJson('/api/notifications/batch', ['notifications' => []])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $tooMany = array_fill(0, 101, $this->payload());
        $this->postJson('/api/notifications/batch', ['notifications' => $tooMany])
            ->assertStatus(422);

        $this->postJson('/api/notifications/batch', ['notifications' => [['app_name' => 'X', 'post_time' => 1]]])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['notifications.0.package_name']]);

        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_index_paginates_filters_and_scopes_to_user(): void
    {
        $other = User::factory()->create();
        $other->appNotifications()->create([
            'package_name' => 'com.whatsapp', 'app_name' => 'WhatsApp', 'post_time' => now(),
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/notifications', $this->payload(['post_time' => 1781500000000 + $i * 60000]))->assertStatus(201);
        }
        $this->postJson('/api/notifications', $this->payload(['package_name' => 'com.gmail', 'app_name' => 'Gmail']))->assertStatus(201);

        $this->getJson('/api/notifications?per_page=2')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('current_page', 1)
            ->assertJsonPath('last_page', 3)
            ->assertJsonPath('total', 6)
            ->assertJsonPath('data.0.post_time', '2026-06-15T05:10:40.000000Z');

        $this->getJson('/api/notifications?package_name=com.gmail')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.package_name', 'com.gmail');

        $this->getJson('/api/notifications?per_page=101')->assertStatus(422);
    }
}
