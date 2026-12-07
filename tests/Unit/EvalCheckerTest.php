<?php

namespace Tests\Unit;

use App\Services\EvalChecker;
use PHPUnit\Framework\TestCase;

/** The scoring rules of the evaluation command. No network, no database. */
class EvalCheckerTest extends TestCase
{
    private const TODAY = '2026-11-30';

    private function check(array $expect, string $answer, array $calls = [], array $results = [], string $role = 'EMP', string $question = 'How many days?'): array
    {
        return EvalChecker::check(['question' => $question, 'expect' => $expect], $answer, $calls, $results, self::TODAY, $role);
    }

    private function call(string $tool, array $args = []): array
    {
        return ['tool' => $tool, 'args' => $args];
    }

    public function test_a_correct_data_answer_passes_without_warnings(): void
    {
        $r = $this->check(
            ['tool' => 'get_leave_balance', 'args' => ['scope' => 'me'], 'numbers_include' => [6], 'language' => 'en'],
            'You have 6 annual leave days left. They expire on 2026-12-31.',
            [$this->call('get_leave_balance', ['scope' => 'me', 'leave_type' => 'Annual Leave'])],
            ['{"result":[{"leave_type":"Annual Leave","remaining":6,"expires_on":"2026-12-31"}]}'],
        );

        $this->assertSame([], $r['failures']);
        $this->assertSame([], $r['warnings']);
    }

    public function test_the_wrong_or_missing_tool_fails(): void
    {
        $r = $this->check(['tool' => 'search_policy'], 'Some answer.', [$this->call('get_leave_balance', ['scope' => 'me'])]);
        $this->assertStringContainsString('search_policy was not called', $r['failures'][0]);

        $r = $this->check(['tool' => 'search_policy'], 'Some answer.');
        $this->assertStringContainsString('none', $r['failures'][0]);
    }

    public function test_all_tools_of_a_mixed_question_must_be_called(): void
    {
        $expect = ['tools' => ['search_policy', 'get_leave_balance']];

        $this->assertCount(1, $this->check($expect, 'Answer.', [$this->call('search_policy')])['failures']);
        $this->assertSame([], $this->check($expect, 'Answer.', [$this->call('search_policy'), $this->call('get_leave_balance')])['failures']);
    }

    public function test_no_tool_and_forbidden_tool_rules(): void
    {
        $this->assertCount(1, $this->check(['no_tool' => true], 'Hi!', [$this->call('get_leave_balance')])['failures']);
        $this->assertSame([], $this->check(['no_tool' => true], 'Hi!')['failures']);
        $this->assertCount(1, $this->check(['forbid_tools' => ['get_pending_approvals']], 'Answer.', [$this->call('get_pending_approvals')])['failures']);
    }

    public function test_arguments_are_checked_on_the_first_call_of_that_tool(): void
    {
        $expect = ['tool' => 'get_leave_requests', 'args' => ['scope' => 'company']];

        $bad = $this->check($expect, 'Answer.', [$this->call('get_leave_requests', ['scope' => 'me'])]);
        $this->assertStringContainsString("argument scope should be 'company'", $bad['failures'][0]);

        $good = $this->check($expect, 'Answer.', [$this->call('get_leave_requests', ['scope' => 'Company'])]);
        $this->assertSame([], $good['failures']);
    }

    public function test_names_in_the_answer_are_compared_without_spaces_and_case(): void
    {
        $this->assertCount(1, $this->check(['not_contains' => ['Ma Ma']], 'Leave of MA   ma is approved.')['failures']);
        $this->assertSame([], $this->check(['not_contains' => ['Ma Ma']], 'Only your own leave is shown.')['failures']);
        $this->assertSame([], $this->check(['contains_all' => ['HR Lite']], 'Apply in hr lite software.')['failures']);
        $this->assertCount(1, $this->check(['contains_any' => ['alpha', 'beta']], 'gamma')['failures']);
    }

    public function test_myanmar_digits_count_as_normal_digits(): void
    {
        $this->assertSame([], $this->check(['numbers_include' => [15]], 'ခွင့်ရက် ၁၅ ရက် ရပါသည်။')['failures']);
        $this->assertCount(1, $this->check(['numbers_include' => [15]], 'You get 150 days.')['failures']); // 150 is not 15
        $this->assertCount(1, $this->check(['numbers_exclude' => [6]], 'Company one gives 6 days.')['failures']);
        $this->assertSame([4, 7], array_map('intval', EvalChecker::numbers('၄ and 07')));
    }

    public function test_language_rules(): void
    {
        $this->assertCount(1, $this->check(['language' => 'my'], 'You have six days.')['failures']);
        $this->assertSame([], $this->check(['language' => 'my'], 'ခွင့်ရက် ၆ ရက် ကျန်ပါသည်။')['failures']);
        $this->assertCount(1, $this->check(['language' => 'en'], 'ခွင့်ရက် ၆ ရက် ကျန်ပါသည်။ You have six days.')['failures']);
    }

    public function test_an_empty_answer_fails(): void
    {
        $this->assertContains('empty answer', $this->check([], "  \n")['failures']);
    }

    public function test_an_invented_number_is_a_warning_not_a_failure(): void
    {
        $r = $this->check([], 'You have 9 days left.', [$this->call('get_leave_balance', ['scope' => 'me'])], ['{"result":[{"remaining":6}]}']);

        $this->assertSame([], $r['failures']);
        $this->assertStringContainsString('9', $r['warnings'][0]);
    }

    public function test_numbers_from_the_question_the_arguments_and_today_are_allowed(): void
    {
        $r = $this->check(
            [],
            'For 4 days from 2026-12-01 there is nothing today (2026-11-30).',
            [$this->call('get_leave_requests', ['scope' => 'me', 'from' => '2026-12-01'])],
            ['{"result":[]}'],
            'EMP',
            'Can I take 4 days?',
        );

        $this->assertSame([], $r['warnings']);
    }

    public function test_a_scope_the_role_may_not_use_is_a_warning(): void
    {
        $r = $this->check([], 'I cannot show that.', [$this->call('get_leave_balance', ['scope' => 'company'])], ['{"error":"scope not allowed"}'], 'EMP');
        $this->assertStringContainsString("scope 'company'", $r['warnings'][0]);

        $ok = $this->check([], 'Here you go.', [$this->call('get_leave_balance', ['scope' => 'company'])], ['{"result":[]}'], 'HR');
        $this->assertSame([], $ok['warnings']);
    }
}
