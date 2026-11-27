const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { test } = require('node:test');
const vm = require('node:vm');

const input = JSON.parse(readFileSync(0, 'utf8'));
const source = [...input.html.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script>/g)]
    .map(match => match[1]).join('\n');
const flush = () => new Promise(resolve => setImmediate(resolve));

class Element {
    children = [];
    className = '';
    value = '';
    nodes = new Map();
    constructor(tagName = 'div') { this.tagName = tagName; }
    set textContent(value) { this.value = String(value); this.children = []; }
    get textContent() { return this.value + this.children.map(child => child.textContent).join(''); }
    set innerHTML(value) { throw new Error('Queue values must be rendered as text.'); }
    appendChild(child) { this.children.push(child); return child; }
    replaceChildren() { this.children = []; this.value = ''; }
    querySelector(selector) { return this.nodes.get(selector); }
    closest() { return this.panel; }
    classList = {
        add: name => { this.className += ' ' + name; },
        remove: name => { this.className = this.className.split(' ').filter(item => item !== name).join(' '); },
        contains: name => this.className.split(' ').includes(name),
    };
}

function setup() {
    const tables = ['#fixed-header-datatable', '#fixed-header-datatable-2'].map(() => {
        const table = new Element('table');
        table.nodes.set('tbody', new Element('tbody'));
        table.panel = new Element('section');
        for (const selector of ['.panel-count', '.page-info', '.refresh-info']) {
            table.panel.nodes.set(selector, new Element());
        }
        return table;
    });
    const elements = new Map([
        ['#fixed-header-datatable', tables[0]], ['#fixed-header-datatable-2', tables[1]],
    ]);
    const requests = [];
    const timers = [];
    const handlers = new Map();
    let ready;
    const document = {
        querySelector: selector => elements.get(selector),
        createElement: tag => new Element(tag),
        getElementById: id => elements.get('#' + id),
        addEventListener: (name, callback) => handlers.set(name, callback),
    };
    for (const selector of ['#display-clock', '#display-date', '#audio-status', '.queue-box .number', '.queue-box .name']) {
        elements.set(selector, new Element());
    }
    function $(selector) {
        return {
            ready(callback) { ready = callback; },
            text(value) { elements.get(selector).textContent = value; },
            on(name, callback) { handlers.set(`${selector}:${name}`, callback); },
        };
    }
    $.ajax = options => {
        let resolve, reject;
        const promise = new Promise((accept, fail) => { resolve = accept; reject = fail; });
        requests.push({ options, resolve, reject, pending: true });
        return promise;
    };
    const context = {
        $, document, window: { innerHeight: 1100 },
        console: { error() {} },
        setInterval(callback, delay) { timers.push({ callback, delay }); },
    };
    vm.runInNewContext(source, context);
    ready();

    const pending = kind => requests.find(request => request.pending && request.options.url.endsWith('/' + kind));
    async function resolve(kind, data) {
        const request = pending(kind);
        assert.ok(request, `Expected a pending ${kind} request`);
        request.pending = false;
        request.resolve(data);
        await flush();
    }
    async function reject(kind) {
        const request = pending(kind);
        assert.ok(request);
        request.pending = false;
        request.reject(new Error('Connection lost'));
        await flush();
    }
    async function tick(delay) {
        timers.filter(timer => timer.delay === delay).forEach(timer => timer.callback());
        await flush();
    }
    const rows = table => table.querySelector('tbody').children.map(row => row.children.map(cell => cell.textContent));
    const panelText = (table, selector) => table.panel.querySelector(selector).textContent;
    return { tables, rows, panelText, resolve, reject, tick, requests, pending, elements, handlers, context };
}

test('renders the actual process times, missing stages, and independent categories safely', async () => {
    const ui = setup();
    const nonracikan = structuredClone(input.nonracikan);
    nonracikan[0].nm_pasien = '<img src=x onerror=alert(1)>';
    await ui.resolve('nonracikan', nonracikan);
    await ui.resolve('racikan', input.racikan);
    assert.deepEqual(ui.rows(ui.tables[0])[0], [
        '001', '<img src=x onerror=alert(1)>', '09:00:00', 'Belum tercatat',
        'Belum tercatat', 'Belum tercatat', 'Menunggu validasi',
    ]);
    assert.deepEqual(ui.rows(ui.tables[1])[0], [
        '008', 'Pasien Contoh', '09:00:00', '09:02:00', '09:32:00', 'Belum tercatat', 'Sedang disiapkan',
    ]);
    assert.equal(ui.panelText(ui.tables[0], '.panel-count'), '4 dalam antrean / 3 diserahkan');
    assert.equal(ui.panelText(ui.tables[1], '.panel-count'), '1 dalam antrean / 0 diserahkan');
    assert.match(ui.elements.get('#display-clock').textContent, /WIB$/);
    assert.equal(ui.requests.length, 2, 'Audio polling waits for interaction.');
});

