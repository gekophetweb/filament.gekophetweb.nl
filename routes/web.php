<?php

use App\Http\Controllers\AccessRequestController;
use App\Http\Controllers\Auth\PrintRequesterEmailCodeController;
use App\Http\Controllers\Auth\PrintRequesterSignInController;
use App\Http\Controllers\Auth\SetupSignInTestController;
use App\Http\Controllers\Auth\SsoController;
use App\Http\Controllers\MailSettingsController;
use App\Http\Controllers\PrintRequestController;
use App\Http\Controllers\RequestPagesController;
use App\Http\Controllers\SpoolExportController;
use App\Http\Controllers\SuggestionController;
use App\Livewire\Catalog;
use App\Livewire\Devices;
use App\Livewire\FilamentDetail;
use App\Livewire\PrintRequests;
use App\Livewire\Setup;
use App\Livewire\ShareAndExport;
use App\Livewire\SpoolDetail;
use App\Livewire\Spools;
use App\Livewire\Suggestions;
use App\Livewire\Usage;
use Illuminate\Support\Facades\Route;

// First-run setup. EnsureSetupComplete keeps these local-only and returns 404 once setup is done.
Route::get('/setup', Setup::class)->middleware('throttle:login')->name('setup');
Route::get('/setup/test', [SetupSignInTestController::class, 'redirect'])->middleware('throttle:login')->name('setup.test');
Route::get('/setup/callback', [SetupSignInTestController::class, 'callback'])->middleware('throttle:sso-callback')->name('setup.callback');

// Mail settings once the app is set up, with the link from `php artisan setup:mail-url` (locally or through the tunnel).
Route::get('/mail-settings', [MailSettingsController::class, 'show'])->middleware('throttle:login')->name('mail-settings');
Route::post('/mail-settings', [MailSettingsController::class, 'update'])->middleware('throttle:login')->name('mail-settings.update');

// Only the login page and the SSO round trip are reachable without a session.
Route::middleware('guest')->group(function () {
    Route::get('/login', [SsoController::class, 'login'])->middleware('throttle:login')->name('login');
    Route::get('/auth/redirect', [SsoController::class, 'redirect'])->middleware('throttle:login')->name('sso.redirect');
    Route::get('/auth/callback', [SsoController::class, 'callback'])->middleware('throttle:sso-callback')->name('sso.callback');
});

// The share link is the print request page (still behind the web IP allow-list). It takes requests once the
// owner lists who may send them; requesters sign in through SSO first.
Route::get('/share/{token}', [PrintRequestController::class, 'create'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:share')->name('share');
Route::get('/share/{token}/print-request', [PrintRequestController::class, 'redirectToShare'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:share')->name('share.print-request');
Route::get('/share/{token}/sign-in', [PrintRequesterSignInController::class, 'redirect'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:login')->name('share.sign-in');
Route::get('/share/{token}/suggestions', [SuggestionController::class, 'index'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:share')->name('share.suggestions');
Route::post('/share/{token}/suggestions', [SuggestionController::class, 'store'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:suggestion')->name('share.suggestions.store');
Route::get('/share/{token}/suggestions/{suggestion}/messages', [SuggestionController::class, 'messages'])
    ->where('token', '[A-Za-z0-9]{40}')->whereUuid('suggestion')->middleware('throttle:chat-refresh')->name('share.suggestions.messages');
Route::post('/share/{token}/suggestions/{suggestion}/answers', [SuggestionController::class, 'answer'])
    ->where('token', '[A-Za-z0-9]{40}')->whereUuid('suggestion')->middleware('throttle:chat-message')->name('share.suggestions.answer');
Route::delete('/share/{token}/suggestions/{suggestion}', [SuggestionController::class, 'destroy'])
    ->where('token', '[A-Za-z0-9]{40}')->whereUuid('suggestion')->middleware('throttle:share')->name('share.suggestions.destroy');
Route::post('/share/{token}/access-requests', [AccessRequestController::class, 'store'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:suggestion')->name('share.access-requests.store');
Route::post('/share/{token}/email-code', [PrintRequesterEmailCodeController::class, 'send'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:print-request-code')->name('share.email-code');
Route::post('/share/{token}/email-code/verify', [PrintRequesterEmailCodeController::class, 'verify'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:login')->name('share.email-code.verify');
Route::post('/share/{token}/email-code/cancel', [PrintRequesterEmailCodeController::class, 'cancel'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:share')->name('share.email-code.cancel');
Route::post('/share/{token}/sign-out', [PrintRequesterSignInController::class, 'signOut'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:share')->name('share.sign-out');
Route::post('/share/{token}/print-requests', [PrintRequestController::class, 'store'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:print-request')->name('share.print-requests.store');
Route::get('/share/{token}/print-requests/{printRequest:uuid}/messages', [PrintRequestController::class, 'messages'])
    ->where('token', '[A-Za-z0-9]{40}')->whereUuid('printRequest')->middleware('throttle:chat-refresh')->name('share.print-requests.messages');
Route::post('/share/{token}/print-requests/{printRequest:uuid}/messages', [PrintRequestController::class, 'answer'])
    ->where('token', '[A-Za-z0-9]{40}')->whereUuid('printRequest')->middleware('throttle:chat-message')->name('share.print-requests.answer');
Route::delete('/share/{token}/print-requests/{printRequest:uuid}', [PrintRequestController::class, 'destroy'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:share')->name('share.print-requests.destroy');

// All that signed-in users who are not an owner (OWNER_EMAILS) can open, next to the share pages these lead to.
Route::middleware(['auth', 'throttle:web'])->group(function () {
    Route::get('/requests', [RequestPagesController::class, 'printRequests'])->name('requests');
    Route::get('/requests/suggestions', [RequestPagesController::class, 'suggestions'])->name('requests.suggestions');
    Route::post('/logout', [SsoController::class, 'logout'])->name('logout');
});

Route::middleware(['auth', 'throttle:web', 'owner-page'])->group(function () {
    Route::get('/', Catalog::class)->name('catalog');
    Route::get('/filaments/{product}', FilamentDetail::class)->name('filaments.show');
    Route::get('/usage', Usage::class)->name('usage');
    Route::get('/spools', Spools::class)->name('spools');
    Route::get('/spools/export', SpoolExportController::class)->name('spools.export');
    Route::get('/spools/{spool}', SpoolDetail::class)->name('spools.show');
    Route::get('/share-export', ShareAndExport::class)->name('share-export');
    Route::get('/print-requests', PrintRequests::class)->name('print-requests');
    Route::get('/suggestions', Suggestions::class)->name('suggestions');
    Route::get('/print-requests/{printRequest}/stl', [PrintRequestController::class, 'download'])->name('print-requests.stl');
    Route::get('/print-requests/{printRequest}/files/{file}', [PrintRequestController::class, 'downloadFile'])->whereNumber('file')->scopeBindings()->name('print-requests.file');
    Route::get('/devices', Devices::class)->name('devices');
});
