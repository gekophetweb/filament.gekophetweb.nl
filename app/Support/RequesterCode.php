<?php

namespace App\Support;

/**
 * The emailed sign-in code for share link requesters, shared by the share page (kept in the session)
 * and the guest API (kept in the cache). Codes only exist for emails the owner allows.
 */
final class RequesterCode
{
    public const LENGTH = 6;

    public const MINUTES = 15;

    public const MAX_ATTEMPTS = 5;

    public static function generate(): string
    {
        return str_pad((string) random_int(0, 10 ** self::LENGTH - 1), self::LENGTH, '0', STR_PAD_LEFT);
    }

    public static function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    /**
     * What is kept while the code waits to be typed in. For an email the owner does not allow there is no hash,
     * so nothing typed in can match.
     *
     * @return array{email: string, name: string, hash: ?string, expires_at: int, attempts: int}
     */
    public static function pending(string $email, string $name, ?string $code): array
    {
        return [
            'email' => $email,
            'name' => $name,
            'hash' => $code !== null ? self::hash($code) : null,
            'expires_at' => now()->addMinutes(self::MINUTES)->getTimestamp(),
            'attempts' => 0,
        ];
    }

    /**
     * Whether the typed-in code matches: "expired" (also after too many attempts or with nothing pending),
     * "wrong", or "ok". Anything but digits in the input is ignored.
     *
     * @param  array{hash: ?string, expires_at: int, attempts: int}|null  $pending
     * @return 'expired'|'wrong'|'ok'
     */
    public static function check(?array $pending, mixed $input): string
    {
        if ($pending === null || $pending['expires_at'] < now()->getTimestamp() || $pending['attempts'] >= self::MAX_ATTEMPTS) {
            return 'expired';
        }

        $code = (string) preg_replace('/\D/', '', (string) $input);

        return $pending['hash'] !== null && hash_equals($pending['hash'], self::hash($code)) ? 'ok' : 'wrong';
    }
}
