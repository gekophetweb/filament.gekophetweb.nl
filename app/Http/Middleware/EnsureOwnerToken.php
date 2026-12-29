<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Owner endpoints only take tokens of users. A share link guest's token answers 401 here, the same as no token,
 * so it cannot reach spools, the catalog or the inbox. A user who is not an owner answers 403.
 */
class EnsureOwnerToken
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user() instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if (! $request->user()->isOwner()) {
            return response()->json(['message' => 'This account can only send print requests and suggestions.'], 403);
        }

        return $next($request);
    }
}
