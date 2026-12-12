<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->trimStrings(except: ['community', 'write_community', 'cli_username', 'cli_password']);
        $middleware->web(append: [Inertia\Middleware::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['password', 'password_confirmation', 'current_password', 'community', 'write_community', 'cli_username', 'cli_password']);
        $exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->respond(function (Response $response) {
            if (! request()->is('api/*') || $response->getStatusCode() < 400) {
                return $response;
            }
            $status = $response->getStatusCode();
            $title = Response::$statusTexts[$status] ?? 'Error';
            $code = Str::upper(Str::snake($title));
            $id = (string) Str::uuid();
            $problem = response()->json([
                'type' => 'urn:kvnms:problem:'.strtolower($code), 'title' => $title,
                'code' => $code, 'status' => $status, 'request_id' => $id,
                'retryable' => in_array($status, [429, 503, 504], true),
            ], $status, ['Content-Type' => 'application/problem+json', 'X-Request-ID' => $id, 'Cache-Control' => 'no-store']);
            foreach (['Retry-After', 'Allow', 'WWW-Authenticate'] as $header) {
                if ($response->headers->has($header)) {
                    $problem->headers->set($header, $response->headers->get($header));
                }
            }

            return $problem;
        });
    })->create();
