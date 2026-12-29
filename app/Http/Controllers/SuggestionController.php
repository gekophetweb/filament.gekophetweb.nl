<?php

namespace App\Http\Controllers;

use App\Actions\AnswerSuggestion;
use App\Actions\SubmitSuggestion;
use App\Models\Suggestion;
use App\Models\User;
use App\Support\PrintRequester;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * The Suggestions tab of the share link: the same signed-in, allowed requesters who send print requests
 * send the owner ideas or feedback, see their status and chat with the owner about them.
 */
class SuggestionController extends Controller
{
    public function index(string $token): Response
    {
        $owner = User::query()->withShareToken($token)->firstOrFail();
        $requester = PrintRequester::current();
        $isAllowed = $requester !== null && $owner->allowsPrintRequestsFrom($requester->email);

        return response()
            ->view('share-suggestions', [
                'owner' => $owner,
                'requester' => $requester,
                'isAllowed' => $isAllowed,
                'ownSuggestions' => $isAllowed
                    ? $owner->suggestions()->where('requester_email', Str::lower($requester->email))->with('messages')->latest('updated_at')->limit(50)->get()
                    : collect(),
            ])
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function store(Request $request, string $token, SubmitSuggestion $submit): RedirectResponse
    {
        [$owner, $requester] = $this->allowedRequester($token);

        if ($requester === null) {
            return redirect()->route('share.suggestions', $token);
        }

        $data = $request->validateWithBag('suggestion', [
            'body' => ['required', 'string', 'max:'.Suggestion::MAX_LENGTH],
        ], ['body.required' => 'Write your suggestion first.']);

        $submit->handle($owner, $requester->email, $requester->name, $data['body']);

        return redirect()->route('share.suggestions', $token)->with('suggestion_sent', true);
    }

    /**
     * The chat on one of the requester's own suggestions, for the open chat to show new messages in. Marks it read.
     */
    public function messages(string $token, string $suggestion): Response
    {
        [$owner, $requester] = $this->allowedRequester($token);
        abort_if($requester === null, 404);

        return $this->chat($owner, $this->ownSuggestion($owner, $requester, $suggestion));
    }

    /**
     * The requester writes in the chat on one of their own suggestions.
     */
    public function answer(Request $request, string $token, string $suggestion, AnswerSuggestion $answerSuggestion): RedirectResponse|Response
    {
        [$owner, $requester] = $this->allowedRequester($token);

        if ($requester === null) {
            abort_if($request->expectsJson(), 401);

            return redirect()->route('share.suggestions', $token);
        }

        $own = $this->ownSuggestion($owner, $requester, $suggestion);

        $data = $request->validateWithBag("answer-{$own->uuid}", [
            'body' => ['required', 'string', 'max:'.Suggestion::MAX_LENGTH],
        ], ['body.required' => 'Write a message first.']);

        $answerSuggestion->handle($owner, $own, $data['body']);

        return $request->expectsJson()
            ? $this->chat($owner, $own)
            : redirect()->route('share.suggestions', $token)->withFragment("suggestion-{$own->uuid}")->with('answer_sent', $own->uuid);
    }

    /**
     * The requester deletes one of their own suggestions, with its conversation; the owner no longer sees it.
     */
    public function destroy(string $token, string $suggestion): RedirectResponse
    {
        $owner = User::query()->withShareToken($token)->firstOrFail();
        $requester = PrintRequester::current();
        abort_if($requester === null, 404);

        $this->ownSuggestion($owner, $requester, $suggestion)->delete();

        return redirect()->route('share.suggestions', $token)->with('suggestion_deleted', true);
    }

    /** Marked read before the messages are loaded, so one that comes in meanwhile stays unread. */
    private function chat(User $owner, Suggestion $suggestion): Response
    {
        $suggestion->markReadByRequester();

        return response()->view('share.chat-messages', ['thread' => $suggestion->load('messages'), 'owner' => $owner]);
    }

    /** Only the requester's own suggestions on this link; anything else answers 404. */
    private function ownSuggestion(User $owner, PrintRequester $requester, string $uuid): Suggestion
    {
        return $owner->suggestions()->where('uuid', $uuid)->where('requester_email', Str::lower($requester->email))->firstOrFail();
    }

    /**
     * The link's owner and the signed-in requester (null when not signed in). 404 for a link that takes nothing,
     * 403 for a requester who is not on the owner's list.
     *
     * @return array{0: User, 1: ?PrintRequester}
     */
    private function allowedRequester(string $token): array
    {
        $owner = User::query()->withShareToken($token)->firstOrFail();
        abort_unless($owner->takesPrintRequests(), 404);
        $requester = PrintRequester::current();

        if ($requester !== null) {
            abort_unless($owner->allowsPrintRequestsFrom($requester->email), 403);
        }

        return [$owner, $requester];
    }
}
