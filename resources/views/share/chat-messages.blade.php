{{-- The messages of one chat on the share page, as the page itself shows them and as an open chat refreshes them. --}}
<x-chat-messages :thread="$thread" :owner-name="$owner->name" />
