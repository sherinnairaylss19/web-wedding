# Rencana pembayaran demo & expo: Midtrans Sandbox + fallback lokal offline (disusun 18 Des 2026)

Status: RENCANA. Belum ada kode aplikasi yang diubah. Berkas ini tidak memuat rahasia atau kredensial; semua kunci hanya lewat `.env`.

## Keputusan pemilik (18 Des 2026)
- Gateway sandbox: **Midtrans** (sandbox gratis + payment simulator). Rumus signature dan payload dicek ke dokumentasi resmi Midtrans saat mengerjakan `SandboxGateway` dan webhook, bukan dari ingatan.
- Tombol simulasi di panel admin: **boleh**, hanya bila `APP_ENV=local` DAN `PEMBAYARAN_GATEWAY=fake`, dan di balik middleware admin (rute simulasi tidak boleh terdaftar di luar kondisi itu).
- Fallback hari-H expo (offline): utamakan perintah Artisan `pembayaran:simulasi`, seeder demo, dan alur konfirmasi/verifikasi manual.
- Tidak ada kode aplikasi yang ditulis sebelum ada persetujuan eksplisit.

## Kondisi saat ini (hasil pembacaan kode)
- `config/pembayaran.php`: VA STATIS per bank (BCA, BNI, BRI, Mandiri) dari `.env`; QRIS statis (gambar `public/images/qris.jpeg`). Tidak ada kredensial gateway.
- `VirtualAccountStatisService::daftar()` hanya membaca config, tidak menyentuh database.
- `client/status.blade.php`: `x-va-statis` dan form konfirmasi hanya tampil bila `$bisaKirim` (tidak dibatalkan, ada sisa, tidak ada konfirmasi Menunggu, tidak `menungguHarga()`). Kanal form: Virtual Account, Transfer Manual, QRIS.
- Alur uang: `KonfirmasiPembayaranService::kirim()` (Menunggu) -> admin `terima()` -> baris `Pembayaran` (metode Transfer + kanal) -> `refreshPembayaran()` -> otomatis "Dikonfirmasi" bila terbayar >= `dpTarget()` (50%, dibulatkan ke atas) dan tidak ada item perlu penawaran. Audit di `riwayat_pembayaran`, notifikasi lewat `NotifikasiService`.
- Soft-lock: `soft_lock_sampai` (`IKES_SOFT_LOCK_JAM`, bawaan 24 jam); `pemesanan:lepas-kedaluwarsa` tiap 5 menit. Hard-lock bila ada pembayaran atau konfirmasi yang tidak ditolak. Pesanan menunggu harga tidak pernah dilepas; tenggat DP dimulai saat admin menetapkan harga (`ubahRincian`).
- Penahanan "perlu penawaran" ada di 4 titik: `periksaPengajuan`, `terima`, `bayar` admin, status/invoice.

### Temuan yang memengaruhi desain
1. `riwayat_pembayaran.admin_id` NOT NULL -> harus nullable agar pembayaran dari webhook bisa diaudit (`pembayaran.admin_id` sudah nullable).
2. `Pembayaran::KANAL` dipakai validasi form pelanggan -> kanal gateway ("VA Dinamis") memakai konstanta terpisah agar pelanggan tidak bisa memilihnya.
3. Pembayaran memakai soft delete -> kunci idempotensi ada di tabel transaksi gateway, bukan di `pembayaran`.
4. `APP_URL=http://localhost` -> webhook sandbox butuh tunnel publik (ngrok/cloudflared).
5. Rapikan sebelum expo: `.env.example` memuat `IKES_H_MAKS=30` (default config 90) dan `DB_CONNECTION=sqlite` (proyek memakai MySQL); catatan `IKES_H_MIN=5` belum dikonfirmasi di `.env`.

---

## Opsi 1: VA Dinamis via Midtrans Sandbox

Tujuan demo: pelanggan menekan "Buat VA", membayar lewat payment simulator Midtrans, status otomatis menjadi DP/Dikonfirmasi tanpa verifikasi admin.

