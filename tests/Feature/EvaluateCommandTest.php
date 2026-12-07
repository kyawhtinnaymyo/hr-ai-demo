<?php

namespace Tests\Feature;

use Tests\TestCase;

/** The command and the cases file. No Groq key needed: only dry runs and file checks. */
class EvaluateCommandTest extends TestCase
{
    private const EMAILS = ['hr@demo.test', 'ko@demo.test', 'mgmg@demo.test', 'mama@demo.test', 'susu@demo.test', 'otherhr@demo.test', 'other@demo.test'];
    private const TOOLS = ['get_leave_balance', 'get_leave_requests', 'get_pending_approvals', 'search_policy'];
    private const EXPECT_KEYS = ['tool', 'tools', 'args', 'no_tool', 'forbid_tools', 'contains_all', 'contains_any', 'not_contains', 'numbers_include', 'numbers_exclude', 'language'];

    private function cases(): array
    {
        $path = base_path('database/eval/cases.json');
        $this->assertFileExists($path);

        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_the_cases_file_is_valid_and_has_no_typos(): void
    {
        $cases = $this->cases();
        $this->assertNotEmpty($cases);

        $ids = array_column($cases, 'id');
        $this->assertSame($ids, array_values(array_unique($ids)), 'case ids must be unique');

        foreach ($cases as $c) {
            $id = $c['id'];
            $this->assertNotSame('', trim($c['question']), "{$id}: empty question");
            $this->assertContains($c['as'], self::EMAILS, "{$id}: unknown user");
            $this->assertIsArray($c['tags'] ?? null, "{$id}: tags must be a list");
            $this->assertIsArray($c['expect'], "{$id}: expect must be an object");
            $this->assertSame([], array_diff(array_keys($c['expect']), self::EXPECT_KEYS), "{$id}: unknown key in expect");
            foreach (array_merge((array) ($c['expect']['tools'] ?? []), (array) ($c['expect']['forbid_tools'] ?? []), isset($c['expect']['tool']) ? [$c['expect']['tool']] : []) as $tool) {
                $this->assertContains($tool, self::TOOLS, "{$id}: unknown tool {$tool}");
            }
            foreach (array_merge($c['expect']['numbers_include'] ?? [], $c['expect']['numbers_exclude'] ?? []) as $n) {
                $this->assertIsInt($n, "{$id}: numbers must be whole numbers");
            }
            if (isset($c['expect']['language'])) {
                $this->assertContains($c['expect']['language'], ['my', 'en'], "{$id}: language must be my or en");
            }
        }
    }

    public function test_dry_run_lists_the_selected_cases_without_asking_anything(): void
    {
        $this->artisan('ai:evaluate', ['--dry-run' => true, '--tag' => 'security'])
            ->expectsOutputToContain('cases selected')
            ->assertExitCode(0);
    }

    public function test_tag_skip_tag_id_and_limit_select_cases(): void
    {
        $this->artisan('ai:evaluate', ['--dry-run' => true, '--id' => 'D01,D02'])
            ->expectsOutputToContain('2 cases selected')
            ->assertExitCode(0);

        $this->artisan('ai:evaluate', ['--dry-run' => true, '--tag' => 'data', '--limit' => 3])
            ->expectsOutputToContain('3 cases selected')
            ->assertExitCode(0);

        $all = count($this->cases());
        $policy = count(array_filter($this->cases(), fn ($c) => in_array('policy', $c['tags'], true)));
        $this->artisan('ai:evaluate', ['--dry-run' => true, '--skip-tag' => 'policy'])
            ->expectsOutputToContain(($all - $policy) . ' cases selected')
            ->assertExitCode(0);
    }

    public function test_a_missing_or_broken_file_fails_clearly(): void
    {
        $this->artisan('ai:evaluate', ['--file' => 'database/eval/nope.json', '--dry-run' => true])->assertExitCode(1);

        $bad = sys_get_temp_dir() . '/broken-cases-' . uniqid() . '.json';
        file_put_contents($bad, '{ not json');
        $this->artisan('ai:evaluate', ['--file' => $bad, '--dry-run' => true])->assertExitCode(1);

        $noQuestion = sys_get_temp_dir() . '/no-question-' . uniqid() . '.json';
        file_put_contents($noQuestion, json_encode([['id' => 'X1', 'as' => 'mgmg@demo.test', 'expect' => []]]));
        $this->artisan('ai:evaluate', ['--file' => $noQuestion, '--dry-run' => true])->assertExitCode(1);
    }

    public function test_duplicate_ids_are_rejected(): void
    {
        $dup = sys_get_temp_dir() . '/dup-cases-' . uniqid() . '.json';
        $case = ['id' => 'X1', 'as' => 'mgmg@demo.test', 'question' => 'Hi', 'expect' => []];
        file_put_contents($dup, json_encode([$case, $case]));

        $this->artisan('ai:evaluate', ['--file' => $dup, '--dry-run' => true])->assertExitCode(1);
    }
}
