<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountIsUsable
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $api = $request->is('api/*') || $request->is('voix/*') || $request->expectsJson();

        if ($user && ! $user->isActive()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($api) {
                return response()->json(['error' => 'account_inactive', 'message' => 'Ce compte n\'est plus actif.'], 401);
            }

            return redirect()->route('login')->withErrors(['login' => 'Ce compte n\'est plus actif.']);
        }

        if ($user && $user->must_change_password && ! $request->routeIs('password.*', 'logout', 'api.me')) {
            if ($api) {
                return response()->json([
                    'error' => 'password_change_required',
                    'message' => 'Vous devez changer votre mot de passe avant de continuer.',
                ], 403);
            }

            return redirect()->route('password.change');
        }

        return $next($request);
    }
}