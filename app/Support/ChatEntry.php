<?php

namespace App\Support;

use App\Models\PrintRequestFile;
use Illuminate\Support\Carbon;

/**
 * One bubble in the chat on a suggestion or print request: what it was sent with, or a message after that.
 */
final readonly class ChatEntry
{
    public function __construct(
        public string $key,
        public bool $fromOwner,
        public ?string $body,
        public Carbon $sentAt,
        public ?PrintRequestFile $file = null,
    ) {}
}
