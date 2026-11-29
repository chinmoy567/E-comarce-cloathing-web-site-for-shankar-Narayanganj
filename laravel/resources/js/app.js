/*
 * Alpine.js, CSP build: the Content-Security-Policy has no 'unsafe-eval', so
 * component logic is registered here with Alpine.data(...) and Blade uses
 * x-data="name" with simple property/method references (no inline JS objects).
 * Alpine only improves the interface; it never decides prices, permissions or state.
 */
import Alpine from '@alpinejs/csp';
import { api, ApiError } from './api';

window.Alpine = Alpine;
window.api = api;
window.ApiError = ApiError;

// Stops a double click from sending a form twice (the server still guards every write).
Alpine.data('submitOnce', () => ({
    busy: false,
    start() {
        this.busy = true;
    },
}));

// A rate-limited form: shows the Retry-After countdown and keeps the button disabled until it ends.
// UX only; the server limiter is the control (spec 04).
Alpine.data('rateLimited', () => ({
    busy: false,
    left: 0,
    init() {
        this.left = parseInt(this.$el.dataset.retryAfter || '0', 10);
        if (this.left > 0) {
            const timer = setInterval(() => {
                this.left -= 1;
                if (this.left <= 0) clearInterval(timer);
            }, 1000);
        }
    },
    start() {
        this.busy = true;
    },
    get locked() {
        return this.left > 0;
    },
    get blocked() {
        return this.busy || this.left > 0;
    },
    get label() {
        const m = Math.floor(this.left / 60);
        const s = this.left % 60;
        return m + ':' + String(s).padStart(2, '0');
    },
}));

// Asks before a destructive action. The server enforces the real rules either way.
Alpine.data('confirmFirst', () => ({
    ask(event) {
        if (!window.confirm('Delete this Manager? This cannot be undone.')) {
            event.preventDefault();
        }
    },
}));

Alpine.start();
