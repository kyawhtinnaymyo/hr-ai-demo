<?php

namespace Tests\Feature;

use App\Ai\Agents\LeaveAssistant;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The agent is faked: no Groq key and no network needed. */
class ChatEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
    }

    /** Pretend this demo user is logged in (same pattern as PolicyPortalTest). */
    private function actingAsDemo(string $email): static
    {
        $user = User::where('email', $email)->firstOrFail();

        return $this->withSession(['demo_user_id' => $user->id]);
    }

    public function test_chat_endpoint_returns_the_agents_answer(): void
    {
        LeaveAssistant::fake(['You have 6 annual leave days left.']);

        $this->actingAsDemo('mgmg@demo.test')
            ->postJson('/chat', ['message' => 'How many annual leave days do I have left?'])
            ->assertOk()
            ->assertJsonPath('answer', 'You have 6 annual leave days left.')
            ->assertJsonPath('tools', []);

        LeaveAssistant::assertPrompted('How many annual leave days do I have left?');
    }

    public function test_chat_endpoint_hides_internal_errors_from_the_browser(): void
    {
        LeaveAssistant::fake()->preventStrayPrompts();

        $this->actingAsDemo('mgmg@demo.test')
            ->postJson('/chat', ['message' => 'How many annual leave days do I have left?'])
            ->assertServerError()
            ->assertJsonPath('error', 'The assistant is currently unavailable. Please try again shortly.');
    }

    public function test_chat_endpoint_requires_a_demo_user(): void
    {
        $this->postJson('/chat', ['message' => 'Hello'])
            ->assertForbidden();
    }
}