### A. Titik integrasi
- `GatewayPembayaranInterface` dengan dua implementasi: `SandboxGateway` (HTTP ke Midtrans sandbox) dan `FakeGateway` (lokal, untuk Opsi 2 dan tes). Dipilih lewat `PEMBAYARAN_GATEWAY=sandbox|fake|off`.
- `VirtualAccountDinamisService`: `buat(Pemesanan, jenis)` dan `batalkan(...)`.
- `PembayaranGatewayService::terapkan(TransaksiPembayaran)`: satu-satunya jalur webhook menjadi `Pembayaran`; memakai ulang aturan `KonfirmasiPembayaranService`, bukan menyalin logikanya.
- `config/pembayaran.php` mendapat blok `gateway` (base URL, server key, jam kedaluwarsa) yang SEMUA nilainya dari `.env`; tidak ada nilai rahasia di kode atau berkas ini.
- `status.blade.php`: tombol "Buat VA otomatis" di dalam kondisi `$bisaKirim`. VA statis dan form manual tetap sebagai cadangan.

### B. Migrasi
- Tabel `transaksi_pembayaran`: `pemesanan_id`, `jenis` (DP|Pelunasan), `nominal`, `bank`, `nomor_va`, `id_transaksi_gateway` (unique), `order_id` (unique, mis. `IKG-2026-001-DP-1`), `status` (Menunggu|Dibayar|Kedaluwarsa|Dibatalkan|Perlu Ditinjau), `kedaluwarsa_pada`, `dibayar_pada`, `pembayaran_id` (nullable), `payload_terakhir` (json).
- `riwayat_pembayaran.admin_id` -> nullable, tambah kolom `sumber` (admin|gateway).
- Tabel `webhook_log`: payload mentah, hasil verifikasi signature, hasil pemrosesan.

### C. Webhook (`POST /webhook/pembayaran`)
- Rute di luar grup middleware `pelanggan`; dikecualikan dari CSRF (`validateCsrfTokens(except:)` di `bootstrap/app.php`); `throttle` longgar.
- Verifikasi signature dari body mentah (`$request->getContent()`) dengan `hash_equals`; salah = 401. Rumus: sesuai dokumentasi resmi Midtrans saat implementasi.
- Idempotensi lewat `id_transaksi_gateway`: sudah Dibayar -> balas 200 tanpa membuat pembayaran lagi.
- Urutan kunci sama dengan `PelepasanKedaluwarsaService`: `$aturan->kunci()` dulu, lalu `lockForUpdate` pesanan; kondisi dibaca ulang setelah kunci.
- Pesanan sudah Dibatalkan, nominal berbeda, total pesanan berubah, atau kembali menunggu harga -> transaksi "Perlu Ditinjau" + notifikasi admin (tidak diam-diam diterima atau dibuang).
- Normal: buat `Pembayaran` (Transfer, kanal "VA Dinamis", `referensi` = nomor VA, tanpa bukti) -> `refreshPembayaran()` -> `RiwayatPembayaran` -> `NotifikasiService::pembayaranDicatat`.
- Selalu balas 200 untuk event yang dikenali agar gateway tidak mengulang tanpa henti.

### D. DP 50%
- Nominal VA DP = `min(dpTarget() - terbayar(), sisa())` (sama dengan `$nominalDp` di blade); pelunasan = `sisa()`. VA closed-amount.
- Satu transaksi aktif per pesanan; VA baru membatalkan yang lama.
- Hook di `ubahRincian`: bila `total_biaya` berubah, VA aktif dibatalkan, pelanggan membuat ulang.

### E. Soft-lock
- `kedaluwarsa_pada` VA DP = `soft_lock_sampai`.
- `scopeKedaluwarsaSoftLock` dan `scopeSedangSoftLock` mengecualikan pesanan dengan transaksi gateway aktif yang belum kedaluwarsa (+ jeda sekitar 10-15 menit untuk pembayaran yang sedang diproses). Hard-lock ikut menghitung transaksi Dibayar.
- Saat pesanan dilepas otomatis, VA dibatalkan di gateway; kegagalan memanggil gateway tidak boleh menggagalkan pelepasan.

### F. Blokir "perlu penawaran"
- `buat()` melempar `ValidationException` (pesan `Pemesanan::PESAN_MENUNGGU_HARGA`) bila `menungguHarga()`; tombol VA tersembunyi lewat `$bisaKirim`; webhook memeriksa ulang setelah kunci.
- Siapkan satu pesanan demo dengan item custom untuk menunjukkan tombol VA tidak muncul sampai admin menetapkan harga.

