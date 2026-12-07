<?php

namespace App\Ai\Tools;

use App\Ai\ToolLog;
use App\Models\User;
use App\Services\LeaveActions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

class ApproveLeaveRequest implements Tool
{
    public function __construct(private User $user, private ?LeaveActions $actions = null)
    {
        $this->actions ??= new LeaveActions;
    }

    public function description(): Stringable|string
    {
        return 'Approve one pending leave request (Supervisor for their team, HR for their company). '
            .'This is a two-step action: call it first with confirmed=false to find and stage the '
            .'matching pending request (it returns a summary to show the user), then only after the '
            .'user explicitly confirms in a later message, call ConfirmLeaveAction with confirmed=true. '
            .'Never use confirmed=true in the same turn as the summary. '
            .'Arguments: employee_name is the requesting employee (required on the first call); '
            .'leave_type and from (YYYY-MM-DD start date) narrow the match when the employee has '
            .'more than one pending request. Approving deducts the days from the balance.';
    }

    public function handle(Request $request): Stringable|string
    {
        $args = [
            'employee_name' => $request['employee_name'] ?? null,
            'leave_type' => $request['leave_type'] ?? null,
            'from' => $request['from'] ?? null,
            'confirmed' => (bool) ($request['confirmed'] ?? false),
        ];

        return ToolLog::run('approve_leave_request', $this->user, $args, fn () => $args['confirmed']
            ? $this->actions->confirmStagedAction($this->user)
            : $this->actions->stageDecision($this->user, 'approve', $args['employee_name'], $args['leave_type'], $args['from']));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'employee_name' => $schema->string(),
            'leave_type' => $schema->string(),
            'from' => $schema->string(),
            'confirmed' => $schema->boolean()->required(),
        ];
    }
}
