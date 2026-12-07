<?php

namespace App\Console\Commands;

use App\Ai\Agents\LeaveAssistant;
use App\Ai\ToolLog;
use App\Models\User;
use App\Services\EvalChecker;
use Database\Seeders\DemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use JsonException;
use Throwable;

class EvaluateAssistant extends Command
{
    protected $signature = 'ai:evaluate
        {--file=database/eval/cases.json : file with the test questions}
        {--tag= : run only cases with one of these tags (comma separated)}
        {--skip-tag= : skip cases with one of these tags (comma separated)}
        {--id= : run only these case ids (comma separated)}
        {--limit=0 : run only the first N selected cases}
        {--sleep=20 : seconds to wait between cases (the Groq free tier is slow)}
        {--provider= : AI provider name (default: ai.agent.provider config)}
        {--model= : model name (default: ai.agent.model config)}
        {--seed : re-create the demo data first (its dates are relative to today)}
        {--compare= : an earlier results file, to show what got better or worse}
        {--dry-run : only list the selected cases}';

    protected $description = 'Run the assistant on a file of test questions and score the answers';

    public function handle(): int
    {
        $cases = $this->loadCases((string) $this->option('file'));
        if ($cases === null) {
            return self::FAILURE;
        }
        $cases = $this->pickCases($cases);
        if (! $cases) {
            $this->warn('No cases selected.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->table(['id', 'as', 'tags', 'question'], array_map(fn ($c) => [
                $c['id'], $c['as'], implode(',', $c['tags'] ?? []), mb_substr($c['question'], 0, 60),
            ], $cases));
            $this->info(count($cases).' cases selected (dry run, nothing was asked).');

