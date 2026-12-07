<?php

namespace App\Ai\Tools;

use App\Ai\ToolLog;
use App\Models\User;
use App\Services\LeaveQueries;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

class GetPendingApprovals implements Tool
{
    public function __construct(private User $user, private ?LeaveQueries $queries = null)
    {
        $this->queries ??= new LeaveQueries();
    }

    public function description(): Stringable|string
    {
        return 'Only for people who approve leave (Supervisor, HR): the queue of requests waiting for approval, '
            . 'or stuck for too long. It cannot filter by leave date. '
            . 'If the question names a day or a period, or asks about my own requests, use get_leave_requests with status pending. '
            . 'Arguments: scope is team for a Supervisor or company for HR (leave it out for the default); '
            . 'older_than_days keeps only requests waiting at least that many days.';
    }

    public function handle(Request $request): Stringable|string
    {
        $args = [
            'scope' => $request['scope'] ?? null,
            'older_than_days' => $request['older_than_days'] ?? null,
        ];

        return ToolLog::run('get_pending_approvals', $this->user, $args, fn () => $this->queries->pendingApprovals(
            $this->user,
            $args['scope'],
            $args['older_than_days'] !== null ? (int) $args['older_than_days'] : null,
        ));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'scope' => $schema->string(),
            'older_than_days' => $schema->integer(),
        ];
    }
}
