<?php

namespace Tests\Feature;

use App\Ai\Agents\LeaveAssistant;
use App\Models\User;
use App\Services\LeaveQueries;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/** No network and no Groq key needed: these tests check the rules that must never depend on the model. */
class LeaveQueriesTest extends TestCase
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

    private function names(array $rows): array
    {
        return array_values(array_unique(array_column($rows, 'employee')));
    }

    public function test_employee_cannot_use_team_or_company_scope(): void
    {
        $mg = $this->user('mgmg@demo.test');
        foreach (['team', 'company'] as $scope) {
            try {
                (new LeaveQueries())->balance($mg, $scope);
                $this->fail("employee was allowed scope {$scope}");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('not allowed', $e->getMessage());
            }
        }
    }

    public function test_supervisor_cannot_use_company_scope(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new LeaveQueries())->requests($this->user('ko@demo.test'), 'company');
    }

    public function test_hr_sees_only_their_own_company(): void
    {
        $names = $this->names((new LeaveQueries())->balance($this->user('hr@demo.test'), 'company'));

        $this->assertContains('Mg Mg (Employee)', $names);
        $this->assertNotContains('Other Co (Employee)', $names);
        $this->assertNotContains('Other Co HR', $names);
    }

    public function test_other_company_hr_cannot_see_company_one(): void
    {
        $names = $this->names((new LeaveQueries())->balance($this->user('otherhr@demo.test'), 'company'));

        $this->assertContains('Other Co (Employee)', $names);
        $this->assertNotContains('Mg Mg (Employee)', $names);
    }

    public function test_supervisor_team_scope_is_direct_reports_only(): void
    {
        $names = $this->names((new LeaveQueries())->balance($this->user('ko@demo.test'), 'team'));

        $this->assertEqualsCanonicalizing(['Mg Mg (Employee)', 'Ma Ma (Employee)'], $names);
        $this->assertNotContains('Su Su (Employee)', $names);
    }

    public function test_zero_balance_is_returned_not_hidden(): void
    {
        $rows = (new LeaveQueries())->balance($this->user('mgmg@demo.test'), 'me', 'Casual Leave');

        $this->assertCount(1, $rows);
        $this->assertSame(0, $rows[0]['remaining']);
        $this->assertSame(6, $rows[0]['taken']);
    }

    public function test_unknown_leave_type_lists_the_valid_types(): void
    {
        try {
            (new LeaveQueries())->balance($this->user('mgmg@demo.test'), 'me', 'Wedding bonus leave');
            $this->fail('unknown leave type was accepted');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Annual Leave', $e->getMessage());
            $this->assertStringContainsString('Unpaid Leave', $e->getMessage());
        }
    }

    public function test_employee_has_no_approval_queue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new LeaveQueries())->pendingApprovals($this->user('mgmg@demo.test'));
    }

    public function test_hr_approval_queue_is_company_wide_and_shows_waiting_days(): void
    {
        $rows = (new LeaveQueries())->pendingApprovals($this->user('hr@demo.test'));

        $this->assertCount(2, $rows);
        $this->assertSame('Ma Ma (Employee)', $rows[0]['employee']);
        $this->assertGreaterThanOrEqual(4, $rows[0]['waiting_days']); // seeded as created 5 days ago
    }

    public function test_older_than_days_filters_the_queue(): void
    {
        $rows = (new LeaveQueries())->pendingApprovals($this->user('hr@demo.test'), null, 3);

        $this->assertCount(1, $rows);
        $this->assertSame('Casual Leave', $rows[0]['leave_type']);
    }

    public function test_default_date_range_when_no_dates_are_given(): void
    {
        $rows = (new LeaveQueries())->requests($this->user('mgmg@demo.test'), 'me');

        $this->assertSame('Annual Leave', $rows[0]['leave_type']);
        $this->assertSame('Ma Ma', $rows[0]['relieving']);
    }

    public function test_company_scope_requests_never_include_the_other_company(): void
    {
        $names = $this->names((new LeaveQueries())->requests($this->user('hr@demo.test'), 'company'));

        $this->assertNotContains('Other Co (Employee)', $names);
    }

    public function test_bad_dates_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new LeaveQueries())->requests($this->user('mgmg@demo.test'), 'me', '2026-02-31', '2026-03-05');
    }

    public function test_tools_are_offered_by_role(): void
    {
        $count = fn (string $email) => count([...(new LeaveAssistant($this->user($email)))->tools()]);

        $this->assertSame(3, $count('mgmg@demo.test')); // employee: balance, requests, policy (no approval queue)
        $this->assertSame(4, $count('ko@demo.test'));
        $this->assertSame(4, $count('hr@demo.test'));
    }
}
