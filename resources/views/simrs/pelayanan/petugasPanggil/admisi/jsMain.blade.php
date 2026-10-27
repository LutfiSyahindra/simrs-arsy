<script src="https://js.pusher.com/8.0/pusher.min.js"></script>
<script>
    $(document).ready(function() {
        const modalEl = document.getElementById('info-header-modal');
        const modalLoket = new bootstrap.Modal(modalEl);
        const selectLoket = document.getElementById('select-loket');
        let pusher = null;
        let channel = null;
        let channelPanggil = null;
        let refreshTimer = null;
        let antrianRequest = null;
        let reloadAntrian = false;
        let loketSaya = null; // Menyimpan nama loket aktif
        let idLoketAktif = null; // Menyimpan ID loket aktif

        // === Ambil daftar loket dari server ===
        function loadLoket() {
            $.get('{{ route("loket.admisi.getAllLoket") }}', function(response) {
                console.log(response);
                selectLoket.innerHTML = '<option value="">-- Pilih Loket --</option>';

                if (response.length === 0) {
                    const opt = document.createElement('option');
                    opt.textContent = 'Semua loket sedang digunakan';
                    opt.disabled = true;
                    selectLoket.appendChild(opt);
                } else {
                    response.forEach(l => {
                        const opt = document.createElement('option');
                        opt.value = l.id;
                        opt.textContent = l.nama;
                        opt.dataset.nama = l.nama;
                        selectLoket.appendChild(opt);
                    });
                }

                modalLoket.show();
            }).fail(function() {
                Swal.fire('Error', 'Gagal mengambil daftar loket dari server.', 'error');
            });
        }

        // === Cek apakah masih ada loket aktif dari server ===
        function cekLoketAktif() {
            $.get('{{ route("loket.admisi.getLoketAktif") }}', function(response) {
                if (response.status === 'success') {
                    loketSaya = response.loket.nama;
                    idLoketAktif = response.loket.id;
                    console.log('Masih di loket:', loketSaya);

                    // 🔹 Sembunyikan tombol buka loket
                    $('#btn-buka-loket').hide();
                    // 🔹 Tampilkan tombol tutup loket
                    $('#btn-tutup-loket').show();

                    loadDataAntrian(); // langsung load data tanpa buka modal
                    initPusherListener(); // aktifkan listener pusher
                } else {
                    // 🔹 Jika belum pilih loket, tampilkan tombol buka loket
                    $('#btn-buka-loket').show();
                    // 🔹 Sembunyikan tombol tutup loket
                    $('#btn-tutup-loket').hide();

                    loadLoket();
                }
            });
        }

        // === Saat pilih loket ===
        $('#select-loket').on('change', function() {
            const idLoket = $(this).val();
            const namaLoket = $(this).find(':selected').data('nama');
            if (!idLoket) return;

            $.ajax({
                url: '{{ route("loket.admisi.lockLoket") }}',
                type: 'POST',
                data: {
                    id: idLoket
                },
                success: function(response) {
                    if (response.status === 'success') {
                        Swal.fire('Berhasil', response.message, 'success');
                        idLoketAktif = idLoket;
                        loketSaya = namaLoket;
                        modalLoket.hide();
                        loadDataAntrian();
                        initPusherListener(); // aktifkan listener real-time
                    } else {
                        Swal.fire('Gagal', response.message, 'error');
                        loadLoket();
                    }
                },
                error: function() {
                    Swal.fire('Error', 'Terjadi kesalahan saat mengunci loket.', 'error');
                }
            });
        });

        // === Ambil data antrian sesuai loket ===
        function loadDataAntrian({ silent = false } = {}) {
            if (!loketSaya) return;
            if (antrianRequest) {
                reloadAntrian = true;
                return;
            }

            const loketRequest = idLoketAktif;
            antrianRequest = $.ajax({
                url: '{{ route("petugasPanggil.admisi.admisiPanggil.dataPasien") }}',
                method: 'GET',
                data: { loket: loketSaya },
                cache: false,
                timeout: 10000
            }).done(function(response) {
                if (idLoketAktif !== loketRequest) return;
                table.clear();

                $.each(response, function(i, item) {
                    const statusBadge = item.status_panggil === 'Sudah' ?
                        `<span class="badge bg-success">Sudah</span>` :
                        `<span class="badge bg-warning text-dark">${item.status_panggil ?? 'Belum'}</span>`;
                    const btnPanggil = `
                        <button class="btn btn-info panggil-admisi" 
                        data-id="${item.id}" 
                        data-antrian="${item.no_antrian}" data-status="${item.status_panggil}">
                        <i class="bi bi-soundwave"></i> Panggil
                    </button>`;

                    table.row.add([
                        item.no_antrian ?? '-',
                        statusBadge,
                        item.loket ?? '-',
                        btnPanggil
                    ]);
                });
                // 🔹 Setelah tutup, tampilkan tombol buka, sembunyikan tutup
                $('#btn-buka-loket').hide();
                $('#btn-tutup-loket').show();
                table.draw(false);
            }).fail(function(xhr, status) {
                if (!silent && status !== 'abort' && loketSaya) {
                    Swal.fire('Error', 'Gagal memuat data antrian.', 'error');
                }
            }).always(function() {
                antrianRequest = null;
                if (reloadAntrian) {
                    reloadAntrian = false;
                    loadDataAntrian({ silent: true });
                }
            });
        }

        // === Tutup Loket ===
        $('#btn-tutup-loket').on('click', function() {
            if (!idLoketAktif) {
                Swal.fire('Belum ada loket aktif', 'Silakan buka loket terlebih dahulu', 'info');
                return;
            }

            Swal.fire({
                title: 'Tutup Loket?',
                text: 'Apakah Anda yakin ingin menutup loket ' + loketSaya + '?',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Ya, Tutup',
                cancelButtonText: 'Batal'
            }).then((result) => {
                if (result.isConfirmed) {
                    $.ajax({
                        url: '{{ route("loket.admisi.unlockLoket") }}',
                        type: 'POST',
                        data: {
                            id: idLoketAktif
                        },
                        success: function(response) {
                            if (response.status === 'success') {
                                Swal.fire('Berhasil', response.message, 'success');

                                // 🔹 Reset variabel loket aktif
                                loketSaya = null;
                                idLoketAktif = null;

                                // 🔹 Bersihkan tabel antrian
                                if (table) {
                                    table.clear().draw();
                                }

                                // 🔹 Matikan listener Pusher
                                destroyPusherListener();

                                // 🔹 Setelah tutup, tampilkan tombol buka, sembunyikan tutup
                                $('#btn-buka-loket').show();
                                $('#btn-tutup-loket').hide();

                                // 🔹 Munculkan kembali modal pilih loket
                                loadLoket();
                            } else {
                                Swal.fire('Gagal', response.message, 'error');
                            }
                        },
                        error: function() {
                            Swal.fire('Error', 'Gagal menutup loket.', 'error');
                        }
                    });
                }
            });
        });

        // === Setup DataTable ===
        var table = $('#fixed-header-datatable').DataTable({
            destroy: true,
            searching: true,
            ordering: true,
            paging: true,
            responsive: true,
            columns: [{
                    title: "No Antrian"
                },
                {
                    title: "Status"
                },
                {
                    title: "Loket"
                },
                {
                    title: "Aksi",
                    orderable: false,
                    searchable: false
                }
            ]
        });

        // === Setup CSRF ===
        $.ajaxSetup({
            headers: {
                'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
            }
        });

        // === Inisialisasi Pusher Listener ===
        function initPusherListener() {
            if (!loketSaya) return;

            // Tetap sinkron jika broadcast gagal atau koneksi realtime terputus.
            if (!refreshTimer) {
                refreshTimer = setInterval(function() {
                    if (!document.hidden) loadDataAntrian({ silent: true });
                }, 5000);
            }

            if (pusher || typeof Pusher === 'undefined') return;
            const key = @json(config('broadcasting.connections.pusher.key'));
            const cluster = @json(config('broadcasting.connections.pusher.options.cluster'));
            if (!key || !cluster) return;

            try {
                pusher = new Pusher(key, { cluster, forceTLS: true });
                channel = pusher.subscribe('antrian-admisi-V2');
                channelPanggil = pusher.subscribe('panggilan-admisi-V2');

                // Ambil ulang data server agar event berulang tidak menggandakan baris.
                channel.bind('antrianAdmisi.created-V2', function() {
                    loadDataAntrian({ silent: true });
                });
                channelPanggil.bind('PanggilAdmisi-V2', function() {
                    loadDataAntrian({ silent: true });
                });
                // Sinkronkan juga antrean yang masuk sebelum subscribe atau saat offline.
                channel.bind('pusher:subscription_succeeded', function() {
                    loadDataAntrian({ silent: true });
                });
            } catch (error) {
                if (pusher) pusher.disconnect();
                pusher = null;
                channel = null;
                channelPanggil = null;
                console.warn('Koneksi realtime admisi belum tersedia.', error);
            }
        }

        // === Tangani klik tombol Panggil ===
        $('#fixed-header-datatable tbody').on('click', '.panggil-admisi', function() {
            var antrian = $(this).data('antrian');
            var loket = loketSaya; // pakai loket aktif dari variabel global
            var id = $(this).data('id');
            var status = $(this).data('status');

            // 🔹 Tampilkan di card body
            $('#detail-nomor').text(antrian);
            $('#detail-loket').text(loket);

            // 🔹 AJAX kirim data panggilan ke backend
            $.ajax({
                url: '{{ route("petugasPanggil.admisi.admisiPanggil.panggilAdmisi") }}',
                method: 'POST',
                data: {
                    _token: '{{ csrf_token() }}',
                    no_antrian: antrian,
                    loket: loket,
                    id: id,
                    status: status
                },
                success: function(response) {
                    if (response.status === 'success') {
                        console.log(response.message);

                        // 🔹 Notifikasi sukses
                        Swal.fire({
                            title: 'Memanggil Pasien...',
                            text: 'Nomor antrian ' + antrian + ' di ' + loket,
                            icon: 'success',
                            timer: 2000,
                            showConfirmButton: false
                        });

                        // 🔹 Update tabel (misalnya ubah status jadi "Dipanggil")
                        loadDataAntrian();
                    } else {
                        Swal.fire('Gagal', response.message || 'Gagal memanggil pasien',
                            'error');
                    }
                },
                error: function(xhr) {
                    console.error(xhr.responseText);
                    Swal.fire('Error', 'Terjadi kesalahan saat memanggil pasien', 'error');
                }
            });
        });

        // === Hentikan Pusher Listener ===
        function destroyPusherListener() {
            clearInterval(refreshTimer);
            refreshTimer = null;
            reloadAntrian = false;
            if (antrianRequest) {
                antrianRequest.abort();
                antrianRequest = null;
            }
            if (channel) channel.unbind();
            if (channelPanggil) channelPanggil.unbind();
            if (pusher) pusher.disconnect();
            channel = null;
            channelPanggil = null;
            pusher = null;
        }

        document.addEventListener('visibilitychange', function() {
            if (!document.hidden) loadDataAntrian({ silent: true });
        });
        window.addEventListener('online', function() {
            loadDataAntrian({ silent: true });
        });
        window.addEventListener('beforeunload', destroyPusherListener);

        // === Jalankan pertama kali ===
        cekLoketAktif();

    });
</script>
