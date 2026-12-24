<?php

use App\Exceptions\BusinessRuleException;
use App\Http\Middleware\EnsureAccountIsUsable;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

$wantsJson = fn (Request $request): bool => $request->is('api/*') || $request->is('voix/*') || $request->expectsJson();

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Derrière nginx et le tunnel Cloudflare : le schéma (https) et l'adresse du client viennent des en-têtes X-Forwarded-*
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );

        $middleware->alias([
            'account.usable' => EnsureAccountIsUsable::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) use ($wantsJson): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request, Throwable $e) => $wantsJson($request));

        $exceptions->render(function (BusinessRuleException $e, Request $request) use ($wantsJson) {
            if ($wantsJson($request)) {
                return response()->json([
                    'error' => $e->errorCode,
                    'message' => $e->getMessage(),
                    'context' => $e->context,
                ], $e->status);
            }

            return back()->withInput()->with('error', $e->getMessage());
        });

        $exceptions->render(function (AccessDeniedHttpException $e, Request $request) use ($wantsJson) {
            if ($wantsJson($request)) {
                return response()->json(['error' => 'forbidden', 'message' => 'Action non autorisée.'], 403);
            }
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) use ($wantsJson) {
            if ($wantsJson($request)) {
                return response()->json(['error' => 'not_found', 'message' => 'Élément introuvable.'], 404);
            }
        });
    })->create();