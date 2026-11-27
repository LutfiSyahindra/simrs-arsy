<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#173f35">
    <title>Anjungan Mandiri Pasien · RS ARSY</title>
    <link rel="icon" href="{{ asset('plugins/img/logoarsy.png') }}">
    <link rel="stylesheet" href="{{ asset('assets/anjungan/anjungan.css') }}">
    <script src="{{ asset('assets/anjungan/qrcodegen-v1.8.0.js') }}" defer></script>
    <script src="{{ asset('assets/anjungan/anjungan.js') }}" defer></script>
</head>
<body data-admisi-url="{{ route('anjungan.admisi') }}" data-service-url="{{ url('/anjungan/layanan') }}" data-epasien-qr-url="{{ route('anjungan.epasien.qr.store') }}">
    @include('simrs.pelayanan.anjungan.icons')
    <header class="site-header">
        <a class="brand" href="{{ route('anjungan.index') }}" aria-label="Beranda anjungan RS ARSY">
            <img src="{{ asset('plugins/img/logoarsy.png') }}" alt="Logo RS ARSY" width="44" height="44">
            <span><strong>RS ARSY<span class="brand-dot">.</span></strong><small>Melayani dengan sepenuh hati</small></span>
        </a>
        <div class="header-right">
            <span class="kiosk-badge"><svg aria-hidden="true"><use href="#icon-touch"/></svg> Anjungan mandiri</span>
            <div class="clock"><time id="clock-time">--:--</time><span id="clock-date">Memuat tanggal…</span></div>
            <button class="icon-button fullscreen-button" id="fullscreen-button" aria-label="Aktifkan layar penuh" title="Layar penuh"><svg><use href="#icon-expand"/></svg></button>
        </div>
    </header>
    <main class="main-content">
        <section class="welcome" aria-labelledby="welcome-title">
            <div class="welcome-copy">
                <p class="eyebrow"><span></span> SELAMAT DATANG DI RS ARSY</p>
                <h1 id="welcome-title">Kunjungan Anda,<br><em>kini lebih mudah.</em></h1>
                <p class="welcome-description">Urus kebutuhan kunjungan Anda dalam beberapa sentuhan.</p>
                <div class="welcome-features"><svg aria-hidden="true"><use href="#icon-heart"/></svg> Melayani dengan sepenuh hati.</div>
            </div>
            <div class="hospital-photo">
                <img src="{{ asset('assets/anjungan/rs-arsy.jpeg') }}" alt="Gedung Rumah Sakit ARSY dengan layanan IGD 24 jam" fetchpriority="high" width="1031" height="647">
                <div class="photo-caption"><span class="caption-icon"><svg aria-hidden="true"><use href="#icon-heart"/></svg></span><span><strong>Selalu dekat, selalu peduli.</strong><small>Rumah Sakit ARSY</small></span></div>
            </div>
        </section>
        <section class="services" aria-labelledby="services-title">
            <div class="section-heading">
                <div><h2 id="services-title">Pilih layanan Anda</h2><p>Sentuh salah satu layanan untuk melanjutkan.</p></div>
                <ol class="quick-steps" aria-label="Alur penggunaan">
                    <li><b>1</b> Pilih layanan</li>
                    <li><b>2</b> Ikuti petunjuk</li>
                    <li><b>3</b> Selesai</li>
                </ol>
            </div>
            <div class="service-grid">
                <button type="button" class="service-card card-admisi" data-service="admisi" aria-haspopup="dialog" aria-controls="service-dialog">
                    <span class="card-top"><span class="service-icon"><svg aria-hidden="true"><use href="#icon-ticket"/></svg></span><span class="service-category">Daftar langsung</span></span>
                    <span class="service-title">Antrean Admisi</span>
                    <span class="service-description">Ambil nomor untuk pendaftaran di loket admisi.</span>
                    <span class="card-action">Ambil Antrean <span><svg aria-hidden="true"><use href="#icon-arrow"/></svg></span></span>
                </button>
                <button type="button" class="service-card card-epasien" data-service="epasien" aria-haspopup="dialog" aria-controls="service-dialog">
                    <span class="card-top"><span class="service-icon"><svg aria-hidden="true"><use href="#icon-phone"/></svg></span><span class="service-category">E-Pasien</span></span>
                    <span class="service-title">Check-in E-Pasien</span>
                    <span class="service-description">Pindai QR dari aplikasi E-Pasien dan cetak bukti register.</span>
                    <span class="card-action">Tampilkan QR check-in <span><svg aria-hidden="true"><use href="#icon-arrow"/></svg></span></span>
                </button>
                <button type="button" class="service-card card-mjkn" data-service="mjkn" aria-haspopup="dialog" aria-controls="service-dialog">
                    <span class="card-top"><span class="service-icon"><svg aria-hidden="true"><use href="#icon-shield"/></svg></span><span class="service-category">Mobile JKN</span></span>
                    <span class="service-title">Check-in MJKN</span>
                    <span class="service-description">Gunakan kode booking dari aplikasi Mobile JKN.</span>
                    <span class="card-action">Mulai check-in <span><svg aria-hidden="true"><use href="#icon-arrow"/></svg></span></span>
                </button>
                <button type="button" class="service-card card-sep" data-service="sep" aria-haspopup="dialog" aria-controls="service-dialog">
                    <span class="card-top"><span class="service-icon"><svg aria-hidden="true"><use href="#icon-document"/></svg></span><span class="service-category">BPJS Kesehatan</span></span>
                    <span class="service-title">Penerbitan SEP</span>
                    <span class="service-description">Siapkan kartu BPJS dan rujukan atau surat kontrol.</span>
                    <span class="card-action">Proses SEP <span><svg aria-hidden="true"><use href="#icon-arrow"/></svg></span></span>
                </button>
            </div>
        </section>
        <aside class="help-banner">
            <span class="help-icon"><svg aria-hidden="true"><use href="#icon-headset"/></svg></span>
            <div><h3>Perlu bantuan?</h3><p>Petugas admisi siap mendampingi Anda.</p></div>
            <button type="button" class="guide-button" id="guide-button" aria-haspopup="dialog" aria-controls="guide-dialog">Panduan penggunaan <svg aria-hidden="true"><use href="#icon-arrow"/></svg></button>
        </aside>
        <footer class="site-footer"><span>ANJUNGAN MANDIRI <i aria-hidden="true"></i> RS ARSY</span><span><svg aria-hidden="true"><use href="#icon-id"/></svg> Siapkan kartu identitas dan kartu berobat Anda.</span></footer>
    </main>
    <dialog class="service-dialog" id="service-dialog" aria-labelledby="dialog-title">
        <div class="dialog-layout">
            <aside class="dialog-aside"><a class="dialog-brand" href="{{ route('anjungan.index') }}"><img src="{{ asset('plugins/img/logoarsy.png') }}" alt="" width="42" height="42"> RS ARSY</a><span class="dialog-service-icon"><svg><use id="dialog-icon" href="#icon-ticket"/></svg></span><p class="eyebrow">ANJUNGAN MANDIRI</p><h2 id="dialog-title">Ambil Antrean Admisi</h2><p id="dialog-description"></p><ol class="dialog-steps" id="dialog-steps"></ol><div class="aside-assistance"><svg><use href="#icon-headset"/></svg><span>Perlu bantuan?<br><strong>Hubungi petugas admisi.</strong></span></div></aside>
            <div class="dialog-main"><button class="icon-button close-dialog" id="close-dialog" aria-label="Tutup layanan"><svg><use href="#icon-close"/></svg></button><div id="dialog-content"></div><p class="session-notice" id="session-notice" hidden>Sesi akan berakhir dalam <strong id="idle-countdown">30</strong> detik. <button id="extend-session">Lanjutkan sesi</button></p></div>
        </div>
    </dialog>
    <dialog class="guide-dialog" id="guide-dialog" aria-labelledby="guide-title">
        <button class="icon-button close-dialog" id="close-guide" aria-label="Tutup panduan"><svg><use href="#icon-close"/></svg></button>
        <span class="guide-symbol"><svg><use href="#icon-touch"/></svg></span>
        <p class="eyebrow">MUDAH DALAM 3 LANGKAH</p>
        <h2 id="guide-title">Mari mulai kunjungan Anda.</h2>
        <ol class="guide-list">
            <li><b>1</b><div><h3>Pilih layanan Anda</h3><p>Ambil antrean untuk pendaftaran langsung, atau check-in jika sudah mendaftar melalui E-Pasien maupun Mobile JKN.</p></div></li>
            <li><b>2</b><div><h3>Ikuti petunjuk di layar</h3><p>Untuk E-Pasien, pindai QR di anjungan melalui aplikasi. Untuk MJKN, siapkan kode booking. Untuk SEP, siapkan kartu BPJS dan rujukan atau surat kontrol.</p></div></li>
            <li><b>3</b><div><h3>Periksa dan selesaikan</h3><p>Pastikan data kunjungan sesuai, lalu lanjutkan proses. Cetak bukti register E-Pasien atau bukti layanan dan ikuti arahan yang muncul.</p></div></li>
        </ol>
        <button class="primary-button" id="start-button">Saya mengerti, mulai sekarang <svg><use href="#icon-arrow"/></svg></button>
    </dialog>
    <div class="toast" id="toast" role="status" hidden></div>
    <noscript><div class="noscript-message">Aktifkan JavaScript untuk menggunakan anjungan mandiri. Petugas admisi siap membantu Anda.</div></noscript>
</body>
</html>
