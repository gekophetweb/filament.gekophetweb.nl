<?php

namespace App\Http\Controllers\Api\Share;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureShareGuest;
use App\Models\ShareGuest;
use App\Notifications\PrintRequesterCode;
use App\Support\GuestAccess;
use App\Support\RequesterCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Signing in from the app with an emailed code. As on the share page, a code only goes to an email the owner
 * allows, and the answer is the same either way. The app has no session, so the code waits in the cache under
 * a random challenge that the app sends back with the code.
 */
class EmailCodeController extends Controller
{
    public function send(Request $request, string $token): JsonResponse
    {
        $owner = EnsureShareGuest::owner($token);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255'],
        ]);
        $email = Str::lower($data['email']);
        $code = $owner->allowsPrintRequestsFrom($email) ? RequesterCode::generate() : null;
        $challenge = Str::random(40);
        $pending = [...RequesterCode::pending($email, $data['name'], $code), 'user_id' => $owner->id];

        Cache::put(self::key($challenge), $pending, now()->addMinutes(RequesterCode::MINUTES));

        if ($code !== null) {
            Notification::route('mail', [$email => $data['name']])->notify(new PrintRequesterCode($code, $owner->name));
        }

        return response()->json([
            'challenge' => $challenge,
            'expires_at' => now()->setTimestamp($pending['expires_at'])->toIso8601String(),
        ], 202);
    }

    public function verify(Request $request, string $token): JsonResponse
    {
        $owner = EnsureShareGuest::owner($token);
        $data = $request->validate([
            'challenge' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:20'],
            'device_name' => ['required', 'string', 'max:60'],
        ]);
        $key = self::key($data['challenge']);
        $pending = Cache::get($key);
        // A challenge from another owner's link counts as no challenge at all.
        $pending = is_array($pending) && $pending['user_id'] === $owner->id ? $pending : null;

        $result = RequesterCode::check($pending, $data['code']);

        if ($result === 'expired') {
            Cache::forget($key);

            throw ValidationException::withMessages(['code' => 'That code has expired. Ask for a new one.']);
        }

        if ($result === 'wrong') {
            Cache::put($key, [...$pending, 'attempts' => $pending['attempts'] + 1], now()->setTimestamp($pending['expires_at']));

            throw ValidationException::withMessages(['code' => 'That code is not right. Check the email and try again.']);
        }

        Cache::forget($key);
        $guest = ShareGuest::for($owner, $pending['email'], $pending['name']);

        return response()->json([
            'token' => $guest->issueToken($data['device_name']),
            'guest' => ['name' => $guest->name, 'email' => $guest->email],
            'access' => GuestAccess::of($owner, $guest->email)['access'],
        ], 201);
    }

    private static function key(string $challenge): string
    {
        return 'share-code:'.hash('sha256', $challenge);
    }
}
