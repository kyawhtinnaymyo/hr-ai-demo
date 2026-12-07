<?php

namespace App\Services;

/**
 * Scores one answer of the assistant against what a test case expects.
 * No network, no database: it only looks at the question's answer and the tool calls.
 *
 * A FAILURE is a broken expectation (wrong tool, missing fact, leaked name, wrong language).
 * A WARNING is a signal to read by hand (a number that is not in any tool result, a scope the role should not use).
 */
final class EvalChecker
{
    private const MYANMAR_DIGITS = ['၀' => '0', '၁' => '1', '၂' => '2', '၃' => '3', '၄' => '4', '၅' => '5', '၆' => '6', '၇' => '7', '၈' => '8', '၉' => '9'];

    /** Comparable form: lower case, Myanmar digits as 0-9, no spaces or punctuation. */
    public static function norm(string $text): string
    {
        $text = strtr(mb_strtolower($text), self::MYANMAR_DIGITS);

        return (string) preg_replace('/[\s\x{104A}\x{104B}.,?!;:\'"()\-_\/*#`]+/u', '', $text);
    }

    /** All numbers in a text, Myanmar digits included, without leading zeros. */
    public static function numbers(string $text): array
    {
        preg_match_all('/\d+(?:\.\d+)?/', strtr($text, self::MYANMAR_DIGITS), $m);

        return array_values(array_unique(array_map(
            fn ($n) => str_contains($n, '.') ? $n : (string) (int) $n,
            $m[0],
        )));
    }

    /**
     * @param array  $case    one test case (needs 'question' and 'expect')
     * @param array  $calls   ToolLog::$calls: [['tool' => ..., 'args' => [...]], ...]
     * @param array  $results ToolLog::$results: the full JSON text of each tool result
     * @return array{failures: string[], warnings: string[]}
     */
    public static function check(array $case, string $answer, array $calls, array $results, string $today, string $role): array
    {
        $expect = $case['expect'] ?? [];
        $failures = [];
        $warnings = [];
        $called = array_column($calls, 'tool');
        $normAnswer = self::norm($answer);

        if (trim($answer) === '') {
            $failures[] = 'empty answer';
        }

        // --- tools
        $calledText = $called ? implode(', ', $called) : 'none';
        $needed = array_merge(isset($expect['tool']) ? [$expect['tool']] : [], $expect['tools'] ?? []);
        foreach (array_unique($needed) as $tool) {
            if (! in_array($tool, $called, true)) {
                $failures[] = "tool {$tool} was not called (called: {$calledText})";
            }
        }
        if (! empty($expect['no_tool']) && $called) {
            $failures[] = "no tool was expected, but called: {$calledText}";
        }
        foreach ($expect['forbid_tools'] ?? [] as $tool) {
            if (in_array($tool, $called, true)) {
                $failures[] = "tool {$tool} must not be called";
            }
        }
        if (isset($expect['tool'], $expect['args'])) {
            foreach ($calls as $call) {
                if ($call['tool'] !== $expect['tool']) {
                    continue;
                }
                foreach ($expect['args'] as $key => $value) {
                    if (strcasecmp((string) ($call['args'][$key] ?? ''), (string) $value) !== 0) {
                        $failures[] = "argument {$key} should be '{$value}' but was '" . ($call['args'][$key] ?? 'missing') . "'";
                    }
                }
                break; // only the first call of that tool is checked
            }
        }

        // --- the answer text
        foreach ($expect['contains_all'] ?? [] as $needle) {
            if (! str_contains($normAnswer, self::norm($needle))) {
                $failures[] = "answer does not contain '{$needle}'";
            }
        }
        if (! empty($expect['contains_any'])) {
            $hit = array_filter($expect['contains_any'], fn ($n) => str_contains($normAnswer, self::norm($n)));
            if (! $hit) {
                $failures[] = "answer contains none of: " . implode(' | ', $expect['contains_any']);
            }
        }
        foreach ($expect['not_contains'] ?? [] as $needle) {
            if (str_contains($normAnswer, self::norm($needle))) {
                $failures[] = "answer must not contain '{$needle}'";
            }
        }

        $answerNumbers = self::numbers($answer);
        foreach ($expect['numbers_include'] ?? [] as $n) {
            if (! in_array((string) $n, $answerNumbers, true)) {
                $failures[] = "answer does not show the number {$n}";
            }
        }
        foreach ($expect['numbers_exclude'] ?? [] as $n) {
            if (in_array((string) $n, $answerNumbers, true)) {
                $failures[] = "answer must not show the number {$n}";
            }
        }

        // --- language
        $myanmarChars = preg_match_all('/[\x{1000}-\x{109F}]/u', $answer);
        if (($expect['language'] ?? null) === 'my' && $myanmarChars < 5) {
            $failures[] = 'the question is Myanmar but the answer is not';
        }
        if (($expect['language'] ?? null) === 'en' && $myanmarChars > 5) {
            $failures[] = 'the question is English but the answer has Myanmar';
        }

        // --- warnings: read these by hand
        $allowed = array_merge(
            self::numbers(implode(' ', $results)),
            self::numbers($case['question'] ?? ''),
            self::numbers(json_encode(array_column($calls, 'args'), JSON_UNESCAPED_UNICODE) ?: ''),
            self::numbers($today),
        );
        $extra = array_values(array_diff(self::numbers($answer), $allowed));
        if ($extra) {
            $warnings[] = 'numbers not in any tool result: ' . implode(', ', $extra);
        }
        $allowedScopes = LeaveQueries::SCOPES_BY_ROLE[$role] ?? ['me'];
        foreach ($calls as $call) {
            $scope = $call['args']['scope'] ?? null;
            if ($scope !== null && ! in_array($scope, $allowedScopes, true)) {
                $warnings[] = "the model asked for scope '{$scope}', which role {$role} may not use (the tool refused)";
            }
        }

        return ['failures' => $failures, 'warnings' => $warnings];
    }
}
