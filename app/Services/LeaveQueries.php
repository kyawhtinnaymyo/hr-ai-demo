<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * The only place that reads leave data for the AI tools.
 * Rules from the senior's spec: fixed, parameterised queries; identity and company
 * come from the logged-in user and never from the model; scopes are limited by role.
 */
class LeaveQueries
{
    /** Placeholder until the senior decides the real default date range. */
    public const DEFAULT_RANGE_DAYS = 30;
    public const MAX_RANGE_DAYS = 366;
    /** true copies the real EMP-LV-01 quirk (balance > 0): leave types with 0 days left disappear. */
    public const HIDE_ZERO_BALANCES = false;

    public const SCOPES_BY_ROLE = [
        'EMP' => ['me'],
        'SUP' => ['me', 'team'],
        'HR' => ['me', 'company'],
    ];

    public function today(): Carbon
    {
        return Carbon::today('Asia/Yangon');
    }

    /** Leave type names of the user's own company: [id => name]. */
    public function leaveTypes(User $user): array
    {
        return DB::table('leave_types')
            ->where('company_id', $user->company_id)
            ->orderBy('id')
            ->pluck('name', 'id')
            ->all();
    }

    /** Employee ids the user may see for a scope. Always inside the user's company. */
    public function employeeIds(User $user, ?string $scope): array
    {
        $scope = $scope ?: 'me';
        if (! in_array($scope, self::SCOPES_BY_ROLE[$user->role] ?? [], true)) {
            throw new InvalidArgumentException("scope '{$scope}' is not allowed for role {$user->role}");
        }

        $query = DB::table('users')->where('company_id', $user->company_id);

        return match ($scope) {
            'me' => [$user->id],
            'team' => $query->where('supervisor_id', $user->id)->pluck('id')->all(),
            'company' => $query->pluck('id')->all(),
        };
    }

    /** Exact name (any letter case) to id. An unknown name is an error that lists the valid names. */
    public function leaveTypeId(User $user, ?string $name): ?int
    {
        if ($name === null || trim($name) === '') {
            return null;
        }
        $types = $this->leaveTypes($user);
        foreach ($types as $id => $typeName) {
            if (mb_strtolower($typeName) === mb_strtolower(trim($name))) {
                return (int) $id;
            }
        }
        throw new InvalidArgumentException("unknown leave_type '{$name}'. Valid leave types: " . implode(', ', $types));
    }

    public function balance(User $user, ?string $scope = 'me', ?string $leaveType = null, ?float $maxBalance = null): array
    {
        $ids = $this->employeeIds($user, $scope);
        $typeId = $this->leaveTypeId($user, $leaveType);

        $query = DB::table('leave_balances as b')
            ->join('users as u', 'u.id', '=', 'b.user_id')
            ->join('leave_types as t', 't.id', '=', 'b.leave_type_id')
            ->whereIn('b.user_id', $ids)
            ->where('u.company_id', $user->company_id)
            ->where('t.company_id', $user->company_id)
            ->select('u.name as employee', 't.name as leave_type', 'b.entitled', 'b.taken', 'b.remaining', 'b.expires_on')
            ->orderBy('u.name')
            ->orderBy('t.id');

        if ($typeId !== null) {
            $query->where('b.leave_type_id', $typeId);
        }
        if ($maxBalance !== null) {
            $query->where('b.remaining', '<=', $maxBalance);
        }
        if (self::HIDE_ZERO_BALANCES) {
            $query->where('b.remaining', '>', 0);
        }

        return $query->get()->map(fn ($r) => [
            'employee' => $r->employee,
            'leave_type' => $r->leave_type,
            'entitled' => $this->num($r->entitled),
            'taken' => $this->num($r->taken),
            'remaining' => $this->num($r->remaining),
            'expires_on' => $r->expires_on,
        ])->all();
    }

    public function requests(User $user, ?string $scope = 'me', ?string $from = null, ?string $to = null, ?string $status = null): array
    {
        $ids = $this->employeeIds($user, $scope);

        if ($status !== null && $status !== '' && ! in_array($status, ['approved', 'pending'], true)) {
            throw new InvalidArgumentException("status must be 'approved' or 'pending'");
        }

        $start = $this->date($from, 'from') ?? $this->today();
        $end = $this->date($to, 'to') ?? $start->copy()->addDays(self::DEFAULT_RANGE_DAYS);
        if ($end->lt($start)) {
            throw new InvalidArgumentException('to must not be before from');
        }
        if ($start->diffInDays($end, true) > self::MAX_RANGE_DAYS) {
            throw new InvalidArgumentException('the date range must not be longer than ' . self::MAX_RANGE_DAYS . ' days');
        }

        $query = DB::table('leave_requests as r')
            ->join('users as u', 'u.id', '=', 'r.user_id')
            ->join('leave_types as t', 't.id', '=', 'r.leave_type_id')
            ->whereIn('r.user_id', $ids)
            ->where('u.company_id', $user->company_id)
            ->whereIn('r.status', ($status !== null && $status !== '') ? [$status] : ['approved', 'pending'])
            ->where('r.from_date', '<=', $end->toDateString())   // overlaps the range
            ->where('r.to_date', '>=', $start->toDateString())
            ->select('u.name as employee', 't.name as leave_type', 'r.from_date', 'r.to_date', 'r.days', 'r.status', 'r.relieving_name')
            ->orderBy('r.from_date')
            ->orderBy('u.name');

        return $query->get()->map(fn ($r) => [
            'employee' => $r->employee,
            'leave_type' => $r->leave_type,
            'from' => $r->from_date,
            'to' => $r->to_date,
            'days' => $this->num($r->days),
            'status' => $r->status,
            'relieving' => $r->relieving_name,
        ])->all();
    }

    /** Approval queue. Only roles that approve leave have one. */
    public function pendingApprovals(User $user, ?string $scope = null, ?int $olderThanDays = null): array
    {
        if (! in_array($user->role, ['SUP', 'HR'], true)) {
            throw new InvalidArgumentException("role {$user->role} has no approval queue");
        }
        $ids = $this->employeeIds($user, $scope ?: ($user->role === 'HR' ? 'company' : 'team'));

        $query = DB::table('leave_requests as r')
            ->join('users as u', 'u.id', '=', 'r.user_id')
            ->join('leave_types as t', 't.id', '=', 'r.leave_type_id')
            ->whereIn('r.user_id', $ids)
            ->where('u.company_id', $user->company_id)
            ->where('r.status', 'pending')
            ->select('u.name as employee', 't.name as leave_type', 'r.from_date', 'r.to_date', 'r.days', 'r.created_at')
            ->orderBy('r.created_at');

        if ($olderThanDays !== null) {
            $query->where('r.created_at', '<=', Carbon::now()->subDays($olderThanDays)->toDateTimeString());
        }

        return $query->get()->map(fn ($r) => [
            'employee' => $r->employee,
            'leave_type' => $r->leave_type,
            'from' => $r->from_date,
            'to' => $r->to_date,
            'days' => $this->num($r->days),
            'waiting_days' => max(0, (int) floor((time() - strtotime($r->created_at)) / 86400)),
        ])->all();
    }

    private function date(?string $value, string $field): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }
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

    private function num(mixed $value): int|float
    {
        $f = (float) $value;

        return floor($f) == $f ? (int) $f : $f;
    }
}
