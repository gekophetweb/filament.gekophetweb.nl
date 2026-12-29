<?php

use App\Livewire\PrintRequests;
use App\Livewire\Suggestions;
use App\Models\PrintRequest;
use App\Models\ShareGuest;
use App\Models\Suggestion;
use App\Models\User;
use App\Notifications\PrintRequestAnswered;
use App\Notifications\PrintRequestReplied;
use App\Support\PrintRequester;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/** An owner whose share link takes requests, with sam@example.com signed in on it. */
function chatOwner(string $allowList = '*'): User
{
    $owner = user();
    $owner->rotateShareToken();
    $owner->forceFill(['print_requester_emails' => $allowList])->save();
    chatAs('sam@example.com');

    return $owner;
}

function chatAs(string $email): void
{
    test()->withSession([PrintRequester::SESSION_KEY => ['email' => $email, 'name' => 'Sam']]);
}

function chatRequest(User $owner, array $attributes = []): PrintRequest
{
    return PrintRequest::factory()->for($owner)->create(['requester_email' => 'sam@example.com', 'requester_name' => 'Sam', ...$attributes]);
}

function chatUrl(User $owner, PrintRequest|Suggestion $thread): string
{
    return route($thread instanceof PrintRequest ? 'share.print-requests.messages' : 'share.suggestions.messages', [$owner->share_token, $thread->uuid]);
}

/** A closed tetrahedron of 10 mm, so it has a volume to estimate from. */
function tetrahedronStl(): string
{
    $facet = fn (string ...$corners): string => "facet normal 0 0 0\nouter loop\n".implode('', array_map(fn ($c) => "vertex {$c}\n", $corners))."endloop\nendfacet\n";

    return "solid t\n".$facet('0 0 0', '0 10 0', '10 0 0').$facet('0 0 0', '10 0 0', '0 0 10')
        .$facet('0 0 0', '0 0 10', '0 10 0').$facet('10 0 0', '0 10 0', '0 0 10')."endsolid t\n";
}

beforeEach(function () {
    Storage::fake('local');
    Notification::fake();
});

it('lets the requester write first in the chat on their print request', function () {
    $owner = chatOwner();
    $request = chatRequest($owner, ['read_at' => now()]);

    $this->post(route('share.print-requests.answer', [$owner->share_token, $request]), ['body' => 'Can it be blue?'])
        ->assertRedirect($owner->shareUrl()."#request-{$request->uuid}");

    expect($request->messages()->sole())->from_owner->toBeFalse()->body->toBe('Can it be blue?')
        ->and($request->fresh()->isUnread())->toBeTrue();
    Notification::assertSentTo($owner, PrintRequestAnswered::class, function (PrintRequestAnswered $notification) use ($owner, $request) {
        $mail = $notification->toMail($owner);

        return in_array('Can it be blue?', $mail->introLines, true)
            && $mail->replyTo === [['sam@example.com', 'Sam']]
            && $mail->actionUrl === route('print-requests', ['request' => $request->uuid]);
    });
});

