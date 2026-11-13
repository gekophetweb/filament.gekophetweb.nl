<?php

namespace App\Models;

use Database\Factories\ShareGuestFactory;
use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

/**
 * A share link guest signed in through the API, for example from the Android app. Not an account:
 * only the verified email and name, the owner, and which share link it was. A new share link
 * (or no share link) leaves the row behind, and its tokens stop working.
 */
#[Fillable(['email', 'name'])]
class ShareGuest extends Model implements AuthenticatableContract
{
    /** @use HasFactory<ShareGuestFactory> */
    use Authenticatable, HasApiTokens, HasFactory;

    /** The only ability a guest token has. */
    public const ABILITY = 'share:guest';

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * The share token is a secret, so only its hash is kept with the guest.
     */
    public static function hashShareToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The guest for this verified email on the owner's current share link, created or with its name updated.
     */
    public static function for(User $owner, string $email, string $name): self
    {
        $key = [
            'user_id' => $owner->id,
            'email' => Str::lower($email),
            'share_token_hash' => self::hashShareToken((string) $owner->share_token),
        ];
        $guest = self::query()->where($key)->first() ?? (new self)->forceFill($key);
        $guest->name = Str::limit($name ?: Str::lower($email), 100, '');
        $guest->save();

        return $guest;
    }

    /**
     * A new guest token for one device, as plain text. It only has the guest ability and lasts a year.
     */
    public function issueToken(string $deviceName): string
    {
        return $this->createToken(Str::limit($deviceName, 60, ''), [self::ABILITY], now()->addYear())->plainTextToken;
    }
}
