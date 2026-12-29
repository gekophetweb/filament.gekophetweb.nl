<?php

namespace App\Models;

use App\Enums\PrintRequestStatus;
use App\Models\Concerns\HasConversation;
use App\Support\ChatEntry;
use App\Support\FilamentEstimate;
use App\Support\StlMeasurement;
use Database\Factories\PrintRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A request to print something, sent by a visitor of the owner's share link.
 * Holds an uploaded STL or ZIP (on the local disk), a link to a model, or both. The stl_* columns are the file
 * to print now; the requester can send an updated one in the chat, and `files` keeps them all.
 */
#[Fillable([
    'requester_name', 'requester_contact', 'model_url', 'stl_path', 'stl_original_name', 'stl_size', 'notes', 'status',
])]
class PrintRequest extends Model
{
    /** @use HasFactory<PrintRequestFactory> */
    use HasConversation, HasFactory;

    /** Most filaments (colors) one request may ask for. */
    public const MAX_COLORS = 4;

    public const MAX_MESSAGE_LENGTH = 2000;

    protected static function booted(): void
    {
        static::creating(function (PrintRequest $printRequest): void {
            $printRequest->uuid ??= (string) Str::uuid();
        });

        // The database deletes the file rows along with the request, so their paths are read before that.
        static::deleting(fn (PrintRequest $printRequest) => $printRequest->load('files'));

        static::deleted(function (PrintRequest $printRequest): void {
            Storage::disk('local')->delete(
                $printRequest->files->pluck('path')->push($printRequest->stl_path)->filter()->unique()->values()->all(),
            );
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    protected function casts(): array
    {
        return [
            'status' => PrintRequestStatus::class,
            'stl_size' => 'integer',
            'stl_volume' => 'float',
            'stl_dimensions' => 'array',
            'read_at' => 'datetime',
            'requester_unread' => 'boolean',
            'owner_emailed' => 'boolean',
            'requester_emailed' => 'boolean',
        ];
    }

    /**
     * About how much filament the STL takes in the picked colors' material(s), or null without a measured STL.
     */
    public function filamentEstimate(): ?FilamentEstimate
    {
        if (! $this->stl_volume) {
            return null;
        }

        $materials = $this->colors->loadMissing('material')->map(fn (FilamentProduct $color) => $color->material->name)->all();

        return FilamentEstimate::forVolume($this->stl_volume, $materials);
    }

    /** The STL's size, for example "42 × 30 × 18 mm", or null when it was not measured. */
    public function dimensionsLabel(): ?string
    {
        if (! is_array($this->stl_dimensions) || count($this->stl_dimensions) !== 3) {
            return null;
        }

        return collect($this->stl_dimensions)->map(fn ($size) => rtrim(rtrim(number_format((float) $size, 1, '.', ''), '0'), '.'))->join(' × ').' mm';
    }

    /** Whether the STL's size suggests it was not exported in millimetres, so the estimate is off. */
    public function looksMisScaled(): bool
    {
        return is_array($this->stl_dimensions) && count($this->stl_dimensions) === 3
            && StlMeasurement::looksMisScaled(array_map('floatval', $this->stl_dimensions));
    }

    /** Whether the uploaded file is a ZIP, which is kept as it was sent and never measured. */
    public function hasZip(): bool
    {
        return $this->stl_path !== null && str_ends_with($this->stl_path, '.zip');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The filaments the requester picked, in the order they picked them.
     *
     * @return BelongsToMany<FilamentProduct, $this>
     */
    public function colors(): BelongsToMany
    {
        return $this->belongsToMany(FilamentProduct::class)->withPivot('position')->orderByPivot('position');
    }

    /**
     * Messages in the chat, oldest first. The requester's notes come before these.
     *
     * @return HasMany<PrintRequestMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(PrintRequestMessage::class)->oldest()->orderBy('id');
    }

    /** @return HasOne<PrintRequestMessage, $this> */
    public function latestReply(): HasOne
    {
        return $this->hasOne(PrintRequestMessage::class)->ofMany(['id' => 'max'], fn ($query) => $query->where('from_owner', true));
    }

    /**
     * The owner's latest message, for app versions from before the chat.
     *
     * @return Attribute<?string, never>
     */
    protected function reply(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->latestReply?->body);
    }

    /**
     * Every file sent for this request, oldest first.
     *
     * @return HasMany<PrintRequestFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(PrintRequestFile::class)->orderBy('id');
    }

    /** Keep the file now in the stl_* columns in the list of files, with the message it came in, if any. */
    public function recordCurrentFile(?PrintRequestMessage $message = null): void
    {
        $this->files()->create([
            'print_request_message_id' => $message?->id,
            'path' => $this->stl_path,
            'original_name' => $this->stl_original_name,
            'size' => $this->stl_size,
        ]);
    }

    /** @return Collection<int, ChatEntry> */
    public function chatEntries(): Collection
    {
        $files = $this->files->keyBy(fn (PrintRequestFile $file) => (int) $file->print_request_message_id);
        $firstFile = $files->get(0);

        return collect($this->notes || $firstFile ? [new ChatEntry('opening', false, $this->notes, $this->created_at, $firstFile)] : [])
            ->concat($this->messages->map(fn (PrintRequestMessage $message) => new ChatEntry(
                "message-{$message->id}", $message->from_owner, $message->body, $message->created_at, $files->get($message->id),
            )));
    }
}
