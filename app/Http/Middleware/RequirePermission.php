<?php

namespace App\Http\Middleware;

use App\Exceptions\BusinessRuleException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Usage dans les routes : RequirePermission::class . ':users.manage' (plusieurs droits séparés par des virgules : l'un suffit). */
class RequirePermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();

        $allowed = $user
            && $user->isActive()
            && collect($permissions)->contains(fn (string $p) => $user->hasPermission($p));

        if (! $allowed) {
            throw BusinessRuleException::make('forbidden', 'Action non autorisée.', [], 403);
        }

        return $next($request);
    }
}