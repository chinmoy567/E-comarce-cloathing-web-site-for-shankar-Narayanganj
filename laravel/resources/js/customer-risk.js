/*
 * Customer Risk panel (spec 16, requirement 09 §7). Display only: it loads the cached result with GET on open and calls
 * POST only when the button is pressed. It never works out which order statuses allow a check, the success rate or a risk band;
 * all of that arrives in the server's RiskCheckResponse. Registered with Alpine.data because the CSP build has no inline JS.
 */
import Alpine from '@alpinejs/csp';
import { api, ApiError } from './api';

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const FIELDS = ['totalOrders', 'successfulOrders', 'returnedOrders', 'successRatePercent', 'riskScore', 'checkedAt', 'checkedByUserIdentifier'];

Alpine.data('customerRisk', () => ({
    data: {},
    loading: true,
    loadFailed: false,
    forbidden: false,
    loadError: '',
    error: '',
    announce: '',
    busy: false,
    waitSeconds: 0,
    timer: null,
    url: '',
    freshUrl: '',

    init() {
        // $el is the clicked element inside a handler, so the URLs are read once from the root here.
        this.url = this.$el.dataset.url;
        this.freshUrl = this.$el.dataset.freshUrl;
        this.load();
    },

    async load() {
        this.loading = true;
        this.loadFailed = false;
        try {
            this.data = await api(this.url);
        } catch (e) {
            if (e instanceof ApiError && e.status === 403) {
                this.forbidden = true;
            } else {
                this.loadFailed = true;
                this.loadError = (e instanceof ApiError && e.message) || 'The customer risk could not be loaded.';
            }
        }
        this.loading = false;
    },

    async check() {
        if (this.busy || this.waitSeconds > 0) return;
        this.busy = true;
        this.error = '';
        try {
            this.data = await api(this.freshUrl, { method: 'POST' });
            this.announce = 'Customer risk updated.';
        } catch (e) {
            this.fail(e);
        }
        this.busy = false;
    },

    // The server's message is shown as-is; the strings here are only fallbacks. The earlier result stays visible.
    fail(e) {
        if (!(e instanceof ApiError)) {
            this.error = 'Could not reach the server. Check your connection and try again.';
        } else if (e.status === 429) {
            this.startWait(e.retryAfter || 60);
            this.error = 'Too many checks for this customer.';
        } else if (e.code === 'RISK_CHECK_NOT_ALLOWED') {
            this.error = e.message;
            this.load();
        } else if (e.code === 'INVALID_PHONE_NUMBER') {
            this.error = e.message || "This customer's phone number could not be checked.";
        } else if (e.code === 'RISK_PROVIDER_UNCONFIGURED') {
            this.error = e.message || 'Risk check is not configured.';
        } else {
            this.error = e.message || 'The check could not be run. Try again.';
        }
    },

    startWait(seconds) {
        this.waitSeconds = seconds;
        clearInterval(this.timer);
        this.timer = setInterval(() => {
            this.waitSeconds -= 1;
            if (this.waitSeconds <= 0) {
                this.waitSeconds = 0;
                clearInterval(this.timer);
            }
        }, 1000);
    },

    get ready() {
        return !this.loading && !this.loadFailed && !this.forbidden;
    },
    get hasResult() {
        return this.data.available === true;
    },
    // Each badge is shown only for a stored result; a never-checked customer gets no badge, so "UNKNOWN" cannot look like a result.
    get show() {
        const level = this.hasResult ? this.data.riskLevel : '';
        return { LOW: level === 'LOW', MEDIUM: level === 'MEDIUM', HIGH: level === 'HIGH', UNKNOWN: level === 'UNKNOWN', CHECK_FAILED: level === 'CHECK_FAILED' };
    },
    // A field the provider did not return is null and is left out, never shown as 0.
    get has() {
        const out = {};
        for (const f of FIELDS) out[f] = this.hasResult && this.data[f] !== null && this.data[f] !== undefined;
        return out;
    },
    get successRate() {
        return this.data.successRatePercent + '%';
    },
    get checkedDate() {
        const d = new Date(this.data.checkedAt);
        return Number.isNaN(d.getTime()) ? '' : d.getDate() + ' ' + MONTHS[d.getMonth()] + ' ' + d.getFullYear();
    },
    get checkedBy() {
        return 'Checked by ' + this.data.checkedByUserIdentifier;
    },
    get hasMessage() {
        return Boolean(this.data.message);
    },
    get buttonDisabled() {
        return this.busy || this.waitSeconds > 0 || this.data.canTriggerFreshCheck !== true;
    },
    get buttonLabel() {
        if (this.busy) return 'Please wait…';
        return this.hasResult && this.data.riskLevel === 'CHECK_FAILED' ? 'Try Again' : 'Check Customer Risk';
    },
    get helpText() {
        if (this.waitSeconds > 0) return 'Too many checks for this customer. Try again in ' + this.waitSeconds + ' seconds.';
        if (this.data.canTriggerFreshCheck !== true) return this.data.triggerBlockedReason || '';
        return 'Uses the stored result until you run a new check.';
    },
}));
