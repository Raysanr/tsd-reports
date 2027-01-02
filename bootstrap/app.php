<?php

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
    ->withMiddleware(function (Middleware $middleware): void {
        // Render terminates TLS at its edge and forwards to this container over
        // plain HTTP (see the Dockerfile's comment on the single-container deploy)
        // — without this, Laravel never learns the original request was HTTPS.
        // '*' trusts whatever immediate proxy delivered the request, standard for
        // PaaS platforms (Render/Heroku/Railway) where that hop is always the
        // platform's own edge, never arbitrary internet traffic.
        $middleware->trustProxies(at: '*');

        // Data Management's TSD/Partners switch (App\Support\DataSet): reset
        // on every request, and picked before route-model binding.
        $middleware->prepend(\App\Http\Middleware\ResetDataSet::class);
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\DataManagementDataset::class,
        );

        $middleware->alias([
            'active'    => \App\Http\Middleware\EnsureUserIsActive::class,
            'role'      => \App\Http\Middleware\EnsureUserHasRole::class,
            'last-seen' => \App\Http\Middleware\TrackLastSeen::class,
            'guest-modules' => \App\Http\Middleware\EnsureGuestModuleAccess::class,
            'normal-pages'  => \App\Http\Middleware\EnsureNormalUserPageAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(fn (\Throwable $e) => \App\Support\SystemAlerts::exception($e));
    })->create();
