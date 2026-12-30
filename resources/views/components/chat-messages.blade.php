@props(['thread', 'ownerName' => null, 'forOwner' => false])
{{-- The bubbles of a chat: yours on the right, the other person's on the left. --}}
<ol class="space-y-3">
    @forelse ($thread->chatEntries() as $entry)
        @php($isMine = $entry->fromOwner === $forOwner)
        <li wire:key="{{ $entry->key }}" @class(['flex flex-col', 'items-end' => $isMine, 'items-start' => ! $isMine])>
            <p class="px-1 text-xs text-stone-500">
                <span class="font-medium">{{ $isMine ? 'You' : ($forOwner ? $thread->requester_name : $ownerName) }}</span>
                · <time datetime="{{ $entry->sentAt->toIso8601String() }}">{{ $entry->sentAt->inDisplayTimezone()->format($entry->sentAt->inDisplayTimezone()->isCurrentYear() ? 'j M, H:i' : 'j M Y, H:i') }}</time>
            </p>
            <div @class([
                'mt-0.5 max-w-[85%] space-y-1.5 rounded-2xl px-3 py-2 text-sm',
                'rounded-tr-sm bg-emerald-100 text-emerald-950' => $isMine,
                'rounded-tl-sm bg-stone-100 text-stone-800' => ! $isMine,
            ])>
                @if ($entry->file)
                    @php($isCurrent = $entry->file->path === $thread->stl_path)
                    <p class="wrap-anywhere">
                        @if ($forOwner)
                            <a href="{{ route('print-requests.file', [$thread, $entry->file]) }}" class="font-medium underline">{{ $entry->file->original_name }}</a>
                        @else
                            <span class="font-medium">{{ $entry->file->original_name }}</span>
                        @endif
                        <span class="text-xs">{{ \Illuminate\Support\Number::fileSize($entry->file->size ?? 0, maxPrecision: 1) }} · {{ $isCurrent ? 'current file' : 'earlier version' }}</span>
                    </p>
                @endif
                @if ($entry->body !== null)
                    <p class="whitespace-pre-line wrap-anywhere">{{ $entry->body }}</p>
                @endif
            </div>
        </li>
    @empty
        <li class="py-4 text-center text-sm text-stone-500">No messages yet.</li>
    @endforelse
</ol>
