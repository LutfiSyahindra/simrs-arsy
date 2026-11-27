<!DOCTYPE html>
<html lang="id">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <meta name="description" content="{{ config('app.name', 'SIMRS Arsy') }}">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <title>Antrean Farmasi Rawat Jalan</title>
        <link rel="stylesheet" href="{{ asset('assets/vendors/core/core.css') }}">
        <link rel="stylesheet" href="{{ asset('assets/css/display-apotek.css') }}">
        <link rel="icon" type="image/png" href="{{ asset('plugins/img/logoarsy.png') }}">
        <script src="{{ asset('assets/vendors/core/core.js') }}"></script>
    </head>
    <body>
        <svg class="icon-library" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
            <symbol id="icon-prescription" viewBox="0 0 24 24">
                <path d="M8 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-3M8 3v4h4M8 3l9 9M7 12h3M7 16h3M15 4h6m-3-3v6"/>
            </symbol>
            <symbol id="icon-compound" viewBox="0 0 24 24">
                <path d="M4 10h16a8 8 0 0 1-16 0Zm2 10h12M15 10l5-7M10 6l1 1M6 4l1 1"/>
            </symbol>
            <symbol id="icon-announce" viewBox="0 0 24 24">
                <path d="m4 10 12-5v14L4 14v-4Zm0 0H2v4h2m3 1 1 6h4l-2-5M20 8l2-2m-2 6h3m-3 4 2 2"/>
            </symbol>
            <symbol id="icon-fullscreen" viewBox="0 0 24 24">
                <path d="M8 3H3v5m13-5h5v5M3 16v5h5m13-5v5h-5"/>
            </symbol>
            <symbol id="icon-clock" viewBox="0 0 24 24">
                <circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>
            </symbol>
            <symbol id="icon-info" viewBox="0 0 24 24">
                <circle cx="12" cy="12" r="9"/><path d="M12 11v6m0-10v.1"/>
            </symbol>
            <symbol id="icon-arrow" viewBox="0 0 24 24">
                <path d="M4 12h16m-6-6 6 6-6 6"/>
            </symbol>
        </svg>

        <header class="header">
            <div class="brand">
                <div class="brand-logo"><img src="{{ asset('plugins/img/logoarsy.png') }}" alt="Logo RS Arsy" class="logo"></div>
                <div class="header-text">
                    <p class="hospital-name">RS ABDURRAHMAN SYAMSYURI</p>
                    <h1>Antrean Apotek <span class="department">Farmasi Rawat Jalan</span></h1>
                </div>
            </div>
            <div class="header-tools">
                <div class="display-datetime">
                    <div id="display-clock" aria-label="Waktu Indonesia Barat"></div>
                    <div id="display-date"></div>
                </div>
                <button class="fullscreen-btn" id="fullscreen-btn" type="button" aria-label="Tampilkan layar penuh" title="Layar penuh">
                    <svg class="icon" aria-hidden="true"><use href="#icon-fullscreen"/></svg>
                </button>
            </div>
        </header>

        <main class="pharmacy-container">
            <section class="queue-box" aria-label="Antrean dipanggil">
                <div class="call-intro">
                    <div class="call-icon"><svg class="icon" aria-hidden="true"><use href="#icon-announce"/></svg></div>
                    <div class="call-label">Panggilan saat ini<span id="audio-status">Klik layar untuk mengaktifkan suara</span></div>
                </div>
                <div class="called-ticket"><span class="ticket-label">NO. ANTREAN</span><h2 class="name">—</h2></div>
                <div class="called-patient">
                    <h2 class="number">Menunggu panggilan</h2>
                    <p>Silakan menuju loket pengambilan obat <svg class="icon" aria-hidden="true"><use href="#icon-arrow"/></svg></p>
                </div>
                <aside class="service-flow" aria-label="Alur pelayanan farmasi">
                    <span class="flow-title">ALUR PELAYANAN</span>
                    <div class="flow-steps"><span><b>1</b> Resep masuk</span><i></i><span><b>2</b> Validasi</span><i></i><span><b>3</b> Penyerahan</span></div>
                </aside>
            </section>

            <div class="section-intro">
                <h2>Pantau proses resep Anda <span>Daftar antrean hari ini</span></h2>
                <div class="status-legend" aria-label="Keterangan status">
                    <span class="legend-waiting">Menunggu validasi</span><span class="legend-preparing">Sedang disiapkan</span><span class="legend-done">Sudah diserahkan</span>
                </div>
            </div>

            <div class="main-display">
                @foreach ([['id' => 'fixed-header-datatable', 'jenis' => 'NON RACIKAN', 'class' => 'nonracikan', 'icon' => 'prescription', 'description' => 'Obat tanpa proses peracikan'], ['id' => 'fixed-header-datatable-2', 'jenis' => 'RACIKAN', 'class' => 'racikan', 'icon' => 'compound', 'description' => 'Obat dengan proses peracikan']] as $panel)
                    <section class="table-box {{ $panel['class'] }}" aria-labelledby="{{ $panel['id'] }}-title">
                        <div class="panel-heading">
                            <div class="panel-identity">
                                <span class="category-icon"><svg class="icon" aria-hidden="true"><use href="#icon-{{ $panel['icon'] }}"/></svg></span>
                                <div><h2 id="{{ $panel['id'] }}-title">{{ $panel['jenis'] }}</h2><p>{{ $panel['description'] }}</p></div>
                            </div>
                            <span class="panel-count">Memuat antrean...</span>
                        </div>
                        <div class="table-container">
                            <table id="{{ $panel['id'] }}" class="queue-table">
                                <thead>
                                    <tr>
                                        <th scope="col">No.</th>
                                        <th scope="col">Nama pasien</th>
                                        <th scope="col"><span class="stage-number">1</span> Penyerahan resep</th>
                                        <th scope="col"><span class="stage-number">2</span> Validasi obat</th>
                                        <th scope="col" class="estimate-heading"><svg class="icon" aria-hidden="true"><use href="#icon-clock"/></svg> Estimasi selesai</th>
                                        <th scope="col"><span class="stage-number">3</span> Penyerahan obat</th>
                                        <th scope="col" class="service-status-heading">Status pelayanan</th>
                                    </tr>
                                </thead>
                                <tbody><tr><td colspan="7" class="empty-state">Memuat data antrean...</td></tr></tbody>
                            </table>
                        </div>
                        <div class="panel-footer">
                            <span class="page-info">Halaman 1 / 1</span>
                            <span class="refresh-info" role="status">Memuat data...</span>
                        </div>
                    </section>
                @endforeach
            </div>

            <footer class="display-note">
                <svg class="icon" aria-hidden="true"><use href="#icon-info"/></svg>
                <p>Penyerahan resep mengikuti waktu resep masuk di SIMRS. Estimasi dapat berubah sesuai proses pelayanan.</p>
                <span>Seluruh waktu dalam WIB</span>
            </footer>
        </main>

        <script src="https://code.responsivevoice.org/responsivevoice.js" async></script>
        @include('simrs.pelayanan.display.jsApotek')
    </body>
</html>
