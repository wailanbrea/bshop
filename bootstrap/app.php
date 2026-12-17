<?php

use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\NoIndexResponse;
use App\Http\Middleware\ResolveStore;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_FOR);
        $middleware->append(NoIndexResponse::class);
        $middleware->statefulApi();
        $middleware->validateCsrfTokens(except: ['webhooks/whatsapp', 'webhooks/easypost', 'webhooks/plaid']);
        $middleware->alias([
            'auth.session' => AuthenticateSession::class,
            'active' => EnsureActiveUser::class,
            'store' => ResolveStore::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('api/*') || $request->expectsJson());
    })->create();
