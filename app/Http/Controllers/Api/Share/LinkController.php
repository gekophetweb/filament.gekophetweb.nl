<?php

namespace App\Http\Controllers\Api\Share;

use App\Http\Controllers\Auth\PrintRequesterEmailCodeController;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureShareGuest;
use App\Models\AccessRequest;
use App\Models\PrintRequest;
use App\Models\Suggestion;
use App\Support\FilamentEstimate;
use Illuminate\Http\JsonResponse;

/**
 * What the app needs to know about a share link before anyone signs in: whose link it is, the limits of the
 * forms, and the settings to estimate an STL's filament on the phone (as resources/js/stl-estimate.js does).
 */
class LinkController extends Controller
{
    public function __invoke(string $token): JsonResponse
    {
        $owner = EnsureShareGuest::owner($token);

        return response()->json(['data' => [
            'owner_name' => $owner->name,
            'limits' => [
                'max_colors' => PrintRequest::MAX_COLORS,
                'max_upload_mb' => (int) config('access.print_request_max_upload_mb'),
                'notes_max' => 2000,
                'suggestion_max' => Suggestion::MAX_LENGTH,
                'access_message_max' => AccessRequest::MAX_MESSAGE_LENGTH,
                'code_length' => PrintRequesterEmailCodeController::CODE_LENGTH,
                'code_minutes' => PrintRequesterEmailCodeController::CODE_MINUTES,
            ],
            'estimate' => [
                'fill_low' => FilamentEstimate::FILL_LOW,
                'fill_high' => FilamentEstimate::FILL_HIGH,
                'density' => FilamentEstimate::densityOf('PLA'),
                'material' => 'PLA',
                'spool_price' => (float) config('access.print_request_spool_price'),
                'spool_grams' => FilamentEstimate::SPOOL_GRAMS,
                'currency' => 'EUR',
            ],
            'sso' => filled(config('services.sso.provider')),
        ]]);
    }
}
