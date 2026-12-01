/*
 * Checkout (spec 11). The page only collects what the customer typed and shows what the server answered:
 * every amount comes from /api/checkout/validate and /api/orders, and nothing here adds up a price.
 * The idempotency key is made once per checkout attempt and reused on every retry, so a double click or a
 * flaky network can never place two orders (03-payment-order 3.1). Alpine CSP build: component logic lives
 * here, and the Blade templates only reference plain properties, getters and methods.
 */
import Alpine from '@alpinejs/csp';

const GUEST_FIELDS = ['full_name', 'phone_number', 'email', 'division', 'district', 'area_unit_type', 'area_unit_name', 'ward_unit_type', 'ward_unit_name', 'detailed_address', 'postal_code'];

function newKey() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
    const hex = () => Math.floor(Math.random() * 16).toString(16);
    return 'xxxxxxxx-xxxx-4xxx-8xxx-xxxxxxxxxxxx'.replace(/x/g, hex);
}

// Formatting only, same look as format_bdt() on the server.
function bdt(value) {
    return value === null || value === undefined || value === ''
        ? ''
        : '৳ ' + Number(value).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function csrfHeaders() {
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
    return { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(token ? { 'X-CSRF-TOKEN': token } : {}) };
}

Alpine.data('checkoutPage', () => ({
    step: 1,
    method: '',
    key: '',
    busy: false,
    error: '',
    couponCode: '',
    couponNote: '',
    pricing: null,
    shippingNote: '',
    registered: false,
    phone: '',
    subtotal: '',
    division: '',
    district: '',
    terms: false,
    copied: false,

    init() {
        const d = this.$el.dataset;
        this.registered = d.member === '1';
        this.phone = d.phone || '';
        this.subtotal = d.subtotal || '';
        this.couponCode = d.coupon || '';
        this.division = d.division || '';
        this.district = d.district || '';
        this.method = d.method || '';
        this.key = newKey();
        try { this.lines = JSON.parse(d.lines || '[]'); } catch { this.lines = []; }
        this.filter();
        // The district list follows the division through the model, so it does not depend on event order.
        this.$watch('division', () => this.divisionChanged());
        this.refresh().then(() => this.trackCheckout());
    },

    // ---- Meta (spec 18): ids and quantities only; a value is sent to the Pixel only when the server priced it ----
    lines: [],
    paymentTracked: false,
    payload() {
        const p = { contentIds: this.lines.map((l) => l.id), contents: this.lines };
        if (this.pricing) p.value = this.pricing.totalAmount;
        return p;
    },
    trackCheckout() {
        if (window.FRABRILIKE_META && this.lines.length > 0) window.trackEvent(window.FRABRILIKE_META.events.INITIATE_CHECKOUT, this.payload());
    },
    trackPayment() {
        if (this.paymentTracked || !window.FRABRILIKE_META || this.lines.length === 0) return;
        this.paymentTracked = true;
        window.trackEvent(window.FRABRILIKE_META.events.ADD_PAYMENT_INFO, this.payload());
    },

    // ---- display (formatting only) ----
    get stepLabel() { return 'Step ' + this.step + '/3'; },
    get onStep1() { return this.step === 1; },
    get onStep2() { return this.step === 2; },
    get onStep3() { return this.step === 3; },
    get notStep1() { return this.step > 1; },
    get notLast() { return this.step < 3; },
    get isBkash() { return this.method === 'BKASH'; },
    get isCod() { return this.method === 'COD'; },
    get subtotalText() { return bdt(this.pricing ? this.pricing.subtotal : this.subtotal); },
    get hasDiscount() { return !!(this.pricing && this.pricing.appliedCoupon); },
    get discountText() { return this.pricing ? '− ' + bdt(this.pricing.discountAmount) : ''; },
    get discountLabel() { return this.pricing && this.pricing.appliedCoupon ? 'Discount (' + this.pricing.appliedCoupon.code + ')' : ''; },
    get shippingText() { return this.pricing ? bdt(this.pricing.shippingAmount) : 'Choose your district'; },
    get totalText() { return this.pricing ? bdt(this.pricing.totalAmount) : ''; },
    get hasTotal() { return this.pricing !== null; },
    get cannotPlace() { return this.busy || !this.method || (this.isCod && !this.terms); },
    get hasError() { return this.error !== ''; },
    get hasCouponNote() { return this.couponNote !== ''; },
    get hasShippingNote() { return this.shippingNote !== ''; },

    // ---- navigation (the server re-validates everything at placement) ----
    next() { if (this.step < 3) this.step += 1; },
    back() { if (this.step > 1) this.step -= 1; },
    chooseBkash() { this.method = 'BKASH'; this.trackPayment(); },
    chooseCod() { this.method = 'COD'; this.trackPayment(); },

    // ---- guest address ----
    filter() {
        const select = this.$el.querySelector('#district');
        if (!select) return;
        for (const option of select.options) {
            if (!option.value) continue;
            const show = option.dataset.division === this.division;
            option.hidden = !show;
            option.disabled = !show;
        }
        this.$nextTick(() => { select.value = this.district; });
    },
    divisionChanged() {
        // Alpine's x-model on the select has not always updated `division` yet when this runs, so read the select.
        this.division = this.$refs.form.elements.division.value;
        this.district = '';
        this.filter();
        this.refresh();
    },
    districtChanged() {
        this.district = this.$refs.form.elements.district.value;
        this.refresh();
    },

    // ---- the server's price ----
    async refresh() {
        const body = { couponCode: this.couponCode.trim() === '' ? null : this.couponCode.trim() };
        if (!this.registered) {
            const form = this.$refs.form;
            const district = form.elements.district ? form.elements.district.value : '';
            const type = form.elements.area_unit_type ? form.elements.area_unit_type.value : '';
            if (!district || !type) {
                this.pricing = null;
                this.shippingNote = 'Choose your district to see the delivery charge.';
                return;
            }
            body.delivery = { district, areaUnitType: type };
        }
        try {
            this.pricing = await window.api('/api/checkout/validate', { method: 'POST', body });
            this.shippingNote = '';
            this.couponNote = this.couponCode.trim() !== '' && !this.pricing.appliedCoupon ? (this.pricing.couponMessage || '') : '';
        } catch (e) {
            this.pricing = null;
            this.shippingNote = e.message;
        }
    },

    async copyNumber() {
        try {
            await navigator.clipboard.writeText(this.$el.dataset.bkash || '');
            this.copied = true;
        } catch {
            this.copied = false;
        }
    },

    // ---- placing the order ----
    async place() {
        if (this.busy) return;
        this.busy = true;
        this.error = '';
        const data = new FormData(this.$refs.form);
        const body = {
            idempotency_key: this.key,
            payment_method: this.method,
            coupon_code: this.couponCode.trim() === '' ? null : this.couponCode.trim(),
            delivery_instructions: (data.get('delivery_instructions') || '').toString().trim() || null,
        };
        if (!this.registered) {
            body.guest = {};
            for (const field of GUEST_FIELDS) body.guest[field] = (data.get(field) || '').toString();
        }

        try {
            const order = await window.api('/api/orders', { method: 'POST', body });
            let url = order.confirmationUrl;
            if (order.paymentMethod === 'BKASH') {
                const ok = await this.sendPayment(order.orderNumber, data);
                if (ok === false) url += '?payment=failed';
            }
            window.location.assign(url);
        } catch (e) {
            this.busy = false;
            this.show(e);
        }
    },

    // The customer may have paid already and typed the Transaction ID or picked a screenshot. A failure here does
    // not undo the order: the confirmation page lets them submit the details again.
    async sendPayment(orderNumber, data) {
        const txn = (data.get('transaction_id') || '').toString().trim();
        const file = data.get('screenshot');
        const hasFile = file instanceof File && file.size > 0;
        if (txn === '' && !hasFile) return null;
        const form = new FormData();
        form.append('phone_number', this.registered ? this.phone : (data.get('phone_number') || '').toString());
        if (txn !== '') form.append('transaction_id', txn);
        if (hasFile) form.append('screenshot', file);
        try {
            const res = await fetch('/api/orders/' + encodeURIComponent(orderNumber) + '/payment-submission', {
                method: 'POST', credentials: 'same-origin', body: form, headers: csrfHeaders(),
            });
            return res.ok;
        } catch {
            return false;
        }
    },

    show(e) {
        const code = e.code || '';
        if (code === 'PROFILE_INCOMPLETE') { window.location.assign('/account/profile'); return; }
        if (code === 'CART_EMPTY' || code === 'ITEMS_UNAVAILABLE') { window.location.assign('/cart'); return; }
        if (code === 'GUEST_FIELDS_INVALID') this.step = 1;
        if (code === 'COUPON_INVALID') { this.step = 2; this.couponNote = e.message; }
        this.error = e.message || 'Something went wrong. Please try again.';
    },
}));

// The payment-details form on the confirmation page: a bKash Transaction ID and/or a screenshot for an order that
// already exists. The server matches the phone to the order and checks the file by its content.
Alpine.data('paymentSubmit', () => ({
    busy: false,
    done: false,
    error: '',
    get hasError() { return this.error !== ''; },
    async send() {
        if (this.busy) return;
        this.busy = true;
        this.error = '';
        const form = this.$refs.form;
        const data = new FormData(form);
        const file = data.get('screenshot');
        if (!(file instanceof File) || file.size === 0) data.delete('screenshot');
        if ((data.get('transaction_id') || '').toString().trim() === '') data.delete('transaction_id');
        try {
            const res = await fetch(form.dataset.action, { method: 'POST', credentials: 'same-origin', body: data, headers: csrfHeaders() });
            if (res.ok) {
                this.done = true;
            } else {
                const payload = await res.json().catch(() => null);
                const details = payload?.error?.details || [];
                this.error = details.length ? details[0].message : (payload?.error?.message || 'We could not save your payment details.');
            }
        } catch {
            this.error = 'Could not reach the server. Check your connection and try again.';
        }
        this.busy = false;
    },
}));
