<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ExtendTimeLimit
{
    public function handle(Request $request, Closure $next, int|string $seconds = 300): Response
    {
        @set_time_limit((int) $seconds);

        return $next($request);
    }
}