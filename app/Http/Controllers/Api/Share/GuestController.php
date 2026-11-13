<?php

namespace App\Http\Controllers\Api\Share;

use App\Actions\RequestAccess;
use App\Http\Controllers\Controller;
use App\Models\AccessRequest;
use App\Models\ShareGuest;
use App\Models\User;
use App\Support\GuestAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * The signed-in guest on a share link: who they are and where they stand, asking for access, and signing out.
 */
class GuestController extends Controller
{
    /** Works for guests not on the list too, so the app can show "ask for access" or "waiting". */
    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->describe($request)]);
    }

    /**
     * Ask the owner to be added to the requester list. One request per email, as on the share page:
     * 201 when it was made now, 200 when one already existed.
     */
    public function requestAccess(Request $request, RequestAccess $requestAccess): JsonResponse
    {
        [$owner, $guest] = $this->ownerAndGuest($request);
        $data = $request->validate(['message' => ['nullable', 'string', 'max:'.AccessRequest::MAX_MESSAGE_LENGTH]]);

        if ($owner->allowsPrintRequestsFrom($guest->email)) {
            throw ValidationException::withMessages(['access' => 'You can already send requests and suggestions.']);
        }

        $created = $requestAccess->handle($owner, $guest->email, $guest->name, $data['message'] ?? null);

        return response()->json(['data' => $this->describe($request)], $created ? 201 : 200);
    }

    /** Deletes the token this request came with; the guest's other devices stay signed in. */
    public function signOut(Request $request): Response
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    /** @return array{name: string, email: string, access: string, access_requested_at: ?string} */
    private function describe(Request $request): array
    {
        [$owner, $guest] = $this->ownerAndGuest($request);

        return ['name' => $guest->name, 'email' => $guest->email, ...GuestAccess::of($owner, $guest->email)];
    }

    /** @return array{0: User, 1: ShareGuest} */
    private function ownerAndGuest(Request $request): array
    {
        return [$request->attributes->get('shareOwner'), $request->user()];
    }
}
