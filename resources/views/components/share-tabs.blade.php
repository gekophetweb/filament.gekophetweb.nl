@props(['owner'])
{{-- Tabs at the top of the share link's pages. Signed-in users who are not an owner have the same links in their menu. --}}
@if (auth()->guest() || auth()->user()->isOwner())
@php($requesterEmail = (string) \App\Support\PrintRequester::current()?->email)
<nav class="flex gap-1 border-b border-stone-200 text-sm" aria-label="Share link">
    @foreach ([
        'share' => ['Request a print', route('share', $owner->share_token), $owner->printRequests()->unreadByRequester($requesterEmail)->count()],
        'share.suggestions' => ['Suggestions', route('share.suggestions', $owner->share_token), $owner->suggestions()->unreadByRequester($requesterEmail)->count()],
    ] as $routeName => [$label, $url, $unread])
        <a href="{{ $url }}" @if (request()->routeIs($routeName)) aria-current="page" @endif @class([
            '-mb-px border-b-2 px-3 py-2',
            'border-emerald-600 font-semibold text-emerald-700' => request()->routeIs($routeName),
            'border-transparent text-stone-600 hover:border-stone-300 hover:text-stone-900' => ! request()->routeIs($routeName),
        ])>
            {{ $label }}
            @if ($unread)
                <span class="ml-0.5 rounded-full bg-emerald-600 px-1.5 text-xs font-semibold text-white tabular-nums" aria-label="{{ $unread }} unread"
                      @if (request()->routeIs($routeName)) x-data="{ unread: {{ $unread }} }" x-on:chat-read.window="unread--" x-show="unread > 0" x-text="unread" x-bind:aria-label="unread + ' unread'" @endif>{{ $unread }}</span>
            @endif
        </a>
    @endforeach
</nav>
@endif
