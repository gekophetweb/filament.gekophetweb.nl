<?php

namespace App\Actions;

use App\Models\Suggestion;
use App\Models\SuggestionMessage;
use App\Notifications\SuggestionReplied;
use Illuminate\Support\Facades\Notification;

/**
 * The owner writes in the chat on a suggestion; used by the inbox and the API.
 */
class ReplyToSuggestion
{
    /**
     * @return array{0: SuggestionMessage, 1: ?string} The message, and the address it was emailed to: null while an
     *                                                 earlier emailed message is still unread.
     */
    public function handle(Suggestion $suggestion, string $body): array
    {
        $message = $suggestion->addMessage($body, fromOwner: true);

        if (! $suggestion->claimRequesterEmail()) {
            return [$message, null];
        }

        Notification::route('mail', [$suggestion->requester_email => $suggestion->requester_name])
            ->notify(new SuggestionReplied($suggestion, $message));

        return [$message, $suggestion->requester_email];
    }
}