### G. Persiapan dan skenario demo
1. Akun sandbox Midtrans; kunci diisi di `.env` (jangan di-commit).
2. Tunnel publik; daftarkan URL webhook di dashboard Midtrans sandbox.
3. Skenario: pesanan -> buat VA DP -> bayar di payment simulator -> webhook -> status DP -> Dikonfirmasi -> notifikasi -> admin melihat jejak riwayat pembayaran.
4. Skenario negatif: webhook dua kali (tanpa pembayaran ganda), signature salah (401), pelepasan soft-lock.
5. Tes Feature: signature valid/tidak, idempotensi, pesanan Dibatalkan, nominal berbeda, menunggu harga, pembayaran dua kali.

Risiko: bergantung pada internet dan layanan sandbox di hari expo -> Opsi 2 wajib siap.

---

## Opsi 2: Simulasi lokal tanpa internet (fallback hari-H expo)

Prinsip: memakai kode yang sudah ada; tambahan baru hanya simulator yang tidak boleh aktif di produksi.

### A. Alur yang sudah jalan tanpa kode baru
1. Pelanggan melihat VA statis dan QRIS di halaman status.
2. Pelanggan mengisi form konfirmasi (VA dengan referensi, atau QRIS/Transfer Manual dengan bukti). Siapkan 2-3 gambar bukti palsu bertanda "CONTOH".
3. Admin memeriksa bukti, menerima atau menolak (tampilkan juga penolakan dengan alasan).
4. Status menjadi DP lalu Dikonfirmasi; notifikasi muncul di kedua sisi.

### B. Simulator lokal
- Perintah Artisan **`pembayaran:simulasi {kode} {--jenis=DP} {--status=berhasil|gagal|kedaluwarsa} {--ulang}`** (prioritas utama): memanggil `PembayaranGatewayService::terapkan` dengan payload dari `FakeGateway`, jadi jalurnya sama dengan webhook sungguhan tanpa jaringan.
- Tombol "Simulasikan pembayaran VA" di panel admin: hanya bila `APP_ENV=local` DAN `PEMBAYARAN_GATEWAY=fake`; rute hanya terdaftar pada kondisi itu dan di balik middleware admin; memanggil service yang sama.
- Seeder demo: pesanan dalam berbagai kondisi (menunggu DP, DP terbayar, perlu penawaran, soft-lock hampir habis, lunas).

### C. Simulasi soft-lock tanpa menunggu 24 jam
- `IKES_SOFT_LOCK_JAM` kecil di `.env` demo, atau ubah `soft_lock_sampai` lewat `php artisan tinker`.
- `php artisan pemesanan:lepas-kedaluwarsa` manual, atau `schedule:work` di terminal terpisah.
- Pengingat: `php artisan pemesanan:ingatkan-soft-lock` dengan `MAIL_MAILER=log`.

### D. Checklist hari-H (offline)
- Laragon dan MySQL aktif; `php artisan migrate:status` bersih; `php artisan config:clear`.
- Aset CDN (peta/font) gagal tanpa internet: pastikan halaman yang didemokan tidak bergantung padanya; pencarian alamat Nominatim akan gagal (peta dan input manual tetap jalan), jadi jangan didemokan.
- Dua akun siap pakai (pelanggan dan admin), pesanan seeder, dan dump database untuk reset cepat.
- Hotspot ponsel sebagai jaringan darurat; tangkapan layar atau video alur Opsi 1 sebagai cadangan visual.

Skrip tutur: alur lokal sebagai alur utama yang andal; gateway hanya menggantikan langkah verifikasi admin, sedangkan aturan DP, soft-lock, dan penawaran tetap sama.

---

## Urutan kerja
1. Langkah pertama (menunggu persetujuan): `GatewayPembayaranInterface`, `FakeGateway`, migrasi `transaksi_pembayaran` (+ `admin_id` nullable & `sumber` di `riwayat_pembayaran`, + `webhook_log`), `PembayaranGatewayService`. Cukup untuk Opsi 2 dan jadi fondasi Opsi 1.
2. Perintah `pembayaran:simulasi`, seeder demo, tombol admin bersyarat, plus tesnya.
3. `SandboxGateway` Midtrans, webhook bertanda tangan, tunnel (cek dokumentasi resmi Midtrans dulu).
4. Gladi bersih: internet dicabut, lalu internet menyala.

