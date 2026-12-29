@props(['thread', 'maxLength', 'replySent' => false, 'replyEmailedTo' => null])
{{-- The chat in the owner's inboxes. The Livewire page has `reply`, `sendReply` and `refreshChat`. --}}
<section class="space-y-3 border-t border-stone-100 pt-3" aria-label="Chat with {{ $thread->requester_name }}">
    <div x-data="chatLog()" x-on:scroll="track()" x-on:chat-sent.window="follow()" tabindex="0" role="log"
         aria-label="Messages" class="max-h-[60vh] overflow-y-auto">
        <x-chat-messages :thread="$thread" for-owner />
    </div>

    <form wire:submit="sendReply" x-data x-on:submit="$dispatch('chat-sent')" class="space-y-1">
        <div class="flex items-end gap-2">
            <textarea wire:model="reply" rows="2" maxlength="{{ $maxLength }}" aria-label="Message to {{ $thread->requester_name }}"
                      placeholder="Write to {{ $thread->requester_name }}…" x-on:keydown.enter="sendOnEnter($event)"
                      class="min-w-0 flex-1 rounded-md border border-stone-300 px-2 py-1.5 text-sm"></textarea>
            <button type="submit" wire:loading.attr="disabled" wire:target="sendReply"
                    class="rounded-md bg-stone-900 px-3 py-1.5 text-sm text-white hover:bg-stone-700 disabled:opacity-50">Send</button>
        </div>
        @error('reply') <p class="text-xs text-red-700">{{ $message }}</p> @enderror
        @if ($replySent)
            <p class="text-xs text-emerald-700" role="status">
                @if ($replyEmailedTo)
                    Sent, and emailed to {{ $replyEmailedTo }}.
                @elseif ($thread->requester_email)
                    Sent. {{ $thread->requester_name }} already has an email about a message they have not read yet.
                @else
                    Sent.
                @endif
            </p>
        @else
            <p class="text-xs text-stone-500">They see it on your share link{{ $thread->requester_email ? ' and get an email' : '' }}.</p>
        @endif
    </form>
</section>
