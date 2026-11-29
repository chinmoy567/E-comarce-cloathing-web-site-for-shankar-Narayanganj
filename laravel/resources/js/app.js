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

// Customer address form (spec 08): the district list follows the chosen division. Convenience only:
// the server checks that the district belongs to the division.
Alpine.data('addressForm', () => ({
    busy: false,
    division: '',
    district: '',
    init() {
        this.division = this.$el.dataset.division || '';
        this.district = this.$el.dataset.district || '';
        this.filter();
    },
    divisionChanged() {
        this.district = '';
        this.filter();
    },
    filter() {
        const select = this.$el.querySelector('#district');
        for (const option of select.options) {
            if (!option.value) continue;
            const show = option.dataset.division === this.division;
            option.hidden = !show;
            option.disabled = !show;
        }
        this.$nextTick(() => {
            select.value = this.district;
        });
    },
    start() {
        this.busy = true;
    },
}));

// Asks before a destructive action. The server enforces the real rules either way.
Alpine.data('confirmFirst', () => ({
    ask(event) {
        if (!window.confirm(this.$el.dataset.confirm || 'Delete this Manager? This cannot be undone.')) {
            event.preventDefault();
        }
    },
}));

// Variant rows of the new-product form (spec 05): add or remove a row. The row HTML comes from a
// server-rendered <template> with __INDEX__ in the field names; the server validates every field.
Alpine.data('variantRows', () => ({
    next: 0,
    init() {
        this.next = this.$refs.rows.querySelectorAll('[data-variant-row]').length;
    },
    add() {
        const holder = document.createElement('div');
        holder.appendChild(this.$refs.template.content.cloneNode(true));
        this.$refs.rows.insertAdjacentHTML('beforeend', holder.innerHTML.replaceAll('__INDEX__', String(this.next)));
        this.next += 1;
    },
    remove(event) {
        const rows = this.$refs.rows.querySelectorAll('[data-variant-row]');
        if (rows.length > 1) {
            event.target.closest('[data-variant-row]').remove();
        }
    },
}));

// Image upload widget (spec 06): preview, a quick type/size check, and a progress bar.
// All of it is feedback only: the server re-checks type, size and content and its answer is shown as-is.
Alpine.data('imageUploader', () => ({
    preview: '',
    error: '',
    progress: 0,
    uploading: false,
    choose(event) {
        this.error = '';
        this.preview = '';
        const file = event.target.files[0];
        if (!file) return;
        if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
            this.error = 'Choose a JPG, PNG or WebP image.';
            event.target.value = '';
            return;
        }
        if (file.size > 5 * 1024 * 1024) {
            this.error = 'The image is larger than 5 MB.';
            event.target.value = '';
            return;
        }
        // A data: URL, because the page's img-src does not allow blob: (spec 04 CSP).
        const reader = new FileReader();
        reader.onload = () => {
            this.preview = reader.result;
        };
        reader.readAsDataURL(file);
    },
    send(event) {
        const form = this.$el;
        if (!form.querySelector('input[type=file]').files.length) return; // the browser's "required" message shows
        event.preventDefault();
        this.error = '';
        this.uploading = true;
        this.progress = 0;

        const xhr = new XMLHttpRequest();
        xhr.open('POST', form.action);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.upload.onprogress = (e) => {
            if (e.lengthComputable) this.progress = Math.round((e.loaded / e.total) * 100);
        };
        xhr.onload = () => {
            if (xhr.status >= 200 && xhr.status < 300) {
                window.location.reload(); // show what the server saved, not a guess
                return;
            }
            this.uploading = false;
            let message = 'The upload failed. Please try again.';
            try {
                message = JSON.parse(xhr.responseText).error.message || message;
            } catch (e) {
                if (xhr.status === 413) message = 'The image is too large.';
            }
            this.error = message;
        };
        xhr.onerror = () => {
            this.uploading = false;
            this.error = 'The upload could not be sent. Check your connection and try again.';
        };
        xhr.send(new FormData(form));
    },
}));

Alpine.start();
