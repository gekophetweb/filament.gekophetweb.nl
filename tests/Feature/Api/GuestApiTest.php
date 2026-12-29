<?php

use App\Enums\AccessRequestStatus;
use App\Models\AccessRequest;
use App\Models\FilamentProduct;
use App\Models\PrintRequest;
use App\Models\ShareGuest;
use App\Models\Spool;
use App\Models\Suggestion;
use App\Models\User;
use App\Notifications\AccessRequested;
use App\Notifications\PrintRequesterCode;
use App\Notifications\PrintRequestReceived;
use App\Notifications\SuggestionReceived;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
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
    $oldLink = $owner->share_token;
    $this->withToken($token)->getJson(shareApi($oldLink, '/me'))->assertOk();

    $owner->rotateShareToken();
    app('auth')->forgetGuards();

    // The app keeps calling the link it signed in on.
    $this->withToken($token)->getJson(shareApi($oldLink, '/me'))->assertUnauthorized();
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson(shareApi($owner, '/me'))->assertUnauthorized();
});

it('stops a guest token when the owner stops sharing', function () {
    $owner = guestOwner();
    $token = guestToken($owner);
    $oldLink = $owner->share_token;

    $owner->stopSharing();

    $this->withToken($token)->getJson(shareApi($oldLink, '/me'))->assertUnauthorized();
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

/** Ask for a code like the app does; returns the challenge. */
function askForCode(User $owner, string $email = 'sam@example.com', string $name = 'Sam'): string
{
    return test()->postJson(shareApi($owner, '/email-code'), ['name' => $name, 'email' => $email])
        ->assertAccepted()->json('challenge');
}

/** The code mailed to this email, read from the faked notification. */
function mailedCode(string $email = 'sam@example.com'): string
{
    $code = null;
    Notification::assertSentOnDemand(PrintRequesterCode::class, function (PrintRequesterCode $notification, array $channels, AnonymousNotifiable $notifiable) use ($email, &$code) {
        if (array_key_exists($email, $notifiable->routes['mail'])) {
            $code = $notification->code;
        }

        return $code !== null;
    });

    return $code;
}

it('answers the same for allowed and unknown emails, and mails only allowed ones', function () {
    Notification::fake();
    $owner = guestOwner();

    $allowed = $this->postJson(shareApi($owner, '/email-code'), ['name' => 'Sam', 'email' => 'sam@example.com'])->assertAccepted();
    $unknown = $this->postJson(shareApi($owner, '/email-code'), ['name' => 'Eve', 'email' => 'eve@example.com'])->assertAccepted();

    expect(array_keys($allowed->json()))->toBe(array_keys($unknown->json()))
        ->and($allowed->json('challenge'))->toHaveLength(40)
        ->and($allowed->json('challenge'))->not->toBe($unknown->json('challenge'));
    Notification::assertSentOnDemandTimes(PrintRequesterCode::class, 1);
    mailedCode('sam@example.com');
});

it('issues a guest token for the right code', function () {
    Notification::fake();
    $owner = guestOwner();
    $challenge = askForCode($owner, 'Sam@Example.com');

    $response = $this->postJson(shareApi($owner, '/email-code/verify'), ['challenge' => $challenge, 'code' => mailedCode('sam@example.com'), 'device_name' => 'Pixel 8'])
        ->assertCreated()
        ->assertJsonPath('guest.email', 'sam@example.com')
        ->assertJsonPath('guest.name', 'Sam')
        ->assertJsonPath('access', 'allowed');

    $this->withToken($response->json('token'))->getJson(shareApi($owner, '/me'))->assertOk()->assertJsonPath('data.email', 'sam@example.com');
});

it('refuses a wrong code and stops after five attempts', function () {
    Notification::fake();
    $owner = guestOwner();
    $challenge = askForCode($owner);
    $verify = fn (string $code) => $this->postJson(shareApi($owner, '/email-code/verify'), ['challenge' => $challenge, 'code' => $code, 'device_name' => 'Pixel']);
    $wrong = mailedCode() === '000000' ? '111111' : '000000';

    foreach (range(1, 5) as $attempt) {
        $verify($wrong)->assertUnprocessable()->assertJsonValidationErrors(['code' => 'not right']);
    }

    $verify(mailedCode())->assertUnprocessable()->assertJsonValidationErrors(['code' => 'expired']);
    expect(ShareGuest::count())->toBe(0);
});

it('refuses an expired challenge', function () {
    Notification::fake();
    $owner = guestOwner();
    $challenge = askForCode($owner);

    $this->travel(16)->minutes();

    $this->postJson(shareApi($owner, '/email-code/verify'), ['challenge' => $challenge, 'code' => mailedCode(), 'device_name' => 'Pixel'])
        ->assertUnprocessable()->assertJsonValidationErrors(['code' => 'expired']);
});

it('never verifies a challenge for an email that is not allowed', function () {
    Notification::fake();
    $owner = guestOwner();
    $challenge = askForCode($owner, 'eve@example.com', 'Eve');

    foreach (['000000', '123456', '999999'] as $code) {
        $this->postJson(shareApi($owner, '/email-code/verify'), ['challenge' => $challenge, 'code' => $code, 'device_name' => 'Pixel'])
            ->assertUnprocessable();
    }
    expect(ShareGuest::count())->toBe(0);
});

/** A filament the owner has an active spool of, so the share link offers it. */
function inStockColor(User $owner, array $attributes = []): FilamentProduct
{
    $product = FilamentProduct::factory()->create($attributes);
    Spool::factory()->for($owner)->create(['filament_product_id' => $product->id]);

    return $product;
}

it('answers 403 with the access state on allowed-only routes', function () {
    $owner = guestOwner();

    $this->withToken(guestToken($owner, 'robin@example.org'))->getJson(shareApi($owner, '/colors'))
        ->assertForbidden()
        ->assertJsonPath('access', 'none');
});

it('stops a guest taken off the list at once', function () {
    $owner = guestOwner();
    $token = guestToken($owner);
    $this->withToken($token)->getJson(shareApi($owner, '/print-requests'))->assertOk();

    $owner->forceFill(['print_requester_emails' => 'someone@example.com'])->save();
    app('auth')->forgetGuards();

    $this->withToken($token)->getJson(shareApi($owner, '/print-requests'))->assertForbidden();
});

it('lists only in-stock colours with their spool count, without prices', function () {
    $owner = guestOwner();
    $jade = inStockColor($owner, ['article_name' => 'Jade White', 'color_hex' => '#FFFFFF']);
    FilamentProduct::factory()->create(['article_name' => 'Not stocked']);

    $response = $this->withToken(guestToken($owner))->getJson(shareApi($owner, '/colors'))->assertOk();

    expect($response->json('data.*.article_name'))->toBe(['Jade White'])
        ->and(array_keys($response->json('data.0')))->toEqualCanonicalizing(['id', 'article_name', 'article_number', 'material', 'color_hex', 'color_hex_2', 'in_stock'])
        ->and($response->json('data.0.in_stock'))->toBe(1)
        ->and($response->json('data.0.id'))->toBe($jade->id);
});

it('sends a print request with an STL and colours', function () {
    Storage::fake('local');
    Notification::fake();
    $owner = guestOwner();
    $jade = inStockColor($owner);

    $response = $this->withToken(guestToken($owner, 'sam@example.com', 'Sam'))->post(shareApi($owner, '/print-requests'), [
        'stl' => UploadedFile::fake()->createWithContent('cube.stl', 'solid cube'),
        'colors' => [$jade->id],
        'notes' => 'Two please',
    ], ['Accept' => 'application/json'])->assertCreated();

    $response->assertJsonPath('data.stl.name', 'cube.stl')
        ->assertJsonPath('data.colors.0.id', $jade->id)
        ->assertJsonPath('data.notes', 'Two please')
        ->assertJsonPath('data.status', 'open')
        ->assertJsonMissingPath('data.private_note')
        ->assertJsonMissingPath('data.read_at')
        ->assertJsonMissingPath('data.stl.download_url');
    $printRequest = PrintRequest::sole();
    expect($printRequest)->requester_name->toBe('Sam')->requester_email->toBe('sam@example.com');
    Storage::disk('local')->assertExists($printRequest->stl_path);
    Notification::assertSentTo($owner, PrintRequestReceived::class);
});

it('refuses a request without an STL or link, a non-STL file, or a colour that is not in stock', function () {
    Storage::fake('local');
    $owner = guestOwner();
    $token = guestToken($owner);
    $notStocked = FilamentProduct::factory()->create();
    $send = fn (array $data) => $this->withToken($token)->post(shareApi($owner, '/print-requests'), $data, ['Accept' => 'application/json']);

    $send(['notes' => 'Nothing'])->assertUnprocessable()->assertJsonValidationErrors(['stl', 'model_url']);
    $send(['stl' => UploadedFile::fake()->create('model.obj', 10)])->assertUnprocessable()->assertJsonValidationErrors('stl');
    config(['access.print_request_max_upload_mb' => 1]);
    $send(['stl' => UploadedFile::fake()->create('big.stl', 1025)])->assertUnprocessable()->assertJsonValidationErrors('stl');
    $send(['model_url' => 'https://example.com/m', 'colors' => [$notStocked->id]])->assertUnprocessable()->assertJsonValidationErrors('colors.0');

    expect(PrintRequest::count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('shows a guest only their own requests, matching email case-insensitively', function () {
    $owner = guestOwner('sam@example.com');
    PrintRequest::factory()->for($owner)->create(['requester_email' => 'sam@example.com', 'model_url' => 'https://example.com/mine', 'private_note' => 'secret']);
    PrintRequest::factory()->for($owner)->create(['requester_email' => 'eve@example.com', 'model_url' => 'https://example.com/eve']);

    $response = $this->withToken(guestToken($owner, 'Sam@Example.com'))->getJson(shareApi($owner, '/print-requests'))->assertOk();

    expect($response->json('data.*.model_url'))->toBe(['https://example.com/mine'])
        ->and($response->json('data.0'))->not->toHaveKeys(['private_note', 'read_at', 'requester_email']);
});

it('deletes only the guest\'s own request', function () {
    $owner = guestOwner();
    $mine = PrintRequest::factory()->for($owner)->create(['requester_email' => 'sam@example.com']);
    $eves = PrintRequest::factory()->for($owner)->create(['requester_email' => 'eve@example.com']);
    $token = guestToken($owner);

    $this->withToken($token)->deleteJson(shareApi($owner, "/print-requests/{$eves->uuid}"))->assertNotFound();
    $this->withToken($token)->deleteJson(shareApi($owner, "/print-requests/{$mine->uuid}"))->assertNoContent();

    expect(PrintRequest::pluck('id')->all())->toBe([$eves->id]);
});

it('sends a suggestion and notifies the owner', function () {
    Notification::fake();
    $owner = guestOwner();

    $this->withToken(guestToken($owner, 'sam@example.com', 'Sam'))->postJson(shareApi($owner, '/suggestions'), ['body' => ' Glow-in-the-dark PLA? '])
        ->assertCreated()
        ->assertJsonPath('data.body', 'Glow-in-the-dark PLA?')
        ->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.messages', []);

    expect(Suggestion::sole())->requester_email->toBe('sam@example.com')->requester_name->toBe('Sam');
    Notification::assertSentTo($owner, SuggestionReceived::class);
});

it('lists own suggestions with their conversation', function () {
    $owner = guestOwner();
    $mine = Suggestion::factory()->for($owner)->create(['requester_email' => 'sam@example.com', 'body' => 'Mine']);
    $mine->addMessage('Good idea', fromOwner: true);
    $mine->addMessage('Thanks!', fromOwner: false);
    Suggestion::factory()->for($owner)->create(['requester_email' => 'eve@example.com', 'body' => 'Eve\'s']);

    $response = $this->withToken(guestToken($owner))->getJson(shareApi($owner, '/suggestions'))->assertOk();

    expect($response->json('data.*.body'))->toBe(['Mine'])
        ->and($response->json('data.0.messages.*.body'))->toBe(['Good idea', 'Thanks!'])
        ->and($response->json('data.0.messages.*.from_owner'))->toBe([true, false])
        ->and($response->json('data.0'))->not->toHaveKeys(['read_at', 'requester_email']);
});

it('answers in the conversation of an own suggestion only', function () {
    Notification::fake();
    $owner = guestOwner();
    $mine = Suggestion::factory()->for($owner)->create(['requester_email' => 'sam@example.com']);
    $eves = Suggestion::factory()->for($owner)->create(['requester_email' => 'eve@example.com']);
    $token = guestToken($owner);

    $this->withToken($token)->postJson(shareApi($owner, "/suggestions/{$mine->uuid}/messages"), ['body' => 'More colours too'])
        ->assertCreated()
        ->assertJsonPath('data.from_owner', false)
        ->assertJsonPath('data.body', 'More colours too');
    $this->withToken($token)->postJson(shareApi($owner, "/suggestions/{$eves->uuid}/messages"), ['body' => 'Hi'])->assertNotFound();

    expect($mine->messages()->count())->toBe(1)->and($eves->messages()->count())->toBe(0);
    Notification::assertSentTo($owner, SuggestionReceived::class);
});

it('deletes an own suggestion', function () {
    $owner = guestOwner();
    $mine = Suggestion::factory()->for($owner)->create(['requester_email' => 'sam@example.com']);
    $eves = Suggestion::factory()->for($owner)->create(['requester_email' => 'eve@example.com']);
    $token = guestToken($owner);

    $this->withToken($token)->deleteJson(shareApi($owner, "/suggestions/{$eves->uuid}"))->assertNotFound();
    $this->withToken($token)->deleteJson(shareApi($owner, "/suggestions/{$mine->uuid}"))->assertNoContent();

    expect(Suggestion::pluck('id')->all())->toBe([$eves->id]);
});

it('requires a body', function () {
    $owner = guestOwner();

    $this->withToken(guestToken($owner))->postJson(shareApi($owner, '/suggestions'), ['body' => ''])
        ->assertUnprocessable()->assertJsonValidationErrors('body');
});