## Status pengerjaan (18 Des 2026)

### Langkah 1 SELESAI (migrasi dan seluruh tes lolos, dikonfirmasi pemilik 21 Des 2026)
- Migrasi: `2026_12_18_000001_create_transaksi_pembayaran_table` (kolom `jenis`, `nominal` yang ditagih, `kedaluwarsa_pada`, `order_id` dan `id_transaksi_gateway` unik, status), `..._000002_create_webhook_log_table`, `..._000003_riwayat_pembayaran_admin_nullable_dan_sumber`.
- Model: `TransaksiPembayaran`, `WebhookLog`; `Pembayaran::KANAL_VA_DINAMIS` (sengaja di luar `Pembayaran::KANAL`).
- `app/Services/Gateway/`: `GatewayPembayaranInterface`, `FakeGateway`, `HasilBuatVa`, `NotifikasiGateway`, `HasilPemrosesan`, `SignatureTidakValid`, `PayloadNotifikasiTidakValid`.
- `app/Services/PembayaranGatewayService.php` (`prosesWebhook()` dan `proses()`).
- `AppServiceProvider`: binding interface menurut `PEMBAYARAN_GATEWAY` (`fake` ditolak di produksi; `off`/`sandbox` melempar galat jelas).
- `config/pembayaran.php`: blok `gateway` (driver + secret FakeGateway berupa nilai contoh lokal, bukan kredensial). `.env.example`: `PEMBAYARAN_GATEWAY=off`.
- Tes: `tests/Feature/PembayaranGatewayTest.php` (skema, FakeGateway, DP/pelunasan, idempotensi, signature, validasi nominal, kedaluwarsa_pada, soft-lock vs webhook, pesanan batal, perlu penawaran).

### Yang harus dijalankan pemilik (belum dikonfirmasi)
1. `php artisan migrate` (MySQL lokal).
2. `php artisan test --filter=PembayaranGatewayTest`, lalu seluruh suite. Kode ditulis tanpa bisa dijalankan; tes belum pernah lolos.

### Catatan untuk langkah berikutnya
- Pembayaran yang "Perlu Ditinjau" belum punya layar admin: dana tercatat di `transaksi_pembayaran`, belum di `pembayaran`. Perlu layar tinjau (terima manual / tandai refund).
- Form admin koreksi pembayaran memakai `Pembayaran::KANAL`: pastikan baris berkanal "VA Dinamis" tidak diubah diam-diam saat dikoreksi.
- Belum ada: tombol "Buat VA otomatis" di halaman status, layar admin "Perlu Ditinjau", tombol simulasi admin, `SandboxGateway` Midtrans.

### Langkah 2 SELESAI (tes lolos; satu tes diperbaiki 21 Des 2026)
- `app/Services/SimulasiPembayaranService.php`: menerbitkan tagihan VA lewat FakeGateway lalu mengirim notifikasi bertanda tangan lewat `PembayaranGatewayService::prosesWebhook()`. Hanya jalan bila `PEMBAYARAN_GATEWAY=fake` DAN `APP_ENV` local/testing. Dipakai bersama oleh perintah, seeder, dan kelak tombol admin.
- `app/Console/Commands/SimulasiPembayaranCommand.php`: `php artisan pembayaran:simulasi {kode} [--jenis=DP|Pelunasan] [--status=berhasil|menunggu|kedaluwarsa|dibatalkan] [--nominal=] [--dibayar-menit-lalu=] [--bank=] [--baru] [--ulang] [--signature-salah]`.
- `database/seeders/DemoPembayaranSeeder.php` (tidak dipanggil `DatabaseSeeder`): `php artisan db:seed --class=DemoPembayaranSeeder`. Membuat akun `demo.expo@ikes.test` (password dari `IKES_DEMO_PASSWORD` atau acak, ditampilkan sekali) dan 6 pesanan: dp, salah-nominal, pelunasan, perlu-penawaran, soft-lock-hampir-habis, soft-lock-lewat; lalu mencetak tabel kode + perintah peragaan. Bersifat menambah (tiap jalan = set baru); reset = pulihkan dump database. Ditolak di produksi atau bila gateway bukan fake.
- `config/pembayaran.php`: blok `demo.password`; `.env.example`: `IKES_DEMO_PASSWORD`.
- Tes: `tests/Feature/SimulasiPembayaranTest.php` (opsi perintah, pengaman lingkungan, pakai-ulang VA, kedua urutan pelepasan vs pembayaran, seeder dan keenam skenario).
- Cara mencoba lokal: di `.env` set `PEMBAYARAN_GATEWAY=fake` dan `APP_ENV=local`, `php artisan config:clear`, lalu `php artisan db:seed --class=DemoPembayaranSeeder`.
- Catatan: skenario soft-lock berbasis waktu (tenggat dihitung dari saat seeder dijalankan); jalankan seeder tidak lama sebelum peragaan.

