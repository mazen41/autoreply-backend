<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// This app is API-only (no session-based web auth). Laravel's default
// Authenticate middleware falls back to redirecting unauthenticated
// requests to a route named "login" when the request doesn't look like
// it's expecting JSON. Since we never built a "login" web route, that
// redirect attempt itself crashed with "Route [login] not defined."
// Registering this name here just makes that fallback return a clean
// 401 instead of a 500.
Route::get('/login', function () {
    return response()->json(['message' => 'Unauthenticated.'], 401);
})->name('login');

// Universal JS tracker served at root
Route::get('/tracker.js', [\App\Http\Controllers\Api\VisitorTrackingController::class, 'serveTracker']);

// Worker health. Returns details only with the HEALTH_TOKEN header; otherwise just a status.
Route::get('/health', function (\Illuminate\Http\Request $request) {
    $token = (string) env('HEALTH_TOKEN', '');
    $authorized = $token !== '' && hash_equals($token, (string) $request->header('X-Health-Token', ''));
    if (!$authorized) {
        return response()->json(['status' => 'ok']);
    }

    $hashFile = storage_path('app/build-hash.txt');
    $queueDepth = \Illuminate\Support\Facades\DB::table('jobs')->count();
    $failedJobs = \Illuminate\Support\Facades\DB::table('failed_jobs')->count();
    $oldestPending = \Illuminate\Support\Facades\DB::table('jobs')->min('created_at');

    return response()->json([
        'status' => $failedJobs > 0 || $queueDepth > 1000 ? 'degraded' : 'ok',
        'git_hash' => is_file($hashFile) ? trim((string) file_get_contents($hashFile)) : 'unknown',
        'queue_depth' => $queueDepth,
        'oldest_pending_job_at' => $oldestPending ? date('c', (int) $oldestPending) : null,
        'failed_jobs' => $failedJobs,
        'last_processed_job_at' => \Illuminate\Support\Facades\Cache::get('queue:last_processed_at'),
    ]);
});
