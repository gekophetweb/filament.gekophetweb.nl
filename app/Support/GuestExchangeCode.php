<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The one-time code that carries an SSO sign-in from the browser back into the app: the browser hands it
 * to the app in the redirect, and the app trades it for a guest token. It works once, for two minutes,
 * and only on the share link it was made for.
 */
final class GuestExchangeCode
{
    public const MINUTES = 2;

    public static function issue(User $owner, string $email, string $name): string
    {
        $code = Str::random(40);
        Cache::put(self::key($code), ['user_id' => $owner->id, 'email' => Str::lower($email), 'name' => $name], now()->addMinutes(self::MINUTES));

        return $code;
    }

    /**
     * The signed-in email and name, or null when the code is unknown, used, expired or for another owner.
     *
     * @return array{email: string, name: string}|null
     */
    public static function redeem(User $owner, string $code): ?array
    {
        $stored = Cache::get(self::key($code));

        if (! is_array($stored) || $stored['user_id'] !== $owner->id) {
            return null;
        }

        // Used up only once it matched, so trying it on another link does not burn it. Redis reports whether
        // the key was still there, so of two requests racing with one code only one gets a token.
        if (! Cache::forget(self::key($code))) {
            return null;
        }

        return ['email' => $stored['email'], 'name' => $stored['name']];
    }

    private static function key(string $code): string
    {
        return 'share-sso:'.hash('sha256', $code);
    }
}
