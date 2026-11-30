/*
 * Homepage Builder helpers (spec 17). Alpine only improves the form: the server validates every field, decides every
 * status and order, and checks permission. Registered with Alpine.data because the CSP build has no inline JS.
 */
import Alpine from '@alpinejs/csp';
import { api, ApiError } from './api';

// The section editor: shows only the fields that matter for the chosen mode. A hidden group is disabled, so its
// inputs are not submitted (the server rejects settings that do not belong to the chosen mode).
Alpine.data('cmsSectionForm', () => ({
    busy: false,
    mode: '',
    rule: '',
    linkType: '',
    init() {
        this.mode = this.$el.dataset.mode || '';
        this.rule = this.$el.dataset.rule || '';
        this.linkType = this.$el.dataset.linkType || '';
    },
    start() {
        this.busy = true;
    },
    get idle() {
        return !this.busy;
    },
    get automatic() {
        return this.mode === 'AUTOMATIC';
    },
    get notAutomatic() {
        return this.mode !== 'AUTOMATIC';
    },
    get manual() {
        return this.mode === 'MANUAL';
    },
    get notManual() {
        return this.mode !== 'MANUAL';
    },
    get categoryRule() {
        return this.mode === 'AUTOMATIC' && this.rule === 'CATEGORY';
    },
    get noCategoryRule() {
        return !(this.mode === 'AUTOMATIC' && this.rule === 'CATEGORY');
    },
    get linksToCategory() {
        return this.linkType === 'CATEGORY';
    },
    get notLinksToCategory() {
        return this.linkType !== 'CATEGORY';
    },
    // A promo banner that links to a category sends the shopper to /category/{slug}: the link is filled in here, so the
    // storefront only ever needs the button link.
    categoryChosen(event) {
        const option = event.target.selectedOptions[0];
        const slug = option ? option.dataset.slug : '';
        const url = this.$el.querySelector('#cta_url');
        const label = this.$el.querySelector('#cta_label');
        if (slug && url) {
            url.value = '/category/' + slug;
            if (label && !label.value) label.value = 'Shop now';
        }
    },
    get linksToCoupon() {
        return this.linkType === 'COUPON';
    },
    get notLinksToCoupon() {
        return this.linkType !== 'COUPON';
    },
}));

// An ordered picker for products (searches the CMS lookup route) or categories (a fixed list). It only collects ids:
// "Save" submits the whole ordered list in one request, and the server checks them.
Alpine.data('cmsPicker', () => ({
    selected: [],
    options: [],
    results: [],
    q: '',
    busy: false,
    searching: false,
    error: '',
    lookupUrl: '',
    announce: '',
    init() {
        const d = this.$el.dataset;
        this.lookupUrl = d.lookupUrl || '';
        this.selected = JSON.parse(d.selected || '[]');
        this.options = JSON.parse(d.options || '[]');
    },
    start() {
        this.busy = true;
    },
    get available() {
        const taken = new Set(this.selected.map((s) => s.id));
        return this.options.filter((o) => !taken.has(o.id));
    },
    get hasSelected() {
        return this.selected.length > 0;
    },
    get empty() {
        return this.selected.length === 0;
    },
    async search() {
        this.error = '';
        this.searching = true;
        try {
            const query = encodeURIComponent(this.q.trim());
            const result = await api(this.lookupUrl + '?pageSize=20&q=' + query);
            const taken = new Set(this.selected.map((s) => s.id));
            this.results = result.data.filter((r) => !taken.has(r.id)).map((r) => ({ ...r, inactive: !r.isActive }));
        } catch (e) {
            this.error = e instanceof ApiError ? e.message : 'The search failed. Try again.';
        } finally {
            this.searching = false;
        }
    },
    add(event) {
        const id = event.currentTarget.dataset.id;
        const found = [...this.results, ...this.options].find((r) => r.id === id);
        if (!found || this.selected.some((s) => s.id === id)) return;
        const item = { id: found.id, name: found.name, slug: found.slug, imageUrl: found.imageUrl ?? null, isActive: found.isActive ?? true };
        this.selected.push(item);
        this.results = this.results.filter((r) => r.id !== id);
        this.announce = item.name + ' added.';
    },
    addFromSelect(event) {
        const select = this.$el.querySelector('select');
        const id = select ? select.value : '';
        if (!id) return;
        const item = this.options.find((r) => r.id === id);
        if (item && !this.selected.some((s) => s.id === id)) {
            this.selected.push(item);
            this.announce = item.name + ' added.';
        }
        select.value = '';
    },
    remove(event) {
        const index = parseInt(event.currentTarget.dataset.index, 10);
        const [gone] = this.selected.splice(index, 1);
        this.announce = (gone ? gone.name : 'Item') + ' removed.';
    },
    up(event) {
        const i = parseInt(event.currentTarget.dataset.index, 10);
        if (i > 0) this.selected.splice(i - 1, 2, this.selected[i], this.selected[i - 1]);
    },
    down(event) {
        const i = parseInt(event.currentTarget.dataset.index, 10);
        if (i < this.selected.length - 1) this.selected.splice(i, 2, this.selected[i + 1], this.selected[i]);
    },
}));

// One image field (desktop, mobile or campaign hero): uploads through the storage pipeline and keeps the returned URL.
Alpine.data('cmsImage', () => ({
    url: '',
    kind: '',
    uploadUrl: '',
    busy: false,
    error: '',
    init() {
        const d = this.$el.dataset;
        this.url = d.url || '';
        this.kind = d.kind;
        this.uploadUrl = d.uploadUrl;
    },
    get idle() {
        return !this.busy;
    },
    get hasImage() {
        return this.url !== '';
    },
    get noImage() {
        return this.url === '';
    },
    async pick(event) {
        const file = event.target.files[0];
        if (!file) return;
        this.error = '';
        this.busy = true;
        try {
            const form = new FormData();
            form.append('file', file);
            const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
            const response = await fetch(this.uploadUrl + '?kind=' + encodeURIComponent(this.kind), {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(token ? { 'X-CSRF-TOKEN': token } : {}) },
                body: form,
            });
            const payload = await response.json().catch(() => null);
            if (!response.ok) {
                this.error = payload?.error?.message ?? 'The image could not be uploaded.';
            } else {
                this.url = payload.data.url;
            }
        } catch {
            this.error = 'Could not reach the server. Check your connection and try again.';
        } finally {
            this.busy = false;
            event.target.value = '';
        }
    },
    clear() {
        this.url = '';
    },
}));
