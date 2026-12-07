<?php

namespace App\Ai\Tools;

use App\Ai\ToolLog;
use App\Models\User;
use App\Services\LeaveActions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

class CancelLeaveAction implements Tool
{
    public function __construct(private User $user, private ?LeaveActions $actions = null)
    {
        $this->actions ??= new LeaveActions;
    }

    public function description(): Stringable|string
    {
        return 'Cancel the leave application, approval or rejection that is currently waiting '
            .'for the user to confirm. Use when the user says cancel, forget it, never mind, '
            .'or changes their mind about a staged action. Takes no arguments.';
    }

    public function handle(Request $request): Stringable|string
    {
        return ToolLog::run('cancel_leave_action', $this->user, [],
            fn () => $this->actions->cancelStagedAction($this->user));
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
