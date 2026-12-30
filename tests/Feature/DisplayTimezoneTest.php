<?php

use App\Actions\UsageStats;
use App\Enums\SpoolEventType;
use App\Livewire\PrintRequests;
use App\Models\PrintRequest;
use App\Models\Spool;
use App\Models\SpoolEvent;
use Livewire\Livewire;

it('shows times in the display timezone, with summer time, and stores them in UTC', function (string $utc, string $shown) {
    config(['app.display_timezone' => 'Europe/Amsterdam']);
    $this->travelTo($utc);
    $owner = user();
    $request = PrintRequest::factory()->for($owner)->create(['notes' => null]);
    $request->addMessage('Ready on Friday', fromOwner: true);

    $page = Livewire::actingAs($owner)->withQueryParams(['request' => $request->uuid])->test(PrintRequests::class);

    // Once above the chat, once on the message.
    expect(substr_count($page->html(), $shown))->toBe(2)
        ->and($request->messages()->sole()->getRawOriginal('created_at'))->toBe($utc);
})->with([
    'winter' => ['2026-12-30 19:29:00', '20:29'],
    'summer' => ['2026-07-30 19:29:00', '21:29'],
]);

it('counts usage in the month it was in the display timezone', function () {
    config(['app.display_timezone' => 'Europe/Amsterdam']);
    $this->travelTo('2026-12-30 12:00:00');
    $owner = user();
    $spool = Spool::factory()->for($owner)->create();
    SpoolEvent::query()->delete();

    // Half past midnight on 1 December, and half past eleven in the evening on 30 November.
    foreach (['2026-11-30 23:30:00', '2026-11-30 22:30:00'] as $at) {
        $event = $spool->events()->make(['type' => SpoolEventType::UsedUp]);
        $event->forceFill(['created_at' => $at])->save();
    }

    expect(collect(app(UsageStats::class)->monthly($owner, 2))->pluck('used_up', 'month')->all())
        ->toBe(['2026-11' => 1, '2026-12' => 1])
        ->and(app(UsageStats::class)->monthly($owner, 1)[0]['used_up'])->toBe(1);
});
