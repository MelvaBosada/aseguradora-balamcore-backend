<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'permiso' => \App\Http\Middleware\CheckPermiso::class,
            'plan' => \App\Http\Middleware\CheckPlan::class,
            'suscripcion.vigente' => \App\Http\Middleware\EnsureSuscripcionVigente::class,
            'api.key.externa' => \App\Http\Middleware\ApiKeyExterna::class,
        ]);

        $middleware->redirectGuestsTo(
            fn ($request) => $request->expectsJson() ? null : '/'
        );
    })

    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
