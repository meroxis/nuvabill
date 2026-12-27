import assert from 'node:assert/strict';
import { afterEach, mock, test } from 'node:test';
import { cleanDomain, looksComplete, orderQuote, quoteFields } from '../../resources/js/order-quote.js';

afterEach(() => mock.restoreAll());

function formOf(entries) {
    const form = new FormData();
    entries.forEach(([key, value]) => form.append(key, value));

    return form;
}

/** The component as Alpine makes it, with the form it reads. */
function component(config, form) {
    const data = orderQuote({ url: '/store-api/quote', text: { renews: 'Renews at :amount' }, ...config });
    data.$refs = { form };

    return data;
}

test('a typed address becomes a plain domain, and half a name is not asked about', () => {
    assert.equal(cleanDomain(' https://www.My-Shop.com/cart?x=1 '), 'my-shop.com');
    assert.equal(looksComplete('my-shop.co.uk'), true);
    assert.equal(looksComplete('my-shop'), false);
    assert.equal(looksComplete('my-shop.'), false);
});

test('only what decides the price is sent', () => {
    const fields = quoteFields(formOf([
        ['_token', 'secret'], ['product_id', '4'], ['billing_cycle', 'annually'], ['addons[]', '1'], ['addons[]', '2'],
        ['resources[ram]', '3'], ['secret_fields[root_password]', 'hunter2'], ['fields[hostname]', 'a.b'],
        ['domain', 'www.shop.com'], ['register_domain', '0'], ['register_domain', '1'],
    ]));

    assert.deepEqual([...fields.entries()], [
        ['product_id', '4'], ['billing_cycle', 'annually'], ['addons[]', '1'], ['addons[]', '2'],
        ['resources[ram]', '3'], ['domain', 'shop.com'], ['domain_action', 'register'],
    ]);
    assert.equal(quoteFields(formOf([['domain', 'shop.com'], ['register_domain', '0']])).get('domain_action'), 'own');
    assert.equal(quoteFields(formOf([['domain', 'sho']])).has('domain'), false);
});

test('the answer replaces the total, and a problem never leaves an old price', async (t) => {
    globalThis.FormData = class extends FormData {
        constructor(form) {
            super();
            form?.forEach?.((value, key) => this.append(key, value));
        }
    };
    const answers = [
        { ok: true, status: 200, json: async () => ({ total_label: '$20', renewal: '$10 monthly', lines: [] }) },
        { ok: false, status: 422, json: async () => ({ errors: { domain: ['We do not sell .xyz domains.'] } }) },
        { ok: false, status: 429, json: async () => ({ message: 'Too Many Attempts.' }) },
    ];
    const fetch = mock.method(globalThis, 'fetch', async () => answers.shift());
    const data = component({ quote: { total_label: '$10' } }, formOf([['_token', 'abc'], ['product_id', '4']]));

    assert.equal(data.total(), '$10');
    await data.refresh();
    assert.equal(data.total(), '$20');
    assert.equal(data.renewsText(), 'Renews at $10 monthly');
    assert.equal(fetch.mock.calls[0].arguments[1].headers['X-CSRF-TOKEN'], 'abc');

    await data.refresh();
    assert.equal(data.total(), '—');
    assert.equal(data.problem, 'We do not sell .xyz domains.');

    await data.refresh();
    assert.equal(data.total(), '—');
    assert.equal(data.problem, '');
    assert.equal(data.loading, false);
});

test('an answer that arrives late is ignored', async () => {
    const waiting = [];
    mock.method(globalThis, 'fetch', () => new Promise((resolve) => waiting.push(resolve)));
    const data = component({}, formOf([['product_id', '4']]));
    const answer = (label) => ({ ok: true, status: 200, json: async () => ({ total_label: label }) });

    const first = data.refresh();
    const second = data.refresh();
    waiting[1](answer('$2'));
    await second;
    waiting[0](answer('$1'));
    await first;

    assert.equal(data.total(), '$2');
});
