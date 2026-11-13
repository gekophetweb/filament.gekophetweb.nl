<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The one-time code that carries an SSO sign-in from the browser back into the app: the browser hands it
 * to the app in the redirect, and the app trades it for a guest token. It works once, for two minutes,
 * only on the share link it was made for, and only with the PKCE code_verifier of the app that started
 * the sign-in, so another app that registers the same URL scheme and catches the redirect gets nothing.
 */
final class GuestExchangeCode
{
    public const MINUTES = 2;

    /**
     * A PKCE S256 code_challenge: base64url of a SHA-256 hash, without padding.
     */
    public static function isChallenge(mixed $challenge): bool
    {
        return is_string($challenge) && preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge) === 1;
    }

    public static function issue(User $owner, string $email, string $name, string $challenge): string
    {
        $code = Str::random(40);
        Cache::put(self::key($code), [
            'user_id' => $owner->id,
            'email' => Str::lower($email),
            'name' => $name,
            'challenge' => $challenge,
        ], now()->addMinutes(self::MINUTES));

        return $code;
    }

    /**
     * The signed-in email and name, or null when the code is unknown, used, expired, for another owner,
     * or the verifier does not match. A wrong verifier uses the code up: whoever sent it is not the app.
     *
     * @return array{email: string, name: string}|null
     */
    public static function redeem(User $owner, string $code, string $verifier): ?array
    {
        $stored = Cache::get(self::key($code));

        if (! is_array($stored) || $stored['user_id'] !== $owner->id) {
            return null;
        }

        // Used up only once it matched the link, so trying it on another link does not burn it. Redis reports
        // whether the key was still there, so of two requests racing with one code only one gets a token.
        if (! Cache::forget(self::key($code))) {
            return null;
        }

        if (! hash_equals($stored['challenge'], self::challengeFor($verifier))) {
            return null;
        }

        return ['email' => $stored['email'], 'name' => $stored['name']];
    }

    /** The S256 code_challenge for a code_verifier. */
    public static function challengeFor(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    private static function key(string $code): string
    {
        return 'share-sso:'.hash('sha256', $code);
    }
}
