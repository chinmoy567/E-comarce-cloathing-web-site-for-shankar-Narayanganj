/*
 * Alpine.js, CSP build: the Content-Security-Policy has no 'unsafe-eval', so
 * component logic is registered here with Alpine.data(...) and Blade uses
 * x-data="name" with simple property/method references (no inline JS objects).
 * Alpine only improves the interface; it never decides prices, permissions or state.
 */
import Alpine from '@alpinejs/csp';
import { api, ApiError } from './api';
import './analytics';
import './checkout';
import './customer-risk';
import './cms';
import './reports';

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
        // The district list follows the division through the model, so it does not depend on event order.
        this.$watch('division', () => this.divisionChanged());
    },
    divisionChanged() {
        // x-model may not have updated `division` yet when this runs, so read the select itself.
        this.division = this.$el.querySelector('#division').value;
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

// Storefront (spec 07). All of these only improve the interface; the server renders the real state
// and decides prices, stock and visibility. Every page still works with JavaScript off.

// Mobile menu drawer.
Alpine.data('navDrawer', () => ({
    open: false,
    toggle() {
        this.open = !this.open;
    },
    close() {
        this.open = false;
    },
}));

// A collapsible panel (the product filters). The sort select submits the form when it changes.
Alpine.data('disclosure', () => ({
    open: false,
    toggle() {
        this.open = !this.open;
    },
    submit() {
        this.$root.requestSubmit();
    },
}));

// Product gallery: CSS scroll-snap does the swiping; this only keeps the indicator dots in step.
Alpine.data('gallery', () => ({
    onScroll() {
        const track = this.$refs.track;
        const index = Math.round(track.scrollLeft / track.clientWidth);
        this.$root.querySelectorAll('[data-dot]').forEach((dot, i) => {
            const on = i === index;
            dot.classList.toggle('bg-primary', on);
            dot.classList.toggle('bg-border', !on);
            if (on) dot.setAttribute('aria-current', 'true');
            else dot.removeAttribute('aria-current');
        });
    },
}));

// Variant picker (spec 07, spec 19). Works on server-rendered option buttons and the server's variant list:
// disables combinations that have no active variant, shows the chosen variant's price and stock state, and
// swaps the WhatsApp link for the one the server built for that variant. It never computes a price or a
// stock number and never builds a wa.me URL: it only picks values the server already sent.
Alpine.data('variantSelector', () => ({
    variants: [],
    links: { default: null, variants: {} },
    attributeCount: 0,
    selected: {},
    defaults: {},
    message: '',
    added: false,
    failed: false,
    adding: false,
    init() {
        const d = this.$root.dataset;
        this.variants = JSON.parse(d.variants || '[]');
        this.links = JSON.parse(d.links || '{"default":null,"variants":{}}');
        this.attributeCount = parseInt(d.attributeCount || '0', 10);
        const price = this.$root.querySelector('[data-price]');
        const compare = this.$root.querySelector('[data-compare-at]');
        const stock = this.$root.querySelector('[data-stock]');
        this.defaults = {
            price: price ? price.textContent : '',
            compare: compare ? compare.textContent : '',
            stock: stock ? stock.textContent : '',
            stockOut: stock ? stock.dataset.out === '1' : false,
        };
        this.render();
    },
    options() {
        return this.$root.querySelectorAll('[data-option]');
    },
    matches(variant, ignoreAttribute) {
        return Object.entries(this.selected).every(
            ([attribute, value]) => attribute === ignoreAttribute || variant.attributeValueIds.includes(value),
        );
    },
    available(button) {
        const { attribute, value } = button.dataset;
        return this.variants.some((v) => v.attributeValueIds.includes(value) && this.matches(v, attribute));
    },
    pick(event) {
        const button = event.currentTarget;
        if (button.disabled) return;
        const { attribute, value } = button.dataset;
        if (this.selected[attribute] === value) delete this.selected[attribute];
        else this.selected[attribute] = value;
        this.render();
    },
    get messageClass() {
        return this.failed ? 'text-error' : 'text-accent';
    },
    // Buy Now: the same add as Add to Cart, then straight to checkout. Plain method reference so the CSP build accepts it.
    buyNow(event) {
        return this.addToCart(event, true);
    },
    async addToCart(event, thenCheckout = false) {
        const variant = this.current();
        if (!variant || variant.isOutOfStock || this.adding) return;
        this.adding = true;
        this.added = false;
        this.failed = false;
        this.message = '';
        this.render();
        try {
            const cart = await window.api('/api/cart/items', { method: 'POST', body: { variant_id: variant.id, quantity: 1 } });
            this.message = 'Added to your cart.';
            this.added = true;
            window.announceCart(cart.itemCount, cart.version);
            // spec 18: only after the server accepted the line; ids and quantity only, the server prices it.
            if (window.FRABRILIKE_META) window.trackEvent(window.FRABRILIKE_META.events.ADD_TO_CART, { contentIds: [variant.id], contents: [{ id: variant.id, quantity: 1 }] });
            if (thenCheckout === true) {
                const buy = this.$root.querySelector('[data-action="buy-now"]');
                window.location.assign((buy && buy.dataset.checkoutUrl) || '/checkout');
                return;
            }
        } catch (e) {
            this.failed = true;
            this.message = e.message;
        }
        this.adding = false;
        this.render();
    },
    current() {
        if (this.attributeCount === 0) return this.variants[0] || null;
        if (Object.keys(this.selected).length !== this.attributeCount) return null;
        return this.variants.find((v) => this.matches(v, null)) || null;
    },
    render() {
        // A choice that the other choices have made impossible is dropped.
        this.options().forEach((b) => {
            if (this.selected[b.dataset.attribute] === b.dataset.value && !this.available(b)) delete this.selected[b.dataset.attribute];
        });
        this.options().forEach((b) => {
            const on = this.selected[b.dataset.attribute] === b.dataset.value;
            const ok = this.available(b);
            b.disabled = !ok;
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
            b.classList.toggle('bg-primary', on);
            b.classList.toggle('text-white', on);
            b.classList.toggle('bg-white', !on);
            b.classList.toggle('text-primary', !on);
            b.classList.toggle('opacity-40', !ok);
            b.classList.toggle('cursor-not-allowed', !ok);
            b.classList.toggle('line-through', !ok);
        });

        const variant = this.current();
        const price = this.$root.querySelector('[data-price]');
        const compare = this.$root.querySelector('[data-compare-at]');
        const stock = this.$root.querySelector('[data-stock]');
        if (price) price.textContent = variant ? variant.priceLabel : this.defaults.price;
        if (compare) {
            const text = variant ? variant.compareAtLabel : this.defaults.compare;
            compare.textContent = text || '';
            compare.hidden = !text;
        }
        if (stock) {
            const out = variant ? variant.isOutOfStock : this.defaults.stockOut;
            stock.textContent = variant ? (out ? 'Out of stock' : 'In stock') : this.defaults.stock;
            stock.classList.toggle('text-error', out);
            stock.classList.toggle('text-accent', !out);
        }
        // Add to Cart needs a complete choice of a variant that is in stock (the server re-checks everything).
        const add = this.$root.querySelector('[data-action="add-to-cart"]');
        const input = this.$root.querySelector('[data-variant-input]');
        if (add && input) {
            const ready = !!variant && !variant.isOutOfStock && !this.adding;
            input.value = variant ? variant.id : '';
            add.disabled = !ready;
            add.setAttribute('aria-disabled', ready ? 'false' : 'true');
            const buy = this.$root.querySelector('[data-action="buy-now"]');
            if (buy) {
                buy.disabled = !ready;
                buy.setAttribute('aria-disabled', ready ? 'false' : 'true');
            }
        }
        const chat = this.$root.querySelector('[data-whatsapp]');
        if (chat) {
            const href = (variant && this.links.variants[variant.id]) || this.links.default;
            if (href) chat.setAttribute('href', href);
        }
    },
}));

// Cart (spec 09). The server computes every number; these components only send a change and show the
// server's answer. The badge count is kept in localStorage with a timestamp so a page that sits in the
// browser cache still shows the latest count for a minute (after that the server value wins).
window.announceCart = (count, version) => {
    try {
        localStorage.setItem('cartCount', JSON.stringify({ n: count, v: version, t: Date.now() }));
    } catch (e) {
        // Storage can be blocked; the badge then corrects itself on the next page load.
    }
    window.dispatchEvent(new CustomEvent('cart-updated', { detail: { itemCount: count } }));
};

Alpine.data('cartBadge', () => ({
    count: 0,
    init() {
        this.count = parseInt(this.$el.dataset.count || '0', 10);
        try {
            const stored = JSON.parse(localStorage.getItem('cartCount') || 'null');
            // This browser changed the cart after the version this page was rendered at, so the page is a
            // cached one: show the newer count. Otherwise the server value is right (merge, other tab).
            const rendered = parseInt(this.$el.dataset.version || '0', 10);
            if (stored && stored.v >= rendered && Date.now() - stored.t < 60000) this.count = stored.n;
        } catch (e) {
            // ignore unreadable storage
        }
        this.$el.hidden = false;
    },
    update(event) {
        this.count = event.detail.itemCount;
    },
    get visible() {
        return this.count > 0;
    },
    get label() {
        return this.count > 99 ? '99+' : String(this.count);
    },
}));

// The cart page: send one change (quantity or remove), then swap in the server-rendered cart region.
Alpine.data('cartPage', () => ({
    busy: false,
    error: '',
    async send(event) {
        const form = event.target;
        if (this.busy) return;
        this.busy = true;
        this.error = '';
        const row = form.closest('li');
        if (row) row.classList.add('opacity-60');
        try {
            const quantity = form.dataset.quantity;
            await window.api(form.dataset.api, {
                method: form.dataset.method,
                body: quantity ? { quantity: parseInt(quantity, 10) } : undefined,
            });
        } catch (e) {
            this.error = e.message;
        }
        await this.refresh();
        this.busy = false;
    },
    async refresh() {
        try {
            const response = await fetch('/cart', { credentials: 'same-origin', headers: { Accept: 'text/html' } });
            const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
            const next = doc.querySelector('#cart-region');
            if (next) {
                this.$refs.region.innerHTML = next.innerHTML;
                this.$refs.region.dataset.itemCount = next.dataset.itemCount;
                window.announceCart(parseInt(next.dataset.itemCount || '0', 10), parseInt(next.dataset.version || '0', 10));
            }
        } catch (e) {
            this.error = 'Could not refresh your cart. Reload the page.';
        }
    },
}));

// Apply or remove a coupon on the cart page (spec 10). It sends the code and nothing else, then asks the cart page to
// re-render: the discount shown is always the server's, never worked out here. The server re-validates at checkout.
Alpine.data('couponBox', () => ({
    busy: false,
    message: '',
    async apply() {
        const code = this.$refs.code.value.trim();
        if (this.busy) return;
        if (code === '') {
            this.message = 'Enter a coupon code.';
            return;
        }
        const applied = this.$root.dataset.applied;
        if (applied && applied.toUpperCase() !== code.toUpperCase() && !window.confirm('Replace ' + applied + ' with ' + code.toUpperCase() + '?')) {
            return;
        }
        this.busy = true;
        this.message = '';
        try {
            const result = await window.api('/api/cart/coupon', { method: 'POST', body: { code } });
            if (result.valid) {
                window.dispatchEvent(new CustomEvent('coupon-changed'));
            } else {
                this.message = result.message;
            }
        } catch (e) {
            this.message = e.message;
        }
        this.busy = false;
    },
    async remove() {
        if (this.busy) return;
        this.busy = true;
        try {
            await window.api('/api/cart/coupon', { method: 'DELETE' });
            window.dispatchEvent(new CustomEvent('coupon-changed'));
        } catch (e) {
            this.message = e.message;
        }
        this.busy = false;
    },
}));

// Coupon form (spec 10, 10-coupon §8.4b): a maximum discount applies only to a percentage coupon, so picking a fixed
// amount hides and clears it. The server rejects the combination either way.
Alpine.data('couponForm', () => ({
    busy: false,
    type: '',
    init() {
        this.type = this.$el.dataset.type || 'PERCENTAGE';
    },
    choose(event) {
        this.type = event.target.value;
        if (this.type !== 'PERCENTAGE') this.$refs.maximum.value = '';
    },
    start() {
        this.busy = true;
    },
    get isPercentage() {
        return this.type === 'PERCENTAGE';
    },
    get valueLabel() {
        return this.type === 'PERCENTAGE' ? 'Discount (%)' : 'Discount amount (৳)';
    },
}));

// Shipping rate form (spec 21): show the charge and the threshold only for the strategies that use them. The server
// enforces the same all-or-nothing rule; this only keeps a hidden field from being sent with a stale value.
Alpine.data('rateFields', () => ({
    strategy: 'FLAT',
    init() {
        this.strategy = this.$el.dataset.strategy || 'FLAT';
    },
    choose(event) {
        this.strategy = event.target.value;
        if (this.strategy === 'FREE') this.$refs.charge.value = '';
        if (this.strategy !== 'FREE_OVER_THRESHOLD') this.$refs.threshold.value = '';
    },
    get showCharge() {
        return this.strategy !== 'FREE';
    },
    get isThreshold() {
        return this.strategy === 'FREE_OVER_THRESHOLD';
    },
}));

// "This changes what customers are charged from now on" confirmation (spec 21). It shows the typed values for the admin
// to read; it prices nothing. Without JavaScript the form simply posts. Escape closes it; Tab stays inside it.
const takaText = (value) => {
    const n = Number(value);
    return value === '' || value === undefined || Number.isNaN(n)
        ? '(not a number)'
        : '৳' + n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
};
Alpine.data('confirmRate', () => ({
    busy: false,
    shown: false,
    currentText: '',
    nextText: '',
    ask() {
        const form = this.$root;
        const strategy = form.elements.strategy.value;
        const charge = form.elements.flat_amount.value.trim();
        const threshold = form.elements.free_over_amount.value.trim();
        this.currentText = form.dataset.current || '';
        this.nextText =
            strategy === 'FREE'
                ? 'Free'
                : strategy === 'FLAT'
                  ? 'Flat ' + takaText(charge)
                  : 'Free over ' + takaText(threshold) + ', otherwise ' + takaText(charge);
        this.shown = true;
        this.$nextTick(() => this.$refs.cancel.focus());
    },
    close() {
        this.shown = false;
    },
    trap(event) {
        event.preventDefault();
        (document.activeElement === this.$refs.cancel ? this.$refs.confirm : this.$refs.cancel).focus();
    },
    confirm() {
        this.busy = true;
        this.$root.submit();
    },
}));

// Delivery estimate on the cart (spec 21). It sends the district and area type the visitor chose and shows the server's
// answer; it never adds, rounds or guesses an amount. The choice survives the cart re-render in sessionStorage. A newer
// request cancels an older one, so a slow earlier answer can never overwrite a newer one.
const SHIPPING_KEY = 'frabrilike.cartDelivery';
const bdt = (amount) => '৳ ' + Number(amount).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
Alpine.data('shippingEstimate', () => ({
    district: '',
    areaType: '',
    line: 'Calculated at checkout',
    zone: '',
    hint: '',
    error: '',
    busy: false,
    timer: null,
    controller: null,
    init() {
        // A signed-in customer is priced on their saved address: no chooser, no body.
        if (this.$el.dataset.registered === '1') {
            this.$nextTick(() => this.fetchQuote());
            return;
        }
        try {
            const saved = JSON.parse(window.sessionStorage.getItem(SHIPPING_KEY) || 'null');
            if (saved && saved.district && saved.areaType) {
                this.district = saved.district;
                this.areaType = saved.areaType;
                this.$nextTick(() => this.fetchQuote());
            }
        } catch (e) {
            /* storage unavailable: the visitor simply chooses again */
        }
    },
    changed() {
        try {
            window.sessionStorage.setItem(SHIPPING_KEY, JSON.stringify({ district: this.district, areaType: this.areaType }));
        } catch (e) {
            /* ignore */
        }
        clearTimeout(this.timer);
        if (!this.district || !this.areaType) {
            this.reset();
            return;
        }
        this.timer = setTimeout(() => this.fetchQuote(), 300);
    },
    reset() {
        if (this.controller) this.controller.abort();
        this.line = 'Calculated at checkout';
        this.zone = '';
        this.hint = '';
        this.error = '';
        this.busy = false;
    },
    async fetchQuote() {
        if (this.controller) this.controller.abort();
        this.controller = new AbortController();
        const mine = this.controller;
        this.busy = true;
        this.line = 'Calculating…'; // never keep showing a stale figure for a new address
        this.zone = '';
        this.hint = '';
        this.error = '';
        try {
            const data = await window.api('/api/checkout/validate', {
                method: 'POST',
                body: this.$el.dataset.registered === '1' ? {} : { delivery: { district: this.district, areaUnitType: this.areaType } },
                signal: mine.signal,
            });
            if (mine !== this.controller) return;
            this.line = data.shipping.freeShippingApplied ? 'Free' : bdt(data.shippingAmount);
            this.zone = 'Delivery to ' + data.shipping.zoneName;
            this.hint = data.shipping.freeShippingRemaining !== null ? 'Add ' + bdt(data.shipping.freeShippingRemaining) + ' more for free delivery' : '';
        } catch (e) {
            if (e && e.name === 'AbortError') return;
            if (mine !== this.controller) return;
            this.line = 'Calculated at checkout';
            this.error = e && e.status === 429 ? 'Could not update the delivery charge. Try again in a moment.' : 'Delivery charge unavailable right now. It will be calculated at checkout.';
        }
        if (mine === this.controller) this.busy = false;
    },
}));

Alpine.start();