### Langkah 3 SUDAH DITULIS (21 Des 2026, belum dijalankan)
- Webhook `POST /webhook/pembayaran`: `routes/webhook.php` dimuat lewat `withRouting(then:)` di `bootstrap/app.php`, DI LUAR grup `web` (tanpa session, cookie, CSRF) dan di luar middleware pelanggan/admin, hanya `throttle:webhook-pembayaran` (limiter di `AppServiceProvider`, `pembayaran.gateway.webhook_per_menit`, bawaan 120/menit/IP). Controller `WebhookPembayaranController` meneruskan isi MENTAH + header ke `PembayaranGatewayService::prosesWebhook()`. Jawaban: 401 signature salah, 400 isi tidak valid, 200 selebihnya (termasuk duplikat/ditinjau/tidak dikenal), 503 gateway nonaktif.
- Laravel 13: grup `web` memakai `PreventRequestForgery` (bukan `ValidateCsrfToken`); `validateCsrfTokens()` deprecated. Pengecualian pengaman kedua: `$middleware->preventRequestForgery(except: ['webhook/pembayaran'])`.
- `VirtualAccountDinamisService`: `buat()` (tolak bila pesanan tidak berjalan, menunggu harga, tidak ada sisa/DP terpenuhi, ada konfirmasi manual menunggu, atau batas waktu berakhir; satu transaksi aktif per pesanan, permintaan sama dipakai ulang), `batalkan()`, `batalkanAktifPesanan()`, `aktifUntuk()`. Kunci hanya pada baris pesanan (tanpa sentinel), jadi panggilan gateway yang lambat tidak menahan pesanan lain. VA pada pesanan yang masih menunggu DP berakhir paling lambat pada `soft_lock_sampai`.
- `Pemesanan`: relasi `transaksiPembayaran()`; event `updated` menutup VA aktif saat `total_biaya` berubah atau pesanan menjadi Dibatalkan (berlaku untuk ubahRincian admin, pembatalan, dan pelepasan otomatis); `scopeKedaluwarsaSoftLock` dan `scopeSedangSoftLock` mengecualikan pesanan dengan VA aktif yang belum kedaluwarsa; VA aktif juga dihitung hard-lock (`terkunciKeras()`, `scopeSudahTerkunci()`, keterangan di `statusKunci()`); daftar admin memuat penanda `ada_va_aktif` lewat `withExists`.
- Perubahan perilaku di berkas lama: alasan "pesanan dibatalkan/perlu penawaran/nominal" kini diutamakan atas alasan "VA sudah berstatus Kedaluwarsa" di `PembayaranGatewayService`; `SimulasiPembayaranService` memakai nominal/kedaluwarsa/order_id dari `VirtualAccountDinamisService` dan memakai ulang VA berstatus Menunggu atau Kedaluwarsa (teks keluaran: "Memakai VA yang sudah ada").
- Tes baru: `tests/Feature/WebhookPembayaranTest.php`, `tests/Feature/VirtualAccountDinamisServiceTest.php`, pembantu `tests/Concerns/MenyiapkanDataPembayaran.php`.
- Tes tidak dapat membuktikan pengecualian CSRF (middleware CSRF dilewati saat tes). Periksa manual dengan server berjalan: `curl -i -X POST http://localhost/webhook/pembayaran -H "Content-Type: application/json" -d "{}"` harus 401 (atau 503 bila `PEMBAYARAN_GATEWAY=off`), BUKAN 419.
- Catatan: VA aktif juga mengunci pesanan dari pelepasan otomatis hanya sampai `kedaluwarsa_pada`; tidak ada masa tenggang tambahan untuk pembayaran yang sedang diproses.

