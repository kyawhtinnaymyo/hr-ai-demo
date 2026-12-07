<?php

namespace App\Ai\Tools;

use App\Ai\ToolLog;
use App\Models\User;
use App\Services\LeaveActions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

class ConfirmLeaveAction implements Tool
{
    public function __construct(private User $user, private ?LeaveActions $actions = null)
    {
        $this->actions ??= new LeaveActions;
    }

    public function description(): Stringable|string
    {
        return 'Execute the leave action that is currently staged and waiting for confirmation '
            .'(an application, an approval or a rejection). Use this ONLY after the user '
            .'explicitly confirms in a later message (yes, confirm, go ahead, or the Myanmar '
            .'equivalents), with confirmed=true and no other arguments: the staged draft held '
            .'by the system decides what happens. Never call it in the same turn that staged '
            .'the action.';
    }

    public function handle(Request $request): Stringable|string
    {
        $args = ['confirmed' => (bool) ($request['confirmed'] ?? false)];

        return ToolLog::run('confirm_leave_action', $this->user, $args, fn () => $this->actions->confirmStagedAction($this->user));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'confirmed' => $schema->boolean()->required(),
        ];
    }
}
