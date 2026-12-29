<?php

namespace App\Models;

use App\Enums\SuggestionStatus;
use App\Models\Concerns\HasConversation;
use App\Support\ChatEntry;
use Database\Factories\SuggestionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * An idea or piece of feedback a signed-in requester sent through the owner's share link.
 * The requester's email is the verified one they signed in with.
 */
#[Fillable(['requester_name', 'requester_email', 'body'])]
class Suggestion extends Model
{
    /** @use HasFactory<SuggestionFactory> */
    use HasConversation, HasFactory;

    public const MAX_LENGTH = 2000;

    /** Same as the column default, so a suggestion created in this request has it too. */
    protected $attributes = [
        'status' => 'open',
    ];

    protected static function booted(): void
    {
        static::creating(function (Suggestion $suggestion): void {
            $suggestion->uuid ??= (string) Str::uuid();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    protected function casts(): array
    {
        return [
            'status' => SuggestionStatus::class,
            'read_at' => 'datetime',
            'requester_unread' => 'boolean',
            'owner_emailed' => 'boolean',
            'requester_emailed' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Replies and answers after the suggestion itself, oldest first.
     *
     * @return HasMany<SuggestionMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(SuggestionMessage::class)->oldest()->orderBy('id');
    }

    /** @return Collection<int, ChatEntry> */
    public function chatEntries(): Collection
    {
        return collect([new ChatEntry('opening', false, $this->body, $this->created_at)])
            ->concat($this->messages->map(fn (SuggestionMessage $message) => new ChatEntry(
                "message-{$message->id}", $message->from_owner, $message->body, $message->created_at,
            )));
    }

    /** @param  Builder<Suggestion>  $query */
    public function scopeToHandle(Builder $query): void
    {
        $query->whereIn('status', SuggestionStatus::toHandle());
    }
}
