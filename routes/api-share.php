<?php

use App\Http\Controllers\Api\Share\EmailCodeController;
use App\Http\Controllers\Api\Share\GuestController;
use App\Http\Controllers\Api\Share\LinkController;
use App\Http\Controllers\Api\Share\PrintRequestController;
use App\Http\Controllers\Api\Share\SsoExchangeController;
use App\Http\Controllers\Api\Share\SuggestionController;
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
        Route::post('/sso/exchange', SsoExchangeController::class)->middleware('throttle:login');

        Route::middleware(['auth:sanctum', 'abilities:share:guest', 'share-guest'])->group(function () {
            Route::get('/me', [GuestController::class, 'me'])->middleware('throttle:share');
            Route::delete('/session', [GuestController::class, 'signOut'])->middleware('throttle:share');
            Route::post('/access-request', [GuestController::class, 'requestAccess'])->middleware('throttle:suggestion');

            Route::middleware('guest-allowed')->group(function () {
                Route::get('/colors', [PrintRequestController::class, 'colors'])->middleware('throttle:share');
                Route::get('/print-requests', [PrintRequestController::class, 'index'])->middleware('throttle:share');
                Route::post('/print-requests', [PrintRequestController::class, 'store'])->middleware('throttle:print-request');
                Route::delete('/print-requests/{uuid}', [PrintRequestController::class, 'destroy'])->whereUuid('uuid')->middleware('throttle:share');
                Route::post('/print-requests/{uuid}/messages', [PrintRequestController::class, 'answer'])->whereUuid('uuid')->middleware('throttle:chat-message');

                Route::get('/suggestions', [SuggestionController::class, 'index'])->middleware('throttle:share');
                Route::post('/suggestions', [SuggestionController::class, 'store'])->middleware('throttle:suggestion');
                Route::post('/suggestions/{uuid}/messages', [SuggestionController::class, 'answer'])->whereUuid('uuid')->middleware('throttle:chat-message');
                Route::delete('/suggestions/{uuid}', [SuggestionController::class, 'destroy'])->whereUuid('uuid')->middleware('throttle:share');
            });
        });
    });
