@props(['thread', 'id', 'owner', 'messagesUrl', 'sendUrl', 'maxLength', 'takesFiles' => false])
{{--
    One suggestion or print request on the share page: a summary line that opens the chat with the owner.
    While it is open it asks for new messages (resources/js/chat.js). Without JavaScript the form still sends.
--}}
@php($errorBag = $errors->getBag("answer-{$thread->uuid}"))
<details id="{{ $id }}" class="group" @if ($errorBag->any() || session('answer_sent') === $thread->uuid) open @endif
         x-data="guestChat({{ \Illuminate\Support\Js::from(['messagesUrl' => $messagesUrl, 'unread' => (bool) $thread->requester_unread]) }})" x-on:toggle="toggled()">
    <summary class="flex cursor-pointer flex-wrap items-center gap-2 rounded-md py-3 hover:bg-stone-50">
        <span class="text-lg leading-none text-stone-500 transition-transform group-open:rotate-90" aria-hidden="true">›</span>
        {{ $summary }}
        @if ($thread->requester_unread)
            <span x-show="unread" class="shrink-0 rounded-full bg-emerald-600 px-2 text-xs font-semibold text-white">New message</span>
        @endif
    </summary>

    <div class="space-y-3 pb-4">
        {{ $slot }}

        <div data-chat-log x-data="chatLog()" x-on:scroll="track()" tabindex="0" role="log" aria-label="Messages with {{ $owner->name }}"
             class="max-h-[60vh] overflow-y-auto">
            @include('share.chat-messages')
        </div>

        <form x-ref="form" method="POST" action="{{ $sendUrl }}" @if ($takesFiles) enctype="multipart/form-data" @endif
              x-on:submit.prevent="send()" class="space-y-2">
            @csrf
            <div class="flex items-end gap-2">
                <textarea name="body" rows="2" maxlength="{{ $maxLength }}" @required(! $takesFiles)
                          aria-label="Message to {{ $owner->name }}" placeholder="Write to {{ $owner->name }}…" x-on:keydown.enter="sendOnEnter($event)"
                          class="min-w-0 flex-1 rounded-md border border-stone-300 px-2 py-1.5 text-sm">{{ $errorBag->any() ? old('body') : '' }}</textarea>
                <button type="submit" x-bind:disabled="sending"
                        class="rounded-md bg-stone-900 px-3 py-1.5 text-sm text-white hover:bg-stone-700 disabled:opacity-50"
                        x-text="sending ? 'Sending…' : 'Send'">Send</button>
            </div>
            @if ($takesFiles)
                <label class="block text-xs text-stone-600">
                    <span class="font-medium">{{ $thread->stl_path ? 'Send an updated file' : 'Send a file' }}</span>
                    (STL or ZIP, at most {{ config('access.print_request_max_upload_mb') }} MB){{ $thread->stl_path ? "; {$owner->name} then prints that one" : '' }}
                    <input type="file" name="stl" accept=".stl,.zip"
                           class="mt-1 block w-full text-sm file:mr-3 file:rounded-md file:border file:border-solid file:border-stone-300 file:bg-white file:px-3 file:py-1 file:text-sm">
                </label>
            @endif
            <p x-show="error" x-text="error" x-cloak role="alert" class="text-xs text-red-700"></p>
            @foreach ($errorBag->all() as $error)
                <p x-show="! error" class="text-xs text-red-700">{{ $error }}</p>
            @endforeach
        </form>
    </div>
</details>
