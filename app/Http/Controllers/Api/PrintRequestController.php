<?php

namespace App\Http\Controllers\Api;

use App\Actions\ReplyToPrintRequest;
use App\Enums\PrintRequestStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\PrintRequestMessageResource;
use App\Http\Resources\PrintRequestResource;
use App\Models\PrintRequest;
use App\Models\PrintRequestFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The print requests that came in through the token owner's share link, as in the Print requests inbox.
 */
class PrintRequestController extends Controller
{
    /** Folders as in the inbox: "open" still to handle (open or accepted), "unread", or "all". */
    public const FOLDERS = ['open', 'unread', 'all'];

    public const MAX_PER_PAGE = 100;

    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'folder' => ['nullable', Rule::in(self::FOLDERS)],
            'status' => ['nullable', Rule::enum(PrintRequestStatus::class)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ]);

        $requests = $request->user()->printRequests()
            ->when(($filters['folder'] ?? null) === 'open', fn (Builder $query) => $query->whereIn('status', PrintRequestStatus::toHandle()))
            ->when(($filters['folder'] ?? null) === 'unread', fn (Builder $query) => $query->unread())
            ->when(isset($filters['status']), fn (Builder $query) => $query->where('status', $filters['status']))
            ->with(['colors.material', 'latestReply'])
            ->withCount('messages')
            ->latest()
            ->paginate((int) ($filters['per_page'] ?? 50))
            ->withQueryString();

        return PrintRequestResource::collection($requests);
    }

    public function show(PrintRequest $printRequest): PrintRequestResource
    {
        $this->authorize('view', $printRequest);

        return new PrintRequestResource($this->withChat($printRequest));
    }

    /**
     * Change the status, the private note, or read/unread. A `reply` that differs from the owner's latest message
     * is sent as a new one, for app versions from before the chat.
     */
    public function update(Request $request, PrintRequest $printRequest, ReplyToPrintRequest $replyTo): PrintRequestResource
    {
        $this->authorize('update', $printRequest);

        $data = $request->validate([
            'status' => ['sometimes', Rule::enum(PrintRequestStatus::class)],
            'reply' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'private_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'read' => ['sometimes', 'boolean'],
        ]);

        if (isset($data['status'])) {
            $printRequest->update(['status' => $data['status']]);
        }

        if (isset($data['read'])) {
            $data['read'] ? $printRequest->markRead() : $printRequest->markUnread();
        }

        if (array_key_exists('private_note', $data)) {
            $printRequest->forceFill(['private_note' => $data['private_note']])->save();
        }

        $emailedTo = null;
        if (filled($data['reply'] ?? null) && trim($data['reply']) !== $printRequest->reply) {
            [, $emailedTo] = $replyTo->handle($printRequest, $data['reply']);
        }

        return (new PrintRequestResource($this->withChat($printRequest)))
            ->additional(['meta' => ['reply_emailed_to' => $emailedTo]]);
    }

    /** Write in the chat; the requester sees it on the share link and gets it by email. */
    public function reply(Request $request, PrintRequest $printRequest, ReplyToPrintRequest $replyTo): JsonResponse
    {
        $this->authorize('update', $printRequest);
        $body = $request->validate(['body' => ['required', 'string', 'max:'.PrintRequest::MAX_MESSAGE_LENGTH]])['body'];

        [$message, $emailedTo] = $replyTo->handle($printRequest, $body);

        return (new PrintRequestMessageResource($message))
            ->additional(['meta' => ['emailed_to' => $emailedTo]])
            ->response()
            ->setStatusCode(201);
    }

    /** Deletes the request with its chat and every file. */
    public function destroy(PrintRequest $printRequest): Response
    {
        $this->authorize('delete', $printRequest);
        $printRequest->delete();

        return response()->noContent();
    }

    /** One of the files sent for the request, earlier versions included. */
    public function file(PrintRequest $printRequest, PrintRequestFile $file): StreamedResponse
    {
        $this->authorize('view', $printRequest);

        return $file->download();
    }

    private function withChat(PrintRequest $printRequest): PrintRequest
    {
        return $printRequest->load(['colors.material', 'latestReply', 'messages.file', 'files'])->loadCount('messages');
    }

    /** The current STL or ZIP, always as a download. */
    public function stl(PrintRequest $printRequest): StreamedResponse
    {
        $this->authorize('view', $printRequest);
        abort_unless($printRequest->stl_path && Storage::disk('local')->exists($printRequest->stl_path), 404);

        return Storage::disk('local')->download(
            $printRequest->stl_path,
            $printRequest->stl_original_name ?: "{$printRequest->uuid}.stl",
            ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff'],
        );
    }
}
