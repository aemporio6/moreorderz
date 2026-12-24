<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Laravel 13: the CSRF check is PreventRequestForgery – a route's withoutMiddleware(ValidateCsrfToken) does not switch it off. The doors that other
        // programs post to (they carry their own key, never the session cookie) are listed here (found 04-12 while building the device link, THE BIG PLAN 2.0).
        $middleware->preventRequestForgery(except: ['api/device/*', 'device/session', 'api/mytool/*', 'print-agent/*', 'share-in', 'wa/inbound', 'agent-log', 'push/act/*']);
        $middleware->appendToGroup('web', \App\Http\Middleware\TrustedDevice::class);      // Phase 9.5 sign in once per device
        $middleware->prependToPriorityList(\Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class, \App\Http\Middleware\TrustedDevice::class);      // … before "auth" looks
        $middleware->append(\App\Http\Middleware\SafeHeaders::class);      // audit 24-12
        $middleware->append(\App\Http\Middleware\CompressJson::class);
        $middleware->append(\App\Http\Middleware\SlowLog::class);      // owner 26-11 'slow': find the slow screens from real use      // owner 26-11 'slow'
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->render(fn (\Throwable $e, Request $request) => \App\Services\ErrorPages::render($e, $request));
    })
    ->withSingletons([\Illuminate\Contracts\Debug\ExceptionHandler::class => \App\Exceptions\Handler::class])      // R-G_CORE-121 command-line errors: short text + id
    ->create();
