@extends('layouts.app', ['title' => "Suggestions for {$owner->name}"])

@section('content')
    <div class="max-w-3xl space-y-4">
        <h1 class="text-xl font-semibold">Suggestions for {{ $owner->name }}</h1>

        @if (! $owner->takesPrintRequests())
            <section class="rounded-xl bg-white p-4 text-sm text-stone-600 shadow-sm">
                {{ $owner->name }} is not taking suggestions right now.
            </section>
        @else
            <x-share-tabs :owner="$owner" />

            @if (session('suggestion_deleted'))
                <div class="rounded-lg border border-stone-200 bg-white p-3 text-sm shadow-sm" role="status">Your suggestion was deleted.</div>
            @endif

            @if ($ownSuggestions->isNotEmpty())
                <section class="rounded-xl bg-white p-4 shadow-sm">
                    <h2 class="font-semibold">Your suggestions</h2>
                    <ul class="mt-2 divide-y divide-stone-100">
                        @foreach ($ownSuggestions as $suggestion)
                            <li class="text-sm">
                                <x-guest-chat :thread="$suggestion" id="suggestion-{{ $suggestion->uuid }}" :owner="$owner" :max-length="\App\Models\Suggestion::MAX_LENGTH"
                                              :messages-url="route('share.suggestions.messages', [$owner->share_token, $suggestion->uuid])"
                                              :send-url="route('share.suggestions.answer', [$owner->share_token, $suggestion->uuid])">
                                    <x-slot:summary>
                                        <span class="rounded px-1.5 py-0.5 text-xs {{ $suggestion->status->badgeClasses() }}">{{ $suggestion->status->label() }}</span>
                                        <span class="min-w-0 flex-1 truncate">{{ \Illuminate\Support\Str::limit($suggestion->body, 120) }}</span>
                                        <span class="shrink-0 text-xs text-stone-500">{{ $suggestion->created_at->inDisplayTimezone()->format('j M Y') }}</span>
                                    </x-slot:summary>

                                    <form method="POST" action="{{ route('share.suggestions.destroy', [$owner->share_token, $suggestion->uuid]) }}" class="text-right"
                                          x-data x-on:submit="confirm({{ \Illuminate\Support\Js::from("Delete this suggestion and its chat? {$owner->name} no longer sees it.") }}) || $event.preventDefault()">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="rounded px-1.5 py-0.5 text-xs text-red-700 hover:bg-red-50">Delete suggestion</button>
                                    </form>
                                </x-guest-chat>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            <section class="rounded-xl bg-white p-4 shadow-sm">
                <h2 class="font-semibold">{{ $ownSuggestions->isNotEmpty() ? 'New suggestion' : 'Suggestion box' }}</h2>
                <p class="mt-1 text-sm text-stone-600">
                    An idea, a color {{ $owner->name }} should get, or other feedback that is not a print request.
                    You see what {{ $owner->name }} does with it here, and can chat about it.
                </p>

                @if (session('suggestion_sent'))
                    <div class="mt-3 rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm" role="status">Thanks, your suggestion was sent.</div>
                @endif

                @include('share.requester-access', ['page' => 'suggestions'])

                @if ($isAllowed)
                    <form method="POST" action="{{ route('share.suggestions.store', $owner->share_token) }}" class="mt-3 space-y-2">
                        @csrf
                        <textarea name="body" rows="3" required maxlength="{{ \App\Models\Suggestion::MAX_LENGTH }}" aria-label="Your suggestion"
                                  placeholder="It would be great if…"
                                  class="w-full rounded-md border-stone-300 px-2 py-1.5 text-sm">{{ old('body') }}</textarea>
                        @error('body', 'suggestion') <p class="text-xs text-red-700">{{ $message }}</p> @enderror
                        <button type="submit" class="rounded-md bg-stone-900 px-3 py-1.5 text-sm text-white hover:bg-stone-700">Send suggestion</button>
                    </form>
                @endif
            </section>
        @endif
    </div>
@endsection
