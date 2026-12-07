<?php

namespace Tests\Feature;

use App\Ai\ToolLog;
use App\Models\User;
use App\Services\HttpPolicySearcher;
use App\Services\PolicySearchException;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

/** No policy service and no Groq key needed: the HTTP call is faked. */
class PolicySearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
        config([
            'policy.url' => 'http://policy.test',
            'policy.key' => 'secret',
            'policy.top_k' => 4,
            'policy.min_score' => 0.3,
            'policy.max_chars' => 900,
        ]);
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    public function test_company_and_role_come_from_the_user_and_the_key_is_sent(): void
    {
        Http::fake(['*' => Http::response(['results' => []], 200)]);

        (new HttpPolicySearcher)->search($this->user('mgmg@demo.test'), 'casual leave days');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search')
            && $r['company_id'] === 1
            && $r['role'] === 'EMP'
            && $r['query'] === 'casual leave days'
            && $r->hasHeader('X-Service-Key', 'secret'));
    }

    public function test_a_user_of_another_company_searches_as_that_company(): void
    {
        Http::fake(['*' => Http::response(['results' => []], 200)]);

        (new HttpPolicySearcher)->search($this->user('otherhr@demo.test'), 'leave');

        Http::assertSent(fn (Request $r) => $r['company_id'] === 2 && $r['role'] === 'HR');
    }

    public function test_low_scores_are_dropped_and_long_text_is_trimmed(): void
    {
        Http::fake(['*' => Http::response(['results' => [
            ['text' => str_repeat('a', 2000), 'file' => 'p.md', 'title' => 'Leave policy', 'pages' => '2-3',
                'section' => '4.1 Casual Leave', 'effective_date' => '2026-06-30', 'score' => 0.9],
            ['text' => 'unrelated', 'file' => 'p.md', 'title' => 'Leave policy', 'pages' => '5',
                'section' => '6 Rules', 'effective_date' => '', 'score' => 0.1],
        ]], 200)]);

        $rows = (new HttpPolicySearcher)->search($this->user('mgmg@demo.test'), 'casual leave');

        $this->assertCount(1, $rows);
        $this->assertSame('Leave policy', $rows[0]['document']);
        $this->assertSame('2-3', $rows[0]['pages']);
        $this->assertSame(900, mb_strlen($rows[0]['text']));
    }

    public function test_service_error_throws_a_search_exception_not_a_user_error(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);

        $this->expectException(PolicySearchException::class);
        $this->expectExceptionMessage('not available');
        (new HttpPolicySearcher)->search($this->user('mgmg@demo.test'), 'leave');
    }

    public function test_service_down_throws_a_search_exception_not_a_user_error(): void
    {
        Http::fake(fn () => throw new ConnectionException('connection refused'));

        $this->expectException(PolicySearchException::class);
        $this->expectExceptionMessage('not available');
        (new HttpPolicySearcher)->search($this->user('mgmg@demo.test'), 'leave');
    }

    public function test_missing_key_is_a_clear_error_and_nothing_is_sent(): void
    {
        config(['policy.key' => null]);
        Http::fake();

        try {
            (new HttpPolicySearcher)->search($this->user('mgmg@demo.test'), 'leave');
            $this->fail('searched without a key');
        } catch (PolicySearchException $e) {
            $this->assertStringContainsString('not configured', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_empty_query_is_rejected(): void
    {
        Http::fake();

        $this->expectException(InvalidArgumentException::class);
        (new HttpPolicySearcher)->search($this->user('mgmg@demo.test'), '   ');
    }

    public function test_tool_log_turns_a_search_failure_into_a_model_readable_error(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);
        ToolLog::reset();

        $user = $this->user('mgmg@demo.test');
        $json = ToolLog::run('search_policy', $user, ['query' => 'leave'],
            fn () => (new HttpPolicySearcher)->search($user, 'leave'));

        $this->assertSame('policy search is not available right now', json_decode($json, true)['error']);
        $this->assertSame('search_policy', ToolLog::$calls[0]['tool']);
    }
}
