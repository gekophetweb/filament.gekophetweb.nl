<?php

namespace App\Http\Controllers;

use App\Actions\RequestAccess;
use App\Models\AccessRequest;
use App\Models\User;
use App\Support\PrintRequester;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Someone signed in on a share link but not on the owner's requester list asks to be added.
 * One request per email: asking again while it is pending changes nothing, and a declined one stays declined.
 */
class AccessRequestController extends Controller
{
    public function store(Request $request, string $token, RequestAccess $requestAccess): RedirectResponse
    {
        $owner = User::query()->withShareToken($token)->firstOrFail();
        abort_unless($owner->takesPrintRequests(), 404);
        $requester = PrintRequester::current();
        $back = redirect()->route(PrintRequester::pageRoute($request->input('return')), $token);

        if ($requester === null || $owner->allowsPrintRequestsFrom($requester->email)) {
            return $back;
        }

        $data = $request->validateWithBag('accessRequest', [
            'message' => ['nullable', 'string', 'max:'.AccessRequest::MAX_MESSAGE_LENGTH],
        ]);

        if ($requestAccess->handle($owner, $requester->email, $requester->name, $data['message'] ?? null) === null) {
            return $back;
        }

        return $back->with('access_requested', true);
    }
}
