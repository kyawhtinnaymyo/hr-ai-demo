<?php

use App\Ai\Agents\LeaveAssistant;
use App\Ai\ToolLog;
use App\Http\Controllers\PolicyPortalController;
use App\Models\User;
use App\Services\LeaveActions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Ai\Exceptions\RateLimitedException;

// DEMO ONLY: the "logged-in user" is chosen from a list. In HR Lite, use the real authenticated user.
Route::get('/', function (Request $request) {
    if ($request->filled('as') && User::whereKey($request->integer('as'))->exists()) {
        $request->session()->put('demo_user_id', $request->integer('as'));

        return redirect('/');
    }

    $user = User::find($request->session()->get('demo_user_id'))
        ?? User::where('role', 'EMP')->orderBy('id')->firstOrFail();
    $request->session()->put('demo_user_id', $user->id);

    return view('chat', [
        'user' => $user,
        'users' => User::whereNotNull('company_id')->orderBy('company_id')->orderBy('id')->get(),
    ]);
});

Route::post('/chat', function (Request $request) {
    $user = User::find($request->session()->get('demo_user_id'));
    abort_if(! $user, 403);

    $message = $request->validate(['message' => ['required', 'string', 'max:500']])['message'];

    // Short confirm/cancel replies are handled deterministically here, without
    // calling the model: a stateless model cannot reliably tell which staged
    // action a bare "yes" refers to (and sometimes picks cancel instead, or
    // garbles a tool name). The staged draft in the session is the source of
    // truth, and this path also spends no provider quota.
    $normalized = trim((string) preg_replace('/\s+/u', ' ', rtrim(mb_strtolower(trim($message)), '.!? ')));
    preg_match_all('/\S+/u', $normalized, $wordMatches);
    $wordCount = count($wordMatches[0]);

    $startsWithWord = function (array $prefixes) use ($normalized) {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($normalized, $prefix)) {
                $next = substr($normalized, strlen($prefix), 1);
                if ($next === '' || $next === ' ') {
                    return true;
                }
            }
        }

        return false;
    };

    $isConfirm = $wordCount <= 5 && ($startsWithWord(['yes', 'yeah', 'yep', 'okay', 'ok', 'sure', 'confirm', 'confirmed', 'go ahead', 'please confirm', 'ဟုတ်ကဲ့', 'အတည်ပြုပါ', 'ဆက်လုပ်ပါ'])
        || str_contains($normalized, 'confirm') || str_contains($normalized, 'comfirm'));
    $isCancel = $wordCount <= 5 && ($startsWithWord(['no', 'cancel', 'never mind', 'forget it', 'stop', 'မလုပ်တော့ဘူး', 'မလုပ်ဘူး'])
        || str_contains($normalized, 'cancel'));

    if (($isConfirm || $isCancel) && ! empty($request->session()->get('leave_action_draft'))) {
        $actions = new LeaveActions;
        ToolLog::reset();

        $json = $isConfirm
            ? ToolLog::run('confirm_leave_action', $user, ['confirmed' => true], fn () => $actions->confirmStagedAction($user))
            : ToolLog::run('cancel_leave_action', $user, [], fn () => $actions->cancelStagedAction($user));

        $decoded = json_decode($json, true);
        $result = $decoded['result'] ?? $decoded;
        $myanmar = preg_match('/[\x{1000}-\x{109F}]/u', $message) === 1;

        if (isset($result['error'])) {
            $answer = ($myanmar ? 'မလုပ်နိုင်ပါ: ' : "I couldn't do that: ").$result['error'];
        } elseif ($isCancel) {
            $answer = ($result['status'] ?? null) === 'cancelled'
                ? ($myanmar ? 'ပယ်ဖျက်ပြီးပါပြီ။' : 'Cancelled — nothing was submitted.')
                : ($myanmar ? 'ပယ်ဖျက်ရန် စောင့်နေသည့်အရာ မရှိပါ။' : 'There was nothing waiting to cancel.');
        } elseif ($myanmar) {
            $statusMyanmar = ['pending' => 'စောင့်ဆိုင်းနေသည်', 'approved' => 'အတည်ပြုပြီး', 'rejected' => 'ပယ်ချပြီး'][$result['status']] ?? $result['status'];
            $who = isset($result['employee']) ? $result['employee'].'၏ ' : 'သင့် ';
            $answer = "{$who}{$result['leave_type']} ({$result['from']} မှ {$result['to']}, {$result['days']} ရက်) — အခြေအနေ: {$statusMyanmar}။";
        } else {
            $who = isset($result['employee']) ? $result['employee'].' — ' : 'Your ';
            $daysText = (int) $result['days'] === 1 ? '1 day' : $result['days'].' days';
            $answer = "{$who}{$result['leave_type']} ({$result['from']} to {$result['to']}, {$daysText}) is now {$result['status']}.";
        }

        return response()->json(['answer' => $answer, 'tools' => ToolLog::$calls]);
    }

    $ask = fn () => (string) LeaveAssistant::make(user: $user)
        ->prompt($message, provider: config('ai.agent.provider'), model: config('ai.agent.model'));

    // Retry once on any provider error (for example a garbled tool name,
    // rejected before anything was executed), and up to twice more after
    // a 60s wait when the provider rate-limits us: a single chat turn makes
    // several provider round-trips when tools run, which exhausts free-tier
    // tokens-per-minute quickly. A confirmed write cannot happen twice:
    // confirming consumes the staged draft.
    $attempt = 0;
    while (true) {
        ToolLog::reset();

        try {
            $answer = $ask();
            break;
        } catch (Throwable $e) {
            report($e);
            $attempt++;

            $rateLimited = $e instanceof RateLimitedException;
            if ($attempt >= 3 || ($attempt >= 2 && ! $rateLimited)) {
                return response()->json(['error' => 'The assistant is currently unavailable. Please try again shortly.', 'tools' => ToolLog::$calls], 500);
            }

            if ($rateLimited) {
                sleep(60);
            }
        }
    }

    return response()->json(['answer' => $answer, 'tools' => ToolLog::$calls]);
});

// Policy portal (HR only, own company only)
Route::get('/policies', [PolicyPortalController::class, 'index']);
Route::post('/policies', [PolicyPortalController::class, 'store']);
Route::get('/policies/{id}', [PolicyPortalController::class, 'review'])->whereNumber('id');
Route::post('/policies/{id}/approve', [PolicyPortalController::class, 'approve'])->whereNumber('id');
Route::post('/policies/{id}/delete', [PolicyPortalController::class, 'delete'])->whereNumber('id');
