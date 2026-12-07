<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * The write side of leave: apply, approve, reject. Every action is a
 * two-step confirmation held server-side:
 *
 *  1. stage*() validates the request and stores a draft in the session,
 *     returning a summary for the user to confirm.
 *  2. confirm*() re-validates and writes. Confirming with no (or an
 *     expired / other user's) draft is an error, never a write.
 *
 * Balances are deducted when a request is approved, not when it is
 * applied for. Identity and company always come from the acting user.
 */
class LeaveActions
{
    private const DRAFT_KEY = 'leave_action_draft';

    private const DRAFT_MINUTES = 10;

    public function __construct(private ?LeaveQueries $queries = null)
    {
        $this->queries ??= new LeaveQueries;
    }

    // ------------------------------------------------------------------ apply

    /**
     * Validate an application and stage it for confirmation.
     *
     * @return array{status: string, action: string, leave_type: string, leave_type_id: int, from: string, to: string, days: int, relieving_name: ?string}
     */
    public function stageApplication(User $user, ?string $leaveType, ?string $from, ?string $to, ?string $relievingName): array
    {
        $summary = $this->validateApplication($user, $leaveType, $from, $to, $relievingName);

        session([$this::DRAFT_KEY => [
            'kind' => 'create',
            'user_id' => $user->id,
            'company_id' => $user->company_id,
            'staged_at' => time(),
            ...$summary,
        ]]);

        return ['status' => 'awaiting_confirmation', 'action' => 'create', ...$summary];
    }

    /**
     * Create the staged application as a pending leave request.
     *
     * @return array{status: string, action: string, id: int, leave_type: string, leave_type_id: int, from: string, to: string, days: int, relieving_name: ?string}
     */
    public function confirmApplication(User $user): array
    {
        $draft = $this->stagedDraftFor($user, 'create');

        // Re-validate: balance and overlaps may have changed since staging.
        $summary = $this->validateApplication($user, $draft['leave_type'], $draft['from'], $draft['to'], $draft['relieving_name']);

        $id = DB::table('leave_requests')->insertGetId([
            'user_id' => $user->id,
            'leave_type_id' => $summary['leave_type_id'],
            'from_date' => $summary['from'],
            'to_date' => $summary['to'],
            'days' => $summary['days'],
            'status' => 'pending',
            'relieving_name' => $summary['relieving_name'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        session()->forget($this::DRAFT_KEY);

        return ['status' => 'pending', 'action' => 'create', 'id' => $id, ...$summary];
    }

    // ------------------------------------------------------------------ decide

    /**
     * Find the pending request the user means and stage the decision.
     * With several matches nothing is staged: the caller must ask the
     * user to specify the leave type or start date.
     *
     * @return array<string, mixed>
     */
    public function stageDecision(User $user, string $action, ?string $employeeName, ?string $leaveType, ?string $from): array
    {
        if (! in_array($action, ['approve', 'reject'], true)) {
            throw new InvalidArgumentException("action must be 'approve' or 'reject'");
        }

        $scopeIds = $this->scopeIdsForApprover($user);

        $name = trim((string) $employeeName);
        if ($name === '') {
            throw new InvalidArgumentException('employee_name is required: whose pending request?');
        }

        $employees = DB::table('users')
            ->where('company_id', $user->company_id)
            ->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($name).'%'])
            ->pluck('id', 'name')
            ->all();
        if ($employees === []) {
            throw new InvalidArgumentException("no employee matching '{$name}' in your company");
        }
        if (count($employees) > 1) {
            throw new InvalidArgumentException("more than one employee matches '{$name}': ask for the full name");
        }

        $employee = (string) array_key_first($employees);
        $employeeId = (int) $employees[$employee];
        if (! in_array($employeeId, $scopeIds, true)) {
            throw new InvalidArgumentException("{$employee} is not in your approval scope");
        }

        $query = DB::table('leave_requests as r')
            ->join('leave_types as t', 't.id', '=', 'r.leave_type_id')
            ->where('r.user_id', $employeeId)
            ->where('r.status', 'pending')
            ->select('r.id', 't.name as leave_type', 'r.from_date', 'r.to_date', 'r.days', 'r.created_at')
            ->orderBy('r.created_at');

        if ($leaveType !== null && trim($leaveType) !== '') {
            $query->where('r.leave_type_id', $this->queries->leaveTypeId($user, $leaveType));
        }
        if ($from !== null && trim($from) !== '') {
            $query->where('r.from_date', $this->date($from, 'from')?->toDateString());
        }

        $rows = $query->get()->map(fn ($r) => [
            'id' => (int) $r->id,
            'leave_type' => $r->leave_type,
            'from' => $r->from_date,
            'to' => $r->to_date,
            'days' => $r->days,
            'requested_at' => $r->created_at,
        ])->all();

        if ($rows === []) {
            throw new InvalidArgumentException("no pending leave request found for {$employee}");
        }
        if (count($rows) > 1) {
            return ['status' => 'needs_choice', 'action' => $action, 'employee' => $employee, 'candidates' => $rows];
        }

        $request = $rows[0];
        session([$this::DRAFT_KEY => [
            'kind' => $action,
            'user_id' => $user->id,
            'company_id' => $user->company_id,
            'staged_at' => time(),
            'request_id' => $request['id'],
            'employee' => $employee,
            'leave_type' => $request['leave_type'],
            'from' => $request['from'],
            'to' => $request['to'],
            'days' => $request['days'],
        ]]);

        return ['status' => 'awaiting_confirmation', 'action' => $action, 'employee' => $employee, ...$request];
    }

    /**
     * Execute the staged approval or rejection.
     *
     * @return array{status: string, action: string, id: int, employee: string, leave_type: string, from: string, to: string, days: mixed}
     */
    public function confirmDecision(User $user, string $action): array
    {
        if (! in_array($action, ['approve', 'reject'], true)) {
            throw new InvalidArgumentException("action must be 'approve' or 'reject'");
        }

        $draft = $this->stagedDraftFor($user, $action);
        $scopeIds = $this->scopeIdsForApprover($user);

        $request = DB::table('leave_requests')->where('id', $draft['request_id'])->first();
        if (! $request || $request->status !== 'pending') {
            session()->forget($this::DRAFT_KEY);
            throw new InvalidArgumentException('that request is no longer pending');
        }
        if (! in_array((int) $request->user_id, $scopeIds, true)) {
            session()->forget($this::DRAFT_KEY);
            throw new InvalidArgumentException('that request is outside your approval scope');
        }

        if ($action === 'approve') {
            $balance = DB::table('leave_balances')
                ->where('user_id', $request->user_id)
                ->where('leave_type_id', $request->leave_type_id)
                ->first();
            if (! $balance) {
                throw new InvalidArgumentException('no leave balance record exists for that leave type');
            }
            if ((float) $balance->remaining < (float) $request->days) {
                throw new InvalidArgumentException(
                    "insufficient balance: {$balance->remaining} days left, but the request needs {$request->days} days"
                );
            }

            DB::transaction(function () use ($request) {
                DB::table('leave_requests')->where('id', $request->id)
                    ->update(['status' => 'approved', 'updated_at' => now()]);
                DB::table('leave_balances')
                    ->where('user_id', $request->user_id)
                    ->where('leave_type_id', $request->leave_type_id)
                    ->increment('taken', $request->days);
                DB::table('leave_balances')
                    ->where('user_id', $request->user_id)
                    ->where('leave_type_id', $request->leave_type_id)
                    ->decrement('remaining', $request->days);
            });
        } else {
            DB::table('leave_requests')->where('id', $request->id)
                ->update(['status' => 'rejected', 'updated_at' => now()]);
        }

        session()->forget($this::DRAFT_KEY);

        return [
            'status' => $action === 'approve' ? 'approved' : 'rejected',
            'action' => $action,
            'id' => (int) $request->id,
            'employee' => $draft['employee'],
            'leave_type' => $draft['leave_type'],
            'from' => $draft['from'],
            'to' => $draft['to'],
            'days' => $draft['days'],
        ];
    }

    /**
     * Execute whichever action is staged, dispatching on the draft kind.
     * The confirmation turn carries no details (the user just says yes),
     * so the draft itself is the source of truth.
     *
     * @return array<string, mixed>
     */
    public function confirmStagedAction(User $user): array
    {
        $draft = session($this::DRAFT_KEY);
        if (! is_array($draft) || ! isset($draft['kind'])) {
            throw new InvalidArgumentException('no action is waiting for confirmation');
        }

        return match ($draft['kind']) {
            'create' => $this->confirmApplication($user),
            'approve', 'reject' => $this->confirmDecision($user, $draft['kind']),
            default => throw new InvalidArgumentException('the waiting action is not understood, please start again'),
        };
    }

    /** Forget any staged action of this user (the "cancel that" path). */
    public function cancelStagedAction(User $user): array
    {
        $draft = session($this::DRAFT_KEY);
        session()->forget($this::DRAFT_KEY);

        if (! is_array($draft) || ($draft['user_id'] ?? null) !== $user->id) {
            return ['status' => 'nothing_staged'];
        }

        return [
            'status' => 'cancelled',
            'action' => $draft['kind'],
            'leave_type' => $draft['leave_type'] ?? null,
            'from' => $draft['from'] ?? null,
            'to' => $draft['to'] ?? null,
        ];
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @return array{leave_type_id: int, leave_type: string, from: string, to: string, days: int, relieving_name: ?string}
     */
    private function validateApplication(User $user, ?string $leaveType, ?string $from, ?string $to, ?string $relievingName): array
    {
        if ($leaveType === null || trim($leaveType) === '') {
            throw new InvalidArgumentException('leave_type is required');
        }
        $typeId = $this->queries->leaveTypeId($user, $leaveType);
        $typeName = $this->queries->leaveTypes($user)[$typeId];

        $start = $this->date($from, 'from')
            ?? throw new InvalidArgumentException('from is required (YYYY-MM-DD)');
        $end = $this->date($to, 'to') ?? $start->copy();

        if ($end->lt($start)) {
            throw new InvalidArgumentException('to must not be before from');
        }
        if ($start->lt($this->queries->today())) {
            throw new InvalidArgumentException('from must be today or in the future');
        }
        if ($start->diffInDays($end, true) + 1 > LeaveQueries::MAX_RANGE_DAYS) {
            throw new InvalidArgumentException('a single application must not be longer than '.LeaveQueries::MAX_RANGE_DAYS.' days');
        }

        $days = (int) $start->diffInDays($end, true) + 1;

        $balance = $this->queries->balance($user, 'me', $typeName)[0] ?? null;
        if ($balance === null) {
            throw new InvalidArgumentException("no balance record for {$typeName}");
        }
        if ($days > $balance['remaining']) {
            throw new InvalidArgumentException(
                "not enough {$typeName} left: {$balance['remaining']} days remaining, requested {$days}"
            );
        }

        $overlap = DB::table('leave_requests as r')
            ->join('leave_types as t', 't.id', '=', 'r.leave_type_id')
            ->where('r.user_id', $user->id)
            ->whereIn('r.status', ['pending', 'approved'])
            ->where('r.from_date', '<=', $end->toDateString())
            ->where('r.to_date', '>=', $start->toDateString())
            ->orderBy('r.from_date')
            ->first(['t.name as leave_type', 'r.from_date', 'r.to_date', 'r.status']);
        if ($overlap) {
            throw new InvalidArgumentException(
                "overlaps your existing {$overlap->status} {$overlap->leave_type} request ({$overlap->from_date} to {$overlap->to_date})"
            );
        }

        $relieving = trim((string) $relievingName);
        if (mb_strlen($relieving) > 100) {
            throw new InvalidArgumentException('relieving_name is too long');
        }

        return [
            'leave_type_id' => $typeId,
            'leave_type' => $typeName,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'days' => $days,
            'relieving_name' => $relieving !== '' ? $relieving : null,
        ];
    }

    /** @return array<string, mixed> */
    private function stagedDraftFor(User $user, string $kind): array
    {
        $draft = session($this::DRAFT_KEY);

        if (! is_array($draft)) {
            throw new InvalidArgumentException("no {$kind} action is waiting for confirmation: ask the user what they want to do first");
        }
        if (($draft['user_id'] ?? null) !== $user->id || ($draft['company_id'] ?? null) !== $user->company_id) {
            session()->forget($this::DRAFT_KEY);
            throw new InvalidArgumentException('that waiting action belongs to a different user');
        }
        if (time() - (int) ($draft['staged_at'] ?? 0) > self::DRAFT_MINUTES * 60) {
            session()->forget($this::DRAFT_KEY);
            throw new InvalidArgumentException('that confirmation has expired, please start again');
        }
        if (($draft['kind'] ?? null) !== $kind) {
            throw new InvalidArgumentException(
                "the waiting action is '{$draft['kind']}', not '{$kind}': ask the user to confirm the waiting action, or cancel it first"
            );
        }

        return $draft;
    }

    /** @return int[] employee ids this approver may decide on */
    private function scopeIdsForApprover(User $user): array
    {
        if (! in_array($user->role, ['SUP', 'HR'], true)) {
            throw new InvalidArgumentException("role {$user->role} cannot approve or reject leave");
        }

        return $this->queries->employeeIds($user, $user->role === 'HR' ? 'company' : 'team');
    }

    private function date(?string $value, string $field): ?Carbon
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $value = trim($value);

        try {
            $date = Carbon::createFromFormat('Y-m-d', $value, 'Asia/Yangon');
        } catch (Throwable) {
            $date = null;
        }
        if (! $date || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException("{$field} must be a real date in YYYY-MM-DD format");
        }

        return $date->startOfDay();
    }
}
