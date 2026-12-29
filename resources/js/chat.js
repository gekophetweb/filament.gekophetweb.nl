const REFRESH_MS = 10_000;

/** Enter sends, Shift+Enter starts a new line. On a touch keyboard Enter stays a new line, as there is no Shift+Enter. */
export function sendOnEnter(event) {
    if (event.shiftKey || event.isComposing || window.matchMedia('(pointer: coarse)').matches) {
        return;
    }

    event.preventDefault();
    event.target.form.requestSubmit();
}

/** The scrolling list of messages: stays at the newest one, unless you scrolled up to read. */
export function chatLog() {
    return {
        atEnd: true,
        observer: null,

        init() {
            this.toEnd();
            this.observer = new MutationObserver(() => this.atEnd && this.toEnd());
            this.observer.observe(this.$el, { childList: true, subtree: true });
        },

        destroy() {
            this.observer?.disconnect();
        },

        track() {
            const log = this.$root;
            this.atEnd = log.scrollHeight - log.scrollTop - log.clientHeight < 40;
        },

        follow() {
            this.atEnd = true;
            this.toEnd();
        },

        toEnd() {
            this.$root.scrollTop = this.$root.scrollHeight;
        },
    };
}

/** A chat on the share page. The messages come from the server as HTML, already escaped. */
export function guestChat({ messagesUrl, unread }) {
    return {
        unread,
        sending: false,
        error: '',
        timer: null,
        // Counts up with every request, so an older answer never replaces a newer one.
        latest: 0,

        init() {
            // The link in an email points at one chat.
            if (window.location.hash === `#${this.$root.id}`) {
                this.$root.open = true;
                this.$root.scrollIntoView();
            }
            this.toggled();
        },

        destroy() {
            clearInterval(this.timer);
        },

        toggled() {
            clearInterval(this.timer);
            this.timer = null;

            if (this.$root.open) {
                this.timer = setInterval(() => document.hidden || this.refresh(), REFRESH_MS);
                this.refresh();
                this.follow();
            }
        },

        async refresh() {
            const turn = ++this.latest;

            try {
                const response = await fetch(messagesUrl, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });

                // Signed out, or the request is gone: the next message sent says so.
                if (response.ok && ! response.redirected && turn === this.latest) {
                    this.show(await response.text());
                }
            } catch {
                // Offline for a moment; the next refresh tries again.
            }
        },

        async send() {
            const form = this.$refs.form;
            const hasFile = Boolean(form.elements.stl?.files.length);

            if (this.sending || (! form.elements.body.value.trim() && ! hasFile)) {
                return;
            }

            this.sending = true;
            this.error = '';

            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    headers: { Accept: 'application/json' },
                    body: new FormData(form),
                });

                if (! response.ok) {
                    this.error = await this.explain(response);
                    return;
                }

                form.reset();

                if (hasFile) {
                    // The file name and estimate above the chat change too.
                    window.location.hash = this.$root.id;
                    window.location.reload();
                    return;
                }

                this.latest++;
                this.show(await response.text());
                this.follow();
            } catch {
                this.error = 'Not sent. Check your connection and try again.';
            } finally {
                this.sending = false;
            }
        },

        async explain(response) {
            if (response.status === 422) {
                const { errors, message } = await response.json();

                return Object.values(errors ?? {}).flat()[0] ?? message;
            }

            return {
                401: 'You are signed out. Reload the page and sign in again.',
                403: 'You can no longer send messages here.',
                404: 'This chat is gone, or you are signed out. Reload the page.',
                413: 'This file is too large.',
                419: 'This page is too old. Reload it and try again.',
                429: 'That is a lot of messages. Wait a while and try again.',
            }[response.status] ?? 'Not sent. Try again in a moment.';
        },

        show(html) {
            if (this.unread) {
                this.unread = false;
                this.$dispatch('chat-read');
            }

            const log = this.$root.querySelector('[data-chat-log]');

            if (html !== log.dataset.shown) {
                log.innerHTML = html;
                log.dataset.shown = html;
            }
        },

        follow() {
            const log = this.$root.querySelector('[data-chat-log]');
            this.$nextTick(() => {
                log.scrollTop = log.scrollHeight;
            });
        },
    };
}
