# Check-in E-Pasien dengan QR anjungan

Menu **Check-in E-Pasien** di `/anjungan` menampilkan QR yang dipindai dari aplikasi E-Pasien. Setelah server E-Pasien mengirim hasil check-in, anjungan menampilkan **Bukti Register E-Pasien** berisi nomor register, tanggal, nama pasien, poliklinik, dokter, dan arahan kunjungan. Pasien menekan **Cetak bukti register** untuk membuka dialog printer browser. Nomor register harus berasal dari transaksi E-Pasien/SIMRS yang sebenarnya.

Implementasi dalam repositori ini mencakup QR, reservasi sesi, penerimaan hasil, pemeriksaan status, pembatalan sesi, dan cetak di anjungan. Pemindai serta transaksi check-in pada aplikasi/server E-Pasien perlu dibuat mengikuti kontrak berikut. QR dapat ditampilkan sebelum integrasi dikonfigurasi, tetapi tidak akan menerbitkan bukti register sampai server E-Pasien yang terautentikasi mengirim hasil valid. Kode booking tetap tersedia sebagai alternatif dengan integrasi `/lookup` dan `/confirm` sebelumnya.

## Konfigurasi

Isi `ANJUNGAN_EPASIEN_CALLBACK_TOKEN` dengan token acak yang kuat, lalu jalankan `php artisan config:clear`. Pasang token yang sama sebagai kredensial SIMRS di **server E-Pasien**. Token ini berbeda dari `ANJUNGAN_EPASIEN_TOKEN` untuk adapter kode booking. Token callback tidak boleh dimasukkan ke aplikasi ponsel atau isi QR. Contoh pembuatan token: `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`.

Gunakan HTTPS dan base URL SIMRS yang dikonfigurasi pada server E-Pasien. Semua instance SIMRS harus memakai cache bersama yang mendukung atomic locks, seperti Redis atau database. Sesi browser dan cache harus bertahan antar-request; driver `array` hanya digunakan untuk pengujian. Tidak ada migrasi tabel pasien untuk fitur ini.

## Alur aplikasi dan server E-Pasien

1. Pasien membuka kunjungan hari ini pada aplikasi E-Pasien dan memindai QR anjungan.
2. Aplikasi mengurai JSON, memeriksa `type`/`version`, lalu mengirim `session_id`, `token`, dan identitas booking ke **server E-Pasien**, memakai autentikasi pasien yang sudah ada.
3. Server E-Pasien memverifikasi kepemilikan booking, tanggal layanan, status check-in, serta eligibilitas kunjungan. Tetapkan satu UUID `request_id` yang disimpan untuk seluruh percobaan transaksi ini.
4. **Sebelum menerbitkan register**, server E-Pasien memesan QR melalui endpoint `/claim`. Lanjutkan transaksi hanya jika status `processing`. Jika status `completed`, gunakan hasil transaksi sebelumnya; jangan membuat register baru. Respons 409/410 menghentikan percobaan ini.
5. Server E-Pasien melakukan check-in dan menerbitkan nomor register secara transaksional. Wajib ada batasan unik pada sesi QR dan booking agar timeout atau dua pemindaian tidak menghasilkan dua register. Simpan hasil beserta UUID yang sama sebelum mengirim callback.
6. Server E-Pasien mengirim hasil transaksi ke endpoint callback. Jika koneksi terputus, kirim ulang **payload dan `request_id` yang sama**, tanpa menjalankan ulang check-in/penerbitan register. Callback tidak melakukan transaksi pendaftaran pasien; callback hanya menyampaikan hasilnya ke anjungan.
7. Anjungan memeriksa status setiap dua detik dan menampilkan bukti register setelah status `completed`. Pasien dapat mencetaknya.

Jika transaksi E-Pasien gagal setelah reservasi, jangan mengirim callback sukses. Sesi akan kedaluwarsa dan pasien bisa memulai kembali. Jika QR dibatalkan atau kedaluwarsa ketika transaksi E-Pasien sudah berhasil, simpan bukti register di E-Pasien dan arahkan pasien ke petugas; jangan membuat registrasi pengganti. Server E-Pasien perlu menangani rekonsiliasi kondisi tersebut.

## Isi QR, versi 1

```json
{
  "type": "epasien.checkin",
  "version": 1,
  "session_id": "c4d91521-6c3f-4994-8c21-985051919cec",
  "token": "64-karakter-heksadesimal-yang-dibuat-server"
}
```

`token` sebenarnya berupa 64 karakter `[a-f0-9]` dari generator kriptografis. QR tidak berisi identitas pasien, nomor rekam medis, ataupun kredensial server. Aplikasi tidak boleh menerima alamat server/callback arbitrer dari hasil pemindaian; gunakan base URL rumah sakit yang sudah dikonfigurasi.

## API server E-Pasien ke SIMRS

Kedua endpoint berikut bersifat stateless, tanpa cookie kiosk dan tanpa CSRF browser. Wajib mengirim header:

```http
Authorization: Bearer <ANJUNGAN_EPASIEN_CALLBACK_TOKEN>
Accept: application/json
Content-Type: application/json
```

