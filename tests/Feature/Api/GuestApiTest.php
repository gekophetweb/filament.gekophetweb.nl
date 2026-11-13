<?php

use App\Enums\AccessRequestStatus;
use App\Models\AccessRequest;
use App\Models\ShareGuest;
use App\Models\User;
use App\Notifications\AccessRequested;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

/** An owner whose share link takes requests from the given list. */
function guestOwner(string $allowList = 'sam@example.com', array $attributes = []): User
{
    $owner = user(['name' => 'Jaap', 'emails_print_requests' => true, ...$attributes]);
    $owner->rotateShareToken();
    $owner->forceFill(['print_requester_emails' => $allowList])->save();

    return $owner;
}

/** A real guest token for the owner's current link, as the app would hold it. */
function guestToken(User $owner, string $email = 'sam@example.com', string $name = 'Sam'): string
{
    return ShareGuest::for($owner, $email, $name)->issueToken('Pixel 8');
}

function shareApi(User|string $owner, string $path = ''): string
{
    return '/api/v1/share/'.($owner instanceof User ? $owner->share_token : $owner).$path;
}

it('refuses guest tokens on every owner endpoint', function (string $method, string $url) {
    $owner = user(['share_token' => str_repeat('a', 40)]);
    Sanctum::actingAs(ShareGuest::factory()->for($owner, 'owner')->create(), ['share:guest']);

    $this->json($method, $url)->assertUnauthorized();
})->with([
    ['GET', '/api/v1/me'],
    ['GET', '/api/v1/spools'],
    ['GET', '/api/v1/catalog'],
    ['GET', '/api/v1/print-requests'],
    ['GET', '/api/v1/suggestions'],
    ['GET', '/api/v1/access-requests'],
]);

it('keeps owner tokens working', function () {
    Sanctum::actingAs(user(), ['spools:read']);

    $this->getJson('/api/v1/me')->assertOk();
});

it('describes the link without signing in', function () {
    $owner = guestOwner();

    $this->getJson(shareApi($owner))->assertOk()
        ->assertJsonPath('data.owner_name', 'Jaap')
        ->assertJsonPath('data.limits.max_colors', 4)
        ->assertJsonPath('data.limits.code_length', 6)
        ->assertJsonPath('data.estimate.spool_grams', 1000)
        ->assertJsonPath('data.estimate.material', 'PLA')
        ->assertJsonPath('data.estimate.currency', 'EUR')
        ->assertJsonMissingPath('data.owner_email');
    $this->getJson(shareApi(str_repeat('b', 40)))->assertNotFound();
});

it('answers 404 for a link that takes no requests', function () {
    $owner = guestOwner('');

    $this->getJson(shareApi($owner))->assertNotFound();
});

it('stops a guest token when the owner makes a new link', function () {
    $owner = guestOwner();
    $token = guestToken($owner);
    $this->withToken($token)->getJson(shareApi($owner, '/me'))->assertOk();

    $owner->rotateShareToken();
    app('auth')->forgetGuards();

    $this->withToken($token)->getJson(shareApi($owner, '/me'))->assertUnauthorized();
});

it('does not accept a guest token on another owner\'s link', function () {
    $token = guestToken(guestOwner());
    $other = guestOwner();

    $this->withToken($token)->getJson(shareApi($other, '/me'))->assertUnauthorized();
});

it('reports access as allowed, pending, declined or none', function () {
    $owner = guestOwner('sam@example.com');
    AccessRequest::factory()->for($owner)->create(['email' => 'pending@example.com']);
    AccessRequest::factory()->for($owner)->declined()->create(['email' => 'declined@example.com']);

    $access = function (string $email) use ($owner): ?string {
        app('auth')->forgetGuards();

        return $this->withToken(guestToken($owner, $email))->getJson(shareApi($owner, '/me'))->assertOk()->json('data.access');
    };

    expect($access('Sam@Example.com'))->toBe('allowed')
        ->and($access('pending@example.com'))->toBe('pending')
        ->and($access('declined@example.com'))->toBe('declined')
        ->and($access('new@example.com'))->toBe('none');
});

it('lets a guest who is not on the list ask for access once', function () {
    Notification::fake();
    $owner = guestOwner();
    $token = guestToken($owner, 'robin@example.org', 'Robin');

    $this->withToken($token)->postJson(shareApi($owner, '/access-request'), ['message' => 'Sam sent me'])
        ->assertCreated()
        ->assertJsonPath('data.access', 'pending');
    $this->withToken($token)->postJson(shareApi($owner, '/access-request'), ['message' => 'Again'])
        ->assertOk()
        ->assertJsonPath('data.access', 'pending');

    expect(AccessRequest::sole())->email->toBe('robin@example.org')->message->toBe('Sam sent me')
        ->status->toBe(AccessRequestStatus::Pending);
    Notification::assertSentToTimes($owner, AccessRequested::class, 1);
});

it('refuses an access request from a guest who is already allowed', function () {
    $owner = guestOwner();

    $this->withToken(guestToken($owner))->postJson(shareApi($owner, '/access-request'))->assertUnprocessable();
    expect(AccessRequest::count())->toBe(0);
});

it('signs out by deleting only this token', function () {
    $owner = guestOwner();
    $guest = ShareGuest::for($owner, 'sam@example.com', 'Sam');
    $phone = $guest->issueToken('Phone');
    $tablet = $guest->issueToken('Tablet');

    $this->withToken($phone)->deleteJson(shareApi($owner, '/session'))->assertNoContent();
    app('auth')->forgetGuards();

    $this->withToken($phone)->getJson(shareApi($owner, '/me'))->assertUnauthorized();
    app('auth')->forgetGuards();
    $this->withToken($tablet)->getJson(shareApi($owner, '/me'))->assertOk();
});
