<?php

namespace App\Http\Controllers\Api\Share;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureShareGuest;
use App\Models\ShareGuest;
use App\Support\GuestAccess;
use App\Support\GuestExchangeCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The last step of an SSO sign-in from the app: the one-time code from the redirect back into the app
 * becomes a guest token. Unlike the emailed code, this also works for people not on the list yet,
 * so they can ask for access.
 */
class SsoExchangeController extends Controller
{
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $owner = EnsureShareGuest::owner($token);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:100'],
            // PKCE (RFC 7636): the secret whose SHA-256 the app sent as code_challenge when it started.
            'code_verifier' => ['required', 'string', 'min:43', 'max:128'],
            'device_name' => ['required', 'string', 'max:60'],
        ]);

        $signedIn = GuestExchangeCode::redeem($owner, $data['code'], $data['code_verifier']);

        if ($signedIn === null) {
            throw ValidationException::withMessages(['code' => 'That sign-in has expired. Please sign in again.']);
        }

        $guest = ShareGuest::for($owner, $signedIn['email'], $signedIn['name']);

        return response()->json([
            'token' => $guest->issueToken($data['device_name']),
            'guest' => ['name' => $guest->name, 'email' => $guest->email],
            'access' => GuestAccess::of($owner, $guest->email)['access'],
        ], 201);
    }
}
