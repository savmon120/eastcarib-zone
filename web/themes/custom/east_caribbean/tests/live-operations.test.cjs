const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../js/live-operations.js'), 'utf8');

async function renderBookings(getBookings, liveResponse = { controllers: [] }) {
    const list = {
        children: [],
        replaceChildren(...children) { this.children = children; },
        appendChild(child) { this.children.push(child); },
    };
    const wrapper = { dataset: {} };
    const requests = [];
    let poll;
    const Drupal = {
        behaviors: {},
        t: text => text,
        url: route => '/subdirectory/' + route,
        checkPlain: value => value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'),
    };
    const context = {
        querySelector(selector) {
            return {
                '#booked-controllers-list': list,
                '.live-operations-card': wrapper,
            }[selector] || null;
        },
    };
    const document = {
        hidden: false,
        createElement: () => ({}),
        addEventListener() {},
    };
    const sandbox = {
        Drupal,
        drupalSettings: {},
        document,
        window: {},
        console: { error() {} },
        setInterval(callback, delay) {
            assert.equal(delay, 60000);
            poll = callback;
            return 1;
        },
        clearInterval() {},
        fetch: async url => {
            requests.push(url);
            if (url === '/subdirectory/api/fir-bookings/upcoming') {
                return getBookings();
            }
            if (liveResponse instanceof Error) throw liveResponse;
            return { ok: true, json: async () => liveResponse };
        },
    };
    vm.runInNewContext(script, sandbox);
    Drupal.behaviors.eczLiveOperations.attach(context, {});
    await new Promise(resolve => setImmediate(resolve));
    return { list, requests, poll };
}

test('renders public bookings in UTC and escapes user-supplied text', async () => {
    const { list, requests } = await renderBookings(() => ({
        ok: true,
        json: async () => ({ bookings: [{ callsign: '<TTPP_TWR>', controller: 'Anne & Co', start: 1735725600, end: 1735732800 }] }),
    }));
    assert.ok(requests.includes('/subdirectory/api/fir-bookings/upcoming'));
    assert.equal(list.children.length, 1);
    assert.match(list.children[0].innerHTML, /&lt;TTPP_TWR&gt;/);
    assert.match(list.children[0].innerHTML, /Anne &amp; Co/);
    assert.match(list.children[0].innerHTML, /01 Jan, 10:00.*01 Jan, 12:00 UTC/s);
});

test('shows an empty message when there are no bookings', async () => {
    const { list } = await renderBookings(() => ({ ok: true, json: async () => ({ bookings: [] }) }));
    assert.equal(list.children[0].className, 'ops-empty');
    assert.equal(list.children[0].textContent, 'No upcoming bookings.');
});

test('shows an error when bookings cannot be loaded', async () => {
    const { list } = await renderBookings(() => ({ ok: false }));
    assert.equal(list.children[0].className, 'ops-error');
    assert.equal(list.children[0].textContent, 'Unable to load upcoming bookings.');
});

test('loads bookings independently of live feed errors and refreshes on polling', async () => {
    let count = 0;
    const { list, poll } = await renderBookings(() => {
        count++;
        return { ok: true, json: async () => ({ bookings: [] }) };
    }, new Error('Live feed unavailable'));
    assert.equal(list.children[0].className, 'ops-empty');
    poll();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(count, 2);
});