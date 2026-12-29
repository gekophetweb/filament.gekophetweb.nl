<?php

namespace App\Actions;

use App\Models\PrintRequest;
use App\Models\PrintRequestMessage;
use App\Notifications\PrintRequestReplied;
use Illuminate\Support\Facades\Notification;

/**
 * The owner writes in the chat on a print request; used by the inbox and the API.
 */
class ReplyToPrintRequest
{
    /**
     * @return array{0: PrintRequestMessage, 1: ?string} The message, and the address it was emailed to: null without an
     *                                                   email address, or while an earlier emailed message is still unread.
     */
    public function handle(PrintRequest $printRequest, string $body): array
    {
        $message = $printRequest->addMessage($body, fromOwner: true);

        if (! $printRequest->requester_email || ! $printRequest->claimRequesterEmail()) {
            return [$message, null];
        }

        Notification::route('mail', [$printRequest->requester_email => $printRequest->requester_name])
            ->notify(new PrintRequestReplied($printRequest, (string) $message->body));

        return [$message, $printRequest->requester_email];
    }
}
