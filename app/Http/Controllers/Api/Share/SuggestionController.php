<?php

namespace App\Http\Controllers\Api\Share;

use App\Actions\AnswerSuggestion;
use App\Actions\SubmitSuggestion;
use App\Http\Controllers\Controller;
use App\Http\Resources\GuestSuggestionResource;
use App\Http\Resources\SuggestionMessageResource;
use App\Models\ShareGuest;
use App\Models\Suggestion;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * A guest's suggestions on a share link, as on the share page's Suggestions tab: send one, follow the
 * conversation with the owner, answer, delete.
 */
class SuggestionController extends Controller
{
    /** At most this many of the guest's own suggestions, latest activity first, as the share page shows. */
    public const LIMIT = 50;

    public function index(Request $request): AnonymousResourceCollection
    {
        return GuestSuggestionResource::collection(
            $this->owner($request)->suggestions()
                ->where('requester_email', $this->guest($request)->email)
                ->latest('updated_at')
                ->limit(self::LIMIT)
                ->get()
                ->each(fn (Suggestion $suggestion) => $suggestion->markReadByRequester())
                ->load('messages'),
        );
    }

    public function store(Request $request, SubmitSuggestion $submit): JsonResponse
    {
        $guest = $this->guest($request);
        $body = $request->validate(['body' => ['required', 'string', 'max:'.Suggestion::MAX_LENGTH]])['body'];

        $suggestion = $submit->handle($this->owner($request), $guest->email, $guest->name, $body);

        return (new GuestSuggestionResource($suggestion->fresh('messages')))->response()->setStatusCode(201);
    }

    public function answer(Request $request, string $token, string $uuid, AnswerSuggestion $answer): JsonResponse
    {
        $suggestion = $this->own($request, $uuid);
        $body = $request->validate(['body' => ['required', 'string', 'max:'.Suggestion::MAX_LENGTH]])['body'];

        return (new SuggestionMessageResource($answer->handle($this->owner($request), $suggestion, $body)))
            ->response()
            ->setStatusCode(201);
    }

    /** Deletes one of the guest's own suggestions with its conversation; the owner no longer sees it. */
    public function destroy(Request $request, string $token, string $uuid): Response
    {
        $this->own($request, $uuid)->delete();

        return response()->noContent();
    }

    /** Only the guest's own suggestions on this link; anything else answers 404. */
    private function own(Request $request, string $uuid): Suggestion
    {
        return $this->owner($request)->suggestions()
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
