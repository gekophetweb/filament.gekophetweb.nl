<?php

use App\Http\Controllers\Api\Share\EmailCodeController;
use App\Http\Controllers\Api\Share\GuestController;
use App\Http\Controllers\Api\Share\LinkController;
use Illuminate\Support\Facades\Route;

// The share link for guests, mostly from the Android app: prefix /api/v1/share/{token} (required from routes/api.php).
// Behind the web IP allow-list, like the share page itself, not the API one.
Route::prefix('share/{token}')
    ->where(['token' => '[A-Za-z0-9]{40}'])
    ->middleware(['ip:web', 'auth-failures', 'throttle-ip:api-ip'])
    ->group(function () {
        Route::get('/', LinkController::class)->middleware('throttle:share');
        Route::post('/email-code', [EmailCodeController::class, 'send'])->middleware('throttle:print-request-code');
        Route::post('/email-code/verify', [EmailCodeController::class, 'verify'])->middleware('throttle:login');

        Route::middleware(['auth:sanctum', 'abilities:share:guest', 'share-guest'])->group(function () {
            Route::get('/me', [GuestController::class, 'me'])->middleware('throttle:share');
            Route::delete('/session', [GuestController::class, 'signOut'])->middleware('throttle:share');
            Route::post('/access-request', [GuestController::class, 'requestAccess'])->middleware('throttle:suggestion');

            Route::middleware('guest-allowed')->group(function () {
                // Print requests and suggestions follow.
            });
        });
    });
