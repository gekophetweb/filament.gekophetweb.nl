<?php

use App\Models\ShareGuest;
use Laravel\Sanctum\Sanctum;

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
