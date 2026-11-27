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
        epasien: {title:'Check-in E-Pasien',icon:'phone',description:'Pindai QR di layar melalui aplikasi E-Pasien. Bukti register siap setelah check-in berhasil.',steps:['Pindai QR','Check-in di aplikasi','Bukti register']},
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
    let qrState = null;
    let qrId = null;
    let epasienManual = false;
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
        const steps = service === 'epasien' && epasienManual ? ['Kode booking','Periksa data','Bukti register'] : services[service].steps;
        $('#dialog-steps').innerHTML = steps.map((text, index) => `<li class="${index === step ? 'active' : index < step ? 'completed' : ''}" ${index === step ? 'aria-current="step"' : ''}>${text}</li>`).join('');
    }
    function clearSession() {
        stopQrSession(true);
        sessionVersion++;
        content.replaceChildren();
        service = null;
        epasienManual = false;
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
        if (service === 'admisi') renderAdmisi(); else if (service === 'epasien') renderEpasienQr(); else renderLookup();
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
    function stopQrSession(cancel = false) {
        if (qrState) {
            clearTimeout(qrState.timer);
            clearInterval(qrState.countdown);
            qrState.controller?.abort();
            qrState = null;
        }
        if (cancel && qrId) {
            // A targeted cancellation cannot affect a newly opened QR session.
            fetch(`${document.body.dataset.epasienQrUrl}/${qrId}`, {
                method:'DELETE', credentials:'same-origin', cache:'no-store', keepalive:true,
                headers:{'Accept':'application/json','X-CSRF-TOKEN':$('meta[name="csrf-token"]').content},
            }).catch(() => {});
            qrId = null;
        }
    }
    function drawQr(payload) {
        const qr = qrcodegen.QrCode.encodeText(payload, qrcodegen.QrCode.Ecc.MEDIUM);
        const border = 4;
        const size = qr.size + border * 2;
        const path = [];
        for (let y = 0; y < qr.size; y++) {
            for (let x = 0; x < qr.size; x++) {
                if (qr.getModule(x, y)) path.push(`M${x + border},${y + border}h1v1h-1z`);
            }
        }
        $('#qr-code').innerHTML = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${size} ${size}" role="img" aria-label="QR check-in E-Pasien" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#fff"/><path d="${path.join('')}" fill="#000"/></svg>`;
    }
    function renderEpasienQr() {
        stopQrSession(true);
        epasienManual = false;
        requestId = createRequestId();
        setStep(0);
        content.innerHTML = `<h3>Pindai QR dengan E-Pasien.</h3><p class="form-description">Buka kunjungan Anda di aplikasi E-Pasien, lalu pilih scan QR untuk check-in.</p><div class="qr-card"><div class="qr-code" id="qr-code"><span class="qr-placeholder">Menyiapkan QR code…</span></div><p class="qr-status" id="qr-status" role="status">Menyiapkan sesi check-in Anda.</p><p class="qr-expiry" id="qr-expiry" hidden>Berlaku selama <strong id="qr-countdown">02:00</strong></p></div><ol class="qr-instructions"><li>Buka E-Pasien dan pilih kunjungan hari ini.</li><li>Pindai QR di atas, lalu konfirmasi check-in di aplikasi.</li><li>Tunggu bukti register muncul di anjungan, lalu cetak.</li></ol>${errorMarkup}<div class="form-actions"><button class="primary-button" id="qr-create">Buat QR check-in ${icon('phone')}</button><button class="secondary-button" id="cancel-service">${icon('back')} Kembali ke beranda</button></div><button class="keypad-toggle" id="manual-booking">Gunakan kode booking</button>`;
        $('#cancel-service').addEventListener('click', closeService);
        $('#manual-booking').addEventListener('click', renderLookup);
        $('#qr-create').addEventListener('click', startEpasienQr);
        startEpasienQr();
    }
    async function startEpasienQr() {
        if (busy) return;
        const version = sessionVersion;
        const button = $('#qr-create');
        const result = await post(document.body.dataset.epasienQrUrl, {request_id:requestId}, button);
        if (version !== sessionVersion) return;
        if (!result) {
            $('#qr-code').textContent = 'QR belum tersedia';
            $('#qr-status').textContent = 'Silakan coba lagi atau hubungi petugas admisi.';
            button.textContent = 'Coba lagi';
            return;
        }
        qrId = result.session_id;
        if (result.status === 'completed') { showSuccess(result.registration); return; }
        if (!['pending','processing'].includes(result.status)) { finishQr('QR telah berakhir. Silakan buat QR baru.'); return; }
        try { if (result.status === 'pending') drawQr(result.qr_payload); }
        catch {
            stopQrSession(true);
            $('#qr-code').textContent = 'QR belum dapat ditampilkan';
            $('#qr-status').textContent = 'Muat ulang halaman atau gunakan kode booking.';
            requestId = createRequestId();
            return;
        }
        button.hidden = true;
        $('#qr-expiry').hidden = false;
        $('#qr-status').textContent = 'Menunggu check-in dari aplikasi E-Pasien…';
        qrState = {id:qrId, version:sessionVersion, deadline:Date.now() + result.expires_in * 1000};
        if (result.status === 'processing') showQrProcessing(qrState);
        updateQrCountdown();
        qrState.countdown = setInterval(updateQrCountdown, 1000);
        qrState.timer = setTimeout(() => pollQr(qrState), 2000);
    }
    function updateQrCountdown() {
        if (!qrState) return;
        const seconds = Math.max(0, Math.ceil((qrState.deadline - Date.now()) / 1000));
        $('#qr-countdown').textContent = `${String(Math.floor(seconds / 60)).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`;
        if (seconds === 0) {
            $('#qr-code').textContent = qrState.processing ? 'Batas waktu konfirmasi habis' : 'Masa berlaku QR habis';
            $('#qr-expiry').hidden = true;
            $('#qr-status').textContent = 'Memeriksa hasil check-in terakhir…';
        }
    }
    function showQrProcessing(state) {
        if (!state.processing) {
            state.processing = true;
            lastActivity = Date.now();
            setStep(1);
            $('#qr-code').textContent = 'Check-in sedang diproses';
            $('#qr-expiry').firstChild.textContent = 'Batas waktu konfirmasi ';
        }
        $('#qr-status').textContent = 'Konfirmasi diterima. Menunggu nomor register dari E-Pasien…';
    }
    async function pollQr(state) {
        if (!state || state !== qrState || state.version !== sessionVersion) return;
        let delay = 2000;
        if (!document.hidden) {
            state.controller = new AbortController();
            const timeout = setTimeout(() => state.controller.abort(), 10000);
            try {
                const response = await fetch(`${document.body.dataset.epasienQrUrl}/${state.id}`, {
                    credentials:'same-origin', cache:'no-store', signal:state.controller.signal,
                    headers:{'Accept':'application/json'},
                });
                const result = await response.json().catch(() => ({}));
                if (state !== qrState || state.version !== sessionVersion) return;
                if ([404,410,419,401,403].includes(response.status)) {
                    finishQr('Sesi QR telah berakhir. Silakan buat QR baru atau muat ulang halaman.'); return;
                }
                if (!response.ok || !result.data) {
                    if (response.status === 429) delay = 10000;
                    throw new Error('Status belum tersedia');
                }
                const data = result.data;
                if (data.status === 'completed') { showSuccess(data.registration); return; }
                if (['expired','cancelled'].includes(data.status)) {
                    finishQr('QR sudah kedaluwarsa atau sesi ditutup. Silakan buat QR baru.'); return;
                }
                state.deadline = Date.now() + data.expires_in * 1000;
                if (data.status === 'processing') showQrProcessing(state);
                else $('#qr-status').textContent = 'Menunggu check-in dari aplikasi E-Pasien…';
                updateQrCountdown();
            } catch {
                if (state === qrState) $('#qr-status').textContent = 'Koneksi terputus. Memeriksa kembali hasil check-in…';
            } finally {
                clearTimeout(timeout);
            }
        }
        if (state === qrState) state.timer = setTimeout(() => pollQr(state), delay);
    }
    function finishQr(message) {
        stopQrSession(false);
        $('#qr-code').textContent = 'QR tidak aktif';
        $('#qr-status').textContent = message;
        $('#qr-expiry').hidden = true;
        $('#qr-create').hidden = false;
        $('#qr-create').textContent = 'Buat QR baru';
        $('#qr-create').onclick = renderEpasienQr;
        $('#qr-create').removeEventListener('click', startEpasienQr);
    }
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
        stopQrSession(true);
        epasienManual = service === 'epasien';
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
        if (service === 'epasien') {
            const back = document.createElement('button');
            back.type = 'button'; back.className = 'keypad-toggle';
            back.textContent = 'Kembali ke QR check-in';
            back.addEventListener('click', renderEpasienQr);
            content.prepend(back);
        }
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
            if (result) showSuccess({...result, patient, date:patient.date});
        });
    }
    function showSuccess(result) {
        stopQrSession(false);
        lastActivity = Date.now();
        setStep(2);
        const epasien = service === 'epasien';
        receipt = {...result, service, title:epasien ? 'Bukti Register E-Pasien' : services[service].title};
        const admisi = service === 'admisi';
        const heading = admisi ? 'Nomor antrean Anda siap.' : epasien ? 'Bukti register Anda siap.' : service === 'sep' ? 'SEP berhasil diterbitkan.' : 'Check-in berhasil.';
        content.innerHTML = `<div class="success-icon">${icon('check')}</div><h3>${heading}</h3><p class="form-description">${admisi ? 'Terima kasih. Silakan simpan nomor antrean Anda.' : 'Terima kasih telah mengonfirmasi kunjungan Anda.'}</p><div class="ticket"><span class="ticket-label">${admisi ? 'NOMOR ANTREAN ADMISI' : epasien ? 'NOMOR REGISTER' : service === 'sep' ? 'NOMOR SEP' : 'NOMOR KUNJUNGAN'}</span><strong class="${admisi ? 'ticket-number' : 'result-number'}">${escape(result.number)}</strong><span class="ticket-date">${escape(result.date ? dateFormat(result.date) : new Intl.DateTimeFormat('id-ID', {dateStyle:'long',timeZone:'Asia/Jakarta'}).format(new Date()))}</span><p class="ticket-note">${escape(result.instruction)}</p></div>${epasien ? registrationDetails(result.patient) : ''}<div class="form-actions"><button class="primary-button" id="print-ticket">${icon('print')} Cetak ${admisi ? 'nomor antrean' : epasien ? 'bukti register' : 'bukti layanan'}</button><button class="secondary-button" id="finish-service">Selesai, kembali ke beranda ${icon('arrow')}</button></div><span class="field-hint">Gunakan tombol cetak jika printer tersedia di anjungan.</span>`;
        $('#print-ticket').addEventListener('click', printReceipt);
        $('#finish-service').addEventListener('click', closeService);
    }
    function registrationDetails(patient) {
        if (!patient) return '';
        const rows = [['Nama pasien',patient.name],['Poliklinik',patient.clinic],['Dokter',patient.doctor || 'Sesuai jadwal kunjungan']];
        return `<dl class="review-data registration-details">${rows.map(([label,value]) => `<div><dt>${escape(label)}</dt><dd>${escape(value)}</dd></div>`).join('')}</dl>`;
    }
    function printReceipt() {
        if (!receipt) return;
        $('.print-receipt')?.remove();
        const print = document.createElement('section');
        print.className = `print-receipt${receipt.service === 'epasien' ? ' print-registration' : ''}`;
        print.innerHTML = `<h1>RS ARSY</h1><p>Melayani dengan sepenuh hati</p><hr><h2>${escape(receipt.title)}</h2>${receipt.service === 'epasien' ? '<p>Nomor register</p>' : ''}<div class="print-number">${escape(receipt.number)}</div><p>${escape(receipt.date ? dateFormat(receipt.date) : new Intl.DateTimeFormat('id-ID', {dateStyle:'long',timeZone:'Asia/Jakarta'}).format(new Date()))}</p>${receipt.service === 'epasien' ? registrationDetails(receipt.patient) : ''}<hr><p>${escape(receipt.instruction)}</p><p>Terima kasih atas kepercayaan Anda.<br>Semoga lekas sehat.</p>`;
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
    window.addEventListener('pagehide', () => {
        if (service === 'epasien') { dialog.close(); clearSession(); }
    });
})();
