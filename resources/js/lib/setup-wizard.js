/**
 * Setup wizard on /kurulum (docs/architecture/setup-wizard.md): picks the
 * cheapest plan that fits, the restaurant app add-on quantities and the
 * devices a business needs. Display only: amounts are minor units from the
 * server, the links carry quantities (never amounts) and the server prices
 * everything again at registration.
 *
 * Registered as Alpine.data('setupWizard') before Alpine starts.
 */

const MAX = 50;
const QUOTE_MAX = 2000;

// Device roles in display order (keys of marketing.setup.devices; S2 setup_role values).
const OWNABLE = ['pos_pc', 'receipt_printer', 'kitchen_display', 'kitchen_printer', 'waiter_phone'];

export function setupWizard(config) {
    return {
        config,
        mode: config.app ? 'app' : 'qr',
        branches: 1,
        tables: 8,
        waiters: 2,
        kitchen: 'screen',
        owned: { pos_pc: false, receipt_printer: false, kitchen_display: false, kitchen_printer: false, waiter_phone: true },
        onsite: false,
        // Role keys the visitor does not want from us (default: supply every recommended product not owned).
        skip: {},
        province: config.onsite?.home ?? '',
        step: 0,
        done: false,

        steps() {
            return this.mode === 'app' ? ['business', 'team', 'devices', 'install'] : ['business', 'install'];
        },
        current() {
            return this.steps()[Math.min(this.step, this.steps().length - 1)];
        },
        isLast() {
            return this.step >= this.steps().length - 1;
        },
        next() {
            if (this.isLast()) {
                this.done = true;
            } else {
                this.step++;
            }
            this.$nextTick(() => this.$refs.top?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
        },
        back() {
            if (this.done) {
                this.done = false;
            } else if (this.step > 0) {
                this.step--;
            }
        },
        setMode(mode) {
            this.mode = mode;
            this.step = 0;
        },
        change(key, delta, min) {
            this[key] = Math.min(MAX, Math.max(min, this[key] + delta));
        },

        // Package ------------------------------------------------------------

        planCost(plan) {
            const extra = plan.extraMonthly === null ? 0 : Math.max(0, this.branches - plan.included) * plan.extraMonthly;

            return plan.monthly + extra;
        },
        plan() {
            // Till tables are location_tables, so max_tables limits the restaurant app too.
            const tables = this.mode === 'app' ? this.tables * this.branches : 0;
            const fits = this.config.plans.filter((p) => (p.maxLocations === null || p.maxLocations >= this.branches)
                && (p.maxTables === null || p.maxTables >= tables));

            return fits.sort((a, b) => this.planCost(a) - this.planCost(b))[0] ?? null;
        },
        withApp() {
            return this.mode === 'app' && this.config.app !== null;
        },
        extraWaiters() {
            return this.withApp() ? Math.min(MAX, Math.max(0, this.waiters - this.config.app.includedWaiters) * this.branches) : 0;
        },
        appCost() {
            if (! this.withApp()) {
                return 0;
            }
            const r = this.config.app.rates;

            return r.monthly + (this.branches - 1) * r.additional + this.extraWaiters() * r.waiter;
        },
        total() {
            const plan = this.plan();

            return plan ? this.planCost(plan) + this.appCost() : null;
        },

        // Devices ------------------------------------------------------------

        devices() {
            const b = this.branches;
            const list = [];

            if (this.mode === 'app') {
                list.push({ key: 'pos_pc', qty: b });
                list.push({ key: 'receipt_printer', qty: b });
                if (['screen', 'both'].includes(this.kitchen)) list.push({ key: 'kitchen_display', qty: b });
                if (['printer', 'both'].includes(this.kitchen)) list.push({ key: 'kitchen_printer', qty: b });
                if (this.waiters > 0) list.push({ key: 'waiter_phone', qty: this.waiters * b });
            }
            list.push({ key: 'qr_stand', qty: (this.tables > 0 ? this.tables : 1) * b });

            return list.map((d) => {
                const owned = OWNABLE.includes(d.key) && this.owned[d.key];
                const product = this.config.products?.[d.key] ?? null;
                const inSet = (this.config.bundles ?? []).some((b) => d.key in b.roles);

                return { ...d, owned, product, available: product !== null || inSet, want: ! owned && ! this.skip[d.key] };
            });
        },
        toggleBuy(key) {
            this.skip[key] = ! this.skip[key];
        },
        /**
         * What we would supply: sets first (when every role they cover is
         * still needed), then single products for what is left.
         */
        purchases() {
            const rows = this.devices().filter((d) => d.want && d.available);
            const remaining = Object.fromEntries(rows.map((d) => [d.key, d.qty]));
            const lines = [];

            for (const bundle of this.config.bundles ?? []) {
                const roles = Object.entries(bundle.roles);
                if (! roles.length || ! roles.every(([role]) => (remaining[role] ?? 0) > 0)) continue;
                const qty = Math.min(bundle.max, ...roles.map(([role, per]) => Math.floor(remaining[role] / per)));
                if (qty <= 0) continue;
                roles.forEach(([role, per]) => { remaining[role] -= qty * per; });
                lines.push({ product: bundle, qty, roles: roles.map(([role]) => role) });
            }
            for (const d of rows) {
                if (remaining[d.key] > 0 && d.product) {
                    lines.push({ product: d.product, qty: Math.min(remaining[d.key], d.product.max), roles: [d.key] });
                }
            }

            return lines;
        },
        coveredBy(key) {
            return this.purchases().filter((line) => line.roles.includes(key)).map((line) => line.product);
        },
        // Product details are server-rendered <dialog>s (marketing/setup.blade.php).
        details(id) {
            document.getElementById('setup-product-' + id)?.showModal();
        },
        bought() {
            return this.purchases();
        },
        devicesTotal() {
            return this.purchases().reduce((sum, line) => sum + line.qty * line.product.price, 0);
        },

        ownable() {
            return this.devices().filter((d) => OWNABLE.includes(d.key));
        },

        // Installation -------------------------------------------------------

        onsiteFee() {
            const o = this.config.onsite;
            if (! o || ! this.onsite || ! this.config.provinces.includes(this.province)) {
                return null;
            }

            return this.province === o.home ? o.homeAmount : o.amount;
        },

        // Links --------------------------------------------------------------

        registerUrl() {
            const plan = this.plan();
            const params = new URLSearchParams();
            if (plan) params.set('plan', plan.code);
            if (this.withApp()) {
                params.set('app', '1');
                params.set('branches', Math.min(this.branches, plan?.maxLocations ?? MAX));
                params.set('pos', 0);
                params.set('waiter', this.extraWaiters());
                params.set('kitchen', 0);
            }
            this.cartParams(params);
            const query = params.toString();

            return this.config.urls.register + (query ? '?' + query : '');
        },
        // Signed-in owners add the devices to their own shop cart (confirmed there) instead of registering.
        shopUrl() {
            const query = this.cartParams(new URLSearchParams()).toString();

            return this.config.urls.shop + (query ? '?' + query : '');
        },
        cartParams(params) {
            // Quantities only; registration and the shop validate them and price them again.
            const cart = {};
            this.purchases().forEach((line) => { cart[line.product.id] = (cart[line.product.id] ?? 0) + line.qty; });
            Object.entries(cart).forEach(([id, qty]) => params.set(`cart[${id}]`, qty));

            return params;
        },
        quoteUrl() {
            const params = new URLSearchParams({ subject: 'devices', message: this.quote().slice(0, QUOTE_MAX) });

            return this.config.urls.contact + '?' + params;
        },
        quote() {
            const t = this.config.text;
            const plan = this.plan();
            const lines = [t.quote_title, ''];

            lines.push(`${t.mode}: ${this.mode === 'app' ? t.mode_app : t.mode_qr}`);
            lines.push(`${t.branches}: ${this.branches} · ${t.tables}: ${this.tables}`);
            if (this.mode === 'app') {
                lines.push(`${t.waiters}: ${this.waiters} · ${t.kitchen}: ${t['kitchen_' + this.kitchen]}`);
            }
            if (plan) {
                lines.push(`${t.package}: ${plan.name}${this.withApp() ? ' ' + t.with_app : ''} (${this.fmt(this.total())}${t.per_month})`);
            }

            const supply = this.devices().filter((d) => d.want);

            const owned = this.devices().filter((d) => d.owned);
            if (supply.length) {
                lines.push('', `${t.supply}:`, ...supply.map((d) => `- ${d.qty} × ${t.devices[d.key]}`));
            }
            const purchases = this.purchases();
            if (purchases.length) {
                lines.push('', `${t.products}:`, ...purchases.map((line) => `- ${line.qty} × ${line.product.name}${line.product.contents ? ` (${line.product.contents})` : ''}`));
                lines.push(`${t.devices_total}: ${this.fmt(this.devicesTotal())}`);
            }
            if (owned.length) {
                lines.push('', `${t.owned}:`, ...owned.map((d) => `- ${t.devices[d.key]}`));
            }
            if (this.config.onsite) {
                const fee = this.onsiteFee();
                lines.push('', `${t.onsite}: ${fee === null ? t.onsite_none : `${this.province} (${fee === 0 ? t.free : this.fmt(fee)})`}`);
            }
            lines.push('', `${t.note}: `);

            return lines.join('\n');
        },

        fmt(minor) {
            return new Intl.NumberFormat(this.config.locale, {
                style: 'currency',
                currency: this.config.currency,
                minimumFractionDigits: minor % 100 ? 2 : 0,
                maximumFractionDigits: 2,
            }).format(minor / 100);
        },
    };
}

export function registerSetupWizard() {
    document.addEventListener('alpine:init', () => {
        window.Alpine.data('setupWizard', setupWizard);
    });
}
