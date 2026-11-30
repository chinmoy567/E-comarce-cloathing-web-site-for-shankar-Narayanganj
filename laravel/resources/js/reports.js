/*
 * Report CSV export (spec 20, 11-security-hardening 11.4). Display only: it asks the server to queue the file, polls the
 * export's status every 3 s while it is not ready, and shows the signed, expiring download link the server returns. It never
 * builds a file or works out a figure. Registered with Alpine.data because the CSP build has no inline JS.
 */
import Alpine from '@alpinejs/csp';
import { api, ApiError } from './api';

const POLL_MS = 3000;
const GIVE_UP_MS = 5 * 60 * 1000;

Alpine.data('reportExport', () => ({
    phase: 'idle', // idle | pending | ready | failed
    message: '',
    url: '',
    exportId: '',
    timer: null,
    startedAt: 0,
    createUrl: '',
    showUrl: '',
    report: '',
    from: '',
    to: '',

    init() {
        // $el is the clicked element inside a handler, so the data is read once from the root here.
        const d = this.$el.dataset;
        this.createUrl = d.createUrl;
        this.showUrl = d.showUrl;
        this.report = d.report;
        this.from = d.from;
        this.to = d.to;
    },

    get canStart() {
        return this.phase === 'idle' || this.phase === 'failed';
    },
    get isPending() {
        return this.phase === 'pending';
    },
    get isReady() {
        return this.phase === 'ready';
    },
    get hasMessage() {
        return this.message !== '';
    },
    get buttonLabel() {
        return this.phase === 'failed' ? 'Retry export' : 'Export CSV';
    },

    async start() {
        if (this.phase === 'pending') return;
        this.message = '';
        this.phase = 'pending';
        this.startedAt = Date.now();
        try {
            const created = await api(this.createUrl, { method: 'POST', body: { report: this.report, from: this.from, to: this.to } });
            this.exportId = created.id;
            this.schedule();
        } catch (e) {
            this.fail(e);
        }
    },

    schedule() {
        this.timer = setTimeout(() => this.check(), POLL_MS);
    },

    async check() {
        try {
            const status = await api(`${this.showUrl}/${this.exportId}`);
            if (status.status === 'READY') {
                this.url = status.downloadUrl;
                this.phase = 'ready';
            } else if (status.status === 'FAILED') {
                this.phase = 'failed';
                this.message = status.errorMessage || 'The export failed. Try again.';
            } else if (Date.now() - this.startedAt > GIVE_UP_MS) {
                this.phase = 'failed';
                this.message = 'This is taking longer than expected. Try again later.';
            } else {
                this.schedule();
            }
        } catch (e) {
            this.fail(e);
        }
    },

    // A fresh signed link: the old one expired.
    async refreshLink() {
        try {
            const status = await api(`${this.showUrl}/${this.exportId}`);
            if (status.status === 'READY') {
                this.url = status.downloadUrl;
                this.message = '';
            }
        } catch (e) {
            this.fail(e);
        }
    },

    fail(e) {
        this.phase = 'failed';
        if (e instanceof ApiError && e.status === 403) {
            this.message = 'You do not have access to reports.';
        } else if (e instanceof ApiError && e.status === 404) {
            this.message = 'That export is no longer available.';
        } else if (e instanceof ApiError && e.status === 429) {
            this.message = `Too many requests. Try again in ${e.retryAfter ?? 'a few'} seconds.`;
        } else {
            this.message = (e instanceof ApiError && e.message) || 'The export could not be started. Try again.';
        }
    },

    destroy() {
        clearTimeout(this.timer);
    },
}));
