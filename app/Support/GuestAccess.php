<?php

namespace App\Support;

use App\Enums\AccessRequestStatus;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Where someone signed in on a share link stands with the owner, as the share page tells them
 * (resources/views/share/requester-access.blade.php).
 */
final class GuestAccess
{
    /**
     * "allowed" when on the requester list; otherwise "pending" while an access request waits,
     * "declined" once the owner answered one (declined, or approved and later taken off the list), or "none".
     *
     * @return array{access: 'allowed'|'pending'|'declined'|'none', access_requested_at: ?string}
     */
    public static function of(User $owner, string $email): array
    {
        $accessRequest = $owner->accessRequests()->where('email', Str::lower($email))->first();
        $access = match (true) {
            $owner->allowsPrintRequestsFrom($email) => 'allowed',
            $accessRequest === null => 'none',
            $accessRequest->status === AccessRequestStatus::Pending => 'pending',
            default => 'declined',
        };

        return ['access' => $access, 'access_requested_at' => $accessRequest?->created_at?->toIso8601String()];
    }
}
