<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'customer' => \App\Http\Middleware\EnsureCustomer::class,
            'admin' => \App\Http\Middleware\EnsureAdmin::class,
            'central' => \App\Http\Middleware\EnsureCentralAdmin::class,
            'own.branch' => \App\Http\Middleware\EnsureOwnBranch::class,
            'optional.customer' => \App\Http\Middleware\ResolveOptionalCustomer::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Laravel's default JSON exception rendering includes exception/file/
        // trace keys whenever APP_DEBUG=true — that leaks internal file paths
        // and stack traces to any API consumer, not just local dev tooling.
        // Force a clean {message} body for every JSON error response instead,
        // regardless of debug mode; the full trace still lands in
        // storage/logs/laravel.log via Laravel's normal exception logging.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            if ($e instanceof ValidationException) {
                return null; // already renders a clean {message, errors} body
            }

            if ($e instanceof HttpResponseException) {
                return null; // carries its own finished response
            }

            $status = match (true) {
                $e instanceof AuthenticationException => 401,
                $e instanceof ModelNotFoundException => 404,
                $e instanceof HttpExceptionInterface => $e->getStatusCode(),
                default => 500,
            };

            $message = $status === 500 && ! config('app.debug')
                ? 'Terjadi kesalahan pada server.'
                : ($e->getMessage() ?: 'Terjadi kesalahan.');

            // Keeps headers such as Retry-After on 429.
            $headers = $e instanceof HttpExceptionInterface ? $e->getHeaders() : [];

            return response()->json(['message' => $message], $status, $headers);
        });
    })->create();
