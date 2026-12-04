<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveIdentity
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user || !$user->canUseSso()) {
            return response()->json(['error' => 'access_denied'], 403, ['Cache-Control' => 'no-store']);
        }

        return $next($request);
    }
}
