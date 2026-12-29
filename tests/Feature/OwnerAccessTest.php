<?php

use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Livewire\Livewire;

/** The configured owner, with a share link that takes requests from friend@example.com. */
function configuredOwner(): User
{
    config(['access.owner_emails' => ['owner@example.com']]);
    $owner = user(['email' => 'owner@example.com', 'name' => 'Olivia']);
    $owner->rotateShareToken();
    $owner->forceFill(['print_requester_emails' => 'friend@example.com'])->save();

    return $owner;
}

it('sends everyone but the owner from the app pages to the print requests', function (string $url) {
    configuredOwner();

    $this->actingAs(user(['email' => 'friend@example.com']))->get($url)->assertRedirect(route('requests'));
})->with(['/', '/filaments/1', '/usage', '/spools', '/spools/export', '/spools/1', '/share-export', '/print-requests', '/print-requests/x/stl', '/suggestions', '/devices']);

it('keeps the full app and menu for the owner', function () {
    $owner = configuredOwner();

    $this->actingAs($owner)->get(route('spools'))->assertOk()
        ->assertSeeText(['Catalog', 'My spools', 'Usage', 'Share & export', 'Devices', 'API docs']);
});

it('treats every account as an owner while no owner is configured', function () {
    config(['access.owner_emails' => []]);

    $this->actingAs(user())->get(route('spools'))->assertOk();
});

it('brings others to the owner\'s share pages, with only those in the menu', function (string $route, string $sharePage) {
    $owner = configuredOwner();
    $url = route($sharePage, $owner->share_token);

    $this->actingAs(user(['email' => 'friend@example.com']))->get(route($route))->assertRedirect($url);

    $this->get($url)->assertOk()
        ->assertSee([route('requests'), route('requests.suggestions'), route('logout')], false)
        ->assertDontSee([route('spools'), route('usage'), route('devices'), route('share-export'), route('docs.api')], false)
        ->assertDontSee('aria-label="Share link"', false);
})->with([
    'print requests' => ['requests', 'share'],
    'suggestions' => ['requests.suggestions', 'share.suggestions'],
]);

it('lets someone who is not approved ask for access, not send a request', function () {
    $owner = configuredOwner();

    $this->actingAs(user(['email' => 'stranger@example.org']))->get(route('share', $owner->share_token))->assertOk()
        ->assertSee('Ask Olivia for access')
        ->assertDontSee(route('share.print-requests.store', $owner->share_token), false);
});

it('says no requests are taken while the owner has no share link', function () {
    configuredOwner()->stopSharing();

    $this->actingAs(user())->get(route('requests'))->assertOk()->assertSee('No print requests or suggestions are taken right now.');
});

it('ends an SSO sign-in of someone else on the print requests', function () {
    configuredOwner();
    config(['services.sso.provider' => 'oidc', 'access.allowed_emails' => ['*']]);
    Socialite::fake('oidc', (new SocialiteUser)->map(['id' => 'sub-1', 'name' => 'Friend', 'email' => 'friend@example.com']));

    $this->followingRedirects()->get(route('sso.callback'))->assertOk()->assertSee('Request a print from Olivia');
});

it('refuses Livewire actions of someone who is not an owner', function (string $page) {
    configuredOwner();
    $friend = user(['email' => 'friend@example.com']);
    config(['access.owner_emails' => ['friend@example.com']]);
    $html = $this->actingAs($friend)->get(route($page))->assertOk()->getContent();
    preg_match('/wire:snapshot="([^"]+)"/', $html, $snapshot);
    $payload = ['components' => [['snapshot' => html_entity_decode($snapshot[1]), 'updates' => [], 'calls' => []]]];
    $send = fn () => $this->withHeaders(['X-Livewire' => '1'])->postJson(Livewire::getUpdateUri(), $payload);
    $send()->assertOk();
    Livewire::flushState(); // As Octane does between requests.

    config(['access.owner_emails' => ['owner@example.com']]);

    $send()->assertForbidden();
})->with(['spools', 'devices']);

it('answers 403 to API and MCP tokens of someone who is not an owner', function (string $method, string $url) {
    configuredOwner();
    Sanctum::actingAs(user(['email' => 'friend@example.com']), ['*']);

    $this->json($method, $url)->assertForbidden()
        ->assertJsonPath('message', 'This account can only send print requests and suggestions.');
})->with([
    'API' => ['GET', '/api/v1/spools'],
    'MCP' => ['POST', '/mcp'],
]);

it('closes share links of accounts that are not an owner', function () {
    configuredOwner();
    $other = user(['email' => 'friend@example.com']);
    $other->rotateShareToken();
    $other->forceFill(['print_requester_emails' => '*'])->save();

    $this->get(route('share', $other->share_token))->assertNotFound();
    $this->get(route('share.suggestions', $other->share_token))->assertNotFound();
    $this->getJson("/api/v1/share/{$other->share_token}")->assertNotFound();
});
