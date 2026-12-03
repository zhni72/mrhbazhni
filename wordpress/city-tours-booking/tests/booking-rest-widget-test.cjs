'use strict';
// Only mocked fetch/DOM: no HTTP, browser, cart, reservation or payment side effect.
const assert = require('node:assert/strict');
const test = require('node:test');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

assert.ok(process.env.CTB_TEST_FIXTURES, 'Run the PHP contract test first and pass CTB_TEST_FIXTURES');
const fixtures = JSON.parse(process.env.CTB_TEST_FIXTURES);
const source = fs.readFileSync(path.join(__dirname, '../assets/booking-widget.js'), 'utf8');
const generic = 'Erreur cr\u00e9ation r\u00e9servation';
function setup(localization, replies) {
    const calls = [], messages = [], logs = [], loading = [];
    const window = { ctb_ajax: localization, location: { href: 'https://site.invalid/product/mock' } };
    const context = {
        window, URLSearchParams,
        document: { addEventListener() {}, readyState: 'loading' },
        console: { log(...args) { logs.push(args); }, error(...args) { logs.push(args); } },
        setTimeout() { throw new Error('Unexpected timer in isolated contract test'); },
        async fetch(url, options) {
            calls.push({ url, options });
            assert.ok(replies.length, 'No unexpected request or automatic retry');
            const reply = replies.shift();
            if (reply instanceof Error) throw reply;
            return reply;
        },
    };
    vm.runInNewContext(source + '\n;globalThis.BookingUnderTest = CityToursBooking;', context);
    context.BookingUnderTest.prototype.init = function() {};
    const booking = new context.BookingUnderTest({ dataset: { tourId: '27' } });
    booking.showMessage = (message, type) => messages.push({ message, type });
    booking.setLoadingState = (value) => loading.push(value);
    return { booking, calls, messages, logs, loading, window };
}
function response(body, status = 200, type = 'application/json; charset=UTF-8') {
    return new Response(body, { status, headers: type ? { 'Content-Type': type } : {} });
}
async function submit(context) { await context.booking.processBooking('2099-06-17', 3, 2, 9, 1); }

for (const [mode, localization] of Object.entries(fixtures.localizations)) {
    test('canonical localized URL and unchanged cart payload: ' + mode, async () => {
        const context = setup(localization, [response(JSON.stringify(fixtures.success)), response(''), response('{}')]);
        await submit(context);
        assert.equal(context.booking.bookingInitUrl, localization.booking_init_url);
        assert.equal(context.calls.length, 3);
        const [init, clear, add] = context.calls;
        assert.equal(init.url, localization.booking_init_url);
        assert.equal(init.options.method, 'POST');
        assert.deepEqual(JSON.parse(init.options.body), { tour_id: 27, date: '2099-06-17', slot_id: 9, adults: 3, children: 2, total_price: 1, currency: 'EUR' });
        assert.equal(clear.url, '/?wc-ajax=clear_cart');
        assert.equal(add.url, '/?wc-ajax=add_to_cart');
        assert.equal(add.options.credentials, 'include');
        assert.deepEqual(Object.fromEntries(add.options.body), {
            product_id: '3101', quantity: '1', custom_price: '216', reservation_id: '91',
            token: fixtures.success.data.reservation_token,
        });
        assert.equal(context.window.location.href, '/checkout/');
        assert.equal(context.messages.length, 0);
    });
    test('older localization without full URL uses canonical fallback: ' + mode, () => {
        const older = { ...localization };
        delete older.booking_init_url;
        const context = setup(older, []);
        assert.equal(context.booking.bookingInitUrl, localization.booking_init_url);
        assert.ok(!context.booking.bookingInitUrl.endsWith('.php'));
    });
}
test('full WP URL is authoritative, including query/filter parameters', () => {
    const url = 'https://site.invalid/sub/index.php?rest_route=%2Fcity-tours%2Fv1%2Finit-booking&lang=en';
    assert.equal(setup({ booking_init_url: url, api_base: '/unused/' }, []).booking.bookingInitUrl, url);
});
test('same-origin default without localization', () => {
    assert.equal(setup(undefined, []).booking.bookingInitUrl, '/wp-json/city-tours/v1/init-booking');
});

const failures = [
    ['404 HTML', () => response('<html>Private server path /srv/private</html>', 404, 'text/html')],
    ['500 HTML', () => response('<html>Internal Error</html>', 500, 'text/html')],
    ['200 HTML', () => response('<html>Not the REST response</html>', 200, 'text/html')],
    ['invalid JSON', () => response('<invalid-json>', 200)],
    ['empty JSON body', () => response('', 200)],
    ['null JSON', () => response('null')],
    ['array JSON', () => response('[]')],
    ['missing data', () => response('{"success":true}')],
    ['null data', () => response('{"success":true,"data":null}')],
    ['missing reservation', () => response('{"success":true,"data":{}}')],
    ['non-boolean success', () => response('{"success":"true","data":{"reservation_id":91}}')],
    ['HTTP failure with misleading success', () => response(JSON.stringify(fixtures.success), 500)],
    ['WP REST technical error', () => response('{"code":"rest_no_route","message":"Private details"}', 404)],
    ['private JSON error', () => response('{"success":false,"error":"Private server path /srv/private"}', 500)],
    ['HTML in error field', () => response('{"success":false,"error":"<script>private</script>"}', 400)],
    ['text/plain error', () => response('Private details', 503, 'text/plain')],
    ['network exception', () => new Error('Private server path /srv/private')],
];
for (const [name, make] of failures) {
    test('safe failure, no cart mutation or retry: ' + name, async () => {
        const context = setup(fixtures.localizations.pretty, [make()]);
        await submit(context);
        assert.equal(context.calls.length, 1);
        assert.equal(context.messages.length, 1);
        assert.equal(context.messages[0].message, '\u274c ' + generic);
        assert.equal(context.messages[0].type, 'error');
        assert.deepEqual(context.loading, [true, false]);
        assert.equal(context.window.location.href, 'https://site.invalid/product/mock');
        assert.ok(!JSON.stringify(context.logs).includes('Private'));
        assert.ok(!JSON.stringify(context.logs).includes('<'));
    });
}
for (const message of [
    'Missing required booking data', 'Bookings require at least one adult.',
    'Invalid child participant count.', 'Invalid date format',
    'No WooCommerce product is mapped to this tour',
    'Please choose an available time slot for this tour date', 'Invalid calculated price',
    'This tour requires a minimum of 2 participants.', 'This tour accepts a maximum of 12 participants.',
    'Only 3 place(s) available', 'Reservation could not be created', 'Server error while creating reservation',
]) {
    test('existing public booking message preserved: ' + message, async () => {
        const context = setup(fixtures.localizations.pretty, [response(JSON.stringify({ success: false, error: message }), 400)]);
        await submit(context);
        assert.equal(context.messages[0].message, '\u274c ' + message);
        assert.equal(context.calls.length, 1);
    });
}
test('structured +json error response is understood safely', async () => {
    const context = setup(fixtures.localizations.pretty, [response('{"success":false,"error":"Invalid date format"}', 400, 'application/problem+json')]);
    await submit(context);
    assert.equal(context.messages[0].message, '\u274c Invalid date format');
});
test('known product mapping message remains intact without cart calls', async () => {
    const body = structuredClone(fixtures.success);
    delete body.data.wc_product_id;
    const context = setup(fixtures.localizations.pretty, [response(JSON.stringify(body))]);
    await submit(context);
    assert.equal(context.calls.length, 1);
    assert.ok(context.messages[0].message.includes('Aucun produit WooCommerce'));
});
