<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Response;

/**
 * App pages are for owners. Everyone else who signs in goes to the print requests and suggestions they can send.
 * Livewire applies this again on every component update (see AppServiceProvider), where it answers 403.
 */
class EnsureOwner
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->isOwner()) {
            return $next($request);
        }

        abort_if(Livewire::isLivewireRequest(), 403);

        return redirect()->route('requests');
    }
}
