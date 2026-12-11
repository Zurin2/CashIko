<?php

use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureBusinessExists;
use App\Http\Middleware\EnsureStaffSection;
use App\Http\Middleware\EnsureSuperadmin;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Vercel terminates TLS and forwards the request; without this every
        // generated URL is http:// and secure cookies are dropped.
        $middleware->trustProxies(at: '*');

        $middleware->web(append: [
            SetLocale::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'business' => EnsureBusinessExists::class,
            'admin' => EnsureAdmin::class,
            'staff.section' => EnsureStaffSection::class,
            'superadmin' => EnsureSuperadmin::class,
        ]);

        // PayMongo posts server-to-server; there is no browser session or token.
        $middleware->validateCsrfTokens(except: ['webhooks/*']);
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
