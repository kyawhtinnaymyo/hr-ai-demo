<?php

namespace App\Ai\Tools;

use App\Ai\ToolLog;
use App\Models\User;
use App\Services\LeaveQueries;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

class GetLeaveBalance implements Tool
{
    public function __construct(private User $user, private ?LeaveQueries $queries = null)
    {
        $this->queries ??= new LeaveQueries();
    }

    public function description(): Stringable|string
    {
        return 'Remaining leave days and the expiry date of each balance. Use for how many days are left, '
            . 'when leave or carry-forward leave expires, and who is almost out of leave. '
            . 'Only days left, never days already taken. Not for policy rules, not for history. '
            . 'Arguments: scope is me, team or company (use me unless the user asks about a team or the company); '
            . 'leave_type is the exact name from the company list; max_balance keeps only people with that many days or fewer.';
    }

    public function handle(Request $request): Stringable|string
    {
        $args = [
            'scope' => $request['scope'] ?? 'me',
            'leave_type' => $request['leave_type'] ?? null,
            'max_balance' => $request['max_balance'] ?? null,
        ];

        return ToolLog::run('get_leave_balance', $this->user, $args, fn () => $this->queries->balance(
            $this->user,
            $args['scope'],
            $args['leave_type'],
            $args['max_balance'] !== null ? (float) $args['max_balance'] : null,
        ));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'scope' => $schema->string()->required(),
            'leave_type' => $schema->string(),
            'max_balance' => $schema->integer(),
        ];
    }
}
