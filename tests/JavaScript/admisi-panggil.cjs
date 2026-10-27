const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { test } = require('node:test');
const vm = require('node:vm');

const input = JSON.parse(readFileSync(0, 'utf8'));
const source = [...input.html.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script>/g)]
    .map((match) => match[1]).join('\n');
const ticket = input.created.payload.antrian;

function setup({ active = true, pusherAvailable = true, pusherThrows = false } = {}) {
    const requests = [];
    const timers = new Map();
    const handlers = new Map();
    const documentHandlers = new Map();
    const windowHandlers = new Map();
    const connections = [];
    const alerts = [];
    let ready;
    let timerId = 0;
    const table = {
        data: [], draws: [],
        clear() { this.data = []; return this; },
        draw(reset) { this.draws.push(reset); return this; },
        row: { add(row) { table.data.push(row); return table; } },
    };

    function request(options) {
        const callbacks = { done: [], fail: [], always: [] };
        const result = {
            options, pending: true, aborted: false,
            done(callback) { callbacks.done.push(callback); return this; },
            fail(callback) { callbacks.fail.push(callback); return this; },
            always(callback) { callbacks.always.push(callback); return this; },
            resolve(data) {
                assert.ok(this.pending);
                this.pending = false;
                options.success?.(data);
                callbacks.done.forEach((callback) => callback(data));
                callbacks.always.forEach((callback) => callback());
            },
            reject(status = 'error') {
                assert.ok(this.pending);
                this.pending = false;
                callbacks.fail.forEach((callback) => callback({}, status));
                callbacks.always.forEach((callback) => callback());
            },
            abort() { this.aborted = true; this.reject('abort'); },
        };
        requests.push(result);
        return result;
    }

    const select = {};
    const document = {
        hidden: false,
        getElementById: (id) => id === 'select-loket' ? select : {},
        addEventListener: (name, callback) => documentHandlers.set(name, callback),
    };
    function $(selector) {
        return {
            ready(callback) { ready = callback; },
            on(name, delegatedSelector, callback) {
                handlers.set(`${selector}:${name}`, callback ?? delegatedSelector);
            },
            DataTable: () => table,
            hide() {}, show() {}, text() {}, attr: () => 'test-csrf',
            val: () => 1,
            find: () => ({ data: () => 'Loket 1' }),
        };
    }
    $.get = (url, callback) => request({ url, success: callback });
    $.ajax = request;
    $.ajaxSetup = () => {};
    $.each = (items, callback) => items.forEach((item, index) => callback(index, item));

    class Channel {
        callbacks = new Map();
        bind(name, callback) { this.callbacks.set(name, callback); }
        unbind() { this.callbacks.clear(); }
        emit(name, data) { this.callbacks.get(name)?.(data); }
    }
    class Pusher {
        channels = new Map();
        disconnected = false;
        constructor(key, options) {
            if (pusherThrows) throw new Error('Connection unavailable');
            this.key = key;
            this.options = options;
            connections.push(this);
        }
        subscribe(name) {
            const channel = new Channel();
            this.channels.set(name, channel);
            return channel;
        }
        disconnect() { this.disconnected = true; }
    }

    const context = {
        $, document,
        window: { addEventListener: (name, callback) => windowHandlers.set(name, callback) },
        bootstrap: { Modal: class { show() {} hide() {} } },
        Swal: { fire(...args) {
            alerts.push(args);
            return { then: (callback) => callback({ isConfirmed: true }) };
        } },
        console: { log() {}, warn() {}, error() {} },
        setInterval(callback, delay) { timers.set(++timerId, { callback, delay }); return timerId; },
        clearInterval: (id) => timers.delete(id),
    };
    if (pusherAvailable) context.Pusher = Pusher;
    vm.runInNewContext(source, context);
    ready();
    requests[0].resolve(active
        ? { status: 'success', loket: { id: 1, nama: 'Loket 1' } }
        : { status: 'empty' });

    const queueRequests = () => requests.filter((entry) => entry.options.url.endsWith('/dataPasien'));
    const pendingQueue = () => queueRequests().find((entry) => entry.pending);
    const emit = (event) => {
        const channel = connections.at(-1).channels.get(event.channel);
        assert.ok(channel, `Missing subscription to ${event.channel}`);
        channel.emit(event.event, event.payload);
    };
    return {
        requests, timers, handlers, documentHandlers, windowHandlers, connections, alerts,
        table, document, select, queueRequests, pendingQueue, emit,
        poll: () => [...timers.values()].forEach(({ callback }) => callback()),
    };
}

