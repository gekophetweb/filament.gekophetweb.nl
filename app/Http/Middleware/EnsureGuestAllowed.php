<?php

namespace App\Http\Middleware;

use App\Models\ShareGuest;
use App\Models\User;
use App\Support\GuestAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sending and reading requests and suggestions needs a guest on the owner's requester list, checked on every call,
 * so taking someone off the list works at once. Runs after {@see EnsureShareGuest}.
 */
class EnsureGuestAllowed
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User $owner */
        $owner = $request->attributes->get('shareOwner');
        /** @var ShareGuest $guest */
        $guest = $request->user();

        if (! $owner->allowsPrintRequestsFrom($guest->email)) {
            return response()->json([
                'message' => "{$owner->name} does not take requests from {$guest->email}.",
                ...GuestAccess::of($owner, $guest->email),
            ], 403);
        }

        return $next($request);
    }
}
