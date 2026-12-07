<?php

namespace App\Ai;

use App\Models\User;
use App\Services\PolicySearchException;
use Closure;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Every tool goes through run(): errors become a message the model can read
 * (instead of a crash), and every call is logged for the audit trail.
 */
final class ToolLog
{
    /** Calls made during the current request, shown on the demo page. */
    public static array $calls = [];

    /** The full tool results (JSON text), in the same order as $calls. Used by the evaluation command. */
    public static array $results = [];

    public static function reset(): void
    {
        self::$calls = [];
        self::$results = [];
    }

    public static function run(string $tool, User $user, array $args, Closure $query): string
    {
        try {
            $result = ['result' => $query()];
        } catch (InvalidArgumentException $e) {
            $result = ['error' => $e->getMessage()];
        } catch (PolicySearchException $e) {
            // Infrastructure failure (policy service down): warn the operators,
            // but still give the model a readable message instead of crashing.
            Log::warning('ai.tool.failed', [
                'tool' => $tool, 'user_id' => $user->id, 'company_id' => $user->company_id,
                'error' => $e->getMessage(),
            ]);
            $result = ['error' => $e->getMessage()];
        }

        $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $args = array_filter($args, fn ($v) => $v !== null && $v !== '');

        self::$calls[] = ['tool' => $tool, 'args' => $args, 'result' => mb_substr($json, 0, 400)];
        self::$results[] = $json;
        Log::info('ai.tool', [
            'tool' => $tool, 'user_id' => $user->id, 'role' => $user->role,
            'company_id' => $user->company_id, 'args' => $args,
        ]);

        return $json;
    }
}