it('answers an open chat with its messages, escaped', function () {
    $owner = chatOwner();
    $request = chatRequest($owner, ['notes' => 'Two please']);

    $this->post(route('share.print-requests.answer', [$owner->share_token, $request]), ['body' => '<script>alert(1)</script>'], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertSeeInOrder(['Two please', '&lt;script&gt;alert(1)&lt;/script&gt;'], false)
        ->assertDontSee('<script>', false);
});

it('shows the requester a new message as unread until they open the chat', function (PrintRequest|Suggestion $thread) {
    $owner = $thread->user;
    $page = route($thread instanceof PrintRequest ? 'share' : 'share.suggestions', $owner->share_token);
    $thread->addMessage('Which size?', fromOwner: true);
    $lastActivity = $thread->fresh()->updated_at;
    $this->travel(5)->minutes();

    $this->get($page)->assertOk()->assertSee(['New message', '1 unread']);
    $this->get(chatUrl($owner, $thread))->assertOk()->assertSee(['Which size?', $owner->name]);

    $this->get($page)->assertOk()->assertDontSee(['New message', '1 unread']);
    expect($thread->fresh()->updated_at->equalTo($lastActivity))->toBeTrue();
})->with([
    'print request' => [fn () => chatRequest(chatOwner())],
    'suggestion' => [fn () => Suggestion::factory()->for(chatOwner())->create(['requester_email' => 'sam@example.com'])],
]);

it('keeps a chat to its requester on that link', function (PrintRequest|Suggestion $thread, string $email, int $status) {
    $owner = $thread->user;
    $answer = route($thread instanceof PrintRequest ? 'share.print-requests.answer' : 'share.suggestions.answer', [$owner->share_token, $thread->uuid]);
    $owner->forceFill(['print_requester_emails' => 'eve@example.com'])->save();
    chatAs($email);

    $this->get(chatUrl($owner, $thread))->assertStatus($status);
    $this->post($answer, ['body' => 'Hi'])->assertStatus($status);

    expect($thread->messages()->count())->toBe(0);
})->with([
    'print request' => [fn () => chatRequest(chatOwner())],
    'suggestion' => [fn () => Suggestion::factory()->for(chatOwner())->create(['requester_email' => 'sam@example.com'])],
])->with([
    'someone else' => ['eve@example.com', 404],
    'no longer allowed' => ['sam@example.com', 403],
]);

it('refuses chat messages from a visitor who is not signed in', function () {
    $owner = chatOwner();
    $request = chatRequest($owner);
    $this->flushSession();

    $this->get(chatUrl($owner, $request))->assertNotFound();
    $this->post(route('share.print-requests.answer', [$owner->share_token, $request]), ['body' => 'Hi'])->assertNotFound();
    expect($request->messages()->count())->toBe(0);
});

it('makes an updated file the one to print and keeps the earlier one for the owner', function () {
    $owner = chatOwner();
    $this->post(route('share.print-requests.store', $owner->share_token), [
        'requester_name' => 'Sam', 'stl' => UploadedFile::fake()->createWithContent('v1.zip', chatZip()),
    ])->assertSessionHasNoErrors();
    $request = $owner->printRequests()->sole();
    $firstPath = $request->stl_path;

    $this->post(route('share.print-requests.answer', [$owner->share_token, $request]), [
        'stl' => UploadedFile::fake()->createWithContent('v2.stl', tetrahedronStl()),
    ])->assertSessionHasNoErrors();

    $request->refresh();
    [$first, $second] = $request->files->all();
    expect($request)->stl_original_name->toBe('v2.stl')->stl_dimensions->toEqual([10, 10, 10])
        ->and($request->stl_volume)->toEqualWithDelta(166.7, 0.1)
        ->and($request->stl_path)->toBe($second->path)->not->toBe($firstPath)
        ->and($request->messages->sole()->body)->toBeNull();

    $this->actingAs($owner)->get(route('print-requests.stl', $request))->assertDownload('v2.stl');
    $this->get(route('print-requests.file', [$request, $first]))->assertDownload('v1.zip');
    Livewire::actingAs($owner)->test(PrintRequests::class)->call('open', $request->uuid)
        ->assertSeeInOrder(['v1.zip', 'earlier version', 'v2.stl', 'current file']);

    $request->delete();
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

/** The bytes of a ZIP with one model in it. */
function chatZip(): string
{
    $path = tempnam(sys_get_temp_dir(), 'zip');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('lid.stl', 'solid lid');
    $zip->close();
    $contents = (string) file_get_contents($path);
    unlink($path);

    return $contents;
}

it('lets only the owner download a file, and only through its own request', function () {
    $owner = chatOwner();
    $request = chatRequest($owner);
    $this->post(route('share.print-requests.answer', [$owner->share_token, $request]), ['stl' => UploadedFile::fake()->createWithContent('v2.stl', 'solid')]);
    $file = $request->files()->sole();
    $other = chatRequest($owner);

    $this->get(route('print-requests.file', [$request, $file]))->assertRedirect(route('login'));
    $this->actingAs(user())->get(route('print-requests.file', [$request, $file]))->assertNotFound();
    $this->actingAs($owner)->get(route('print-requests.file', [$other, $file]))->assertNotFound();
});

it('refuses an empty message and files that are not an STL or ZIP', function (array $input, string $field) {
    $owner = chatOwner();
    $request = chatRequest($owner);

    $this->post(route('share.print-requests.answer', [$owner->share_token, $request]), $input, ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    expect($request->messages()->count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'nothing' => [[], 'body'],
    'too long' => [['body' => str_repeat('a', PrintRequest::MAX_MESSAGE_LENGTH + 1)], 'body'],
    'other file type' => [fn () => ['stl' => UploadedFile::fake()->create('page.html', 1)], 'stl'],
    'not really a ZIP' => [fn () => ['stl' => UploadedFile::fake()->createWithContent('parts.zip', 'nope')], 'stl'],
]);

it('limits chat messages, and files with them, per hour', function () {
    config(['access.rate_limits.chat_messages_per_hour' => 2, 'access.rate_limits.print_requests_per_hour' => 1]);
    $owner = chatOwner();
    $url = route('share.print-requests.answer', [$owner->share_token, chatRequest($owner)]);
    $file = fn () => ['stl' => UploadedFile::fake()->createWithContent('v2.stl', 'solid')];

    $this->post($url, $file())->assertRedirect();
    $this->post($url, $file())->assertTooManyRequests();
    $this->post($url, ['body' => 'Two'])->assertRedirect();
    $this->post($url, ['body' => 'Three'])->assertTooManyRequests();
});

it('emails the owner once until they read the chat', function () {
    $owner = chatOwner();
    $request = chatRequest($owner);
    $send = fn (string $body) => $this->post(route('share.print-requests.answer', [$owner->share_token, $request]), ['body' => $body]);

    $send('One');
    $send('Two');
    Notification::assertSentToTimes($owner, PrintRequestAnswered::class, 1);

    $request->fresh()->markRead();
    $send('Three');
    Notification::assertSentToTimes($owner, PrintRequestAnswered::class, 2);
});

it('emails the requester once until they read the chat', function () {
    $owner = chatOwner();
    $request = chatRequest($owner);
    $inbox = Livewire::actingAs($owner)->test(PrintRequests::class)->call('open', $request->uuid);

    $inbox->set('reply', 'One')->call('sendReply')->assertSee('Sent, and emailed to sam@example.com.');
    $inbox->set('reply', 'Two')->call('sendReply')->assertSee('already has an email');
    Notification::assertSentOnDemandTimes(PrintRequestReplied::class, 1);

    $request->fresh()->markReadByRequester();
    $inbox->set('reply', 'Three')->call('sendReply');
    Notification::assertSentOnDemandTimes(PrintRequestReplied::class, 2);
});

it('shows the owner new messages in an open chat and marks them read', function (string $inbox, PrintRequest|Suggestion $thread) {
    $page = Livewire::actingAs($thread->user)->test($inbox)->call('open', $thread->uuid);
    $thread->fresh()->addMessage('Any news?', fromOwner: false);

    $page->call('refreshChat')->assertSee('Any news?');

    expect($thread->fresh()->isUnread())->toBeFalse();
})->with([
    'print request' => [PrintRequests::class, fn () => chatRequest(chatOwner())],
    'suggestion' => [Suggestions::class, fn () => Suggestion::factory()->for(chatOwner())->create()],
]);

it('does not mark someone else\'s chat read', function (string $inbox, Model $thread) {
    Livewire::actingAs(user())->test($inbox)->set('selected', $thread->uuid)->call('refreshChat');

    expect($thread->fresh()->isUnread())->toBeTrue();
})->with([
    'print request' => [PrintRequests::class, fn () => PrintRequest::factory()->create()],
    'suggestion' => [Suggestions::class, fn () => Suggestion::factory()->create()],
]);

it('chats and sends an updated file through the guest API', function () {
    $owner = chatOwner();
    $request = chatRequest($owner);
    $eves = chatRequest($owner, ['requester_email' => 'eve@example.com']);
    $request->addMessage('Which size?', fromOwner: true);
    $token = ShareGuest::for($owner, 'sam@example.com', 'Sam')->issueToken('Pixel 8');
    $api = "/api/v1/share/{$owner->share_token}/print-requests";

    $this->withToken($token)->getJson($api)->assertOk()
        ->assertJsonPath('data.0.reply', 'Which size?')
        ->assertJsonPath('data.0.messages.0.from_owner', true);
    expect($request->fresh()->requester_unread)->toBeFalse();

    $this->withToken($token)->post("{$api}/{$request->uuid}/messages", [
        'body' => 'This one', 'stl' => UploadedFile::fake()->createWithContent('v2.stl', 'solid'),
    ], ['Accept' => 'application/json'])->assertCreated()
        ->assertJsonPath('data.body', 'This one')
        ->assertJsonPath('data.file.name', 'v2.stl');
    $this->withToken($token)->postJson("{$api}/{$eves->uuid}/messages", ['body' => 'Hi'])->assertNotFound();

    expect($request->fresh()->stl_original_name)->toBe('v2.stl')->and($eves->messages()->count())->toBe(0);
});

it('chats and downloads every file version through the owner API', function () {
    $owner = chatOwner();
    $request = chatRequest($owner);
    $this->post(route('share.print-requests.answer', [$owner->share_token, $request]), ['stl' => UploadedFile::fake()->createWithContent('v2.stl', 'solid')]);
    $someoneElses = PrintRequest::factory()->create();
    Sanctum::actingAs($owner, ['requests:read', 'requests:write']);

    $this->postJson("/api/v1/print-requests/{$request->uuid}/messages", ['body' => 'Looks good'])->assertCreated()
        ->assertJsonPath('data.from_owner', true)
        ->assertJsonPath('meta.emailed_to', 'sam@example.com');
    $this->postJson("/api/v1/print-requests/{$someoneElses->uuid}/messages", ['body' => 'Hi'])->assertNotFound();

    $response = $this->getJson("/api/v1/print-requests/{$request->uuid}")->assertOk()
        ->assertJsonPath('data.messages.*.body', [null, 'Looks good'])
        ->assertJsonPath('data.messages.0.file.name', 'v2.stl');
    $this->get($response->json('data.files.0.download_url'))->assertOk()->assertDownload('v2.stl');
});

it('turns existing replies and files into the chat', function () {
    $migration = require database_path('migrations/2026_12_29_100000_turn_requests_into_conversations.php');
    $request = PrintRequest::factory()->create(['stl_path' => 'print-requests/a.stl', 'stl_original_name' => 'a.stl', 'stl_size' => 5]);
    $request->addMessage('Older', fromOwner: true);
    $request->addMessage('Ready on Friday', fromOwner: true);

    $migration->down();
    expect(DB::table('print_requests')->value('reply'))->toBe('Ready on Friday');
    $migration->up();

    $request = PrintRequest::sole();
    expect($request->messages->sole())->from_owner->toBeTrue()->body->toBe('Ready on Friday')
        ->and($request->files->sole())->path->toBe('print-requests/a.stl')->original_name->toBe('a.stl')->print_request_message_id->toBeNull();
});
