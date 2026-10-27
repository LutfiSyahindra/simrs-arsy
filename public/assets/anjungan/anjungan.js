(() => {
    'use strict';
    const $ = (selector) => document.querySelector(selector);
    const dialog = $('#service-dialog');
    const content = $('#dialog-content');
    const guide = $('#guide-dialog');
    const escape = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
    const icon = (name) => `<svg aria-hidden="true"><use href="#icon-${name}"/></svg>`;
    const dateFormat = (value) => new Intl.DateTimeFormat('id-ID', {dateStyle:'long',timeZone:'Asia/Jakarta'}).format(new Date(value.includes('T') ? value : `${value}T12:00:00+07:00`));
    const services = {
        admisi: {title:'Ambil Antrean Admisi',icon:'ticket',description:'Langkah pertama untuk kunjungan Anda. Ambil nomor, lalu tunggu panggilan petugas.',steps:['Persiapan','Ambil nomor','Selesai']},
        epasien: {title:'Check-in E-Pasien',icon:'phone',description:'Sudah mendaftar melalui E-Pasien? Konfirmasikan kedatangan Anda dengan mudah.',steps:['Kode booking','Periksa data','Selesai']},
        mjkn: {title:'Check-in Mobile JKN',icon:'shield',description:'Lanjutkan pendaftaran dari aplikasi Mobile JKN dengan konfirmasi kehadiran di sini.',steps:['Kode booking','Periksa data','Selesai']},
        sep: {title:'Penerbitan SEP',icon:'document',description:'Proses Surat Eligibilitas Peserta untuk melengkapi administrasi kunjungan Anda.',steps:['Data peserta','Periksa data','Selesai']},
    };
    let service = null;
    let busy = false;
    let lastActivity = Date.now();
    let requestId = null;
    let receipt = null;
    let lastFocus = null;
    let sessionVersion = 0;
    let toastTimer;

    function clock() {
        const now = new Date();
        $('#clock-time').textContent = new Intl.DateTimeFormat('id-ID', {hour:'2-digit',minute:'2-digit',hourCycle:'h23',timeZone:'Asia/Jakarta'}).format(now).replace('.', ':') + ' WIB';
        $('#clock-date').textContent = new Intl.DateTimeFormat('id-ID', {weekday:'long',day:'numeric',month:'long',year:'numeric',timeZone:'Asia/Jakarta'}).format(now);
    }
    clock();
    setInterval(clock, 1000);

    function toast(message) {
        clearTimeout(toastTimer);
        $('#toast').textContent = message;
        $('#toast').hidden = false;
        toastTimer = setTimeout(() => { $('#toast').hidden = true; }, 5000);
    }
    function setStep(step) {
        $('#dialog-steps').innerHTML = services[service].steps.map((text, index) => `<li class="${index === step ? 'active' : index < step ? 'completed' : ''}" ${index === step ? 'aria-current="step"' : ''}>${text}</li>`).join('');
    }
    function clearSession() {
        sessionVersion++;
        content.replaceChildren();
        service = null;
        receipt = null;
        requestId = null;
        $('#session-notice').hidden = true;
        $('.print-receipt')?.remove();
        lastFocus?.focus();
    }
    function closeService() {
        if (busy) { toast('Permintaan sedang diproses. Mohon tunggu sebentar.'); return; }
        dialog.close();
    }
    dialog.addEventListener('close', clearSession);
    dialog.addEventListener('cancel', (event) => { if (busy) event.preventDefault(); });
    $('#close-dialog').addEventListener('click', closeService);
    $('#extend-session').addEventListener('click', () => { lastActivity = Date.now(); });
    for (const type of ['pointerdown','keydown','input']) dialog.addEventListener(type, () => { lastActivity = Date.now(); $('#session-notice').hidden = true; });
    setInterval(() => {
        if (!dialog.open || busy) return;
        const remaining = 120 - Math.floor((Date.now() - lastActivity) / 1000);
        if (remaining <= 0) { dialog.close(); toast('Sesi selesai. Silakan pilih layanan untuk memulai kembali.'); }
        else if (remaining <= 30) { $('#session-notice').hidden = false; $('#idle-countdown').textContent = remaining; }
    }, 1000);

    function createRequestId() {
        if (globalThis.crypto?.randomUUID) return crypto.randomUUID();
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 15) | 64; bytes[8] = (bytes[8] & 63) | 128;
        return [...bytes].map((byte, index) => ([4,6,8,10].includes(index) ? '-' : '') + byte.toString(16).padStart(2, '0')).join('');
    }
    for (const card of document.querySelectorAll('[data-service]')) card.addEventListener('click', () => {
        service = card.dataset.service;
        lastFocus = card;
        sessionVersion++;
        lastActivity = Date.now();
        requestId = createRequestId();
        $('#dialog-title').textContent = services[service].title;
        $('#dialog-description').textContent = services[service].description;
        $('#dialog-icon').setAttribute('href', `#icon-${services[service].icon}`);
        setStep(0);
        if (service === 'admisi') renderAdmisi(); else renderLookup();
        dialog.showModal();
        // Keep the kiosk's on-screen keyboard from appearing before a patient selects an input.
        $('#close-dialog').focus();
    });

    async function post(url, data, button) {
        const original = button.innerHTML;
        const version = sessionVersion;
        busy = true;
        content.setAttribute('aria-busy', 'true');
        const controls = [...content.querySelectorAll('button,input')];
        const states = controls.map((el) => el.disabled);
        controls.forEach((el) => { el.disabled = true; });
        button.innerHTML = '<span class="loading-spinner" aria-hidden="true"></span> Sedang memproses…';
        const errorBox = $('#form-error');
        if (errorBox) errorBox.textContent = '';
        try {
            const response = await fetch(url, {
                method:'POST', credentials:'same-origin', cache:'no-store', signal:AbortSignal.timeout(25000),
                headers:{'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':$('meta[name="csrf-token"]').content},
                body:JSON.stringify(data),
            });
            const result = await response.json().catch(() => ({}));
            if (!response.ok) {
                let message = result.message || 'Layanan sedang tidak tersedia. Silakan coba lagi.';
                if (result.errors) message = Object.values(result.errors).flat()[0];
                if (response.status === 419) message = 'Sesi telah berakhir. Muat ulang halaman untuk melanjutkan.';
                if (response.status === 429) message = 'Mohon tunggu sebentar sebelum mencoba kembali.';
                throw new Error(message);
            }
            if (!result.data || typeof result.data !== 'object') throw new Error('Data layanan belum dapat dibaca. Hubungi petugas admisi.');
            if (version !== sessionVersion) return null;
            return result.data;
        } catch (error) {
            if (errorBox && version === sessionVersion) {
                errorBox.textContent = ['TimeoutError','AbortError','TypeError'].includes(error.name) ? 'Koneksi terputus. Coba kembali dengan tombol yang sama atau hubungi petugas admisi.' : error.message;
                errorBox.focus();
            }
            return null;
        } finally {
            busy = false;
            content.removeAttribute('aria-busy');
            lastActivity = Date.now();
            if (version === sessionVersion) {
                controls.forEach((el, index) => { el.disabled = states[index]; });
                button.innerHTML = original;
            }
        }
    }
    const errorMarkup = '<div class="error-box" id="form-error" role="alert" tabindex="-1"></div>';
    function renderAdmisi() {
        content.innerHTML = `<div class="intro-illustration">${icon('ticket')}</div><h3>Mari mulai kunjungan Anda.</h3><p class="form-description">Ambil nomor antrean untuk mendapatkan bantuan pendaftaran di loket admisi.</p><ul class="document-list"><li>${icon('check')} Siapkan kartu identitas Anda</li><li>${icon('check')} Bawa kartu berobat jika sudah pernah berkunjung</li><li>${icon('check')} Tunggu panggilan sesuai nomor antrean</li></ul><div class="info-box">${icon('info')}<span>Satu nomor antrean untuk satu pasien. Simpan nomor Anda sampai proses pendaftaran selesai.</span></div>${errorMarkup}<div class="form-actions"><button class="primary-button" id="take-ticket">Ambil nomor antrean ${icon('arrow')}</button><button class="secondary-button" id="cancel-service">Kembali ke beranda</button></div>`;
        $('#cancel-service').addEventListener('click', closeService);
        $('#take-ticket').addEventListener('click', async (event) => {
            setStep(1);
            const result = await post(document.body.dataset.admisiUrl, {request_id:requestId}, event.currentTarget);
            if (result) showSuccess(result); else setStep(0);
        });
    }
    function renderLookup() {
        setStep(0);
        const sep = service === 'sep';
        content.innerHTML = `<h3>${sep ? 'Siapkan data peserta Anda.' : 'Masukkan kode booking Anda.'}</h3><p class="form-description">${sep ? 'Gunakan nomor kartu BPJS dan nomor rujukan atau surat kontrol untuk memeriksa kunjungan.' : `Temukan kode booking pada bukti pendaftaran di aplikasi ${service === 'mjkn' ? 'Mobile JKN' : 'E-Pasien'}.`}</p><form id="lookup-form" autocomplete="off">${sep ? '<label class="form-label" for="card-number">Nomor kartu BPJS Kesehatan</label><input class="form-input" id="card-number" name="card_number" type="text" inputmode="numeric" pattern="[0-9]{13}" minlength="13" maxlength="13" placeholder="13 digit nomor kartu BPJS" required aria-describedby="card-hint"><span class="field-hint" id="card-hint">Masukkan 13 angka tanpa spasi.</span><label class="form-label" for="reference-number">Nomor rujukan / surat kontrol</label><input class="form-input" id="reference-number" name="reference_number" type="text" minlength="4" maxlength="40" pattern="(?:[A-Za-z0-9]|/|-)+" placeholder="Masukkan nomor rujukan atau kontrol" required autocapitalize="characters" spellcheck="false">' : '<label class="form-label" for="booking-code">Kode booking pendaftaran</label><input class="form-input" id="booking-code" name="booking_code" type="text" minlength="4" maxlength="64" pattern="(?:[A-Za-z0-9]|/|-)+" placeholder="Contoh: kode pada bukti pendaftaran" required autocapitalize="characters" spellcheck="false" aria-describedby="booking-hint"><span class="field-hint" id="booking-hint">Ketik kode booking, atau gunakan pemindai yang terhubung ke anjungan.</span>'}<button type="button" class="keypad-toggle" id="keypad-toggle" aria-expanded="false" aria-controls="keypad">Tampilkan keypad angka</button><div class="keypad" id="keypad" hidden>${['1','2','3','4','5','6','7','8','9','clear','0','back'].map((key) => `<button type="button" data-key="${key}" aria-label="${key === 'back' ? 'Hapus satu karakter' : key === 'clear' ? 'Hapus semua' : key}">${key === 'back' ? '⌫' : key === 'clear' ? 'Hapus' : key}</button>`).join('')}</div>${errorMarkup}<div class="form-actions"><button class="primary-button" type="submit">Periksa ${sep ? 'data peserta' : 'kode booking'} ${icon('search')}</button><button class="secondary-button" id="cancel-service" type="button">${icon('back')} Kembali ke beranda</button></div></form>`;
        let activeInput = sep ? $('#card-number') : $('#booking-code');
        content.querySelectorAll('.form-input').forEach((input) => {
            input.addEventListener('focus', () => { activeInput = input; });
            input.addEventListener('input', () => { input.value = input.name === 'card_number' ? input.value.replace(/\D/g, '') : input.value.toUpperCase().replace(/\s/g, ''); });
        });
        $('#keypad-toggle').addEventListener('click', (event) => {
            const keypad = $('#keypad'); keypad.hidden = !keypad.hidden;
            event.currentTarget.setAttribute('aria-expanded', String(!keypad.hidden));
            event.currentTarget.textContent = keypad.hidden ? 'Tampilkan keypad angka' : 'Sembunyikan keypad angka';
        });
        $('#keypad').addEventListener('click', (event) => {
            const key = event.target.closest('[data-key]')?.dataset.key;
            if (!key) return;
            activeInput.value = key === 'clear' ? '' : key === 'back' ? activeInput.value.slice(0, -1) : (activeInput.value + key).slice(0, activeInput.maxLength);
            activeInput.dispatchEvent(new Event('input', {bubbles:true}));
        });
        $('#cancel-service').addEventListener('click', closeService);
        $('#lookup-form').addEventListener('submit', async (event) => {
            event.preventDefault();
            if (busy) return;
            const data = Object.fromEntries(new FormData(event.currentTarget));
            const result = await post(`${document.body.dataset.serviceUrl}/${service}/cari`, data, event.currentTarget.querySelector('[type="submit"]'));
            if (result) renderReview(result);
        });
    }
    function renderReview(patient) {
        setStep(1);
        const rows = [['Nama peserta',patient.name],['Poliklinik',patient.clinic],['Dokter',patient.doctor || 'Sesuai jadwal kunjungan'],['Tanggal kunjungan',dateFormat(patient.date)]];
        content.innerHTML = `<h3>Pastikan data Anda sesuai.</h3><p class="form-description">Periksa kembali data kunjungan sebelum melanjutkan ${service === 'sep' ? 'penerbitan SEP' : 'check-in'}.</p><dl class="review-data">${rows.map(([label,value]) => `<div><dt>${escape(label)}</dt><dd>${escape(value)}</dd></div>`).join('')}</dl><form id="confirm-form"><label class="confirmation-check"><input type="checkbox" required name="confirmed"><span>Saya menyatakan data kunjungan di atas sesuai dan ingin melanjutkan proses.</span></label>${errorMarkup}<div class="form-actions"><button class="primary-button" type="submit">${service === 'sep' ? 'Terbitkan SEP' : 'Konfirmasi check-in'} ${icon('arrow')}</button><button class="secondary-button" type="button" id="edit-data">${icon('back')} Periksa data kembali</button></div></form>`;
        $('#edit-data').addEventListener('click', renderLookup);
        $('#confirm-form').addEventListener('submit', async (event) => {
            event.preventDefault();
            if (busy) return;
            const result = await post(`${document.body.dataset.serviceUrl}/${service}/konfirmasi`, {confirmed:true}, event.currentTarget.querySelector('[type="submit"]'));
            if (result) showSuccess(result);
        });
    }
    function showSuccess(result) {
        setStep(2);
        receipt = {...result, service, title:services[service].title};
        const admisi = service === 'admisi';
        const heading = admisi ? 'Nomor antrean Anda siap.' : service === 'sep' ? 'SEP berhasil diterbitkan.' : 'Check-in berhasil.';
        content.innerHTML = `<div class="success-icon">${icon('check')}</div><h3>${heading}</h3><p class="form-description">${admisi ? 'Terima kasih. Silakan simpan nomor antrean Anda.' : 'Terima kasih telah mengonfirmasi kunjungan Anda.'}</p><div class="ticket"><span class="ticket-label">${admisi ? 'NOMOR ANTREAN ADMISI' : service === 'sep' ? 'NOMOR SEP' : 'NOMOR KUNJUNGAN'}</span><strong class="${admisi ? 'ticket-number' : 'result-number'}">${escape(result.number)}</strong><span class="ticket-date">${escape(result.date ? dateFormat(result.date) : new Intl.DateTimeFormat('id-ID', {dateStyle:'long',timeZone:'Asia/Jakarta'}).format(new Date()))}</span><p class="ticket-note">${escape(result.instruction)}</p></div><div class="form-actions"><button class="primary-button" id="print-ticket">${icon('print')} Cetak ${admisi ? 'nomor antrean' : 'bukti layanan'}</button><button class="secondary-button" id="finish-service">Selesai, kembali ke beranda ${icon('arrow')}</button></div><span class="field-hint">Gunakan tombol cetak jika printer tersedia di anjungan.</span>`;
        $('#print-ticket').addEventListener('click', printReceipt);
        $('#finish-service').addEventListener('click', closeService);
    }
    function printReceipt() {
        if (!receipt) return;
        $('.print-receipt')?.remove();
        const print = document.createElement('section');
        print.className = 'print-receipt';
        print.innerHTML = `<h1>RS ARSY</h1><p>Melayani dengan sepenuh hati</p><hr><h2>${escape(receipt.title)}</h2><div class="print-number">${escape(receipt.number)}</div><p>${escape(receipt.date ? dateFormat(receipt.date) : new Intl.DateTimeFormat('id-ID', {dateStyle:'long',timeZone:'Asia/Jakarta'}).format(new Date()))}</p><hr><p>${escape(receipt.instruction)}</p><p>Terima kasih atas kepercayaan Anda.<br>Semoga lekas sehat.</p>`;
        document.body.append(print);
        window.print();
    }
    $('#guide-button').addEventListener('click', () => guide.showModal());
    $('#close-guide').addEventListener('click', () => guide.close());
    $('#start-button').addEventListener('click', () => { guide.close(); $('[data-service="admisi"]').focus(); });
    $('#fullscreen-button').addEventListener('click', async () => {
        try { if (document.fullscreenElement) await document.exitFullscreen(); else await document.documentElement.requestFullscreen(); }
        catch { toast('Mode layar penuh belum didukung oleh perangkat ini.'); }
    });
    document.addEventListener('fullscreenchange', () => $('#fullscreen-button').setAttribute('aria-label', document.fullscreenElement ? 'Keluar dari layar penuh' : 'Aktifkan layar penuh'));
})();
