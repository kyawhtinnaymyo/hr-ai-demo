<?php

namespace Tests\Feature;

use App\Ai\Agents\LeaveAssistant;
use App\Models\User;
use App\Services\LeaveActions;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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

    public function test_short_yes_confirms_a_staged_approval_without_calling_the_model(): void
    {
        $approver = User::where('email', 'ko@demo.test')->firstOrFail();
        $requestId = DB::table('leave_requests as r')
            ->join('leave_types as t', 't.id', '=', 'r.leave_type_id')
            ->where('r.user_id', User::where('email', 'mama@demo.test')->value('id'))
            ->where('t.name', 'Casual Leave')
            ->value('r.id');

        $actions = new LeaveActions;
        $actions->stageDecision($approver, 'approve', 'Ma Ma', 'Casual Leave', null);
        $draft = session('leave_action_draft');

        // No agent fake is set: reaching the model would fail this test.
        $this->withSession(['demo_user_id' => $approver->id, 'leave_action_draft' => $draft])
            ->postJson('/chat', ['message' => 'yes'])
            ->assertOk()
            ->assertJsonPath('tools.0.tool', 'confirm_leave_action');

        $this->assertSame('approved', DB::table('leave_requests')->where('id', $requestId)->value('status'));
    }

    public function test_typoed_confirmation_also_confirms_a_staged_application(): void
    {
        $user = User::where('email', 'mgmg@demo.test')->firstOrFail();
        $from = Carbon::today('Asia/Yangon')->addDays(20)->toDateString();
        $to = Carbon::today('Asia/Yangon')->addDays(21)->toDateString();

        $actions = new LeaveActions;
        $actions->stageApplication($user, 'Annual Leave', $from, $to, null);
        $draft = session('leave_action_draft');

        $this->withSession(['demo_user_id' => $user->id, 'leave_action_draft' => $draft])
            ->postJson('/chat', ['message' => 'yes to comfirm'])
            ->assertOk();

        $this->assertDatabaseHas('leave_requests', [
            'user_id' => $user->id,
            'from_date' => $from,
            'to_date' => $to,
            'status' => 'pending',
        ]);
    }

    public function test_short_cancel_clears_the_staged_action_without_writing(): void
    {
        $approver = User::where('email', 'ko@demo.test')->firstOrFail();
        $requestId = DB::table('leave_requests as r')
            ->join('leave_types as t', 't.id', '=', 'r.leave_type_id')
            ->where('r.user_id', User::where('email', 'mama@demo.test')->value('id'))
            ->where('t.name', 'Casual Leave')
            ->value('r.id');

        $actions = new LeaveActions;
        $actions->stageDecision($approver, 'approve', 'Ma Ma', 'Casual Leave', null);
        $draft = session('leave_action_draft');

        $this->withSession(['demo_user_id' => $approver->id, 'leave_action_draft' => $draft])
            ->postJson('/chat', ['message' => 'cancel'])
            ->assertOk()
            ->assertJsonPath('answer', 'Cancelled — nothing was submitted.');

        $this->assertSame('pending', DB::table('leave_requests')->where('id', $requestId)->value('status'));
    }

    public function test_yes_without_a_staged_action_falls_through_to_the_agent(): void
    {
        LeaveAssistant::fake(['Hello! How can I help?']);

        $this->actingAsDemo('mgmg@demo.test')
            ->postJson('/chat', ['message' => 'yes'])
            ->assertOk()
            ->assertJsonPath('answer', 'Hello! How can I help?');

        LeaveAssistant::assertPrompted('yes');
    }
}
