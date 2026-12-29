<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Where a signed-in user who is not an owner starts: the print request and suggestion pages of the owner's share link.
 */
class RequestPagesController extends Controller
{
    public function printRequests(): RedirectResponse|View
    {
        return $this->sharePage('share');
    }

    public function suggestions(): RedirectResponse|View
    {
        return $this->sharePage('share.suggestions');
    }

    private function sharePage(string $route): RedirectResponse|View
    {
        $owner = User::query()->owners()->whereNotNull('share_token')->oldest('id')->first();

        return $owner ? redirect()->route($route, $owner->share_token) : view('requests-closed');
    }
}
