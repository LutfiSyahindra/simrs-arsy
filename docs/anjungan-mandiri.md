# Anjungan mandiri pasien RS ARSY

Halaman pasien: `/anjungan` (tanpa login petugas). Menu SIMRS yang sudah ada tetap tersedia melalui **Pelayanan → Display → Anjungan** dan tetap memerlukan login. Aset CSS, JavaScript, logo, dan foto tersedia lokal; tidak memerlukan CDN atau build Vite.

## Layanan

- **Antrean admisi** menggunakan `admisiService` dan tabel `anjungan_admisi` yang sudah ada. Nomor direset per tanggal Asia/Jakarta dan broadcast memakai event lama. Penguncian cache mencegah nomor bersamaan; request UUID yang sama dalam sesi yang sama mengembalikan tiket yang sama selama 10 menit.
- **Check-in E-Pasien** menampilkan QR untuk dipindai dari aplikasi E-Pasien. Server E-Pasien memesan sesi QR lalu mengirim hasil check-in dan nomor register; anjungan menampilkan bukti register yang bisa dicetak. Kontrak aplikasi/server dijelaskan di [Integrasi QR E-Pasien](epasien-qr-checkin.md). Kode booking tetap tersedia sebagai alternatif.
- **Check-in MJKN** menerima kode booking, memverifikasi kunjungan, menampilkan data untuk dikonfirmasi, lalu mengirim konfirmasi ke middleware rumah sakit.
- **Penerbitan SEP** memverifikasi nomor kartu 13 digit dan rujukan/surat kontrol, kemudian meminta penerbitan setelah pasien mengonfirmasi data.
- Tersedia keypad angka, dukungan scanner USB yang mengetik kode, panduan, fullscreen, dan cetak bukti lewat dialog printer browser. Bukti SEP berupa ringkasan nomor yang diberikan middleware; bukan formulir SEP resmi BPJS.

## Konfigurasi integrasi

Isi `ANJUNGAN_EPASIEN_URL`, `ANJUNGAN_MJKN_URL`, `ANJUNGAN_SEP_URL` dan pasangan `_TOKEN` di environment. URL menunjuk **middleware rumah sakit**, bukan langsung API BPJS. Tiap base URL menyediakan POST `/lookup` dan POST `/confirm`. Token dikirim sebagai `Authorization: Bearer …` hanya dari server. Gunakan HTTPS di produksi. Jalankan `php artisan config:clear` setelah perubahan konfigurasi.

Tanpa konfigurasi ini, formulir kode booking/SEP tetap dapat dibuka, tetapi proses menampilkan pesan bahwa layanan belum dapat digunakan. QR E-Pasien dapat ditampilkan; reservasi dan hasilnya memerlukan `ANJUNGAN_EPASIEN_CALLBACK_TOKEN` pada SIMRS dan server E-Pasien. Tidak ada data pasien, nomor register, nomor SEP, atau check-in sukses yang dibuat secara simulasi. Implementasi dan pengujian langsung terhadap E-Pasien/MJKN/VClaim nyata masih membutuhkan integrasi aplikasi/middleware tersebut.

### POST /lookup

Input E-Pasien dan MJKN: `{"booking_code":"KODE-BOOKING"}`.

Input SEP: `{"card_number":"0001234567890","reference_number":"NOMOR-RUJUKAN"}`.

Respons sukses:

```json
{
  "data": {
    "reference": "opaque-visit-reference",
    "patient": {
      "name": "Nama pasien yang disamarkan",
      "clinic": "Nama poliklinik",
      "doctor": "Nama dokter",
      "date": "2026-10-27"
    }
  }
}
```

Middleware wajib memverifikasi identitas/kepemilikan kode, tanggal layanan, status booking, eligibilitas peserta, ketentuan check-in, dan persyaratan rujukan sebelum memberikan referensi. Kembalikan hanya data minimum; samarkan nama sesuai kebijakan rumah sakit. `doctor` boleh null. Jangan mengirim riwayat medis. Gunakan HTTP 404/422 untuk data yang tidak dapat diverifikasi, dan HTTP 5xx untuk gangguan layanan.

### POST /confirm

Input: `{"reference":"opaque-visit-reference","request_id":"uuid"}`. Header `Idempotency-Key` berisi UUID yang sama. Middleware **wajib** memproses kunci ini tepat sekali dan mengembalikan hasil sebelumnya jika dikirim ulang, termasuk ketika koneksi terputus sesudah transaksi. Kunci tetap sama selama sesi verifikasi; adapter tidak melakukan retry otomatis. Middleware wajib memvalidasi ulang status kunjungan, waktu layanan, dan kelayakan penerbitan sebelum menjalankan transaksi.

```json
{
  "data": {
    "success": true,
    "number": "NOMOR-KUNJUNGAN-ATAU-SEP",
    "instruction": "Silakan menuju poliklinik sesuai jadwal Anda."
  }
}
```

Hanya respons HTTP sukses dengan struktur valid ditampilkan sebagai selesai. Nomor SEP resmi harus berasal dari integrasi VClaim rumah sakit. Dokumen SEP resmi tetap ditangani middleware/SIMRS.

## Pengoperasian dan verifikasi

Saat loket aktif, halaman **Petugas Panggil Admisi** memperbarui antrean dan status panggilan otomatis melalui event realtime `V2`. Daftar disinkronkan kembali ketika koneksi pulih atau tab dibuka kembali. Pemeriksaan cadangan setiap 5 detik selama tab terlihat tetap mengambil antrean jika broadcast gagal; halaman tidak perlu di-refresh. Tanggal daftar antrean mengikuti Asia/Jakarta, sama dengan penerbitan nomor di anjungan.

Gunakan perangkat kiosk tepercaya dan printer yang telah dikonfigurasi. Batasi akses jaringan kiosk sesuai kebutuhan operasional rumah sakit. Untuk deployment beberapa server, gunakan cache bersama yang mendukung atomic locks (database/Redis) agar alokasi nomor dan deduplikasi berlaku di semua server. Sesi menggunakan konfigurasi Laravel yang sudah ada; data formulir tidak disimpan di localStorage. UI dibersihkan setelah 120 detik tanpa aktivitas, dengan peringatan 30 detik; referensi di server berlaku 3 menit. Halaman dan respons sukses/gagal adapter memakai `Cache-Control: no-store, private`.

Jalankan `php artisan test --filter=Anjungan` untuk memeriksa halaman, idempotensi antrean, validasi, sesi verifikasi, penolakan respons tidak lengkap, kontrak tiga adapter dengan HTTP fake, serta alur reservasi/hasil QR E-Pasien. Test ini tidak mengakses database pasien maupun BPJS nyata. Alokasi nomor riil, broadcast, integrasi, dan cetak fisik perlu diperiksa di lingkungan uji rumah sakit.

Jalankan `php artisan test --filter=AdmisiRealtimeTest` untuk memeriksa script petugas yang sudah dirender dengan nama event backend sebenarnya, event bersamaan, pemulihan koneksi, polling, dan tutup-buka loket. Pengujian ini memerlukan Node.js dan ekstensi PHP PDO SQLite; pemeriksaan tanggal menggunakan database SQLite dalam memori.
