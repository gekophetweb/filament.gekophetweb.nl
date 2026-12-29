<?php

namespace App\Http\Controllers;

use App\Actions\AnswerPrintRequest;
use App\Actions\SubmitPrintRequest;
use App\Models\FilamentProduct;
use App\Models\PrintRequest;
use App\Models\PrintRequestFile;
use App\Models\User;
use App\Support\PrintRequester;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Print requests: signed-in requesters the owner allows send them through the share link, the owner downloads the STL or ZIP.
 */
class PrintRequestController extends Controller
{
    /**
     * The share link page: a sign-in button, or the form for an allowed requester with their own earlier
     * requests (status and the chat with the owner). The owner's in-stock filaments, with how many spools of each, are the colors to pick
     * in the form; everyone else with the link sees them as a plain list, as long as the owner takes requests.
     */
    public function create(string $token): Response
    {
        $owner = User::query()->withShareToken($token)->firstOrFail();
        $requester = PrintRequester::current();
        $isAllowed = $requester !== null && $owner->allowsPrintRequestsFrom($requester->email);

        return response()
            ->view('share-print-request', [
                'owner' => $owner,
                'requester' => $requester,
                'isAllowed' => $isAllowed,
                'products' => $isAllowed || $owner->takesPrintRequests()
                    ? FilamentProduct::query()->inStockFor($owner)->withOwnedCount($owner)->with('material')->orderBy('article_number')->get()
                    : collect(),
                'ownRequests' => $isAllowed
                    ? $owner->printRequests()->where('requester_email', $requester->email)->with(['colors.material', 'messages', 'files'])->latest('updated_at')->limit(50)->get()
                    : collect(),
            ])
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * The print request page used to be a tab next to the filament list; old links land on the share link.
     */
    public function redirectToShare(string $token): RedirectResponse
    {
        return redirect()->route('share', $token, 301);
    }

    /**
     * The verified email of the signed-in requester is the contact; it cannot be typed in.
     */
    public function store(Request $request, string $token, SubmitPrintRequest $submit): RedirectResponse
    {
        $owner = $this->ownerTakingRequests($token);
        $requester = PrintRequester::current();

        if ($requester === null) {
            return redirect()->route('share', $token);
        }
        abort_unless($owner->allowsPrintRequestsFrom($requester->email), 403);

        $submit->handle($owner, $request->except('requester_contact'), $requester->email);

        return redirect()->route('share', $token)->with('print_request_sent', true);
    }

    /**
     * The chat on one of the requester's own requests, for the open chat to show new messages in. Marks it read.
     */
    public function messages(string $token, PrintRequest $printRequest): Response
    {
        $owner = $this->ownerTakingRequests($token);
        $this->ensureOwnRequest($owner, $printRequest);
        abort_unless($owner->allowsPrintRequestsFrom((string) $printRequest->requester_email), 403);

        return $this->chat($owner, $printRequest);
    }

    /**
     * The requester writes in the chat on one of their own requests, sends an updated file, or both.
     */
    public function answer(Request $request, string $token, PrintRequest $printRequest, AnswerPrintRequest $answer): RedirectResponse|Response
    {
        $owner = $this->ownerTakingRequests($token);
        $this->ensureOwnRequest($owner, $printRequest);
        abort_unless($owner->allowsPrintRequestsFrom((string) $printRequest->requester_email), 403);

        $data = $request->validateWithBag("answer-{$printRequest->uuid}", AnswerPrintRequest::rules(), AnswerPrintRequest::messages());

        $answer->handle($owner, $printRequest, $data['body'] ?? null, $data['stl'] ?? null);

        return $request->expectsJson()
            ? $this->chat($owner, $printRequest)
            : redirect()->route('share', $token)->withFragment("request-{$printRequest->uuid}")->with('answer_sent', $printRequest->uuid);
    }

    /**
     * The requester deletes one of their own requests (and its files). Someone else's request answers 404.
     */
    public function destroy(string $token, PrintRequest $printRequest): RedirectResponse
    {
        $owner = User::query()->withShareToken($token)->firstOrFail();
        $this->ensureOwnRequest($owner, $printRequest);

        $printRequest->delete();

        return redirect()->route('share', $token)->with('print_request_deleted', true);
    }

    /**
     * Download the current STL or ZIP. Always as an attachment, never shown in the browser.
     */
    public function download(PrintRequest $printRequest): StreamedResponse
    {
        Gate::authorize('view', $printRequest);
        abort_unless($printRequest->stl_path && Storage::disk('local')->exists($printRequest->stl_path), 404);

        return Storage::disk('local')->download(
            $printRequest->stl_path,
            $printRequest->stl_original_name ?: "{$printRequest->uuid}.stl",
            ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff'],
        );
    }

    /** Download one of the files sent for the request, earlier versions included. */
    public function downloadFile(PrintRequest $printRequest, PrintRequestFile $file): StreamedResponse
    {
        Gate::authorize('view', $printRequest);

        return $file->download();
    }

    /** Marked read before the messages are loaded, so one that comes in meanwhile stays unread. */
    private function chat(User $owner, PrintRequest $printRequest): Response
    {
        $printRequest->markReadByRequester();

        return response()->view('share.chat-messages', ['thread' => $printRequest->load(['messages', 'files']), 'owner' => $owner]);
    }

    /** 404 for a request that is not the signed-in requester's own on this link, or without a sign-in. */
    private function ensureOwnRequest(User $owner, PrintRequest $printRequest): void
    {
        $requester = PrintRequester::current();

        abort_unless(
            $requester !== null && $printRequest->user_id === $owner->id && $printRequest->requester_email === Str::lower($requester->email),
            404,
        );
    }

    /**
     * The owner of a working share link that takes print requests; 404 otherwise, so a link that takes none shows no sign of it.
     */
    private function ownerTakingRequests(string $token): User
    {
        $owner = User::query()->withShareToken($token)->firstOrFail();
        abort_unless($owner->takesPrintRequests(), 404);

        return $owner;
    }
}