test('refresh does not restart pagination and all prescriptions get a turn', async () => {
    const ui = setup();
    await ui.resolve('nonracikan', input.nonracikan);
    await ui.resolve('racikan', input.racikan);
    assert.deepEqual(ui.rows(ui.tables[0]).map(row => row[0]), ['001', '002', '003', '004', '005']);
    assert.match(ui.panelText(ui.tables[0], '.page-info'), /Halaman 1 \/ 2/);
    await ui.tick(8000);
    assert.deepEqual(ui.rows(ui.tables[0]).map(row => row[0]), ['006', '007']);
    await ui.tick(10000);
    await ui.resolve('nonracikan', input.nonracikan);
    await ui.resolve('racikan', input.racikan);
    assert.equal(ui.rows(ui.tables[0])[0][0], '006');
    assert.equal(ui.rows(ui.tables[0])[1][5], '09:15:00');
    assert.equal(ui.rows(ui.tables[0])[1][6], 'Sudah diserahkan');
    assert.match(ui.panelText(ui.tables[0], '.page-info'), /Halaman 2 \/ 2/);
    await ui.tick(8000);
    assert.equal(ui.rows(ui.tables[0])[0][0], '001');
});

test('failed refresh retains the last data, indicates staleness, and recovers automatically', async () => {
    const ui = setup();
    await ui.resolve('nonracikan', input.nonracikan);
    await ui.resolve('racikan', input.racikan);
    const previous = ui.rows(ui.tables[0]);
    await ui.tick(10000);
    await ui.tick(10000);
    assert.equal(ui.requests.filter(request => request.options.url.endsWith('/nonracikan')).length, 2,
        'A slow request must not overlap with another refresh.');
    await ui.reject('nonracikan');
    await ui.resolve('racikan', input.racikan);
    assert.deepEqual(ui.rows(ui.tables[0]), previous);
    assert.match(ui.panelText(ui.tables[0], '.refresh-info'), /Data belum diperbarui/);
    assert.ok(ui.tables[0].panel.querySelector('.refresh-info').classList.contains('refresh-error'));
    await ui.tick(10000);
    await ui.resolve('nonracikan', []);
    assert.equal(ui.rows(ui.tables[0])[0][0], 'Belum ada antrean resep hari ini.');
    assert.equal(ui.tables[0].panel.querySelector('.refresh-info').classList.contains('refresh-error'), false);
    assert.equal(ui.panelText(ui.tables[0], '.panel-count'), '0 dalam antrean / 0 diserahkan');
});

test('initial failure differs from an empty queue and a shorter refresh resets an invalid page', async () => {
    const ui = setup();
    await ui.reject('nonracikan');
    await ui.resolve('racikan', []);
    assert.equal(ui.rows(ui.tables[0])[0][0], 'Data antrean belum tersedia.');
    assert.equal(ui.rows(ui.tables[1])[0][0], 'Belum ada antrean resep hari ini.');
    await ui.tick(10000);
    await ui.resolve('nonracikan', input.nonracikan);
    await ui.resolve('racikan', []);
    await ui.tick(8000);
    await ui.tick(10000);
    await ui.resolve('nonracikan', input.nonracikan.slice(0, 1));
    assert.equal(ui.rows(ui.tables[0])[0][0], '001');
    assert.match(ui.panelText(ui.tables[0], '.page-info'), /Halaman 1 \/ 1/);
});

test('audio activation works without a popup dependency and displays the called prescription', async () => {
    const ui = setup();
    ui.handlers.get('click')();
    assert.equal(ui.elements.get('#audio-status').textContent, 'Suara panggilan aktif');
    await ui.tick(2000);
    await ui.resolve('panggil-apotek', [{ nm_pasien: 'PASIEN CONTOH', no_resep: '008', panggil: 'Dipanggil' }]);
    assert.equal(ui.elements.get('.queue-box .name').textContent, '008');
    assert.equal(ui.elements.get('.queue-box .number').textContent, 'Pasien Contoh');
    assert.match(ui.elements.get('#audio-status').textContent, /Suara belum tersedia/);
    assert.equal(ui.requests.some(request => request.options.method === 'PUT'), false,
        'An unavailable voice must not acknowledge an unspoken call.');
});

test('calls the patient after the bell and acknowledges only after speech completes', async () => {
    const ui = setup();
    const bells = [];
    const spoken = [];
    ui.context.Audio = class {
        constructor() { bells.push(this); }
        play() { return Promise.resolve(); }
    };
    ui.context.responsiveVoice = {
        speak(text, voice, options) { spoken.push({ text, voice, options }); },
    };
    ui.handlers.get('click')();
    await ui.tick(2000);
    await ui.resolve('panggil-apotek', [{ nm_pasien: 'CONTOH, NY', no_resep: '008', panggil: 'Dipanggil' }]);
    assert.equal(bells.length, 1);
    assert.equal(spoken.length, 0);
    await ui.tick(2000);
    assert.equal(ui.pending('panggil-apotek'), undefined, 'Do not overlap calls while audio is playing.');
    bells[0].onended();
    assert.equal(spoken.length, 1);
    assert.match(spoken[0].text, /Nyonya Contoh/);
    assert.equal(spoken[0].voice, 'Indonesian Female');
    assert.equal(ui.pending('update-apotek'), undefined);
    const completion = spoken[0].options.onend();
    assert.equal(ui.pending('update-apotek').options.method, 'PUT');
    assert.equal(ui.pending('update-apotek').options.data.panggil, 'Dipanggil');
    await ui.resolve('update-apotek', {});
    await completion;
    await ui.tick(2000);
    assert.ok(ui.pending('panggil-apotek'), 'Resume polling after acknowledgment.');
});