### POST `/api/anjungan/epasien/check-in/claim`

```json
{
  "session_id": "c4d91521-6c3f-4994-8c21-985051919cec",
  "token": "64-karakter-heksadesimal-dari-QR",
  "request_id": "aaf47ad8-ae5f-441d-88ef-55307bb942d6"
}
```

Respons 200:

```json
{
  "data": {
    "session_id": "c4d91521-6c3f-4994-8c21-985051919cec",
    "status": "processing",
    "expires_at": 1793070120,
    "expires_in": 120
  }
}
```

QR dapat dipesan selama 120 detik sejak dibuat. Reservasi yang berhasil menutup QR untuk permintaan lain dan memberi waktu 120 detik untuk menyelesaikan callback. Reservasi ulang dengan UUID yang sama mengembalikan status saat ini tanpa memperpanjang batas waktu. UUID berbeda ditolak 409. Jika hasil sudah diterima, respons berstatus `completed` dan menyertakan `registration`; gunakan hasil yang tersimpan.

### POST `/api/anjungan/epasien/check-in`

Kirim hanya setelah transaksi check-in dan penerbitan register berhasil. Gunakan identitas sesi dan UUID yang sama dengan `/claim`.

```json
{
  "session_id": "c4d91521-6c3f-4994-8c21-985051919cec",
  "token": "64-karakter-heksadesimal-dari-QR",
  "request_id": "aaf47ad8-ae5f-441d-88ef-55307bb942d6",
  "number": "REG-20261027-001",
  "instruction": "Silakan menuju poliklinik sesuai jadwal Anda.",
  "patient": {
    "name": "Nama pasien yang disamarkan",
    "clinic": "Poliklinik Penyakit Dalam",
    "doctor": "Nama dokter",
    "date": "2026-10-27"
  }
}
```

Respons 200: `{"data":{"status":"accepted"}}`. `number` wajib berupa string maksimal 64 karakter; `instruction` maksimal 500 karakter; nama, poliklinik, dan dokter maksimal 120 karakter. `doctor` boleh null atau dihilangkan. `date` wajib berformat `YYYY-MM-DD`; server E-Pasien wajib memvalidasi tanggal layanan. Samarkan nama sesuai kebijakan rumah sakit dan jangan mengirim riwayat medis atau atribut pasien tambahan.

Callback identik dapat dikirim ulang selama hasil masih tersimpan (10 menit setelah batas waktu sesi), termasuk setelah batas waktu pemindaian/konfirmasi. Hasil yang berbeda untuk QR yang sudah dipakai ditolak 409. Setelah pasien menutup sesi, data bukti register di cache anjungan dihapus dan callback berikutnya ditolak 410.

| HTTP | Makna |
| --- | --- |
| 401 | Token server tidak ada atau salah |
| 404 | Sesi/token QR tidak cocok |
| 409 | QR telah dipesan/dipakai oleh permintaan lain, hasil berubah, atau callback belum didahului reservasi |
| 410 | QR/sesi sudah kedaluwarsa, dibatalkan, atau tidak tersedia |
| 422 | Struktur payload tidak valid |
| 429 | Batas permintaan tercapai; gunakan jeda sebelum mencoba kembali |
| 503 | Token integrasi belum dikonfigurasi |

## Endpoint browser anjungan

- `POST /anjungan/epasien/qr` dengan `{"request_id":"uuid"}` membuat QR; respons berisi `session_id`, `status`, `expires_at`, `expires_in`, dan `qr_payload`. Retry dengan UUID yang sama mempertahankan QR yang sama. UUID baru membatalkan QR sebelumnya pada sesi browser tersebut.
- `GET /anjungan/epasien/qr/{session_id}` memeriksa status. Hanya sesi browser pembuat yang bisa membaca hasil. Respons `completed` memuat `registration` dengan `number`, `date`, `instruction`, dan `patient`.
- `DELETE /anjungan/epasien/qr/{session_id}` membatalkan sesi serta membersihkan data hasil. Dipanggil ketika dialog ditutup, pilihan kode booking dibuka, atau halaman ditinggalkan.

Endpoint browser memakai sesi dan CSRF Laravel untuk mutasi. Respons sukses memakai `Cache-Control: no-store, private`. QR dibuat lokal dengan [Project Nayuki QR Code generator v1.8.0](https://github.com/nayuki/QR-Code-generator/releases/tag/v1.8.0), disertakan dengan lisensi MIT di `public/assets/anjungan/qrcodegen-v1.8.0.js`; tidak mengirim isi QR ke layanan gambar eksternal.

## Pengujian

`php artisan test --filter=Anjungan` memeriksa alur lama serta QR: pembuatan dan retry, sesi antar-kiosk, autentikasi server, reservasi tunggal, callback valid/tidak lengkap, perubahan hasil, kedaluwarsa, dan pembatalan. Pengujian tidak membuat registrasi pasien nyata. Pengujian aplikasi E-Pasien sebenarnya dan cetak pada printer anjungan tetap diperlukan setelah integrasinya terpasang.
