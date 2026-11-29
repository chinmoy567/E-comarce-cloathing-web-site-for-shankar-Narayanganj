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

// Asks before a destructive action. The server enforces the real rules either way.
Alpine.data('confirmFirst', () => ({
    ask(event) {
        if (!window.confirm('Delete this Manager? This cannot be undone.')) {
            event.preventDefault();
        }
    },
}));

Alpine.start();
