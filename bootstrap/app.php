<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [\App\Http\Middleware\UseRussianLocale::class, \App\Http\Middleware\SearchIndexing::class]);
        $middleware->replace(\Illuminate\Http\Middleware\TrustProxies::class,
            \App\Http\Middleware\TrustProxies::class);
        $middleware->trustHosts(at: fn () => [
            '^'.preg_quote(parse_url(config('app.url'), PHP_URL_HOST) ?: 'localhost', '/').'$',
        ], subdomains: false);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['token', 'password', 'password_confirmation', 'current_password']);
        $exceptions->render(function (\Illuminate\Contracts\Cache\LockTimeoutException $error, \Illuminate\Http\Request $request) {
            if($request->is('admin/assistant*')) return response()->json(['message'=>'Предыдущий запрос ещё выполняется. Подождите немного и повторите отправку.'],409);
        });
    })->create();
