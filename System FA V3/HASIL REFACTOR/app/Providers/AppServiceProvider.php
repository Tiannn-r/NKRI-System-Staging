<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\DB;
use App\Models\SlowQueryLog;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Realtime Slow Query & Lag Monitor (Threshold: 500ms)
        // Guarded against re-entrancy & deferred until after HTTP response (T-01)
        DB::listen(function ($query) {
            static $isCapturing = false;
            if ($isCapturing || $query->time <= 500) {
                return;
            }

            $sqlLower = strtolower($query->sql);
            if (
                str_contains($sqlLower, 'slow_query_logs') ||
                str_contains($sqlLower, 'system_error_logs') ||
                str_contains($sqlLower, '`sessions`') ||
                str_contains($sqlLower, 'from sessions')
            ) {
                return;
            }

            $isCapturing = true;
            try {
                if (count(app()->bound('deferred_slow_queries') ? app('deferred_slow_queries') : []) >= 5) {
                    return;
                }

                $req = request();
                $entry = [
                    'sql_query' => $query->sql,
                    'bindings' => json_encode($query->bindings),
                    'duration_ms' => $query->time,
                    'endpoint' => $req ? $req->path() : 'cli',
                    'method' => $req ? $req->method() : 'CLI',
                    'username' => auth()->check() ? (auth()->user()?->username ?? 'unauthenticated') : 'unauthenticated',
                    'ip_address' => $req ? $req->ip() : '127.0.0.1',
                ];

                $alreadyRegistered = app()->bound('deferred_slow_queries_registered');
                $bucket = app()->bound('deferred_slow_queries') ? app('deferred_slow_queries') : [];
                $bucket[] = $entry;
                app()->instance('deferred_slow_queries', $bucket);

                if (!$alreadyRegistered) {
                    app()->instance('deferred_slow_queries_registered', true);
                    app()->terminating(function () {
                        $items = app()->bound('deferred_slow_queries') ? app('deferred_slow_queries') : [];
                        foreach ($items as $item) {
                            try {
                                SlowQueryLog::create($item);
                            } catch (\Throwable $e) {
                                // Ignore logging errors during shutdown/migration
                            }
                        }
                    });
                }
            } catch (\Throwable $e) {
                // Suppress listener errors
            } finally {
                $isCapturing = false;
            }
        });
    }
}
