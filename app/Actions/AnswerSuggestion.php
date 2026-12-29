<?php

namespace App\Actions;

use App\Models\Suggestion;
use App\Models\SuggestionMessage;
use App\Models\User;
use App\Notifications\SuggestionReceived;

/**
 * The requester answers in the conversation on one of their own suggestions, from the share page or the app.
 */
class AnswerSuggestion
{
    public function handle(User $owner, Suggestion $suggestion, string $body): SuggestionMessage
    {
        $answer = $suggestion->addMessage($body, fromOwner: false);

        if ($owner->emails_print_requests && $owner->email && $suggestion->claimOwnerEmail()) {
            $owner->notify(new SuggestionReceived($suggestion, $answer));
        }

        return $answer;
    }
}
