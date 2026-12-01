<?php

use App\Http\Middleware\AssignCorrelationId;
use App\Http\Middleware\ForceJsonResponse;
use App\Modules\Identity\Http\Middleware\EnsureActiveAccount;
use App\Modules\UserManagement\Http\Middleware\EnsureProfileCompletion;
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
    $middleware->trustProxies(
        at: '*',
        headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO
    );

    $middleware->statefulApi();
    $middleware->prepend(ForceJsonResponse::class);
    $middleware->redirectGuestsTo(fn (Request $request): string => route('identity.login'));

    $middleware->append(AssignCorrelationId::class);

    $middleware->throttleApi('api');
    $middleware->alias([
        'account.active' => EnsureActiveAccount::class,
        'profile.complete' => EnsureProfileCompletion::class,
    ]);
})
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
