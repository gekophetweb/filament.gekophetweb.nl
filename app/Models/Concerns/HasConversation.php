<?php

namespace App\Models\Concerns;

use App\Models\PrintRequestMessage;
use App\Models\SuggestionMessage;
use App\Support\ChatEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * The chat between the owner and the requester on a suggestion or print request.
 *
 * `read_at` is the owner's side and `requester_unread` the requester's. Each side gets one email about messages
 * they have not read yet (`owner_emailed`, `requester_emailed`), so a quick exchange does not fill an inbox.
 */
trait HasConversation
{
    /**
     * The messages after what it was sent with, oldest first.
     *
     * @return HasMany<covariant SuggestionMessage|PrintRequestMessage, $this>
     */
    abstract public function messages(): HasMany;

    /**
     * Everything to show in the chat, oldest first, starting with what the requester sent it with.
     *
     * @return Collection<int, ChatEntry>
     */
    abstract public function chatEntries(): Collection;

    public function isUnread(): bool
    {
        return $this->read_at === null;
    }

    public function markRead(): void
    {
        if ($this->isUnread() || $this->owner_emailed) {
            $this->setChatState(['read_at' => $this->read_at ?? now(), 'owner_emailed' => false]);
        }
    }

    public function markUnread(): void
    {
        $this->setChatState(['read_at' => null]);
    }

    public function markReadByRequester(): void
    {
        if ($this->requester_unread || $this->requester_emailed) {
            $this->setChatState(['requester_unread' => false, 'requester_emailed' => false]);
        }
    }

    /** @param  Builder<static>  $query */
    public function scopeUnread(Builder $query): void
    {
        $query->whereNull('read_at');
    }

    /** @param  Builder<static>  $query */
    public function scopeUnreadByRequester(Builder $query, string $email): void
    {
        $query->where('requester_email', strtolower($email))->where('requester_unread', true);
    }

    /**
     * Add a message to the chat. It is unread for the other side; whoever writes has read what came before.
     */
    public function addMessage(?string $body, bool $fromOwner): SuggestionMessage|PrintRequestMessage
    {
        $body = trim((string) $body);
        $message = $this->messages()->create(['from_owner' => $fromOwner, 'body' => $body === '' ? null : $body]);

        $this->setChatState($fromOwner
            ? ['requester_unread' => true, 'read_at' => $this->read_at ?? now(), 'owner_emailed' => false]
            : ['read_at' => null, 'requester_unread' => false, 'requester_emailed' => false]);
        $this->touch();

        return $message;
    }

    /** Whether to email the owner about a new message; false while they have not read what they were emailed about. */
    public function claimOwnerEmail(): bool
    {
        return $this->claimEmail('owner_emailed');
    }

    /** Whether to email the requester about a new message; false while they have not read what they were emailed about. */
    public function claimRequesterEmail(): bool
    {
        return $this->claimEmail('requester_emailed');
    }

    /** Checked and set in one query, so two messages at the same moment send one email. */
    private function claimEmail(string $column): bool
    {
        $isClaimed = static::query()->whereKey($this->getKey())->where($column, false)->toBase()->update([$column => true]) === 1;
        $this->forceFill([$column => true])->syncOriginalAttribute($column);

        return $isClaimed;
    }

    /**
     * Written straight to the database: reading is not activity, so `updated_at` stays, and a copy of this
     * model that is out of date still writes the new state.
     *
     * @param  array<string, mixed>  $state
     */
    private function setChatState(array $state): void
    {
        static::query()->whereKey($this->getKey())->toBase()->update($state);
        $this->forceFill($state)->syncOriginalAttributes(array_keys($state));
    }
}
