<?php

namespace App\Http\Middleware;

use App\Models\ShareGuest;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guest share API routes: the share link must take requests (404 otherwise, as on the web), and the token
 * must be a guest's for exactly this link (401 otherwise, also after the owner made a new link).
 * The link's owner is put on the request as the "shareOwner" attribute.
 */
class EnsureShareGuest
{
    public function handle(Request $request, Closure $next): Response
    {
        $owner = self::owner((string) $request->route('token'));
        $guest = $request->user();

        if (! $guest instanceof ShareGuest
            || (int) $guest->user_id !== (int) $owner->id
            || ! hash_equals($guest->share_token_hash, ShareGuest::hashShareToken((string) $owner->share_token))) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $request->attributes->set('shareOwner', $owner);

        return $next($request);
    }

    /**
     * The owner of a share link that takes requests; 404 for any other token.
     */
    public static function owner(string $token): User
    {
        $owner = User::where('share_token', $token)->firstOrFail();
        abort_unless($owner->takesPrintRequests(), 404);

        return $owner;
    }
}