test('a kiosk broadcast immediately fetches and displays the new queue without reloading the page', () => {
    const app = setup();
    app.pendingQueue().resolve([]);
    assert.equal(app.connections[0].key, 'test-public-key');
    assert.equal(app.connections.length, 1);
    app.emit(input.created);
    assert.ok(app.pendingQueue(), 'Broadcast must immediately request current data');
    assert.equal(app.pendingQueue().options.cache, false);
    app.pendingQueue().resolve([ticket]);
    assert.equal(app.table.data.length, 1);
    assert.equal(app.table.data[0][0], ticket.no_antrian);
    assert.match(app.table.data[0][3], /data-id="1"/);
    assert.equal(app.table.draws.at(-1), false, 'Keep the current table page');
});

test('bursts during an in-flight fetch are serialized and do not duplicate or lose tickets', () => {
    const app = setup();
    app.emit(input.created);
    app.emit(input.created);
    assert.equal(app.queueRequests().length, 1);
    app.pendingQueue().resolve([]); // Snapshot from before the ticket was created.
    assert.equal(app.queueRequests().length, 2);
    app.pendingQueue().resolve([ticket]);
    app.emit(input.created);
    app.pendingQueue().resolve([ticket]);
    assert.equal(app.table.data.length, 1);
});

test('calls from another staff window refresh both status and button data', () => {
    const app = setup();
    app.pendingQueue().resolve([ticket]);
    app.emit(input.called);
    app.pendingQueue().resolve([{ ...ticket, status_panggil: 'Sudah', loket: 'Loket 1' }]);
    assert.match(app.table.data[0][1], /Sudah/);
    assert.equal(app.table.data[0][2], 'Loket 1');
    assert.match(app.table.data[0][3], /data-status="Sudah"/);
});

test('subscribing again recovers tickets missed while offline', () => {
    const app = setup();
    app.pendingQueue().resolve([]);
    app.connections[0].channels.get(input.created.channel).emit('pusher:subscription_succeeded');
    app.pendingQueue().resolve([ticket]);
    assert.equal(app.table.data.length, 1);
});

for (const options of [{ pusherAvailable: false }, { pusherThrows: true }, {}]) {
    test(`polling recovers a missing broadcast (${JSON.stringify(options)}) without repeated error dialogs`, () => {
        const app = setup(options);
        app.pendingQueue().resolve([]);
        assert.equal([...app.timers.values()][0].delay, 5000);
        app.poll();
        assert.equal(app.pendingQueue().options.timeout, 10000);
        app.pendingQueue().reject('timeout');
        assert.equal(app.alerts.length, 0);
        app.poll();
        app.pendingQueue().resolve([ticket]);
        assert.equal(app.table.data.length, 1);
    });
}

test('hidden tabs pause polling and synchronize immediately when visible or online', () => {
    const app = setup();
    app.pendingQueue().resolve([]);
    app.document.hidden = true;
    app.poll();
    assert.equal(app.queueRequests().length, 1);
    app.document.hidden = false;
    app.documentHandlers.get('visibilitychange')();
    app.pendingQueue().resolve([ticket]);
    app.windowHandlers.get('online')();
    assert.ok(app.pendingQueue());
});

test('closing and reopening a counter cancels stale work and starts one fresh listener', () => {
    const app = setup();
    const pending = app.pendingQueue();
    app.emit(input.created);
    app.handlers.get('#btn-tutup-loket:click')();
    app.requests.find((entry) => entry.options.url.endsWith('/unlockLoket'))
        .resolve({ status: 'success', message: 'Ditutup' });
    assert.ok(pending.aborted);
    assert.equal(app.pendingQueue(), undefined);
    assert.equal(app.timers.size, 0);
    assert.ok(app.connections[0].disconnected);
    app.emit(input.created);
    app.windowHandlers.get('online')();
    assert.equal(app.table.data.length, 0);
    assert.equal(app.pendingQueue(), undefined);

    app.handlers.get('#select-loket:change').call(app.select);
    app.requests.find((entry) => entry.options.url.endsWith('/lockLoket'))
        .resolve({ status: 'success', message: 'Dibuka' });
    app.pendingQueue().resolve([]);
    assert.equal(app.timers.size, 1);
    assert.equal(app.connections.length, 2);
    app.emit(input.created);
    app.pendingQueue().resolve([ticket]);
    assert.equal(app.table.data.length, 1);
});

test('the queue stays inactive until a counter is selected', () => {
    const app = setup({ active: false });
    assert.equal(app.connections.length, 0);
    assert.equal(app.timers.size, 0);
    assert.equal(app.queueRequests().length, 0);
    app.windowHandlers.get('online')();
    assert.equal(app.queueRequests().length, 0);
});
