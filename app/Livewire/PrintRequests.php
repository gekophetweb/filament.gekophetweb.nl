<?php

namespace App\Livewire;

use App\Actions\ReplyToPrintRequest;
use App\Enums\PrintRequestStatus;
use App\Models\PrintRequest;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Inbox of print requests visitors sent through your share link, with the chat on each. Opening one marks it read.
 */
#[Layout('layouts.app')]
#[Title('Print requests')]
class PrintRequests extends Component
{
    use WithPagination;

    /** Folders: "open" requests still to handle, "unread", or "all". */
    public const FOLDERS = ['open' => 'Open', 'unread' => 'Unread', 'all' => 'All'];

    #[Url]
    public string $show = 'open';

    /** UUID of the opened request. */
    #[Url(as: 'request')]
    public ?string $selected = null;

    /** The message being written on the opened request. */
    #[Validate(['required', 'string', 'max:'.PrintRequest::MAX_MESSAGE_LENGTH])]
    public string $reply = '';

    /** Note on the opened request that only the owner sees. */
    #[Validate(['nullable', 'string', 'max:2000'])]
    public string $privateNote = '';

    public bool $noteSaved = false;

    /** Address the last message was emailed to, for the confirmation. */
    public ?string $replyEmailedTo = null;

    public bool $replySent = false;

    public function mount(): void
    {
        if ($this->selected) {
            $this->open($this->selected);
        }
    }

    public function updatedShow(): void
    {
        $this->resetPage();
    }

    public function open(string $uuid): void
    {
        $printRequest = $this->find($uuid);
        Gate::authorize('view', $printRequest);

        $printRequest->markRead();
        $this->selected = $printRequest->uuid;
        $this->privateNote = (string) $printRequest->private_note;
        $this->reset('reply', 'replyEmailedTo', 'replySent', 'noteSaved');
        $this->resetValidation();
    }

    /** Called every few seconds while the page is in view: new messages show up, and what you look at is read. */
    public function refreshChat(): void
    {
        if ($this->selected) {
            Auth::user()->printRequests()->where('uuid', $this->selected)->first()?->markRead();
        }
    }

    /**
     * Write in the chat on the opened request.
     */
    public function sendReply(ReplyToPrintRequest $replyTo): void
    {
        $printRequest = $this->find((string) $this->selected);
        Gate::authorize('update', $printRequest);
        $this->validateOnly('reply');

        [, $this->replyEmailedTo] = $replyTo->handle($printRequest, $this->reply);

        $this->reset('reply');
        $this->replySent = true;
    }

    public function savePrivateNote(): void
    {
        $printRequest = $this->find((string) $this->selected);
        Gate::authorize('update', $printRequest);
        $this->validateOnly('privateNote');

        $note = trim($this->privateNote);
        $printRequest->forceFill(['private_note' => $note === '' ? null : $note])->save();
        $this->noteSaved = true;
    }

    public function close(): void
    {
        $this->selected = null;
    }

    public function markUnread(string $uuid): void
    {
        $printRequest = $this->find($uuid);
        Gate::authorize('update', $printRequest);

        $printRequest->markUnread();
        $this->selected = null;
    }

    public function setStatus(string $uuid, string $status): void
    {
        $newStatus = PrintRequestStatus::tryFrom($status) ?? abort(422);

        $printRequest = $this->find($uuid);
        Gate::authorize('update', $printRequest);
        $printRequest->update(['status' => $newStatus]);
    }

    public function delete(string $uuid): void
    {
        $printRequest = $this->find($uuid);
        Gate::authorize('delete', $printRequest);
        $printRequest->delete();

        if ($this->selected === $uuid) {
            $this->selected = null;
        }
    }

    /** Turn the email for each new request on or off. */
    public function toggleEmails(): void
    {
        $user = Auth::user();
        $user->forceFill(['emails_print_requests' => ! $user->emails_print_requests])->save();
    }

    private function find(string $uuid): PrintRequest
    {
        return PrintRequest::where('uuid', $uuid)->firstOrFail();
    }

    public function render(): View
    {
        $user = Auth::user();
        $requests = $user->printRequests()
            ->when($this->show === 'open', fn (Builder $query) => $query->whereIn('status', PrintRequestStatus::toHandle()))
            ->when($this->show === 'unread', fn (Builder $query) => $query->unread())
            ->with('colors')
            ->withCount('messages')
            ->latest('updated_at')
            ->paginate(25);

        $opened = $this->selected
            ? $user->printRequests()->where('uuid', $this->selected)->with(['colors.material', 'messages', 'files'])->first()
            : null;

        return view('livewire.print-requests', [
            'requests' => $requests,
            'opened' => $opened,
            'counts' => [
                'open' => $user->printRequests()->whereIn('status', PrintRequestStatus::toHandle())->count(),
                'unread' => $user->printRequests()->unread()->count(),
            ],
            'shareUrl' => $user->shareUrl(),
            'pendingAccessRequests' => $user->accessRequests()->pending()->count(),
            'emailsOn' => $user->emails_print_requests,
            'email' => $user->email,
        ]);
    }
}
