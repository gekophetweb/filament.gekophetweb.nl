<?php

namespace App\Actions;

use App\Models\Suggestion;
use App\Models\User;
use App\Notifications\SuggestionReceived;
use Illuminate\Support\Str;

/**
 * An allowed requester sends the owner an idea or feedback, from the share page or the app.
 */
class SubmitSuggestion
{
    public function handle(User $owner, string $email, string $name, string $body): Suggestion
    {
        $suggestion = new Suggestion([
            'requester_name' => $name ?: $email,
            'requester_email' => Str::lower($email),
            'body' => trim($body),
        ]);
        $suggestion->user()->associate($owner)->save();

        if ($owner->emails_print_requests && $owner->email && $suggestion->claimOwnerEmail()) {
            $owner->notify(new SuggestionReceived($suggestion));
        }

        return $suggestion;
    }
}
