<?php

namespace App\Notifications;

use App\Models\PrintRequest;
use App\Models\PrintRequestMessage;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Support\Str;

/**
 * Tells the owner that the requester wrote in the chat on their print request, or sent an updated file.
 * Follows the same email on/off setting as new print requests.
 */
#[DeleteWhenMissingModels]
class PrintRequestAnswered extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public PrintRequest $printRequest, public PrintRequestMessage $answer)
    {
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(User $notifiable, string $channel): bool
    {
        return $notifiable->emails_print_requests;
    }

    public function toMail(User $notifiable): MailMessage
    {
        $name = $this->printRequest->requester_name;
        $file = $this->answer->file;
        $title = $file ? "{$name} sent an updated file for their print request" : "{$name} wrote about their print request";

        $message = (new MailMessage)->subject($title)->greeting($title);

        if ($file) {
            $message->line("New file: {$file->original_name}");
        }
        if ($this->answer->body !== null) {
            $message->line(Str::limit($this->answer->body, 1000));
        }
        if ($this->printRequest->requester_email) {
            $message->replyTo($this->printRequest->requester_email, $name);
        }

        return $message
            ->action('Open the chat', route('print-requests', ['request' => $this->printRequest->uuid]))
            ->line('Turn these emails off on the Print requests page.');
    }
}
