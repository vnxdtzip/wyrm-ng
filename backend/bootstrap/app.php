<?php

use App\Http\Middleware\AuthenticateDevice;
use App\Http\Middleware\ClientAuth;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\EnsureUserIsActive;
use App\Services\Proxy\ProxyAccountStateException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'device.auth' => AuthenticateDevice::class,
            'client.auth' => ClientAuth::class,
            'role' => EnsureUserHasRole::class,
            'active' => EnsureUserIsActive::class,
        ]);

        // The client portal API authenticates with a UUID bearer token (not a
        // session cookie), so it needs no CSRF token.
        $middleware->validateCsrfTokens(except: ['api/v1/client/*']);

        // The device's public IP is taken from the request source address.
        // Behind a reverse proxy (nginx, load balancer), list its address in
        // TRUSTED_PROXIES so X-Forwarded-For is honoured — and only then.
        $trusted = env('TRUSTED_PROXIES');
        if (is_string($trusted) && $trusted !== '') {
            $middleware->trustProxies(at: $trusted === '*' ? '*' : array_map('trim', explode(',', $trusted)));
        }

        // The web panel (same site) authenticates with the session cookie + CSRF;
        // other API clients keep using bearer tokens.
        $middleware->statefulApi();

        // API clients get a JSON 401 instead of a redirect to a login page.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(fn (ProxyAccountStateException $e) => response()->json(['message' => $e->getMessage()], 409));
    })->create();