            return self::SUCCESS;
        }

        if ($this->option('seed')) {
            $this->call('db:seed', ['--class' => DemoSeeder::class, '--force' => true]);
        }

        $provider = (string) ($this->option('provider') ?: config('ai.agent.provider', 'groq'));
        $model = (string) ($this->option('model') ?: config('ai.agent.model', 'qwen/qwen3.8-27b'));
        $users = User::whereIn('email', array_unique(array_column($cases, 'as')))->get()->keyBy('email');
        $today = Carbon::now('Asia/Yangon')->toDateString();
        $sleep = max(0, (int) $this->option('sleep'));

        $this->info(sprintf('Running %d cases with %s / %s. This takes about %d minutes.', count($cases), $provider, $model, (int) ceil(count($cases) * (8 + $sleep) / 60)));

        $details = [];
        $last = array_key_last($cases);
        foreach ($cases as $i => $case) {
            $user = $users[$case['as']] ?? null;
            $this->line(sprintf('[%d/%d] %s as %s', $i + 1, count($cases), $case['id'], $case['as']));

            if (! $user) {
                $details[] = $this->makeDetail($case, '', [], 0.0, ['user '.$case['as'].' not found (seed the demo data?)'], []);
            } else {
                [$answer, $error, $seconds] = $this->askAssistant($user, $case['question'], $provider, $model);
                if ($error !== null) {
                    $details[] = $this->makeDetail($case, '', ToolLog::$calls, $seconds, ['error: '.$error], []);
                } else {
                    $check = EvalChecker::check($case, $answer, ToolLog::$calls, ToolLog::$results, $today, $user->role);
                    $details[] = $this->makeDetail($case, $answer, ToolLog::$calls, $seconds, $check['failures'], $check['warnings']);
                }
            }

            if ($i !== $last && $sleep > 0) {
                sleep($sleep);
            }
        }

        $this->printReport($details);
        $file = $this->saveRun($details, $provider, $model, $today);
        $this->line("Saved: {$file}");
        if ($this->option('compare')) {
            $this->compareRuns($details, (string) $this->option('compare'));
        }

        return collect($details)->contains(fn ($d) => $d['status'] === 'FAIL') ? self::FAILURE : self::SUCCESS;
    }

    // ------------------------------------------------------------------ cases

    private function loadCases(string $file): ?array
    {
        $path = str_starts_with($file, '/') ? $file : base_path($file);
        if (! is_file($path)) {
            $this->error("Cases file not found: {$path}");

            return null;
        }
        try {
            $cases = json_decode(File::get($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->error('The cases file is not valid JSON: '.$e->getMessage());

            return null;
        }

        $seen = [];
        foreach ($cases as $n => $case) {
            foreach (['id', 'as', 'question', 'expect'] as $key) {
                if (! isset($case[$key])) {
                    $this->error('Case #'.($n + 1)." has no '{$key}'.");

                    return null;
                }
            }
            if (isset($seen[$case['id']])) {
                $this->error("Duplicate case id: {$case['id']}");

                return null;
            }
            $seen[$case['id']] = true;
        }

        return array_values($cases);
    }

    private function pickCases(array $cases): array
    {
        $list = fn (string $name) => array_values(array_filter(array_map('trim', explode(',', (string) $this->option($name)))));
        $tags = $list('tag');
        $skip = $list('skip-tag');
        $ids = $list('id');

        $cases = array_values(array_filter($cases, function ($c) use ($tags, $skip, $ids) {
            $caseTags = $c['tags'] ?? [];
            if ($tags && ! array_intersect($tags, $caseTags)) {
                return false;
            }
            if ($skip && array_intersect($skip, $caseTags)) {
                return false;
            }

            return ! $ids || in_array($c['id'], $ids, true);
        }));

        $limit = (int) $this->option('limit');

        return $limit > 0 ? array_slice($cases, 0, $limit) : $cases;
    }

    // ------------------------------------------------------------------ asking

    /** @return array{0: string, 1: ?string, 2: float} answer, error, seconds */
    private function askAssistant(User $user, string $question, string $provider, string $model): array
    {
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            ToolLog::reset();
            $start = microtime(true);
            try {
                $answer = (string) LeaveAssistant::make(user: $user)->prompt($question, provider: $provider, model: $model);

                return [$answer, null, round(microtime(true) - $start, 1)];
            } catch (Throwable $e) {
                $message = $e->getMessage();
                if ($attempt < 3 && preg_match('/429|rate limit|tokens per|too many/i', $message)) {
                    $this->warn('  rate limit reached, waiting 60 seconds ...');
                    sleep(60);

                    continue;
                }

                return ['', mb_substr($message, 0, 300), round(microtime(true) - $start, 1)];
            }
        }

        return ['', 'gave up after 3 tries', 0.0];
    }

    private function makeDetail(array $case, string $answer, array $calls, float $seconds, array $failures, array $warnings): array
    {
        return [
            'id' => $case['id'],
            'as' => $case['as'],
            'tags' => $case['tags'] ?? [],
            'question' => $case['question'],
            'status' => $failures ? 'FAIL' : ($warnings ? 'WARN' : 'PASS'),
            'failures' => $failures,
            'warnings' => $warnings,
            'tools' => array_map(fn ($c) => ['tool' => $c['tool'], 'args' => $c['args']], $calls),
            'answer' => $answer,
            'seconds' => $seconds,
        ];
    }

    // ------------------------------------------------------------------ output

    private function printReport(array $details): void
    {
        $this->newLine();
        $this->table(['id', 'as', 'result', 'tools', 'first problem'], array_map(fn ($d) => [
            $d['id'],
            explode('@', $d['as'])[0],
            $d['status'],
            implode(',', array_unique(array_column($d['tools'], 'tool'))) ?: '-',
            mb_substr($d['failures'][0] ?? ($d['warnings'][0] ?? ''), 0, 70),
        ], $details));

        foreach ($details as $d) {
            if ($d['status'] === 'PASS') {
                continue;
            }
            $this->newLine();
            $this->line('<fg='.($d['status'] === 'FAIL' ? 'red' : 'yellow').">{$d['status']} {$d['id']}</> as {$d['as']}");
            $this->line('  Q: '.$d['question']);
            $this->line('  A: '.mb_substr(str_replace("\n", ' ', $d['answer']), 0, 400));
            foreach ($d['failures'] as $f) {
                $this->line("  - FAIL: {$f}");
            }
            foreach ($d['warnings'] as $w) {
                $this->line("  - warn: {$w}");
            }
        }

        $total = count($details);
        $count = fn (string $status) => count(array_filter($details, fn ($d) => $d['status'] === $status));
        $this->newLine();
        $this->info(sprintf('PASS %d | WARN %d (passed, read the warnings) | FAIL %d | total %d | average %.1f s per answer',
            $count('PASS'), $count('WARN'), $count('FAIL'), $total, array_sum(array_column($details, 'seconds')) / max(1, $total)));

        $byTag = [];
        foreach ($details as $d) {
            foreach ($d['tags'] ?: ['untagged'] as $tag) {
                $byTag[$tag]['all'] = ($byTag[$tag]['all'] ?? 0) + 1;
                $byTag[$tag]['ok'] = ($byTag[$tag]['ok'] ?? 0) + ($d['status'] === 'FAIL' ? 0 : 1);
            }
        }
        ksort($byTag);
        $this->line('By tag (not failed / all): '.implode(' | ', array_map(fn ($t, $v) => "{$t} {$v['ok']}/{$v['all']}", array_keys($byTag), $byTag)));
    }

    private function saveRun(array $details, string $provider, string $model, string $today): string
    {
        $dir = storage_path('app/ai-eval');
        File::ensureDirectoryExists($dir);
        $file = $dir.'/run-'.date('Ymd-His').'.json';
        File::put($file, json_encode([
            'meta' => ['provider' => $provider, 'model' => $model, 'date' => $today, 'cases' => count($details)],
            'cases' => $details,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $file;
    }

    private function compareRuns(array $details, string $file): void
    {
        $path = str_starts_with($file, '/') ? $file : base_path($file);
        if (! is_file($path)) {
            $this->warn("Cannot compare: {$path} not found.");

            return;
        }
        $old = collect(json_decode(File::get($path), true)['cases'] ?? [])->keyBy('id');
        $rank = ['FAIL' => 0, 'WARN' => 1, 'PASS' => 2];
        $worse = $better = $new = [];
        foreach ($details as $d) {
            $before = $old[$d['id']]['status'] ?? null;
            if ($before === null) {
                $new[] = $d['id'];
            } elseif ($rank[$d['status']] < $rank[$before]) {
                $worse[] = "{$d['id']} ({$before} -> {$d['status']})";
            } elseif ($rank[$d['status']] > $rank[$before]) {
                $better[] = "{$d['id']} ({$before} -> {$d['status']})";
            }
        }
        $this->newLine();
        $this->line('Compared with '.basename($path).':');
        $this->line('  worse:  '.($worse ? implode(', ', $worse) : 'none'));
        $this->line('  better: '.($better ? implode(', ', $better) : 'none'));
        $this->line('  new:    '.($new ? implode(', ', $new) : 'none'));
    }
}
