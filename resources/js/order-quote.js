/**
 * The live "Total due today" on the store's product page. The server works out every price: this
 * sends the choices made so far to the store's quote address and shows the answer, so the total
 * always matches the cart, with add-ons, extras, setup fees and tax.
 *
 * Usage: <div x-data="orderQuote(@js($config))"> around the order form (x-ref="form"), where
 * $config is {cycle, quote, url, text: {renews}} and quote is QuickOrderController::firstQuote().
 */

/** Fields a price never needs: the token goes in a header, the others may hold what the client typed for the server. */
const NOT_FOR_PRICES = /^(_token|register_domain|fields\[|secret_fields\[)/;

/**
 * "https://www.My-Shop.com/" as the store reads it: "my-shop.com".
 *
 * @param {*} value
 * @returns {string}
 */
export function cleanDomain(value) {
    return String(value ?? '')
        .trim()
        .toLowerCase()
        .replace(/^https?:\/\//, '')
        .replace(/^www\./, '')
        .replace(/[/?#].*$/, '');
}

/**
 * A whole domain name, not one that is still being typed.
 *
 * @param {string} domain
 * @returns {boolean}
 */
export function looksComplete(domain) {
    return /^[^\s.]+(\.[^\s.]+)*\.[^\s.]{2,}$/.test(domain);
}

/**
 * What to ask the store: the form's choices, with the domain only once it is a whole name.
 *
 * @param {FormData} form
 * @returns {FormData}
 */
export function quoteFields(form) {
    const domain = cleanDomain(form.get('domain'));
    // The checkbox comes after its hidden 0, so the last value counts.
    const register = form.getAll('register_domain').at(-1) === '1';
    const fields = new FormData();

    for (const [key, value] of form.entries()) {
        if (key !== 'domain' && !NOT_FOR_PRICES.test(key)) {
            fields.append(key, value);
        }
    }

    if (looksComplete(domain)) {
        fields.set('domain', domain);
        fields.set('domain_action', register ? 'register' : 'own');
    }

    return fields;
}

export function orderQuote(config = {}) {
    const delay = config.delay ?? 300;

    return {
        cycle: config.cycle ?? null,
        quote: config.quote ?? null,
        problem: '',
        loading: false,
        timer: null,
        asked: 0,

        init() {
            // Choices that came back after an error are not in the first price yet.
            this.changed();
        },

        destroy() {
            clearTimeout(this.timer);
        },

        changed() {
            if (!config.url) {
                return;
            }

            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.refresh(), delay);
        },

        total() {
            return this.quote?.total_label ?? '—';
        },

        renewsText() {
            return this.quote?.renewal ? String(config.text?.renews ?? '').split(':amount').join(this.quote.renewal) : '';
        },

        /** Add-ons and extras under a line, for example "+ Daily backups". */
        extrasOf(line) {
            return [...(line.addons ?? []), ...(line.resources ?? [])];
        },

        async refresh() {
            const form = new FormData(this.$refs.form);
            const id = ++this.asked;
            this.loading = true;

            try {
                const response = await fetch(config.url, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': String(form.get('_token') ?? '') },
                    body: quoteFields(form),
                });
                const body = await response.json().catch(() => ({}));

                // A newer price was asked for while this one was on its way.
                if (id !== this.asked) {
                    return;
                }

                // Never leave the price of an earlier choice on the page.
                this.quote = response.ok ? body : null;
                this.problem = response.status === 422 ? (Object.values(body.errors ?? {}).flat()[0] ?? body.message ?? '') : '';
            } catch {
                // No connection: the cart shows the price, so ordering still works.
                if (id === this.asked) {
                    this.quote = null;
                    this.problem = '';
                }
            } finally {
                if (id === this.asked) {
                    this.loading = false;
                }
            }
        },
    };
}
