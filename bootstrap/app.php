<?php

use Illuminate\Foundation\Application;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withBroadcasting(
        __DIR__ . '/../routes/channels.php',
        [
            'prefix' => 'api/v1',
            'middleware' => ['api', 'auth:sanctum', 'account.not_pending_deletion'],
        ],
    )
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        commands: __DIR__ . '/../routes/console.php',
        api: __DIR__ . '/../routes/api.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // ── Global middleware (replaces Kernel.php $middleware array) ──────────
        // HandleCors MUST be global so it runs on every request, including
        // OPTIONS preflight requests that arrive before routing is resolved.
        //
        // SetLocale is also global so that FrontendController (web routes) reads
        // the correct ?lang= param when server-rendering og:url meta tags.
        // Without this, Facebook's crawler hits a web route where SetLocale never
        // ran, app()->getLocale() falls back to 'en', and og:url is rendered as
        // ?lang=en even when the shared URL had ?lang=my.
        $middleware->use([
            \Illuminate\Http\Middleware\TrustProxies::class,
            \Illuminate\Http\Middleware\HandleCors::class,
            \App\Http\Middleware\SecurityHeaders::class,
            \App\Http\Middleware\SetLocale::class,
            \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
            \Illuminate\Foundation\Http\Middleware\TrimStrings::class,
            \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
        ]);

        // ── API middleware group ───────────────────────────────────────────────
        // EnsureFrontendRequestsAreStateful is NOT used because Pyonea uses
        // Bearer token auth, not cookie/session Sanctum. Adding it causes CSRF
        // token mismatch on every API login request.
        // SetLocale has been moved to global middleware above — no need to
        // prepend it here again.

        // ── Middleware aliases ─────────────────────────────────────────────────
        $middleware->alias([
            'auth' => \App\Http\Middleware\Authenticate::class,
            'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
            'auth.session' => \Illuminate\Session\Middleware\AuthenticateSession::class,
            'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
            'can' => \Illuminate\Auth\Middleware\Authorize::class,
            'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
            'password.confirm' => \Illuminate\Auth\Middleware\RequirePassword::class,
            'precognitive' => \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
            'signed' => \Illuminate\Routing\Middleware\ValidateSignature::class,
            'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
            'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
            // Sanctum token abilities (Bearer tokens)
            'ability' => \Laravel\Sanctum\Http\Middleware\CheckForAnyAbility::class,
            'abilities' => \Laravel\Sanctum\Http\Middleware\CheckAbilities::class,
            // Spatie Permission
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
            // Subscription plan limits
            'plan.product_limit' => \App\Http\Middleware\CheckPlanProductLimit::class,
            'plan.feature' => \App\Http\Middleware\CheckPlanFeature::class,
            'account.not_pending_deletion' => \App\Http\Middleware\EnsureAccountNotPendingDeletion::class,
            'buyer.email.verified' => \App\Http\Middleware\EnsureBuyerEmailIsVerified::class,
        ]);
    })
    ->withSchedule(function (\Illuminate\Console\Scheduling\Schedule $schedule): void {
        // Schedules are in routes/console.php
    })
    ->booted(function () {
        // ── Named rate limiters ───────────────────────────────────────────
        // These are referenced in routes/api.php as throttle:reviews etc.
        // Must be registered at boot-time, not inside withMiddleware.

        RateLimiter::for('reviews', function ($request) {
            return Limit::perHour(3)
                ->by($request->user()?->id ?: $request->ip())
                ->response(fn() => response()->json([
                    'success' => false,
                    'message' => 'Too many reviews. Please wait before submitting another.',
                ], 429));
        });

        RateLimiter::for('follows', function ($request) {
            return Limit::perMinute(20)
                ->by($request->user()?->id ?: $request->ip())
                ->response(fn() => response()->json([
                    'success' => false,
                    'message' => 'Too many follow actions. Slow down.',
                ], 429));
        });

        RateLimiter::for('checkout', function ($request) {
            return Limit::perMinutes(10, 5)
                ->by($request->user()?->id ?: $request->ip())
                ->response(fn() => response()->json([
                    'success' => false,
                    'message' => 'Too many order attempts. Please wait a moment.',
                ], 429));
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        Integration::handles($exceptions);
    })->create();
