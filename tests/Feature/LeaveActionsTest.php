<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\LeaveActions;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class LeaveActionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function day(int $offset): string
    {
        return Carbon::today('Asia/Yangon')->addDays($offset)->toDateString();
    }

    private function typeId(int $companyId, string $name): int
    {
        return (int) DB::table('leave_types')->where('company_id', $companyId)->where('name', $name)->value('id');
    }

    private function remaining(string $email, string $type): float
    {
        $remaining = DB::table('leave_balances as b')
            ->join('users as u', 'u.id', '=', 'b.user_id')
            ->join('leave_types as t', 't.id', '=', 'b.leave_type_id')
            ->where('u.email', $email)
            ->where('t.name', $type)
            ->value('b.remaining');

        return (float) $remaining;
    }

    private function insertPending(User $user, string $type, int $companyId, int $fromOffset, int $toOffset, float $days): int
    {
        return DB::table('leave_requests')->insertGetId([
            'user_id' => $user->id,
            'leave_type_id' => $this->typeId($companyId, $type),
            'from_date' => $this->day($fromOffset),
            'to_date' => $this->day($toOffset),
            'days' => $days,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // ------------------------------------------------------------------ apply

    public function test_employee_can_stage_and_confirm_an_application_it_becomes_pending(): void
    {
        $actions = new LeaveActions;
        $user = $this->user('mgmg@demo.test');

        $staged = $actions->stageApplication($user, 'Annual Leave', $this->day(20), $this->day(22), 'Ma Ma');

        $this->assertSame('awaiting_confirmation', $staged['status']);
        $this->assertSame(3, $staged['days']);

        $confirmed = $actions->confirmApplication($user);

        $this->assertSame('pending', $confirmed['status']);
        $this->assertSame(3, $confirmed['days']);
        $this->assertDatabaseHas('leave_requests', [
            'id' => $confirmed['id'],
            'user_id' => $user->id,
            'leave_type_id' => $this->typeId(1, 'Annual Leave'),
            'from_date' => $this->day(20),
            'to_date' => $this->day(22),
            'status' => 'pending',
            'relieving_name' => 'Ma Ma',
        ]);
        // Pending deducts nothing yet: the balance changes only on approval.
        $this->assertSame(6.0, $this->remaining('mgmg@demo.test', 'Annual Leave'));
    }

    public function test_confirming_without_a_staged_application_fails(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no create action is waiting for confirmation');

        (new LeaveActions)->confirmApplication($this->user('mgmg@demo.test'));
    }

    public function test_a_staged_application_cannot_be_confirmed_by_another_user(): void
    {
        $actions = new LeaveActions;
        $actions->stageApplication($this->user('mgmg@demo.test'), 'Annual Leave', $this->day(20), $this->day(20), null);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('belongs to a different user');

        $actions->confirmApplication($this->user('mama@demo.test'));
    }

    public function test_application_is_rejected_when_it_exceeds_the_remaining_balance(): void
    {
        // Mg Mg has used all 6 casual days in the demo data.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not enough Casual Leave left: 0 days remaining, requested 1');

        (new LeaveActions)->stageApplication($this->user('mgmg@demo.test'), 'Casual Leave', $this->day(20), $this->day(20), null);
    }

    public function test_application_is_rejected_when_it_overlaps_an_existing_request(): void
    {
        // Mg Mg already has an approved Annual Leave request from today for 3 days.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('overlaps your existing approved Annual Leave request');

        (new LeaveActions)->stageApplication($this->user('mgmg@demo.test'), 'Annual Leave', $this->day(0), $this->day(0), null);
    }

    public function test_application_rejects_a_past_start_date(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('from must be today or in the future');

        (new LeaveActions)->stageApplication($this->user('mgmg@demo.test'), 'Annual Leave', $this->day(-5), $this->day(-3), null);
    }

    public function test_cancelling_clears_the_staged_application(): void
    {
        $actions = new LeaveActions;
        $user = $this->user('mgmg@demo.test');
        $actions->stageApplication($user, 'Annual Leave', $this->day(20), $this->day(22), null);

        $cancelled = $actions->cancelStagedAction($user);

        $this->assertSame('cancelled', $cancelled['status']);
        $this->assertSame('create', $cancelled['action']);

        $this->expectException(InvalidArgumentException::class);
        $actions->confirmApplication($user);
    }

    // ------------------------------------------------------------------ decide

    public function test_supervisor_can_approve_a_team_request_and_the_balance_is_deducted(): void
    {
        $actions = new LeaveActions;
        $approver = $this->user('ko@demo.test');

        $staged = $actions->stageDecision($approver, 'approve', 'Ma Ma', 'Casual Leave', null);

        $this->assertSame('awaiting_confirmation', $staged['status']);
        $this->assertSame(5.0, $this->remaining('mama@demo.test', 'Casual Leave')); // not deducted yet

        $confirmed = $actions->confirmDecision($approver, 'approve');

        $this->assertSame('approved', $confirmed['status']);
        $this->assertDatabaseHas('leave_requests', ['id' => $confirmed['id'], 'status' => 'approved']);
        $this->assertSame(4.0, $this->remaining('mama@demo.test', 'Casual Leave'));
    }

    public function test_supervisor_cannot_approve_someone_outside_their_team(): void
    {
        $this->insertPending($this->user('susu@demo.test'), 'Annual Leave', 1, 20, 21, 2);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not in your approval scope');

        (new LeaveActions)->stageDecision($this->user('ko@demo.test'), 'approve', 'Su Su', 'Annual Leave', $this->day(20));
    }

    public function test_employee_cannot_approve_or_reject(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot approve or reject');

        (new LeaveActions)->stageDecision($this->user('mgmg@demo.test'), 'approve', 'Ma Ma', null, null);
    }

    public function test_approval_is_blocked_when_the_balance_no_longer_covers_it(): void
    {
        // Ma Ma has 1 annual day left; this pending request needs 3.
        $this->insertPending($this->user('mama@demo.test'), 'Annual Leave', 1, 30, 32, 3);

        $actions = new LeaveActions;
        $approver = $this->user('ko@demo.test');
        $actions->stageDecision($approver, 'approve', 'Ma Ma', 'Annual Leave', $this->day(30));

        try {
            $actions->confirmDecision($approver, 'approve');
            $this->fail('approved a request the balance cannot cover');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('insufficient balance', $e->getMessage());
        }

        $this->assertSame(1.0, $this->remaining('mama@demo.test', 'Annual Leave'));
    }

    public function test_hr_can_reject_a_company_request_without_changing_the_balance(): void
    {
        $actions = new LeaveActions;
        $hr = $this->user('hr@demo.test');

        $actions->stageDecision($hr, 'reject', 'Ma Ma', 'Annual Leave', $this->day(14));
        $confirmed = $actions->confirmDecision($hr, 'reject');

        $this->assertSame('rejected', $confirmed['status']);
        $this->assertDatabaseHas('leave_requests', ['id' => $confirmed['id'], 'status' => 'rejected']);
        $this->assertSame(1.0, $this->remaining('mama@demo.test', 'Annual Leave'));
    }

    public function test_other_company_hr_cannot_decide_on_company_one_requests(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("no employee matching 'Ma Ma'");

        (new LeaveActions)->stageDecision($this->user('otherhr@demo.test'), 'approve', 'Ma Ma', null, null);
    }

    public function test_confirm_staged_action_executes_a_staged_application(): void
    {
        $actions = new LeaveActions;
        $user = $this->user('mgmg@demo.test');
        $actions->stageApplication($user, 'Annual Leave', $this->day(20), $this->day(21), null);

        $confirmed = $actions->confirmStagedAction($user);

        $this->assertSame('pending', $confirmed['status']);
        $this->assertSame('create', $confirmed['action']);
        $this->assertDatabaseHas('leave_requests', ['id' => $confirmed['id'], 'status' => 'pending']);
    }

    public function test_confirm_staged_action_executes_a_staged_approval(): void
    {
        $actions = new LeaveActions;
        $approver = $this->user('ko@demo.test');
        $actions->stageDecision($approver, 'approve', 'Ma Ma', 'Casual Leave', null);

        $confirmed = $actions->confirmStagedAction($approver);

        $this->assertSame('approved', $confirmed['status']);
        $this->assertSame('approve', $confirmed['action']);
        $this->assertSame(4.0, $this->remaining('mama@demo.test', 'Casual Leave'));
    }

    public function test_confirm_staged_action_without_a_draft_fails_clearly(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no action is waiting for confirmation');

        (new LeaveActions)->confirmStagedAction($this->user('mgmg@demo.test'));
    }
}