### Langkah 4 SUDAH DITULIS (22 Des 2026, belum dijalankan: `php artisan migrate` dan `php artisan test` harus dijalankan pemilik)
- Halaman status pelanggan: kartu "Virtual Account otomatis" (`components/va-dinamis.blade.php`) di dalam `$bisaKirim`, tepat di atas VA statis; tampil hanya bila gateway aktif (`VirtualAccountDinamisService::tersedia()`). Form memilih jenis (DP/Pelunasan) dan bank (`TransaksiPembayaran::BANK`); nominal dihitung server. Rute `POST /cek-pesanan/{kode}/virtual-account` (`pemesanan.va.store`, throttle 10/menit), `VirtualAccountController`, `StoreVirtualAccountRequest` (field `jenis_va`, `bank_va`; galat layanan berkunci `va`). Galat `va` yang kartunya tidak tampil (gateway off, pesanan sudah tidak bisa dibayar) dicetak sebagai peringatan tersendiri. Tombol salin memakai `data-salin-dinamis` (VA statis tetap `data-salin`).
- Pemberitahuan baca-saja di luar `$bisaKirim`: transaksi Perlu Ditinjau ("Pembayaran sedang ditinjau") dan Dikembalikan; catatan internal admin tidak ditampilkan.
- Layar admin `Transaksi VA` (`/admin/transaksi-pembayaran`, menu sidebar dengan lencana jumlah Perlu Ditinjau lewat composer `layouts.admin`): daftar berfilter status + cari, dan dua keputusan FINAL dari status Perlu Ditinjau lewat `TinjauTransaksiPembayaranService`: terima manual (jadi `Pembayaran` kanal "VA Dinamis" dengan admin_id, status pesanan dihitung ulang, riwayat `sumber=admin`, notifikasi pelanggan, VA lain pesanan itu ditutup) dan tandai dikembalikan (status baru `Dikembalikan`; tanggal + catatan wajib; TIDAK membuat pembayaran dan TIDAK menyentuh `pengembalian` maupun laporan keuangan karena dana itu tidak pernah jadi pemasukan). Terima manual ditolak bila pesanan dihapus/dibatalkan/menunggu harga/lunas atau nominal melebihi sisa; pesanan Dibatalkan harus dipulihkan dulu lewat "Ubah status" (pemulihan itu tidak memeriksa kuota: perilaku lama).
- Migrasi baru `2026_12_21_000001_add_peninjauan_to_transaksi_pembayaran_table` (kolom `ditinjau_oleh`, `ditinjau_pada`, `catatan_keputusan`, `tanggal_dikembalikan`; tanpa foreign key). Jalankan `php artisan migrate`.
- Perbaikan di berkas lama: `PembayaranGatewayService::terapkan()` kini menganggap `Dikembalikan` final (tanpa ini webhook "berhasil" yang diulang menghidupkan lagi transaksi yang sudah dikembalikan); `Admin\PemesananController::ubahPembayaran` tidak lagi mengubah kanal/referensi baris "VA Dinamis" dan menolak mengubah metodenya menjadi Tunai.
- Tes baru: `tests/Feature/VirtualAccountKlienTest.php`, `tests/Feature/AdminTransaksiPembayaranTest.php` (termasuk tes ulang-webhook dan pengaman kanal). Tes ulang-webhook ditaruh di berkas baru, bukan di `PembayaranGatewayTest.php`.
- Tautan notifikasi admin "Pembayaran gateway perlu ditinjau" sengaja tetap ke detail pesanan.
- Belum ada: panel di detail pesanan admin untuk transaksi VA per pesanan, tombol simulasi admin, `SandboxGateway` Midtrans (refund lewat API gateway juga belum).

## Belum dikerjakan / perlu dicek pemilik
- Nilai `.env` lokal (VA, NMID, `IKES_H_MIN`) belum diperiksa.
- Rumus signature dan payload Midtrans belum diverifikasi ke dokumentasi resmi.
