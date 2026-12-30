<?php

@ini_set('memory_limit', '512M');

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Disable CSRF for API endpoints when consumed by external clients/tablets
        $middleware->preventRequestForgery(except: [
            'api/*',
        ]);

        // T-15: Auto-reset badge cache immediately on successful API write requests (0s stale)
        $middleware->api(append: [
            \App\Http\Middleware\InvalidateBadgeCacheOnWrite::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Log all uncaught exceptions to SystemErrorLog with re-entrancy guard & file log fallback (T-01)
        $exceptions->reportable(function (Throwable $e) {
            static $isLoggingException = false;
            if ($isLoggingException) {
                return;
            }
            $isLoggingException = true;
            try {
                if (class_exists(\App\Models\SystemErrorLog::class)) {
                    \App\Models\SystemErrorLog::create([
                        'level' => 'ERROR',
                        'message' => $e->getMessage(),
                        'file' => $e->getFile(),
                        'line' => $e->getLine(),
                        'trace' => substr($e->getTraceAsString(), 0, 5000),
                        'endpoint' => request()->path(),
                        'method' => request()->method(),
                        'username' => auth()->check() ? (auth()->user()?->username ?? 'unauthenticated') : 'unauthenticated',
                        'ip_address' => request()->ip(),
                    ]);
                }
            } catch (\Throwable $loggingError) {
                // Fallback to file log if database connection is failing
                @error_log('[SystemErrorLog DB fallback] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            } finally {
                $isLoggingException = false;
            }
        });
    })->create();
