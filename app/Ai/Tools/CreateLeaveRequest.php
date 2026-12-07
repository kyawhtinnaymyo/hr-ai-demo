<?php

namespace App\Ai\Tools;

use App\Ai\ToolLog;
use App\Models\User;
use App\Services\LeaveActions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

class CreateLeaveRequest implements Tool
{
    public function __construct(private User $user, private ?LeaveActions $actions = null)
    {
        $this->actions ??= new LeaveActions;
    }

    public function description(): Stringable|string
    {
        return 'Apply for leave for the logged-in user. This is a two-step action: '
            .'call it first with confirmed=false to stage and validate the application '
            .'(it returns a summary to show the user), then only after the user explicitly '
            .'confirms in a later message, call ConfirmLeaveAction with confirmed=true and no other '
            .'arguments are needed. Never use confirmed=true in the same turn as the summary. '
            .'Arguments: leave_type is the exact name from the company list; from and to are '
            .'dates in YYYY-MM-DD (to may be left out for a single day); '
            .'relieving_name is the person covering, only if the user named one. '
            .'The request is created as pending; days are deducted only when it is approved.';
    }

    public function handle(Request $request): Stringable|string
    {
        $args = [
            'leave_type' => $request['leave_type'] ?? null,
            'from' => $request['from'] ?? null,
            'to' => $request['to'] ?? null,
            'relieving_name' => $request['relieving_name'] ?? null,
            'confirmed' => (bool) ($request['confirmed'] ?? false),
        ];

        return ToolLog::run('create_leave_request', $this->user, $args, fn () => $args['confirmed']
            ? $this->actions->confirmStagedAction($this->user)
            : $this->actions->stageApplication($this->user, $args['leave_type'], $args['from'], $args['to'], $args['relieving_name']));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'leave_type' => $schema->string(),
            'from' => $schema->string(),
            'to' => $schema->string(),
            'relieving_name' => $schema->string(),
            'confirmed' => $schema->boolean()->required(),
        ];
    }
}
