<?php

namespace App\Http\Controllers\Api\Share;

use App\Actions\AnswerPrintRequest;
use App\Actions\SubmitPrintRequest;
use App\Http\Controllers\Controller;
use App\Http\Resources\GuestColorResource;
use App\Http\Resources\GuestPrintRequestResource;
use App\Http\Resources\PrintRequestMessageResource;
use App\Models\FilamentProduct;
use App\Models\PrintRequest;
use App\Models\ShareGuest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * A guest's print requests on a share link, as on the share page: pick from the owner's in-stock colours,
 * send one with an STL, a ZIP or a link, see your own, chat with the owner about them, send an
 * updated file, delete one.
 */
class PrintRequestController extends Controller
{
    /** At most this many of the guest's own requests, newest first, as the share page shows. */
    public const LIMIT = 50;

    public function colors(Request $request): AnonymousResourceCollection
    {
        $owner = $this->owner($request);

        return GuestColorResource::collection(
            FilamentProduct::query()->inStockFor($owner)->withOwnedCount($owner)->with('material')->orderBy('article_number')->get(),
        );
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        return GuestPrintRequestResource::collection(
            $this->owner($request)->printRequests()
                ->where('requester_email', $this->guest($request)->email)
                ->with('colors.material')
                ->latest()
                ->limit(self::LIMIT)
                ->get()
                ->each(fn (PrintRequest $printRequest) => $printRequest->markReadByRequester())
                ->load(['messages.file', 'latestReply']),
        );
    }

    /** The guest's verified email is the contact and their name the requester's, as on the share page. */
    public function store(Request $request, SubmitPrintRequest $submit): JsonResponse
    {
        $guest = $this->guest($request);
        $input = [...$request->except('requester_contact', 'requester_name'), 'requester_name' => $guest->name];

        $printRequest = $submit->handle($this->owner($request), $input, $guest->email);

        // Fresh from the database, so the status and timestamps the columns default to are there.
        return (new GuestPrintRequestResource($printRequest->fresh(['colors.material', 'messages.file', 'latestReply'])))->response()->setStatusCode(201);
    }

    /** Write in the chat on an own request, send an updated STL or ZIP, or both. */
    public function answer(Request $request, string $token, string $uuid, AnswerPrintRequest $answer): JsonResponse
    {
        $printRequest = $this->own($request, $uuid);
        $data = $request->validate(AnswerPrintRequest::rules(), AnswerPrintRequest::messages());

        $message = $answer->handle($this->owner($request), $printRequest, $data['body'] ?? null, $data['stl'] ?? null);

        return (new PrintRequestMessageResource($message))->response()->setStatusCode(201);
    }

    /** Deletes one of the guest's own requests and its files; anything else answers 404. */
    public function destroy(Request $request, string $token, string $uuid): Response
    {
        $this->own($request, $uuid)->delete();

        return response()->noContent();
    }

    /** Only the guest's own requests on this link; anything else answers 404. */
    private function own(Request $request, string $uuid): PrintRequest
    {
        return $this->owner($request)->printRequests()
            ->where('uuid', $uuid)
            ->where('requester_email', $this->guest($request)->email)
            ->firstOrFail();
    }

    private function owner(Request $request): User
    {
        return $request->attributes->get('shareOwner');
    }

    private function guest(Request $request): ShareGuest
    {
        return $request->user();
    }
}
