<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\ResolveSsoUser;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\GuestExchangeCode;
use App\Support\PrintRequester;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;

/**
 * Signing in to send print requests through a share link. Uses the app's SSO provider and its
 * regular callback URL, but only remembers the verified email in the session: no account is made.
 */
class PrintRequesterSignInController extends Controller
{
    public function redirect(Request $request, string $token): SymfonyRedirect
    {
        $owner = User::query()->withShareToken($token)->firstOrFail();
        abort_unless($owner->takesPrintRequests(), 404);
        // Started from the Android app (?app=1): the round trip ends in the app instead of on the share page.
        // The app must send a PKCE code_challenge, so only the app that started it can use the code it gets back.
        $forApp = $request->boolean('app');
        $challenge = $request->query('code_challenge');

        if ($forApp && ! GuestExchangeCode::isChallenge($challenge)) {
            return self::appRedirect(['error' => 'invalid_request']);
        }

        $requester = PrintRequester::current();

        // Already known (signed in to the app, or as a requester before): nothing to do but go back.
        if ($requester !== null) {
            return $forApp
                ? self::appRedirect(['code' => GuestExchangeCode::issue($owner, $requester->email, $requester->name, $challenge)])
                : redirect()->route(PrintRequester::pageRoute($request->query('return')), $token);
        }

        $request->session()->put(PrintRequester::PENDING_SESSION_KEY, $token);
        $request->session()->put(PrintRequester::RETURN_SESSION_KEY, $request->query('return'));
        $forApp
            ? $request->session()->put(PrintRequester::APP_SESSION_KEY, $challenge)
            : $request->session()->forget(PrintRequester::APP_SESSION_KEY);

        return Socialite::driver(config('services.sso.provider'))->redirect();
    }

    /**
     * Back into the Android app, for example filamentspools://share-sign-in?code=...
     *
     * @param  array<string, string>  $query
     */
    public static function appRedirect(array $query): RedirectResponse
    {
        return redirect()->away(config('access.app_scheme').'://share-sign-in?'.http_build_query($query));
    }

    /**
     * Finish the SSO round trip that {@see redirect()} started; called from the regular SSO callback.
     */
    public static function complete(Request $request, string $token, SocialiteUser $identity): RedirectResponse
    {
        $back = redirect()->route(PrintRequester::pageRoute($request->session()->pull(PrintRequester::RETURN_SESSION_KEY)), $token);
        // The app's PKCE code_challenge while the round trip was started from the app.
        $challenge = $request->session()->pull(PrintRequester::APP_SESSION_KEY);
        $forApp = GuestExchangeCode::isChallenge($challenge);
        $email = ResolveSsoUser::verifiedEmail($identity);

        if ($email === null) {
            Log::warning('Print requester sign-in without a verified email', ['ip' => $request->ip()]);

            return $forApp
                ? self::appRedirect(['error' => 'no_verified_email'])
                : $back->with('print_requester_error', 'Your account has no verified email address, so you cannot sign in to send a request.');
        }

        $name = $identity->getName() ?: Str::before($email, '@');

        if ($forApp) {
            $owner = User::query()->withShareToken($token)->first();

            return $owner
                ? self::appRedirect(['code' => GuestExchangeCode::issue($owner, $email, $name, $challenge)])
                : self::appRedirect(['error' => 'failed']);
        }

        $request->session()->regenerate();
        (new PrintRequester($email, $name))->remember();

        return $back;
    }

    public function signOut(Request $request, string $token): RedirectResponse
    {
        $back = redirect()->route(PrintRequester::pageRoute($request->input('return')), $token);

        if (Auth::check()) {
            return $back;
        }

        PrintRequester::forget();
        $request->session()->regenerate();
        $request->session()->regenerateToken();

        return $back;
    }
}
