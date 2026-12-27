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
    assert.equal(list.children.length, 2);
    assert.equal(list.children[0].className, 'ops-booking');
    assert.match(list.children[0].innerHTML, /&lt;TTPP_TWR&gt;/);
    assert.match(list.children[0].innerHTML, /Anne &amp; Co/);
    assert.match(list.children[0].innerHTML, /1 Jan 2025/);
    assert.match(list.children[0].innerHTML, /datetime="2025-01-01T10:00:00.000Z">10:00/);
    assert.match(list.children[0].innerHTML, /datetime="2025-01-01T12:00:00.000Z">12:00/);
    assert.match(list.children[0].innerHTML, />UTC</);
    assert.match(list.children[1].innerHTML, /href="\/subdirectory\/controller-schedule"/);
});

test('shows both dates for a booking spanning UTC midnight', async () => {
    const { list } = await renderBookings(() => ({
        ok: true,
        json: async () => ({ bookings: [{ callsign: 'TTPP_TWR', controller: 'Anne', start: 1735772400, end: 1735779600 }] }),
    }));
    assert.match(list.children[0].innerHTML, /1 Jan 2025 – 2 Jan 2025/);
    assert.match(list.children[0].innerHTML, />23:00</);
    assert.match(list.children[0].innerHTML, />01:00</);
});

test('shows an empty message when there are no bookings', async () => {
    const { list } = await renderBookings(() => ({ ok: true, json: async () => ({ bookings: [] }) }));
    assert.equal(list.children[0].className, 'ops-booking-empty');
    assert.match(list.children[0].innerHTML, /No upcoming bookings/);
    assert.equal(list.children[1].className, 'ops-booking-footer');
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
    assert.equal(list.children[0].className, 'ops-booking-empty');
    poll();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(count, 2);
});