<?php

use App\Models\ShareGuest;
use App\Models\User;
use App\Support\PrintRequester;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

beforeEach(function () {
    config(['services.sso.provider' => 'oidc']);
});

/** An owner whose share link takes requests from sam@example.com. */
function ssoOwner(): User
{
    $owner = user(['name' => 'Jaap']);
    $owner->rotateShareToken();
    $owner->forceFill(['print_requester_emails' => 'sam@example.com'])->save();

    return $owner;
}

function guestIdentity(string $email, array $raw = []): SocialiteUser
{
    return (new SocialiteUser)->setRaw($raw)->map(['id' => 'sub-'.$email, 'name' => 'Sam', 'email' => $email]);
}

/** The exchange code from an app redirect such as filamentspools://share-sign-in?code=... */
function exchangeCodeFrom(string $location): string
{
    expect($location)->toStartWith('filamentspools://share-sign-in?code=');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    return $query['code'];
}

/** The secret only the real app knows; the sign-in URL carries its SHA-256 (PKCE, S256). */
const APP_VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk-the-app-secret';

function appSignInUrl(User $owner, string $verifier = APP_VERIFIER): string
{
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    return route('share.sign-in', [$owner->share_token, 'app' => 1, 'code_challenge' => $challenge]);
}

function exchange(User $owner, string $code, string $verifier = APP_VERIFIER): Illuminate\Testing\TestResponse
{
    return test()->postJson("/api/v1/share/{$owner->share_token}/sso/exchange", ['code' => $code, 'code_verifier' => $verifier, 'device_name' => 'Pixel 8']);
}

it('ends an app sign-in in the app with a code that exchanges for a guest token', function () {
    $owner = ssoOwner();
    Socialite::fake('oidc', guestIdentity('Sam@Example.com'));

    $this->get(appSignInUrl($owner))->assertRedirect();
    $location = $this->get(route('sso.callback'))->assertRedirect()->headers->get('Location');

    $response = exchange($owner, exchangeCodeFrom($location))->assertCreated()
        ->assertJsonPath('guest.email', 'sam@example.com')
        ->assertJsonPath('guest.name', 'Sam')
        ->assertJsonPath('access', 'allowed');
    $this->withToken($response->json('token'))->getJson("/api/v1/share/{$owner->share_token}/me")->assertOk();
    expect(session(PrintRequester::APP_SESSION_KEY))->toBeNull();
});

it('lets someone who is not on the list sign in from the app, to ask for access', function () {
    $owner = ssoOwner();
    Socialite::fake('oidc', guestIdentity('robin@example.org'));

    $this->get(appSignInUrl($owner));
    $location = $this->get(route('sso.callback'))->headers->get('Location');

    exchange($owner, exchangeCodeFrom($location))->assertCreated()->assertJsonPath('access', 'none');
});

it('sends an already signed-in browser straight back to the app', function () {
    $owner = ssoOwner();
    $this->withSession([PrintRequester::SESSION_KEY => ['email' => 'sam@example.com', 'name' => 'Sam']]);

    $location = $this->get(appSignInUrl($owner))->assertRedirect()->headers->get('Location');

    exchange($owner, exchangeCodeFrom($location))->assertCreated()->assertJsonPath('guest.email', 'sam@example.com');
});

it('uses an exchange code only once and only for its own link', function () {
    $owner = ssoOwner();
    $other = ssoOwner();
    Socialite::fake('oidc', guestIdentity('sam@example.com'));
    $this->get(appSignInUrl($owner));
    $code = exchangeCodeFrom($this->get(route('sso.callback'))->headers->get('Location'));

    exchange($other, $code)->assertUnprocessable()->assertJsonValidationErrors('code');
    exchange($owner, $code)->assertCreated();
    exchange($owner, $code)->assertUnprocessable()->assertJsonValidationErrors('code');
    expect(ShareGuest::count())->toBe(1);
});

it('expires the exchange code after two minutes', function () {
    $owner = ssoOwner();
    Socialite::fake('oidc', guestIdentity('sam@example.com'));
    $this->get(appSignInUrl($owner));
    $code = exchangeCodeFrom($this->get(route('sso.callback'))->headers->get('Location'));

    $this->travel(3)->minutes();

    exchange($owner, $code)->assertUnprocessable()->assertJsonValidationErrors('code');
});

it('reports a sign-in without a verified email to the app', function () {
    $owner = ssoOwner();
    Socialite::fake('oidc', guestIdentity('sam@example.com', ['email_verified' => false]));

    $this->get(appSignInUrl($owner));

    expect($this->get(route('sso.callback'))->headers->get('Location'))
        ->toBe('filamentspools://share-sign-in?error=no_verified_email');
});

it('leaves web sign-ins on the share page as before', function () {
    $owner = ssoOwner();
    Socialite::fake('oidc', guestIdentity('sam@example.com'));

    $this->get(appSignInUrl($owner));
    $this->get(route('sso.callback'));
    $this->flushSession();

    $this->get(route('share.sign-in', $owner->share_token));
    $this->get(route('sso.callback'))->assertRedirect($owner->shareUrl());
});

it('gives no token to an app that caught the redirect without the secret', function () {
    $owner = ssoOwner();
    Socialite::fake('oidc', guestIdentity('sam@example.com'));
    $this->get(appSignInUrl($owner));
    $code = exchangeCodeFrom($this->get(route('sso.callback'))->headers->get('Location'));

    exchange($owner, $code, 'some-other-apps-guess-at-the-secret-0123456789abcdef')->assertUnprocessable()->assertJsonValidationErrors('code');
    // A wrong secret uses the code up, so the attacker gets no second try and the code is gone.
    exchange($owner, $code)->assertUnprocessable();
    expect(ShareGuest::count())->toBe(0);
});

it('refuses an app sign-in without a code challenge', function () {
    $owner = ssoOwner();
    $this->withSession([PrintRequester::SESSION_KEY => ['email' => 'sam@example.com', 'name' => 'Sam']]);

    expect($this->get(route('share.sign-in', [$owner->share_token, 'app' => 1]))->headers->get('Location'))
        ->toBe('filamentspools://share-sign-in?error=invalid_request');
});
