<?php

namespace App\Ai\Tools;

use App\Ai\ToolLog;
use App\Models\User;
use App\Services\LeaveQueries;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

class GetLeaveRequests implements Tool
{
    public function __construct(private User $user, private ?LeaveQueries $queries = null)
    {
        $this->queries ??= new LeaveQueries();
    }

    public function description(): Stringable|string
    {
        return 'Leave requests in a date range. Use for who is on leave or took leave (team or company), '
            . 'the status of my own requests (including my own pending requests), approved or pending requests on those dates, '
            . 'and how many days each person took. '
            . 'Arguments: scope is me, team or company (use me unless the user asks about a team or the company); '
            . 'from and to are dates in YYYY-MM-DD (leave them out if the user gave no dates); '
            . 'status is approved or pending, only if the user asks for one of them.';
    }

    public function handle(Request $request): Stringable|string
    {
        $args = [
            'scope' => $request['scope'] ?? 'me',
            'from' => $request['from'] ?? null,
            'to' => $request['to'] ?? null,
            'status' => $request['status'] ?? null,
        ];

        return ToolLog::run('get_leave_requests', $this->user, $args, fn () => $this->queries->requests(
            $this->user, $args['scope'], $args['from'], $args['to'], $args['status'],
        ));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'scope' => $schema->string()->required(),
            'from' => $schema->string(),
            'to' => $schema->string(),
            'status' => $schema->string(),
        ];
    }
}
