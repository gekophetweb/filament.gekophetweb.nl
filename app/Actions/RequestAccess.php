<?php

namespace App\Actions;

use App\Enums\AccessRequestStatus;
use App\Models\AccessRequest;
use App\Models\User;
use App\Notifications\AccessRequested;
use Illuminate\Support\Str;

/**
 * Someone signed in on a share link but not on the owner's requester list asks to be added, from the share page or the app.
 * One request per email: asking again while it is pending changes nothing, and a declined one stays declined.
 */
class RequestAccess
{
    /**
     * The new access request, or null when the email is already allowed or already asked.
     */
    public function handle(User $owner, string $email, string $name, ?string $message): ?AccessRequest
    {
        $email = Str::lower($email);

        if ($owner->allowsPrintRequestsFrom($email) || $owner->accessRequests()->where('email', $email)->exists()) {
            return null;
        }

        $accessRequest = new AccessRequest([
            'email' => $email,
            'name' => Str::limit($name ?: $email, 100, ''),
            'message' => filled($message) ? trim($message) : null,
        ]);
        $accessRequest->status = AccessRequestStatus::Pending;
        $accessRequest->user()->associate($owner)->save();

        if ($owner->emails_print_requests && $owner->email) {
            $owner->notify(new AccessRequested($accessRequest));
        }

        return $accessRequest;
    }
}
