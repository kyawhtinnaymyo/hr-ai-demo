<?php

use App\Ai\Agents\LeaveAssistant;
use App\Ai\ToolLog;
use App\Http\Controllers\PolicyPortalController;
use App\Models\User;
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
